<?php
declare(strict_types=1);

use app\adminapi\logic\order\OrderLogic;
use app\adminapi\logic\schedule\WaitlistLogic;
use app\adminapi\logic\WorkbenchLogic;
use app\api\logic\AfterSaleLogic;
use app\api\logic\NotificationLogic;
use app\common\model\dynamic\Dynamic;
use app\common\model\review\Review;
use app\common\model\notification\Notification;
use app\common\model\order\Order;
use app\common\model\order\Payment;
use app\common\model\schedule\Schedule;
use app\common\model\schedule\Waitlist;
use app\common\model\wechat\OaNotificationLog;
use app\common\service\BusinessNotificationService;
use app\common\service\ConfigService;
use app\common\service\StationNotificationService;
use app\common\service\WechatNotificationService;
use think\facade\Db;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';
$db = WeddingTestDbBootstrap::boot('v11_service');
$count = 0;
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) throw new RuntimeException($message);
    ++$count;
};
[$buyer, $other, $worker] = WeddingTestDbBootstrap::uniqueRandomIds(3);
foreach ([$buyer, $other, $worker] as $user) {
    Db::name('user')->insert(['id' => $user, 'sn' => $user, 'account' => 'v11_' . $user, 'nickname' => '候补验收']);
}
$admin = Db::name('admin')->insertGetId(['create_time' => time(), 'update_time' => time(), 'account' => 'worker', 'password' => 'test', 'user_id' => $worker]);
$staff = Db::name('staff')->insertGetId(['sn' => 'V11', 'name' => '服务人员', 'user_id' => $worker, 'admin_id' => $admin, 'status' => 1]);
$ticket = ['title' => '现场咨询', 'type' => 2, 'content' => '咨询婚礼物料的准备工作',
    'user_id' => $buyer, 'submit_key' => 'ticket_01', 'images' => []];
$created = AfterSaleLogic::createTicket($ticket);
$check(is_array($created) && $created['id'] > 0 && $created['ticket_sn'] !== '', '工单创建失败 ' . json_encode($created, JSON_UNESCAPED_UNICODE));
$ticketId = $created['id'];
$events = Db::name('notification_event')->count();
$retry = AfterSaleLogic::createTicket($ticket);
$check($retry === $created && $events === Db::name('notification_event')->count(), '重复工单或重复通知 ' . json_encode([$created, $retry], JSON_UNESCAPED_UNICODE));
$check(is_string(AfterSaleLogic::createTicket(array_replace($ticket, ['title' => '其他内容']))), '重用同一编号修改内容');
$check(AfterSaleLogic::getTicketDetail($ticketId, $buyer)['content'] === $ticket['content'], '列表详情不符');
$check(AfterSaleLogic::getTicketLists(['user_id' => $buyer])['lists'][0]['id'] === $ticketId, '工单列表缺失');
$check(!AfterSaleLogic::getTicketDetail($ticketId, $other) && !AfterSaleLogic::getTicketLists(['user_id' => $other])['total'], '工单越权');
$check(is_string(AfterSaleLogic::createTicket(array_replace($ticket, ['title' => '  ']))), '空标题未拦截');
foreach (['ticket_detail', 'ticket', 'aftersale'] as $target) {
    $event = ['target_type' => $target, 'target_id' => $ticketId, 'audience' => 'user'];
    $check(BusinessNotificationService::canReceive($event + ['user_id' => $buyer]), '工单旧别名误过滤');
    $check(!BusinessNotificationService::canReceive($event + ['user_id' => $other]), '工单通知串号');
    $check(BusinessNotificationService::canReceive($event + ['user_id' => $buyer, 'business_type' => 'ticket', 'business_id' => 0]), '旧工单未补齐业务编号');
}
$wrongTicket = Notification::send($other, Notification::TYPE_ORDER, '旧工单', '查看进度', 'aftersale', $ticketId);
$check(!NotificationLogic::detail((int)$wrongTicket->id, $other) && !Notification::getUnreadCount($other), '历史工单非本人可读');
$ownTicket = Notification::send($buyer, Notification::TYPE_ORDER, '旧工单', '查看进度', 'aftersale', $ticketId);
$check((bool)NotificationLogic::detail((int)$ownTicket->id, $buyer), '本人旧工单丢失');
$region = ['province_code' => '330000', 'province_name' => '浙江省', 'city_code' => '330100',
    'city_name' => '杭州市', 'district_code' => '330102', 'district_name' => '上城区'];
