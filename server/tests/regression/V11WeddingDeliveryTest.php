<?php
declare(strict_types=1);

use app\common\model\order\Order;
use app\common\model\questionnaire\CoupleQuestionnaireTask;
use app\common\model\staff\StaffScheduleConfirmLetter;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\service\CoupleQuestionnaireService;
use app\common\service\SplitQuestionnaireService;
use app\common\service\StaffScheduleConfirmLetterService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingDeliveryService;
use app\common\service\WeddingRelationService;
use app\common\service\WeddingWorkspaceService;
use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';

WeddingTestDbBootstrap::boot('v11_p3_delivery');

$assertCount = 0;
$assert = static function (bool $ok, string $msg) use (&$assertCount): void {
    if (!$ok) throw new RuntimeException('断言失败：' . $msg);
    ++$assertCount;
};
$expectThrow = static function (callable $fn, string $msg) use ($assert): void {
    try {
        $fn();
        $assert(false, '预期抛出异常但成功执行：' . $msg);
    } catch (\Throwable $e) {
        $assert(true, $msg);
    }
};

$now = time();

// 基础测试用户与服务人员
$mkUser = static function (string $nick, string $mobile) use ($now): int {
    return (int)Db::name('user')->insertGetId([
        'sn' => random_int(100000, 999999),
        'nickname' => $nick,
        'real_name' => $nick,
        'account' => 'u_' . $mobile,
        'password' => '',
        'mobile' => $mobile,
        'avatar' => '',
        'create_time' => $now,
        'update_time' => $now,
    ]);
};
$mkStaff = static function (string $name, int $uid) use ($now): int {
    return (int)Db::name('staff')->insertGetId([
        'user_id' => $uid,
        'sn' => 'ST' . random_int(10000, 99999),
        'name' => $name,
        'category_id' => 1,
        'status' => 1,
        'audit_status' => 1,
        'create_time' => $now,
        'update_time' => $now,
    ]);
};
$mkOrder = static function (int $uid, int $staffId, string $date, string $bookingRole = 'groom') use ($now): int {
    $oid = (int)Db::name('order')->insertGetId([
        'order_sn' => 'V11P3' . random_int(100000, 999999),
        'user_id' => $uid,
        'order_status' => Order::STATUS_PENDING_SERVICE,
        'pay_status' => Order::PAY_STATUS_UNPAID,
        'deposit_paid' => 1,
        'balance_paid' => 0,
        'total_amount' => 3000,
        'pay_amount' => 3000,
        'paid_amount' => 1000,
        'deposit_amount' => 1000,
        'balance_amount' => 2000,
        'service_date' => $date,
        'service_address' => '云庭酒店',
        'contact_name' => '林晨',
        'contact_mobile' => '13800001001',
        'booking_role' => $bookingRole,
        'create_time' => $now,
        'update_time' => $now,
    ]);
    Db::name('order_item')->insert([
        'order_id' => $oid,
        'staff_id' => $staffId,
        'staff_name' => '王澈',
        'package_id' => 1,
        'package_name' => '全程主持',
        'price' => 3000,
        'subtotal' => 3000,
        'service_date' => $date,
        'item_status' => 1,
        'confirm_status' => 1,
        'create_time' => $now,
        'update_time' => $now,
    ]);
    return $oid;
};

$groomUid = $mkUser('林晨', '13800001001');
$brideUid = $mkUser('陈曦', '13800001002');
$staffAUid = $mkUser('王澈老师', '13800002001');
$staffBUid = $mkUser('接替老师', '13800002002');
$staffA = $mkStaff('王澈', $staffAUid);
$staffB = $mkStaff('接替老师', $staffBUid);

// 1. 建立双人已绑定婚礼
$order1 = $mkOrder($groomUid, $staffA, '2026-12-20', 'groom');
$w1 = WeddingAccessService::ensureWeddingForOrder(Order::find($order1));
$wedding1Id = (int)$w1['id'];
$inv = WeddingRelationService::createInvitation([
    'wedding_id' => $wedding1Id,
    'order_id' => $order1,
    'invite_kind' => 'partner',
    'my_role' => 'groom',
    'target_role' => 'bride',
    'inviter_type' => 'user',
    'inviter_id' => $groomUid,
]);
WeddingRelationService::acceptInvitation($inv['invite_code'], $brideUid, 'bride', '陈曦', '13800001002');

