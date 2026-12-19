<?php
// +----------------------------------------------------------------------
// | 婚庆服务预约系统 - 订单婚礼协同主舱与仪式装配服务
// +----------------------------------------------------------------------

declare(strict_types=1);

namespace app\common\service;

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\questionnaire\CoupleQuestionnaireAnswer;
use app\common\model\questionnaire\CoupleQuestionnaireTask;
use app\common\model\staff\Staff;
use app\common\model\user\User;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderDayTimeline;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderWeddingCollaborator;
use app\common\model\wedding\OrderSpeechSubmission;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\model\wedding\StaffCeremonyBlockTpl;
use app\common\model\wedding\StaffCeremonyFlowTpl;
use app\common\model\wedding\StaffMusicTrack;
use think\facade\Db;

/**
 * 一单一舱：订单婚礼协同主舱与仪式编排
 *
 * 纯确定性驱动（零 AI）：问卷信息与避讳红线吸取、60 秒母版装配、
 * 听觉彩排发布、新人自助换歌与签署锁定终版。
 *
 * Class WeddingWorkspaceService
 * @package app\common\service
 */
class WeddingWorkspaceService
{
    private const CREW_ROLE_LABELS = [
        'mc' => '主持人',
        'butler' => '管家',
        'director' => '督导',
    ];

    private const KIN_SHARE_ROLES = [
        'parents' => '父母',
        'car_captain' => '车队队长',
        'bridesmaid' => '伴娘',
        'chief' => '亲友总协调',
    ];

    private const CEREMONY_STATUS_LABELS = [
        OrderWeddingWorkspace::CEREMONY_DRAFT => '草稿',
        OrderWeddingWorkspace::CEREMONY_PUBLISHED => '已发布待确认',
        OrderWeddingWorkspace::CEREMONY_CONFIRMED => '新人已确认',
    ];

    private const MEMORIAL_STATUS_LABELS = [
        OrderWeddingWorkspace::MEMORIAL_NONE => '未创建',
        OrderWeddingWorkspace::MEMORIAL_DRAFT => '编辑中',
        OrderWeddingWorkspace::MEMORIAL_PUBLISHED => '已点亮',
    ];

    private const REHEARSAL_PAGE = '/packages/pkg-wedding/pages/audio-rehearsal/audio-rehearsal';
    private const KIN_CARD_PAGE = '/packages/pkg-wedding/pages/kin-role-card/kin-role-card';
    private const MEMORIAL_CARD_PAGE = '/packages/pkg-wedding/pages/memorial-card/memorial-card';
    private const PC_PREP_WEB_PATH = '/pc/wedding-prep';

    // ------------------------------------------------------------------
    // 订单列表与问卷吸取
    // ------------------------------------------------------------------

    /**
     * @notes 服务人员 / 平台管理员可访问的订单列表（薄委托查询子服务，保持对外方法签名 100% 向后兼容）
     */
    public static function listAccessibleOrders(int $staffId, bool $isPlatformAdmin, array $filters = []): array
    {
        return WeddingWorkspaceQueryService::listAccessibleOrders($staffId, $isPlatformAdmin, $filters);
    }

    /**
     * @notes 从订单最新已提交问卷中确定性吸取新人信息与避讳红线
     */
    public static function extractQuestionnaireSignals(int $orderId): array
    {
        $empty = [
            'task_id' => 0,
            'groom_name' => '',
            'bride_name' => '',
            'groom_parents' => '',
            'bride_parents' => '',
            'taboo_alerts' => [],
            'raw_answers' => [],
        ];
        if ($orderId <= 0) {
            return $empty;
        }

        // V11 第三期：优先读取结构化婚礼档案 SSOT（la_wedding_profile），彻底摆脱正则猜题
        $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder($orderId);
        if ($weddingId > 0) {
            $profile = WeddingDeliveryService::getProfile($weddingId);
            if (
                !empty($profile)
                && (
                    (string)($profile['groom_name'] ?? '') !== ''
                    || (string)($profile['bride_name'] ?? '') !== ''
                    || (string)($profile['groom_parents'] ?? '') !== ''
                    || (string)($profile['bride_parents'] ?? '') !== ''
                    || !empty($profile['taboo_alerts'])
                )
            ) {
                $structuredTaboos = [];
                foreach ((array)($profile['taboo_alerts'] ?? []) as $tb) {
                    if (is_array($tb)) {
                        $structuredTaboos[] = $tb;
                    } elseif (trim((string)$tb) !== '') {
                        $structuredTaboos[] = ['title' => '避讳提醒', 'content' => trim((string)$tb), 'highlight' => true];
                    }
                }
                return [
                    'task_id' => 0,
                    'source' => 'wedding_profile_ssot',
                    'groom_name' => (string)($profile['groom_name'] ?? ''),
                    'bride_name' => (string)($profile['bride_name'] ?? ''),
                    'groom_parents' => (string)($profile['groom_parents'] ?? ''),
                    'bride_parents' => (string)($profile['bride_parents'] ?? ''),
                    'taboo_alerts' => $structuredTaboos,
                    'raw_answers' => [],
                ];
            }
        }

        $task = CoupleQuestionnaireTask::where('order_id', $orderId)
            ->where('status', CoupleQuestionnaireTask::STATUS_SUBMITTED)
            ->whereNull('delete_time')
            ->order('id', 'desc')
            ->find();
        if (!$task) {
            return $empty;
        }

        $answer = CoupleQuestionnaireAnswer::where('task_id', (int)$task->id)
            ->order('id', 'desc')
            ->find();
        if (!$answer) {
            return $empty;
        }

        $questions = is_array($answer->questions_snapshot) && !empty($answer->questions_snapshot)
            ? $answer->questions_snapshot
            : (is_array($task->questions_snapshot) ? $task->questions_snapshot : []);

        $catMap = [];
        foreach ($questions as $question) {
            if (!is_array($question)) {
                continue;
            }
            $category = trim((string)($question['category'] ?? '')) ?: '问卷详情';
            $qId = (string)($question['id'] ?? '');
            $qBankId = (string)($question['bank_id'] ?? '');
            if ($qId !== '') {
                $catMap[$qId] = $category;
            }
            if ($qBankId !== '' && !isset($catMap[$qBankId])) {
                $catMap[$qBankId] = $category;
            }
        }

        $signals = [
            'groom_name' => '',
            'bride_name' => '',
            'groom_parents' => '',
            'bride_parents' => '',
        ];
        $tabooAlerts = [];
        $tabooSeen = [];
        $rawAnswers = [];

        foreach ((is_array($answer->answers) ? $answer->answers : []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rawValue = $row['value'] ?? '';
            $text = is_array($rawValue)
                ? implode('、', array_filter(array_map('strval', $rawValue)))
                : trim((string)$rawValue);
            if ($text === '') {
                continue;
            }

            $title = trim((string)($row['title'] ?? ''));
            $key = (string)($row['key'] ?? '');
            $category = $catMap[$key] ?? '问卷详情';
            $rawAnswers[] = [
                'category' => $category,
                'title' => $title,
                'answer' => $text,
            ];

            if ($signals['groom_name'] === '' && preg_match('/新郎姓名|新郎名字|新郎称呼/u', $title) === 1) {
                $signals['groom_name'] = $text;
            }
            if ($signals['bride_name'] === '' && preg_match('/新娘姓名|新娘名字|新娘称呼/u', $title) === 1) {
                $signals['bride_name'] = $text;
            }
            if ($signals['groom_parents'] === '' && preg_match('/男方父母|新郎父母|新郎父亲|新郎母亲/u', $title) === 1) {
                $signals['groom_parents'] = $text;
            }
            if ($signals['bride_parents'] === '' && preg_match('/女方父母|新娘父母|新娘父亲|新娘母亲/u', $title) === 1) {
                $signals['bride_parents'] = $text;
            }

            if (preg_match('/避讳|忌讳|禁忌|敏感|雷区|不能提|离异|已故/u', $category . ' ' . $title . ' ' . $text) === 1) {
                $alertTitle = $title !== '' ? $title : '避讳提醒';
                $dedupeKey = md5($alertTitle . '|' . $text);
                if (!isset($tabooSeen[$dedupeKey])) {
                    $tabooSeen[$dedupeKey] = true;
                    $tabooAlerts[] = [
                        'title' => $alertTitle,
                        'content' => $text,
                        'highlight' => true,
                    ];
                }
            }
        }

        return [
            'task_id' => (int)$task->id,
            'groom_name' => $signals['groom_name'],
            'bride_name' => $signals['bride_name'],
            'groom_parents' => $signals['groom_parents'],
            'bride_parents' => $signals['bride_parents'],
            'taboo_alerts' => $tabooAlerts,
            'raw_answers' => $rawAnswers,
        ];
    }

    // ------------------------------------------------------------------
    // 主舱读取 / 初始化 / 同步
    // ------------------------------------------------------------------

    /**
     * @notes 读取或初始化订单婚礼协同主舱
     */
    public static function getOrInitWorkspace(int $orderId, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $orderModel = Order::find($orderId);
        if (!$orderModel) {
            throw new \RuntimeException('订单不存在');
        }
        $order = $orderModel->toArray();

        $roleContext = WeddingWorkspaceAccessService::assertStaffCanAccessOrder(
            $operatorStaffId,
            $orderId,
            $isPlatformAdmin
        );

        $workspaceModel = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if (!$workspaceModel) {
            $workspaceModel = self::createWorkspace($orderId, $operatorStaffId);
            $roleContext = WeddingWorkspaceAccessService::assertStaffCanAccessOrder(
                $operatorStaffId,
                $orderId,
                $isPlatformAdmin
            );
        }

        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());
        $workspaceId = (int)$workspace['id'];
        $program = self::latestProgramRow($workspaceId);
        $formattedProgram = $program ? OrderCeremonyProgram::formatRow($program) : null;
        $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder($orderId);
        $dualReceipt = $formattedProgram
            ? WeddingDeliveryService::buildDualReceiptSummary(
                WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                $workspaceId,
                (int)$formattedProgram['version_no'],
                (string)($formattedProgram['content_hash'] ?? ''),
                $orderId,
                0,
                (int)($formattedProgram['is_locked_snapshot'] ?? 0) === 1,
                (string)($workspaceModel->sign_mode ?? 'online'),
                (int)($workspaceModel->emergency_execute ?? 0) === 1,
                (string)($workspaceModel->emergency_remark ?? '')
            )
            : null;
        $mergeConflicts = $weddingId > 0
            ? Db::name('wedding_merge_request')
                ->where('target_wedding_id', $weddingId)
                ->where('status', 'conflict_deferred')
                ->order('id', 'desc')
                ->select()
                ->toArray()
            : [];

        return [
            'workspace' => $workspace,
            'order' => self::formatOrderBasic($order),
            'role_context' => $roleContext,
            'program' => $formattedProgram,
            'program_versions' => self::loadProgramVersions($workspaceId),
            'questionnaire' => self::extractQuestionnaireSignals($orderId),
            'team_candidates' => self::loadTeamCandidates($operatorStaffId),
            'wedding_profile' => $weddingId > 0 ? WeddingDeliveryService::getProfile($weddingId) : null,
            'dual_receipt' => $dualReceipt,
            'merge_conflicts' => $mergeConflicts,
        ];
    }