Db::name('service_city_pool')->insert(array_intersect_key($region, array_flip(['province_code', 'province_name', 'city_code', 'city_name'])) + ['status' => 1]);
$package = Db::name('service_package')->insertGetId(['staff_id' => $staff, 'name' => '婚礼套餐', 'price' => 1500, 'is_show' => 1]);
Db::name('service_package_region_price')->insert($region + ['package_id' => $package, 'staff_id' => $staff, 'region_level' => 3, 'price' => 1000]);
ConfigService::set('order_payment', 'enable_deposit_mode', 1);
ConfigService::set('order_payment', 'deposit_type', 'ratio');
ConfigService::set('order_payment', 'deposit_value', 30);
$date = date('Y-m-d', strtotime('+5 days'));
$base = ['schedule_date' => $date, 'user_id' => $buyer, 'staff_id' => $staff, 'time_slot' => Schedule::TIME_SLOT_ALL,
    'package_id' => $package, 'expire_time' => time() + 3600, 'create_time' => time()];
$id = (int)Db::name('waitlist')->insertGetId($base);
$stage = static fn (int $id) => Waitlist::progress(Waitlist::find($id)->getData());
$check($stage($id)['stage'] === 'available' && !WaitlistLogic::convert(['id' => $id]), '未通知跳过意向');
$stale = Waitlist::find($id);
$check(WaitlistLogic::notify(['id' => $id]) && $stage($id)['stage'] === 'notified', '通知失败 ' . WaitlistLogic::getError());
$check(!Waitlist::markWaitlistAsNotified($stale), '并发重复通知');
$check(WaitlistLogic::convert(['id' => $id])['stage'] === 'pending_order' && !Order::count() && !Schedule::count(), '意向误成交');
$invite = ['id' => $id, 'invite' => 1];
$check(WaitlistLogic::convert($invite)['stage'] === 'pending_order', '自助预约邀请失败');
$events = Db::name('notification_event')->count();
$check(WaitlistLogic::convert($invite) && $events === Db::name('notification_event')->count(), '重复自助邀请');
$params = $region + ['main_staff_id' => $staff, 'main_package_id' => $package, 'service_date' => $date,
    'user_id' => $buyer, 'bind_mode' => 'user', 'waitlist_id' => $id, 'admin_id' => $admin,
    'contact_name' => '验收', 'contact_mobile' => '13800000000', 'service_address' => '验收酒店',
    'payment_entry_mode' => 'offline_voucher'];
