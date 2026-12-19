<?php

declare(strict_types=1);

use app\adminapi\http\middleware\AuthMiddleware;
use app\adminapi\logic\financial\FinancialReportLogic;
use app\adminapi\logic\order\OrderCustomerLogic;
use app\common\command\Crontab;
use app\common\model\aftersale\Complaint;
use app\common\model\staff\Staff;
use app\common\service\RedisLockService;
use app\common\service\AccountBindingService;
use app\common\service\BusinessNotificationService;
use app\common\service\StationNotificationService;
use app\common\service\StaffService;
use app\common\service\wechat\WechatOaBindingService;
use app\common\model\notification\Notification;
use app\common\model\wechat\OaBindSession;
use app\common\model\wechat\OaFollower;
use app\common\model\auth\Admin;
use app\common\model\user\User;
use think\facade\Db;
use app\common\service\StaffManualOrderService as Manual;
use app\common\service\OrderReceiptService as Receipt;
use app\common\service\ConfigService;
use app\common\model\order\Order;
use app\common\model\order\Payment;

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../vendor/topthink/framework/src/helper.php';

// 隔离实例只创建随机测试库，不加载真实环境配置。
$port = (int)getenv('WEDDING_TEST_MYSQL_PORT');
if ($port <= 0 || $port === 3306) {
    throw new RuntimeException('请指定独立本机测试数据库端口，禁止使用 3306');
}
$password = (string)getenv('WEDDING_TEST_MYSQL_PASSWORD');
$pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';charset=utf8mb4', 'root', $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database = 'wedding_binding_' . getmypid() . '_' . time();
$pdo->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4');
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) throw new RuntimeException($message);
};
try {
    $pdo->exec('USE `' . $database . '`');
    $pdo->exec(str_replace('`la_', '`qa_', file_get_contents(__DIR__ . '/../../public/install/db/like.sql')));
    $app = new think\App(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
    $app->config->set(['default' => 'mysql', 'auto_timestamp' => true, 'connections' => ['mysql' => [
        'type' => 'mysql', 'hostname' => '127.0.0.1', 'hostport' => $port, 'database' => $database,
        'username' => 'root', 'password' => $password, 'charset' => 'utf8mb4', 'prefix' => 'qa_', 'debug' => false,
    ]]], 'database');
    $cache = ['type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-cache-' . $database . '/'];
    $app->config->set(['default' => 'file', 'stores' => ['file' => $cache, 'config' => $cache]], 'cache');
    $app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File',
        'path' => sys_get_temp_dir() . '/wedding-log-' . $database . '/']]], 'log');
    (new think\service\ModelService($app))->boot();
    require_once __DIR__ . '/../../app/common.php';



    $reject = static function (callable $action, string $message) use ($check): void {
        $thrown = false;
        try { $action(); } catch (Throwable $e) { $thrown = true; }
        $check($thrown, $message);
    };
    foreach ([31001, 31002, 31003] as $id) User::create(['id' => $id, 'sn' => $id, 'account' => 'manual_' . $id, 'nickname' => '录单测试', 'mobile' => '138000' . $id]);
    $admin = Admin::create(['account' => 'manual_staff', 'password' => 'test', 'user_id' => 31001, 'disable' => 0]);
    $staff = Staff::create(['sn' => 'MANUAL_TEST', 'name' => '本人录单测试', 'status' => 1, 'user_id' => 31001, 'admin_id' => $admin->id]);
    $reviewer = Admin::create(['account' => 'manual_reviewer', 'password' => 'test', 'user_id' => 31003, 'root' => 1]);
    $region = ['province_code' => '330000', 'province_name' => '浙江省', 'city_code' => '330100', 'city_name' => '杭州市', 'district_code' => '330102', 'district_name' => '上城区'];
    Db::name('service_city_pool')->insert(array_intersect_key($region, array_flip(['province_code', 'province_name', 'city_code', 'city_name'])) + ['status' => 1]);
    $packageId = (int)Db::name('service_package')->insertGetId(['staff_id' => $staff->id, 'name' => '本人套餐', 'price' => 2000, 'is_show' => 1]);
    Db::name('service_package_region_price')->insert($region + ['package_id' => $packageId, 'staff_id' => $staff->id, 'region_level' => 3, 'price' => 1000]);
    ConfigService::set('order_payment', 'enable_deposit_mode', 1);
    ConfigService::set('order_payment', 'deposit_type', 'ratio');
    ConfigService::set('order_payment', 'deposit_value', 30);
    $params = $region + ['main_package_id' => $packageId, 'service_date' => date('Y-m-d', strtotime('+30 days')),
        'contact_name' => '临时联系人', 'contact_mobile' => '13800031002', 'service_address' => '测试酒店',
        'payment_entry_mode' => 'offline_voucher', 'submit_key' => 'manual_order_submit_001'];
    $quote = Manual::preview(31001, $params);
    $check((float)$quote['pay_amount'] === 1000.0, '报价使用地区价格');
    $options = Manual::options(31001, $params);
    $check(count($options['packages']) === 1 && $options['staff_id'] === (int)$staff->id, '只返回本人套餐');
    $params['quote_hash'] = $quote['quote_hash'];
    $params['main_staff_id'] = 99999;
    $params['discount_amount'] = 999;
    $params['pay_amount'] = 1;
    $params['user_id'] = 31002;
    $params['butler_staff_id'] = 99999;
    $result = Manual::create(31001, $params);
    $orderId = (int)$result['order_id'];
    $order = Order::find($orderId);
    $check((int)$order->user_id === 0 && (float)$order->pay_amount === 1000.0, '不接受伪造客户编号和价格');
    $check((int)$order->source === Order::SOURCE_STAFF && (int)$order->creator_user_id === 31001, '记录服务人员来源和创建人');
    $check(Db::name('order_item')->where('order_id', $orderId)->count() === 1, '不能添加协作人员');
    $reservedRow = Db::name('schedule')->where('order_id', $orderId)->find();
    $check($reservedRow && (int)$reservedRow['status'] === \app\common\model\schedule\Schedule::STATUS_RESERVED && (float)$order->paid_amount === 0.0, '建单立即预占档期防撞单且不记实收');
    $check((int)$order->pay_deadline_time === 0 && $order->shouldAutoCancelExpiredUnpaid() === false, '人工录单不设置支付截止时间且不参与超时自动取消');
    $reject(fn () => Manual::create(31001, array_replace($params, ['submit_key' => 'manual_same_day_conflict_001'])), '同日已被预占禁止重复录单撞单');
    $check(\app\api\logic\StaffCenterLogic::manualScheduleAdd(31001, ['request_id' => 'ms-disabled', 'date' => date('Y-m-d', strtotime('+40 days')), 'service_name' => '私单']) === false, '已停用脱离平台的私单线下档期新建入口');
    $again = Manual::create(31001, $params);
    $check((int)$again['order_id'] === $orderId, '重复建单返回同一订单');
    $reject(fn () => Manual::create(31001, array_replace($params, ['contact_name' => '篡改'])), '同一标识不能修改订单');
    $reject(fn () => Manual::preview(31002, $params), '普通客户不能录单');
    Admin::where('id', $admin->id)->update(['disable' => 1]);
    $reject(fn () => Manual::preview(31001, $params), '停用后台账号不能录单');
    Admin::where('id', $admin->id)->update(['disable' => 0]);
    $changed = Manual::create(31001, array_replace($params, ['service_date' => date('Y-m-d', strtotime('+33 days')), 'submit_key' => 'manual_order_changed_001', 'quote_hash' => 'old']));
    $check(!empty($changed['quote_changed']) && !isset($changed['order_id']), '报价不一致只返回新摘要');
    $reject(fn () => Manual::create(31001, array_replace($params, ['submit_key' => 'manual_bad_customer_001', 'selection_token' => 'expired'])), '失效客户凭据不能建单');
    $reject(fn () => Manual::create(31001, array_replace($params, ['submit_key' => 'manual_bad_mode_001', 'payment_entry_mode' => 'offline_paid'])), '人工录单拒绝线下已收款模式');
    $customers = Manual::customers(31001, '13800031002');
    $check(count($customers) === 1 && $customers[0]['mobile'] === '138****1002' && !isset($customers[0]['id']), '客户仅展示昵称脱敏手机号和选择凭据');
    $reject(fn () => Manual::customers(31001, '138'), '不能用部分手机号枚举客户');
    $badPackage = (int)Db::name('service_package')->insertGetId(['staff_id' => 99999, 'name' => '他人套餐', 'is_show' => 1]);
    $reject(fn () => Manual::preview(31001, array_replace($params, ['main_package_id' => $badPackage])), '不能选择他人套餐');
    Db::name('service_package')->where('id', $packageId)->update(['is_show' => 0]);
    $reject(fn () => Manual::preview(31001, $params), '下架套餐不可预览');
    Db::name('service_package')->where('id', $packageId)->update(['is_show' => 1]);

    // 定金模式下首笔仍允许直接提交全款凭证（pay_type = 3）
    $receiptParams = ['order_id' => $orderId, 'submit_key' => 'receipt_full_submit_001', 'pay_type' => 3, 'voucher' => 'uploads/test-receipt.png', 'collection_owner' => 2, 'amount' => 1];
    $request = Receipt::submit(31001, $receiptParams);
    $check(Receipt::pending($orderId) && (float)Db::name('order_receipt_request')->where('id', $request['id'])->value('amount') === 1000.0, '收款金额由阶段决定，忽略伪造金额');
    $check((int)Receipt::submit(31001, $receiptParams)['id'] === (int)$request['id'], '重复收款申请返回同一记录');
    $reject(fn () => Receipt::submit(31001, array_replace($receiptParams, ['submit_key' => 'receipt_duplicate_002'])), '一单只允许一条待审核');
    $reject(fn () => Receipt::audit($orderId, $request['id'], $admin->id, true, ''), '不能审核本人收款');
    $check(!\app\common\logic\OrderPayLogic::getPayableOrder(0, $orderId, true), '待审核禁止在线支付');
    $check(!\app\adminapi\logic\order\OrderLogic::confirmOfflinePay(['id' => $orderId, 'admin_id' => $reviewer->id, 'voucher' => 'uploads/test.png', 'collection_owner' => 1]), '待审期间不得后台直接确认收款');
    $reject(fn () => \app\adminapi\logic\order\OrderLogic::edit([
        'id' => $orderId, 'pay_amount' => 999, 'admin_id' => (int)$reviewer->id,
    ]), '待审核收款申请期间不得调整应收');
    [$cancelled] = Order::cancelOrder($orderId, $reviewer->id);
    $check(!$cancelled, '待审不能取消并遗失已收款事项');
    Receipt::audit($orderId, $request['id'], $reviewer->id, false, '凭证不清晰');
    $check(!Receipt::pending($orderId) && count(Receipt::history($orderId)) === 1, '驳回释放待审限制并保留历史');
    $check((int)Order::find($orderId)->payment_channel === Order::PAYMENT_CHANNEL_OFFLINE, '临时客户人工单驳回后仍保留线下渠道');
    $request2 = Receipt::submit(31001, array_replace($receiptParams, ['submit_key' => 'receipt_resubmit_002']));
    $approved = Receipt::audit($orderId, $request2['id'], $reviewer->id, true, '核实到账');
    $check((int)$approved['status'] === 1 && (float)Order::find($orderId)->paid_amount === 1000.0, '全款审核通过才到账');
    Receipt::audit($orderId, $request2['id'], $reviewer->id, true, '');
    $check(Payment::where('order_id', $orderId)->count() === 1, '重复审核不重复创建支付');
    $check(Db::name('financial_flow')->where('order_id', $orderId)->count() === 0, '人员代收不计为平台收入');
    $check(Db::name('schedule')->where('order_id', $orderId)->where('status', \app\common\model\schedule\Schedule::STATUS_BOOKED)->count() === 1, '首次付款审核通过将预占档期升级为正式已预约');
    $check(count(Receipt::history($orderId)) === 2, '重新提交不覆盖原申请');
    $reject(fn () => Receipt::submit(31001, array_replace($receiptParams, ['submit_key' => 'receipt_overpay_002'])), '已全款不能重复收款');

    $params2 = array_replace($params, [
        'service_date' => date('Y-m-d', strtotime('+31 days')),
        'submit_key' => 'manual_user_online_001',
        'payment_entry_mode' => 'online_pending',
    ]);
    $quote2 = Manual::preview(31001, $params2);
    $params2['quote_hash'] = $quote2['quote_hash'];
    $params2['selection_token'] = $customers[0]['selection_token'];
    $reject(fn () => Manual::create(31001, array_replace($params2, [
        'submit_key' => 'manual_user_voucher_001',
        'receipt' => ['pay_type' => 1, 'voucher' => 'uploads/deposit.png', 'collection_owner' => 1],
    ])), '人工录单阶段不支持随单提交收款凭证');
    $result2 = Manual::create(31001, $params2);
    $id2 = (int)$result2['order_id'];
    $order2 = Order::find($id2);
    $check((int)$order2->user_id === 31002, '选择凭据明确关联客户');
    $check((int)$order2->payment_channel === Order::PAYMENT_CHANNEL_ONLINE && (int)$order2->order_status === Order::STATUS_PENDING_PAY, '关联用户人工单自动生成线上待支付订单');
    $check((int)$order2->pay_deadline_time === 0 && $order2->shouldAutoCancelExpiredUnpaid() === false, '人工录单不写支付截止时间');
    $check((float)$order2->paid_amount === 0.0 && !isset($result2['receipt']) && Db::name('order_receipt_request')->where('order_id', $id2)->count() === 0, '建单阶段不生成收款申请');

    // 关联用户人工单：单后可线上支付或提交线下凭证；提交后严格互斥，驳回恢复线上支付
    $payable2 = \app\common\logic\OrderPayLogic::getPayableOrder(31002, $id2, true);
    $check($payable2 && (int)$payable2->id === $id2, '关联用户人工单可直接获取可支付订单');
    $voucherRequest2 = Receipt::submit(31001, [
        'order_id' => $id2, 'submit_key' => 'manual_user_post_voucher_001',
        'pay_type' => 1, 'voucher' => 'uploads/user-deposit.png', 'collection_owner' => 2,
    ]);
    $check(Receipt::pending($id2) && (int)$voucherRequest2['status'] === 0, '关联客户人工单单后支持提交线下凭证');
    $check(!\app\common\logic\OrderPayLogic::getPayableOrder(31002, $id2, true), '提交线下凭证后禁止线上支付');
    Receipt::audit($id2, $voucherRequest2['id'], $reviewer->id, false, '凭证不清晰');
    $order2AfterReject = Order::find($id2);
    $check(!Receipt::pending($id2) && (int)$order2AfterReject->payment_channel === Order::PAYMENT_CHANNEL_ONLINE && (int)$order2AfterReject->pay_deadline_time === 0, '凭证驳回后人工单恢复线上渠道且不设截止时间');
    $check((bool)\app\common\logic\OrderPayLogic::getPayableOrder(31002, $id2, true), '凭证驳回后关联用户人工单恢复可支付');
    $parallel = static function (array $payload) use ($database, $check): array {
        $processes = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/StaffManualOrderWorker.php', $database,
                base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $check(proc_close($process) === 0, '并发子进程成功：' . $output . $error);
            preg_match('/\{[^\n]+\}\s*$/', $output, $matches);
            $results[] = json_decode($matches[0] ?? '', true, 512, JSON_THROW_ON_ERROR);
        }
        return $results;
    };
    // 临时客户人工单绑定线上用户：自动升级线上渠道且不写支付截止时间，同时仍可提交线下凭证
    $tempUnbound = Manual::create(31001, array_replace($params, [
        'service_date' => date('Y-m-d', strtotime('+38 days')),
        'submit_key' => 'manual_bind_upgrade_001',
    ]));
    $tempUnboundId = (int)$tempUnbound['order_id'];
    $tempOrderBefore = Order::find($tempUnboundId);
    $check((int)$tempOrderBefore->user_id === 0 && (int)$tempOrderBefore->payment_channel === Order::PAYMENT_CHANNEL_OFFLINE && (int)$tempOrderBefore->pay_deadline_time === 0, '临时客户人工单初始为线下渠道且不设支付截止时间');
    $bindUpgrade = Manual::bindUser(31001, ['order_id' => $tempUnboundId, 'selection_token' => $customers[0]['selection_token']]);
    $tempOrderAfter = Order::find($tempUnboundId);
    $check(!empty($bindUpgrade['switched_to_online_pay']) && (int)$tempOrderAfter->user_id === 31002 && (int)$tempOrderAfter->payment_channel === Order::PAYMENT_CHANNEL_ONLINE && (int)$tempOrderAfter->pay_deadline_time === 0, '临时客户人工单绑定用户自动升级线上支付且不设支付截止时间');
    $reject(fn () => Manual::bindUser(31001, ['order_id' => $tempUnboundId, 'selection_token' => $customers[0]['selection_token']]), '已绑定用户的订单不得重复绑定');
    $bindVoucherReq = Receipt::submit(31001, [
        'order_id' => $tempUnboundId, 'submit_key' => 'manual_bind_voucher_001',
        'pay_type' => 1, 'voucher' => 'uploads/bind-voucher.png', 'collection_owner' => 2,
    ]);
    $check(Receipt::pending($tempUnboundId) && (int)$bindVoucherReq['status'] === 0, '临时客户绑定用户后仍可提交线下凭证');
    $check(!\app\common\logic\OrderPayLogic::getPayableOrder(31002, $tempUnboundId, true), '待审线下凭证期间禁止线上支付');
    Receipt::audit($tempUnboundId, $bindVoucherReq['id'], $reviewer->id, false, '绑定凭证驳回');
    $tempOrderRejected = Order::find($tempUnboundId);
    $check(!Receipt::pending($tempUnboundId) && (int)$tempOrderRejected->payment_channel === Order::PAYMENT_CHANNEL_ONLINE && (int)$tempOrderRejected->pay_deadline_time === 0, '绑定用户人工单凭证驳回后恢复线上渠道且不设截止时间');
    $check((bool)\app\common\logic\OrderPayLogic::getPayableOrder(31002, $tempUnboundId, true), '绑定用户人工单驳回凭证后恢复可支付');

    $params3 = array_replace($params, ['service_date' => date('Y-m-d', strtotime('+32 days')), 'submit_key' => 'manual_concurrent_001']);
    $params3['quote_hash'] = Manual::preview(31001, $params3)['quote_hash'];
    $parallelOrders = $parallel(['action' => 'create', 'user_id' => 31001, 'params' => $params3]);
    $id3 = (int)$parallelOrders[0]['order_id'];
    $check($id3 === (int)$parallelOrders[1]['order_id'], '并发重复建单只产生一个订单');
    $r3 = Receipt::submit(31001, ['order_id' => $id3, 'submit_key' => 'manual_concurrent_receipt', 'pay_type' => 3, 'voucher' => 'uploads/concurrent.png', 'collection_owner' => 1]);
    $parallelAudits = $parallel(['action' => 'audit', 'order_id' => $id3, 'receipt_id' => $r3['id'], 'admin_id' => (int)$reviewer->id]);
    $check((int)$parallelAudits[0]['payment_id'] === (int)$parallelAudits[1]['payment_id'], '并发审核返回同一支付记录');
    $check((float)Db::name('financial_flow')->where('order_id', $id3)->sum('amount') === 1000.0, '并发审核仅记账一次');

    // 管理员后台日历强制释放测试：待审凭证期间拦截，驳回后允许强制释放并同步取消预占订单
    $forceParams = array_replace($params, ['service_date' => date('Y-m-d', strtotime('+33 days')), 'submit_key' => 'manual_force_release_001']);
    $forceParams['quote_hash'] = Manual::preview(31001, $forceParams)['quote_hash'];
    $forceOrder = Manual::create(31001, $forceParams);
    $forceSchedule = Db::name('schedule')->where('order_id', $forceOrder['order_id'])->find();
    $check($forceSchedule && (int)$forceSchedule['status'] === \app\common\model\schedule\Schedule::STATUS_RESERVED, '待释放订单已预占档期');
    $forceReceipt = Receipt::submit(31001, ['order_id' => $forceOrder['order_id'], 'submit_key' => 'manual_force_receipt_001', 'pay_type' => 3, 'voucher' => 'uploads/force.png', 'collection_owner' => 1]);
    $check(!\app\adminapi\logic\schedule\ScheduleLogic::unlockSchedule(['id' => (int)$forceSchedule['id'], 'admin_id' => (int)$reviewer->id, 'allow_admin_force' => true, 'reason' => '测试']), '存在待审核收款凭证时禁止日历直接强制释放');
    Receipt::audit($forceOrder['order_id'], $forceReceipt['id'], $reviewer->id, false, '凭证无效');
    $check(\app\adminapi\logic\schedule\ScheduleLogic::unlockSchedule(['id' => (int)$forceSchedule['id'], 'admin_id' => (int)$reviewer->id, 'allow_admin_force' => true, 'reason' => '客户取消']), '驳回凭证后管理员可在日历强制释放预占档期');
    $check((int)Order::find($forceOrder['order_id'])->order_status === Order::STATUS_CANCELLED, '强制释放同步取消未付款预占订单');
    $check((int)Db::name('schedule')->where('id', $forceSchedule['id'])->value('status') === \app\common\model\schedule\Schedule::STATUS_AVAILABLE, '强制释放后档期恢复可预约');

    $rollbackParams = array_replace($params, ['service_date' => date('Y-m-d', strtotime('+34 days')), 'submit_key' => 'manual_rollback_order_001']);
    $rollbackParams['quote_hash'] = Manual::preview(31001, $rollbackParams)['quote_hash'];
    $beforeOrders = Order::count();
    $beforeEvents = Db::name('notification_event')->count();
    $reject(fn () => Manual::create(31001, $rollbackParams + ['receipt' => ['pay_type' => 1, 'voucher' => '', 'collection_owner' => 1]]), '建单附带无效凭证整体拒绝');
    $check(Order::count() === $beforeOrders && Db::name('notification_event')->count() === $beforeEvents, '建单失败回滚订单和业务通知事件');
    $check(str_contains(\app\common\service\BindingPrivacyService::redact('{"selection_token":"secret"}'), '[已脱敏]'), '日志脱敏客户选择凭据');

    // 详细地址选填：service_address 置空仍可建单
    $emptyAddressParams = array_replace($params, [
        'service_date' => date('Y-m-d', strtotime('+39 days')),
        'submit_key' => 'manual_empty_address_001',
        'service_address' => '',
    ]);
    $emptyAddressParams['quote_hash'] = Manual::preview(31001, $emptyAddressParams)['quote_hash'];
    $emptyAddressOrder = Manual::create(31001, $emptyAddressParams);
    $check(!empty($emptyAddressOrder['order_id']) && (string)Order::find((int)$emptyAddressOrder['order_id'])->service_address === '', '详细地址选填置空仍可建单');

    // 随单凭证全入口拒绝：零落库、零占档、零通知
    $beforeRejectOrderCount = Order::count();
    $beforeRejectScheduleCount = Db::name('schedule')->where('order_id', '>', 0)->count();
    $beforeRejectNotificationCount = Db::name('notification_event')->count();
    $inlineVoucherDate = date('Y-m-d', strtotime('+40 days'));
    $inlineVoucherParams = array_replace($params, [
        'service_date' => $inlineVoucherDate,
        'submit_key' => 'manual_inline_voucher_001',
        'voucher' => 'uploads/inline.png',
    ]);
    $inlineVoucherParams['quote_hash'] = Manual::preview(31001, $inlineVoucherParams)['quote_hash'];
    $reject(fn () => Manual::create(31001, array_replace($inlineVoucherParams, ['submit_key' => 'manual_inline_receipt_001', 'receipt' => ['pay_type' => 1, 'voucher' => 'uploads/inline.png', 'collection_owner' => 1]])), 'Manual::create 拒绝随单 receipt');
    $reject(fn () => Manual::create(31001, $inlineVoucherParams), 'Manual::create 拒绝随单 voucher');
    $reject(fn () => Manual::createCommercial(31001, [
        'service_date' => $inlineVoucherDate, 'commercial_title' => '随单凭证商单',
        'contact_name' => '联系人', 'contact_mobile' => '13800031002', 'pay_amount' => 500,
        'submit_key' => 'manual_inline_commercial_001', 'voucher' => 'uploads/inline-commercial.png',
    ]), 'Manual::createCommercial 拒绝随单 voucher');
    $reject(fn () => Manual::createCommercial(31001, [
        'service_date' => $inlineVoucherDate, 'commercial_title' => '随单凭证商单',
        'contact_name' => '联系人', 'contact_mobile' => '13800031002', 'pay_amount' => 500,
        'submit_key' => 'manual_inline_commercial_002',
        'receipt' => ['pay_type' => 3, 'voucher' => 'uploads/inline-commercial.png', 'collection_owner' => 1],
    ]), 'Manual::createCommercial 拒绝随单 receipt');
    $reject(fn () => \app\adminapi\logic\order\OrderLogic::addOffline(array_replace($params, [
        'service_date' => $inlineVoucherDate, 'main_staff_id' => (int)$staff->id, 'admin_id' => (int)$reviewer->id,
        'quote_hash' => '', 'submit_key' => 'admin_inline_offline_001', 'voucher' => 'uploads/admin-inline.png',
    ])), 'OrderLogic::addOffline 拒绝随单 voucher');
    $reject(fn () => \app\adminapi\logic\order\OrderLogic::addOffline(array_replace($params, [
        'service_date' => $inlineVoucherDate, 'main_staff_id' => (int)$staff->id, 'admin_id' => (int)$reviewer->id,
        'quote_hash' => '', 'submit_key' => 'admin_inline_offline_002',
        'receipt' => ['pay_type' => 1, 'voucher' => 'uploads/admin-inline.png', 'collection_owner' => 1],
    ])), 'OrderLogic::addOffline 拒绝随单 receipt');
    $reject(fn () => \app\common\service\ManualOrderService::createCommercial([
        'staff_id' => (int)$staff->id, 'service_date' => $inlineVoucherDate,
        'commercial_title' => '随单凭证商单', 'contact_name' => '联系人', 'contact_mobile' => '13800031002',
        'pay_amount' => 500, 'admin_id' => (int)$reviewer->id, 'voucher' => 'uploads/service-inline.png',
    ], (int)$reviewer->id, Order::SOURCE_ADMIN, 0), 'ManualOrderService::createCommercial 拒绝随单 voucher');
    $reject(fn () => \app\common\service\ManualOrderService::createCommercial([
        'staff_id' => (int)$staff->id, 'service_date' => $inlineVoucherDate,
        'commercial_title' => '随单凭证商单', 'contact_name' => '联系人', 'contact_mobile' => '13800031002',
        'pay_amount' => 500, 'admin_id' => (int)$reviewer->id,
        'receipt' => ['pay_type' => 3, 'voucher' => 'uploads/service-inline.png', 'collection_owner' => 1],
    ], (int)$reviewer->id, Order::SOURCE_ADMIN, 0), 'ManualOrderService::createCommercial 拒绝随单 receipt');
    $check(Order::count() === $beforeRejectOrderCount, '随单凭证拒绝后零新订单落库');
    $check(Db::name('schedule')->where('order_id', '>', 0)->count() === $beforeRejectScheduleCount, '随单凭证拒绝后零档期占用');
    $check(Db::name('notification_event')->count() === $beforeRejectNotificationCount, '随单凭证拒绝后零业务通知');

    // 后台先建未付款人工单（含改价），断言无收款申请，再单后提交凭证并审核入账
    $legacyParams = array_replace($params, [
        'service_date' => date('Y-m-d', strtotime('+35 days')),
        'main_staff_id' => (int)$staff->id, 'butler_staff_id' => 0, 'bind_mode' => 'temp',
        'admin_id' => (int)$reviewer->id, 'payment_entry_mode' => 'offline_voucher',
        'quote_hash' => '', 'submit_key' => 'admin_review_order_001', 'discount_amount' => 50,
    ]);
    $created = \app\adminapi\logic\order\OrderLogic::addOffline($legacyParams);
    $check(!empty($created['order_id']), '后台手动建单失败：' . \app\adminapi\logic\order\OrderLogic::getError());
    $legacyOrder = Order::where('source', Order::SOURCE_ADMIN)->find($created['order_id']);
    $check((string)$legacyOrder->order_sn === $created['order_sn'], '返回真实订单号');
    $check($legacyOrder && (float)$legacyOrder->paid_amount === 0.0 && (float)$legacyOrder->pay_amount === 950.0, '后台改价后待付款未收款');
    $check((int)$legacyOrder->pay_deadline_time === 0 && $legacyOrder->shouldAutoCancelExpiredUnpaid() === false, '后台人工单不写支付截止时间');
    $check(Db::name('order_receipt_request')->where('order_id', $legacyOrder->id)->count() === 0, '建单阶段不生成收款申请');
    $adminVoucherRequest = Receipt::submitByAdmin((int)$reviewer->id, [
        'order_id' => (int)$legacyOrder->id, 'pay_type' => 3,
        'voucher' => 'uploads/admin.png', 'collection_owner' => 1, 'submit_key' => 'admin_post_voucher_001',
    ]);
    $requests = Db::name('order_receipt_request')->where('order_id', $legacyOrder->id)->select()->toArray();
    $check(count($requests) === 1 && (int)$requests[0]['id'] === (int)$adminVoucherRequest['id'] && (int)$requests[0]['status'] === 0, '单后提交生成唯一待审申请');
    Receipt::audit((int)$legacyOrder->id, (int)$requests[0]['id'], (int)$reviewer->id, true, '核实到账');
    $check((float)Order::find($legacyOrder->id)->paid_amount === 950.0, '审核后按折后金额记实收');
    $beforeMigration = Db::name('order')->order('id')->column('source,pay_status,paid_amount', 'id');
    Db::execute('DROP TABLE qa_order_receipt_request');
    Db::execute('ALTER TABLE qa_order DROP INDEX uk_staff_submit, DROP COLUMN creator_user_id, DROP COLUMN staff_submit_key, DROP COLUMN staff_submit_hash');
    foreach ([false, true, true] as $apply) {
        $args = [PHP_BINARY, __DIR__ . '/../../database/migrations/20260915_staff_manual_order.php', '--test-database=' . $database];
        if ($apply) $args[] = '--apply';
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $check(proc_close($process) === 0, '录单迁移支持只读检查及重复执行：' . $output);
        if (!$apply) $check(!in_array('creator_user_id', array_column(Db::query('SHOW COLUMNS FROM qa_order'), 'Field'), true), '旧库只读预检不修改结构');
    }
    $check($beforeMigration === Db::name('order')->order('id')->column('source,pay_status,paid_amount', 'id'), '增量迁移不修改历史来源、支付状态和实收');
    echo "OK - 本人录单与独立收款审核：{$checks} 项\n";
} finally {
    $pdo->exec('DROP DATABASE IF EXISTS `' . $database . '`');
}
