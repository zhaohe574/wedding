<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 婚礼当日现场执行实时联动服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\auth\Admin;
use app\common\model\order\Order;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderDayTimeline;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\model\wedding\StaffCeremonyFlowTpl;
use think\facade\Db;

/**
 * 婚礼当日铁三角同源三视图作战台
 *
 * 纯确定性逻辑（零 AI）：8 位临时场控口令鉴权、现场环节游标推进、
 * 贵重道具点收 / 归还留痕、订单完成自动生成《婚礼声音纪念卡》草稿、
 * 高光仪式组合一键反存个人母版。
 *
 * Class WeddingLiveExecutionService
 * @package app\common\service
 */
class WeddingLiveExecutionService
{
    private const CREW_ROLE_LABELS = [
        'mc' => '主持人',
        'butler' => '管家',
        'director' => '督导',
    ];

    private const MEMORIAL_CARD_PAGE = '/packages/pkg-wedding/pages/memorial-card/memorial-card';
    private const SOUNDPAD_WEB_PATH = '/pc/wedding-soundpad';

    private const MEMORIAL_PHOTO_LIMIT = 9;
    private const PAD_CODE_TTL_MIN = 1;
    private const PAD_CODE_TTL_MAX = 72;

    // ------------------------------------------------------------------
    // 同源作战台快照
    // ------------------------------------------------------------------

    /**
     * @notes 服务人员视角的作战台快照
     */
    public static function getCockpitSnapshotByStaff(int $orderId, int $staffId, bool $isPlatformAdmin = false): array
    {
        WeddingWorkspaceAccessService::assertStaffCanAccessOrder($staffId, $orderId, $isPlatformAdmin);
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffId, $isPlatformAdmin);
        $workspace = $context['workspace'];
        $executionProgramRow = WeddingWorkspaceService::resolveExecutionProgramRow((int)$workspace['id'], $workspace);

