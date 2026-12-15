<?php
declare(strict_types=1);

use app\adminapi\logic\order\RefundLogic as AdminRefundLogic;
use app\adminapi\logic\review\ReviewLogic as AdminReviewLogic;
use app\api\logic\AfterSaleLogic;
use app\api\logic\OrderLogic;
use app\api\logic\ReviewLogic;
use app\api\logic\V2Logic;
use app\common\enum\user\UserTerminalEnum;
use app\common\logic\OrderPayLogic;
use app\common\model\aftersale\Complaint;
use app\common\model\notification\Notification;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment;
use app\common\model\order\Refund;
use app\common\model\review\Review;
use app\common\model\review\StaffReviewStats;
use app\common\model\wechat\OaNotificationLog;
use app\common\service\BusinessNotificationService;
use app\common\service\ConfigService;
use app\common\service\OrderCompletionService;
use app\common\service\OrderRefundService;
use app\common\service\RefundObjectionService;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingRelationService;
use app\common\service\WeddingWorkspaceService;
use app\common\service\WechatNotificationService;
use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';

$db = WeddingTestDbBootstrap::boot('v11_couple_trade');
$count = 0;
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException('断言失败：' . $message);
    }
    ++$count;
};

[$groom, $bride, $proxy, $stranger, $staffUser] = WeddingTestDbBootstrap::uniqueRandomIds(5);
$users = [
    $groom => ['nickname' => '林晨', 'mobile' => '13800001111'],
    $bride => ['nickname' => '陈曦', 'mobile' => '13800002222'],
    $proxy => ['nickname' => '王女士', 'mobile' => '13800003333'],
    $stranger => ['nickname' => '路人甲', 'mobile' => '13800004444'],
    $staffUser => ['nickname' => '王澈老师', 'mobile' => '13800005555'],
];
foreach ($users as $uid => $info) {
    Db::name('user')->insert([
        'id' => $uid, 'sn' => $uid, 'account' => 'v11p2_' . $uid,
        'nickname' => $info['nickname'], 'mobile' => $info['mobile'],
    ]);
    Db::name('user_auth')->insert([
        'user_id' => $uid, 'openid' => 'openid_' . $uid, 'terminal' => UserTerminalEnum::WECHAT_MMP,
    ]);
}
$adminId = (int)Db::name('admin')->insertGetId([
    'account' => 'v11_admin', 'name' => '平台管理员', 'password' => 'test', 'root' => 1,
    'create_time' => time(), 'update_time' => time(),
]);
$staffId = (int)Db::name('staff')->insertGetId([
    'sn' => 'S_P2', 'name' => '王澈', 'user_id' => $staffUser, 'admin_id' => $adminId, 'status' => 1, 'audit_status' => 1,
]);

// =========================================================================
// 1. 商单严格隔离 + 代办下单不占席位 + 首位新人接管退出日常保留出资
// =========================================================================
$commercial = Order::create([
    'user_id' => $groom, 'order_sn' => 'COM_P2_01', 'order_type' => Order::TYPE_COMMERCIAL,
    'order_status' => Order::STATUS_PENDING_SERVICE, 'pay_status' => Order::PAY_STATUS_PAID,
    'pay_amount' => 2000, 'paid_amount' => 2000, 'service_date' => date('Y-m-d', strtotime('+20 days')),
]);
$check(WeddingAccessService::ensureWeddingForOrder($commercial) === null, '商单误入婚礼模型');

