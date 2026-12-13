<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 管家全天时间轴、物资道具与亲友切片服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\wedding\OrderDayTimeline;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderSpeechSubmission;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\model\wedding\StaffDayPlanTpl;
use app\common\model\wedding\StaffMusicTrack;

/**
 * 管家全天动态时间轴、备婚物资道具与致辞提报
 *
 * 纯确定性规则驱动（零 AI）：一分钟级顺延级联重算、已打卡节点保护、
 * 母版一键装配、免登录亲友切片严格脱敏。
 *
 * Class WeddingTimelineService
 * @package app\common\service
 */
class WeddingTimelineService
{
    private const CREW_ROLE_LABELS = [
        'mc' => '主持人',
        'butler' => '管家',
        'director' => '督导',
    ];

    private const KIN_ROLE_LABELS = [
        'parents' => '父母',
        'car_captain' => '车队队长',
        'bridesmaid' => '伴娘',
        'chief' => '亲友总协调',
    ];

    private const SHIFT_MIN = -180;
    private const SHIFT_MAX = 240;

    private const SOURCE_PARTIES = ['couple', 'hotel', 'team'];

    // ------------------------------------------------------------------
    // 纯函数：时间顺延
    // ------------------------------------------------------------------

    /**
     * @notes 按分钟偏移 HH:mm，并在 [0, 1439] 内环绕；非法时间兜底 08:00
     * @param string $hhmm
     * @param int $offsetMin
     */
    public static function shiftTimeText(string $hhmm, int $offsetMin): string
    {
        $minutes = self::parseTimeToMinutes($hhmm);
        if ($minutes === null) {
            $minutes = 8 * 60;
        }

        $total = ($minutes + $offsetMin) % 1440;
        if ($total < 0) {
            $total += 1440;
        }

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    // ------------------------------------------------------------------
    // 时间轴管理
    // ------------------------------------------------------------------

    /**
     * @notes 主舱时间轴（sort / effective_time / id 升序）
     */
    public static function listTimeline(int $workspaceId): array
    {
        return self::timelineNodes($workspaceId);
    }

    /**
     * @notes 一键装配管家全天母版：时间轴节点 + 物资包（按名称去重）
     */
    public static function applyDayPlanTemplates(
        int $orderId,
        array $tplIds,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $ids = [];
        foreach ($tplIds as $tplId) {
            $tplId = (int)$tplId;
            if ($tplId > 0 && !in_array($tplId, $ids, true)) {
                $ids[] = $tplId;
            }
        }
        if (empty($ids)) {
            throw new \RuntimeException('请选择管家全天母版');
        }

        $rows = StaffDayPlanTpl::whereIn('id', $ids)->select()->toArray();
        $rowMap = [];
        foreach ($rows as $row) {
            $rowMap[(int)$row['id']] = $row;
        }

        $vars = [
            'groom_name' => (string)$context['workspace']['groom_name'],
            'bride_name' => (string)$context['workspace']['bride_name'],
            'groom_parents' => (string)$context['workspace']['groom_parents'],
            'bride_parents' => (string)$context['workspace']['bride_parents'],
            'service_date' => (string)($context['order']['service_date'] ?? ''),
            'venue_name' => (string)($context['order']['service_address'] ?? ''),
        ];

        $existingNames = [];
        foreach (OrderMaterialProp::where('workspace_id', $workspaceId)->field('item_name')->select()->toArray() as $item) {
            $existingNames[(string)$item['item_name']] = true;
        }

        $maxSort = (int)OrderDayTimeline::where('workspace_id', $workspaceId)->max('sort');
        $now = time();
        $revFields = [];

        foreach ($ids as $tplId) {
            $row = $rowMap[$tplId] ?? null;
            if ($row === null) {
                throw new \RuntimeException('管家全天母版不存在或已删除');
            }

            $ownerType = (string)($row['owner_type'] ?? StaffMusicTrack::OWNER_STAFF);
            $isPlatformTpl = $ownerType === StaffMusicTrack::OWNER_PLATFORM;
            $isOwnTpl = $ownerType === StaffMusicTrack::OWNER_STAFF
                && $operatorStaffId > 0
                && (int)($row['staff_id'] ?? 0) === $operatorStaffId;
            if (!$isPlatformTpl && !$isOwnTpl) {
                throw new \RuntimeException('无权使用该管家全天母版');
            }
            if ($isPlatformTpl && (int)($row['status'] ?? 0) !== StaffMusicTrack::STATUS_ENABLED) {
                throw new \RuntimeException('该公共母版已停用');
            }

            $tplType = (string)($row['tpl_type'] ?? '');
            $moduleKey = (string)($row['module_key'] ?? 'custom');
            $content = StaffDayPlanTpl::decodeContent($row['content_json'] ?? '');

            if ($tplType === StaffDayPlanTpl::TYPE_TIMELINE_MODULE) {
                foreach ((array)($content['nodes'] ?? []) as $node) {
                    if (!is_array($node)) {
                        continue;
                    }
                    $baseTime = self::normalizeBaseTime((string)($node['base_time'] ?? ''));
                    $nodeModuleKey = trim((string)($node['module_key'] ?? ''));
                    $sort = (int)($node['sort'] ?? 0);
                    if ($sort <= 0) {
                        $maxSort += 10;
                        $sort = $maxSort;
                    } else {
                        $maxSort = max($maxSort, $sort);
                    }

                    OrderDayTimeline::create([
                        'workspace_id' => $workspaceId,
                        'module_key' => $nodeModuleKey !== '' ? $nodeModuleKey : $moduleKey,
                        'day_offset' => self::normalizeDayOffset($node['day_offset'] ?? 0),
                        'party_side' => self::normalizePartySide($node['party_side'] ?? 'both'),
                        'base_time' => $baseTime,
                        'delay_offset_min' => 0,
                        'effective_time' => self::shiftTimeText($baseTime, 0),
                        'title' => WeddingArsenalService::renderVariables(trim((string)($node['title'] ?? '')), $vars),
                        'location_name' => WeddingArsenalService::renderVariables(trim((string)($node['location_name'] ?? '')), $vars),
                        'address' => WeddingArsenalService::renderVariables(trim((string)($node['address'] ?? '')), $vars),
                        'latitude' => self::normalizeCoordinate($node['latitude'] ?? null),
                        'longitude' => self::normalizeCoordinate($node['longitude'] ?? null),
                        'visible_roles_json' => self::encodeJson(self::normalizeRoles($node['visible_roles'] ?? [])),
                        'role_tips_json' => self::encodeJson(self::normalizeRoleTips($node['role_tips'] ?? [])),
                        'contacts_json' => self::encodeJson(self::normalizeContacts($node['contacts'] ?? [])),
                        'is_done' => 0,
                        'done_time' => 0,
                        'sort' => $sort,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    $revFields['timeline_rev'] = true;
                }
                continue;
            }

            if ($tplType === StaffDayPlanTpl::TYPE_MATERIAL_PACK) {
                foreach ((array)($content['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemName = WeddingArsenalService::renderVariables(trim((string)($item['item_name'] ?? '')), $vars);
                    if ($itemName === '' || isset($existingNames[$itemName])) {
                        continue;
                    }
                    $existingNames[$itemName] = true;

                    $sourceParty = trim((string)($item['source_party'] ?? 'couple'));
                    if (!in_array($sourceParty, self::SOURCE_PARTIES, true)) {
                        $sourceParty = 'couple';
                    }

                    OrderMaterialProp::create([
                        'workspace_id' => $workspaceId,
                        'category' => trim((string)($item['category'] ?? 'ceremony')) ?: 'ceremony',
                        'item_name' => $itemName,
                        'quantity_text' => trim((string)($item['quantity_text'] ?? '')) ?: '1份',
                        'source_party' => $sourceParty,
                        'is_critical_prop' => (int)($item['is_critical_prop'] ?? 0) === 1 ? 1 : 0,
                        'prepare_status' => OrderMaterialProp::PREPARE_TODO,
                        'keeper_name' => '',
                        'keeper_mobile' => '',
                        'handover_status' => OrderMaterialProp::HANDOVER_WITH_KEEPER,
                        'received_by_staff_id' => 0,
                        'received_at' => 0,
                        'returned_to_name' => '',
                        'returned_at' => 0,
                        'remark' => trim((string)($item['remark'] ?? '')),
                        'sort' => max(0, (int)($item['sort'] ?? 0)),
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    $revFields['props_rev'] = true;
                }
            }
        }

        if (!empty($revFields)) {
            OrderWeddingWorkspace::bumpRevision($workspaceId, ...array_keys($revFields));
        }

        return [
            'timeline' => self::listTimeline($workspaceId),
            'materials' => self::listMaterials($workspaceId),
        ];
    }

    /**
     * @notes 全量同步主舱时间轴节点（新增 / 编辑 / 排序 / 删除）
     */
    public static function saveTimelineNodes(
        int $orderId,
        array $nodes,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $existing = [];
        foreach (OrderDayTimeline::where('workspace_id', $workspaceId)->select()->toArray() as $row) {
            $existing[(int)$row['id']] = $row;
        }

        $keptIds = [];
        $now = time();
        $index = 0;

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $index++;
            $title = trim((string)($node['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $id = (int)($node['id'] ?? 0);
            $current = $existing[$id] ?? null;

            $baseTimeRaw = trim((string)($node['base_time'] ?? ''));
            $baseTime = self::normalizeBaseTime($baseTimeRaw);
            if ($current !== null && self::parseTimeToMinutes($baseTimeRaw) === null) {
                $baseTime = self::normalizeBaseTime((string)($current['base_time'] ?? ''));
            }
            $offset = (int)($node['delay_offset_min'] ?? 0);

            $data = [
                'module_key' => trim((string)($node['module_key'] ?? '')) ?: (string)($current['module_key'] ?? 'custom'),
                'day_offset' => self::normalizeDayOffset($node['day_offset'] ?? ($current['day_offset'] ?? 0)),
                'party_side' => self::normalizePartySide($node['party_side'] ?? ($current['party_side'] ?? 'both')),
                'base_time' => $baseTime,
                'delay_offset_min' => $offset,
                'effective_time' => self::shiftTimeText($baseTime, $offset),
                'title' => $title,
                'location_name' => trim((string)($node['location_name'] ?? '')),
                'address' => trim((string)($node['address'] ?? '')),
                'latitude' => self::normalizeCoordinate($node['latitude'] ?? null),
                'longitude' => self::normalizeCoordinate($node['longitude'] ?? null),
                'visible_roles_json' => self::encodeJson(self::normalizeRoles($node['visible_roles'] ?? [])),
                'role_tips_json' => self::encodeJson(self::normalizeRoleTips($node['role_tips'] ?? [])),
                'contacts_json' => self::encodeJson(self::normalizeContacts($node['contacts'] ?? [])),
                'sort' => array_key_exists('sort', $node) ? (int)$node['sort'] : $index * 10,
                'update_time' => $now,
            ];

            if ($current !== null) {
                OrderDayTimeline::where('id', $id)->update($data);
                $keptIds[] = $id;
                continue;
            }

            $data['workspace_id'] = $workspaceId;
            $data['is_done'] = 0;
            $data['done_time'] = 0;
            $data['create_time'] = $now;
            $keptIds[] = (int)OrderDayTimeline::create($data)->getKey();
        }

        $deletedIds = [];
        foreach ($existing as $id => $row) {
            if (!in_array($id, $keptIds, true)) {
                OrderDayTimeline::where('id', $id)->find()->delete();
                $deletedIds[] = (int)$id;
            }
        }
        if (!empty($deletedIds)) {
            OrderMaterialProp::where('workspace_id', $workspaceId)
                ->whereIn('timeline_node_id', $deletedIds)
                ->update(['timeline_node_id' => 0]);
        }

        $revFields = ['timeline_rev'];
        if (!empty($deletedIds)) {
            $revFields[] = 'props_rev';
        }
        OrderWeddingWorkspace::bumpRevision($workspaceId, ...$revFields);

        return ['timeline' => self::listTimeline($workspaceId)];
    }

    /**
     * @notes 一分钟级级联顺延：目标节点及其后未打卡节点整体偏移，已打卡节点绝不改动
     */
    public static function shiftTimelineCascade(
        int $orderId,
        int $fromNodeId,
        int $deltaMinutes,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        if ($deltaMinutes === 0) {
            throw new \RuntimeException('顺延分钟数不能为 0');
        }
        $deltaMinutes = max(self::SHIFT_MIN, min(self::SHIFT_MAX, $deltaMinutes));

        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $rows = self::timelineRows($workspaceId);

        $startIndex = 0;
        $targetDayOffset = 0;
        $startSide = 'both';
        if ($fromNodeId > 0) {
            $startIndex = -1;
            foreach ($rows as $index => $row) {
                if ((int)$row['id'] === $fromNodeId) {
                    $startIndex = $index;
                    break;
                }
            }
            if ($startIndex < 0) {
                throw new \RuntimeException('时间轴节点不存在');
            }
            $targetDayOffset = (int)($rows[$startIndex]['day_offset'] ?? 0);
            $startSide = self::normalizePartySide($rows[$startIndex]['party_side'] ?? 'both');
        }

        $affected = 0;
        $now = time();
        foreach ($rows as $index => $row) {
            if ($index < $startIndex) {
                continue;
            }
            if ((int)($row['is_done'] ?? 0) === 1) {
                continue;
            }

            if ($fromNodeId > 0) {
                if ((int)($row['day_offset'] ?? 0) !== $targetDayOffset) {
                    continue;
                }
                if ($startSide !== 'both'
                    && !self::matchesPartySide(self::normalizePartySide($row['party_side'] ?? 'both'), $startSide)
                ) {
                    continue;
                }
            } elseif ((int)($row['day_offset'] ?? 0) !== 0) {
                continue;
            }

            $newOffset = (int)($row['delay_offset_min'] ?? 0) + $deltaMinutes;
            OrderDayTimeline::where('id', (int)$row['id'])->update([
                'delay_offset_min' => $newOffset,
                'effective_time' => self::shiftTimeText((string)($row['base_time'] ?? ''), $newOffset),
                'update_time' => $now,
            ]);
            $affected++;
        }

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'timeline_rev');

        return [
            'affected_count' => $affected,
            'delta_minutes' => $deltaMinutes,
            'timeline' => self::listTimeline($workspaceId),
        ];
    }

    /**
     * @notes 一键归零顺延偏移：目标节点及其后未打卡节点恢复基准时刻，已打卡节点绝不改动
     */
    public static function resetTimelineDelay(
        int $orderId,
        int $fromNodeId,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $rows = self::timelineRows($workspaceId);

        $startIndex = 0;
        $targetDayOffset = 0;
        $startSide = 'both';
        if ($fromNodeId > 0) {
            $startIndex = -1;
            foreach ($rows as $index => $row) {
                if ((int)$row['id'] === $fromNodeId) {
                    $startIndex = $index;
                    break;
                }
            }
            if ($startIndex < 0) {
                throw new \RuntimeException('时间轴节点不存在');
            }
            $targetDayOffset = (int)($rows[$startIndex]['day_offset'] ?? 0);
            $startSide = self::normalizePartySide($rows[$startIndex]['party_side'] ?? 'both');
        }

        $affected = 0;
        $now = time();
        foreach ($rows as $index => $row) {
            if ($index < $startIndex || (int)($row['is_done'] ?? 0) === 1) {
                continue;
            }

            if ($fromNodeId > 0) {
                if ((int)($row['day_offset'] ?? 0) !== $targetDayOffset) {
                    continue;
                }
                if ($startSide !== 'both'
                    && !self::matchesPartySide(self::normalizePartySide($row['party_side'] ?? 'both'), $startSide)
                ) {
                    continue;
                }
            } elseif ((int)($row['day_offset'] ?? 0) !== 0) {
                continue;
            }

            if ((int)($row['delay_offset_min'] ?? 0) === 0) {
                continue;
            }
            OrderDayTimeline::where('id', (int)$row['id'])->update([
                'delay_offset_min' => 0,
                'effective_time' => self::shiftTimeText((string)($row['base_time'] ?? ''), 0),
                'update_time' => $now,
            ]);
            $affected++;
        }

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'timeline_rev');

        return [
            'affected_count' => $affected,
            'timeline' => self::listTimeline($workspaceId),
        ];
    }

    /**
     * @notes 单节点打卡 / 取消打卡
     */
    public static function toggleTimelineDone(
        int $orderId,
        int $nodeId,
        int $isDone,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $node = OrderDayTimeline::where('workspace_id', $workspaceId)->where('id', $nodeId)->find();
        if (!$node) {
            throw new \RuntimeException('时间轴节点不存在');
        }

        $isDone = $isDone === 1 ? 1 : 0;
        OrderDayTimeline::where('id', $nodeId)->update([
            'is_done' => $isDone,
            'done_time' => $isDone === 1 ? time() : 0,
            'update_time' => time(),
        ]);
        OrderWeddingWorkspace::bumpRevision($workspaceId, 'timeline_rev');

        $fresh = OrderDayTimeline::where('id', $nodeId)->find();

        return [
            'node' => OrderDayTimeline::formatRow($fresh ? $fresh->toArray() : []),
            'timeline' => self::listTimeline($workspaceId),
        ];
    }

    /**
     * @notes 新人新增 / 编辑全天时间轴节点（保留后台顺延偏移、角色可见性与提示）
     */
    public static function coupleSaveTimelineNode(
        ?string $shareToken,
        int $userId,
        int $orderId,
        array $params
    ): array {
        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $title = trim((string)($params['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('请填写时间轴节点标题');
        }

        $baseTimeRaw = trim((string)($params['base_time'] ?? ''));
        if ($baseTimeRaw !== '' && self::parseTimeToMinutes($baseTimeRaw) === null) {
            throw new \RuntimeException('基准时间格式应为 HH:mm');
        }
        $baseTime = self::normalizeBaseTime($baseTimeRaw);

        $moduleKey = trim((string)($params['module_key'] ?? 'custom')) ?: 'custom';
        if (!isset(StaffDayPlanTpl::MODULE_KEYS[$moduleKey])) {
            $moduleKey = 'custom';
        }

        $locationName = trim((string)($params['location_name'] ?? ''));
        $address = trim((string)($params['address'] ?? ''));
        $contactsJson = self::encodeJson(self::normalizeContacts($params['contacts'] ?? []));
        $dayOffset = self::normalizeDayOffset($params['day_offset'] ?? 0);
        $partySide = self::normalizePartySide($params['party_side'] ?? 'both');

        $coordUpdates = [];
        if (array_key_exists('latitude', $params)) {
            $coordUpdates['latitude'] = self::normalizeCoordinate($params['latitude']);
        }
        if (array_key_exists('longitude', $params)) {
            $coordUpdates['longitude'] = self::normalizeCoordinate($params['longitude']);
        }

        $nodeId = (int)($params['node_id'] ?? ($params['id'] ?? 0));
        $now = time();

        if ($nodeId > 0) {
            $existing = OrderDayTimeline::where('workspace_id', $workspaceId)->where('id', $nodeId)->find();
            if (!$existing) {
                throw new \RuntimeException('时间轴节点不存在或已删除');
            }
            if ((int)$existing->is_done === 1) {
                throw new \RuntimeException('已完成打卡的节点不可修改');
            }

            $delayOffset = (int)$existing->delay_offset_min;
            OrderDayTimeline::where('id', $nodeId)->update(array_merge([
                'module_key' => $moduleKey,
                'day_offset' => $dayOffset,
                'party_side' => $partySide,
                'base_time' => $baseTime,
                'effective_time' => self::shiftTimeText($baseTime, $delayOffset),
                'title' => $title,
                'location_name' => $locationName,
                'address' => $address,
                'contacts_json' => $contactsJson,
                'update_time' => $now,
            ], $coordUpdates));
            $savedId = $nodeId;
        } else {
            $maxSort = (int)OrderDayTimeline::where('workspace_id', $workspaceId)->max('sort');
            $created = OrderDayTimeline::create(array_merge([
                'workspace_id' => $workspaceId,
                'module_key' => $moduleKey,
                'day_offset' => $dayOffset,
                'party_side' => $partySide,
                'base_time' => $baseTime,
                'delay_offset_min' => 0,
                'effective_time' => $baseTime,
                'title' => $title,
                'location_name' => $locationName,
                'address' => $address,
                'visible_roles_json' => self::encodeJson(OrderDayTimeline::ROLES),
                'role_tips_json' => '',
                'contacts_json' => $contactsJson,
                'is_done' => 0,
                'done_time' => 0,
                'sort' => $maxSort + 10,
                'create_time' => $now,
                'update_time' => $now,
            ], [
                'latitude' => $coordUpdates['latitude'] ?? null,
                'longitude' => $coordUpdates['longitude'] ?? null,
            ]));
            $savedId = (int)$created->getKey();
        }

        $savedRow = OrderDayTimeline::where('id', $savedId)->find();
        $saved = OrderDayTimeline::formatRow($savedRow ? $savedRow->toArray() : []);

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'timeline_rev');

        return [
            'node' => [
                'id' => $saved['id'],
                'module_key' => $saved['module_key'],
                'day_offset' => $saved['day_offset'],
                'party_side' => $saved['party_side'],
                'base_time' => $saved['base_time'],
                'delay_offset_min' => $saved['delay_offset_min'],
                'effective_time' => $saved['effective_time'],
                'title' => $saved['title'],
                'location_name' => $saved['location_name'],
                'address' => $saved['address'],
                'latitude' => $saved['latitude'],
                'longitude' => $saved['longitude'],
                'contacts' => $saved['contacts'],
                'is_done' => $saved['is_done'],
                'done_time' => $saved['done_time'],
            ],
            'timeline' => self::getCoupleTimeline($shareToken, $userId, $orderId),
        ];
    }

    /**
     * @notes 新人删除未打卡的全天时间轴节点
     */
    public static function coupleDeleteTimelineNode(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $nodeId
    ): array {
        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $node = OrderDayTimeline::where('workspace_id', $workspaceId)->where('id', $nodeId)->find();
        if (!$node) {
            throw new \RuntimeException('时间轴节点不存在或已删除');
        }
        if ((int)$node->is_done === 1) {
            throw new \RuntimeException('已完成打卡的节点不可删除');
        }

        $node->delete();
        OrderMaterialProp::where('workspace_id', $workspaceId)
            ->where('timeline_node_id', $nodeId)
            ->update(['timeline_node_id' => 0]);

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'timeline_rev', 'props_rev');

        return ['timeline' => self::getCoupleTimeline($shareToken, $userId, $orderId)];
    }

    // ------------------------------------------------------------------
    // 物资与道具管理
    // ------------------------------------------------------------------

    /**
     * @notes 物资列表与汇总统计
     */
    public static function listMaterials(int $workspaceId): array
    {
        $rows = OrderMaterialProp::where('workspace_id', $workspaceId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $lists = [];
        $readyCount = 0;
        $criticalCount = 0;
        $criticalBoundCount = 0;
        $directorReceivedCount = 0;
        $returnedCount = 0;

        foreach ($rows as $row) {
            $item = OrderMaterialProp::formatRow($row);
            $lists[] = $item;

            if ($item['prepare_status'] === OrderMaterialProp::PREPARE_READY) {
                $readyCount++;
            }
            if ($item['is_critical_prop'] === 1) {
                $criticalCount++;
                if (
                    $item['handover_status'] === OrderMaterialProp::HANDOVER_WITH_KEEPER
                    && $item['keeper_name'] !== ''
                ) {
                    $criticalBoundCount++;
                }
            }
            if ($item['handover_status'] === OrderMaterialProp::HANDOVER_DIRECTOR_RECEIVED) {
                $directorReceivedCount++;
            }
            if ($item['handover_status'] === OrderMaterialProp::HANDOVER_RETURNED) {
                $returnedCount++;
            }
        }

        return [
            'lists' => $lists,
            'summary' => [
                'total' => count($lists),
                'ready_count' => $readyCount,
                'critical_count' => $criticalCount,
                'critical_keeper_bound_count' => $criticalBoundCount,
                'director_received_count' => $directorReceivedCount,
                'returned_count' => $returnedCount,
            ],
        ];
    }

    /**
     * @notes 服务人员增删改物资清单（保留已有现场交接留痕）
     */
    public static function saveMaterialsByStaff(
        int $orderId,
        array $items,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $existing = [];
        foreach (OrderMaterialProp::where('workspace_id', $workspaceId)->select()->toArray() as $row) {
            $existing[(int)$row['id']] = $row;
        }

        $keptIds = [];
        $now = time();
        $index = 0;

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $index++;
            $itemName = trim((string)($item['item_name'] ?? ''));
            if ($itemName === '') {
                continue;
            }

            $id = (int)($item['id'] ?? 0);
            $current = $existing[$id] ?? null;

            $sourceParty = trim((string)($item['source_party'] ?? 'couple'));
            if (!in_array($sourceParty, self::SOURCE_PARTIES, true)) {
                $sourceParty = 'couple';
            }
            $prepareStatus = trim((string)($item['prepare_status'] ?? OrderMaterialProp::PREPARE_TODO));
            if (!in_array($prepareStatus, [OrderMaterialProp::PREPARE_TODO, OrderMaterialProp::PREPARE_READY], true)) {
                $prepareStatus = OrderMaterialProp::PREPARE_TODO;
            }

            $data = [
                'category' => trim((string)($item['category'] ?? 'ceremony')) ?: 'ceremony',
                'item_name' => $itemName,
                'quantity_text' => trim((string)($item['quantity_text'] ?? '')) ?: '1份',
                'source_party' => $sourceParty,
                'owner_side' => self::normalizeOwnerSide($item['owner_side'] ?? ($current['owner_side'] ?? 'both')),
                'bring_stage' => self::normalizeBringStage($item['bring_stage'] ?? ($current['bring_stage'] ?? 'wedding_day')),
                'timeline_node_id' => array_key_exists('timeline_node_id', $item)
                    ? self::normalizeTimelineNodeId($workspaceId, $item['timeline_node_id'])
                    : (int)($current['timeline_node_id'] ?? 0),
                'is_critical_prop' => (int)($item['is_critical_prop'] ?? 0) === 1 ? 1 : 0,
                'prepare_status' => $prepareStatus,
                'keeper_name' => trim((string)($item['keeper_name'] ?? '')),
                'keeper_mobile' => trim((string)($item['keeper_mobile'] ?? '')),
                'remark' => trim((string)($item['remark'] ?? '')),
                'sort' => array_key_exists('sort', $item) ? (int)$item['sort'] : $index * 10,
                'update_time' => $now,
            ];

            if ($current !== null) {
                OrderMaterialProp::where('id', $id)->update($data);
                $keptIds[] = $id;
                continue;
            }

            $data['workspace_id'] = $workspaceId;
            $data['handover_status'] = OrderMaterialProp::HANDOVER_WITH_KEEPER;
            $data['received_by_staff_id'] = 0;
            $data['received_at'] = 0;
            $data['returned_to_name'] = '';
            $data['returned_at'] = 0;
            $data['create_time'] = $now;
            $keptIds[] = (int)OrderMaterialProp::create($data)->getKey();
        }

        foreach ($existing as $id => $row) {
            if (!in_array($id, $keptIds, true)) {
                OrderMaterialProp::where('id', $id)->find()->delete();
            }
        }

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'props_rev');

        return self::listMaterials($workspaceId);
    }

    /**
     * @notes 新人更新备婚状态与保管人（严禁触碰现场核销字段）
     */
    public static function coupleUpdateMaterial(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $itemId,
        array $params
    ): array {
        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $item = OrderMaterialProp::where('workspace_id', $workspaceId)->where('id', $itemId)->find();
        if (!$item) {
            throw new \RuntimeException('物资不存在或已删除');
        }

        $updates = [];
        if (array_key_exists('prepare_status', $params)) {
            $prepareStatus = trim((string)$params['prepare_status']);
            if (!in_array($prepareStatus, [OrderMaterialProp::PREPARE_TODO, OrderMaterialProp::PREPARE_READY], true)) {
                throw new \RuntimeException('准备状态参数错误');
            }
            $updates['prepare_status'] = $prepareStatus;
        }
        foreach (['keeper_name', 'keeper_mobile', 'remark'] as $field) {
            if (array_key_exists($field, $params)) {
                $updates[$field] = trim((string)$params[$field]);
            }
        }

        if (!empty($updates)) {
            $updates['update_time'] = time();
            OrderMaterialProp::where('id', $itemId)->update($updates);
            OrderWeddingWorkspace::bumpRevision($workspaceId, 'props_rev');
        }

        $fresh = OrderMaterialProp::where('id', $itemId)->find();

        return [
            'item' => OrderMaterialProp::formatRow($fresh ? $fresh->toArray() : $item->toArray()),
            'materials' => self::listMaterials($workspaceId),
        ];
    }

    /**
     * @notes 新人新增 / 编辑自备物资（现场交接字段一律由服务端强制约束）
     */
    public static function coupleSaveMaterial(
        ?string $shareToken,
        int $userId,
        int $orderId,
        array $params
    ): array {
        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $itemId = (int)($params['item_id'] ?? ($params['id'] ?? 0));

        $prepareStatusParam = null;
        if (array_key_exists('prepare_status', $params)) {
            $prepareStatus = trim((string)$params['prepare_status']);
            if (!in_array($prepareStatus, [OrderMaterialProp::PREPARE_TODO, OrderMaterialProp::PREPARE_READY], true)) {
                throw new \RuntimeException('准备状态参数错误');
            }
            $prepareStatusParam = $prepareStatus;
        }

        $now = time();

        if ($itemId <= 0) {
            $itemName = trim((string)($params['item_name'] ?? ''));
            if ($itemName === '') {
                throw new \RuntimeException('请填写物资名称');
            }

            $maxSort = (int)OrderMaterialProp::where('workspace_id', $workspaceId)->max('sort');
            $created = OrderMaterialProp::create([
                'workspace_id' => $workspaceId,
                'category' => trim((string)($params['category'] ?? '')) ?: '新人自备',
                'item_name' => $itemName,
                'quantity_text' => trim((string)($params['quantity_text'] ?? '')) ?: '1份',
                'source_party' => 'couple',
                'owner_side' => self::normalizeOwnerSide($params['owner_side'] ?? 'both'),
                'bring_stage' => self::normalizeBringStage($params['bring_stage'] ?? 'wedding_day'),
                'timeline_node_id' => self::normalizeTimelineNodeId($workspaceId, $params['timeline_node_id'] ?? 0),
                'is_critical_prop' => (int)($params['is_critical_prop'] ?? 0) === 1 ? 1 : 0,
                'prepare_status' => $prepareStatusParam ?? OrderMaterialProp::PREPARE_TODO,
                'keeper_name' => trim((string)($params['keeper_name'] ?? '')),
                'keeper_mobile' => trim((string)($params['keeper_mobile'] ?? '')),
                'handover_status' => OrderMaterialProp::HANDOVER_WITH_KEEPER,
                'received_by_staff_id' => 0,
                'received_at' => 0,
                'returned_to_name' => '',
                'returned_at' => 0,
                'remark' => trim((string)($params['remark'] ?? '')),
                'sort' => $maxSort + 10,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $savedId = (int)$created->getKey();
        } else {
            $item = OrderMaterialProp::where('workspace_id', $workspaceId)->where('id', $itemId)->find();
            if (!$item) {
                throw new \RuntimeException('物资不存在或已删除');
            }

            $updates = [];
            if ($prepareStatusParam !== null) {
                $updates['prepare_status'] = $prepareStatusParam;
            }
            foreach (['keeper_name', 'keeper_mobile', 'remark'] as $field) {
                if (array_key_exists($field, $params)) {
                    $updates[$field] = trim((string)$params[$field]);
                }
            }

            $canEditMeta = ((string)$item->source_party === 'couple')
                && ((string)$item->handover_status === OrderMaterialProp::HANDOVER_WITH_KEEPER);
            if ($canEditMeta) {
                if (array_key_exists('item_name', $params)) {
                    $itemName = trim((string)$params['item_name']);
                    if ($itemName === '') {
                        throw new \RuntimeException('请填写物资名称');
                    }
                    $updates['item_name'] = $itemName;
                }
                if (array_key_exists('category', $params)) {
                    $updates['category'] = trim((string)$params['category']) ?: '新人自备';
                }
                if (array_key_exists('quantity_text', $params)) {
                    $updates['quantity_text'] = trim((string)$params['quantity_text']) ?: '1份';
                }
                if (array_key_exists('is_critical_prop', $params)) {
                    $updates['is_critical_prop'] = (int)$params['is_critical_prop'] === 1 ? 1 : 0;
                }
                if (array_key_exists('owner_side', $params)) {
                    $updates['owner_side'] = self::normalizeOwnerSide($params['owner_side']);
                }
                if (array_key_exists('bring_stage', $params)) {
                    $updates['bring_stage'] = self::normalizeBringStage($params['bring_stage']);
                }
                if (array_key_exists('timeline_node_id', $params)) {
                    $updates['timeline_node_id'] = self::normalizeTimelineNodeId($workspaceId, $params['timeline_node_id']);
                }
            }

            if (!empty($updates)) {
                $updates['update_time'] = $now;
                OrderMaterialProp::where('id', $itemId)->update($updates);
            }
            $savedId = $itemId;
        }

        $fresh = OrderMaterialProp::where('id', $savedId)->find();

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'props_rev');

        return [
            'item' => OrderMaterialProp::formatRow($fresh ? $fresh->toArray() : []),
            'materials' => self::listMaterials($workspaceId),
        ];
    }

    /**
     * @notes 新人删除未交接的自备物资
     */
    public static function coupleDeleteMaterial(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $itemId
    ): array {
        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $item = OrderMaterialProp::where('workspace_id', $workspaceId)->where('id', $itemId)->find();
        if (!$item) {
            throw new \RuntimeException('物资不存在或已删除');
        }
        if ((string)$item->source_party !== 'couple') {
            throw new \RuntimeException('仅支持删除新人自备物资');
        }
        if ((string)$item->handover_status !== OrderMaterialProp::HANDOVER_WITH_KEEPER) {
            throw new \RuntimeException('现场已点收或已归还的道具不可删除');
        }

        $item->delete();

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'props_rev');

        return ['materials' => self::listMaterials($workspaceId)];
    }

    // ------------------------------------------------------------------
    // 致辞与誓言提报箱
    // ------------------------------------------------------------------

    /**
     * @notes 致辞提报列表（5 个固定角色槽位 + 可参考范本）
     */
    public static function listSpeeches(int $workspaceId, int $ownerStaffId = 0): array
    {
        $rows = OrderSpeechSubmission::where('workspace_id', $workspaceId)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $byRole = [];
        foreach ($rows as $row) {
            $formatted = OrderSpeechSubmission::formatRow($row);
            $role = (string)$formatted['speech_role'];
            if (isset(OrderSpeechSubmission::ROLES[$role]) && !isset($byRole[$role])) {
                $byRole[$role] = $formatted;
            }
        }

        $submissions = [];
        foreach (OrderSpeechSubmission::ROLES as $role => $label) {
            $submission = $byRole[$role] ?? null;
            $submissions[] = [
                'id' => $submission ? (int)$submission['id'] : 0,
                'workspace_id' => $workspaceId,
                'speech_role' => $role,
                'role_label' => $label,
                'speaker_name' => $submission ? (string)$submission['speaker_name'] : '',
                'content_text' => $submission ? (string)$submission['content_text'] : '',
                'image_urls' => $submission ? (array)$submission['image_urls'] : [],
                'updated_by_role' => $submission ? (string)$submission['updated_by_role'] : '',
                'update_time' => $submission ? (int)$submission['update_time'] : 0,
                'submitted' => $submission !== null && trim((string)$submission['content_text']) !== '',
            ];
        }

        $sampleRows = StaffDayPlanTpl::where('tpl_type', StaffDayPlanTpl::TYPE_SPEECH_SAMPLE)
            ->where('status', StaffMusicTrack::STATUS_ENABLED)
            ->where(static function ($query) use ($ownerStaffId) {
                $query->where('owner_type', StaffMusicTrack::OWNER_PLATFORM);
                if ($ownerStaffId > 0) {
                    $query->whereOr(static function ($staffQuery) use ($ownerStaffId) {
                        $staffQuery->where('owner_type', StaffMusicTrack::OWNER_STAFF)
                            ->where('staff_id', $ownerStaffId);
                    });
                }
            })
            ->order('sort', 'desc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $samples = [];
        foreach ($sampleRows as $row) {
            $samples[] = StaffDayPlanTpl::formatRow($row);
        }

        return [
            'submissions' => $submissions,
            'speech_samples' => $samples,
        ];
    }

    /**
     * @notes 提报 / 更新致辞（按 workspace + role 幂等 upsert）
     */
    public static function saveSpeechSubmission(
        ?string $shareToken,
        int $userId,
        int $orderId,
        array $params,
        string $updatedByRole = 'couple'
    ): array {
        $speechRole = trim((string)($params['speech_role'] ?? ''));
        if (!isset(OrderSpeechSubmission::ROLES[$speechRole])) {
            throw new \RuntimeException('致辞角色参数错误');
        }

        $workspace = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $updatedByRole = in_array($updatedByRole, ['couple', 'staff'], true) ? $updatedByRole : 'couple';
        $imageUrls = [];
        foreach (self::normalizeList($params['image_urls'] ?? []) as $url) {
            $value = trim((string)$url);
            if ($value !== '') {
                $imageUrls[] = FileService::setFileUrl($value);
            }
        }

        $data = [
            'speaker_name' => trim((string)($params['speaker_name'] ?? '')),
            'content_text' => trim((string)($params['content_text'] ?? '')),
            'image_urls_json' => self::encodeJson($imageUrls),
            'updated_by_role' => $updatedByRole,
            'update_time' => time(),
        ];

        $row = OrderSpeechSubmission::where('workspace_id', $workspaceId)
            ->where('speech_role', $speechRole)
            ->find();

        if ($row) {
            OrderSpeechSubmission::where('id', (int)$row->id)->update($data);
            $submissionId = (int)$row->id;
        } else {
            $data['workspace_id'] = $workspaceId;
            $data['speech_role'] = $speechRole;
            $data['create_time'] = time();
            $submissionId = (int)OrderSpeechSubmission::create($data)->getKey();
        }

        $fresh = OrderSpeechSubmission::where('id', $submissionId)->find();

        return [
            'submission' => OrderSpeechSubmission::formatRow($fresh ? $fresh->toArray() : []),
            'speeches' => self::listSpeeches($workspaceId),
        ];
    }

    // ------------------------------------------------------------------
    // 4 类免登录亲友切片卡（严格脱敏）
    // ------------------------------------------------------------------

    /**
     * @notes 亲友切片卡：仅输出当前角色可见的脱敏字段
     */
    public static function getKinRoleCard(string $shareToken, string $kinRole, string $partySide = 'all'): array
    {
        $kinRole = trim($kinRole);
        if (!isset(self::KIN_ROLE_LABELS[$kinRole])) {
            throw new \RuntimeException('亲友卡片角色参数错误');
        }

        $side = in_array(trim($partySide), ['all', 'groom', 'bride'], true) ? trim($partySide) : 'all';

        $workspaceModel = WeddingWorkspaceAccessService::resolveWorkspaceByShareToken($shareToken);
        $workspaceId = (int)$workspaceModel->id;
        $orderId = (int)$workspaceModel->order_id;

        $order = Order::find($orderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $crewContacts = [];
        foreach (WeddingWorkspaceAccessService::resolveRole(0, $orderId)['crew_members'] as $member) {
            $name = trim((string)($member['name'] ?? ''));
            $mobile = trim((string)($member['mobile'] ?? ''));
            if ($name === '' && $mobile === '') {
                continue;
            }
            $role = (string)($member['role'] ?? 'mc');
            $crewContacts[] = [
                'name' => $name,
                'role' => $role,
                'role_label' => self::CREW_ROLE_LABELS[$role] ?? '主持人',
                'mobile' => $mobile,
            ];
        }

        $nodes = [];
        $navigationStops = [];
        $linkedMap = self::buildLinkedMaterialsMap($workspaceId);
        foreach (self::timelineRows($workspaceId) as $row) {
            $node = OrderDayTimeline::formatRow($row);

            if (!self::matchesPartySide($node['party_side'], $side)) {
                continue;
            }

            if ($node['location_name'] !== '' || $node['address'] !== ''
                || $node['latitude'] !== null || $node['longitude'] !== null
            ) {
                $navigationStops[] = [
                    'id' => $node['id'],
                    'day_offset' => $node['day_offset'],
                    'party_side' => $node['party_side'],
                    'effective_time' => $node['effective_time'],
                    'title' => $node['title'],
                    'location_name' => $node['location_name'],
                    'address' => $node['address'],
                    'latitude' => $node['latitude'],
                    'longitude' => $node['longitude'],
                ];
            }

            if (!in_array($kinRole, $node['visible_roles'], true)) {
                continue;
            }
            $nodes[] = [
                'id' => $node['id'],
                'base_time' => $node['base_time'],
                'delay_offset_min' => $node['delay_offset_min'],
                'effective_time' => $node['effective_time'],
                'title' => $node['title'],
                'location_name' => $node['location_name'],
                'address' => $node['address'],
                'latitude' => $node['latitude'],
                'longitude' => $node['longitude'],
                'role_tip' => $node['role_tips'][$kinRole] ?? '',
                'contacts' => $node['contacts'],
                'is_done' => $node['is_done'],
                'day_offset' => $node['day_offset'],
                'party_side' => $node['party_side'],
                'linked_materials' => $linkedMap[$node['id']] ?? [],
            ];
        }

        return [
            'role' => $kinRole,
            'role_label' => self::KIN_ROLE_LABELS[$kinRole],
            'side' => $side,
            'large_font_mode' => $kinRole === 'parents',
            'wedding_header' => [
                'groom_name' => (string)$workspaceModel->groom_name,
                'bride_name' => (string)$workspaceModel->bride_name,
                'service_date' => (string)$order->service_date,
                'venue_name' => (string)$order->service_address,
            ],
            'crew_contacts' => $crewContacts,
            'nodes' => $nodes,
            'navigation_stops' => $navigationStops,
        ];
    }

    /**
     * @notes 新人只读全天时间轴视图（脱敏：隐藏内部督导备注与非公开提示）
     */
    public static function getCoupleTimeline(?string $shareToken, int $userId = 0, int $orderId = 0): array
    {
        $workspaceModel = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspaceModel->id;
        $resolvedOrderId = (int)$workspaceModel->order_id;

        $order = Order::find($resolvedOrderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $crewContacts = [];
        foreach (WeddingWorkspaceAccessService::resolveRole(0, $resolvedOrderId)['crew_members'] as $member) {
            $name = trim((string)($member['name'] ?? ''));
            $mobile = trim((string)($member['mobile'] ?? ''));
            if ($name === '' && $mobile === '') {
                continue;
            }
            $role = (string)($member['role'] ?? 'mc');
            $crewContacts[] = [
                'name' => $name,
                'role' => $role,
                'role_label' => self::CREW_ROLE_LABELS[$role] ?? '主持人',
                'mobile' => $mobile,
            ];
        }

        $nodes = [];
        $activeDelay = 0;
        $doneCount = 0;
        $linkedMap = self::buildLinkedMaterialsMap($workspaceId);
        foreach (self::timelineRows($workspaceId) as $row) {
            $node = OrderDayTimeline::formatRow($row);
            if ($node['is_done'] === 1) {
                $doneCount++;
            } elseif ($activeDelay === 0 && $node['delay_offset_min'] !== 0) {
                $activeDelay = (int)$node['delay_offset_min'];
            }
            $nodes[] = [
                'id' => $node['id'],
                'module_key' => $node['module_key'],
                'day_offset' => $node['day_offset'],
                'party_side' => $node['party_side'],
                'base_time' => $node['base_time'],
                'delay_offset_min' => $node['delay_offset_min'],
                'effective_time' => $node['effective_time'],
                'title' => $node['title'],
                'location_name' => $node['location_name'],
                'address' => $node['address'],
                'latitude' => $node['latitude'],
                'longitude' => $node['longitude'],
                'contacts' => $node['contacts'],
                'is_done' => $node['is_done'],
                'done_time' => $node['done_time'],
                'linked_materials' => $linkedMap[$node['id']] ?? [],
            ];
        }

        $pcLinks = WeddingWorkspaceService::buildPcPrepLinks((string)$workspaceModel->couple_share_token);

        return [
            'wedding_header' => [
                'groom_name' => (string)$workspaceModel->groom_name,
                'bride_name' => (string)$workspaceModel->bride_name,
                'service_date' => (string)$order->service_date,
                'venue_name' => (string)$order->service_address,
            ],
            'summary' => [
                'total' => count($nodes),
                'done_count' => $doneCount,
                'active_delay_min' => $activeDelay,
            ],
            'nodes' => $nodes,
            'crew_contacts' => $crewContacts,
            'pc_prep_path' => $pcLinks['pc_prep_path'],
            'pc_prep_url' => $pcLinks['pc_prep_url'],
            'couple_share_token' => (string)$workspaceModel->couple_share_token,
            'module_options' => StaffDayPlanTpl::getModuleKeyOptions(),
        ];
    }

    /**
     * @notes 致辞单人定向免登读取：仅返回婚期头部、目标槽位与该角色范本
     */
    public static function getSpeechSlotForInvite(string $shareToken, string $speechRole): array
    {
        $role = trim($speechRole);
        if (!isset(OrderSpeechSubmission::ROLES[$role])) {
            throw new \RuntimeException('致辞角色参数错误');
        }

        $workspace = WeddingWorkspaceAccessService::resolveWorkspaceByShareToken($shareToken);
        $workspaceId = (int)$workspace->id;

        $order = Order::find((int)$workspace->order_id);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $speeches = self::listSpeeches($workspaceId);

        $targetSlot = null;
        foreach ($speeches['submissions'] as $slot) {
            if ((string)($slot['speech_role'] ?? '') === $role) {
                $targetSlot = $slot;
                break;
            }
        }

        $matchedSamples = [];
        $otherSamples = [];
        foreach ($speeches['speech_samples'] as $sample) {
            $content = is_array($sample['content'] ?? null) ? $sample['content'] : [];
            if ((string)($content['speech_role'] ?? '') === $role) {
                $matchedSamples[] = $sample;
            } else {
                $otherSamples[] = $sample;
            }
        }

        return [
            'wedding_header' => [
                'groom_name' => (string)$workspace->groom_name,
                'bride_name' => (string)$workspace->bride_name,
                'service_date' => (string)$order->service_date,
                'venue_name' => (string)$order->service_address,
            ],
            'slot' => $targetSlot,
            'speech_samples' => array_merge($matchedSamples, $otherSamples),
        ];
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    /**
     * @notes 相对婚期天数偏移归一化（裁剪至允许区间）
     * @param mixed $raw
     */
    public static function normalizeDayOffset($raw): int
    {
        $value = (int)$raw;
        if ($value < OrderDayTimeline::DAY_OFFSET_MIN) {
            return OrderDayTimeline::DAY_OFFSET_MIN;
        }
        if ($value > OrderDayTimeline::DAY_OFFSET_MAX) {
            return OrderDayTimeline::DAY_OFFSET_MAX;
        }
        return $value;
    }

    /**
     * @notes 节点归属方归一化（非法兜底 both）
     * @param mixed $raw
     */
    public static function normalizePartySide($raw): string
    {
        $value = trim((string)$raw);
        return in_array($value, OrderDayTimeline::PARTY_SIDES, true) ? $value : 'both';
    }

    /**
     * @notes 物资筹备归属方归一化（非法兜底 both）
     * @param mixed $raw
     */
    public static function normalizeOwnerSide($raw): string
    {
        $value = trim((string)$raw);
        return in_array($value, OrderMaterialProp::OWNER_SIDES, true) ? $value : 'both';
    }

    /**
     * @notes 携带时机归一化（非法兜底 wedding_day）
     * @param mixed $raw
     */
    public static function normalizeBringStage($raw): string
    {
        $value = trim((string)$raw);
        return in_array($value, OrderMaterialProp::BRING_STAGES, true) ? $value : 'wedding_day';
    }

    /**
     * @notes 关联时间轴节点归一化：非法 / 非本主舱节点归零
     * @param mixed $raw
     */
    public static function normalizeTimelineNodeId(int $workspaceId, $raw): int
    {
        $id = (int)$raw;
        if ($id <= 0) {
            return 0;
        }
        $exists = OrderDayTimeline::where('workspace_id', $workspaceId)->where('id', $id)->count();
        return (int)$exists > 0 ? $id : 0;
    }

    /**
     * @notes 归属方匹配：all / 空表示全量；both 节点对任意侧可见
     */
    public static function matchesPartySide(string $itemSide, string $filterSide): bool
    {
        if ($filterSide === 'all' || $filterSide === '') {
            return true;
        }
        return $itemSide === 'both' || $itemSide === $filterSide;
    }

    /**
     * @notes 主舱时间轴原始行（按天数、生效时间、排序、ID 升序）
     */
    private static function timelineRows(int $workspaceId): array
    {
        return OrderDayTimeline::where('workspace_id', $workspaceId)
            ->order('day_offset', 'asc')
            ->order('effective_time', 'asc')
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
    }

    /**
     * @notes 主舱时间轴 DTO 列表（附带关联物资）
     */
    private static function timelineNodes(int $workspaceId): array
    {
        $linkedMap = self::buildLinkedMaterialsMap($workspaceId);
        $nodes = [];
        foreach (self::timelineRows($workspaceId) as $row) {
            $node = OrderDayTimeline::formatRow($row);
            $node['linked_materials'] = $linkedMap[$node['id']] ?? [];
            $nodes[] = $node;
        }
        return $nodes;
    }

    /**
     * @notes 按时间轴节点聚合关联物资（脱敏简报）
     */
    private static function buildLinkedMaterialsMap(int $workspaceId): array
    {
        $map = [];
        $rows = OrderMaterialProp::where('workspace_id', $workspaceId)
            ->where('timeline_node_id', '>', 0)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $nodeId = (int)($row['timeline_node_id'] ?? 0);
            if ($nodeId <= 0) {
                continue;
            }
            $item = OrderMaterialProp::formatRow($row);
            $map[$nodeId][] = [
                'id' => $item['id'],
                'item_name' => $item['item_name'],
                'quantity_text' => $item['quantity_text'],
                'prepare_status' => $item['prepare_status'],
                'keeper_name' => $item['keeper_name'],
                'keeper_mobile' => $item['keeper_mobile'],
                'is_critical_prop' => $item['is_critical_prop'],
                'owner_side' => $item['owner_side'],
            ];
        }

        return $map;
    }

    /**
     * @notes 解析 HH:mm 为分钟数；非法返回 null
     */
    private static function parseTimeToMinutes(string $hhmm): ?int
    {
        $text = trim($hhmm);
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $text, $matches) !== 1) {
            return null;
        }
        $hour = (int)$matches[1];
        $minute = (int)$matches[2];
        if ($hour > 23 || $minute > 59) {
            return null;
        }
        return $hour * 60 + $minute;
    }

    /**
     * @notes 基准时间归一化（非法兜底 08:00）
     */
    private static function normalizeBaseTime(string $raw): string
    {
        $minutes = self::parseTimeToMinutes($raw);
        if ($minutes === null) {
            return '08:00';
        }
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * @notes 坐标归一化：空值转 null，否则保留 6 位小数
     * @param mixed $value
     */
    private static function normalizeCoordinate($value): ?float
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        return round((float)$value, 6);
    }

    /**
     * @notes 可见角色白名单过滤
     */
    private static function normalizeRoles($raw): array
    {
        $roles = [];
        foreach (self::normalizeList($raw) as $role) {
            $value = trim((string)$role);
            if ($value !== '' && in_array($value, OrderDayTimeline::ROLES, true) && !in_array($value, $roles, true)) {
                $roles[] = $value;
            }
        }
        return $roles;
    }

    /**
     * @notes 分角色提示清洗
     */
    private static function normalizeRoleTips($raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $tips = [];
        foreach ($raw as $role => $tip) {
            $role = trim((string)$role);
            $tip = trim((string)$tip);
            if ($role === '' || $tip === '' || !in_array($role, OrderDayTimeline::ROLES, true)) {
                continue;
            }
            $tips[$role] = $tip;
        }
        return $tips;
    }

    /**
     * @notes 联系人清洗
     */
    private static function normalizeContacts($raw): array
    {
        $contacts = [];
        foreach (self::normalizeList($raw) as $contact) {
            if (!is_array($contact)) {
                continue;
            }
            $name = trim((string)($contact['name'] ?? ''));
            $mobile = trim((string)($contact['mobile'] ?? ''));
            if ($name === '' && $mobile === '') {
                continue;
            }
            $role = trim((string)($contact['role'] ?? ''));
            $contacts[] = [
                'name' => $name,
                'mobile' => $mobile,
                'role' => in_array($role, OrderDayTimeline::ROLES, true) ? $role : '',
            ];
        }
        return $contacts;
    }

    /**
     * @notes 数组或 JSON 字符串统一为列表
     */
    private static function normalizeList($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * @notes 统一 JSON 编码
     */
    private static function encodeJson($value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        return $encoded === false ? '' : $encoded;
    }
}