$quote = OrderLogic::estimateOffline($params);
$check(OrderLogic::addOffline($params + ['quote_hash' => 'expired']) === false && !Order::count(), '过期报价建单');
$params['quote_hash'] = $quote['quote_hash'];
$check(!OrderLogic::addOffline(array_replace($params, ['user_id' => $other])) && !Order::count() && !Schedule::count(), '候补客户不符未回滚');
Db::name('waitlist')->where('id', $id)->update(['package_id' => $package + 1]);
$check(!OrderLogic::addOffline($params) && !Order::count() && !Schedule::count(), '错套餐建单');
Db::name('waitlist')->where('id', $id)->update(['package_id' => $package]);
$wrongDate = date('Y-m-d', strtotime('+6 days'));
$invalid = array_replace($params, ['service_date' => $wrongDate]);
$invalid['quote_hash'] = OrderLogic::estimateOffline($invalid)['quote_hash'];
$check(!OrderLogic::addOffline($invalid) && !Order::count() && !Schedule::count(), '错日期未回滚');
$created = OrderLogic::addOffline($params);
$check(!empty($created['order_id']) && $created['order_sn'] !== '', '未返回订单 ' . OrderLogic::getError());
$orderId = $created['order_id'];
$check($stage($id)['stage'] === 'ordered' && $stage($id)['order_id'] === $orderId && $stage($id)['has_reservation'], '订单预留误锁档');
$check(!OrderLogic::addOffline($params) && Order::count() === 1 && !WaitlistLogic::invalidate(['id' => $id]), '重复消费或错误关闭');
$check(is_string(AfterSaleLogic::createTicket(['order_id' => $orderId, 'user_id' => $other] + $ticket)), '绑定他人订单');
$legacyDate = date('Y-m-d', strtotime('+8 days'));
$legacy = Db::name('waitlist')->insertGetId(['schedule_date' => $legacyDate, 'notify_status' => 2] + $base);
$held = Db::name('schedule')->insertGetId(['staff_id' => $staff, 'schedule_date' => $legacyDate,
    'time_slot' => Schedule::TIME_SLOT_ALL, 'status' => Schedule::STATUS_RESERVED, 'lock_expire_time' => time() + 300]);
$check($stage($legacy)['stage'] === 'verify' && $stage($legacy)['reserved_until'] > 0, '历史预留误成交');
$check(!WaitlistLogic::convert(['id' => $legacy]) && Order::count() === 1 && (int)Schedule::find($held)->status === Schedule::STATUS_RESERVED, '历史预留被自动处理');
$expired = Db::name('waitlist')->insertGetId(['expire_time' => time() - 1, 'notify_status' => 1] + $base);
$check($stage($expired)['stage'] === 'closed' && !WaitlistLogic::convert(['id' => $expired]), '过期仍可建单');
$todo = new ReflectionMethod(WorkbenchLogic::class, 'todoData');
$todo->setAccessible(true);
$check($todo->invoke(null)['pending_voucher'] === 0 && $todo->invoke(null)['pending_aftersale'] === 1, '工作台含空凭证或遗漏待分配工单');
$order = Order::find($orderId);
$order->pay_voucher = 'uploads/phase1.png';
$order->pay_voucher_status = 0;
$order->save();
$check($todo->invoke(null)['pending_voucher'] === 1, '工作台缺少历史待审凭证');
$request = Db::name('order_receipt_request')->insertGetId([
    'order_id' => $orderId, 'staff_id' => $staff, 'submit_user_id' => $worker,
    'submit_key' => 'v11_receipt', 'request_hash' => 'v11_hash', 'pay_type' => Payment::TYPE_DEPOSIT,
    'amount' => 300, 'pay_voucher' => 'uploads/new.png', 'create_time' => time(), 'update_time' => time(),
]);
$check($todo->invoke(null)['pending_voucher'] === 1, '历史与新凭证重复计数');
$order->pay_voucher = '';
$order->save();
$check($todo->invoke(null)['pending_voucher'] === 1, '工作台缺少新凭证');
Db::name('order_receipt_request')->where('id', $request)->update(['status' => 1]);
$check($todo->invoke(null)['pending_voucher'] === 0, '已审凭证仍在待办');
Order::applyPaidStateAfterPayment($order, Payment::TYPE_DEPOSIT);
$order->paid_amount = $order->deposit_amount;
$order->save();
$check($stage($id)['stage'] === 'ordered', '仅有定金没有匹配档期即算锁档');
$check(Schedule::confirmBooking($staff, $date, Schedule::TIME_SLOT_ALL, $orderId, $buyer)[0] && $stage($id)['stage'] === 'booked', '已收定金且已占档未识别');
$check($todo->invoke(null)['near_service_risk_count'] === 1, '临期订单计数不符');
Db::name('order_log')->where('action', 'waitlist_convert')->where('order_id', $orderId)->update(['content' => '候补转正式预约，候补ID：' . $id]);
Db::name('waitlist')->where('id', $id)->update(['order_id' => 0]);
$check($stage($id)['stage'] === 'booked' && $stage($id)['order_id'] === $orderId, '历史精确建单记录丢失');
$refundId = 88119;
Db::name('refund')->insert(['id' => $refundId, 'refund_sn' => 'v11_refund', 'user_id' => $buyer, 'order_id' => $orderId]);
$notice = Notification::send($buyer, Notification::TYPE_ORDER, '退款', '退款申请进度', 'refund_apply', $refundId);
$check(NotificationLogic::detail((int)$notice->id, $buyer)['refund_order_id'] === $orderId, '退款编号未解析为原订单');
$check(!BusinessNotificationService::canReceive(['user_id' => $other, 'target_type' => 'refund', 'target_id' => $refundId]), '退款消息越权');
$requestBase = ['user_id' => $buyer, 'order_id' => $orderId, 'order_sn' => $order->order_sn];
$changeId = Db::name('order_change')->insertGetId(['change_sn' => 'V11_CHANGE'] + $requestBase);
$pauseId = Db::name('order_pause')->insertGetId(['pause_sn' => 'V11_PAUSE', 'pause_type' => 4, 'pause_reason' => '延期'] + $requestBase);
foreach (['order_change' => $changeId, 'schedule_change' => $changeId, 'pause' => $pauseId] as $target => $targetId) {
    $event = ['target_type' => $target, 'target_id' => $targetId];
    $check(BusinessNotificationService::canReceive(['user_id' => $buyer] + $event)
        && !BusinessNotificationService::canReceive(['user_id' => $other] + $event), '变更消息归属错误：' . $target);
}
$selfDate = date('Y-m-d', strtotime('+11 days'));
$selfWaitlist = Db::name('waitlist')->insertGetId(['schedule_date' => $selfDate, 'notify_status' => 1] + $base);
$selfParams = $region + ['main_staff_id' => $staff, 'main_package_id' => $package, 'service_date' => $selfDate,
    'user_id' => $buyer, 'waitlist_id' => $selfWaitlist, 'contact_mobile' => '13800000000', 'contact_name' => '客户',
    'service_address' => '验收酒店'];
