<?php
declare(strict_types=1);

use app\api\logic\StaffCenterLogic;
use app\api\logic\ReviewLogic;
use app\api\logic\UserLogic;
use app\api\logic\V2Logic;
use app\api\logic\WeddingProgressLogic;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment;
use app\common\service\ConfigService;
use app\common\service\OrderCompletionService;
use app\common\service\OrderExecutionService;
use app\common\service\WeddingWorkspaceService;
use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';
$db = WeddingTestDbBootstrap::boot('v11_fulfillment');
$count = 0;
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) throw new RuntimeException($message);
    ++$count;
};
[$buyer, $main, $other] = WeddingTestDbBootstrap::uniqueRandomIds(3);
foreach ([$buyer, $main, $other] as $user) {
    Db::name('user')->insert(['id' => $user, 'sn' => $user, 'account' => 'v11_' . $user, 'nickname' => '验收用户']);
}
foreach ([$main, $other] as $user) {
    $admin = Db::name('admin')->insertGetId(['account' => 'v11_' . $user, 'create_time' => time(), 'update_time' => time(), 'password' => 'test', 'user_id' => $user]);
    $staff[$user] = Db::name('staff')->insertGetId(['sn' => 'S' . $user, 'name' => '验收人员', 'user_id' => $user,
        'admin_id' => $admin, 'status' => 1]);
}
$today = date('Y-m-d');
$order = Order::create(['user_id' => $buyer, 'order_sn' => 'PHASE_ONE', 'order_status' => Order::STATUS_PENDING_PAY,
    'service_date' => $today, 'pay_amount' => 100, 'deposit_amount' => 30, 'balance_amount' => 70]);
$id = (int)$order->id;
$check(!UserLogic::weddingDate($buyer)['has_order'], '待首款误入备婚');
Order::applyPaidStateAfterPayment($order, Payment::TYPE_DEPOSIT);
$order->paid_amount = 30;
$order->save();
$check(UserLogic::weddingDate($buyer)['has_order'], '定金未识别：' . UserLogic::getError());
$check(WeddingProgressLogic::summary($buyer)['milestones'][0]['done'], '定金未显示进度');
$check(!Order::tracks($order->getData())['can_pay_now'], '尾款提前开放');
$hub = static fn () => (int)WeddingWorkspaceService::getCoupleHubData(null, $buyer, $id)['workspace']['order_id'];
$check($hub() === $id, '已付定金无法打开备婚空间');
foreach (['order_type' => Order::TYPE_COMMERCIAL, 'order_status' => Order::STATUS_CANCELLED,
    'is_paused' => 1, 'pay_status' => Order::PAY_STATUS_FULL_REFUND] as $field => $value) {
    $original = Db::name('order')->where('id', $id)->value($field);
    Db::name('order')->where('id', $id)->update([$field => $value]);
    $check(Order::weddingForUser($buyer) === null, '误选无效婚期：' . $field);
    Db::name('order')->where('id', $id)->update([$field => $original]);
}
foreach ([$main => OrderItem::TYPE_SERVICE, $other => OrderItem::TYPE_RELATED_STAFF] as $user => $type) {
    $item[$user] = Db::name('order_item')->insertGetId(['order_id' => $id, 'staff_id' => $staff[$user],
        'service_date' => $today, 'item_type' => $type, 'price' => 50, 'subtotal' => 50]);
}
$panel = StaffCenterLogic::serviceDayPanel($other)['orders'][0]['execution'];
$check(!$panel['can_start'] && !$panel['responsible'] && array_column($panel['items'], 'id') === [$item[$other]], '协作日程越权');
$check(StaffCenterLogic::serviceDayPanel($main)['orders'][0]['can_staff_start'] === 1, '负责人日程不能开工');
$check(!StaffCenterLogic::orderStartService($other, $id), '协作人越权开工');
OrderExecutionService::act($other, $id, $item[$other], 'arrive', '');
$check(StaffCenterLogic::orderStartService($main, $id), '负责人开工失败');
$check(!StaffCenterLogic::orderStartService($main, $id), '重复开工');
$rejected = false;
try {
    OrderExecutionService::act($main, $id, $item[$other], 'start', '');
} catch (RuntimeException $error) { $rejected = true; }
$check($rejected, '代替协作人开工');
$summary = static fn () => StaffCenterLogic::orderDetail($main, $id)['execution'];
ConfigService::set('feature_switch', 'order_complete_by_staff', 0);
OrderExecutionService::act($main, $id, $item[$main], 'start', '');
OrderExecutionService::act($main, $id, $item[$main], 'complete', '');
OrderExecutionService::act($main, $id, $item[$main], 'verify', '申请核实');
OrderExecutionService::act($main, $id, $item[$main], 'exception', '等待现场交接');
$check(!Order::completeOrder($id, 1)[0], '后台越过协作项');
ConfigService::set('feature_switch', 'order_complete_by_staff', 1);
$before = $summary();
$check(!$before['can_complete'] && !StaffCenterLogic::orderComplete($main, $id, $before['version'], true), '异常登记绕过协作项');
OrderExecutionService::act($other, $id, $item[$other], 'start', '');
OrderExecutionService::act($other, $id, $item[$other], 'complete', '');
$check(!StaffCenterLogic::orderComplete($main, $id, $before['version'], true), '旧核对版本通过');
$ready = $summary();
$check($ready['can_complete'], '核对未开放');
$ops = \app\adminapi\logic\order\OrderLogic::detail($id)['execution'];
$check($ops['can_complete'] && $ops['version'] === $ready['version'], '后台与真机核对不一致');
$check(!Order::completeOrder($id, 1)[0], '后台未核对交接完工');
$check(!Order::completeOrder($id, 1, 2, 'admin', $before['version'], true)[0], '后台未重验核对版本');
$check(!StaffCenterLogic::orderComplete($other, $id, $ready['version'], true), '协作人越权完工');
$check(!StaffCenterLogic::orderComplete($main, $id, $ready['version'], false), '未确认交接');
// 在独立测试库模拟回访暂时不可用，核对其他步骤成功后仅补做失败步骤。
Db::execute('RENAME TABLE qa_service_callback TO qa_service_callback_offline');
try {
    $check(StaffCenterLogic::orderComplete($main, $id, $ready['version'], true), '完工失败：' . StaffCenterLogic::getError());
} finally {
    Db::execute('RENAME TABLE qa_service_callback_offline TO qa_service_callback');
}
$check(!Db::name('order_completion_step')->where(['order_id' => $id, 'step' => 'service_callback'])->count(), '回访失败被误记成功');
$retrySteps = OrderCompletionService::handlePostCommit($id)['steps'];
$check($retrySteps['service_callback']['ok'] && !$retrySteps['service_callback']['skipped']
    && $retrySteps['service_notice']['skipped'] && Db::name('service_callback')->where('order_id', $id)->count() === 1, '回访补偿重复或漏执行');
