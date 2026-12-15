<?php
declare(strict_types=1);

use app\adminapi\controller\decorate\TabbarController;
use app\adminapi\controller\ops\WeddingController;
use app\common\model\order\Order;
use app\common\service\WeddingAccessService;
use app\common\service\WeddingDeliveryService;
use think\App;
use think\facade\Db;
use think\Request;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../support/TestDbBootstrap.php';

WeddingTestDbBootstrap::boot('v11_p4_admin');
$database = Db::query('SELECT DATABASE() AS db')[0]['db'];
WeddingTestDbBootstrap::assertSafeDatabaseName($database);

$assertCount = 0;
$assert = static function (bool $ok, string $msg) use (&$assertCount): void {
    if (!$ok) throw new RuntimeException('断言失败：' . $msg);
    ++$assertCount;
};

// 1. 验证 20261220 第四期迁移预检只读 + 幂等执行 + 菜单术语收口
$runMigration = static function (bool $apply) use ($database): string {
    $command = [PHP_BINARY, __DIR__ . '/../../database/migrations/20261220_v11_admin_360_and_audit_menus.php', '--test-database=' . $database];
    if ($apply) $command[] = '--apply';
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException($output . $error);
    return $output;
};

// 先回退到迁移前状态验证升级路径
Db::name('system_menu')->where('perms', 'ops.wedding/auditSummary')->delete();
Db::name('system_menu')->where('perms', 'ops.wedding/detail')->update(['type' => 'A', 'component' => '', 'paths' => '']);
$dryOut = $runMigration(false);
$assert(str_contains($dryOut, 'ops.wedding/auditSummary'), '预检应输出 auditSummary 菜单语句');
$assert(Db::name('system_menu')->where('perms', 'ops.wedding/auditSummary')->count() === 0, '预检不得写入菜单表');

$runMigration(true);
$detailMenu = Db::name('system_menu')->where('perms', 'ops.wedding/detail')->find();
$assert($detailMenu && $detailMenu['type'] === 'C' && $detailMenu['component'] === 'wedding/detail/index' && (int)$detailMenu['is_show'] === 0, 'ops.wedding/detail 应升级为隐藏路由 C');
$assert(Db::name('system_menu')->where('perms', 'ops.wedding/auditSummary')->count() === 1, 'ops.wedding/auditSummary 应已登记');
$runMigration(true);
$assert(Db::name('system_menu')->where('perms', 'ops.wedding/auditSummary')->count() === 1, '重复执行第四期迁移必须幂等不重复插菜单');

// 2. 验证 TabbarController::save 已正式退役拒绝写入
$makeController = static function (string $class, array $get = [], array $post = [], array $adminInfo = ['admin_id' => 1, 'root' => 1]) {
    $app = app();
    $req = new Request();
    $req->withGet($get);
    $req->withPost($post);
    $req->adminInfo = $adminInfo;
    $app->instance('request', $req);
    $ctrl = new $class($app);
    return $ctrl;
};

$tabbarCtrl = $makeController(TabbarController::class, [], ['list' => [['name' => '篡改']]], ['admin_id' => 1, 'root' => 1]);
$tabbarResp = $tabbarCtrl->save()->getData();
$assert((int)($tabbarResp['code'] ?? -1) === 0, 'TabbarController::save 必须返回失败码拒绝写入');
$assert(str_contains((string)($tabbarResp['msg'] ?? ''), '已退役'), 'TabbarController::save 应明确告知后台编辑能力已退役');