$selfQuote = \app\api\logic\OrderLogic::previewOrder($buyer, $selfParams);
$check($selfQuote['success'], '自助报价失败 ' . ($selfQuote['message'] ?? ''));
$selfOrder = \app\api\logic\OrderLogic::createOrder($selfParams + ['quote_hash' => $selfQuote['data']['quote_hash']]);
$check($selfOrder['success'] && $stage($selfWaitlist)['order_id'] === $selfOrder['order_id']
    && $stage($selfWaitlist)['stage'] === 'ordered', '自助建单失败 ' . $selfOrder['message']);
$staffEvent = ['user_id' => $worker, 'audience' => 'staff', 'target_type' => 'staff_order', 'target_id' => $orderId];
$check(BusinessNotificationService::canReceive($staffEvent), '已指派的服务人员误过滤');
$station = StationNotificationService::sendWithStatus($worker, Notification::TYPE_ORDER, '服务提醒', '请查看订单', 'staff_order', $orderId);
$check(BusinessNotificationService::dispatchByEventKey($station['event_key'])['station_sent'], '站内消息派发失败');
$check(NotificationLogic::lists(['user_id' => $worker])['total'] > 0, '服务人员消息缺失');
$log = new OaNotificationLog(['user_id' => $worker, 'audience' => 'staff', 'business_type' => 'order_detail', 'business_id' => $orderId]);
$check(WechatNotificationService::canReceiveBusiness($log), '微信旧别名未对齐');
$legacyLog = new OaNotificationLog(['user_id' => $worker, 'audience' => 'user', 'business_type' => 'staff_order', 'business_id' => $orderId]);
$check(WechatNotificationService::canReceiveBusiness($legacyLog), '旧默认接收身份丢失');
$eligible = static fn (string $target, int $targetId, int $user, string $audience = 'user') =>
    BusinessNotificationService::canReceive(['user_id' => $user, 'target_type' => $target, 'target_id' => $targetId, 'audience' => $audience]);