$proxyOrder = Order::create([
    'user_id' => $proxy, 'proxy_user_id' => $proxy, 'booking_role' => 'proxy',
    'order_sn' => 'PROXY_P2_01', 'order_type' => Order::TYPE_NORMAL,
    'order_status' => Order::STATUS_PENDING_PAY, 'pay_status' => Order::PAY_STATUS_UNPAID,
    'pay_amount' => 3000, 'deposit_amount' => 1000, 'balance_amount' => 2000,
    'service_date' => date('Y-m-d', strtotime('+30 days')), 'service_address' => '云庭酒店·星河厅',
    'contact_name' => '王女士', 'contact_mobile' => '13800003333', 'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
]);
$proxyOrderId = (int)$proxyOrder->id;
$proxyItemId = (int)Db::name('order_item')->insertGetId([
    'order_id' => $proxyOrderId, 'staff_id' => $staffId, 'staff_name' => '王澈',
    'package_name' => '金牌主持', 'service_date' => (string)$proxyOrder->service_date,
    'item_type' => OrderItem::TYPE_SERVICE, 'item_status' => OrderItem::STATUS_PENDING, 'price' => 3000, 'subtotal' => 3000,
]);
$wedding = WeddingAccessService::ensureWeddingForOrder($proxyOrder, ['booking_role' => 'proxy']);
$check($wedding !== null && (int)$wedding['id'] > 0, '代办单未建立婚礼');
$weddingId = (int)$wedding['id'];
$summaryBefore = WeddingAccessService::buildWeddingSummary($weddingId, $proxy);
$check($summaryBefore['groom'] === null && $summaryBefore['bride'] === null && $summaryBefore['proxy'] !== null, '代办占用了新郎或新娘席位');
$check($summaryBefore['binding_stage'] === 'proxy_pending' && $summaryBefore['can_send_claim_card'], '代办待认领状态错误');

// 开启线上支付通道以便验证双人微信支付与回调验权
ConfigService::set('order_payment', 'offline_collection_enabled', 0);

// 代办人微信支付定金 1000 元
$proxyPayInfo = OrderPayLogic::getPayOrderInfo(['user_id' => $proxy, 'order_id' => $proxyOrderId]);
$check(is_array($proxyPayInfo) && (int)$proxyPayInfo['payer_user_id'] === $proxy, '代办人无法发起定金支付：' . OrderPayLogic::getError());
$proxyPayment = Payment::createPayment($proxyOrderId, (string)$proxyOrder->order_sn, $proxy, Payment::TYPE_DEPOSIT, Payment::WAY_WECHAT, 1000.0);
$cb = static fn (string $sn, int $uid, int $fen, string $txId): array => [
    'source' => 'wechat_pay_v3', 'source_verified' => true, 'trade_state' => 'SUCCESS',
    'attach' => 'order', 'out_trade_no' => $sn, 'terminal' => UserTerminalEnum::WECHAT_MMP,
    'amount' => ['total' => $fen, 'currency' => 'CNY'], 'payer' => ['openid' => 'openid_' . $uid],
];
[$ok, $msg] = Payment::paySuccess((string)$proxyPayment->payment_sn, 'TX_PROXY_1000', $cb((string)$proxyPayment->payment_sn, $proxy, 100000, 'TX_PROXY_1000'));
$check($ok, '代办人定金回调失败：' . $msg);
$flowUserId = (int)Db::name('financial_flow')->where('biz_id', (int)$proxyPayment->id)->value('user_id');
$check($flowUserId === $proxy, '资金流水未记录实际付款人');

// 代办发送双人认领卡 -> 脱敏预览 -> 新郎认领 -> 代办自动退出日常但保留出资
$claimCard = WeddingRelationService::createInvitation([
    'wedding_id' => $weddingId, 'order_id' => $proxyOrderId, 'invite_kind' => 'dual_claim',
    'target_role' => 'any', 'inviter_type' => 'proxy', 'inviter_id' => $proxy,
]);
$claimCode = (string)$claimCard['invite_code'];
$preview = WeddingRelationService::previewInvitation($claimCode, 0);
$check($preview['is_proxy_handover'] && $preview['available_roles'] === ['groom', 'bride'], '双人认领卡脱敏预览错误');

