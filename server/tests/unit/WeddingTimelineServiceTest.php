<?php
declare(strict_types=1);

/**
 * 管家全天时间轴 / 物资道具 / 致辞提报 / 亲友切片服务测试。
 *
 * 覆盖：时间顺延纯函数、母亲版一键装配、级联顺延保护已完成节点、
 * 亲友切片严格脱敏、新人绑定保管人越权防护、致辞 upsert 幂等。
 *
 * 运行前需设置独立本机测试数据库端口（非 3306），例如：
 *   WEDDING_TEST_MYSQL_PORT=13306 php server/tests/unit/WeddingTimelineServiceTest.php
 *
 * 直接执行：
 *   php server/tests/unit/WeddingTimelineServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'TestDbBootstrap.php';
$testDb = WeddingTestDbBootstrap::boot('timeline');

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
[$staffOperator, $testUserId] = WeddingTestDbBootstrap::uniqueRandomIds(2);
$marker = WeddingTestDbBootstrap::randomMarker('TIMELINE');
$orderId = 0;
$workspaceId = 0;
$shareToken = '';
$timelineTplId = 0;
$materialTplId = 0;

try {
    $now = time();
    $orderId = (int)Db::name('order')->insertGetId([
        'order_sn' => 'TL' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
        'user_id' => $testUserId,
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
    $assertTrue(isset($hub['memorial_summary']['status']), '协同首页返回声音纪念卡摘要');

    // 2.8 新人只读全天时间轴与一键归零顺延
    $coupleTimeline = WeddingTimelineService::getCoupleTimeline($shareToken, 0, 0);
    $assertSame(4, count($coupleTimeline['nodes']), '新人时间轴返回全部 4 个节点');
    $assertSame(1, (int)$coupleTimeline['summary']['done_count'], '新人时间轴已完成计数');
    $assertTrue(!isset($coupleTimeline['nodes'][0]['role_tips']), '新人时间轴不包含内部角色提示');

    $resetResult = WeddingTimelineService::resetTimelineDelay($orderId, 0, $staffOperator, false);
    $assertTrue((int)$resetResult['affected_count'] >= 1, '归零顺延影响未打卡延期节点');
    foreach ($resetResult['timeline'] as $tlNode) {
        if ((int)$tlNode['is_done'] === 0) {
            $assertSame(0, (int)$tlNode['delay_offset_min'], '未打卡节点归零后偏移为 0');
            $assertSame((string)$tlNode['base_time'], (string)$tlNode['effective_time'], '未打卡节点恢复基准时间');
        }
    }

    // 2.9 新人补录时间轴节点：联系人 + PC 备婚入口 + 模块选项
    $createdNode = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '新人补录：晨袍拍摄',
        'base_time' => '07:20',
        'module_key' => 'first_look',
        'location_name' => '新娘家',
        'address' => '美满路 8 号',
        'contacts' => [['name' => '伴娘小雅', 'mobile' => '13900000003', 'role' => 'bridesmaid']],
    ]);
    $createdNodeId = (int)$createdNode['node']['id'];
    $assertTrue($createdNodeId > 0, '新人新增时间轴节点');
    $assertSame('07:20', (string)$createdNode['node']['effective_time'], '新增节点生效时间等于基准时间');
    $assertSame(0, (int)$createdNode['node']['delay_offset_min'], '新增节点无顺延偏移');
    $assertSame(1, count($createdNode['node']['contacts']), '新增节点返回联系人');
    $assertSame('/pc/wedding-prep?token=' . $shareToken, (string)$createdNode['timeline']['pc_prep_path'], '新人时间轴返回 PC 备婚路径');
    $assertSame(6, count($createdNode['timeline']['module_options']), '新人时间轴返回 6 个全天模块选项');

    $createdNodeFound = false;
    foreach ($createdNode['timeline']['nodes'] as $tlNode) {
        if ((int)$tlNode['id'] !== $createdNodeId) {
            continue;
        }
        $createdNodeFound = true;
        $assertSame('伴娘小雅', (string)$tlNode['contacts'][0]['name'], '新人时间轴节点携带联系人');
        $assertSame('bridesmaid', (string)$tlNode['contacts'][0]['role'], '联系人角色保留');
        $assertTrue(!array_key_exists('role_tips', $tlNode), '新人时间轴节点不含内部提示');
        $assertTrue(!array_key_exists('visible_roles', $tlNode), '新人时间轴节点不含可见角色');
    }
    $assertTrue($createdNodeFound, '新人时间轴返回新增节点');

    // 2.10 新人编辑带顺延与角色提示的未打卡节点：保留后台顺延与脱敏边界
    Db::name('order_day_timeline')->where('id', $nodeIds[1])->update([
        'role_tips_json' => json_encode(['parents' => '车队出发前合影'], JSON_UNESCAPED_UNICODE),
        'visible_roles_json' => json_encode(['butler', 'parents'], JSON_UNESCAPED_UNICODE),
    ]);
    WeddingTimelineService::shiftTimelineCascade($orderId, $nodeIds[1], 15, $staffOperator, false);

    $editedNode = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'node_id' => $nodeIds[1],
        'title' => '车队出发（新人修订）',
        'base_time' => '09:10',
        'location_name' => '女方家楼下',
        'address' => '美满路 2 号东门',
        'contacts' => [['name' => '头车司机', 'mobile' => '13900000004', 'role' => 'car_captain']],
    ]);
    $assertSame('车队出发（新人修订）', (string)$editedNode['node']['title'], '新人可修改节点标题');
    $assertSame('09:10', (string)$editedNode['node']['base_time'], '新人可修改基准时间');
    $assertSame(15, (int)$editedNode['node']['delay_offset_min'], '编辑保留后台顺延偏移');
    $assertSame('09:25', (string)$editedNode['node']['effective_time'], '生效时间按原顺延偏移重算');
    $assertSame('美满路 2 号东门', (string)$editedNode['node']['address'], '新人可修改地址');
    $assertSame(1, count($editedNode['node']['contacts']), '编辑后返回新联系人');

    $adminNode = null;
    foreach (WeddingTimelineService::listTimeline($workspaceId) as $tlNode) {
        if ((int)$tlNode['id'] === $nodeIds[1]) {
            $adminNode = $tlNode;
            break;
        }
    }
    $assertTrue($adminNode !== null, '后台时间轴仍存在被编辑节点');
    $assertSame('车队出发前合影', (string)$adminNode['role_tips']['parents'], '后台角色提示未被覆盖');
    $assertSame(['butler', 'parents'], $adminNode['visible_roles'], '后台可见角色未被覆盖');

    // 2.11 已打卡节点不可修改 / 删除
    $expectRuntime(static function () use ($shareToken, $nodeIds): void {
        WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
            'node_id' => $nodeIds[0],
            'title' => '试图修改已打卡节点',
        ]);
    }, '已打卡节点禁止新人修改');
    $expectRuntime(static function () use ($shareToken, $nodeIds): void {
        WeddingTimelineService::coupleDeleteTimelineNode($shareToken, 0, 0, $nodeIds[0]);
    }, '已打卡节点禁止新人删除');

    // 2.12 新人删除未打卡节点
    $deletedTimeline = WeddingTimelineService::coupleDeleteTimelineNode($shareToken, 0, 0, $createdNodeId);
    $remainingIds = array_map('intval', array_column($deletedTimeline['timeline']['nodes'], 'id'));
    $assertTrue(!in_array($createdNodeId, $remainingIds, true), '新人删除未打卡节点成功');
    $assertSame(4, count($remainingIds), '删除后时间轴回到 4 个节点');

    // 2.13 新人新增自备物资：伪造交接与来源字段被忽略
    $savedMaterial = WeddingTimelineService::coupleSaveMaterial($shareToken, 0, 0, [
        'item_name' => '新人自备喜糖',
        'quantity_text' => '20盒',
        'category' => '伴手礼',
        'keeper_name' => '李四',
        'prepare_status' => 'ready',
        'source_party' => 'hotel',
        'handover_status' => 'director_received',
        'received_by_staff_id' => 888,
    ]);
    $coupleItemId = (int)$savedMaterial['item']['id'];
    $assertTrue($coupleItemId > 0, '新人新增自备物资成功');
    $assertSame('couple', (string)$savedMaterial['item']['source_party'], '新增物资来源强制为新人');
    $assertSame('with_keeper', (string)$savedMaterial['item']['handover_status'], '新增物资交接状态强制为保管人持有');
    $assertSame(0, (int)$savedMaterial['item']['received_by_staff_id'], '新增物资忽略伪造点收人');
    $assertSame('ready', (string)$savedMaterial['item']['prepare_status'], '新增物资可设置备婚状态');

    $editedMaterial = WeddingTimelineService::coupleSaveMaterial($shareToken, 0, 0, [
        'item_id' => $coupleItemId,
        'item_name' => '新人自备喜糖礼盒',
        'quantity_text' => '24盒',
        'keeper_name' => '李四妈妈',
        'source_party' => 'team',
        'handover_status' => 'returned',
    ]);
    $assertSame('新人自备喜糖礼盒', (string)$editedMaterial['item']['item_name'], '新人可修改自备物资名称');
    $assertSame('24盒', (string)$editedMaterial['item']['quantity_text'], '新人可修改物资数量');
    $assertSame('李四妈妈', (string)$editedMaterial['item']['keeper_name'], '新人可修改保管人');
    $assertSame('couple', (string)$editedMaterial['item']['source_party'], '编辑忽略伪造来源');
    $assertSame('with_keeper', (string)$editedMaterial['item']['handover_status'], '编辑忽略伪造交接状态');

    // 2.14 新人删除自备物资：非自备 / 已点收均被拒绝
    $hotelItemId = (int)Db::name('order_material_prop')->insertGetId([
        'workspace_id' => $workspaceId,
        'category' => 'ceremony',
        'item_name' => '酒店香槟塔',
        'quantity_text' => '1座',
        'source_party' => 'hotel',
        'is_critical_prop' => 0,
        'prepare_status' => 'todo',
        'keeper_name' => '',
        'keeper_mobile' => '',
        'handover_status' => 'with_keeper',
        'received_by_staff_id' => 0,
        'received_at' => 0,
        'returned_to_name' => '',
        'returned_at' => 0,
        'remark' => '',
        'sort' => 500,
        'create_time' => time(),
        'update_time' => time(),
    ]);
    Db::name('order_material_prop')->where('id', (int)$ringItem['id'])->update(['handover_status' => 'director_received']);

    $expectRuntime(static function () use ($shareToken, $hotelItemId): void {
        WeddingTimelineService::coupleDeleteMaterial($shareToken, 0, 0, $hotelItemId);
    }, '酒店来源物资禁止新人删除');
    $expectRuntime(static function () use ($shareToken, $ringItem): void {
        WeddingTimelineService::coupleDeleteMaterial($shareToken, 0, 0, (int)$ringItem['id']);
    }, '已点收物资禁止新人删除');

    $deletedMaterial = WeddingTimelineService::coupleDeleteMaterial($shareToken, 0, 0, $coupleItemId);
    $remainingItemIds = array_map('intval', array_column($deletedMaterial['materials']['lists'], 'id'));
    $assertTrue(!in_array($coupleItemId, $remainingItemIds, true), '新人删除未交接自备物资成功');

    // ---- 2.15 多日（-1 / 0 / 1）+ 同天乱序插入按 (day_offset, effective_time) 自动排序 ----
    $multiPre = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '婚前一天布置',
        'base_time' => '18:00',
        'day_offset' => -1,
        'party_side' => 'both',
    ]);
    $multiPreId = (int)$multiPre['node']['id'];
    $multiNext = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '婚后次日送客',
        'base_time' => '09:00',
        'day_offset' => 1,
        'party_side' => 'both',
    ]);
    $multiNextId = (int)$multiNext['node']['id'];
    $day0A = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '当天插队A',
        'base_time' => '08:30',
        'day_offset' => 0,
    ]);
    $day0AId = (int)$day0A['node']['id'];
    $day0B = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '当天插队B',
        'base_time' => '08:10',
        'day_offset' => 0,
    ]);
    $day0BId = (int)$day0B['node']['id'];

    $orderedNodes = WeddingTimelineService::getCoupleTimeline($shareToken, 0, 0)['nodes'];
    $indexById = [];
    foreach ($orderedNodes as $orderedIndex => $orderedNode) {
        $indexById[(int)$orderedNode['id']] = $orderedIndex;
    }
    $assertTrue($indexById[$multiPreId] < $indexById[$day0BId], '多日排序：婚前一天节点排在最前');
    $assertTrue($indexById[$day0BId] < $indexById[$day0AId], '同天乱序插入按生效时间升序');
    $assertTrue($indexById[$day0AId] < $indexById[$multiNextId], '婚后次日节点排在当天之后');
    $assertSame(-1, (int)$multiPre['node']['day_offset'], '婚前一天节点天数偏移写入');
    $assertSame('both', (string)$multiPre['node']['party_side'], '节点归属方默认 both');

    // ---- 2.16 顺延隔离：当天同侧 + both，不误延对侧与前后日 ----
    $groomFirst = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '男方换装',
        'base_time' => '12:00',
        'day_offset' => 0,
        'party_side' => 'groom',
        'location_name' => '男方厅',
        'address' => '男方路 1 号',
        'latitude' => 31.1,
        'longitude' => 121.2,
    ]);
    $groomFirstId = (int)$groomFirst['node']['id'];
    $brideOnly = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '女方补妆',
        'base_time' => '12:15',
        'day_offset' => 0,
        'party_side' => 'bride',
        'location_name' => '女方厅',
        'address' => '女方路 2 号',
    ]);
    $brideOnlyId = (int)$brideOnly['node']['id'];
    $groomSecond = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '男方敬酒',
        'base_time' => '12:30',
        'day_offset' => 0,
        'party_side' => 'groom',
    ]);
    $groomSecondId = (int)$groomSecond['node']['id'];
    $bothNode = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '双方合影',
        'base_time' => '12:45',
        'day_offset' => 0,
        'party_side' => 'both',
    ]);
    $bothNodeId = (int)$bothNode['node']['id'];
    $preDayNode = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '婚前彩排',
        'base_time' => '12:20',
        'day_offset' => -1,
        'party_side' => 'groom',
    ]);
    $preDayNodeId = (int)$preDayNode['node']['id'];
    $nextDayNode = WeddingTimelineService::coupleSaveTimelineNode($shareToken, 0, 0, [
        'title' => '婚后回门',
        'base_time' => '12:10',
        'day_offset' => 1,
        'party_side' => 'groom',
    ]);
    $nextDayNodeId = (int)$nextDayNode['node']['id'];

    $isolated = WeddingTimelineService::shiftTimelineCascade($orderId, $groomFirstId, 15, $staffOperator, false);
    $isolatedById = [];
    foreach ($isolated['timeline'] as $isolatedNode) {
        $isolatedById[(int)$isolatedNode['id']] = $isolatedNode;
    }
    $assertSame(15, (int)$isolatedById[$groomFirstId]['delay_offset_min'], '起始男方节点自身顺延');
    $assertSame(15, (int)$isolatedById[$groomSecondId]['delay_offset_min'], '当天后续男方节点顺延');
    $assertSame(15, (int)$isolatedById[$bothNodeId]['delay_offset_min'], '当天后续 both 节点顺延');
    $assertSame(0, (int)$isolatedById[$brideOnlyId]['delay_offset_min'], '不误延当天女方独立节点');
    $assertSame(0, (int)$isolatedById[$preDayNodeId]['delay_offset_min'], '不误延婚前一天节点');
    $assertSame(0, (int)$isolatedById[$nextDayNodeId]['delay_offset_min'], '不误延婚后次日节点');

    $globalShift = WeddingTimelineService::shiftTimelineCascade($orderId, 0, 10, $staffOperator, false);
    $globalById = [];
    foreach ($globalShift['timeline'] as $globalNode) {
        $globalById[(int)$globalNode['id']] = $globalNode;
    }
    $assertSame(25, (int)$globalById[$groomFirstId]['delay_offset_min'], '全局顺延叠加当天男方节点');
    $assertSame(10, (int)$globalById[$brideOnlyId]['delay_offset_min'], '全局顺延覆盖当天双方其余节点');
    $assertSame(0, (int)$globalById[$preDayNodeId]['delay_offset_min'], '全局顺延不波及婚前一天');
    $assertSame(0, (int)$globalById[$nextDayNodeId]['delay_offset_min'], '全局顺延不波及婚后次日');

    // ---- 2.17 坐标写入 + 亲友卡男 / 女方精准分流 ----
    $assertSame('男方厅', (string)$groomFirst['node']['location_name'], '新人新增节点返回地点');
    $assertTrue(abs((float)$groomFirst['node']['latitude'] - 31.1) < 0.000001, '新人坐标纬度写入');
    $assertTrue(abs((float)$groomFirst['node']['longitude'] - 121.2) < 0.000001, '新人坐标经度写入');

    $groomCard = WeddingTimelineService::getKinRoleCard($shareToken, 'parents', 'groom');
    $brideCard = WeddingTimelineService::getKinRoleCard($shareToken, 'parents', 'bride');
    $groomNodeIds = array_map('intval', array_column($groomCard['nodes'], 'id'));
    $brideNodeIds = array_map('intval', array_column($brideCard['nodes'], 'id'));
    $assertSame('groom', (string)$groomCard['side'], '男方亲友卡回显归属侧');
    $assertTrue(in_array($groomFirstId, $groomNodeIds, true), '男方卡包含男方节点');
    $assertTrue(!in_array($brideOnlyId, $groomNodeIds, true), '男方卡不含女方独立节点');
    $assertTrue(in_array($brideOnlyId, $brideNodeIds, true), '女方卡包含女方节点');
    $assertTrue(!in_array($groomFirstId, $brideNodeIds, true), '女方卡不含男方独立节点');
    $groomNavNames = array_column($groomCard['navigation_stops'], 'location_name');
    $assertTrue(in_array('男方厅', $groomNavNames, true), '男方导航保留男方地点');
    $assertTrue(!in_array('女方厅', $groomNavNames, true), '男方导航过滤女方地点');
    $assertTrue(array_key_exists('day_offset', $groomCard['nodes'][0]), '亲友卡节点携带天数偏移');
    $assertTrue(array_key_exists('party_side', $groomCard['nodes'][0]), '亲友卡节点携带归属方');
    $assertTrue(array_key_exists('linked_materials', $groomCard['nodes'][0]), '亲友卡节点携带关联物资');

    // ---- 2.18 物资归属 / 携带时机 / 节点挂接与删除归零 ----
    $linkedMaterial = WeddingTimelineService::coupleSaveMaterial($shareToken, 0, 0, [
        'item_name' => '女方晨袍',
        'quantity_text' => '1件',
        'category' => 'bride_prep',
        'owner_side' => 'bride',
        'bring_stage' => 'pre_hotel',
        'timeline_node_id' => $groomSecondId,
    ]);
    $linkedItemId = (int)$linkedMaterial['item']['id'];
    $assertSame('bride', (string)$linkedMaterial['item']['owner_side'], '物资筹备归属方写入');
    $assertSame('pre_hotel', (string)$linkedMaterial['item']['bring_stage'], '物资携带时机写入');
    $assertSame($groomSecondId, (int)$linkedMaterial['item']['timeline_node_id'], '物资关联时间轴节点写入');

    $groomSecondListNode = null;
    foreach (WeddingTimelineService::listTimeline($workspaceId) as $listNode) {
        if ((int)$listNode['id'] === $groomSecondId) {
            $groomSecondListNode = $listNode;
            break;
        }
    }
    $assertTrue($groomSecondListNode !== null, '时间轴列表返回挂接节点');
    $assertSame(1, count($groomSecondListNode['linked_materials']), '节点挂接 1 项物资');
    $assertSame($linkedItemId, (int)$groomSecondListNode['linked_materials'][0]['id'], '挂接物资 ID 正确');
    $assertSame('bride', (string)$groomSecondListNode['linked_materials'][0]['owner_side'], '挂接物资归属方正确');

    WeddingTimelineService::coupleDeleteTimelineNode($shareToken, 0, 0, $groomSecondId);
    $linkedItemAfter = null;
    foreach (WeddingTimelineService::listMaterials($workspaceId)['lists'] as $materialRow) {
        if ((int)$materialRow['id'] === $linkedItemId) {
            $linkedItemAfter = $materialRow;
            break;
        }
    }
    $assertTrue($linkedItemAfter !== null, '删除节点后物资仍保留');
    $assertSame(0, (int)$linkedItemAfter['timeline_node_id'], '删除时间轴节点后物资关联自动归零');

    // ---- 2.19 致辞单人定向免登读取：脱敏与角色范本优先 ----
    WeddingArsenalService::saveDayPlanTpl([
        'tpl_type' => 'speech_sample',
        'module_key' => 'custom',
        'tpl_name' => $marker . '_女方致辞范本',
        'content' => ['speech_role' => 'bride_vow', 'content_text' => '女方致辞范本正文'],
        'status' => 1,
    ], 'platform', 0);
    WeddingArsenalService::saveDayPlanTpl([
        'tpl_type' => 'speech_sample',
        'module_key' => 'custom',
        'tpl_name' => $marker . '_新郎致辞范本',
        'content' => ['speech_role' => 'groom_vow', 'content_text' => '新郎致辞范本正文'],
        'status' => 1,
    ], 'platform', 0);

    $speechSlot = WeddingTimelineService::getSpeechSlotForInvite($shareToken, 'groom_vow');
    $assertSame('groom_vow', (string)$speechSlot['slot']['speech_role'], '定向读取返回目标致辞槽位');
    $assertSame('张三', (string)$speechSlot['wedding_header']['groom_name'], '定向读取返回婚期头部新郎姓名');
    $assertTrue(count($speechSlot['speech_samples']) >= 2, '定向读取返回致辞范本');
    $assertSame(
        'groom_vow',
        (string)($speechSlot['speech_samples'][0]['content']['speech_role'] ?? ''),
        '匹配角色的致辞范本排首位'
    );
    $assertTrue(!array_key_exists('submissions', $speechSlot), '定向读取不含全员提报清单');
    $assertTrue(!array_key_exists('taboo_alerts', $speechSlot), '定向读取不含避讳红线');

    $expectRuntime(static function () use ($shareToken): void {
        WeddingTimelineService::getSpeechSlotForInvite($shareToken, 'unknown_vow');
    }, '非法致辞角色定向读取被拒绝');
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
        Db::name('staff_day_plan_tpl')->where('tpl_name', 'like', $marker . '%')->delete();
        Db::name('staff_day_plan_tpl')->where('staff_id', $staffOperator)->delete();
    }
    $testDb->teardown();
}

echo "OK: {$assertions} assertions passed\n";