    /**
     * @notes 重新从订单问卷吸取空缺信息并合并新增避讳项
     */
    public static function syncQuestionnaire(int $orderId, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = self::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceModel = OrderWeddingWorkspace::where('id', (int)$context['workspace']['id'])->find();
        if (!$workspaceModel) {
            throw new \RuntimeException('婚礼协同主舱不存在');
        }

        $signals = self::extractQuestionnaireSignals($orderId);
        $updates = [];
        foreach (['groom_name', 'bride_name', 'groom_parents', 'bride_parents'] as $field) {
            if (trim((string)$workspaceModel->{$field}) === '' && $signals[$field] !== '') {
                $updates[$field] = $signals[$field];
            }
        }

        $merged = self::mergeTabooAlerts(
            OrderWeddingWorkspace::decodeArray($workspaceModel->taboo_alerts_json),
            $signals['taboo_alerts']
        );
        if (count($merged) !== count(OrderWeddingWorkspace::decodeArray($workspaceModel->taboo_alerts_json))) {
            $updates['taboo_alerts_json'] = self::encodeJson($merged);
        }

        if (!empty($updates)) {
            $updates['update_time'] = time();
            OrderWeddingWorkspace::where('id', (int)$workspaceModel->id)->update($updates);
        }

        $fresh = OrderWeddingWorkspace::where('id', (int)$workspaceModel->id)->find();

        return [
            'workspace' => OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $workspaceModel->toArray()),
            'questionnaire' => $signals,
            'updated_fields' => array_keys($updates),
        ];
    }

    /**
     * @notes 保存主舱新人信息、头衔与增派队员
     */
    public static function saveWorkspaceMeta(int $orderId, array $params, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = self::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];

        $updates = [];
        foreach (['groom_name', 'groom_pinyin', 'bride_name', 'bride_pinyin', 'groom_parents', 'bride_parents'] as $field) {
            if (array_key_exists($field, $params)) {
                $updates[$field] = trim((string)$params[$field]);
            }
        }
        if (array_key_exists('vip_titles', $params)) {
            $updates['vip_titles_json'] = self::encodeJson(self::normalizeVipTitles($params['vip_titles']));
        }
        if (array_key_exists('taboo_alerts', $params)) {
            $updates['taboo_alerts_json'] = self::encodeJson(self::normalizeTabooAlerts($params['taboo_alerts']));
        }
        $hasCollaborators = array_key_exists('extra_collaborators', $params);
        $normalizedCollaborators = $hasCollaborators
            ? self::normalizeCollaborators($params['extra_collaborators'])
            : null;
        if ($hasCollaborators) {
            // 仍保留 extra_collaborators_json 双写以兼容 DTO 展示与素材引用扫描
            $updates['extra_collaborators_json'] = self::encodeJson($normalizedCollaborators);
        }
        if (array_key_exists('rehearsal_cover_url', $params)) {
            $coverUrl = trim((string)$params['rehearsal_cover_url']);
            $updates['rehearsal_cover_url'] = $coverUrl !== '' ? FileService::setFileUrl($coverUrl) : '';
        }

        if (!empty($updates)) {
            $updates['update_time'] = time();
        }

        if ($hasCollaborators || !empty($updates)) {
            Db::transaction(static function () use ($workspaceId, $orderId, $updates, $hasCollaborators, $normalizedCollaborators): void {
                if (!empty($updates)) {
                    OrderWeddingWorkspace::where('id', $workspaceId)->update($updates);
                }
                if ($hasCollaborators) {
                    OrderWeddingCollaborator::syncForWorkspace($workspaceId, $orderId, $normalizedCollaborators);
                }
            });
        }

        $fresh = OrderWeddingWorkspace::where('id', $workspaceId)->find();
        return [
            'workspace' => OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $context['workspace']),
        ];
    }

    /**
     * @notes 新人自助维护主舱基础信息（严格白名单，团队 / 场控 / 纪念卡字段一律忽略）
     */
    public static function coupleSaveMeta(?string $shareToken, int $userId, int $orderId, array $params): array
    {
        $workspace = self::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspace->id;

        $updates = [];
        foreach (['groom_name', 'groom_pinyin', 'bride_name', 'bride_pinyin', 'groom_parents', 'bride_parents'] as $field) {
            if (array_key_exists($field, $params)) {
                $updates[$field] = trim((string)$params[$field]);
            }
        }
        if (array_key_exists('vip_titles', $params)) {
            $updates['vip_titles_json'] = self::encodeJson(self::normalizeVipTitles($params['vip_titles']));
        }
        if (array_key_exists('taboo_alerts', $params)) {
            $updates['taboo_alerts_json'] = self::encodeJson(self::normalizeTabooAlerts($params['taboo_alerts']));
        }
        if (array_key_exists('rehearsal_cover_url', $params)) {
            $coverUrl = trim((string)$params['rehearsal_cover_url']);
            $updates['rehearsal_cover_url'] = $coverUrl !== '' ? FileService::setFileUrl($coverUrl) : '';
        }

        if (!empty($updates)) {
            $updates['update_time'] = time();
            OrderWeddingWorkspace::where('id', $workspaceId)->update($updates);

            // V11 SSOT 写回结构化档案
            $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder((int)$workspace->order_id);
            if ($weddingId > 0) {
                $profilePayload = [];
                foreach (['groom_name', 'groom_pinyin', 'bride_name', 'bride_pinyin', 'groom_parents', 'bride_parents'] as $pf) {
                    if (array_key_exists($pf, $updates)) {
                        $profilePayload[$pf] = $updates[$pf];
                    }
                }
                if (array_key_exists('taboo_alerts', $params)) {
                    $profilePayload['taboo_alerts'] = array_map(
                        static fn ($t) => is_array($t) ? (string)($t['content'] ?? $t['title'] ?? '') : (string)$t,
                        self::normalizeTabooAlerts($params['taboo_alerts'])
                    );
                }
                if (!empty($profilePayload)) {
                    try {
                        WeddingDeliveryService::saveProfile($weddingId, $profilePayload, 'user', $userId);
                    } catch (\Throwable $e) {
                        // 不阻断主舱基础保存
                    }
                }
            }
        }

        $fresh = OrderWeddingWorkspace::where('id', $workspaceId)->find();
        $freshArr = OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $workspace->toArray());

        return [
            'workspace' => $freshArr,
            'readiness' => self::buildReadinessSummary($workspaceId, $freshArr),
        ];
    }

    /**
     * @notes 备婚就绪度摘要：缺失地址 / 未绑定贵重道具 / 未备好物资 / 待提报致辞 / 基础信息完整
     */
    public static function buildReadinessSummary(int $workspaceId, array $workspace): array
    {
        $missingAddressCount = 0;
        foreach (OrderDayTimeline::where('workspace_id', $workspaceId)->select()->toArray() as $row) {
            if (trim((string)($row['location_name'] ?? '')) === '' && trim((string)($row['address'] ?? '')) === '') {
                $missingAddressCount++;
            }
        }

        $unboundCriticalCount = 0;
        $pendingMaterialCount = 0;
        foreach (OrderMaterialProp::where('workspace_id', $workspaceId)->select()->toArray() as $row) {
            if (
                (int)($row['is_critical_prop'] ?? 0) === 1
                && (string)($row['handover_status'] ?? '') === OrderMaterialProp::HANDOVER_WITH_KEEPER
                && trim((string)($row['keeper_name'] ?? '')) === ''
            ) {
                $unboundCriticalCount++;
            }
            if ((string)($row['prepare_status'] ?? '') !== OrderMaterialProp::PREPARE_READY) {
                $pendingMaterialCount++;
            }
        }

        $submittedSpeechCount = (int)self::buildSpeechProgress($workspaceId)['submitted'];
        $pendingSpeechCount = max(0, count(OrderSpeechSubmission::ROLES) - $submittedSpeechCount);

        $metaReady = trim((string)($workspace['groom_name'] ?? '')) !== ''
            && trim((string)($workspace['bride_name'] ?? '')) !== ''
            && (
                trim((string)($workspace['groom_parents'] ?? '')) !== ''
                || trim((string)($workspace['bride_parents'] ?? '')) !== ''
                || !empty($workspace['taboo_alerts'] ?? [])
            );

        return [
            'missing_address_count' => $missingAddressCount,
            'unbound_critical_count' => $unboundCriticalCount,
            'pending_material_count' => $pendingMaterialCount,
            'pending_speech_count' => $pendingSpeechCount,
            'meta_ready' => $metaReady,
        ];
    }

    // ------------------------------------------------------------------
    // 60 秒母版装配
    // ------------------------------------------------------------------

    /**
     * @notes 60 秒套用整场仪式母版（确定性装配，零 AI）
     */
    public static function applyFlowTemplate(int $orderId, int $flowTplId, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = self::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspace = $context['workspace'];
        $order = $context['order'];

        $flow = StaffCeremonyFlowTpl::where('id', $flowTplId)->find();
        if (!$flow) {
            throw new \RuntimeException('整场仪式母版不存在');
        }
        $flowRow = $flow->toArray();
        $flowOwnerType = (string)($flowRow['owner_type'] ?? StaffMusicTrack::OWNER_STAFF);
        $isPlatformTpl = $flowOwnerType === StaffMusicTrack::OWNER_PLATFORM;
        $isOwnTpl = $flowOwnerType === StaffMusicTrack::OWNER_STAFF
            && $operatorStaffId > 0
            && (int)($flowRow['staff_id'] ?? 0) === $operatorStaffId;
        if (!$isPlatformTpl && !$isOwnTpl) {
            throw new \RuntimeException('无权使用该仪式母版');
        }
        if ((int)($flowRow['status'] ?? 0) !== StaffMusicTrack::STATUS_ENABLED) {
            throw new \RuntimeException('该仪式母版已停用');
        }

        $schema = StaffMusicTrack::decodeArray($flowRow['acts_schema_json'] ?? '');
        if (empty($schema)) {
            throw new \RuntimeException('仪式母版内容为空');
        }

        $blockMapByTitle = self::loadVisibleBlockMap($operatorStaffId);
        $trackMap = [];

        $vars = [
            'groom_name' => (string)$workspace['groom_name'],
            'bride_name' => (string)$workspace['bride_name'],
            'groom_parents' => (string)$workspace['groom_parents'],
            'bride_parents' => (string)$workspace['bride_parents'],
            'service_date' => (string)($order['service_date'] ?? ''),
            'venue_name' => (string)($order['service_address'] ?? ''),
        ];

        $acts = [];
        $sceneNo = 1;

        foreach ($schema as $actSchema) {
            if (!is_array($actSchema)) {
                continue;
            }
            $actCode = (string)($actSchema['act_code'] ?? 'act1');
            if (!isset(StaffCeremonyBlockTpl::ACT_CODES[$actCode])) {
                $actCode = 'act1';
            }
            $actTitle = trim((string)($actSchema['act_title'] ?? ''));
            if ($actTitle === '') {
                $actTitle = StaffCeremonyBlockTpl::ACT_CODES[$actCode];
            }

            $blockTitles = [];
            foreach ((array)($actSchema['block_titles'] ?? []) as $blockTitle) {
                $value = trim((string)$blockTitle);
                if ($value !== '') {
                    $blockTitles[] = $value;
                }
            }

            $actBlocks = [];
            foreach ($blockTitles as $blockTitle) {
                if (isset($blockMapByTitle[$blockTitle])) {
                    $actBlocks[] = $blockMapByTitle[$blockTitle];
                }
            }
            if (empty($actBlocks)) {
                continue;
            }

            $trackMap = array_replace($trackMap, self::loadVisibleTrackMap($actBlocks, $operatorStaffId));

            $groups = [];
            foreach ($actBlocks as $block) {
                $groups[(int)($block['default_track_id'] ?? 0)][] = $block;
            }
            ksort($groups);

            $audioBlocks = [];
            foreach ($groups as $trackId => $groupBlocks) {
                $track = $trackId > 0 ? ($trackMap[$trackId] ?? null) : null;
                $cues = $track['default_cues'] ?? [];

                $scenes = [];
                $cueCursor = 0;
                $candidateIds = [];
                foreach ($groupBlocks as $block) {
                    $cue = $cues[$cueCursor] ?? null;
                    $cueCursor++;

                    $moodImage = trim((string)($block['mood_image_url'] ?? ''));
                    if ($moodImage === '' && $track) {
                        $moodImage = (string)($track['mood_image_url'] ?? '');
                    }

                    $scenes[] = [
                        'scene_no' => $sceneNo,
                        'title' => (string)($block['block_title'] ?? ''),
                        'action_prompt' => WeddingArsenalService::renderVariables(
                            (string)($block['action_prompt'] ?? ''),
                            $vars
                        ),
                        'cue_sec' => (int)($cue['sec'] ?? 0),
                        'cue_button_label' => isset($cue['label']) && trim((string)$cue['label']) !== ''
                            ? trim((string)$cue['label'])
                            : '下一环节',
                        'mood_image_url' => $moodImage,
                        'mc_design' => WeddingArsenalService::renderVariables(
                            (string)($block['mc_design_tpl'] ?? ''),
                            $vars
                        ),
                        'director_cue' => StaffMusicTrack::decodeArray($block['director_cue_json'] ?? ''),
                        'confirm_status' => OrderCeremonyProgram::SCENE_CONFIRM_PENDING,
                        'couple_comment' => '',
                    ];
                    $sceneNo++;

                    if ($trackId > 0) {
                        $candidateIds[] = $trackId;
                    }
                    foreach (StaffMusicTrack::decodeArray($block['candidate_track_ids_json'] ?? '') as $candidateId) {
                        $candidateId = (int)$candidateId;
                        if ($candidateId > 0) {
                            $candidateIds[] = $candidateId;
                        }
                    }
                }

                $audioBlocks[] = [
                    'block_title' => $track ? (string)$track['title'] : '',
                    'track_id' => $trackId,
                    'track_title' => $track ? (string)$track['title'] : '',
                    'audio_url' => $track ? (string)$track['audio_url'] : '',
                    'start_sec' => (int)($cues[0]['sec'] ?? 0),
                    'scenes' => $scenes,
                    'candidate_tracks' => self::buildCandidateSnapshot($candidateIds, $trackMap),
                ];
            }

            $acts[] = [
                'act_code' => $actCode,
                'act_title' => $actTitle,
                'audio_blocks' => $audioBlocks,
            ];
        }

        if (empty($acts)) {
            throw new \RuntimeException('仪式母版未匹配到可用环节');
        }

        $acts = OrderCeremonyProgram::normalizeActs($acts);
        $summary = OrderCeremonyProgram::buildSummary($acts);
        $title = trim((string)($flowRow['tpl_name'] ?? '')) ?: '仪式流程';
        $workspaceModel = OrderWeddingWorkspace::where('id', (int)$workspace['id'])->find();

        $result = self::persistProgram($workspaceModel, $title, $acts, $summary);
        OrderWeddingWorkspace::bumpRevision((int)$workspaceModel->id, 'program_rev');

        return $result;
    }

    /**
     * @notes 保存后台编排草稿：重排连续 scene_no 并重算摘要
     */
    public static function saveProgramDraft(int $orderId, array $params, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = self::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspaceId = (int)$context['workspace']['id'];
        $workspaceModel = OrderWeddingWorkspace::where('id', $workspaceId)->find();
        if (!$workspaceModel) {
            throw new \RuntimeException('婚礼协同主舱不存在');
        }

        $title = trim((string)($params['title'] ?? ''));
        if ($title === '' && !empty($context['program']['title'])) {
            $title = (string)$context['program']['title'];
        }
        if ($title === '') {
            $title = '仪式流程';
        }

        $acts = OrderCeremonyProgram::normalizeActs((array)($params['acts'] ?? []));
        $summary = OrderCeremonyProgram::buildSummary($acts);

        $result = self::persistProgram($workspaceModel, $title, $acts, $summary);
        OrderWeddingWorkspace::bumpRevision($workspaceId, 'program_rev');

        return $result;
    }

    /**
     * @notes 发布听觉彩排：主舱状态置为已发布待确认
     */
    public static function publishProgram(int $orderId, int $operatorStaffId, bool $isPlatformAdmin = false): array
    {
        $context = self::getOrInitWorkspace($orderId, $operatorStaffId, $isPlatformAdmin);
        $workspace = $context['workspace'];
        $workspaceId = (int)$workspace['id'];

        $program = self::latestProgramRow($workspaceId);
        if (!$program) {
            throw new \RuntimeException('请先编排仪式流程');
        }
        $formatted = OrderCeremonyProgram::formatRow($program);
        if ((int)$formatted['summary']['scene_count'] <= 0) {
            throw new \RuntimeException('仪式流程至少需要 1 个场景');
        }

        $programVer = (int)$program['version_no'];
        $alreadyConfirmedThisVersion = (int)($program['is_locked_snapshot'] ?? 0) === 1
            && (int)($workspace['confirmed_version'] ?? 0) === $programVer;

        $updates = [
            'ceremony_status' => $alreadyConfirmedThisVersion
                ? OrderWeddingWorkspace::CEREMONY_CONFIRMED
                : OrderWeddingWorkspace::CEREMONY_PUBLISHED,
            'emergency_execute' => $alreadyConfirmedThisVersion ? (int)($workspace['emergency_execute'] ?? 0) : 0,
            'update_time' => time(),
        ];
        if (OrderWeddingWorkspace::hasVersionPointerColumns()) {
            $updates['published_version'] = $programVer;
            if ($alreadyConfirmedThisVersion && (int)($workspace['live_version'] ?? 0) <= 0) {
                $updates['live_version'] = $programVer;
            }
        }
        OrderWeddingWorkspace::where('id', $workspaceId)->update($updates);
        OrderWeddingWorkspace::bumpRevision($workspaceId, 'program_rev');

        WeddingDeliveryService::markDocumentSent(
            WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
            $workspaceId,
            $programVer,
            (string)($formatted['content_hash'] ?? ''),
            $orderId,
            'sent',
            $operatorStaffId
        );

        $fresh = OrderWeddingWorkspace::where('id', $workspaceId)->find();

        return [
            'workspace' => OrderWeddingWorkspace::formatRow($fresh ? $fresh->toArray() : $workspace),
            'program' => $formatted,
            'share_path' => self::buildRehearsalSharePath((string)$workspace['couple_share_token']),
        ];
    }

    // ------------------------------------------------------------------
    // 新人协同
    // ------------------------------------------------------------------

    /**
     * @notes 新人协同首页数据
     */
    public static function getCoupleHubData(?string $shareToken, int $userId = 0, int $orderId = 0): array
    {
        $workspaceModel = self::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());

        $orderModel = Order::find((int)$workspace['order_id']);
        if (!$orderModel) {
            throw new \RuntimeException('订单不存在');
        }
        $order = self::formatOrderBasic($orderModel->toArray());

        $programRow = self::resolveCoupleProgramRow((int)$workspace['id'], $workspace);
        $workspace = self::coupleStatus($workspace, $programRow);
        $program = $programRow ? OrderCeremonyProgram::formatRow($programRow) : null;

        $teamCards = [];
        foreach (WeddingWorkspaceAccessService::resolveRole(0, (int)$workspace['order_id'])['crew_members'] as $member) {
            $member['role_label'] = self::CREW_ROLE_LABELS[$member['role']] ?? '主持人';
            $teamCards[] = $member;
        }

        $pcLinks = self::buildPcPrepLinks((string)$workspace['couple_share_token']);
        $wsOrderId = (int)$workspace['order_id'];
        $weddingId = WeddingDeliveryService::resolveWeddingIdForOrder($wsOrderId);
        $dualReceipt = $program
            ? WeddingDeliveryService::buildDualReceiptSummary(
                WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                (int)$workspace['id'],
                (int)$program['version_no'],
                (string)($program['content_hash'] ?? ''),
                $wsOrderId,
                $userId,
                (int)$program['is_locked_snapshot'] === 1,
                (string)($workspaceModel->sign_mode ?? 'online'),
                (int)($workspaceModel->emergency_execute ?? 0) === 1,
                (string)($workspaceModel->emergency_remark ?? '')
            )
            : null;

        return [
            'workspace' => $workspace,
            'order' => $order,
            'wedding_summary' => $weddingId > 0 ? WeddingAccessService::buildWeddingSummary($weddingId, $userId, null, true, null, $wsOrderId) : null,
            'wedding_profile' => $weddingId > 0 ? WeddingDeliveryService::getProfile($weddingId) : null,
            'dual_receipt' => $dualReceipt,
            'unified_tasks' => $weddingId > 0 ? WeddingDeliveryService::listTasks($weddingId, $wsOrderId) : [],
            'rehearsal' => [
                'ceremony_status' => (string)$workspace['ceremony_status'],
                'ceremony_status_text' => self::CEREMONY_STATUS_LABELS[(string)$workspace['ceremony_status']] ?? '草稿',
                'confirmed_version' => (int)$workspace['confirmed_version'],
                'confirmed_at' => (int)$workspace['confirmed_at'],
                'confirmed_by_name' => (string)$workspace['confirmed_by_name'],
                'published_version' => (int)($workspace['published_version'] ?? 0),
                'live_version' => (int)($workspace['live_version'] ?? 0),
                'visible_version_no' => $program ? (int)$program['version_no'] : 0,
                'latest_version_no' => $program ? (int)$program['version_no'] : 0,
                'is_locked' => $program ? (int)$program['is_locked_snapshot'] : 0,
                'share_path' => self::buildRehearsalSharePath((string)$workspace['couple_share_token']),
            ],
            'material_progress' => self::buildMaterialProgress((int)$workspace['id']),
            'speech_progress' => self::buildSpeechProgress((int)$workspace['id']),
            'materials_summary' => self::buildMaterialsSummary((int)$workspace['id']),
            'speeches_summary' => self::buildSpeechesSummary((int)$workspace['id']),
            'timeline_summary' => self::buildTimelineSummary((int)$workspace['id']),
            'readiness' => self::buildReadinessSummary((int)$workspace['id'], $workspace),
            'memorial_summary' => [
                'status' => (string)$workspace['memorial_status'],
                'status_label' => self::MEMORIAL_STATUS_LABELS[(string)$workspace['memorial_status']] ?? '未创建',
                'photo_count' => count((array)$workspace['memorial_photos']),
                'published_at' => (int)$workspace['memorial_published_at'],
                'share_path' => self::MEMORIAL_CARD_PAGE . '?token=' . (string)$workspace['couple_share_token'],
            ],
            'share_paths' => self::buildKinSharePaths((string)$workspace['couple_share_token']),
            'pc_prep_path' => $pcLinks['pc_prep_path'],
            'pc_prep_url' => $pcLinks['pc_prep_url'],
            'team_cards' => $teamCards,
        ];
    }

    /**
     * @notes 新人 PC 端备婚工作台链接（分享令牌直连）
     */
    public static function buildPcPrepLinks(string $shareToken): array
    {
        $token = trim($shareToken);
        if ($token === '') {
            return ['pc_prep_path' => '', 'pc_prep_url' => ''];
        }

        $path = self::PC_PREP_WEB_PATH . '?token=' . rawurlencode($token);

        $domain = '';
        try {
            $domain = rtrim((string)request()->domain(), '/');
        } catch (\Throwable $error) {
            $domain = '';
        }
        if ($domain !== '' && preg_match('#^https?://[^/]+#i', $domain) !== 1) {
            $domain = '';
        }

        return [
            'pc_prep_path' => $path,
            'pc_prep_url' => $domain !== '' ? ($domain . $path) : $path,
        ];
    }

    /**
     * @notes 新人读取最新仪式流程（含一曲贯通音频块与备选曲快照）
     */
    public static function getCoupleProgramDetail(?string $shareToken, int $userId = 0, int $orderId = 0): array
    {
        $workspaceModel = self::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspace = OrderWeddingWorkspace::formatRow($workspaceModel->toArray());

        $orderModel = Order::find((int)$workspace['order_id']);
        if (!$orderModel) {
            throw new \RuntimeException('订单不存在');
        }

        $programRow = self::resolveCoupleProgramRow((int)$workspace['id'], $workspace);
        $workspace = self::coupleStatus($workspace, $programRow);
        $formattedProgram = $programRow ? OrderCeremonyProgram::formatRow($programRow) : null;
        $wsOrderId = (int)$workspace['order_id'];
        if ($userId > 0 && $formattedProgram) {
            WeddingDeliveryService::markDocumentViewed(
                WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                (int)$workspace['id'],
                (int)$formattedProgram['version_no'],
                (string)($formattedProgram['content_hash'] ?? ''),
                $wsOrderId,
                $userId
            );
        }
        $dualReceipt = $formattedProgram
            ? WeddingDeliveryService::buildDualReceiptSummary(
                WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                (int)$workspace['id'],
                (int)$formattedProgram['version_no'],
                (string)($formattedProgram['content_hash'] ?? ''),
                $wsOrderId,
                $userId,
                (int)$formattedProgram['is_locked_snapshot'] === 1,
                (string)($workspaceModel->sign_mode ?? 'online'),
                (int)($workspaceModel->emergency_execute ?? 0) === 1,
                (string)($workspaceModel->emergency_remark ?? '')
            )
            : null;

        return [
            'workspace' => $workspace,
            'order' => self::formatOrderBasic($orderModel->toArray()),
            'program' => $formattedProgram,
            'program_versions' => self::loadProgramVersions((int)$workspace['id']),
            'dual_receipt' => $dualReceipt,
        ];
    }

    private static function coupleStatus(array $workspace, ?array $program): array
    {
        if ($program) {
            $workspace['ceremony_status'] = (int)$program['is_locked_snapshot'] === 1
                ? OrderWeddingWorkspace::CEREMONY_CONFIRMED : OrderWeddingWorkspace::CEREMONY_PUBLISHED;
        }
        return $workspace;
    }

    /** 与签署共用主舱行锁，按实际看到的版本、内容核对后才允许编辑。 */
    private static function editCoupleProgram(
        OrderWeddingWorkspace $workspace, int $expectedVersionNo, string $expectedContentHash, callable $edit
    ): array {
        return Db::transaction(static function () use ($workspace, $expectedVersionNo, $expectedContentHash, $edit): array {
            $locked = OrderWeddingWorkspace::where('id', (int)$workspace->id)->lock(true)->find();
            if (!$locked) {
                throw new \RuntimeException('婚礼协同主舱不存在');
            }
            $current = self::resolveCoupleProgramRow((int)$locked->id, $locked->toArray());
            if (!$current || $expectedVersionNo !== (int)$current['version_no']) {
                throw new \RuntimeException('仪式方案版本已变化，请刷新后重新核对');
            }
            if ((int)$current['is_locked_snapshot'] === 1 || (int)$locked->confirmed_version === $expectedVersionNo) {
                throw new \RuntimeException('仪式流程已锁定，无法修改');
            }
            $hash = OrderCeremonyProgram::formatRow($current)['content_hash'];
            if (!hash_equals($hash, $expectedContentHash)) {
                throw new \RuntimeException('仪式方案内容已变化，请刷新后重新核对');
            }
            $result = $edit($locked, $current);
            $result['workspace'] = self::coupleStatus($result['workspace'], $current);
            return $result;
        });
    }

    /**
     * @notes 新人自助换歌（严格候选曲白名单）
     */
    public static function coupleSwapTrack(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $actIndex,
        int $audioBlockIndex,
        int $candidateTrackId,
        int $expectedVersionNo,
        string $expectedContentHash
    ): array {
        return self::editCoupleProgram(
            self::resolveCoupleWorkspace($shareToken, $userId, $orderId),
            $expectedVersionNo,
            $expectedContentHash,
            static function ($workspaceModel, array $program) use ($actIndex, $audioBlockIndex, $candidateTrackId): array {
                $acts = OrderCeremonyProgram::decodeArray($program['acts_json']);
                if (!isset($acts[$actIndex]) || !is_array($acts[$actIndex])) {
                    throw new \RuntimeException('幕次不存在');
                }
                if (!isset($acts[$actIndex]['audio_blocks'][$audioBlockIndex])) {
                    throw new \RuntimeException('音频块不存在');
                }

                $block = $acts[$actIndex]['audio_blocks'][$audioBlockIndex];
                $candidate = null;
                foreach ((array)($block['candidate_tracks'] ?? []) as $track) {
                    if (is_array($track) && (int)($track['id'] ?? 0) === $candidateTrackId) {
                        $candidate = $track;
                        break;
                    }
                }
                if (!$candidate) {
                    throw new \RuntimeException('该曲目不在备选清单内');
                }

                $cues = (array)($candidate['default_cues'] ?? []);
                $startSec = isset($cues[0]['sec']) ? max(0, (int)$cues[0]['sec']) : 0;

                $acts[$actIndex]['audio_blocks'][$audioBlockIndex]['track_id'] = $candidateTrackId;
                $acts[$actIndex]['audio_blocks'][$audioBlockIndex]['track_title'] = (string)($candidate['title'] ?? '');
                $acts[$actIndex]['audio_blocks'][$audioBlockIndex]['audio_url'] = (string)($candidate['audio_url'] ?? '');
                $acts[$actIndex]['audio_blocks'][$audioBlockIndex]['start_sec'] = $startSec;
                foreach ((array)($block['scenes'] ?? []) as $sceneIndex => $scene) {
                    if (is_array($scene)) {
                        $acts[$actIndex]['audio_blocks'][$audioBlockIndex]['scenes'][$sceneIndex]['confirm_status'] =
                            OrderCeremonyProgram::SCENE_CONFIRM_SWAPPED;
                    }
                }

                $acts = OrderCeremonyProgram::normalizeActs($acts);
                $summary = OrderCeremonyProgram::buildSummary($acts);
                self::updateProgramContent((int)$program['id'], $acts, $summary);
                OrderWeddingWorkspace::bumpRevision((int)$workspaceModel->id, 'program_rev');

                $fresh = OrderCeremonyProgram::where('id', (int)$program['id'])->find();

                return [
                    'workspace' => OrderWeddingWorkspace::formatRow($workspaceModel->toArray()),
                    'program' => OrderCeremonyProgram::formatRow($fresh ? $fresh->toArray() : $program),
                    'swapped_block' => [
                        'act_index' => $actIndex,
                        'audio_block_index' => $audioBlockIndex,
                        'track_id' => $candidateTrackId,
                    ],
                ];
            }
        );
    }

    /**
     * @notes 新人对单个场景确认 / 留批注
     */
    public static function coupleSceneFeedback(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $sceneNo,
        string $confirmStatus,
        string $comment,
        int $expectedVersionNo,
        string $expectedContentHash
    ): array {
        if (!in_array($confirmStatus, [
            OrderCeremonyProgram::SCENE_CONFIRM_PENDING,
            OrderCeremonyProgram::SCENE_CONFIRM_LOCKED,
            OrderCeremonyProgram::SCENE_CONFIRM_COMMENT,
        ], true)) {
            throw new \RuntimeException('确认状态参数错误');
        }

        return self::editCoupleProgram(
            self::resolveCoupleWorkspace($shareToken, $userId, $orderId),
            $expectedVersionNo,
            $expectedContentHash,
            static function ($workspaceModel, array $program) use ($sceneNo, $confirmStatus, $comment): array {
                $acts = OrderCeremonyProgram::decodeArray($program['acts_json']);
                $updated = false;
                foreach ($acts as $actIndex => $act) {
                    if (!is_array($act)) {
                        continue;
                    }
                    foreach ((array)($act['audio_blocks'] ?? []) as $blockIndex => $block) {
                        if (!is_array($block)) {
                            continue;
                        }
                        foreach ((array)($block['scenes'] ?? []) as $sceneIndex => $scene) {
                            if (!is_array($scene) || (int)($scene['scene_no'] ?? 0) !== $sceneNo) {
                                continue;
                            }
                            $acts[$actIndex]['audio_blocks'][$blockIndex]['scenes'][$sceneIndex]['confirm_status'] = $confirmStatus;
                            $acts[$actIndex]['audio_blocks'][$blockIndex]['scenes'][$sceneIndex]['couple_comment'] = trim($comment);
                            $updated = true;
                            break 3;
                        }
                    }
                }
                if (!$updated) {
                    throw new \RuntimeException('场景不存在');
                }

                self::updateProgramContent((int)$program['id'], $acts, null);
                OrderWeddingWorkspace::bumpRevision((int)$workspaceModel->id, 'program_rev');
                $fresh = OrderCeremonyProgram::where('id', (int)$program['id'])->find();

                return [
                    'workspace' => OrderWeddingWorkspace::formatRow($workspaceModel->toArray()),
                    'program' => OrderCeremonyProgram::formatRow($fresh ? $fresh->toArray() : $program),
                ];
            }
        );
    }

    /**
     * @notes 新人一键将所有未批注场景标记为满意（保留已批注场景供团队处理）
     */
    public static function coupleBatchConfirmScenes(
        ?string $shareToken,
        int $userId,
        int $orderId,
        int $expectedVersionNo,
        string $expectedContentHash
    ): array {
        return self::editCoupleProgram(
            self::resolveCoupleWorkspace($shareToken, $userId, $orderId),
            $expectedVersionNo,
            $expectedContentHash,
            static function ($workspaceModel, array $program): array {
                $acts = OrderCeremonyProgram::decodeArray($program['acts_json']);
                $updatedCount = 0;
                foreach ($acts as $actIndex => $act) {
                    if (!is_array($act)) {
                        continue;
                    }
                    foreach ((array)($act['audio_blocks'] ?? []) as $blockIndex => $block) {
                        if (!is_array($block)) {
                            continue;
                        }
                        foreach ((array)($block['scenes'] ?? []) as $sceneIndex => $scene) {
                            if (!is_array($scene)) {
                                continue;
                            }
                            $status = (string)($scene['confirm_status'] ?? OrderCeremonyProgram::SCENE_CONFIRM_PENDING);
                            if ($status === OrderCeremonyProgram::SCENE_CONFIRM_COMMENT || $status === OrderCeremonyProgram::SCENE_CONFIRM_LOCKED) {
                                continue;
                            }
                            $acts[$actIndex]['audio_blocks'][$blockIndex]['scenes'][$sceneIndex]['confirm_status'] = OrderCeremonyProgram::SCENE_CONFIRM_LOCKED;
                            $updatedCount++;
                        }
                    }
                }

                if ($updatedCount > 0) {
                    self::updateProgramContent((int)$program['id'], $acts, null);
                    OrderWeddingWorkspace::bumpRevision((int)$workspaceModel->id, 'program_rev');
                }
                $fresh = OrderCeremonyProgram::where('id', (int)$program['id'])->find();

                return [
                    'updated_count' => $updatedCount,
                    'workspace' => OrderWeddingWorkspace::formatRow($workspaceModel->toArray()),
                    'program' => OrderCeremonyProgram::formatRow($fresh ? $fresh->toArray() : $program),
                ];
            }
        );
    }

    /**
     * @notes 新人签署锁定终版（强版本校验 + 事务原子签署）
     */
    public static function coupleConfirmFinal(
        ?string $shareToken,
        int $userId,
        int $orderId,
        string $confirmedByName = '',
        ?int $expectedVersionNo = null,
        ?string $expectedContentHash = null
    ): array {
        $workspaceModel = self::resolveCoupleWorkspace($shareToken, $userId, $orderId);
        $workspaceId = (int)$workspaceModel->id;

        $expectedVer = (int)($expectedVersionNo ?? 0);

        return Db::transaction(static function () use (
            $workspaceId,
            $userId,
            $confirmedByName,
            $expectedVer,
            $expectedContentHash
        ): array {
            // 1. 事务内排他行锁主舱
            $lockedWorkspace = OrderWeddingWorkspace::where('id', $workspaceId)->lock(true)->find();
            if (!$lockedWorkspace) {
                throw new \RuntimeException('婚礼协同主舱不存在');
            }
            $workspaceArr = $lockedWorkspace->toArray();
            $wsOrderId = (int)$lockedWorkspace->order_id;

            // 2. 解析四版本指针，确定新人可签署的目标版本
            $available = self::loadAvailableVersionNos($workspaceId);
            $pointers = self::resolveVersionPointers($workspaceArr, $available);
            $targetVersionNo = (int)$pointers['couple_visible_version'];

            // 3. 未发布不可签署
            if ($targetVersionNo <= 0) {
                throw new \RuntimeException('仪式流程尚未发布，暂不可签署确认');
            }

            // 4. 强校验版本号（严禁跨版本拼签）
            if ($expectedVer <= 0) {
                throw new \RuntimeException('缺少要确认的方案版本号，请刷新页面后重试');
            }
            if ($expectedVer !== $targetVersionNo) {
                throw new \RuntimeException('仪式方案已更新至 V' . $targetVersionNo . '，请刷新页面重新核对后再确认');
            }

            // 5. 排他行锁目标版本行
            $program = OrderCeremonyProgram::where('workspace_id', $workspaceId)
                ->where('version_no', $targetVersionNo)
                ->lock(true)
                ->find();
            if (!$program) {
                throw new \RuntimeException('仪式流程版本不存在');
            }

            // 6. 内容哈希强校验
            $acts = OrderCeremonyProgram::decodeArray($program->acts_json);
            $actualHash = OrderCeremonyProgram::computeContentHash($acts);
            if (
                $expectedContentHash !== null
                && trim((string)$expectedContentHash) !== ''
                && trim((string)$expectedContentHash) !== $actualHash
            ) {
                throw new \RuntimeException('仪式方案内容已更新，请刷新页面重新核对后再确认');
            }

            $alreadyLocked = (int)$program->is_locked_snapshot === 1 && (int)$lockedWorkspace->confirmed_version === $targetVersionNo;
            $isEmergency = (int)($lockedWorkspace->emergency_execute ?? 0) === 1;

            // V11 第三期：已登录新人走分人分版本回执（支持双签、11.2 补确认、8.4 应急补确认）
            $shouldLockNow = true;
            $awaitingPartner = false;
            $finalSignerName = trim($confirmedByName);

            if ($userId > 0) {
                $preSummary = WeddingDeliveryService::buildDualReceiptSummary(
                    WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                    $workspaceId,
                    $targetVersionNo,
                    $actualHash,
                    $wsOrderId,
                    $userId,
                    $alreadyLocked,
                    (string)($lockedWorkspace->sign_mode ?? 'online'),
                    $isEmergency,
                    (string)($lockedWorkspace->emergency_remark ?? '')
                );
                if ($alreadyLocked && !$preSummary['supplemental_confirm_required'] && !$isEmergency) {
                    throw new \RuntimeException('当前版本 V' . $targetVersionNo . ' 已完成签署锁定，无需重复确认');
                }

                $confirmRes = WeddingDeliveryService::confirmDocumentOnline(
                    WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                    $workspaceId,
                    $targetVersionNo,
                    $actualHash,
                    $wsOrderId,
                    $userId,
                    $finalSignerName
                );
                $finalSignerName = $confirmRes['signer_name'] ?: $finalSignerName;

                if ($alreadyLocked) {
                    // 11.2 单人锁版后伴侣补确认：原有效执行版本不变，补齐双人回执
                    $shouldLockNow = false;
                    $awaitingPartner = !$confirmRes['all_confirmed'];
                    if ($confirmRes['all_confirmed'] && $isEmergency) {
                        OrderWeddingWorkspace::where('id', $workspaceId)->update([
                            'emergency_execute' => 0,
                            'sign_mode' => 'online',
                            'update_time' => time(),
                        ]);
                    }
                } elseif ($confirmRes['is_dual_wedding'] && !$confirmRes['all_confirmed']) {
                    // 双人婚礼首位确认：记录回执并通知另一半，尚不锁定终版
                    $shouldLockNow = false;
                    $awaitingPartner = true;
                    if (!empty($confirmRes['partner_user_id'])) {
                        StationNotificationService::send(
                            (int)$confirmRes['partner_user_id'],
                            \app\common\model\notification\Notification::TYPE_ORDER,
                            '仪式方案 V' . $targetVersionNo . ' 待你确认',
                            $finalSignerName . ' 已确认仪式方案 V' . $targetVersionNo . '，双方确认同版本后即可正式锁版。',
                            'order',
                            $wsOrderId,
                            $userId
                        );
                    }
                }
            } elseif ($alreadyLocked) {
                throw new \RuntimeException('当前版本 V' . $targetVersionNo . ' 已完成签署锁定，无需重复确认');
            }

            if ($shouldLockNow) {
                foreach ($acts as $actIndex => $act) {
                    if (!is_array($act)) {
                        continue;
                    }
                    foreach ((array)($act['audio_blocks'] ?? []) as $blockIndex => $block) {
                        if (!is_array($block)) {
                            continue;
                        }
                        foreach ((array)($block['scenes'] ?? []) as $sceneIndex => $scene) {
                            if (is_array($scene) && (string)($scene['confirm_status'] ?? '') === OrderCeremonyProgram::SCENE_CONFIRM_PENDING) {
                                $acts[$actIndex]['audio_blocks'][$blockIndex]['scenes'][$sceneIndex]['confirm_status'] =
                                    OrderCeremonyProgram::SCENE_CONFIRM_LOCKED;
                            }
                        }
                    }
                }

                $now = time();
                $postLockHash = OrderCeremonyProgram::computeContentHash($acts);
                OrderCeremonyProgram::where('id', (int)$program->id)->update([
                    'acts_json' => self::encodeJson($acts),
                    'is_locked_snapshot' => 1,
                    'update_time' => $now,
                ]);
                Db::name('wedding_document_receipt')
                    ->where('doc_type', WeddingDeliveryService::DOC_CEREMONY_PROGRAM)
                    ->where('doc_id', $workspaceId)
                    ->where('version_no', $targetVersionNo)
                    ->update(['snapshot_hash' => $postLockHash, 'update_time' => $now]);
                $actualHash = $postLockHash;

                $workspaceUpdates = [
                    'ceremony_status' => OrderWeddingWorkspace::CEREMONY_CONFIRMED,
                    'confirmed_version' => $targetVersionNo,
                    'confirmed_at' => $now,
                    'confirmed_by_name' => $finalSignerName,
                    'sign_mode' => 'online',
                    'emergency_execute' => 0,
                    'update_time' => $now,
                ];
                if (OrderWeddingWorkspace::hasVersionPointerColumns()) {
                    $workspaceUpdates['published_version'] = $targetVersionNo;
                    $workspaceUpdates['live_version'] = $targetVersionNo;
                }
                OrderWeddingWorkspace::where('id', $workspaceId)->update($workspaceUpdates);
                OrderWeddingWorkspace::bumpRevision($workspaceId, 'program_rev');
            }

            // 9. 事务提交后返回最新 workspace、program 与双人回执汇总
            $freshWorkspace = OrderWeddingWorkspace::where('id', $workspaceId)->find();
            $freshProgram = OrderCeremonyProgram::where('id', (int)$program->id)->find();
            $freshProgramArr = OrderCeremonyProgram::formatRow($freshProgram ? $freshProgram->toArray() : $program->toArray());
            $dualReceipt = WeddingDeliveryService::buildDualReceiptSummary(
                WeddingDeliveryService::DOC_CEREMONY_PROGRAM,
                $workspaceId,
                $targetVersionNo,
                $actualHash,
                $wsOrderId,
                $userId,
                (int)($freshProgramArr['is_locked_snapshot'] ?? 0) === 1,
                (string)($freshWorkspace->sign_mode ?? 'online'),
                (int)($freshWorkspace->emergency_execute ?? 0) === 1,
                (string)($freshWorkspace->emergency_remark ?? '')
            );

            return [
                'workspace' => OrderWeddingWorkspace::formatRow($freshWorkspace ? $freshWorkspace->toArray() : $workspaceArr),
                'program' => $freshProgramArr,
                'dual_receipt' => $dualReceipt,
                'awaiting_partner' => $awaitingPartner,
            ];
        });
    }

    // ------------------------------------------------------------------
    // 内部：主舱定位与订单归属
    // ------------------------------------------------------------------

    /**
     * @notes 新人协同入口定位主舱：分享令牌或本人订单
     */
    public static function resolveCoupleWorkspace(?string $shareToken, int $userId, int $orderId): OrderWeddingWorkspace
    {
        $token = trim((string)$shareToken);
        if ($token !== '') {
            return WeddingWorkspaceAccessService::resolveWorkspaceByShareToken($token);
        }

        if ($userId <= 0 || $orderId <= 0) {
            throw new \RuntimeException('婚礼空间链接无效或已失效');
        }

        $order = Order::find($orderId);
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }

        $operatorStaffId = 0;
        $coupleAccess = WeddingAccessService::canAccessOrder($userId, $orderId);
        if (!$coupleAccess['allowed'] || !$coupleAccess['can_edit_prep']) {
            $operatorStaffId = StaffService::getStaffIdByUserId($userId);
            if ($operatorStaffId <= 0) {
                throw new \RuntimeException('无权访问该订单的婚礼协同主舱');
            }
            $roleContext = WeddingWorkspaceAccessService::resolveRole($operatorStaffId, $orderId);
            if (!$roleContext['allowed']) {
                throw new \RuntimeException('无权访问该订单的婚礼协同主舱');
            }
        }

        $workspace = OrderWeddingWorkspace::where('order_id', $orderId)->find();
        if ($workspace) {
            return $workspace;
        }

        return self::createWorkspace($orderId, $operatorStaffId);
    }

    /**
     * @notes 初始化订单婚礼协同主舱（自动吸取问卷信息）
     */
    private static function createWorkspace(int $orderId, int $leadStaffId): OrderWeddingWorkspace
    {
        $signals = self::extractQuestionnaireSignals($orderId);
        $lead = $leadStaffId > 0 ? $leadStaffId : self::resolveMainStaffId($orderId);
        $now = time();

        $model = OrderWeddingWorkspace::create([
            'order_id' => $orderId,
            'lead_staff_id' => $lead,
            'extra_collaborators_json' => '',
            'groom_name' => $signals['groom_name'],
            'bride_name' => $signals['bride_name'],
            'groom_parents' => $signals['groom_parents'],
            'bride_parents' => $signals['bride_parents'],
            'rehearsal_cover_url' => '',
            'taboo_alerts_json' => self::encodeJson($signals['taboo_alerts']),
            'couple_share_token' => self::generateUniqueShareToken(),
            'ceremony_status' => OrderWeddingWorkspace::CEREMONY_DRAFT,
            'memorial_status' => OrderWeddingWorkspace::MEMORIAL_NONE,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        $fresh = OrderWeddingWorkspace::where('id', (int)$model->getKey())->find();
        if (!$fresh) {
            throw new \RuntimeException('婚礼协同主舱初始化失败');
        }
        return $fresh;
    }

    /**
     * @notes 主服务项服务人员
     */
    private static function resolveMainStaffId(int $orderId): int
    {
        $staffId = (int)OrderItem::where('order_id', $orderId)
            ->where('item_type', OrderItem::TYPE_SERVICE)
            ->where('staff_id', '>', 0)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->order('id', 'asc')
            ->value('staff_id');
        if ($staffId > 0) {
            return $staffId;
        }
        return (int)OrderItem::where('order_id', $orderId)
            ->where('item_type', OrderItem::TYPE_RELATED_STAFF)
            ->where('staff_id', '>', 0)
            ->where('item_status', '<>', OrderItem::STATUS_CANCELLED)
            ->order('id', 'asc')
            ->value('staff_id');
    }

    /**
     * @notes 生成唯一新人协同令牌
     */
    private static function generateUniqueShareToken(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $token = OrderWeddingWorkspace::generateShareToken();
            $exists = Db::name('order_wedding_workspace')->where('couple_share_token', $token)->count();
            if ((int)$exists === 0) {
                return $token;
            }
        }
        throw new \RuntimeException('婚礼空间分享令牌生成失败');
    }

    /**
     * @notes 订单基础信息
     */
    private static function formatOrderBasic(array $order): array
    {
        $userId = (int)($order['user_id'] ?? 0);
        $customerName = trim((string)($order['contact_name'] ?? ''));
        if ($customerName === '' && $userId > 0) {
            $customerName = (string)(User::where('id', $userId)->value('nickname') ?? '');
        }

        return [
            'id' => (int)($order['id'] ?? 0),
            'order_sn' => (string)($order['order_sn'] ?? ''),
            'user_id' => $userId,
            'customer_name' => $customerName,
            'contact_name' => (string)($order['contact_name'] ?? ''),
            'contact_mobile' => (string)($order['contact_mobile'] ?? ''),
            'service_date' => (string)($order['service_date'] ?? ''),
            'service_address' => (string)($order['service_address'] ?? ''),
            'order_status' => (int)($order['order_status'] ?? 0),
            'order_status_text' => Order::getStatusText((int)($order['order_status'] ?? 0)),
            'order_type' => (int)($order['order_type'] ?? Order::TYPE_NORMAL),
            'order_type_text' => Order::getOrderTypeText((int)($order['order_type'] ?? Order::TYPE_NORMAL)),
        ];
    }

    // ------------------------------------------------------------------
    // 内部：团队与关联数据
    // ------------------------------------------------------------------

    /**
     * @notes 一键增派的同队成员候选
     */
    private static function loadTeamCandidates(int $operatorStaffId): array
    {
        if ($operatorStaffId <= 0) {
            return [];
        }
        $team = StaffTeamService::getActiveTeamByStaffId($operatorStaffId);
        if (empty($team)) {
            return [];
        }
        $ids = StaffTeamService::getManageStaffIdsByStaffId($operatorStaffId, false);
        if (empty($ids)) {
            return [];
        }

        $rows = Staff::whereIn('id', $ids)
            ->field('id, name, avatar, mobile, category_id')
            ->append(['category_name'])
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $categoryName = (string)($row['category_name'] ?? '');
            $list[] = [
                'team_id' => (int)($team['team_id'] ?? 0),
                'team_name' => (string)($team['display_name'] ?? ($team['team_name'] ?? '')),
                'staff_id' => (int)$row['id'],
                'name' => (string)($row['name'] ?? ''),
                'avatar' => (string)($row['avatar'] ?? ''),
                'mobile' => (string)($row['mobile'] ?? ''),
                'category_name' => $categoryName,
                'role' => WeddingWorkspaceAccessService::inferCrewRoleByCategory($categoryName),
            ];
        }
        return $list;
    }

    /**
     * @notes 物资绑定进度
     */
    private static function buildMaterialProgress(int $workspaceId): array
    {
        $total = (int)Db::name('order_material_prop')->where('workspace_id', $workspaceId)->count();
        $ready = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('prepare_status', 'ready')
            ->count();
        $criticalTotal = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('is_critical_prop', 1)
            ->count();
        $criticalReceived = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('is_critical_prop', 1)
            ->whereIn('handover_status', ['director_received', 'returned'])
            ->count();

        return [
            'total' => $total,
            'ready' => $ready,
            'critical_total' => $criticalTotal,
            'critical_received' => $criticalReceived,
            'percent' => $total > 0 ? (int)round($ready * 100 / $total) : 0,
        ];
    }

    /**
     * @notes 致辞提报统计
     */
    private static function buildSpeechProgress(int $workspaceId): array
    {
        $roles = [
            'groom_vow' => false,
            'bride_vow' => false,
            'groom_parent' => false,
            'bride_parent' => false,
            'witness' => false,
        ];
        $rows = Db::name('order_speech_submission')
            ->where('workspace_id', $workspaceId)
            ->field('speech_role, content_text')
            ->select()
            ->toArray();

        $submitted = 0;
        foreach ($rows as $row) {
            $role = (string)($row['speech_role'] ?? '');
            if (!array_key_exists($role, $roles)) {
                continue;
            }
            $hasContent = trim((string)($row['content_text'] ?? '')) !== '';
            $roles[$role] = $hasContent;
            if ($hasContent) {
                $submitted++;
            }
        }

        return [
            'submitted' => $submitted,
            'total' => count($roles),
            'roles' => $roles,
        ];
    }

    /**
     * @notes 新人协同首页物资摘要
     */
    private static function buildMaterialsSummary(int $workspaceId): array
    {
        $total = (int)Db::name('order_material_prop')->where('workspace_id', $workspaceId)->count();
        $ready = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('prepare_status', 'ready')
            ->count();
        $critical = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('is_critical_prop', 1)
            ->count();
        $criticalBound = (int)Db::name('order_material_prop')
            ->where('workspace_id', $workspaceId)
            ->where('is_critical_prop', 1)
            ->where('handover_status', 'with_keeper')
            ->where('keeper_name', '<>', '')
            ->count();

        return [
            'total' => $total,
            'ready_count' => $ready,
            'critical_count' => $critical,
            'critical_keeper_bound_count' => $criticalBound,
        ];
    }

    /**
     * @notes 新人协同首页致辞提报摘要
     */
    private static function buildSpeechesSummary(int $workspaceId): array
    {
        $roles = [
            'groom_vow' => false,
            'bride_vow' => false,
            'groom_parent' => false,
            'bride_parent' => false,
            'witness' => false,
        ];
        $rows = Db::name('order_speech_submission')
            ->where('workspace_id', $workspaceId)
            ->field('speech_role, content_text')
            ->select()
            ->toArray();

        $submitted = 0;
        foreach ($rows as $row) {
            $role = (string)($row['speech_role'] ?? '');
            if (!array_key_exists($role, $roles) || $roles[$role]) {
                continue;
            }
            if (trim((string)($row['content_text'] ?? '')) !== '') {
                $roles[$role] = true;
                $submitted++;
            }
        }

        return [
            'submitted_count' => $submitted,
            'total_roles' => count($roles),
        ];
    }

    /**
     * @notes 新人协同首页全天时间轴摘要
     */
    private static function buildTimelineSummary(int $workspaceId): array
    {
        return [
            'total' => (int)Db::name('order_day_timeline')->where('workspace_id', $workspaceId)->count(),
            'done_count' => (int)Db::name('order_day_timeline')
                ->where('workspace_id', $workspaceId)
                ->where('is_done', 1)
                ->count(),
        ];
    }

    // ------------------------------------------------------------------
    // 内部：仪式编排读写
    // ------------------------------------------------------------------

    /**
     * @notes 可见仪式积木（平台启用 + 本人私有），按标题索引
     */
    private static function loadVisibleBlockMap(int $operatorStaffId): array
    {
        $rows = StaffCeremonyBlockTpl::where(static function ($query) use ($operatorStaffId) {
            $query->where(static function ($platformQuery) {
                $platformQuery->where('owner_type', StaffMusicTrack::OWNER_PLATFORM)
                    ->where('status', StaffMusicTrack::STATUS_ENABLED);
            })->whereOr(static function ($staffQuery) use ($operatorStaffId) {
                $staffQuery->where('owner_type', StaffMusicTrack::OWNER_STAFF)
                    ->where('staff_id', $operatorStaffId);
            });
        })->order('sort', 'desc')->order('id', 'asc')->select()->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(string)$row['block_title']] = $row;
        }
        return $map;
    }

    /**
     * @notes 可见配乐曲目（平台启用 + 本人私有），按 ID 索引并输出 DTO
     * @param array $blocks
     */
    private static function loadVisibleTrackMap(array $blocks, int $operatorStaffId): array
    {
        $trackIds = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $defaultTrackId = (int)($block['default_track_id'] ?? 0);
            if ($defaultTrackId > 0) {
                $trackIds[] = $defaultTrackId;
            }
            foreach (StaffMusicTrack::decodeArray($block['candidate_track_ids_json'] ?? '') as $candidateId) {
                $candidateId = (int)$candidateId;
                if ($candidateId > 0) {
                    $trackIds[] = $candidateId;
                }
            }
        }
        $trackIds = array_values(array_unique($trackIds));
        if (empty($trackIds)) {
            return [];
        }

        $rows = StaffMusicTrack::whereIn('id', $trackIds)
            ->where(static function ($query) use ($operatorStaffId) {
                $query->where(static function ($platformQuery) {
                    $platformQuery->where('owner_type', StaffMusicTrack::OWNER_PLATFORM)
                        ->where('status', StaffMusicTrack::STATUS_ENABLED);
                })->whereOr(static function ($staffQuery) use ($operatorStaffId) {
                    $staffQuery->where('owner_type', StaffMusicTrack::OWNER_STAFF)
                        ->where('staff_id', $operatorStaffId);
                });
            })
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = StaffMusicTrack::formatRow($row);
        }
        return $map;
    }

    /**
     * @notes 组装候选曲快照（完整 WeddingMusicTrackDto 数组）
     */
    private static function buildCandidateSnapshot(array $candidateIds, array $trackMap): array
    {
        $snapshot = [];
        $seen = [];
        foreach (array_values(array_unique(array_map('intval', $candidateIds))) as $trackId) {
            if ($trackId <= 0 || isset($seen[$trackId]) || !isset($trackMap[$trackId])) {
                continue;
            }
            $seen[$trackId] = true;
            $snapshot[] = $trackMap[$trackId];
        }
        return $snapshot;
    }

    /**
     * @notes 读取最新仪式流程版本原始行
     */
    private static function latestProgramRow(int $workspaceId): ?array
    {
        $row = OrderCeremonyProgram::where('workspace_id', $workspaceId)
            ->order('version_no', 'desc')
            ->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * @notes 版本列表摘要
     */
    private static function loadProgramVersions(int $workspaceId): array
    {
        $rows = OrderCeremonyProgram::where('workspace_id', $workspaceId)
            ->order('version_no', 'desc')
            ->select()
            ->toArray();

        $versions = [];
        foreach ($rows as $row) {
            $versions[] = [
                'id' => (int)($row['id'] ?? 0),
                'version_no' => (int)($row['version_no'] ?? 0),
                'title' => (string)($row['title'] ?? ''),
                'is_locked_snapshot' => (int)($row['is_locked_snapshot'] ?? 0),
                'create_time' => (int)($row['create_time'] ?? 0),
                'update_time' => (int)($row['update_time'] ?? 0),
            ];
        }
        return $versions;
    }

    /**
     * @notes 纯逻辑解析婚礼流程四版本指针及各消费端目标版本号（无 DB 依赖）
     * @param array $workspace 主舱记录（含 ceremony_status / published_version / confirmed_version / live_version）
     * @param int[] $availableVersionNos 已有版本列表（正整数数组）
     * @return array{
     *   draft_version:int,
     *   published_version:int,
     *   confirmed_version:int,
     *   live_version:int,
     *   couple_visible_version:int,
     *   execution_version:int,
     *   memorial_version:int,
     *   has_unpublished_draft:bool
     * }
     */
    public static function resolveVersionPointers(array $workspace, array $availableVersionNos): array
    {
        // 1. 过滤为正整数、去重、降序
        $sorted = [];
        foreach ($availableVersionNos as $no) {
            $no = (int)$no;
            if ($no > 0 && !in_array($no, $sorted, true)) {
                $sorted[] = $no;
            }
        }
        rsort($sorted);
        $draftVersion = $sorted[0] ?? 0;

        // 2. 确认版本
        $confirmedVersion = max(0, (int)($workspace['confirmed_version'] ?? 0));

        // 3. 发布版本（兼容历史未迁移旧行）
        $publishedVersion = max(0, (int)($workspace['published_version'] ?? 0));
        if ($publishedVersion === 0) {
            if ($confirmedVersion > 0) {
                $publishedVersion = $confirmedVersion;
            } elseif ((string)($workspace['ceremony_status'] ?? '') === OrderWeddingWorkspace::CEREMONY_PUBLISHED) {
                $publishedVersion = $draftVersion;
            }
        }

        // 4. 执行版本（绝不回退到未发布未确认的草稿）
        $liveVersion = max(0, (int)($workspace['live_version'] ?? 0));
        if ($liveVersion === 0) {
            if ($confirmedVersion > 0) {
                $liveVersion = $confirmedVersion;
            } else {
                $liveVersion = $publishedVersion;
            }
        }

        // 5. 消费端目标版本
        $coupleVisibleVersion = $publishedVersion > 0 ? $publishedVersion : $confirmedVersion;
        $executionVersion = $liveVersion > 0 ? $liveVersion : ($confirmedVersion > 0 ? $confirmedVersion : $publishedVersion);
        $memorialVersion = $confirmedVersion > 0 ? $confirmedVersion : ($liveVersion > 0 ? $liveVersion : $publishedVersion);
        $hasUnpublishedDraft = $draftVersion > 0 && $draftVersion > $publishedVersion;

        return [
            'draft_version' => $draftVersion,
            'published_version' => $publishedVersion,
            'confirmed_version' => $confirmedVersion,
            'live_version' => $liveVersion,
            'couple_visible_version' => $coupleVisibleVersion,
            'execution_version' => $executionVersion,
            'memorial_version' => $memorialVersion,
            'has_unpublished_draft' => $hasUnpublishedDraft,
        ];
    }

    /**
     * @notes 按版本号读取流程原始行（versionNo <= 0 直接返回 null）
     */
    public static function findProgramRowByVersion(int $workspaceId, int $versionNo): ?array
    {
        if ($versionNo <= 0) {
            return null;
        }
        $row = OrderCeremonyProgram::where('workspace_id', $workspaceId)
            ->where('version_no', $versionNo)
            ->find();
        return $row ? $row->toArray() : null;
    }

    /**
     * @notes 解析新人可见版本对应的流程原始行（未发布返回 null，绝不暴露草稿）
     */
    public static function resolveCoupleProgramRow(int $workspaceId, array $workspace): ?array
    {
        $available = self::loadAvailableVersionNos($workspaceId);
        $pointers = self::resolveVersionPointers($workspace, $available);
        return self::findProgramRowByVersion($workspaceId, $pointers['couple_visible_version']);
    }

    /**
     * @notes 解析现场执行版本对应的流程原始行
     */
    public static function resolveExecutionProgramRow(int $workspaceId, array $workspace): ?array
    {
        $available = self::loadAvailableVersionNos($workspaceId);
        $pointers = self::resolveVersionPointers($workspace, $available);
        return self::findProgramRowByVersion($workspaceId, $pointers['execution_version']);
    }

    /**
     * @notes 解析声音纪念卡履约版本对应的流程原始行
     */
    public static function resolveMemorialProgramRow(int $workspaceId, array $workspace): ?array
    {
        $available = self::loadAvailableVersionNos($workspaceId);
        $pointers = self::resolveVersionPointers($workspace, $available);
        return self::findProgramRowByVersion($workspaceId, $pointers['memorial_version']);
    }

    /**
     * @notes 读取该主舱已有版本号列表（正整数）
     */
    private static function loadAvailableVersionNos(int $workspaceId): array
    {
        $rows = OrderCeremonyProgram::where('workspace_id', $workspaceId)->column('version_no');
        return array_values(array_filter(array_map('intval', $rows), static fn (int $v): bool => $v > 0));
    }

    /**
     * @notes 写入流程版本：未锁定则覆盖，已锁定则派生新版本
     */
    private static function persistProgram(OrderWeddingWorkspace $workspaceModel, string $title, array $acts, array $summary): array
    {
        $workspaceId = (int)$workspaceModel->id;
        $latest = OrderCeremonyProgram::where('workspace_id', $workspaceId)
            ->order('version_no', 'desc')
            ->find();
        $now = time();
        $storedActs = self::encodeJson(self::toStorageActs($acts));
        $storedSummary = self::encodeJson($summary);

        // 已锁定快照或已发布/确认版本，必须派生新草稿，绝不原地覆写
        $publishedVer = (int)($workspaceModel->published_version ?? 0);
        $confirmedVer = (int)($workspaceModel->confirmed_version ?? 0);
        $mustDerive = $latest !== null && (
            (int)$latest->is_locked_snapshot === 1
            || (int)$latest->version_no <= max($publishedVer, $confirmedVer)
            || (string)$workspaceModel->ceremony_status === OrderWeddingWorkspace::CEREMONY_PUBLISHED
        );

        if ($latest !== null && !$mustDerive) {
            OrderCeremonyProgram::where('id', (int)$latest->id)->update([
                'title' => $title,
                'summary_json' => $storedSummary,
                'acts_json' => $storedActs,
                'update_time' => $now,
            ]);
            $programId = (int)$latest->id;
        } else {
            $versionNo = $latest !== null ? (int)$latest->version_no + 1 : 1;
            $model = OrderCeremonyProgram::create([
                'workspace_id' => $workspaceId,
                'version_no' => $versionNo,
                'title' => $title,
                'summary_json' => $storedSummary,
                'acts_json' => $storedActs,
                'current_live_scene_no' => 0,
                'is_locked_snapshot' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $programId = (int)$model->getKey();
        }

        if ((string)$workspaceModel->ceremony_status !== OrderWeddingWorkspace::CEREMONY_DRAFT) {
            OrderWeddingWorkspace::where('id', $workspaceId)->update([
                'ceremony_status' => OrderWeddingWorkspace::CEREMONY_DRAFT,
                'update_time' => $now,
            ]);
        }

        $freshWorkspace = OrderWeddingWorkspace::where('id', $workspaceId)->find();
        $freshProgram = OrderCeremonyProgram::where('id', $programId)->find();

        return [
            'workspace' => OrderWeddingWorkspace::formatRow($freshWorkspace ? $freshWorkspace->toArray() : []),
            'program' => OrderCeremonyProgram::formatRow($freshProgram ? $freshProgram->toArray() : []),
            'program_versions' => self::loadProgramVersions($workspaceId),
        ];
    }

    /**
     * @notes 更新流程内容（保留版本锁定状态；已签署锁定快照不可改写）
     */
    private static function updateProgramContent(int $programId, array $acts, ?array $summary): void
    {
        $target = OrderCeremonyProgram::where('id', $programId)->find();
        if (!$target) {
            throw new \RuntimeException('仪式流程版本不存在');
        }
        if ((int)$target->is_locked_snapshot === 1) {
            throw new \RuntimeException('已签署锁定快照不可改写');
        }

        $normalized = OrderCeremonyProgram::normalizeActs($acts);
        $data = [
            'acts_json' => self::encodeJson(self::toStorageActs($normalized)),
            'update_time' => time(),
        ];
        if ($summary !== null) {
            $data['summary_json'] = self::encodeJson($summary);
        }
        OrderCeremonyProgram::where('id', $programId)->update($data);
    }

    /**
     * @notes 转为存储形态（剥离本站域名的音频 / 情绪图地址）
     */
    private static function toStorageActs(array $acts): array
    {
        foreach ($acts as $actIndex => $act) {
            if (!is_array($act)) {
                continue;
            }
            foreach ((array)($act['audio_blocks'] ?? []) as $blockIndex => $block) {
                if (!is_array($block)) {
                    continue;
                }
                $acts[$actIndex]['audio_blocks'][$blockIndex]['audio_url'] = self::storeUrl($block['audio_url'] ?? '');
                foreach ((array)($block['scenes'] ?? []) as $sceneIndex => $scene) {
                    if (!is_array($scene)) {
                        continue;
                    }
                    $acts[$actIndex]['audio_blocks'][$blockIndex]['scenes'][$sceneIndex]['mood_image_url'] =
                        self::storeUrl($scene['mood_image_url'] ?? '');
                }
            }
        }
        return $acts;
    }

    private static function storeUrl($raw): string
    {
        $url = trim((string)$raw);
        return $url === '' ? '' : FileService::setFileUrl($url);
    }

    // ------------------------------------------------------------------
    // 内部：数据清洗与分享路径
    // ------------------------------------------------------------------

    /**
     * @notes 合并避讳项（按标题 + 内容去重）
     */
    private static function mergeTabooAlerts(array $existing, array $incoming): array
    {
        $merged = self::normalizeTabooAlerts($existing);
        $seen = [];
        foreach ($merged as $item) {
            $seen[md5($item['title'] . '|' . $item['content'])] = true;
        }
        foreach (self::normalizeTabooAlerts($incoming) as $item) {
            $key = md5($item['title'] . '|' . $item['content']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $merged[] = $item;
            }
        }
        return $merged;
    }

    /**
     * @notes 清洗证婚人 / 领导头衔
     */
    private static function normalizeVipTitles($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $list = [];
        foreach ((array)$raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string)($item['name'] ?? ''));
            $title = trim((string)($item['title'] ?? ''));
            if ($name === '' && $title === '') {
                continue;
            }
            $list[] = [
                'name' => $name,
                'title' => $title,
                'pinyin' => trim((string)($item['pinyin'] ?? '')),
                'note' => trim((string)($item['note'] ?? '')),
            ];
        }
        return $list;
    }

    /**
     * @notes 清洗避讳红线
     */
    private static function normalizeTabooAlerts($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $list = [];
        foreach ((array)$raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $content = trim((string)($item['content'] ?? ''));
            $title = trim((string)($item['title'] ?? ''));
            if ($content === '' && $title === '') {
                continue;
            }
            $list[] = [
                'title' => $title !== '' ? $title : '避讳提醒',
                'content' => $content,
                'highlight' => (bool)($item['highlight'] ?? true),
            ];
        }
        return $list;
    }

    /**
     * @notes 清洗增派铁三角成员（去重 staff_id，补全姓名头像）
     */
    private static function normalizeCollaborators($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        $items = [];
        $staffIds = [];
        foreach ((array)$raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $staffId = (int)($item['staff_id'] ?? 0);
            if ($staffId <= 0) {
                continue;
            }
            $role = (string)($item['role'] ?? 'mc');
            if (!in_array($role, ['mc', 'butler', 'director'], true)) {
                $role = 'mc';
            }
            $items[$staffId] = [
                'role' => $role,
                'staff_id' => $staffId,
                'name' => trim((string)($item['name'] ?? '')),
                'avatar' => trim((string)($item['avatar'] ?? '')),
                'mobile' => trim((string)($item['mobile'] ?? '')),
                'category_name' => trim((string)($item['category_name'] ?? '')),
            ];
            $staffIds[] = $staffId;
        }
        if (empty($items)) {
            return [];
        }

        $staffRows = Staff::whereIn('id', array_values(array_unique($staffIds)))
            ->field('id, name, avatar, mobile, category_id')
            ->append(['category_name'])
            ->select()
            ->toArray();
        $staffMap = [];
        foreach ($staffRows as $row) {
            $staffMap[(int)$row['id']] = $row;
        }

        $list = [];
        foreach ($items as $staffId => $item) {
            $staff = $staffMap[$staffId] ?? null;
            if ($item['name'] === '' && $staff) {
                $item['name'] = (string)($staff['name'] ?? '');
            }
            if ($item['avatar'] === '' && $staff) {
                $item['avatar'] = (string)($staff['avatar'] ?? '');
            }
            if ($item['mobile'] === '' && $staff) {
                $item['mobile'] = (string)($staff['mobile'] ?? '');
            }
            if ($item['category_name'] === '' && $staff) {
                $item['category_name'] = (string)($staff['category_name'] ?? '');
            }
            $list[] = $item;
        }
        return $list;
    }

    private static function buildRehearsalSharePath(string $shareToken): string
    {
        return self::REHEARSAL_PAGE . '?token=' . $shareToken;
    }

    /**
     * @notes 4 类亲友卡片分享路径
     */
    private static function buildKinSharePaths(string $shareToken): array
    {
        $paths = [];
        foreach (self::KIN_SHARE_ROLES as $role => $label) {
            $paths[$role] = [
                'role' => $role,
                'label' => $label,
                'path' => self::KIN_CARD_PAGE . '?token=' . $shareToken . '&role=' . $role,
            ];
        }
        return $paths;
    }

    private static function encodeJson($value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = $decoded === null ? $value : $decoded;
        }
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);
        return $encoded === false ? '' : $encoded;
    }
}