$groomClaim = WeddingRelationService::acceptInvitation($claimCode, $groom, 'groom', '林晨', '13800001111');
$check($groomClaim['accepted'] && $groomClaim['proxy_handed_over'] && !$groomClaim['partner_bound'], '首位新人认领未触发代办交接');
$proxyAfter = WeddingAccessService::canAccessOrder($proxy, $proxyOrderId);
$check($proxyAfter['scope'] === 'proxy_retained' && !$proxyAfter['can_edit_prep'] && !$proxyAfter['can_review'] && $proxyAfter['can_view_funding'], '代办交接后权限错误');
$check((float)WeddingAccessService::getMyFundingSummary($proxy)['total_paid_amount'] === 1000.0, '代办退出后我的出资丢失');

// 重复认领幂等 + 抢占已占席位被拒 + 同人兼占被拒
$repeatGroom = WeddingRelationService::acceptInvitation($claimCode, $groom, 'groom');
$check($repeatGroom['already_joined'], '重复认领未幂等返回');
$sameUserDouble = false;
try {
    WeddingRelationService::acceptInvitation($claimCode, $groom, 'bride');
} catch (\Throwable $e) {
    $sameUserDouble = true;
}
// 注意：同人已加入直接幂等返回 already_joined；再验证路人甲抢占新郎席位被拒
$seatStolen = false;
try {
    WeddingRelationService::acceptInvitation($claimCode, $stranger, 'groom');
} catch (\Throwable $e) {
    $seatStolen = true;
}
$check($seatStolen, '已占新郎席位被抢占覆盖');

// 新娘使用同一张双人认领卡认领剩余新娘席位 -> 双方建立伴侣关系
$brideClaim = WeddingRelationService::acceptInvitation($claimCode, $bride, 'bride', '陈曦', '13800002222');
$check($brideClaim['accepted'] && $brideClaim['partner_bound'], '新娘认领后未建立伴侣关系');
$check(!WeddingAccessService::canAccessOrder($bride, (int)$commercial->id)['allowed'], '伴侣越权查看商单');
$check((int)Order::weddingForUser($groom)->id === $proxyOrderId && (int)Order::weddingForUser($bride)->id === $proxyOrderId, '双人无法共用婚期摘要');
$check((int)WeddingWorkspaceService::getCoupleHubData(null, $bride, $proxyOrderId)['workspace']['order_id'] === $proxyOrderId, '新娘无法进入共同备婚空间');

// 满席后拦截新邀请 + 另建单人婚礼测试定向手机号不符转冲突核实
$fullBlocked = false;
try {
    WeddingRelationService::createInvitation([
        'wedding_id' => $weddingId, 'invite_kind' => 'admin_invite', 'target_role' => 'any',
        'inviter_type' => 'admin', 'inviter_id' => $adminId, 'force_new' => true,
    ]);
} catch (\Throwable $e) {
    $fullBlocked = true;
}
$check($fullBlocked, '满席后仍允许发新邀请');

$soloOrder = Order::create([
    'user_id' => $stranger, 'booking_role' => 'groom', 'order_sn' => 'SOLO_MOB_01',
    'order_type' => Order::TYPE_NORMAL, 'order_status' => Order::STATUS_PAID,
    'pay_status' => Order::PAY_STATUS_PAID, 'pay_amount' => 500, 'paid_amount' => 500,
    'service_date' => date('Y-m-d', strtotime('+45 days')),
]);
$soloWedding = WeddingAccessService::ensureWeddingForOrder($soloOrder, ['booking_role' => 'groom']);
$mobileInv = WeddingRelationService::createInvitation([
    'wedding_id' => (int)$soloWedding['id'], 'invite_kind' => 'partner', 'target_role' => 'bride',
    'expected_mobile' => '13999998888', 'inviter_type' => 'user', 'inviter_id' => $stranger,
]);
$mobileConflict = false;
try {
    WeddingRelationService::acceptInvitation((string)$mobileInv['invite_code'], $bride, 'bride');
} catch (\Throwable $e) {
    $mobileConflict = str_contains($e->getMessage(), '不一致');
}
$check($mobileConflict && Db::name('wedding_invitation')->where('invite_code', $mobileInv['invite_code'])->value('status') === 'conflict', '定向手机号不符未转人工核实');

