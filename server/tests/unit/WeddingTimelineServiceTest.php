<?php
declare(strict_types=1);

/**
 * 管家全天时间轴 / 物资道具 / 致辞提报 / 亲友切片服务测试。
 *
 * 覆盖：时间顺延纯函数、母亲版一键装配、级联顺延保护已完成节点、
 * 亲友切片严格脱敏、新人绑定保管人越权防护、致辞 upsert 幂等。
 *
 * 直接执行：
 *   php server/tests/unit/WeddingTimelineServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot);
$app->initialize();

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\wedding\OrderDayTimeline;
use app\common\model\wedding\OrderMaterialProp;
use app\common\model\wedding\OrderSpeechSubmission;
use app\common\service\WeddingArsenalService;
use app\common\service\WeddingTimelineService;
use app\common\service\WeddingWorkspaceService;
use think\facade\Db;

$assertions = 0;

$assertTrue = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('[FAIL] ' . $label);
    }
};

$assertSame = static function ($actual, $expected, string $label) use (&$assertions): void {
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s",
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
};

/** @var callable(callable, string): void */
$expectRuntime = static function (callable $handler, string $label) use (&$assertions): void {
    $assertions++;
    try {
        $handler();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException('[FAIL] 期望抛出 RuntimeException：' . $label);
};

// ---- 1. 时间顺延纯函数 ----
$assertSame('12:15', WeddingTimelineService::shiftTimeText('11:50', 25), '正向顺延跨小时');
$assertSame('07:50', WeddingTimelineService::shiftTimeText('08:10', -20), '负向顺延跨小时');
$assertSame('23:55', WeddingTimelineService::shiftTimeText('00:05', -10), '负向边界环绕到前一天');
$assertSame('00:10', WeddingTimelineService::shiftTimeText('23:50', 20), '正向边界环绕到次日');
$assertSame('08:05', WeddingTimelineService::shiftTimeText('非时间', 5), '非法时间兜底 08:00');
$assertSame('08:00', WeddingTimelineService::shiftTimeText('', 0), '空时间兜底 08:00');
$assertSame('08:00', WeddingTimelineService::shiftTimeText('25:00', 0), '越界时间兜底 08:00');

// ---- 2. 真实库临时记录 ----
$staffOperator = 992201;
$marker = 'TIMELINE_TEST';
$orderId = 0;
$workspaceId = 0;
$shareToken = '';
$timelineTplId = 0;
$materialTplId = 0;

try {
    $now = time();
    $orderId = (int)Db::name('order')->insertGetId([
        'order_sn' => 'TL' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
        'user_id' => 992299,
        'order_type' => Order::TYPE_NORMAL,
        'order_status' => Order::STATUS_PENDING_SERVICE,
        'pay_status' => Order::PAY_STATUS_PAID,
        'service_date' => '2026-12-24',
        'service_address' => '云顶酒店宴会厅',
        'contact_name' => '时间轴测试新人',
        'contact_mobile' => '13800000001',
        'source' => Order::SOURCE_ADMIN,
        'create_time' => $now,
        'update_time' => $now,
    ]);

    Db::name('order_item')->insert([
        'order_id' => $orderId,
        'staff_id' => $staffOperator,
        'package_id' => 0,
        'schedule_id' => 0,
        'service_date' => '2026-12-24',
        'time_slot' => 0,
        'staff_name' => '测试管家',
        'package_name' => '',
        'price' => 0,
        'quantity' => 1,
        'subtotal' => 0,
        'item_type' => OrderItem::TYPE_SERVICE,
        'item_status' => OrderItem::STATUS_PENDING,
        'confirm_status' => 1,
        'create_time' => $now,
        'update_time' => $now,
    ]);

    $workspace = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffOperator, false)['workspace'];
    $workspaceId = (int)$workspace['id'];
    $shareToken = (string)$workspace['couple_share_token'];
    WeddingWorkspaceService::saveWorkspaceMeta($orderId, [
        'groom_name' => '张三',
        'bride_name' => '李四',
    ], $staffOperator, false);

    // 2.1 母版：4 节点时间轴 + 物资包
    $timelineTpl = WeddingArsenalService::saveDayPlanTpl([
        'tpl_type' => 'timeline_module',
        'module_key' => 'pickup_home',
        'tpl_name' => $marker . '_接亲模块',
        'content' => [
            'nodes' => [
                [
                    'base_time' => '08:00',
                    'title' => '{groom_name}婚车集合',
                    'location_name' => '男方家楼下',
                    'address' => '幸福路 1 号',
                    'latitude' => 30.123456,
                    'longitude' => 120.123456,
                    'visible_roles' => ['butler', 'parents', 'car_captain'],
                    'role_tips' => ['parents' => '提前半小时到场', 'car_captain' => '头车提前热车'],
                    'contacts' => [['name' => '车队队长', 'mobile' => '13900000001', 'role' => 'car_captain']],
                    'sort' => 10,
                ],
                [
                    'base_time' => '09:00',
                    'title' => '接亲车队出发',
                    'location_name' => '女方家',
                    'address' => '美满路 2 号',
                    'latitude' => 30.223456,
                    'longitude' => 120.223456,
                    'visible_roles' => ['butler', 'director'],
                    'sort' => 20,
                ],
                [
                    'base_time' => '10:00',
                    'title' => '返程回男方家',
                    'location_name' => '男方家',
                    'address' => '幸福路 1 号',
                    'latitude' => 30.123456,
                    'longitude' => 120.123456,
                    'visible_roles' => ['butler', 'car_captain'],
                    'sort' => 30,
                ],
                [
                    'base_time' => '11:00',
                    'title' => '敬茶改口',
                    'location_name' => '男方家客厅',
                    'address' => '幸福路 1 号',
                    'latitude' => null,
                    'longitude' => null,
                    'visible_roles' => ['butler', 'bridesmaid'],
                    'sort' => 40,
                ],
            ],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);
    $timelineTplId = (int)$timelineTpl['id'];

    $materialTpl = WeddingArsenalService::saveDayPlanTpl([
        'tpl_type' => 'material_pack',
        'module_key' => 'custom',
        'tpl_name' => $marker . '_物资包',
        'content' => [
            'items' => [
                [
                    'item_name' => '真假对戒',
                    'quantity_text' => '1对',
                    'source_party' => 'couple',
                    'category' => 'ceremony',
                    'is_critical_prop' => 1,
                    'remark' => '真戒指由督导点收',
                ],
                [
                    'item_name' => '手捧花',
                    'quantity_text' => '1束',
                    'source_party' => 'team',
                    'category' => 'ceremony',
                    'is_critical_prop' => 0,
                ],
            ],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);
    $materialTplId = (int)$materialTpl['id'];

    // 2.2 一键装配：时间轴变量渲染 + 物资按名称去重
    $applied = WeddingTimelineService::applyDayPlanTemplates(
        $orderId,
        [$timelineTplId, $materialTplId, $materialTplId],
        $staffOperator,
        false
    );
    $assertSame(4, count($applied['timeline']), '一键装配写入 4 个时间轴节点');
    $assertSame(2, count($applied['materials']['lists']), '物资包按名称去重写入 2 项');
    $assertSame('张三婚车集合', (string)$applied['timeline'][0]['title'], '节点标题变量渲染');
    $assertSame('08:00', (string)$applied['timeline'][0]['effective_time'], '装配后生效时间等于基准时间');
    $assertSame(30.123456, $applied['timeline'][0]['latitude'], '节点纬度保留为 float');
    $assertSame(null, $applied['timeline'][3]['latitude'], '空纬度输出 null');
    $assertSame(1, (int)$applied['materials']['summary']['critical_count'], '物资汇总统计贵重道具数量');
    $assertSame(0, (int)$applied['materials']['summary']['critical_keeper_bound_count'], '未绑定保管人不计入');

    $nodeIds = array_map('intval', array_column($applied['timeline'], 'id'));
    $assertSame(4, count(array_unique($nodeIds)), '4 个节点 ID 唯一');

    // 2.3 打卡首节点后级联顺延：已完成节点绝不动
    WeddingTimelineService::toggleTimelineDone($orderId, $nodeIds[0], 1, $staffOperator, false);
    $shifted = WeddingTimelineService::shiftTimelineCascade($orderId, $nodeIds[1], 25, $staffOperator, false);
    $assertSame(3, (int)$shifted['affected_count'], '从第 2 节点起 3 个未完成节点被顺延');
    $assertSame(25, (int)$shifted['delta_minutes'], '顺延分钟数回显');
    $assertSame('08:00', (string)$shifted['timeline'][0]['effective_time'], '已完成节点生效时间不变');
    $assertSame(0, (int)$shifted['timeline'][0]['delay_offset_min'], '已完成节点偏移量不变');
    $assertSame('09:25', (string)$shifted['timeline'][1]['effective_time'], '目标节点精准顺延 +25 分钟');
    $assertSame('10:25', (string)$shifted['timeline'][2]['effective_time'], '目标后续节点级联顺延');
    $assertSame('11:25', (string)$shifted['timeline'][3]['effective_time'], '末尾节点级联顺延');

    $shiftedBack = WeddingTimelineService::shiftTimelineCascade($orderId, $nodeIds[2], -20, $staffOperator, false);
    $assertSame(2, (int)$shiftedBack['affected_count'], '负向顺延仅影响目标及后续未完成节点');
    $assertSame('09:25', (string)$shiftedBack['timeline'][1]['effective_time'], '目标之前节点不被反向顺延');
    $assertSame('10:05', (string)$shiftedBack['timeline'][2]['effective_time'], '负向顺延跨小时正确');
    $assertSame('11:05', (string)$shiftedBack['timeline'][3]['effective_time'], '末节点负向顺延正确');
    $assertSame(1, (int)$shiftedBack['timeline'][0]['is_done'], '已完成标记保持不变');

    $expectRuntime(static function () use ($orderId, $staffOperator): void {
        WeddingTimelineService::shiftTimelineCascade($orderId, 0, 0, $staffOperator, false);
    }, '顺延 0 分钟被拒绝');

    $clamped = WeddingTimelineService::shiftTimelineCascade($orderId, 0, 999, $staffOperator, false);
    $assertSame(240, (int)$clamped['delta_minutes'], '顺延分钟数上限夹紧 240');
    WeddingTimelineService::shiftTimelineCascade($orderId, 0, -999, $staffOperator, false);
    $clampedBack = WeddingTimelineService::shiftTimelineCascade($orderId, 0, 999, $staffOperator, false);
    $assertSame(240, (int)$clampedBack['delta_minutes'], '下限夹紧后可再次正向顺延');

    // 2.4 亲友切片：严格脱敏
    $parentsCard = WeddingTimelineService::getKinRoleCard($shareToken, 'parents');
    $assertSame('parents', (string)$parentsCard['role'], '父母切片角色回显');
    $assertSame('父母', (string)$parentsCard['role_label'], '父母切片角色名称');
    $assertSame(true, $parentsCard['large_font_mode'], '父母切片开启大字模式');
    $assertSame('张三', (string)$parentsCard['wedding_header']['groom_name'], '切片头部仅含新人姓名');
    $assertSame('2026-12-24', (string)$parentsCard['wedding_header']['service_date'], '切片头部婚期');
    $assertSame('云顶酒店宴会厅', (string)$parentsCard['wedding_header']['venue_name'], '切片头部场地');
    $assertSame(1, count($parentsCard['nodes']), '父母仅可见含 parents 角色的节点');
    $assertSame('提前半小时到场', (string)$parentsCard['nodes'][0]['role_tip'], '仅输出当前角色提示');
    $assertTrue(!array_key_exists('taboo_alerts', $parentsCard), '切片不含避讳红线');
    $assertTrue(!array_key_exists('mc_design', $parentsCard), '切片不含主持词脚本');
    $parentsJson = json_encode($parentsCard, JSON_UNESCAPED_UNICODE);
    $assertTrue(strpos((string)$parentsJson, 'taboo_alerts') === false, '序列化结果不含 taboo_alerts');
    $assertTrue(strpos((string)$parentsJson, 'mc_design') === false, '序列化结果不含 mc_design');
    $assertTrue(strpos((string)$parentsJson, 'price') === false, '序列化结果不含价格字段');
    $assertTrue(count($parentsCard['crew_contacts']) >= 1, '切片返回铁三角直拨清单');
    $assertSame('测试管家', (string)$parentsCard['crew_contacts'][0]['name'], '铁三角联系人姓名');

    $captainCard = WeddingTimelineService::getKinRoleCard($shareToken, 'car_captain');
    $assertSame(false, $captainCard['large_font_mode'], '车队队长不开启大字模式');
    $assertSame(2, count($captainCard['nodes']), '车队队长仅可见含 car_captain 的节点');
    $assertSame(4, count($captainCard['navigation_stops']), '导航站点含全部地点节点');
    $assertSame('男方家楼下', (string)$captainCard['navigation_stops'][0]['location_name'], '导航站点地点名称');

    $expectRuntime(static function () use ($shareToken): void {
        WeddingTimelineService::getKinRoleCard($shareToken, 'unknown_role');
    }, '非法亲友角色被拒绝');

    // 2.5 新人绑定保管人：不可越权改现场核销字段
    $ringItem = null;
    foreach ($applied['materials']['lists'] as $material) {
        if ((string)$material['item_name'] === '真假对戒') {
            $ringItem = $material;
            break;
        }
    }
    $assertTrue($ringItem !== null, '物资列表包含真假对戒');
    $updatedMaterial = WeddingTimelineService::coupleUpdateMaterial(
        $shareToken,
        0,
        0,
        (int)$ringItem['id'],
        [
            'prepare_status' => 'ready',
            'keeper_name' => '张叔叔',
            'keeper_mobile' => '13900000002',
            'remark' => '戒指交给张叔叔保管',
            'handover_status' => 'director_received',
            'received_by_staff_id' => 999,
        ]
    );
    $assertSame('ready', (string)$updatedMaterial['item']['prepare_status'], '新人可更新备婚状态');
    $assertSame('张叔叔', (string)$updatedMaterial['item']['keeper_name'], '新人可绑定保管人');
    $assertSame('13900000002', (string)$updatedMaterial['item']['keeper_mobile'], '新人可填写保管人电话');
    $assertSame('with_keeper', (string)$updatedMaterial['item']['handover_status'], '新人无法篡改交接状态');
    $assertSame(0, (int)$updatedMaterial['item']['received_by_staff_id'], '新人无法篡改点收人');
    $assertSame(1, (int)$updatedMaterial['materials']['summary']['critical_keeper_bound_count'], '绑定保管人后计入汇总');

    $expectRuntime(static function () use ($shareToken, $ringItem): void {
        WeddingTimelineService::coupleUpdateMaterial($shareToken, 0, 0, (int)$ringItem['id'], [
            'prepare_status' => 'lost',
        ]);
    }, '非法准备状态被拒绝');

    // 2.6 致辞 upsert 幂等
    $firstSpeech = WeddingTimelineService::saveSpeechSubmission($shareToken, 0, 0, [
        'speech_role' => 'groom_vow',
        'speaker_name' => '张三',
        'content_text' => '第一版誓言',
        'image_urls' => [],
    ]);
    $firstSpeechId = (int)$firstSpeech['submission']['id'];
    $assertTrue($firstSpeechId > 0, '首次提报生成记录');
    $assertSame(5, count($firstSpeech['speeches']['submissions']), '提报列表固定 5 个角色槽位');

    $secondSpeech = WeddingTimelineService::saveSpeechSubmission($shareToken, 0, 0, [
        'speech_role' => 'groom_vow',
        'speaker_name' => '张三',
        'content_text' => '第二版誓言',
        'image_urls' => ['uploads/test/vow.png'],
    ]);
    $assertSame($firstSpeechId, (int)$secondSpeech['submission']['id'], '重复提报复用同一记录');
    $assertSame('第二版誓言', (string)$secondSpeech['submission']['content_text'], '重复提报覆盖正文');
    $assertSame(1, (int)OrderSpeechSubmission::where('workspace_id', $workspaceId)
        ->where('speech_role', 'groom_vow')
        ->count(), '同一角色仅一条提报记录');
    $assertSame(1, count($secondSpeech['speeches']['submissions'][0]['image_urls']), '附图地址写入');

    $expectRuntime(static function () use ($shareToken): void {
        WeddingTimelineService::saveSpeechSubmission($shareToken, 0, 0, [
            'speech_role' => 'unknown_vow',
            'content_text' => '非法角色',
        ]);
    }, '非法致辞角色被拒绝');

    // 2.7 新人协同首页真实摘要
    $hub = WeddingWorkspaceService::getCoupleHubData($shareToken, 0, 0);
    $assertSame(2, (int)$hub['materials_summary']['total'], '协同首页物资总数');
    $assertSame(1, (int)$hub['materials_summary']['ready_count'], '协同首页物资备好数量');
    $assertSame(1, (int)$hub['materials_summary']['critical_keeper_bound_count'], '协同首页贵重道具绑定数');
    $assertSame(1, (int)$hub['speeches_summary']['submitted_count'], '协同首页致辞提交数');
    $assertSame(5, (int)$hub['speeches_summary']['total_roles'], '协同首页致辞角色总数');
    $assertSame(4, (int)$hub['timeline_summary']['total'], '协同首页时间轴节点数');
    $assertSame(1, (int)$hub['timeline_summary']['done_count'], '协同首页已完成节点数');
} finally {
    if ($orderId > 0) {
        $workspaceIds = Db::name('order_wedding_workspace')->where('order_id', $orderId)->column('id');
        if (!empty($workspaceIds)) {
            Db::name('order_day_timeline')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_material_prop')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_speech_submission')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_ceremony_program')->whereIn('workspace_id', $workspaceIds)->delete();
        }
        Db::name('order_wedding_workspace')->where('order_id', $orderId)->delete();
        Db::name('order_item')->where('order_id', $orderId)->delete();
        Db::name('order')->where('id', $orderId)->delete();
    }
    if ($staffOperator > 0) {
        Db::name('staff_day_plan_tpl')->where('staff_id', $staffOperator)->delete();
    }
}

echo "OK: {$assertions} assertions passed\n";