// =========================================================================
// 场景 A：P0-06 双人分体问卷 + 云草稿 + 公共字段并发锁 + SSOT 写入 + 8.8 换人保密隔离
// =========================================================================
$taskId = (int)Db::name('couple_questionnaire_task')->insertGetId([
    'task_sn' => 'QT_P3_001',
    'order_id' => $order1,
    'wedding_id' => $wedding1Id,
    'user_id' => $groomUid,
    'staff_id' => $staffA,
    'questionnaire_id' => 1,
    'version_id' => 1,
    'version_no' => 1,
    'title_snapshot' => '双人婚前问卷',
    'status' => CoupleQuestionnaireTask::STATUS_PENDING,
    'send_status' => CoupleQuestionnaireTask::SEND_STATUS_SENT,
    'create_time' => $now,
    'update_time' => $now,
]);

// A1: 伴侣（新娘）可读取且写入公共问卷并直接回写 WeddingProfile SSOT（无正则猜题）
$brideTaskDetail = CoupleQuestionnaireService::userTaskDetail($taskId, $brideUid);
$assert(!empty($brideTaskDetail) && !empty($brideTaskDetail['split']), '已绑定新娘应能访问分体婚前问卷');

$savePub1 = SplitQuestionnaireService::saveSection($taskId, $groomUid, 'public', [
    'groom.name' => '林晨',
    'bride.name' => '陈曦',
    'venue.name' => '云庭酒店·星河厅',
    'ceremony.taboo' => '不提旧事,不闹洞房',
], ['is_draft' => false]);
$assert(empty($savePub1['conflict']), '首次写入公共问卷不应冲突');
$assert((int)$savePub1['field_versions']['venue.name'] === 1, '公共字段版本号应递增到 1');

// SSOT 自动同步到 la_wedding_profile 且 extractQuestionnaireSignals 直接读 SSOT
$signals = WeddingWorkspaceService::extractQuestionnaireSignals($order1);
$assert(($signals['source'] ?? '') === 'wedding_profile_ssot', 'extractQuestionnaireSignals 必须优先消费结构化 SSOT 而非正则猜题');
$assert($signals['groom_name'] === '林晨' && $signals['bride_name'] === '陈曦' && count($signals['taboo_alerts']) === 2, '结构化 SSOT 姓名与避讳应准确同步');

// A2: 并发修改检测：新娘持过期版本号 0 修改 venue.name 应返回 conflict 而不静默覆盖
$conflictRes = SplitQuestionnaireService::saveSection($taskId, $brideUid, 'public', [
    'venue.name' => '四季酒店',
], ['is_draft' => true, 'expected_field_versions' => ['venue.name' => 0]]);
$assert(!empty($conflictRes['conflict']) && count($conflictRes['conflicts']) === 1, '公共字段并发修改必须返回冲突比对而不静默覆盖');

// A3: 个人保密问卷隔离 + 8.8 换人后新人员未获本人重授权禁止读取
SplitQuestionnaireService::saveSection($taskId, $brideUid, 'bride_private', [
    'surprise' => '偷偷为林晨准备了手写情书与吉他弹唱',
], ['is_draft' => false, 'secret_from_partner' => true]);

$expectThrow(static fn () => SplitQuestionnaireService::saveSection($taskId, $groomUid, 'bride_private', ['x' => '1']), '新郎禁止越权改写新娘专属问卷');

$groomView = SplitQuestionnaireService::getSplitDetail($taskId, $groomUid);
$assert($groomView['sections']['bride_private']['can_view_content'] === false && empty($groomView['sections']['bride_private']['answers']), '保密答案对伴侣必须完全隔离（0 泄露）');

$staffAView = SplitQuestionnaireService::getSplitDetail($taskId, 0, $staffA);
$assert($staffAView['sections']['bride_private']['can_view_content'] === true && !empty($staffAView['sections']['bride_private']['answers']['surprise']), '原授权服务人员应可查看保密答案');

$staffBViewBefore = SplitQuestionnaireService::getSplitDetail($taskId, 0, $staffB);
$assert($staffBViewBefore['sections']['bride_private']['can_view_content'] === false && $staffBViewBefore['sections']['bride_private']['requires_reauth_for_staff'] === true, '8.8 换人后新服务人员未获本人重授权不得继承保密答案');

SplitQuestionnaireService::authorizeStaffForSecret($taskId, 'bride_private', $brideUid, $staffB, true);
$staffBViewAfter = SplitQuestionnaireService::getSplitDetail($taskId, 0, $staffB);
$assert($staffBViewAfter['sections']['bride_private']['can_view_content'] === true, '8.8 内容本人重授权后新服务人员可查看保密答案');