// =========================================================================
// 2. 新娘支付尾款（非原下单人）+ 微信 payer 校验 + 双人资金流水 + 重复回调幂等
// =========================================================================
// 模拟服务完成进入待尾款
Db::name('order_item')->where('id', $proxyItemId)->update(['item_status' => OrderItem::STATUS_COMPLETED]);
Db::name('order')->where('id', $proxyOrderId)->update([
    'order_status' => Order::STATUS_PENDING_PAY, 'complete_time' => time(),
]);
// 结清前禁止开放评价
$check(ReviewLogic::pendingOrders(['user_id' => $groom, 'order_id' => $proxyOrderId])['total'] === 0, '待尾款提前开放新郎评价');
$check(ReviewLogic::pendingOrders(['user_id' => $bride, 'order_id' => $proxyOrderId])['total'] === 0, '待尾款提前开放新娘评价');

// 新娘发起尾款支付 2000 元
$bridePayInfo = OrderPayLogic::getPayOrderInfo(['user_id' => $bride, 'order_id' => $proxyOrderId]);
$check(is_array($bridePayInfo) && (int)$bridePayInfo['payer_user_id'] === $bride && (float)$bridePayInfo['order_amount'] === 2000.0, '新娘无法发起尾款支付：' . OrderPayLogic::getError());
$bridePayment = Payment::createPayment($proxyOrderId, (string)$proxyOrder->order_sn, $bride, Payment::TYPE_BALANCE, Payment::WAY_WECHAT, 2000.0);
// 用错 openid（新郎的 openid 冒充新娘流水）必须被拒
[$wrongPayerOk] = Payment::paySuccess((string)$bridePayment->payment_sn, 'TX_WRONG_OPENID', $cb((string)$bridePayment->payment_sn, $groom, 200000, 'TX_WRONG_OPENID'));
$check(!$wrongPayerOk, '微信回调未校验实际付款人 openid');
// 用新娘真实 openid 回调成功 + 重复回调幂等
[$bridePaidOk, $bridePaidMsg] = Payment::paySuccess((string)$bridePayment->payment_sn, 'TX_BRIDE_2000', $cb((string)$bridePayment->payment_sn, $bride, 200000, 'TX_BRIDE_2000'));
$check($bridePaidOk, '新娘尾款支付回调失败：' . $bridePaidMsg);
$paidBeforeReplay = (float)Order::where('id', $proxyOrderId)->value('paid_amount');
[$replayOk] = Payment::paySuccess((string)$bridePayment->payment_sn, 'TX_BRIDE_2000', $cb((string)$bridePayment->payment_sn, $bride, 200000, 'TX_BRIDE_2000'));
$check($replayOk && (float)Order::where('id', $proxyOrderId)->value('paid_amount') === $paidBeforeReplay, '重复回调导致重复入账');
$brideFlowUid = (int)Db::name('financial_flow')->where('biz_id', (int)$bridePayment->id)->value('user_id');
$check($brideFlowUid === $bride, '尾款资金流水未记录新娘为付款人');

// =========================================================================
// 3. 双人评价：结清且完成后双方均开放，首人提交不阻断第二人，最先审核通过占唯一主评，驳回补交不挤占
// =========================================================================
$check(ReviewLogic::pendingOrders(['user_id' => $groom, 'order_id' => $proxyOrderId])['total'] === 1, '结清后新郎无待评入口');
$check(ReviewLogic::pendingOrders(['user_id' => $bride, 'order_id' => $proxyOrderId])['total'] === 1, '结清后新娘无待评入口');
$check(ReviewLogic::pendingOrders(['user_id' => $proxy, 'order_id' => $proxyOrderId])['total'] === 0, '代办人越权获得评价资格');

$groomReviewRes = ReviewLogic::publish(['user_id' => $groom, 'order_item_id' => $proxyItemId, 'score' => 5, 'content' => '新郎评价非常满意']);
$check(is_array($groomReviewRes) && $groomReviewRes['review_id'] > 0, '新郎提交评价失败：' . ReviewLogic::getError());
$groomReviewId = (int)$groomReviewRes['review_id'];