// 3. 构造完整婚礼 360° 测试数据（含私密投诉 + 公开投诉 + 双人主评/补充印象 + CRM跟进 + 异议 + 合并冲突）
$now = time();
$uid1 = (int)Db::name('user')->insertGetId([
    'sn' => 940001, 'nickname' => '林晨', 'real_name' => '林晨', 'account' => 'u_p4_1',
    'password' => '', 'mobile' => '13900004001', 'avatar' => '', 'create_time' => $now, 'update_time' => $now,
]);
$uid2 = (int)Db::name('user')->insertGetId([
    'sn' => 940002, 'nickname' => '陈曦', 'real_name' => '陈曦', 'account' => 'u_p4_2',
    'password' => '', 'mobile' => '13900004002', 'avatar' => '', 'create_time' => $now, 'update_time' => $now,
]);
$oid = (int)Db::name('order')->insertGetId([
    'order_sn' => 'V11P4' . random_int(100000, 999999),
    'user_id' => $uid1,
    'order_status' => Order::STATUS_PENDING_SERVICE,
    'pay_status' => Order::PAY_STATUS_UNPAID,
    'deposit_paid' => 1, 'balance_paid' => 0,
    'total_amount' => 3980, 'pay_amount' => 3980, 'paid_amount' => 1000,
    'deposit_amount' => 1000, 'balance_amount' => 2980,
    'service_date' => date('Y-m-d', strtotime('+20 days')),
    'service_address' => '云庭酒店',
    'contact_name' => '林晨', 'contact_mobile' => '13900004001',
    'booking_role' => 'groom',
    'create_time' => $now, 'update_time' => $now,
]);
$order = Order::find($oid);
$wedding = WeddingAccessService::ensureWeddingForOrder($order);
$wid = (int)$wedding['id'];
WeddingDeliveryService::saveProfile($wid, ['groom_name' => '林晨', 'bride_name' => '陈曦', 'venue_name' => '云庭酒店'], 'admin', 1);
WeddingDeliveryService::createTask($wid, $oid, ['title' => '确认接亲时间', 'task_group' => 'prep']);

// 写入一条私密投诉 + 一条普通投诉
Db::name('complaint')->insert([
    'complaint_sn' => 'CP_PRIV_001',
    'order_id' => $oid,
    'user_id' => $uid2,
    'staff_id' => 1,
    'title' => '私密投诉敏感标题',
    'content' => '这是仅售后专岗可见的私密投诉正文',
    'is_private' => 1,
    'share_with_partner' => 0,
    'status' => 0,
    'create_time' => $now, 'update_time' => $now,
]);
Db::name('complaint')->insert([
    'complaint_sn' => 'CP_PUB_002',
    'order_id' => $oid,
    'user_id' => $uid1,
    'staff_id' => 1,
    'title' => '普通服务反馈',
    'content' => '普通沟通反馈内容',
    'is_private' => 0,
    'share_with_partner' => 1,
    'status' => 0,
    'create_time' => $now, 'update_time' => $now,
]);

// 写入双人评价（1主评分 + 1补充印象）
Db::name('review')->insert([
    'order_id' => $oid, 'order_item_id' => 1, 'user_id' => $uid1, 'staff_id' => 1,
    'score' => 5.0, 'content' => '新郎主评分好评', 'status' => 1, 'is_primary' => 1,
    'primary_item_key' => $oid . ':1', 'create_time' => $now, 'update_time' => $now,
]);
Db::name('review')->insert([
    'order_id' => $oid, 'order_item_id' => 1, 'user_id' => $uid2, 'staff_id' => 1,
    'score' => 5.0, 'content' => '新娘补充印象', 'status' => 0, 'is_primary' => 0,
    'primary_item_key' => null, 'create_time' => $now, 'update_time' => $now,
]);

// 写入 CRM 客户与跟进记录
$cid = (int)Db::name('customer')->insertGetId([
    'user_id' => $uid1, 'customer_name' => '林晨', 'customer_mobile' => '13900004001',
    'intention_level' => 'A', 'create_time' => $now, 'update_time' => $now,
]);
Db::name('follow_record')->insert([
    'customer_id' => $cid, 'advisor_id' => 1, 'admin_id' => 1,
    'follow_content' => '已确认星河厅档期与流程偏好', 'create_time' => $now,
]);