// =========================================================================
// 场景 B：P0-05 档期确认函双人独立在线回执 + 历史快照保留
// =========================================================================
$letter1 = StaffScheduleConfirmLetter::create([
    'order_id' => $order1,
    'wedding_id' => $wedding1Id,
    'manual_schedule_id' => 0,
    'staff_id' => $staffA,
    'config_id' => 1,
    'version' => 1,
    'is_outdated' => 0,
    'rendered_snapshot' => ['date' => '2026-12-20'],
    'snapshot_hash' => hash('sha256', 'letter_v1'),
    'full_image_url' => '/uploads/letter_v1.png',
    'thumb_image_url' => '/uploads/letter_v1.png',
    'confirm_date' => '2026-12-20',
    'create_time' => $now,
    'update_time' => $now,
]);
WeddingDeliveryService::markDocumentSent('confirm_letter', (int)$letter1->id, 1, (string)$letter1->snapshot_hash, $order1, 'sent', $staffA);

$lettersForGroom = StaffScheduleConfirmLetterService::getCoupleLettersForOrder($order1, $groomUid);
$assert(count($lettersForGroom) === 1 && $lettersForGroom[0]['dual_receipt']['my_receipt_status'] === 'viewed', '新郎查看确认函应记录 viewed 状态');

$signG = StaffScheduleConfirmLetterService::coupleConfirmLetter((int)$letter1->id, $groomUid, '林晨');
$assert($signG['dual_receipt']['groom_receipt']['receipt_status'] === 'confirmed', '新郎在线确认确认函应记录本人 confirmed 回执');
$assert($signG['dual_receipt']['bride_receipt']['receipt_status'] !== 'confirmed', '新郎确认不应代新娘生成确认回执');

$signB = StaffScheduleConfirmLetterService::coupleConfirmLetter((int)$letter1->id, $brideUid, '陈曦');
$assert($signB['dual_receipt']['bride_receipt']['receipt_status'] === 'confirmed', '新娘独立确认确认函应记录本人 confirmed 回执');

// =========================================================================
// 场景 C：P0-07 仪式终版双签 + 跨版本拒签 + 8.4 口头/应急分离 + 11.2 先锁后绑补确认
// =========================================================================
$wsCtx = WeddingWorkspaceService::getOrInitWorkspace($order1, $staffA, false);
$wsId1 = (int)$wsCtx['workspace']['id'];
$actsV1 = [['act_code' => 'act1', 'title' => '第一幕', 'audio_blocks' => [['scenes' => [['scene_no' => 1, 'title' => '入场', 'confirm_status' => 'pending']]]]]];
$hashV1 = OrderCeremonyProgram::computeContentHash($actsV1);
OrderCeremonyProgram::create([
    'workspace_id' => $wsId1,
    'version_no' => 1,
    'title' => '仪式方案 V1',
    'summary_json' => json_encode(['scene_count' => 1]),
    'acts_json' => json_encode($actsV1, JSON_UNESCAPED_UNICODE),
    'current_live_scene_no' => 0,
    'is_locked_snapshot' => 0,
    'create_time' => $now,
    'update_time' => $now,
]);
WeddingWorkspaceService::publishProgram($order1, $staffA, false);

// C1: 双人婚礼，首位确认不锁版，等待伴侣
$resG1 = WeddingWorkspaceService::coupleConfirmFinal(null, $groomUid, $order1, '林晨', 1, $hashV1);
$assert($resG1['awaiting_partner'] === true && (int)$resG1['program']['is_locked_snapshot'] === 0, '双人婚礼单方确认不得直接锁版');
$assert($resG1['dual_receipt']['groom_receipt']['receipt_status'] === 'confirmed', '新郎 V1 回执应为 confirmed');

// C2: 发布 V2 后，尝试对 V1 签署（跨版本拼签）必须被拒绝，且 V1 历史回执不计入 V2
$actsV2 = [['act_code' => 'act1', 'title' => '第一幕修订', 'audio_blocks' => [['scenes' => [['scene_no' => 1, 'title' => '誓言入场', 'confirm_status' => 'pending']]]]]];
$hashV2 = OrderCeremonyProgram::computeContentHash($actsV2);
OrderCeremonyProgram::create([
    'workspace_id' => $wsId1,
    'version_no' => 2,
    'title' => '仪式方案 V2',
    'summary_json' => json_encode(['scene_count' => 1]),
    'acts_json' => json_encode($actsV2, JSON_UNESCAPED_UNICODE),
    'current_live_scene_no' => 0,
    'is_locked_snapshot' => 0,
    'create_time' => $now,
    'update_time' => $now,
]);
WeddingWorkspaceService::publishProgram($order1, $staffA, false);