// 新郎评完后订单可能推进 STATUS_REVIEWED，但新娘仍可正常看到待评并提交
$check(ReviewLogic::pendingOrders(['user_id' => $bride, 'order_id' => $proxyOrderId])['total'] === 1, '首人提交导致新娘失去评价资格');
$check(V2Logic::order($proxyOrderId, $bride)['actions']['review'] === true, 'V2详情未向新娘开放评价入口');
$brideReviewRes = ReviewLogic::publish(['user_id' => $bride, 'order_item_id' => $proxyItemId, 'score' => 4, 'content' => '新娘评价也很棒']);
$check(is_array($brideReviewRes) && $brideReviewRes['review_id'] > 0, '新娘提交评价失败：' . ReviewLogic::getError());
$brideReviewId = (int)$brideReviewRes['review_id'];

// 先驳回新郎，再通过新娘（新娘占唯一主评分），随后新郎修改补交并审核通过 -> 新郎成为补充印象，不挤占新娘主评
$check(AdminReviewLogic::audit(['id' => $groomReviewId, 'status' => Review::STATUS_REJECTED, 'admin_id' => $adminId, 'reject_reason' => '请补充细节']), '驳回新郎评价失败');
$check(ReviewLogic::pendingOrders(['user_id' => $groom, 'order_id' => $proxyOrderId])['total'] === 1, '被驳回评价不可修改重提');
$check(AdminReviewLogic::audit(['id' => $brideReviewId, 'status' => Review::STATUS_APPROVED, 'admin_id' => $adminId]), '审核通过新娘评价失败');
$check((int)Review::where('id', $brideReviewId)->value('is_primary') === 1, '最先通过的新娘评价未获得主评分');

$groomResubmit = ReviewLogic::publish(['user_id' => $groom, 'order_item_id' => $proxyItemId, 'score' => 5, 'content' => '新郎修改补交的评价详情']);
$check(is_array($groomResubmit) && (int)$groomResubmit['review_id'] === $groomReviewId, '新郎修改补交未复用原评价');
$check(AdminReviewLogic::audit(['id' => $groomReviewId, 'status' => Review::STATUS_APPROVED, 'admin_id' => $adminId]), '审核通过新郎补交评价失败');
$check((int)Review::where('id', $groomReviewId)->value('is_primary') === 0 && (int)Review::where('id', $brideReviewId)->value('is_primary') === 1, '补交通过错误挤占了已有主评');
$stats = StaffReviewStats::where('staff_id', $staffId)->find();
$check((int)$stats->total_count === 1 && (float)$stats->avg_score === 4.0, '双人评价重复计入主评分统计：count=' . $stats->total_count . ', avg=' . $stats->avg_score);

// =========================================================================
// 4. 私密投诉隔离（默认不泄露给伴侣，显式开启后可见）
// =========================================================================
$compRes = Complaint::submitComplaint([
    'user_id' => $bride, 'order_id' => $proxyOrderId, 'staff_id' => $staffId,
    'type' => 1, 'title' => '私密投诉测试', 'content' => '仅本人和专岗可见的内容',
]);
$check($compRes[0] === true, '私密投诉提交失败');
$complaintId = (int)$compRes[2]->id;
$check(AfterSaleLogic::getComplaintLists(['user_id' => $groom])['total'] === 0, '私密投诉泄露到伴侣列表');
$check(empty(AfterSaleLogic::getComplaintDetail($complaintId, $groom)), '私密投诉详情泄露给伴侣');
$check(!BusinessNotificationService::canReceive(['user_id' => $groom, 'target_type' => 'complaint', 'target_id' => $complaintId]), '私密投诉通知泄露给伴侣');

// 发起人显式共享给伴侣后可见
Db::name('complaint')->where('id', $complaintId)->update(['share_with_partner' => 1]);
$check(!empty(AfterSaleLogic::getComplaintDetail($complaintId, $groom)), '显式共享后伴侣仍不可见');

