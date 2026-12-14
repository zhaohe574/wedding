<?php
declare(strict_types=1);

/**
 * 婚礼当日现场执行实时联动服务测试。
 *
 * 覆盖：8 位数字 + 大小写字母场控口令生成 / 读取 / 过期拒绝 / 大小写严格区分、现场环节游标推进与下一环预警、
 * 贵重道具点收 -> 归还 -> 重置留痕、订单完成自动生成声音纪念卡草稿、
 * 公开纪念卡章节配乐与铁三角名片（不含避讳 / 督导指令 / 价格）、
 * 高光仪式组合反存个人母版并还原变量占位符。
 *
 * 运行前需设置独立本机测试数据库端口（非 3306），例如：
 *   WEDDING_TEST_MYSQL_PORT=13306 php server/tests/unit/WeddingLiveExecutionServiceTest.php
 *
 * 直接执行：
 *   php server/tests/unit/WeddingLiveExecutionServiceTest.php
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'TestDbBootstrap.php';
$testDb = WeddingTestDbBootstrap::boot('live');

use app\common\cache\WeddingPadCodeSafeCache;
use app\common\model\order\Order;
use app\common\model\order\OrderItem;
use app\common\model\wedding\OrderCeremonyProgram;
use app\common\model\wedding\OrderWeddingWorkspace;
use app\common\service\WeddingArsenalService;
use app\common\service\WeddingLiveExecutionService;
use app\common\service\WeddingTimelineService;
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

/** @var callable(callable, string, string): void */
$expectRuntimeMessage = static function (callable $handler, string $needle, string $label) use (&$assertions): void {
    $assertions++;
    try {
        $handler();
    } catch (RuntimeException $error) {
        if (strpos($error->getMessage(), $needle) === false) {
            throw new RuntimeException(sprintf(
                "[FAIL] %s\n  期望报错包含: %s\n  实际报错:     %s",
                $label,
                $needle,
                $error->getMessage()
            ));
        }
        return;
    }
    throw new RuntimeException('[FAIL] 期望抛出 RuntimeException：' . $label);
};

[$staffOperator, $testUserId] = WeddingTestDbBootstrap::uniqueRandomIds(2);
$marker = WeddingTestDbBootstrap::randomMarker('LIVE');
$orderId = 0;
$workspaceId = 0;
$shareToken = '';
$dayPlanTplId = 0;
$ipA = '198.51.100.11';
$ipB = '198.51.100.22';