$dynamic = Db::name('dynamic')->insertGetId(['user_id' => $worker, 'user_type' => Dynamic::USER_TYPE_STAFF,
    'staff_id' => $staff, 'status' => Dynamic::STATUS_PUBLISHED]);
$registration = Db::name('activity_registration')->insertGetId(['id' => 88118, 'dynamic_id' => $dynamic, 'ticket_id' => 1, 'user_id' => $buyer]);
$check($eligible('activity', $dynamic, $other) && $eligible('activity_registration', $registration, $buyer)
    && !$eligible('activity_registration', $registration, $other), '活动和报名编号混用');
$check($eligible('dynamic_detail', $dynamic, $buyer), '公开动态不可达');
Db::name('dynamic')->where('id', $dynamic)->update(['status' => Dynamic::STATUS_OFFLINE]);
$check(!$eligible('dynamic', $dynamic, $buyer) && $eligible('staff_dynamic', $dynamic, $worker), '下架动态未区分管理和公开入口');
Db::name('dynamic')->where('id', $dynamic)->update(['user_type' => Dynamic::USER_TYPE_USER]);
$check(!$eligible('staff_dynamic', $dynamic, $worker), '普通用户动态串入工作人员管理');
$article = Db::name('article')->insertGetId(['cid' => 1, 'title' => '预约须知', 'is_show' => 1]);
$check($eligible('article', $article, $buyer), '公开文章不可达');
Db::name('article')->where('id', $article)->update(['is_show' => 0]);
$check(!$eligible('article', $article, $buyer), '隐藏文章仍发送');
Db::name('staff')->where('id', $staff)->update(['audit_status' => 1]);
$check($eligible('staff_detail', $staff, $buyer), '服务名片不可达');
Db::name('staff')->where('id', $staff)->update(['audit_status' => 0]);
$check(!$eligible('staff', $staff, $buyer), '未审核名片仍发送');
$reviewId = Db::name('review')->insertGetId(['user_id' => $buyer, 'staff_id' => $staff, 'order_id' => $orderId,
    'status' => Review::STATUS_APPROVED, 'is_show' => 1]);
$check($eligible('review_detail', $reviewId, $worker, 'staff') && !$eligible('review_detail', $reviewId, $other), '评价身份错误');
Db::name('review')->where('id', $reviewId)->update(['is_show' => 0]);
$check(!$eligible('review_detail', $reviewId, $worker, 'staff') && $eligible('review_detail', $reviewId, $buyer), '隐藏评价发送给非作者');
Db::name('admin')->where('id', $admin)->update(['disable' => 1]);
$check(!BusinessNotificationService::canReceive($staffEvent) && !WechatNotificationService::canReceiveBusiness($log), '撤权后仍可重试');
$check(!WechatNotificationService::canReceiveBusiness($legacyLog), '旧默认身份绕过撤权');
$check(!Notification::visibleQuery($worker)->where('target_type', 'staff_order')->count(), '撤权后仍可访问站内消息');
$controller = (new ReflectionClass(\app\adminapi\controller\ops\WaitlistController::class))->newInstanceWithoutConstructor();
$requestProperty = new ReflectionProperty($controller, 'request');
$requestProperty->setAccessible(true);
$requestProperty->setValue($controller, (object)['adminInfo' => ['admin_id' => $admin, 'role_id' => [1]]]);
$denied = false;
try {
    $controller->initialize();
} catch (\think\exception\HttpResponseException $e) {
    $denied = (int)$e->getResponse()->getData()['code'] === 0;
}
$check($denied, '已停用服务人员进入运营候补全量范围');
echo '第一期工单、候补、通知及工作台回归通过，' . $count . ' 项' . PHP_EOL;