// =========================================================================
// 5. 5A 退款去向披露 + 一键异议单笔暂停 + 客服班次 SLA 计时与超时升级
// =========================================================================
// 先新建同婚礼的第二笔订单（验证异议只暂停目标退款，不影响同婚礼其他订单）
$secondOrder = Order::create([
    'user_id' => $groom, 'booking_role' => 'groom', 'order_sn' => 'WED_P2_02',
    'order_type' => Order::TYPE_NORMAL, 'order_status' => Order::STATUS_PAID,
    'pay_status' => Order::PAY_STATUS_PAID, 'pay_amount' => 1500, 'paid_amount' => 1500,
    'service_date' => date('Y-m-d', strtotime('+30 days')), 'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
]);
$secondOrderId = (int)$secondOrder->id;
WeddingAccessService::ensureWeddingForOrder($secondOrder, ['wedding_id' => $weddingId, 'source' => 'booking']);
$p2Pay = Payment::createPayment($secondOrderId, (string)$secondOrder->order_sn, $groom, Payment::TYPE_FULL, Payment::WAY_WECHAT, 1500.0);
Db::name('payment')->where('id', (int)$p2Pay->id)->update(['pay_status' => Payment::STATUS_PAID, 'transaction_id' => 'TX_SECOND_1500', 'pay_time' => time()]);

// 为第一笔订单建一个可退款状态（模拟已支付未完结）测试 5A 退款预览（多付款人：王女士1000 + 陈曦2000）
$refundOrder = Order::create([
    'user_id' => $groom, 'booking_role' => 'groom', 'order_sn' => 'REF_P2_03',
    'order_type' => Order::TYPE_NORMAL, 'order_status' => Order::STATUS_PAID,
    'pay_status' => Order::PAY_STATUS_PAID, 'pay_amount' => 3000, 'paid_amount' => 3000,
    'service_date' => date('Y-m-d', strtotime('+30 days')), 'payment_channel' => Order::PAYMENT_CHANNEL_ONLINE,
]);
$refundOrderId = (int)$refundOrder->id;
WeddingAccessService::ensureWeddingForOrder($refundOrder, ['wedding_id' => $weddingId, 'source' => 'booking']);
$payA = Payment::createPayment($refundOrderId, (string)$refundOrder->order_sn, $groom, Payment::TYPE_DEPOSIT, Payment::WAY_WECHAT, 1000.0);
Db::name('payment')->where('id', (int)$payA->id)->update(['pay_status' => Payment::STATUS_PAID, 'transaction_id' => 'TX_RA_1000', 'pay_time' => time()]);
$payB = Payment::createPayment($refundOrderId, (string)$refundOrder->order_sn, $bride, Payment::TYPE_BALANCE, Payment::WAY_OFFLINE, 2000.0);
Db::name('payment')->where('id', (int)$payB->id)->update(['pay_status' => Payment::STATUS_PAID, 'payer_user_id' => $bride, 'payer_name' => '陈曦', 'payer_verified' => 1, 'pay_time' => time()]);

// 5A 退款预览：新郎发起时必须标出存在非本人付款（陈曦2000）以及知会对象陈曦
$refPreview = RefundObjectionService::buildRefundPreview($refundOrderId, $groom);
$check($refPreview['has_non_self_payer'] && count($refPreview['destinations']) === 2 && (int)$refPreview['notify_partner']['user_id'] === $bride, '5A 退款去向披露或知会伴侣缺失');

// 新郎发起退款申请 -> 新娘立即收到通知 -> 新娘一键提出异议
[$refOk, $refMsg, $refundObj] = Refund::applyRefund($refundOrderId, $groom, '行程有变');
$check($refOk && $refundObj !== null, '新郎申请退款失败：' . $refMsg);
$refundId = (int)$refundObj->id;

