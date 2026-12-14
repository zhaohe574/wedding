<?php
declare(strict_types=1);

/**
 * 订单婚礼协同主舱与仪式编排服务测试。
 *
 * 覆盖：角色推断、主舱初始化与分享令牌、问卷信息吸取、母版确定性装配、
 * 发布后新人读取、换歌白名单、签署锁定与锁定快照派生新版本。
 *
 * 运行前需设置独立本机测试数据库端口（非 3306），例如：
 *   WEDDING_TEST_MYSQL_PORT=13306 php server/tests/unit/WeddingWorkspaceServiceTest.php
 *
 * 直接执行：
 *   php server/tests/unit/WeddingWorkspaceServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'TestDbBootstrap.php';
$testDb = WeddingTestDbBootstrap::boot('workspace');

use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\questionnaire\CoupleQuestionnaireTask;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\service\WeddingArsenalService;
use app\common\service\WeddingWorkspaceAccessService;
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

// ---- 1. 角色推断：主持 / 管家 / 督导 ----
$assertSame('mc', WeddingWorkspaceAccessService::inferCrewRoleByCategory('首席主持人'), '主持人分类映射 mc');
$assertSame('mc', WeddingWorkspaceAccessService::inferCrewRoleByCategory('司仪'), '司仪分类默认 mc');
$assertSame('mc', WeddingWorkspaceAccessService::inferCrewRoleByCategory(''), '空分类默认 mc');
$assertSame('butler', WeddingWorkspaceAccessService::inferCrewRoleByCategory('婚礼管家'), '管家分类映射 butler');
$assertSame('butler', WeddingWorkspaceAccessService::inferCrewRoleByCategory('统筹秘书'), '统筹秘书映射 butler');
$assertSame('director', WeddingWorkspaceAccessService::inferCrewRoleByCategory('现场督导'), '督导分类映射 director');
$assertSame('director', WeddingWorkspaceAccessService::inferCrewRoleByCategory('音控执行'), '音控执行映射 director');

// ---- 1B. 分享令牌与场控码生成 ----
$assertSame(1, preg_match('/^[0-9a-f]{32}$/', OrderWeddingWorkspace::generateShareToken()), '分享令牌为 32 位十六进制');
$assertSame(1, preg_match('/^[A-Za-z0-9]{8}$/', OrderWeddingWorkspace::generatePadCode()), '场控口令为 8 位数字 + 大小写字母');

// ---- 2. 真实库：主舱初始化 / 问卷吸取 / 母版装配 / 发布 / 换歌 / 签署 ----
[$staffOperator, $staffOutsider, $testUserId] = WeddingTestDbBootstrap::uniqueRandomIds(3);
$marker = WeddingTestDbBootstrap::randomMarker('WORKSPACE');
$orderId = 0;
$questionnaireTaskId = 0;

try {
    $now = time();
    $orderId = (int)Db::name('order')->insertGetId([
        'order_sn' => 'WS' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
        'user_id' => $testUserId,
        'order_type' => Order::TYPE_NORMAL,
        'order_status' => Order::STATUS_PENDING_SERVICE,
        'pay_status' => Order::PAY_STATUS_PAID,
        'service_date' => '2026-12-20',
        'service_address' => '云顶酒店宴会厅',
        'contact_name' => '测试新人',
        'contact_mobile' => '13800000000',
        'source' => Order::SOURCE_ADMIN,
        'create_time' => $now,
        'update_time' => $now,
    ]);

    Db::name('order_item')->insert([
        'order_id' => $orderId,
        'staff_id' => $staffOperator,
        'package_id' => 0,
        'schedule_id' => 0,
        'service_date' => '2026-12-20',
        'time_slot' => 0,
        'staff_name' => '测试主持人',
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

    // 2.1 最新已提交问卷：新郎 / 新娘 / 避讳项
    $questionsSnapshot = [
        ['id' => 'q1', 'title' => '新郎姓名', 'category' => '基本信息', 'type' => 'text'],
        ['id' => 'q2', 'title' => '新娘姓名', 'category' => '基本信息', 'type' => 'text'],
        ['id' => 'q3', 'title' => '需要避讳的话题', 'category' => '避讳与禁忌', 'type' => 'textarea'],
    ];
    $answersSnapshot = [
        ['key' => 'q1', 'title' => '新郎姓名', 'type' => 'text', 'value' => '张三'],
        ['key' => 'q2', 'title' => '新娘姓名', 'type' => 'text', 'value' => '李四'],
        ['key' => 'q3', 'title' => '需要避讳的话题', 'type' => 'textarea', 'value' => '不能提离异'],
    ];
    $questionnaireTaskId = (int)Db::name('couple_questionnaire_task')->insertGetId([
        'task_sn' => 'NQ' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
        'order_id' => $orderId,
        'order_item_id' => 0,
        'user_id' => $testUserId,
        'staff_id' => $staffOperator,
        'questionnaire_id' => 0,
        'version_id' => 0,
        'version_no' => 1,
        'title_snapshot' => '测试问卷',
        'description_snapshot' => '',
        'questions_snapshot' => json_encode($questionsSnapshot, JSON_UNESCAPED_UNICODE),
        'push_mode' => 1,
        'status' => CoupleQuestionnaireTask::STATUS_SUBMITTED,
        'send_status' => CoupleQuestionnaireTask::SEND_STATUS_SENT,
        'submit_time' => $now,
        'submitted_time' => $now,
        'create_time' => $now,
        'update_time' => $now,
    ]);
    Db::name('couple_questionnaire_answer')->insert([
        'task_id' => $questionnaireTaskId,
        'order_id' => $orderId,
        'questionnaire_id' => 0,
        'version_id' => 0,
        'version_no' => 1,
        'user_id' => $testUserId,
        'staff_id' => $staffOperator,
        'questions_snapshot' => json_encode($questionsSnapshot, JSON_UNESCAPED_UNICODE),
        'answers' => json_encode($answersSnapshot, JSON_UNESCAPED_UNICODE),
        'create_time' => $now,
    ]);

    // 2.2 主舱初始化：分享令牌 + 问卷自动填充 + 权限上下文
    $detail = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffOperator, false);
    $workspace = $detail['workspace'];
    $shareToken = (string)$workspace['couple_share_token'];

    $assertTrue((bool)preg_match('/^[0-9a-f]{32}$/', $shareToken) === true, '主舱生成 32 位十六进制分享令牌');
    $assertSame($staffOperator, (int)$workspace['lead_staff_id'], '主舱主责服务人员为当前操作人');
    $assertSame('张三', $workspace['groom_name'], '问卷新郎姓名自动填充主舱');
    $assertSame('李四', $workspace['bride_name'], '问卷新娘姓名自动填充主舱');
    $assertTrue(count($workspace['taboo_alerts']) >= 1, '问卷避讳项自动吸取为红线警示');
    $assertSame('需要避讳的话题', (string)$workspace['taboo_alerts'][0]['title'], '避讳警示标题来自问卷题目');
    $assertSame('不能提离异', (string)$workspace['taboo_alerts'][0]['content'], '避讳警示内容来自问卷答案');
    $assertTrue((bool)$detail['role_context']['allowed'] === true, '本单服务人员可进入主舱');
    $assertSame('mc', (string)$detail['role_context']['default_role'], '无管家督导时默认主持视角');
    $assertTrue((bool)$detail['role_context']['is_lead'] === true, '初始化主舱的操作人成为主责');
    $assertTrue((bool)$detail['role_context']['can_switch_roles'] === true, '允许顶栏自由切换三视角');

    $expectRuntime(static function () use ($orderId, $staffOutsider): void {
        WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffOutsider, false);
    }, '非本单服务人员不可进入主舱');

    $expectRuntime(static function (): void {
        WeddingWorkspaceService::getCoupleProgramDetail('invalid-share-token', 0, 0);
    }, '非法分享令牌不可读取新人仪式流程');

    // 2.2B 订单列表：本人可见已建主舱订单，非本单服务人员不可见
    $orderList = WeddingWorkspaceService::listAccessibleOrders($staffOperator, false, ['keyword' => '测试新人']);
    $assertSame(1, $orderList['count'], '服务人员订单列表包含本人参与订单');
    $assertSame($orderId, (int)$orderList['lists'][0]['order_id'], '订单列表返回目标订单');
    $assertSame(1, (int)$orderList['lists'][0]['has_workspace'], '订单列表标记主舱已建立');
    $assertSame('draft', (string)$orderList['lists'][0]['ceremony_status'], '订单列表返回仪式状态');
    $outsiderList = WeddingWorkspaceService::listAccessibleOrders($staffOutsider, false, []);
    $assertSame(0, $outsiderList['count'], '非本单服务人员订单列表为空');

    // 2.2C 主舱信息保存：注音 / 头衔 / 增派队员与权限合并
    $meta = WeddingWorkspaceService::saveWorkspaceMeta($orderId, [
        'groom_pinyin' => 'zhang san',
        'vip_titles' => [['name' => '王总', 'title' => '证婚人', 'pinyin' => 'wang zong']],
        'extra_collaborators' => [['role' => 'butler', 'staff_id' => $staffOutsider, 'name' => '测试管家']],
    ], $staffOperator, false);
    $assertSame('zhang san', (string)$meta['workspace']['groom_pinyin'], '主舱注音保存成功');
    $assertSame(1, count($meta['workspace']['vip_titles']), '主舱头衔保存成功');
    $assertSame(1, count($meta['workspace']['extra_collaborators']), '主舱增派队员保存成功');
    $outsiderContext = WeddingWorkspaceAccessService::resolveRole($staffOutsider, $orderId);
    $assertTrue((bool)$outsiderContext['allowed'] === true, '增派队员获得主舱访问权限');
    $assertSame('butler', (string)$outsiderContext['default_role'], '增派队员按角色进入管家视角');
    $assertSame('extra', (string)$outsiderContext['crew_members'][1]['source'], '团队成员标记增派来源');

    // 2.2D 新人自助维护主舱信息：白名单更新 + 越权字段忽略
    $coupleMeta = WeddingWorkspaceService::coupleSaveMeta($shareToken, 0, 0, [
        'groom_pinyin' => 'zhang san gong',
        'bride_parents' => '李父李母',
        'vip_titles' => [['name' => '赵证婚', 'title' => '证婚人']],
        'taboo_alerts' => [['title' => '禁忌', 'content' => '不提旧事', 'highlight' => true]],
        'ceremony_status' => 'confirmed',
        'lead_staff_id' => $staffOutsider,
        'couple_share_token' => 'deadbeefdeadbeefdeadbeefdeadbeef',
        'extra_collaborators' => [['role' => 'butler', 'staff_id' => $staffOutsider]],
        'pad_console_code' => 'HACK9999',
    ]);
    $assertSame('zhang san gong', (string)$coupleMeta['workspace']['groom_pinyin'], '新人白名单：注音更新成功');
    $assertSame('李父李母', (string)$coupleMeta['workspace']['bride_parents'], '新人白名单：父母信息更新成功');
    $assertSame(1, count($coupleMeta['workspace']['vip_titles']), '新人白名单：头衔更新成功');
    $assertSame('不提旧事', (string)$coupleMeta['workspace']['taboo_alerts'][0]['content'], '新人白名单：避讳更新成功');
    $assertSame('draft', (string)$coupleMeta['workspace']['ceremony_status'], '越权 ceremony_status 被忽略');
    $assertSame($staffOperator, (int)$coupleMeta['workspace']['lead_staff_id'], '越权 lead_staff_id 被忽略');
    $assertSame($shareToken, (string)$coupleMeta['workspace']['couple_share_token'], '越权 couple_share_token 被忽略');
    $assertSame('', (string)$coupleMeta['workspace']['pad_console_code'], '越权 pad_console_code 被忽略');
    $assertSame(1, count($coupleMeta['workspace']['extra_collaborators']), '越权 extra_collaborators 被忽略');

    // 2.2E 备婚就绪度：空数据基线 + 写入数据后统计准确
    $assertSame(0, (int)$coupleMeta['readiness']['missing_address_count'], '就绪度：初始缺失地址为 0');
    $assertSame(0, (int)$coupleMeta['readiness']['unbound_critical_count'], '就绪度：初始未绑定贵重道具为 0');
    $assertSame(0, (int)$coupleMeta['readiness']['pending_material_count'], '就绪度：初始待备物资为 0');
    $assertSame(5, (int)$coupleMeta['readiness']['pending_speech_count'], '就绪度：初始待提报致辞为 5');
    $assertSame(true, $coupleMeta['readiness']['meta_ready'], '就绪度：基础信息完整');

    $workspaceId = (int)$workspace['id'];
    $nowReadiness = time();
    Db::name('order_day_timeline')->insert([
        'workspace_id' => $workspaceId,
        'module_key' => 'custom',
        'day_offset' => 0,
        'party_side' => 'both',
        'base_time' => '08:00',
        'delay_offset_min' => 0,
        'effective_time' => '08:00',
        'title' => '缺地址节点',
        'location_name' => '',
        'address' => '   ',
        'visible_roles_json' => json_encode(['butler'], JSON_UNESCAPED_UNICODE),
        'role_tips_json' => '',
        'contacts_json' => '',
        'is_done' => 0,
        'done_time' => 0,
        'sort' => 10,
        'create_time' => $nowReadiness,
        'update_time' => $nowReadiness,
    ]);
    Db::name('order_material_prop')->insert([
        'workspace_id' => $workspaceId,
        'category' => 'ceremony',
        'item_name' => '未绑定对戒',
        'quantity_text' => '1对',
        'source_party' => 'couple',
        'owner_side' => 'both',
        'bring_stage' => 'wedding_day',
        'timeline_node_id' => 0,
        'is_critical_prop' => 1,
        'prepare_status' => 'todo',
        'keeper_name' => '',
        'keeper_mobile' => '',
        'handover_status' => 'with_keeper',
        'received_by_staff_id' => 0,
        'received_at' => 0,
        'returned_to_name' => '',
        'returned_at' => 0,
        'remark' => '',
        'sort' => 10,
        'create_time' => $nowReadiness,
        'update_time' => $nowReadiness,
    ]);
    Db::name('order_material_prop')->insert([
        'workspace_id' => $workspaceId,
        'category' => 'ceremony',
        'item_name' => '已备手捧花',
        'quantity_text' => '1束',
        'source_party' => 'team',
        'owner_side' => 'bride',
        'bring_stage' => 'pre_hotel',
        'timeline_node_id' => 0,
        'is_critical_prop' => 0,
        'prepare_status' => 'ready',
        'keeper_name' => '团队',
        'keeper_mobile' => '',
        'handover_status' => 'with_keeper',
        'received_by_staff_id' => 0,
        'received_at' => 0,
        'returned_to_name' => '',
        'returned_at' => 0,
        'remark' => '',
        'sort' => 20,
        'create_time' => $nowReadiness,
        'update_time' => $nowReadiness,
    ]);
    Db::name('order_speech_submission')->insert([
        'workspace_id' => $workspaceId,
        'speech_role' => 'witness',
        'speaker_name' => '赵证婚',
        'content_text' => '证婚词草稿',
        'image_urls_json' => '',
        'updated_by_role' => 'couple',
        'create_time' => $nowReadiness,
        'update_time' => $nowReadiness,
    ]);

    $hubReadiness = WeddingWorkspaceService::getCoupleHubData($shareToken, 0, 0)['readiness'];
    $assertSame(1, (int)$hubReadiness['missing_address_count'], '就绪度：缺失地址统计准确');
    $assertSame(1, (int)$hubReadiness['unbound_critical_count'], '就绪度：未绑定贵重道具统计准确');
    $assertSame(1, (int)$hubReadiness['pending_material_count'], '就绪度：待备物资统计准确');
    $assertSame(4, (int)$hubReadiness['pending_speech_count'], '就绪度：待提报致辞统计准确');
    $assertSame(true, $hubReadiness['meta_ready'], '就绪度：基础信息完整标记准确');

    // 2.3 制备曲目 / 积木 / 整场母版
    $trackA = WeddingArsenalService::saveTrack([
        'title' => $marker . '_曲目A',
        'subtitle' => '测试曲目',
        'audio_url' => 'uploads/test/ws_track_a.mp3',
        'duration_sec' => 180,
        'default_cues' => [
            ['sec' => 0, 'label' => '前奏'],
            ['sec' => 40, 'label' => '入场'],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);

    $trackB = WeddingArsenalService::saveTrack([
        'title' => $marker . '_曲目B',
        'subtitle' => '备选曲目',
        'audio_url' => 'uploads/test/ws_track_b.mp3',
        'duration_sec' => 200,
        'default_cues' => [
            ['sec' => 5, 'label' => '备选前奏'],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);

    $block1 = WeddingArsenalService::saveBlockTpl([
        'act_code' => 'act1',
        'block_title' => $marker . '_开场',
        'action_prompt' => '请{groom_name}登场',
        'mc_design_tpl' => '欢迎{groom_name}与{bride_name}',
        'default_track_id' => (int)$trackA['id'],
        'candidate_track_ids' => [(int)$trackA['id'], (int)$trackB['id']],
        'director_cue' => [
            'standby_tip' => '新人就位',
            'light_tip' => '追光锁定',
            'mic_tip' => '开麦',
            'prop_tags' => ['手捧花'],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);

    $block2 = WeddingArsenalService::saveBlockTpl([
        'act_code' => 'act1',
        'block_title' => $marker . '_誓言',
        'action_prompt' => '交换誓言',
        'mc_design_tpl' => '{groom_name}与{bride_name}交换誓言',
        'default_track_id' => (int)$trackA['id'],
        'candidate_track_ids' => [(int)$trackA['id'], (int)$trackB['id']],
        'director_cue' => [
            'standby_tip' => '戒指上台',
            'light_tip' => '暖光',
            'mic_tip' => '双麦',
            'prop_tags' => ['戒指'],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);

    $flow = WeddingArsenalService::saveFlowTpl([
        'tpl_name' => $marker . '_整场母版',
        'style_tag' => '测试风格',
        'acts_schema' => [
            [
                'act_code' => 'act1',
                'act_title' => '第一幕 测试',
                'block_titles' => [(string)$block1['block_title'], (string)$block2['block_title']],
            ],
        ],
        'status' => 1,
    ], 'staff', $staffOperator);

    // 2.4 60 秒装配：变量渲染 + 一曲贯通连续 scene_no
    $applied = WeddingWorkspaceService::applyFlowTemplate($orderId, (int)$flow['id'], $staffOperator, false);
    $program = $applied['program'];
    $assertSame(1, (int)$program['version_no'], '首次套用母版生成 v1');
    $assertSame(1, (int)$program['summary']['act_count'], '摘要幕次数量为 1');
    $assertSame(2, (int)$program['summary']['scene_count'], '摘要场景数量为 2');
    $assertSame(1, (int)$program['summary']['track_count'], '一曲贯通时曲目数量为 1');
    $assertSame(1, count($program['acts']), '装配结果包含 1 个幕次');
    $assertSame(1, count($program['acts'][0]['audio_blocks']), '同曲目环节合并为 1 个音频块');
    $assertSame([1, 2], array_column($program['acts'][0]['audio_blocks'][0]['scenes'], 'scene_no'), 'scene_no 从 1 连续编排');
    $assertSame('欢迎张三与李四', $program['acts'][0]['audio_blocks'][0]['scenes'][0]['mc_design'], '主持人设计文案变量渲染');
    $assertSame('张三与李四交换誓言', $program['acts'][0]['audio_blocks'][0]['scenes'][1]['mc_design'], '第二个场景变量渲染');
    $assertSame(2, count($program['acts'][0]['audio_blocks'][0]['candidate_tracks']), '备选曲快照包含 2 首完整曲目');
    $assertSame('pending', $program['acts'][0]['audio_blocks'][0]['scenes'][0]['confirm_status'], '装配后场景待确认');
    $assertSame((int)$trackA['id'], (int)$program['acts'][0]['audio_blocks'][0]['track_id'], '音频块默认绑定母版曲目 A');

    // 2.5 发布后新人通过分享令牌读取
    $published = WeddingWorkspaceService::publishProgram($orderId, $staffOperator, false);
    $assertSame('published', $published['workspace']['ceremony_status'], '发布后主舱状态为已发布待确认');
    $assertTrue(
        str_contains($published['share_path'], 'token=' . $shareToken),
        '发布返回带分享令牌的听觉彩排路径'
    );

    $coupleDetail = WeddingWorkspaceService::getCoupleProgramDetail($shareToken, 0, 0);
    $assertSame(1, (int)$coupleDetail['program']['version_no'], '新人通过分享令牌读取到 v1 流程');
    $assertSame(2, (int)$coupleDetail['program']['summary']['scene_count'], '新人读取到完整幕次与场景');

    $hub = WeddingWorkspaceService::getCoupleHubData($shareToken, 0, 0);
    $assertSame(4, count($hub['share_paths']), '新人协同首页返回 4 类亲友卡片分享路径');
    $assertTrue(
        strpos((string)$hub['share_paths']['parents']['path'], '/packages/pkg-wedding/pages/kin-role-card/kin-role-card?token=') === 0,
        '亲友卡片分享路径指向真实页面 kin-role-card'
    );
    $assertSame(1, (int)$hub['rehearsal']['latest_version_no'], '协同首页返回最新流程版本号');
    $assertSame('published', (string)$hub['rehearsal']['ceremony_status'], '协同首页返回仪式发布状态');

    // 2.6 换歌白名单：非法 ID 拒绝，合法候选切换并标记 swapped
    $expectRuntime(static function () use ($shareToken): void {
        WeddingWorkspaceService::coupleSwapTrack($shareToken, 0, 0, 0, 0, 99999999, 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    }, '非备选清单内的曲目 ID 被拒绝');

    $swapped = WeddingWorkspaceService::coupleSwapTrack($shareToken, 0, 0, 0, 0, (int)$trackB['id'], 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    $expectRuntime(static fn () => WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 2, 'comment', '旧内容', 1, $program['content_hash']), '同版本换歌前的内容指纹失效');
    $swappedBlock = $swapped['program']['acts'][0]['audio_blocks'][0];
    $assertSame((int)$trackB['id'], (int)$swappedBlock['track_id'], '合法候选曲切换成功');
    $assertSame((string)$trackB['title'], (string)$swappedBlock['track_title'], '切换后曲目名称同步');
    $assertSame(5, (int)$swappedBlock['start_sec'], '切换后首 Cue 同步为 start_sec');
    $assertSame('swapped', (string)$swappedBlock['scenes'][0]['confirm_status'], '换曲后场景标记 swapped');
    $assertSame('swapped', (string)$swappedBlock['scenes'][1]['confirm_status'], '换曲后整块场景均标记 swapped');

    // 2.7 场景反馈：恢复待定，用于验证签署时 pending -> locked
    $feedback = WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 2, 'pending', '第二幕再想想', 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    $feedbackScenes = $feedback['program']['acts'][0]['audio_blocks'][0]['scenes'];
    $assertSame('pending', (string)$feedbackScenes[1]['confirm_status'], '场景反馈可回置待定');
    $assertSame('第二幕再想想', (string)$feedbackScenes[1]['couple_comment'], '场景反馈写入新人批注');

    // 2.7b 一键全满意：保留 comment，将非 comment 场景置为 locked
    WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 2, 'comment', '这里想微调', 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    $batch = WeddingWorkspaceService::coupleBatchConfirmScenes($shareToken, 0, 0, 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    $assertSame(1, (int)$batch['updated_count'], '一键全满意仅更新非批注且未满意场景');
    $batchScenes = $batch['program']['acts'][0]['audio_blocks'][0]['scenes'];
    $assertSame('locked', (string)$batchScenes[0]['confirm_status'], 'swapped 场景一键置为 locked');
    $assertSame('comment', (string)$batchScenes[1]['confirm_status'], '批注场景保持 comment 不被覆盖');
    // 恢复现场状态以继续验证 2.8 原有签署断言
    WeddingWorkspaceService::coupleSwapTrack($shareToken, 0, 0, 0, 0, (int)$trackB['id'], 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 2, 'pending', '第二幕再想想', 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);

    // 2.8 签署锁定终版
    $expectRuntime(static function () use ($shareToken): void {
        WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 1, 'done', '非法状态', 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    }, '非法确认状态被拒绝');

    $confirmed = WeddingWorkspaceService::coupleConfirmFinal($shareToken, 0, 0, '张三', 1);
    $assertSame(1, (int)$confirmed['program']['is_locked_snapshot'], '签署后流程版本锁定为快照');
    $assertSame('confirmed', (string)$confirmed['workspace']['ceremony_status'], '签署后主舱状态为新人已确认');
    $assertSame(1, (int)$confirmed['workspace']['confirmed_version'], '主舱记录确认版本号');
    $assertSame('张三', (string)$confirmed['workspace']['confirmed_by_name'], '主舱记录确认人姓名');
    $assertSame('locked', (string)$confirmed['program']['acts'][0]['audio_blocks'][0]['scenes'][1]['confirm_status'], 'pending 场景签署后置为 locked');
    $assertSame('swapped', (string)$confirmed['program']['acts'][0]['audio_blocks'][0]['scenes'][0]['confirm_status'], '已换歌场景签署后保持 swapped');

    $expectRuntime(static function () use ($shareToken, $trackB): void {
        WeddingWorkspaceService::coupleSwapTrack($shareToken, 0, 0, 0, 0, (int)$trackB['id'], 1, WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash']);
    }, '锁定快照后不可再换歌');

    // 2.8 锁定后保存草稿：自动派生 v2，不破坏 v1 锁定快照
    $newActs = $confirmed['program']['acts'];
    $draft = WeddingWorkspaceService::saveProgramDraft($orderId, [
        'title' => '二次编排',
        'acts' => $newActs,
    ], $staffOperator, false);

    $assertSame(2, (int)$draft['program']['version_no'], '锁定后保存草稿自动派生 v2');
    $assertSame(2, count($draft['program_versions']), '版本列表包含 v1 与 v2');
    $assertSame('draft', (string)$draft['workspace']['ceremony_status'], '派生 v2 草稿后主舱回到草稿编辑态');
    $assertSame(1, (int)$draft['workspace']['confirmed_version'], '派生 v2 草稿后 confirmed_version 仍为 1（已定稿版本不被草稿污染）');
    $assertSame(1, (int)$draft['workspace']['live_version'], '派生 v2 草稿后 live_version 仍为 1（现场执行版本不被草稿污染）');

    $assertSame('confirmed', WeddingWorkspaceService::getCoupleHubData($shareToken)['rehearsal']['ceremony_status'], '新草稿不改变新人已签状态');
    $assertSame('confirmed', WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['workspace']['ceremony_status'], '彩排页仍显示已签版本');
    WeddingWorkspaceService::publishProgram($orderId, $staffOperator, false);
    $v2 = WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program'];
    $expectRuntime(static fn () => WeddingWorkspaceService::coupleSceneFeedback($shareToken, 0, 0, 2, 'comment', '过期批注', 1, $v2['content_hash']), '旧版本不能写同号场景');
    $expectRuntime(static fn () => WeddingWorkspaceService::coupleBatchConfirmScenes($shareToken, 0, 0, 1, $v2['content_hash']), '旧版本不能批量确认');
    $assertSame($v2['content_hash'], WeddingWorkspaceService::getCoupleProgramDetail($shareToken)['program']['content_hash'], '拒绝后内容未变');
    $v1Row = OrderCeremonyProgram::where('workspace_id', (int)$draft['workspace']['id'])
        ->where('version_no', 1)
        ->find();
    $assertTrue($v1Row !== null, 'v1 版本仍然存在');
    $assertSame(1, (int)$v1Row->is_locked_snapshot, 'v1 仍保持锁定快照');
    $v1Formatted = OrderCeremonyProgram::formatRow($v1Row->toArray());
    $assertSame((int)$trackB['id'], (int)$v1Formatted['acts'][0]['audio_blocks'][0]['track_id'], 'v1 锁定快照内容未被 v2 覆盖');
} finally {
    if ($orderId > 0) {
        $workspaceIds = Db::name('order_wedding_workspace')->where('order_id', $orderId)->column('id');
        if (!empty($workspaceIds)) {
            Db::name('order_ceremony_program')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_day_timeline')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_material_prop')->whereIn('workspace_id', $workspaceIds)->delete();
            Db::name('order_speech_submission')->whereIn('workspace_id', $workspaceIds)->delete();
        }
        Db::name('order_wedding_workspace')->where('order_id', $orderId)->delete();
        Db::name('couple_questionnaire_answer')->where('order_id', $orderId)->delete();
        Db::name('couple_questionnaire_task')->where('order_id', $orderId)->delete();
        Db::name('order_item')->where('order_id', $orderId)->delete();
        Db::name('order')->where('id', $orderId)->delete();
    }
    foreach (['staff_music_track', 'staff_ceremony_block_tpl', 'staff_ceremony_flow_tpl'] as $table) {
        Db::name($table)->where('staff_id', $staffOperator)->delete();
    }
    $testDb->teardown();
}

echo "OK: {$assertions} assertions passed\n";