// 4. 非售后普通管理员调用 detail()：验证私密投诉严格脱敏隔离
$nonCsAdminId = (int)Db::name('admin')->insertGetId([
    'root' => 0, 'name' => '普通运营', 'account' => 'ops_non_cs_' . random_int(100, 999),
    'password' => 'x', 'create_time' => $now, 'update_time' => $now,
]);
$opsCtrl = $makeController(WeddingController::class, ['wedding_id' => $wid], [], ['admin_id' => $nonCsAdminId, 'root' => 0]);
$opsResp = $opsCtrl->detail()->getData();
$opsData = $opsResp['data'] ?? [];
$assert((int)($opsResp['code'] ?? 0) === 1, '普通管理员获取婚礼360°应成功');
$assert(($opsData['profile']['groom_name'] ?? '') === '林晨', '360°应返回结构化档案SSOT');
$assert(count($opsData['tasks'] ?? []) >= 1, '360°应返回三合一任务');
$assert(count($opsData['crm']['follow_records'] ?? []) === 1, '360°应返回CRM跟进记录');
$assert(count($opsData['reviews'] ?? []) === 2, '360°应返回双人评价');
$assert((int)($opsData['masked_private_complaint_count'] ?? 0) === 1, '非售后管理员必须触发1条私密投诉脱敏');
$privInOps = array_values(array_filter($opsData['complaints'] ?? [], static fn ($c) => ($c['complaint_sn'] ?? '') === 'CP_PRIV_001'))[0] ?? null;
$pubInOps = array_values(array_filter($opsData['complaints'] ?? [], static fn ($c) => ($c['complaint_sn'] ?? '') === 'CP_PUB_002'))[0] ?? null;
$assert($privInOps && (int)($privInOps['is_masked'] ?? 0) === 1 && !str_contains((string)$privInOps['content'], '私密投诉正文'), '私密投诉原文绝不得泄漏给无权岗位');
$assert($pubInOps && (int)($pubInOps['is_masked'] ?? 0) === 0 && str_contains((string)$pubInOps['content'], '普通沟通反馈'), '普通投诉应正常可见');

// 5. Root / 售后专岗管理员调用 detail()：可完整查看私密投诉
$rootCtrl = $makeController(WeddingController::class, ['wedding_id' => $wid], [], ['admin_id' => 1, 'root' => 1]);
$rootData = $rootCtrl->detail()->getData()['data'] ?? [];
$assert((int)($rootData['masked_private_complaint_count'] ?? -1) === 0, 'root管理员不应被脱敏');
$privInRoot = array_values(array_filter($rootData['complaints'] ?? [], static fn ($c) => ($c['complaint_sn'] ?? '') === 'CP_PRIV_001'))[0] ?? null;
$assert($privInRoot && (int)($privInRoot['is_masked'] ?? 1) === 0 && str_contains((string)$privInRoot['content'], '私密投诉正文'), 'root/售后专岗应能查看私密投诉原文');

// 6. 验证统一审核中心六队列 auditSummary() 统计准确
Db::name('wedding')->where('id', $wid)->update(['dispute_status' => 1]);
Db::name('wedding_merge_request')->insert([
    'target_wedding_id' => $wid, 'source_wedding_id' => 999, 'source_order_id' => 999,
    'initiator_user_id' => $uid1, 'status' => 'conflict_deferred', 'conflict_type' => 'dual_locked_program',
    'create_time' => $now, 'update_time' => $now,
]);
Db::name('refund_objection')->insert([
    'objection_sn' => 'OBJ_P4_001', 'refund_id' => 1, 'order_id' => $oid, 'wedding_id' => $wid,
    'user_id' => $uid2, 'reason' => '核实金额', 'status' => 'escalated',
    'create_time' => $now, 'update_time' => $now,
]);

$auditResp = $rootCtrl->auditSummary()->getData();
$auditData = $auditResp['data'] ?? [];
$assert((int)($auditResp['code'] ?? 0) === 1, 'auditSummary 应返回成功');
$assert(count($auditData['queues'] ?? []) === 6, '统一审核中心应返回固定6条待办队列');
$assert((int)($auditData['counts']['pending_reviews'] ?? 0) >= 1, '待审评价计数应>=1');
$assert((int)($auditData['counts']['relation_disputes'] ?? 0) >= 1, '关系冻结计数应>=1');
$assert((int)($auditData['counts']['merge_conflicts'] ?? 0) >= 1, '合并冲突计数应>=1');
$assert((int)($auditData['counts']['overdue_objections'] ?? 0) >= 1, '超时升级退款异议计数应>=1');
$assert((int)($auditData['total_pending'] ?? 0) >= 4, '待审合计应汇总各队列数量');

echo 'V11 第四期后台360°、私密投诉隔离、统一审核与底栏退役回归全部通过，共 ' . $assertCount . ' 项断言' . PHP_EOL;