$expectThrow(static fn () => WeddingWorkspaceService::coupleConfirmFinal(null, $brideUid, $order1, '陈曦', 1, $hashV1), '严禁跨版本拼签（V2 发布后禁止再签 V1）');

$resB2 = WeddingWorkspaceService::coupleConfirmFinal(null, $brideUid, $order1, '陈曦', 2, $hashV2);
$assert($resB2['awaiting_partner'] === true && (int)$resB2['program']['is_locked_snapshot'] === 0, 'V1 的新郎回执不得自动计入 V2');
$resG2 = WeddingWorkspaceService::coupleConfirmFinal(null, $groomUid, $order1, '林晨', 2, $hashV2);
$assert($resG2['awaiting_partner'] === false && (int)$resG2['program']['is_locked_snapshot'] === 1 && (int)$resG2['workspace']['confirmed_version'] === 2, '双方确认同一 V2 版本后应正式锁版');

// C3: 8.4 应急执行与口头确认独立记录
$actsV3 = [['act_code' => 'act1', 'title' => 'V3 临场版', 'audio_blocks' => [['scenes' => [['scene_no' => 1, 'title' => '开场', 'confirm_status' => 'pending']]]]]];
OrderCeremonyProgram::create([
    'workspace_id' => $wsId1,
    'version_no' => 3,
    'title' => '仪式方案 V3',
    'summary_json' => json_encode(['scene_count' => 1]),
    'acts_json' => json_encode($actsV3, JSON_UNESCAPED_UNICODE),
    'current_live_scene_no' => 0,
    'is_locked_snapshot' => 0,
    'create_time' => $now,
    'update_time' => $now,
]);
WeddingWorkspaceService::publishProgram($order1, $staffA, false);
$emerg = WeddingDeliveryService::recordEmergencyExecute($order1, 3, '彩排临场突发调整，已电话知会新郎', $staffA);
$assert($emerg['emergency_execute'] === true && $emerg['sign_mode'] === 'emergency_staff_log' && $emerg['supplemental_confirm_required'] === true, '8.4 应急执行必须独立标记并保持待补确认');

$verbal = WeddingDeliveryService::recordVerbalDualConfirm($order1, 3, '晚间三方通话双方均已口头确认 V3', $staffA);
$assert($verbal['is_locked'] === true && $verbal['sign_mode'] === 'verbal_staff_log' && $verbal['groom_receipt']['receipt_status'] === 'verbal_confirmed', '8.4 口头双确必须区分于在线双签独立留档');

// C4: 11.2 单人锁版后新增伴侣：原执行版本不撤销，新成员补确认
$soloGroom = $mkUser('单人新郎', '13800003001');
$lateBride = $mkUser('后加入新娘', '13800003002');
$soloOrder = $mkOrder($soloGroom, $staffA, '2026-12-26', 'groom');
$soloW = WeddingAccessService::ensureWeddingForOrder(Order::find($soloOrder));
$soloWsCtx = WeddingWorkspaceService::getOrInitWorkspace($soloOrder, $staffA, false);
$soloWsId = (int)$soloWsCtx['workspace']['id'];
OrderCeremonyProgram::create([
    'workspace_id' => $soloWsId,
    'version_no' => 1,
    'title' => '单人版 V1',
    'summary_json' => json_encode(['scene_count' => 1]),
    'acts_json' => json_encode($actsV1, JSON_UNESCAPED_UNICODE),
    'current_live_scene_no' => 0,
    'is_locked_snapshot' => 0,
    'create_time' => $now,
    'update_time' => $now,
]);
WeddingWorkspaceService::publishProgram($soloOrder, $staffA, false);
$soloLock = WeddingWorkspaceService::coupleConfirmFinal(null, $soloGroom, $soloOrder, '单人新郎', 1, $hashV1);
$assert((int)$soloLock['workspace']['live_version'] === 1 && (int)$soloLock['program']['is_locked_snapshot'] === 1, '单人婚礼应单人锁版成功');

