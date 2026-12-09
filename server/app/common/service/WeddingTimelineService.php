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
                }
            }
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

        foreach ($existing as $id => $row) {
            if (!in_array($id, $keptIds, true)) {
                OrderDayTimeline::where('id', $id)->find()->delete();
            }
        }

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

        $rows = OrderDayTimeline::where('workspace_id', $workspaceId)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $startIndex = 0;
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

            $newOffset = (int)($row['delay_offset_min'] ?? 0) + $deltaMinutes;
            OrderDayTimeline::where('id', (int)$row['id'])->update([
                'delay_offset_min' => $newOffset,
                'effective_time' => self::shiftTimeText((string)($row['base_time'] ?? ''), $newOffset),
                'update_time' => $now,
            ]);
            $affected++;
        }

        return [
            'affected_count' => $affected,
            'delta_minutes' => $deltaMinutes,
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

        $fresh = OrderDayTimeline::where('id', $nodeId)->find();

        return [
            'node' => OrderDayTimeline::formatRow($fresh ? $fresh->toArray() : []),
            'timeline' => self::listTimeline($workspaceId),
        ];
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
        }

        $fresh = OrderMaterialProp::where('id', $itemId)->find();

        return [
            'item' => OrderMaterialProp::formatRow($fresh ? $fresh->toArray() : $item->toArray()),
            'materials' => self::listMaterials($workspaceId),
        ];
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
    public static function getKinRoleCard(string $shareToken, string $kinRole): array
    {
        $kinRole = trim($kinRole);
        if (!isset(self::KIN_ROLE_LABELS[$kinRole])) {
            throw new \RuntimeException('亲友卡片角色参数错误');
        }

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
        foreach (self::timelineRows($workspaceId) as $row) {
            $node = OrderDayTimeline::formatRow($row);

            if ($node['location_name'] !== '' || $node['address'] !== ''
                || $node['latitude'] !== null || $node['longitude'] !== null
            ) {
                $navigationStops[] = [
                    'id' => $node['id'],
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
            ];
        }

        return [
            'role' => $kinRole,
            'role_label' => self::KIN_ROLE_LABELS[$kinRole],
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

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    /**
     * @notes 主舱时间轴原始行（sort / effective_time / id 升序）
     */
    private static function timelineRows(int $workspaceId): array
    {
        return OrderDayTimeline::where('workspace_id', $workspaceId)
            ->order('sort', 'asc')
            ->order('effective_time', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();
    }

    /**
     * @notes 主舱时间轴 DTO 列表
     */
    private static function timelineNodes(int $workspaceId): array
    {
        $nodes = [];
        foreach (self::timelineRows($workspaceId) as $row) {
            $nodes[] = OrderDayTimeline::formatRow($row);
        }
        return $nodes;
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