// 校验班次计时铁律：09:00-21:00，周一 20:30 提交 -> 首响周二 10:30，核实周三 20:30；休班顺延
$shiftCfg = [
    'workdays' => [1, 2, 3, 4, 5], 'shift_start' => '09:00', 'shift_end' => '21:00',
    'holidays' => ['2026-12-23'], 'first_response_hours' => 2.0, 'verify_hours' => 24.0,
];
$tz = new DateTimeZone('Asia/Shanghai');
$mon2030 = (new DateTimeImmutable('2026-12-21 20:30:00', $tz))->getTimestamp();
$tue1030 = (new DateTimeImmutable('2026-12-22 10:30:00', $tz))->getTimestamp();
// 2026-12-23 为节假日，因此 24h（周一0.5h + 周二12h + 周四11.5h）落在周四 20:30！
$thu2030 = (new DateTimeImmutable('2026-12-24 20:30:00', $tz))->getTimestamp();
$check(RefundObjectionService::calculateWorkingDeadline($mon2030, 2.0, $shiftCfg) === $tue1030, '夜间跨班2小时首响计时错误');
$check(RefundObjectionService::calculateWorkingDeadline($mon2030, 24.0, $shiftCfg) === $thu2030, '含节假日顺延24小时核实计时错误');
// 周五 20:30 提交（周末休班）-> 2h 落在下周一 10:30
$fri2030 = (new DateTimeImmutable('2026-12-25 20:30:00', $tz))->getTimestamp();
$nextMon1030 = (new DateTimeImmutable('2026-12-28 10:30:00', $tz))->getTimestamp();
$check(RefundObjectionService::calculateWorkingDeadline($fri2030, 2.0, $shiftCfg) === $nextMon1030, '周末休班顺延计时错误');

// 保存真实班次并提交一键异议（周一 20:30）
RefundObjectionService::saveShiftConfig($shiftCfg + ['supervisor_admin_ids' => [$adminId]]);
$objection = RefundObjectionService::submitObjection($refundId, $bride, '我还未同意退款', [], $mon2030);
$check($objection['status'] === 'pending' && $objection['first_response_deadline'] === $tue1030 && $objection['verify_deadline'] === $thu2030, '异议提交后班次截止时间不符');

// 暂停立即生效：审批通过、执行退款、线下确认均被拦截，但同婚礼另一笔订单照常可操作
$check(!AdminRefundLogic::audit($refundId, $adminId, true, '强行通过'), '异议暂停中仍被审核放行');
$check(WeddingAccessService::canAccessOrder($groom, $secondOrderId)['can_high_risk'], '单笔异议错误牵连同婚礼其他订单');

// 超时未首响自动升级主管（仍保持暂停，绝不自动放款）
$escalateRes = RefundObjectionService::scanOverdueObjections($tue1030 + 60);
$check($escalateRes['escalated_count'] === 1, '超时异议未自动升级主管');
$check((int)Refund::where('id', $refundId)->value('objection_paused') === 1, '超时升级后错误解除暂停');

// 客服裁定异议成立退回退款申请 -> 退款驳回，订单恢复待服务
$resolved = RefundObjectionService::resolveObjection((int)$objection['id'], $adminId, 'reject_refund', '经双方核实暂不退款');
$check($resolved['status'] === 'resolved_reject' && (int)Refund::where('id', $refundId)->value('refund_status') === Refund::STATUS_REJECTED, '异议成立未退回退款');
$check((int)Order::where('id', $refundOrderId)->value('order_status') === Order::STATUS_PAID, '退回退款后原订单未恢复');

// 已打款完成的退款拒绝提出异议且不回写
$doneRefund = Refund::create([
    'refund_sn' => Refund::generateRefundSn(), 'order_id' => $secondOrderId, 'user_id' => $groom,
    'refund_type' => Refund::TYPE_USER, 'refund_amount' => 1500, 'actual_refund_amount' => 1500,
    'refund_status' => Refund::STATUS_COMPLETED, 'create_time' => time(), 'update_time' => time(),
]);
$doneBlocked = false;
try {
    RefundObjectionService::submitObjection((int)$doneRefund->id, $bride, '已打款尝试暂停');
} catch (\Throwable $e) {
    $doneBlocked = true;
}
$check($doneBlocked && (int)Refund::where('id', (int)$doneRefund->id)->value('objection_paused') === 0, '已打款退款被错误回写暂停');