$invSolo = WeddingRelationService::createInvitation([
    'wedding_id' => (int)$soloW['id'],
    'order_id' => $soloOrder,
    'invite_kind' => 'partner',
    'my_role' => 'groom',
    'target_role' => 'bride',
    'inviter_type' => 'user',
    'inviter_id' => $soloGroom,
]);
WeddingRelationService::acceptInvitation($invSolo['invite_code'], $lateBride, 'bride', '后加入新娘', '13800003002');
$lateView = WeddingWorkspaceService::getCoupleProgramDetail(null, $lateBride, $soloOrder);
$assert((int)$lateView['workspace']['live_version'] === 1 && $lateView['dual_receipt']['supplemental_confirm_required'] === true && $lateView['dual_receipt']['can_confirm_now'] === true, '11.2 单人锁版后伴侣加入，原执行版不撤销且向新成员发起补确认');
$supp = WeddingWorkspaceService::coupleConfirmFinal(null, $lateBride, $soloOrder, '后加入新娘', 1, (string)$lateView['program']['content_hash']);
$assert($supp['dual_receipt']['supplemental_confirm_required'] === false && $supp['dual_receipt']['bride_receipt']['receipt_status'] === 'confirmed', '11.2 伴侣补确认后双人回执齐全');

// =========================================================================
// 场景 D：三合一统一任务与物资项零分歧同步
// =========================================================================
$mat = OrderMaterialProp::create([
    'workspace_id' => $wsId1,
    'item_name' => '婚戒盒',
    'owner_side' => 'groom',
    'prepare_status' => 'todo',
    'create_time' => $now,
    'update_time' => $now,
]);
$tasks = WeddingDeliveryService::listTasks($wedding1Id, $order1, 'material');
$assert(count($tasks) === 1 && $tasks[0]['title'] === '婚戒盒' && $tasks[0]['status'] === 'todo', '物资项应自动同步到三合一统一任务');
WeddingDeliveryService::toggleTask((int)$tasks[0]['id'], 'done', 'staff', $staffA);
$matFresh = OrderMaterialProp::find((int)$mat->id);
$assert((string)$matFresh->prepare_status === 'ready', '勾选物资任务必须原子同步物资准备状态（零差异）');

// =========================================================================
// 场景 E：P0-12 & 8.2 多单合并双锁版冲突暂缓与解决重签
// =========================================================================
$order2 = $mkOrder($brideUid, $staffA, '2026-12-20', 'bride');
WeddingAccessService::ensureWeddingForOrder(Order::find($order2));
$ws2Ctx = WeddingWorkspaceService::getOrInitWorkspace($order2, $staffA, false);
$wsId2 = (int)$ws2Ctx['workspace']['id'];
OrderCeremonyProgram::create([
    'workspace_id' => $wsId2,
    'version_no' => 1,
    'title' => '另一方已锁版 V1',
    'summary_json' => json_encode(['scene_count' => 1]),
    'acts_json' => json_encode($actsV1, JSON_UNESCAPED_UNICODE),
    'current_live_scene_no' => 0,
    'is_locked_snapshot' => 1,
    'create_time' => $now,
    'update_time' => $now,
]);
OrderWeddingWorkspace::where('id', $wsId2)->update(['ceremony_status' => 'confirmed', 'confirmed_version' => 1, 'live_version' => 1]);

$mergeDeferred = WeddingDeliveryService::requestOrderMerge($wedding1Id, $order2, $brideUid);
$assert($mergeDeferred['status'] === 'conflict_deferred' && $mergeDeferred['conflict_type'] === 'dual_locked_program', '8.2 双方均有锁版时必须暂缓自动合并');
$assert((int)Db::name('wedding')->where('id', $wedding1Id)->value('merge_conflict_status') === 1, '冲突暂缓后婚礼应标记 merge_conflict_status=1');

$resolved = WeddingDeliveryService::resolveMergeConflict((int)$mergeDeferred['id'], $wsId1, 'staff', $staffA, '以主持主舱 V3 为准并重签');
$assert($resolved['status'] === 'merged' && (int)$resolved['resolved_primary_workspace_id'] === $wsId1, '8.2 解决冲突后应确立唯一主工作台');
$assert((int)Db::name('wedding')->where('id', $wedding1Id)->value('merge_conflict_status') === 0, '解决冲突后清除合并冲突标记');
$assert((int)Db::name('order_wedding_workspace')->where('id', $wsId1)->value('published_version') === 4, '解决冲突后应生成新待双签版本 V4（保留历史版本）');

echo 'V11 第三期婚礼聚合、分体问卷、双签与合并测试全部通过，共 ' . $assertCount . ' 项断言' . PHP_EOL;