        return self::assembleSnapshot(
            $workspace,
            $context['order'],
            $context['role_context'],
            $executionProgramRow ? OrderCeremonyProgram::formatRow($executionProgramRow) : null
        );
    }

    /**
     * @notes 8 位场控口令视角的作战台快照（免登录 Web 音控台）
     */
    public static function getCockpitSnapshotByPadCode(string $padCode): array
    {
        $workspaceModel = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode);
        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());
        $orderId = (int)$workspace['order_id'];

        $orderModel = Order::find($orderId);
        if (!$orderModel) {
            throw new \RuntimeException('订单不存在');
        }

        $programRow = WeddingWorkspaceService::resolveExecutionProgramRow((int)$workspace['id'], $workspace);
        $crewMembers = WeddingWorkspaceAccessService::resolveRole(0, $orderId)['crew_members'];

        return self::assembleSnapshot(
            $workspace,
            self::formatOrderBasic($orderModel->toArray()),
            [
                'default_role' => 'director',
                'can_switch_roles' => true,
                'is_lead' => false,
                'crew_members' => $crewMembers,
            ],
            $programRow ? OrderCeremonyProgram::formatRow($programRow) : null
        );
    }

    /**
     * @notes 铁三角现场轻量同步心跳（服务人员鉴权）
     */
    public static function getLiveStateByStaff(
        int $orderId,
        int $staffId,
        bool $isPlatformAdmin = false,
        int $sinceTimelineAt = 0,
        int $sincePropsAt = 0,
        ?int $sinceProgramRev = null,
        ?int $sinceTimelineRev = null,
        ?int $sincePropsRev = null
    ): array {
        WeddingWorkspaceAccessService::assertStaffCanAccessOrder($staffId, $orderId, $isPlatformAdmin);
        $workspace = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        $data = $workspace
            ? OrderWeddingWorkspace::formatRow($workspace->toArray())
            : WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffId, $isPlatformAdmin)['workspace'];

        return self::assembleLiveState(
            $data,
            $sinceTimelineAt,
            $sincePropsAt,
            $sinceProgramRev,
            $sinceTimelineRev,
            $sincePropsRev
        );
    }

    /**
     * @notes 铁三角现场轻量同步心跳（8 位场控口令免登录）
     */
    public static function getLiveStateByPadCode(
        string $padCode,
        int $sinceTimelineAt = 0,
        int $sincePropsAt = 0,
        ?int $sinceProgramRev = null,
        ?int $sinceTimelineRev = null,
        ?int $sincePropsRev = null
    ): array {
        $workspaceModel = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode);
        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());

        return self::assembleLiveState(
            $workspace,
            $sinceTimelineAt,
            $sincePropsAt,
            $sinceProgramRev,
            $sinceTimelineRev,
            $sincePropsRev
        );
    }

    // ------------------------------------------------------------------
    // 现场环节游标推进
    // ------------------------------------------------------------------

    /**
     * @notes 校验并定位目标现场环节（sceneNo=0 允许复位，否则必须命中现有环节）
     * @return array{current_live_scene_no:int,current_scene:?array,next_scene:?array}
     */
    public static function resolveValidSceneTarget(array $scenes, int $sceneNo): array
    {
        if ($sceneNo < 0) {
            throw new \RuntimeException('目标环节编号非法');
        }

        $currentScene = null;
        $nextScene = null;
        foreach ($scenes as $scene) {
            if (!is_array($scene)) {
                continue;
            }
            $no = (int)($scene['scene_no'] ?? 0);
            if ($no === $sceneNo) {
                $currentScene = $scene;
                continue;
            }
            if ($no > $sceneNo && ($nextScene === null || $no < (int)$nextScene['scene_no'])) {
                $nextScene = $scene;
            }
        }

        if ($sceneNo > 0 && $currentScene === null) {
            throw new \RuntimeException('目标环节不存在');
        }

        return [
            'current_live_scene_no' => $sceneNo,
            'current_scene' => $currentScene,
            'next_scene' => $nextScene,
        ];
    }

    /**
     * @notes 推进最新仪式流程的现场环节游标
     * @return array{current_live_scene_no:int,current_scene:?array,next_scene:?array}
     */
    public static function advanceLiveScene(int $workspaceId, int $sceneNo, int $expectedVersionNo): array
    {
        return Db::transaction(static function () use ($workspaceId, $sceneNo, $expectedVersionNo): array {
            $workspaceModel = OrderWeddingWorkspace::where('id', $workspaceId)->lock(true)->find();
            if (!$workspaceModel) {
                throw new \RuntimeException('婚礼协同主舱不存在');
            }

            $programRow = WeddingWorkspaceService::resolveExecutionProgramRow($workspaceId, $workspaceModel->toArray());
            if (!$programRow) {
                throw new \RuntimeException('仪式流程尚未发布执行版本');
            }

            if ($expectedVersionNo !== (int)$programRow['version_no']) {
                throw new \RuntimeException('现场执行版本已变更，请暂停推进并刷新核对');
            }
            $programDto = OrderCeremonyProgram::formatRow($programRow);
            $scenes = self::flattenScenes($programDto);

            // 先校验目标环节合法性，不合法直接抛异常，绝不写入数据库
            $resolved = self::resolveValidSceneTarget($scenes, $sceneNo);

            OrderCeremonyProgram::where('id', (int)$programRow['id'])->update([
                'current_live_scene_no' => $resolved['current_live_scene_no'],
                'update_time' => time(),
            ]);
            OrderWeddingWorkspace::bumpRevision($workspaceId, 'program_rev');

            return $resolved;
        });
    }

    /**
     * @notes 服务人员鉴权的游标推进包装
     */
    public static function advanceLiveSceneByStaff(
        int $orderId,
        int $sceneNo,
        int $staffId,
        int $expectedVersionNo,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffId, $isPlatformAdmin);
        return self::advanceLiveScene((int)$context['workspace']['id'], $sceneNo, $expectedVersionNo);
    }

    /**
     * @notes 场控口令鉴权的游标推进包装
     */
    public static function advanceLiveSceneByPadCode(string $padCode, int $sceneNo, int $expectedVersionNo): array
    {
        $workspaceModel = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode);
        return self::advanceLiveScene((int)$workspaceModel->id, $sceneNo, $expectedVersionNo);
    }

    // ------------------------------------------------------------------
    // 贵重道具点收 / 归还留痕
    // ------------------------------------------------------------------

    /**
     * @notes 更新贵重道具交接留痕
     */
    public static function updatePropHandover(
        int $workspaceId,
        int $propId,
        string $action,
        int $operatorStaffId,
        string $returnedToName = ''
    ): array {
        $item = OrderMaterialProp::where('workspace_id', $workspaceId)->where('id', $propId)->find();
        if (!$item) {
            throw new \RuntimeException('物资道具不存在或已删除');
        }

        $now = time();
        $action = trim($action);

        if ($action === 'receive') {
            OrderMaterialProp::where('id', $propId)->update([
                'handover_status' => OrderMaterialProp::HANDOVER_DIRECTOR_RECEIVED,
                'received_by_staff_id' => max(0, $operatorStaffId),
                'received_at' => $now,
                'update_time' => $now,
            ]);
        } elseif ($action === 'return') {
            $returnedToName = trim($returnedToName);
            if ($returnedToName === '') {
                throw new \RuntimeException('请填写道具签收人姓名');
            }
            OrderMaterialProp::where('id', $propId)->update([
                'handover_status' => OrderMaterialProp::HANDOVER_RETURNED,
                'returned_to_name' => $returnedToName,
                'returned_at' => $now,
                'update_time' => $now,
            ]);
        } elseif ($action === 'reset') {
            OrderMaterialProp::where('id', $propId)->update([
                'handover_status' => OrderMaterialProp::HANDOVER_WITH_KEEPER,
                'received_by_staff_id' => 0,
                'received_at' => 0,
                'returned_to_name' => '',
                'returned_at' => 0,
                'update_time' => $now,
            ]);
        } else {
            throw new \RuntimeException('道具交接动作参数错误');
        }

        OrderWeddingWorkspace::bumpRevision($workspaceId, 'props_rev');

        $fresh = OrderMaterialProp::where('id', $propId)->find();

        return [
            'item' => OrderMaterialProp::formatRow($fresh ? $fresh->toArray() : $item->toArray()),
            'materials' => WeddingTimelineService::listMaterials($workspaceId),
        ];
    }

    /**
     * @notes 服务人员鉴权的道具交接包装
     */
    public static function updatePropHandoverByStaff(
        int $orderId,
        int $propId,
        string $action,
        int $staffId,
        string $returnedToName = '',
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffId, $isPlatformAdmin);
        return self::updatePropHandover(
            (int)$context['workspace']['id'],
            $propId,
            $action,
            $staffId,
            $returnedToName
        );
    }

    /**
     * @notes 场控口令鉴权的道具交接包装
     */
    public static function updatePropHandoverByPadCode(
        string $padCode,
        int $propId,
        string $action,
        string $returnedToName = ''
    ): array {
        $workspaceModel = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode);
        return self::updatePropHandover((int)$workspaceModel->id, $propId, $action, 0, $returnedToName);
    }

    // ------------------------------------------------------------------
    // 8 位场控口令
    // ------------------------------------------------------------------

    /**
     * @notes 生成有效期为 1~72 小时的唯一 8 位场控口令
     */
    public static function generatePadCode(
        int $orderId,
        int $operatorStaffId,
        bool $isPlatformAdmin = false,
        int $ttlHours = 24
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $ttlHours = max(self::PAD_CODE_TTL_MIN, min(self::PAD_CODE_TTL_MAX, $ttlHours));
        $code = self::generateUniquePadCode($workspaceId);
        $expireAt = time() + $ttlHours * 3600;
        $now = time();

        OrderWeddingWorkspace::where('id', $workspaceId)->update([
            'pad_console_code' => $code,
            'pad_console_expire_at' => $expireAt,
            'update_time' => $now,
        ]);

        return [
            'pad_console_code' => $code,
            'pad_console_expire_at' => $expireAt,
            'web_path' => self::SOUNDPAD_WEB_PATH . '?code=' . $code,
        ];
    }

    // ------------------------------------------------------------------
    // 《婚礼声音纪念卡》
    // ------------------------------------------------------------------

    /**
     * @notes 决策 A3：订单完成自动生成声音纪念卡待发草稿
     */
    public static function onOrderCompleted(int $orderId): void
    {
        $workspace = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if (!$workspace) {
            return;
        }

        OrderWeddingWorkspace::where('id', (int)$workspace->id)
            ->where('memorial_status', OrderWeddingWorkspace::MEMORIAL_NONE)
            ->update([
                'memorial_status' => OrderWeddingWorkspace::MEMORIAL_DRAFT,
                'update_time' => time(),
            ]);
    }

    /**
     * @notes 保存现场美照（最多 9 张），未开始制作时自动进入草稿
     */
    public static function saveMemorialPhotos(
        int $orderId,
        array $photos,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $normalized = [];
        foreach ($photos as $photo) {
            $value = trim((string)$photo);
            if ($value === '') {
                continue;
            }
            $normalized[] = FileService::setFileUrl($value);
            if (count($normalized) >= self::MEMORIAL_PHOTO_LIMIT) {
                break;
            }
        }

        $updates = [
            'memorial_photos_json' => self::encodeJson($normalized),
            'update_time' => time(),
        ];
        if ((string)$context['workspace']['memorial_status'] === OrderWeddingWorkspace::MEMORIAL_NONE) {
            $updates['memorial_status'] = OrderWeddingWorkspace::MEMORIAL_DRAFT;
        }

        OrderWeddingWorkspace::where('id', $workspaceId)->update($updates);
        $fresh = OrderWeddingWorkspace::where('id', $workspaceId)->find();

        return [
            'workspace' => OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $context['workspace']),
        ];
    }

    /**
     * @notes 点亮发布《婚礼声音纪念卡》
     */
    public static function publishMemorialCard(int $orderId, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];
        $now = time();

        OrderWeddingWorkspace::where('id', $workspaceId)->update([
            'memorial_status' => OrderWeddingWorkspace::MEMORIAL_PUBLISHED,
            'memorial_published_at' => $now,
            'update_time' => $now,
        ]);

        $fresh = OrderWeddingWorkspace::where('id', $workspaceId)->find();

        return [
            'workspace' => OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $context['workspace']),
            'share_path' => self::MEMORIAL_CARD_PAGE . '?token=' . (string)$context['workspace']['couple_share_token'],
        ];
    }

    /**
     * @notes 读取脱敏声音纪念卡（严禁暴露避讳红线 / 督导指令 / 订单价格）
     */
    public static function getMemorialCardPublic(?string $shareToken, int $viewerUserId = 0, int $orderId = 0): array
    {
        $workspaceModel = WeddingWorkspaceService::resolveCoupleWorkspace($shareToken, $viewerUserId, $orderId);
        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());
        $workspaceId = (int)$workspace['id'];
        $orderId = (int)$workspace['order_id'];

        $status = (string)$workspace['memorial_status'];
        if ($status !== OrderWeddingWorkspace::MEMORIAL_PUBLISHED && !self::isInternalPreviewer($viewerUserId, $orderId)) {
            throw new \RuntimeException('婚礼声音纪念卡正在精心制作中，请稍后再来');
        }

        $orderModel = Order::find($orderId);
        if (!$orderModel) {
            throw new \RuntimeException('订单不存在');
        }
        $order = $orderModel->toArray();

        $programRow = WeddingWorkspaceService::resolveMemorialProgramRow($workspaceId, $workspace);
        $program = $programRow ? OrderCeremonyProgram::formatRow($programRow) : null;

        $groomName = (string)$workspace['groom_name'];
        $brideName = (string)$workspace['bride_name'];

        $chapters = [];
        if ($program !== null) {
            foreach ((array)$program['acts'] as $act) {
                if (!is_array($act)) {
                    continue;
                }
                $tracks = [];
                foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $scenes = [];
                    foreach ((array)($block['scenes'] ?? []) as $scene) {
                        if (!is_array($scene)) {
                            continue;
                        }
                        $scenes[] = [
                            'scene_no' => (int)($scene['scene_no'] ?? 0),
                            'title' => (string)($scene['title'] ?? ''),
                            'cue_sec' => (int)($scene['cue_sec'] ?? 0),
                            'cue_button_label' => (string)($scene['cue_button_label'] ?? ''),
                            'mood_image_url' => (string)($scene['mood_image_url'] ?? ''),
                        ];
                    }
                    $tracks[] = [
                        'track_title' => (string)($block['track_title'] ?? ''),
                        'audio_url' => (string)($block['audio_url'] ?? ''),
                        'scenes' => $scenes,
                    ];
                }
                $chapters[] = [
                    'act_code' => (string)($act['act_code'] ?? 'act1'),
                    'act_title' => (string)($act['act_title'] ?? ''),
                    'tracks' => $tracks,
                ];
            }
        }

        $photos = (array)$workspace['memorial_photos'];
        if (empty($photos)) {
            $photos = self::fallbackMoodPhotos($program);
        }

        $crewCards = [];
        foreach (WeddingWorkspaceAccessService::resolveRole(0, $orderId)['crew_members'] as $member) {
            $role = (string)($member['role'] ?? 'mc');
            $staffId = (int)($member['staff_id'] ?? 0);
            $crewCards[] = [
                'staff_id' => $staffId,
                'name' => (string)($member['name'] ?? ''),
                'avatar' => (string)($member['avatar'] ?? ''),
                'category_name' => (string)($member['category_name'] ?? ''),
                'role' => $role,
                'role_label' => self::CREW_ROLE_LABELS[$role] ?? '主持人',
                'profile_path' => '/packages/pkg-catalog/pages/staff-detail/staff-detail?id=' . $staffId,
            ];
        }

        $coupleNames = trim($groomName . ' & ' . $brideName, ' &');

        return [
            'workspace_id' => $workspaceId,
            'status' => $status,
            'published_at' => (int)$workspace['memorial_published_at'],
            'couple_names' => $coupleNames,
            'groom_name' => $groomName,
            'bride_name' => $brideName,
            'service_date' => (string)($order['service_date'] ?? ''),
            'venue_name' => (string)($order['service_address'] ?? ''),
            'photos' => array_values($photos),
            'chapters' => $chapters,
            'crew_cards' => $crewCards,
            'couple_share_token' => (string)$workspace['couple_share_token'],
        ];
    }

    // ------------------------------------------------------------------
    // 高光仪式组合反存个人母版
    // ------------------------------------------------------------------

    /**
     * @notes 将本场仪式流程反存为母版：新人姓名反向还原为变量占位符
     */
    public static function saveProgramAsPersonalTemplate(
        int $orderId,
        string $tplName,
        string $styleTag,
        int $operatorStaffId,
        bool $isPlatformAdmin = false
    ): array {
        $tplName = trim($tplName);
        if ($tplName === '') {
            throw new \RuntimeException('请填写母版名称');
        }

        $context = WeddingWorkspaceService::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $program = $context['program'];
        if ($program === null) {
            throw new \RuntimeException('仪式流程尚未编排');
        }

        $workspace = $context['workspace'];
        $replaceMap = [];
        foreach ([
            'groom_name' => (string)$workspace['groom_name'],
            'bride_name' => (string)$workspace['bride_name'],
            'groom_parents' => (string)$workspace['groom_parents'],
            'bride_parents' => (string)$workspace['bride_parents'],
        ] as $key => $value) {
            $value = trim($value);
            if ($value !== '') {
                $replaceMap[$value] = '{' . $key . '}';
            }
        }
        // 长名称优先替换，避免子串被提前覆盖
        uksort($replaceMap, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $acts = self::replaceValuesRecursively((array)$program['acts'], $replaceMap);
        $schema = [];
        foreach ($acts as $act) {
            if (!is_array($act)) {
                continue;
            }
            $blockTitles = [];
            foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                foreach ((array)($block['scenes'] ?? []) as $scene) {
                    if (!is_array($scene)) {
                        continue;
                    }
                    $title = trim((string)($scene['title'] ?? ''));
                    if ($title !== '' && !in_array($title, $blockTitles, true)) {
                        $blockTitles[] = $title;
                    }
                }
            }
            if (empty($blockTitles)) {
                continue;
            }
            $schema[] = [
                'act_code' => (string)($act['act_code'] ?? 'act1'),
                'act_title' => (string)($act['act_title'] ?? ''),
                'block_titles' => $blockTitles,
            ];
        }
        if (empty($schema)) {
            throw new \RuntimeException('仪式流程未匹配到可用环节');
        }

        $ownerType = $isPlatformAdmin ? StaffCeremonyFlowTpl::OWNER_PLATFORM : StaffCeremonyFlowTpl::OWNER_STAFF;
        $ownerStaffId = $isPlatformAdmin ? 0 : $operatorStaffId;

        $template = WeddingArsenalService::saveFlowTpl([
            'tpl_name' => $tplName,
            'style_tag' => trim($styleTag),
            'acts_schema' => $schema,
            'status' => 1,
        ], $ownerType, $ownerStaffId);

        return ['template' => $template];
    }

    // ------------------------------------------------------------------
    // 现场同步修订号判定（纯静态、无库可单测）
    // ------------------------------------------------------------------

    /**
     * @notes 解析现场轻量同步差异判定：按单调修订号（新协议）或旧时间戳（降级）决定是否下发增量区块
     * @param array $currentRevs 当前修订号 ['program_rev'=>int,'timeline_rev'=>int,'props_rev'=>int]
     * @param array $sinceRevs 客户端传入修订号（允许 null 表示未传 / 旧客户端，允许 0 表示初始空列表基线）
     * @param array $currentTimestamps 当前时间戳水位 ['program_updated_at'=>int,'timeline_updated_at'=>int,'props_updated_at'=>int]
     * @param array $sinceTimestamps 客户端传入时间戳水位
     * @param bool $useRevisions 是否启用修订号协议（由 hasRevisionColumns 决定）
     * @return array{send_timeline:bool,send_props:bool,program_changed:bool}
     */
    public static function resolveSyncDiffDecision(
        array $currentRevs,
        array $sinceRevs,
        array $currentTimestamps,
        array $sinceTimestamps,
        bool $useRevisions
    ): array {
        $curProg = max(0, (int)($currentRevs['program_rev'] ?? 0));
        $curTime = max(0, (int)($currentRevs['timeline_rev'] ?? 0));
        $curProps = max(0, (int)($currentRevs['props_rev'] ?? 0));

        $sinceProg = isset($sinceRevs['program_rev']) && $sinceRevs['program_rev'] !== null
            ? (int)$sinceRevs['program_rev'] : null;
        $sinceTime = isset($sinceRevs['timeline_rev']) && $sinceRevs['timeline_rev'] !== null
            ? (int)$sinceRevs['timeline_rev'] : null;
        $sinceProps = isset($sinceRevs['props_rev']) && $sinceRevs['props_rev'] !== null
            ? (int)$sinceRevs['props_rev'] : null;

        $curProgAt = max(0, (int)($currentTimestamps['program_updated_at'] ?? 0));
        $curTimeAt = max(0, (int)($currentTimestamps['timeline_updated_at'] ?? 0));
        $curPropsAt = max(0, (int)($currentTimestamps['props_updated_at'] ?? 0));

        $sinceProgAt = max(0, (int)($sinceTimestamps['program_updated_at'] ?? 0));
        $sinceTimeAt = max(0, (int)($sinceTimestamps['timeline_updated_at'] ?? 0));
        $sincePropsAt = max(0, (int)($sinceTimestamps['props_updated_at'] ?? 0));

        // timeline 判定
        if ($useRevisions && $sinceTime !== null && $sinceTime >= 0) {
            $sendTimeline = ($curTime !== $sinceTime);
        } else {
            $sendTimeline = ($sinceTimeAt > 0 && $curTimeAt > $sinceTimeAt);
        }

        // props 判定（与 timeline 完全对称）
        if ($useRevisions && $sinceProps !== null && $sinceProps >= 0) {
            $sendProps = ($curProps !== $sinceProps);
        } else {
            $sendProps = ($sincePropsAt > 0 && $curPropsAt > $sincePropsAt);
        }

        // program_changed 判定
        if ($useRevisions && $sinceProg !== null && $sinceProg >= 0) {
            $programChanged = ($curProg !== $sinceProg);
        } else {
            $programChanged = ($sinceProgAt > 0 && $curProgAt > $sinceProgAt);
        }

        return [
            'send_timeline' => $sendTimeline,
            'send_props' => $sendProps,
            'program_changed' => $programChanged,
        ];
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    /**
     * @notes 组装作战台快照（服务人员与场控口令同源）
     */
    private static function assembleSnapshot(
        array $workspace,
        array $order,
        array $roleContext,
        ?array $program
    ): array {
        $programDto = $program !== null && isset($program['acts']) ? $program : null;
        $scenesFlat = [];
        $audioManifest = [];

        if ($programDto !== null) {
            foreach ((array)$programDto['acts'] as $act) {
                if (!is_array($act)) {
                    continue;
                }
                $actCode = (string)($act['act_code'] ?? 'act1');
                $actTitle = (string)($act['act_title'] ?? '');

                foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $trackId = (int)($block['track_id'] ?? 0);
                    $trackTitle = (string)($block['track_title'] ?? '');
                    $audioUrl = (string)($block['audio_url'] ?? '');

                    if ($audioUrl !== '' && !isset($audioManifest[$audioUrl])) {
                        $audioManifest[$audioUrl] = [
                            'track_id' => $trackId,
                            'track_title' => $trackTitle,
                            'audio_url' => $audioUrl,
                        ];
                    }

                    foreach ((array)($block['scenes'] ?? []) as $scene) {
                        if (!is_array($scene)) {
                            continue;
                        }
                        $scenesFlat[] = [
                            'scene_no' => (int)($scene['scene_no'] ?? 0),
                            'title' => (string)($scene['title'] ?? ''),
                            'action_prompt' => (string)($scene['action_prompt'] ?? ''),
                            'cue_sec' => (int)($scene['cue_sec'] ?? 0),
                            'cue_button_label' => (string)($scene['cue_button_label'] ?? ''),
                            'mood_image_url' => (string)($scene['mood_image_url'] ?? ''),
                            'mc_design' => (string)($scene['mc_design'] ?? ''),
                            'director_cue' => (array)($scene['director_cue'] ?? []),
                            'confirm_status' => (string)($scene['confirm_status'] ?? ''),
                            'act_code' => $actCode,
                            'act_title' => $actTitle,
                            'track_id' => $trackId,
                            'track_title' => $trackTitle,
                            'audio_url' => $audioUrl,
                            'start_sec' => (int)($block['start_sec'] ?? 0),
                        ];
                    }
                }
            }
        }

        usort($scenesFlat, static fn (array $a, array $b): int => $a['scene_no'] <=> $b['scene_no']);

        $expireAt = (int)$workspace['pad_console_expire_at'];
        $workspaceId = (int)$workspace['id'];
        $versions = self::computeLiveVersions($workspaceId, $workspace, $programDto);

        return [
            'workspace' => $workspace,
            'order' => [
                'id' => (int)($order['id'] ?? 0),
                'order_sn' => (string)($order['order_sn'] ?? ''),
                'service_date' => (string)($order['service_date'] ?? ''),
                'service_address' => (string)($order['service_address'] ?? ''),
                'order_status' => (int)($order['order_status'] ?? 0),
                'order_status_text' => (string)($order['order_status_text'] ?? ''),
            ],
            'role_context' => [
                'default_role' => (string)($roleContext['default_role'] ?? 'mc'),
                'can_switch_roles' => true,
                'is_lead' => (bool)($roleContext['is_lead'] ?? false),
                'crew_members' => (array)($roleContext['crew_members'] ?? []),
            ],
            'program' => $programDto,
            'scenes_flat' => $scenesFlat,
            'offline_audio_manifest' => array_values($audioManifest),
            'timeline' => WeddingTimelineService::listTimeline($workspaceId),
            'materials' => WeddingTimelineService::listMaterials($workspaceId),
            'speeches' => self::buildSpeechesWithFallback($workspaceId, $workspace, $order),
            'pad_console' => [
                'code' => (string)$workspace['pad_console_code'],
                'expire_at' => $expireAt,
                'is_active' => (string)$workspace['pad_console_code'] !== '' && $expireAt > time(),
            ],
            'live_versions' => $versions,
            'stage_brief' => [
                'groom_name' => (string)($workspace['groom_name'] ?? ''),
                'groom_pinyin' => (string)($workspace['groom_pinyin'] ?? ''),
                'bride_name' => (string)($workspace['bride_name'] ?? ''),
                'bride_pinyin' => (string)($workspace['bride_pinyin'] ?? ''),
                'taboo_alerts' => (array)($workspace['taboo_alerts'] ?? []),
                'vip_titles' => (array)($workspace['vip_titles'] ?? []),
            ],
        ];
    }

    /**
     * @notes 计算现场同源三区块版本时间戳（props_updated_at 可复用预聚合结果避免重复查道具表）
     */
    private static function computeLiveVersions(
        int $workspaceId,
        array $workspace,
        ?array $programDto = null,
        ?int $precomputedPropsUpdatedAt = null
    ): array {
        if ($programDto === null) {
            $executionRow = WeddingWorkspaceService::resolveExecutionProgramRow($workspaceId, $workspace);
            $programDto = $executionRow !== null ? OrderCeremonyProgram::formatRow($executionRow) : null;
        }
        $programUpdatedAt = $programDto !== null
            ? (int)($programDto['update_time'] ?? 0)
            : 0;

        $timelineUpdatedAt = (int)(OrderDayTimeline::where('workspace_id', $workspaceId)->max('update_time') ?: 0);
        $propsUpdatedAt = $precomputedPropsUpdatedAt !== null
            ? $precomputedPropsUpdatedAt
            : (int)(OrderMaterialProp::where('workspace_id', $workspaceId)->max('update_time') ?: 0);

        return [
            'program_rev' => (int)($workspace['program_rev'] ?? 0),
            'timeline_rev' => (int)($workspace['timeline_rev'] ?? 0),
            'props_rev' => (int)($workspace['props_rev'] ?? 0),
            'program_updated_at' => $programUpdatedAt,
            'timeline_updated_at' => $timelineUpdatedAt,
            'props_updated_at' => $propsUpdatedAt,
            'server_time' => time(),
        ];
    }

    /**
     * @notes 纯静态格式化道具聚合行（对 null / 空表 / 字符串数字 / 负值全部安全兜底）
     */
    public static function normalizePropsSummaryRow(?array $row): array
    {
        $row = $row ?? [];
        return [
            'props_updated_at' => max(0, (int)($row['max_update_time'] ?? 0)),
            'critical_count' => max(0, (int)($row['critical_count'] ?? 0)),
            'received_count' => max(0, (int)($row['received_count'] ?? 0)),
            'returned_count' => max(0, (int)($row['returned_count'] ?? 0)),
        ];
    }

    /**
     * @notes 用 1 条条件聚合 SQL 合并原 max(update_time) + 3 次 count()（自动继承 SoftDelete 过滤）
     */
    private static function queryPropsSummary(int $workspaceId): array
    {
        $received = OrderMaterialProp::HANDOVER_DIRECTOR_RECEIVED;
        $returned = OrderMaterialProp::HANDOVER_RETURNED;
        foreach ([$received, $returned] as $status) {
            if (preg_match('/^[a-z_]+$/', (string)$status) !== 1) {
                throw new \RuntimeException('道具交接状态常量非法');
            }
        }

        $row = OrderMaterialProp::where('workspace_id', $workspaceId)
            ->fieldRaw('COALESCE(MAX(update_time), 0) AS max_update_time')
            ->fieldRaw('COALESCE(SUM(CASE WHEN is_critical_prop = 1 THEN 1 ELSE 0 END), 0) AS critical_count')
            ->fieldRaw("COALESCE(SUM(CASE WHEN is_critical_prop = 1 AND handover_status = '{$received}' THEN 1 ELSE 0 END), 0) AS received_count")
            ->fieldRaw("COALESCE(SUM(CASE WHEN is_critical_prop = 1 AND handover_status = '{$returned}' THEN 1 ELSE 0 END), 0) AS returned_count")
            ->find();

        return self::normalizePropsSummaryRow($row ? $row->toArray() : null);
    }

    /**
     * @notes 组装现场轻量同步心跳载荷（按需携带增量区块）
     */
    private static function assembleLiveState(
        array $workspace,
        int $sinceTimelineAt,
        int $sincePropsAt,
        ?int $sinceProgramRev = null,
        ?int $sinceTimelineRev = null,
        ?int $sincePropsRev = null
    ): array {
        $workspaceId = (int)$workspace['id'];
        $programRow = WeddingWorkspaceService::resolveExecutionProgramRow($workspaceId, $workspace);
        $programDto = $programRow ? OrderCeremonyProgram::formatRow($programRow) : null;
        $propsStats = self::queryPropsSummary($workspaceId);
        $versions = self::computeLiveVersions($workspaceId, $workspace, $programDto, $propsStats['props_updated_at']);

        $undoneDelay = (int)(OrderDayTimeline::where('workspace_id', $workspaceId)
            ->where('is_done', 0)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->value('delay_offset_min') ?: 0);

        $criticalTotal = $propsStats['critical_count'];
        $receivedCount = $propsStats['received_count'];
        $returnedCount = $propsStats['returned_count'];

        $diff = self::resolveSyncDiffDecision(
            [
                'program_rev' => (int)$versions['program_rev'],
                'timeline_rev' => (int)$versions['timeline_rev'],
                'props_rev' => (int)$versions['props_rev'],
            ],
            [
                'program_rev' => $sinceProgramRev,
                'timeline_rev' => $sinceTimelineRev,
                'props_rev' => $sincePropsRev,
            ],
            [
                'program_updated_at' => $versions['program_updated_at'],
                'timeline_updated_at' => $versions['timeline_updated_at'],
                'props_updated_at' => $versions['props_updated_at'],
            ],
            [
                'program_updated_at' => 0,
                'timeline_updated_at' => $sinceTimelineAt,
                'props_updated_at' => $sincePropsAt,
            ],
            OrderWeddingWorkspace::hasRevisionColumns()
        );

        $payload = [
            'current_live_scene_no' => $programDto ? (int)$programDto['current_live_scene_no'] : 0,
            'program_updated_at' => $versions['program_updated_at'],
            'timeline_updated_at' => $versions['timeline_updated_at'],
            'props_updated_at' => $versions['props_updated_at'],
            'program_rev' => (int)$versions['program_rev'],
            'timeline_rev' => (int)$versions['timeline_rev'],
            'props_rev' => (int)$versions['props_rev'],
            'execution_version' => (int)($programDto['version_no'] ?? 0),
            'program_changed' => (bool)$diff['program_changed'],
            'timeline_delay_min' => $undoneDelay,
            'props_summary' => [
                'critical_count' => $criticalTotal,
                'received_count' => $receivedCount,
                'returned_count' => $returnedCount,
            ],
            'server_time' => $versions['server_time'],
        ];

        if ($diff['send_timeline']) {
            $payload['timeline'] = WeddingTimelineService::listTimeline($workspaceId);
        }
        if ($diff['send_props']) {
            $payload['materials'] = WeddingTimelineService::listMaterials($workspaceId);
        }

        return $payload;
    }

    /**
     * @notes 致辞提报 + 誓言 / 父母致辞兜底正文
     */
    private static function buildSpeechesWithFallback(int $workspaceId, array $workspace, array $order): array
    {
        $speeches = WeddingTimelineService::listSpeeches($workspaceId);

        $vars = [
            'groom_name' => (string)$workspace['groom_name'],
            'bride_name' => (string)$workspace['bride_name'],
            'groom_parents' => (string)$workspace['groom_parents'],
            'bride_parents' => (string)$workspace['bride_parents'],
            'service_date' => (string)($order['service_date'] ?? ''),
            'venue_name' => (string)($order['service_address'] ?? ''),
        ];

        $fallbackByRole = [];
        foreach ((array)($speeches['speech_samples'] ?? []) as $sample) {
            $role = trim((string)($sample['module_key'] ?? ''));
            if ($role === '' || isset($fallbackByRole[$role])) {
                continue;
            }
            $content = (string)($sample['content']['content_text'] ?? '');
            if (trim($content) !== '') {
                $fallbackByRole[$role] = WeddingArsenalService::renderVariables($content, $vars);
            }
        }

        foreach ((array)($speeches['submissions'] ?? []) as $index => $submission) {
            $role = (string)($submission['speech_role'] ?? '');
            $speeches['submissions'][$index]['fallback_content'] = $fallbackByRole[$role] ?? '';
        }

        return $speeches;
    }

    /**
     * @notes 扁平化全部场景（按 scene_no 升序）
     */
    private static function flattenScenes(array $program): array
    {
        $scenes = [];
        foreach ((array)($program['acts'] ?? []) as $act) {
            if (!is_array($act)) {
                continue;
            }
            foreach ((array)($act['audio_blocks'] ?? []) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                foreach ((array)($block['scenes'] ?? []) as $scene) {
                    if (is_array($scene)) {
                        $scenes[] = $scene;
                    }
                }
            }
        }
        usort($scenes, static fn (array $a, array $b): int => (int)$a['scene_no'] <=> (int)$b['scene_no']);
        return $scenes;
    }

    /**
     * @notes 声音纪念卡照片兜底：取仪式场景情绪图去重
     */
    private static function fallbackMoodPhotos(?array $program): array
    {
        if ($program === null) {
            return [];
        }

        $photos = [];
        foreach (self::flattenScenes($program) as $scene) {
            $url = trim((string)($scene['mood_image_url'] ?? ''));
            if ($url !== '' && !in_array($url, $photos, true)) {
                $photos[] = $url;
            }
            if (count($photos) >= self::MEMORIAL_PHOTO_LIMIT) {
                break;
            }
        }
        return $photos;
    }

    /**
     * @notes 递归反向替换新人信息为变量占位符
     */
    private static function replaceValuesRecursively($value, array $replaceMap)
    {
        if (empty($replaceMap)) {
            return $value;
        }
        if (is_string($value)) {
            foreach ($replaceMap as $raw => $placeholder) {
                $value = str_replace((string)$raw, $placeholder, $value);
            }
            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::replaceValuesRecursively($item, $replaceMap);
            }
        }
        return $value;
    }

    /**
     * @notes 是否为内部预览者（本单关联服务人员或平台管理员）
     */
    private static function isInternalPreviewer(int $viewerUserId, int $orderId): bool
    {
        if ($viewerUserId <= 0 || $orderId <= 0) {
            return false;
        }

        $staffId = StaffService::getStaffIdByUserId($viewerUserId);
        if ($staffId > 0 && (bool)WeddingWorkspaceAccessService::resolveRole($staffId, $orderId)['allowed']) {
            return true;
        }

        $admin = Admin::where('user_id', $viewerUserId)->where('disable', 0)->find();
        return $admin !== null && (int)$admin->root === 1;
    }

    /**
     * @notes 生成全场唯一的 8 位场控口令
     */
    private static function generateUniquePadCode(int $workspaceId): string
    {
        for ($i = 0; $i < 20; $i++) {
            $code = OrderWeddingWorkspace::generatePadCode();
            $exists = Db::name('order_wedding_workspace')
                ->where('pad_console_code', $code)
                ->where('id', '<>', $workspaceId)
                ->count();
            if ((int)$exists === 0) {
                return $code;
            }
        }
        throw new \RuntimeException('场控口令生成失败，请稍后重试');
    }

    /**
     * @notes 订单基础信息（作战台不输出财务字段）
     */
    private static function formatOrderBasic(array $order): array
    {
        return [
            'id' => (int)($order['id'] ?? 0),
            'order_sn' => (string)($order['order_sn'] ?? ''),
            'service_date' => (string)($order['service_date'] ?? ''),
            'service_address' => (string)($order['service_address'] ?? ''),
            'order_status' => (int)($order['order_status'] ?? 0),
            'order_status_text' => Order::getStatusText((int)($order['order_status'] ?? 0)),
        ];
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