try {
    $now = time();
    $orderId = (int)Db::name('order')->insertGetId([
        'order_sn' => 'LV' . date('YmdHis') . str_pad((string)mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
        'user_id' => $testUserId,
        'order_type' => Order::TYPE_NORMAL,
        'order_status' => Order::STATUS_PENDING_SERVICE,
        'pay_status' => Order::PAY_STATUS_PAID,
        'service_date' => '2026-12-25',
        'service_address' => '星海宴会厅',
        'contact_name' => '联动测试新人',
        'contact_mobile' => '13800000003',
        'source' => Order::SOURCE_ADMIN,
        'create_time' => $now,
        'update_time' => $now,
    ]);

    Db::name('order_item')->insert([
        'order_id' => $orderId,
        'staff_id' => $staffOperator,
        'package_id' => 0,
        'schedule_id' => 0,
        'service_date' => '2026-12-25',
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

    // ---- 1. 主舱与现场数据 ----
    $detail = WeddingWorkspaceService::getOrInitWorkspace($orderId, $staffOperator, false);
    $workspaceId = (int)$detail['workspace']['id'];
    $shareToken = (string)$detail['workspace']['couple_share_token'];

    WeddingWorkspaceService::saveWorkspaceMeta($orderId, [
        'groom_name' => '王五',
        'bride_name' => '赵六',
        'groom_parents' => '王建国',
        'bride_parents' => '李秀兰',
        'taboo_alerts' => [['title' => '家庭情况', 'content' => '不能提离异', 'highlight' => true]],
    ], $staffOperator, false);

    $dayPlanTpl = WeddingArsenalService::saveDayPlanTpl([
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
    $dayPlanTplId = (int)$dayPlanTpl['id'];

    $applied = WeddingTimelineService::applyDayPlanTemplates(
        $orderId,
        [$dayPlanTplId],
        $staffOperator,
        false
    );
    $assertSame(2, count($applied['materials']['lists']), '物资包写入 2 项');

    WeddingWorkspaceService::saveProgramDraft($orderId, [
        'title' => $marker . '_仪式流程',
        'acts' => [
            [
                'act_code' => 'act1',
                'act_title' => '第一幕 王五与赵六的誓言',
                'audio_blocks' => [
                    [
                        'block_title' => '誓言铺底',
                        'track_id' => 0,
                        'track_title' => '誓言之歌',
                        'audio_url' => 'uploads/test/live_track_a.mp3',
                        'start_sec' => 0,
                        'scenes' => [
                            [
                                'title' => '王五登场',
                                'action_prompt' => '王五从侧翼稳步上台',
                                'cue_sec' => 12,
                                'cue_button_label' => '推门入场',
                                'mood_image_url' => 'uploads/test/live_mood_a.jpg',
                                'mc_design' => '欢迎王五来到舞台中央',
                                'director_cue' => [
                                    'standby_tip' => '灯光就位，3 秒后推门',
                                    'light_tip' => '追光锁定新郎',
                                    'mic_tip' => '手持麦 2 号开启',
                                    'prop_tags' => ['戒指'],
                                ],
                            ],
                            [
                                'title' => '赵六登场',
                                'action_prompt' => '赵六由父亲陪伴入场',
                                'cue_sec' => 40,
                                'cue_button_label' => '交接区就位',
                                'mood_image_url' => 'uploads/test/live_mood_b.jpg',
                                'mc_design' => '把目光交给赵六',
                                'director_cue' => [
                                    'standby_tip' => '交接区清场',
                                    'light_tip' => '双追光汇合',
                                    'mic_tip' => '领夹麦在线',
                                    'prop_tags' => ['头纱'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'block_title' => '信物环节',
                        'track_id' => 0,
                        'track_title' => '誓言之歌',
                        'audio_url' => 'uploads/test/live_track_a.mp3',
                        'start_sec' => 60,
                        'scenes' => [
                            [
                                'title' => '王建国与李秀兰上台',
                                'action_prompt' => '双方父母上台',
                                'cue_sec' => 80,
                                'cue_button_label' => '父母上台',
                                'mood_image_url' => 'uploads/test/live_mood_a.jpg',
                                'mc_design' => '有请王建国与李秀兰',
                                'director_cue' => [
                                    'standby_tip' => '礼仪小姐引导上台',
                                    'light_tip' => '面光升至 100%',
                                    'mic_tip' => '主持人手持麦切主输出',
                                    'prop_tags' => ['交杯酒杯'],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ], $staffOperator, false);

    WeddingWorkspaceService::publishProgram($orderId, $staffOperator, false);
    WeddingWorkspaceService::coupleConfirmFinal($shareToken, 0, 0, '测试新人', 1);

    // ---- 2. 8 位场控口令 ----
    $pad = WeddingLiveExecutionService::generatePadCode($orderId, $staffOperator, false, 0);
    $padCode = (string)$pad['pad_console_code'];
    $assertSame(1, preg_match('/^[A-Za-z0-9]{8}$/', $padCode), '场控口令为 8 位数字 + 大小写字母');
    $assertSame(1, preg_match('/[0-9]/', $padCode), '场控口令至少包含 1 位数字');
    $assertSame(1, preg_match('/[A-Z]/', $padCode), '场控口令至少包含 1 位大写字母');
    $assertSame(1, preg_match('/[a-z]/', $padCode), '场控口令至少包含 1 位小写字母');
    $assertTrue((int)$pad['pad_console_expire_at'] > time() + 3000, '口令有效期下限夹紧为 1 小时');
    $assertTrue((int)$pad['pad_console_expire_at'] <= time() + 3600, '口令有效期不超过 1 小时');
    $assertSame('/pc/wedding-soundpad?code=' . $padCode, (string)$pad['web_path'], '场控 Web 音控台路径');

    $padSnapshot = WeddingLiveExecutionService::getCockpitSnapshotByPadCode($padCode);
    $assertSame('director', (string)$padSnapshot['role_context']['default_role'], '场控码默认督导视角');
    $assertSame(true, $padSnapshot['role_context']['can_switch_roles'], '场控码允许切换三视角');
    $assertSame($padCode, (string)$padSnapshot['pad_console']['code'], '快照回显当前场控码');
    $assertSame(true, $padSnapshot['pad_console']['is_active'], '有效期内场控码标记可用');
    $assertSame(3, count($padSnapshot['scenes_flat']), '扁平场景覆盖全部 3 个环节');
    $assertSame([1, 2, 3], array_column($padSnapshot['scenes_flat'], 'scene_no'), '扁平场景按 scene_no 升序');
    $assertSame('王五登场', (string)$padSnapshot['scenes_flat'][0]['title'], '扁平场景携带场景标题');
    $assertSame('act1', (string)$padSnapshot['scenes_flat'][0]['act_code'], '扁平场景携带幕次编码');
    $assertSame(1, count($padSnapshot['offline_audio_manifest']), '离线音频清单按 audio_url 去重');
    $assertSame('誓言之歌', (string)$padSnapshot['offline_audio_manifest'][0]['track_title'], '离线音频清单含曲目标题');
    $assertSame('星海宴会厅', (string)$padSnapshot['order']['service_address'], '快照携带酒店地址');
    $assertTrue(!array_key_exists('price', $padSnapshot['order']), '场控快照不暴露订单价格');
    $assertTrue(count($padSnapshot['timeline']) === 0, '未装配时间轴时为空列表');
    $assertSame(2, count($padSnapshot['materials']['lists']), '快照携带物资清单');
    $assertSame(5, count($padSnapshot['speeches']['submissions']), '快照携带 5 个致辞槽位');

    Db::name('order_wedding_workspace')->where('id', $workspaceId)->update([
        'pad_console_expire_at' => time() - 10,
    ]);
    $expectRuntime(static function () use ($padCode): void {
        WeddingLiveExecutionService::getCockpitSnapshotByPadCode($padCode);
    }, '过期场控码被拒绝');

    // 重新生成口令供后续场控包装方法使用
    $pad = WeddingLiveExecutionService::generatePadCode($orderId, $staffOperator, false, 24);
    $padCode = (string)$pad['pad_console_code'];

    // ---- 2.1 8 位场控口令防爆破 ----
    $wrongCodes = [];
    for ($i = 1; $i <= 4; $i++) {
        // 保留前 7 位，末位替换为不同的数字，构造合法格式但错误的口令
        $tail = (string)(((int)substr($padCode, -1) + $i) % 10);
        $wrongCodes[] = substr($padCode, 0, 7) . $tail;
    }
    $badInputs = ['ABCDEFGH', $wrongCodes[0], $wrongCodes[1], $wrongCodes[2]];
    foreach ($badInputs as $index => $badInput) {
        $attempt = $index + 1;
        $remaining = 4 - $index;
        $expectRuntimeMessage(static function () use ($badInput, $ipA): void {
            WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($badInput, $ipA);
        }, "还可尝试 {$remaining} 次", "IP A 第 {$attempt} 次输错提示剩余 {$remaining} 次");
    }

    $expectRuntimeMessage(static function () use ($wrongCodes, $ipA): void {
        WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($wrongCodes[3], $ipA);
    }, '已临时锁定', 'IP A 第 5 次输错触发临时锁定');
    $assertSame(false, (new WeddingPadCodeSafeCache($ipA))->isSafe(), 'IP A 锁定状态生效');
    $assertTrue((new WeddingPadCodeSafeCache($ipA))->getRemainingLockSeconds() > 0, 'IP A 锁定倒计时大于 0');

    // 锁定状态下完全正确的 8 位场控口令同样被拒绝，防爆破无绕过
    $expectRuntimeMessage(static function () use ($padCode, $ipA): void {
        WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode, $ipA);
    }, '已临时锁定', '锁定状态下正确场控码仍被拒绝');

    // 另一 IP 不受影响，校验成功后错误计数清零
    $expectRuntimeMessage(static function () use ($wrongCodes, $ipB): void {
        WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($wrongCodes[0], $ipB);
    }, '还可尝试 4 次', 'IP B 首次输错提示剩余 4 次');
    $workspaceByIpB = WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($padCode, $ipB);
    $assertSame($workspaceId, (int)$workspaceByIpB->id, 'IP B 正确场控码通过并命中主舱');
    $assertSame(5, (new WeddingPadCodeSafeCache($ipB))->getRemainingAttempts(), '校验成功后错误计数清零');
    $expectRuntimeMessage(static function () use ($wrongCodes, $ipB): void {
        WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($wrongCodes[1], $ipB);
    }, '还可尝试 4 次', '清零后再次输错重新从 4 次开始');

    // ---- 2.2 大小写严格区分（MySQL utf8mb4_general_ci 大小写不敏感，须由 PHP 常量时间比对兜底） ----
    $caseFlipped = strtolower($padCode);
    $assertTrue($caseFlipped !== $padCode, '大小写翻转后的口令与原口令不同');
    $expectRuntimeMessage(static function () use ($caseFlipped, $ipB): void {
        WeddingWorkspaceAccessService::resolveWorkspaceByPadCode($caseFlipped, $ipB);
    }, '还可尝试 3 次', '仅大小写不一致的场控口令被拒绝并计入错误次数');
    $assertSame(3, (new WeddingPadCodeSafeCache($ipB))->getRemainingAttempts(), '大小写不一致计入错误次数');

    // ---- 3. 现场环节游标推进 ----
    $state = WeddingLiveExecutionService::getLiveStateByStaff($orderId, $staffOperator);
    $assertSame(1, $state['execution_version'], '员工心跳携带执行版本');
    $expectRuntime(static fn () => WeddingLiveExecutionService::advanceLiveSceneByPadCode($padCode, 2, 99), '错误执行版本不得推进');
    $firstAdvance = WeddingLiveExecutionService::advanceLiveScene($workspaceId, 1, 1);
    $assertSame(1, (int)$firstAdvance['current_live_scene_no'], '游标推进到第 1 环');
    $assertSame('王五登场', (string)$firstAdvance['current_scene']['title'], '回显当前环节');
    $assertSame('赵六登场', (string)$firstAdvance['next_scene']['title'], '回显下一环节');
    $assertSame('交接区清场', (string)$firstAdvance['next_scene']['director_cue']['standby_tip'], '下一环节携带督导催场预警');
    $assertSame(1, (int)OrderCeremonyProgram::where('workspace_id', $workspaceId)->value('current_live_scene_no'), '游标持久化到最新仪式流程');

    $padAdvance = WeddingLiveExecutionService::advanceLiveSceneByPadCode($padCode, 2, 1);
    $assertSame(2, (int)$padAdvance['current_live_scene_no'], '场控码推进游标');
    $assertSame('王建国与李秀兰上台', (string)$padAdvance['next_scene']['title'], '场控码回显下一环');
    $assertSame(2, (int)OrderCeremonyProgram::where('workspace_id', $workspaceId)->value('current_live_scene_no'), '场控推进同步持久化');

    $staffAdvance = WeddingLiveExecutionService::advanceLiveSceneByStaff($orderId, 3, $staffOperator, 1, false);
    $assertSame(3, (int)$staffAdvance['current_live_scene_no'], '服务人员推进到最后一环');
    $assertSame(null, $staffAdvance['next_scene'], '最后一环无下一环节');

    // ---- 4. 贵重道具点收 / 归还 / 重置 ----
    $ringId = 0;
    foreach ($applied['materials']['lists'] as $material) {
        if ((string)$material['item_name'] === '真假对戒') {
            $ringId = (int)$material['id'];
            break;
        }
    }
    $assertTrue($ringId > 0, '定位贵重道具真假对戒');

    $received = WeddingLiveExecutionService::updatePropHandoverByStaff(
        $orderId,
        $ringId,
        'receive',
        $staffOperator,
        '',
        false
    );
    $assertSame('director_received', (string)$received['item']['handover_status'], '点收后状态为督导已接收');
    $assertSame($staffOperator, (int)$received['item']['received_by_staff_id'], '记录点收服务人员');
    $assertTrue((int)$received['item']['received_at'] > 0, '记录点收时间');
    $assertSame(1, (int)$received['materials']['summary']['director_received_count'], '物资汇总统计已点收数量');

    $expectRuntime(static function () use ($orderId, $ringId, $staffOperator): void {
        WeddingLiveExecutionService::updatePropHandoverByStaff(
            $orderId,
            $ringId,
            'return',
            $staffOperator,
            '',
            false
        );
    }, '归还未填写签收人被拒绝');

    $returned = WeddingLiveExecutionService::updatePropHandoverByStaff(
        $orderId,
        $ringId,
        'return',
        $staffOperator,
        '张叔叔',
        false
    );
    $assertSame('returned', (string)$returned['item']['handover_status'], '归还后状态为已归还');
    $assertSame('张叔叔', (string)$returned['item']['returned_to_name'], '记录归还签收人');
    $assertTrue((int)$returned['item']['returned_at'] > 0, '记录归还时间');
    $assertSame(1, (int)$returned['materials']['summary']['returned_count'], '物资汇总统计已归还数量');

    $reset = WeddingLiveExecutionService::updatePropHandoverByStaff(
        $orderId,
        $ringId,
        'reset',
        $staffOperator,
        '',
        false
    );
    $assertSame('with_keeper', (string)$reset['item']['handover_status'], '重置回保管人持有');
    $assertSame(0, (int)$reset['item']['received_by_staff_id'], '重置清空点收人');
    $assertSame(0, (int)$reset['item']['received_at'], '重置清空点收时间');
    $assertSame('', (string)$reset['item']['returned_to_name'], '重置清空签收人');
    $assertSame(0, (int)$reset['item']['returned_at'], '重置清空归还时间');

    $padReceived = WeddingLiveExecutionService::updatePropHandoverByPadCode($padCode, $ringId, 'receive');
    $assertSame('director_received', (string)$padReceived['item']['handover_status'], '场控码可点收贵重道具');
    $assertSame(0, (int)$padReceived['item']['received_by_staff_id'], '场控码点收不绑定服务人员');

    $expectRuntime(static function () use ($workspaceId, $ringId): void {
        WeddingLiveExecutionService::updatePropHandover($workspaceId, $ringId, 'unknown', 0);
    }, '非法道具交接动作被拒绝');

    // ---- 5. 订单完成 -> 声音纪念卡 ----
    WeddingLiveExecutionService::onOrderCompleted($orderId);
    $memorialRow = OrderWeddingWorkspace::where('id', $workspaceId)->find();
    $assertSame('draft', (string)$memorialRow->memorial_status, '订单完成自动置为待发草稿（决策 A3）');

    $expectRuntime(static function () use ($shareToken): void {
        WeddingLiveExecutionService::getMemorialCardPublic($shareToken, 0, 0);
    }, '草稿状态公开访客不可见纪念卡');

    $photos = WeddingLiveExecutionService::saveMemorialPhotos(
        $orderId,
        ['', 'uploads/test/live_photo_1.jpg', 'uploads/test/live_photo_2.jpg'],
        $staffOperator,
        false
    );
    $assertSame(2, count($photos['workspace']['memorial_photos']), '空串被过滤后保存 2 张现场照');
    $assertSame('draft', (string)$photos['workspace']['memorial_status'], '待发草稿状态保持');

    $published = WeddingLiveExecutionService::publishMemorialCard($orderId, $staffOperator, false);
    $assertSame('published', (string)$published['workspace']['memorial_status'], '点亮后纪念卡为已发布');
    $assertTrue((int)$published['workspace']['memorial_published_at'] > 0, '记录点亮发布时间');
    $assertSame(
        '/packages/pkg-wedding/pages/memorial-card/memorial-card?token=' . $shareToken,
        (string)$published['share_path'],
        '发布返回带令牌的纪念卡路径'
    );

    $card = WeddingLiveExecutionService::getMemorialCardPublic($shareToken, 0, 0);
    $assertSame('published', (string)$card['status'], '公开纪念卡返回发布状态');
    $assertSame('王五 & 赵六', (string)$card['couple_names'], '纪念卡新人合称');
    $assertSame('2026-12-25', (string)$card['service_date'], '纪念卡婚期');
    $assertSame('星海宴会厅', (string)$card['venue_name'], '纪念卡场地');
    $assertSame(2, count($card['photos']), '纪念卡使用现场美照');
    $assertTrue(strpos((string)$card['photos'][0], 'live_photo_1.jpg') !== false, '现场美照地址归一化');
    $assertSame(1, count($card['chapters']), '声音章节按幕次生成');
    $assertSame('act1', (string)$card['chapters'][0]['act_code'], '章节携带幕次编码');
    $assertSame(2, count($card['chapters'][0]['tracks']), '章节包含 2 个音频块');
    $assertSame('誓言之歌', (string)$card['chapters'][0]['tracks'][0]['track_title'], '章节包含曲目名称');
    $assertTrue(
        strpos((string)$card['chapters'][0]['tracks'][0]['audio_url'], 'live_track_a.mp3') !== false,
        '章节包含可播放音频地址'
    );
    $assertSame(2, count($card['chapters'][0]['tracks'][0]['scenes']), '首个音频块含 2 个场景');
    $assertSame('推门入场', (string)$card['chapters'][0]['tracks'][0]['scenes'][0]['cue_button_label'], '场景保留 Cue 按钮文案');
    $assertSame(1, count($card['crew_cards']), '铁三角名片随纪念卡输出');
    $assertSame($staffOperator, (int)$card['crew_cards'][0]['staff_id'], '铁三角名片服务人员 ID');
    $assertSame('测试主持人', (string)$card['crew_cards'][0]['name'], '铁三角名片姓名');
    $assertSame('主持人', (string)$card['crew_cards'][0]['role_label'], '铁三角名片角色名称');
    $assertSame(
        '/packages/pkg-catalog/pages/staff-detail/staff-detail?id=' . $staffOperator,
        (string)$card['crew_cards'][0]['profile_path'],
        '铁三角名片主页路径'
    );
    $cardJson = (string)json_encode($card, JSON_UNESCAPED_UNICODE);
    $assertTrue(strpos($cardJson, 'taboo_alerts') === false, '纪念卡不含避讳红线');
    $assertTrue(strpos($cardJson, '不能提离异') === false, '纪念卡不含避讳内容');
    $assertTrue(strpos($cardJson, 'director_cue') === false, '纪念卡不含督导指令');
    $assertTrue(strpos($cardJson, 'standby_tip') === false, '纪念卡不含督导催场文案');
    $assertTrue(strpos($cardJson, 'mc_design') === false, '纪念卡不含主持词脚本');
    $assertTrue(strpos($cardJson, 'price') === false, '纪念卡不含订单价格');

    // 无现场美照时自动以情绪图去重兜底
    $cleared = WeddingLiveExecutionService::saveMemorialPhotos($orderId, [], $staffOperator, false);
    $assertSame(0, count($cleared['workspace']['memorial_photos']), '清空现场美照');
    $fallbackCard = WeddingLiveExecutionService::getMemorialCardPublic($shareToken, 0, 0);
    $assertSame(2, count($fallbackCard['photos']), '无美照时情绪图去重兜底 2 张');
    $assertTrue(strpos((string)$fallbackCard['photos'][0], 'live_mood_a.jpg') !== false, '兜底照片取首个场景情绪图');

    // ---- 6. 高光仪式组合反存个人母版 ----
    $saved = WeddingLiveExecutionService::saveProgramAsPersonalTemplate(
        $orderId,
        $marker . '_个人母版',
        '暗场浪漫',
        $staffOperator,
        false
    );
    $template = $saved['template'];
    $assertSame('staff', (string)$template['owner_type'], '服务人员反存为个人母版');
    $assertSame($staffOperator, (int)$template['staff_id'], '个人母版归属当前服务人员');
    $assertSame('暗场浪漫', (string)$template['style_tag'], '个人母版风格标签');
    $assertSame(1, count($template['acts_schema']), '个人母版包含 1 幕');
    $assertSame('第一幕 {groom_name}与{bride_name}的誓言', (string)$template['acts_schema'][0]['act_title'], '幕次标题还原新人变量');
    $assertSame(
        ['{groom_name}登场', '{bride_name}登场', '{groom_parents}与{bride_parents}上台'],
        $template['acts_schema'][0]['block_titles'],
        '环节标题还原新人 / 父母变量'
    );
    $schemaJson = (string)json_encode($template['acts_schema'], JSON_UNESCAPED_UNICODE);
    $assertTrue(strpos($schemaJson, '{groom_name}') !== false, '母版包含 {groom_name} 占位符');
    $assertTrue(strpos($schemaJson, '{bride_name}') !== false, '母版包含 {bride_name} 占位符');
    $assertTrue(strpos($schemaJson, '王五') === false, '母版不再包含具体新郎姓名');
    $assertTrue(strpos($schemaJson, '赵六') === false, '母版不再包含具体新娘姓名');
    $assertTrue(strpos($schemaJson, '王建国') === false, '母版不再包含男方父母姓名');

    $expectRuntime(static function () use ($orderId, $staffOperator): void {
        WeddingLiveExecutionService::saveProgramAsPersonalTemplate($orderId, '', '', $staffOperator, false);
    }, '空母版名称被拒绝');

    // ---- 7. 现场轻量心跳同步与演播舞台简报 ----
    $liveState = WeddingLiveExecutionService::getLiveStateByStaff($orderId, $staffOperator, false, 1, 1);
    $assertSame(3, (int)$liveState['current_live_scene_no'], '心跳同步返回最新现场游标');
    $assertTrue((int)$liveState['server_time'] > 0, '心跳返回服务器时间戳');
    $assertTrue(isset($liveState['props_summary']['critical_count']), '心跳返回贵重道具汇总');

    $padLiveState = WeddingLiveExecutionService::getLiveStateByPadCode($padCode, 1, 1);
    $assertSame(3, (int)$padLiveState['current_live_scene_no'], '场控码心跳同步返回最新游标');
    $assertTrue(isset($padLiveState['materials']['lists']), 'sincePropsAt 过期时携带最新道具列表');

    $since = [0, 0, $liveState['program_rev'], $liveState['timeline_rev'], $liveState['props_rev']];
    $before = Db::getQueryTimes();
    $unchanged = WeddingLiveExecutionService::getLiveStateByStaff($orderId, $staffOperator, false, ...$since);
    $staffQueries = Db::getQueryTimes() - $before;
    $before = Db::getQueryTimes();
    $unchangedPad = WeddingLiveExecutionService::getLiveStateByPadCode($padCode, ...$since);
    $padQueries = Db::getQueryTimes() - $before;
    $assertSame(false, $unchanged['program_changed'], '游标无变化时员工心跳无增量');
    $assertSame(1, $unchangedPad['execution_version'], '口令端无增量心跳仍携带执行版');
    echo "无变更心跳查询次数：员工 {$staffQueries}，口令 {$padQueries}\n";

    $padFull = WeddingLiveExecutionService::getCockpitSnapshotByPadCode($padCode);
    $assertTrue(isset($padFull['live_versions']['server_time']), '快照包含 live_versions 水位');
    $assertSame('王五', (string)($padFull['stage_brief']['groom_name'] ?? ''), '快照包含 stage_brief 新郎姓名');
    $assertTrue(count((array)($padFull['stage_brief']['taboo_alerts'] ?? [])) > 0, 'stage_brief 包含避讳红线');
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
        Db::name('order_item')->where('order_id', $orderId)->delete();
        Db::name('order')->where('id', $orderId)->delete();
    }
    if ($staffOperator > 0) {
        Db::name('staff_day_plan_tpl')->where('staff_id', $staffOperator)->delete();
        Db::name('staff_ceremony_flow_tpl')->where('staff_id', $staffOperator)->delete();
    }
    // 清理防爆破缓存，避免污染本地缓存
    foreach ([$ipA, $ipB] as $testIp) {
        (new WeddingPadCodeSafeCache($testIp))->relieve();
    }
    (new WeddingPadCodeSafeCache())->relieve();
    $testDb->teardown();
}

echo "OK: {$assertions} assertions passed\n";