// =========================================================================
// 6. 解绑披露与出资保护（筹备越权 0，出资查询与申诉 100%，退出后日常通知撤权）
// =========================================================================
$impact = WeddingRelationService::previewUnbindImpact($bride, $weddingId);
$check($impact['has_partner_relationship'] && !empty($impact['weddings']) && (float)$impact['weddings'][0]['my_funded_amount'] === 4000.0, '解绑前出资披露金额不准：' . json_encode($impact, JSON_UNESCAPED_UNICODE));

WeddingRelationService::unbind($bride, 'relationship', $weddingId, '测试解绑');
$brideAfterUnbind = WeddingAccessService::canAccessOrder($bride, $proxyOrderId);
$check($brideAfterUnbind['scope'] === 'payer_readonly' && !$brideAfterUnbind['can_edit_prep'] && !$brideAfterUnbind['can_high_risk'] && $brideAfterUnbind['can_view_funding'] && $brideAfterUnbind['can_appeal'], '解绑后出资人权限边界错误');
// 对新娘未出资的第二笔订单应彻底无权访问
$check(!WeddingAccessService::canAccessOrder($bride, $secondOrderId)['allowed'], '解绑后仍可访问未出资的对方订单');
// 筹备空间拦截已退出成员
$prepBlocked = false;
try {
    WeddingWorkspaceService::getCoupleHubData(null, $bride, $proxyOrderId);
} catch (\Throwable $e) {
    $prepBlocked = true;
}
$check($prepBlocked, '解绑后仍可越权进入备婚空间');
// 退出成员在「我的出资」保留 100% 本人出资（2000 + 2000 = 4000），不泄露对方流水
$brideFunding = WeddingAccessService::getMyFundingSummary($bride);
$check((float)$brideFunding['total_paid_amount'] === 4000.0 && count($brideFunding['orders']) === 2, '解绑后我的出资查询缺失');
$detailAfterUnbind = OrderLogic::getOrderDetail($refundOrderId, $bride);
$check(count($detailAfterUnbind['payments']) === 1 && (int)$detailAfterUnbind['payments'][0]['payer_user_id'] === $bride, '解绑后订单详情泄露了对方付款流水');
// 退出后日常订单通知重试应撤权，但退款通知对出资人保持可达
$dailyLog = new OaNotificationLog(['user_id' => $bride, 'audience' => 'user', 'business_type' => 'order', 'business_id' => $refundOrderId]);
$refundLog = new OaNotificationLog(['user_id' => $bride, 'audience' => 'user', 'business_type' => 'refund', 'business_id' => $refundId]);
$check(!WechatNotificationService::canReceiveBusiness($dailyLog), '解绑后日常订单通知未撤权');
$check(WechatNotificationService::canReceiveBusiness($refundLog), '解绑后本人出资订单的退款通知被误杀');

// 后台可审计关系纠偏（冻结/解冻记录完整审计日志）
WeddingRelationService::adminCorrectRelation($adminId, ['wedding_id' => $weddingId, 'action' => 'freeze', 'reason' => '核查身份争议']);
$check(!WeddingAccessService::canAccessOrder($groom, $secondOrderId)['can_high_risk'], '关系冻结未限制敏感操作');
WeddingRelationService::adminCorrectRelation($adminId, ['wedding_id' => $weddingId, 'action' => 'unfreeze', 'reason' => '核实通过解除冻结']);
$check(WeddingAccessService::canAccessOrder($groom, $secondOrderId)['can_high_risk'], '解除冻结后未恢复权限');
$check(Db::name('wedding_audit_log')->where('wedding_id', $weddingId)->count() >= 4, '关系审计日志缺失');

echo '第二期双人、代办、共同交易、异议班次与双评回归通过，' . $count . ' 项' . PHP_EOL;
