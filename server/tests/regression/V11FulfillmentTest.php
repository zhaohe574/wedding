<?php
declare(strict_types=1);

use app\api\logic\StaffCenterLogic;
use app\api\logic\UserLogic;
use app\api\logic\WeddingProgressLogic;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\order\Payment;
use app\common\service\ConfigService;
use app\common\service\OrderCompletionService;
use app\common\service\OrderExecutionService;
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
foreach ([$main => OrderItem::TYPE_SERVICE, $other => OrderItem::TYPE_RELATED_STAFF] as $user => $type) {
    $item[$user] = Db::name('order_item')->insertGetId(['order_id' => $id, 'staff_id' => $staff[$user],
        'service_date' => $today, 'item_type' => $type, 'price' => 50, 'subtotal' => 50]);
}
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
$check(!StaffCenterLogic::orderComplete($other, $id, $ready['version'], true), '协作人越权完工');
$check(!StaffCenterLogic::orderComplete($main, $id, $ready['version'], false), '未确认交接');
$check(StaffCenterLogic::orderComplete($main, $id, $ready['version'], true), '完工失败：' . StaffCenterLogic::getError());
$check(StaffCenterLogic::orderComplete($main, $id, $ready['version'], true), '重复确认未返回成功');
$check(Db::name('order_log')->where('order_id', $id)->where('action', 'complete')->count() === 1, '重复完工');
$order = Order::find($id);
$tracks = Order::tracks($order->getData());
$check($tracks['service_completed'] && $tracks['can_pay_now'] && !$tracks['can_review'], '尾款阶段动作错误');
$order->service_date = date('Y-m-d', strtotime('-1 day'));
$order->save();
$check(UserLogic::weddingDate($buyer)['has_order'] && WeddingProgressLogic::summary($buyer) !== null, '待尾款备婚入口丢失');
$steps = static fn () => Db::name('order_completion_step')->where('order_id', $id)->column('step');
$check(in_array('service_notice', $steps(), true) && !in_array('staff_settlement', $steps(), true), '服务通知或结算提前');
Order::applyPaidStateAfterPayment($order, Payment::TYPE_BALANCE);
$order->paid_amount = 100;
$order->save();
OrderCompletionService::handlePostCommit($id);
$retry = OrderCompletionService::handlePostCommit($id);
foreach (OrderCompletionService::STEPS as $step) {
    $check(!empty($retry['steps'][$step]['skipped']), '后置动作重复或执行失败：' . json_encode($retry, JSON_UNESCAPED_UNICODE));
}
$check(Order::tracks($order->getData())['can_review'], '结清未开放评价');
echo '第一期履约回归通过，' . $count . ' 项' . PHP_EOL;