$check(StaffCenterLogic::orderComplete($main, $id, $ready['version'], true), '重复确认未返回成功');
$check(Db::name('order_log')->where('order_id', $id)->where('action', 'complete')->count() === 1, '重复完工');
$order = Order::find($id);
$tracks = Order::tracks($order->getData());
$check($tracks['service_completed'] && $tracks['can_pay_now'] && !$tracks['can_review'], '尾款阶段动作错误');
$check(StaffCenterLogic::serviceDayPanel($main)['summary']['completed_count'] === 1, '待尾款漏计已履约');
$pending = static fn () => ReviewLogic::pendingOrders(['user_id' => $buyer, 'order_id' => $id]);
$publish = static fn ($user) => ReviewLogic::publish(['user_id' => $buyer, 'order_item_id' => $item[$user]]);
$check(!$pending()['total'] && !$publish($main), '未结清开放评价');
$detail = V2Logic::order($id, $buyer);
$check($detail['actions']['upload_voucher'] && !$detail['actions']['pay'], '默认线下尾款应上传凭证');
ConfigService::set('order_payment', 'offline_collection_enabled', 0);
Order::where('id', $id)->update(['payment_channel' => Order::PAYMENT_CHANNEL_ONLINE]);
$detail = V2Logic::order($id, $buyer);
$check($detail['actions']['pay'] && !$detail['actions']['review'] && !$detail['actions']['cancel']
    && $detail['order']['can_access_wedding'], '详情待尾款操作错误 ' . json_encode($detail['actions'] ?? [], JSON_UNESCAPED_UNICODE));
$check(!V2Logic::order($id, $other), '他人读取买家订单');
$check(!Db::name('staff_settlement')->where('order_id', $id)->count(), '待尾款提前结算');
$order->service_date = date('Y-m-d', strtotime('-1 day'));
$order->save();
$check(UserLogic::weddingDate($buyer)['has_order'] && WeddingProgressLogic::summary($buyer) !== null, '待尾款备婚入口丢失');
$check($hub() === $id, '完工跨日待尾款无法打开备婚空间');
$steps = static fn () => Db::name('order_completion_step')->where('order_id', $id)->column('step');
$check(in_array('service_notice', $steps(), true) && !in_array('staff_settlement', $steps(), true), '服务通知或结算提前');
Order::applyPaidStateAfterPayment($order, Payment::TYPE_BALANCE);
$order->paid_amount = 100;
$order->save();
OrderCompletionService::handlePostCommit($id);
$counts = static fn () => [Db::name('staff_settlement')->where('order_id', $id)->count(), Db::name('notification_event')->count()];
$beforeRetry = $counts();
$retry = OrderCompletionService::handlePostCommit($id);
$check($beforeRetry === $counts() && $beforeRetry[0] > 0 && $beforeRetry[1] > 0, '结算或通知数量异常 ' . json_encode($counts()));
$settlementId = Db::name('staff_settlement')->where('order_id', $id)->where('staff_id', $staff[$main])->value('id');
$check($settlementId > 0 && StaffCenterLogic::settlementLists($main, ['target_id' => $settlementId])['count'] === 1,
    '通知未定位本人的结算记录');
$check(StaffCenterLogic::settlementLists($other, ['target_id' => $settlementId])['count'] === 0,
    '协作人能定位他人结算记录');
foreach (OrderCompletionService::STEPS as $step) {
    $check(!empty($retry['steps'][$step]['skipped']), '后置动作重复或执行失败：' . json_encode($retry, JSON_UNESCAPED_UNICODE));
}
$check(Order::tracks($order->getData())['can_review'], '结清未开放评价');
$check(V2Logic::order($id, $buyer)['actions']['review'], '已结清完成单详情缺少评价入口');
$check($pending()['total'] === 2 && count($pending()['lists']) === 2, '待评服务项数量错误');
$first = $publish($main);
$check($first && $pending()['total'] === 1, '待评列表未扣减：' . ReviewLogic::getError());
$review = ['id' => $first['review_id']];
$check(!ReviewLogic::detail($review + ['current_user_id' => $other]), '待审评价对外可见');
$check(ReviewLogic::detail($review + ['current_user_id' => $buyer])['is_owner'], '本人无法查回评价');
$check($publish($other) && !$pending()['total'] && !V2Logic::order($id, $buyer)['actions']['review'], '已评完仍显示入口');
echo '第一期履约回归通过，' . $count . ' 项' . PHP_EOL;
