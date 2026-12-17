<?php
declare(strict_types=1);

/**
 * Phase 1 婚礼互动生产仓储、迁移幂等、V11多单同房、双模式隔离、原子核销、异步图审回调与漏斗归因集成测试。
 *
 * 自动创建并回收完全隔离的临时 MySQL 测试库（wedding_interact_p1_*_test），零触碰开发业务库。
 */

@ini_set('display_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$serverRoot = dirname(__DIR__, 2);
require_once $serverRoot . '/vendor/autoload.php';
require_once $serverRoot . '/vendor/topthink/framework/src/helper.php';

use app\common\model\ContentMediaCheckTask;
use app\common\model\wedding\OrderWeddingInteractConfig;
use app\common\model\wedding\OrderWeddingInteractFunnel;
use app\common\model\wedding\OrderWeddingInteractGuest;
use app\common\model\wedding\OrderWeddingInteractRecord;
use app\common\model\wedding\OrderWeddingInteractRound;
use app\common\service\ConfigService;
use app\common\service\MediaCheckService;
use app\common\service\interact\InMemoryShakeStore;
use app\common\service\interact\ProductionShakeRoundRepository;
use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\WeddingShakeEngine;
use think\App;
use think\facade\Db;

$assertions = 0;
$assertSame = static function ($expected, $actual, string $msg) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        fwrite(STDERR, sprintf("[FAIL] %s\n  expected: %s\n  actual:   %s\n", $msg, var_export($expected, true), var_export($actual, true)));
        exit(1);
    }
};
$assertTrue = static function (bool $cond, string $msg) use (&$assertions): void {
    $assertions++;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        exit(1);
    }
};

// 读取本地 MySQL 凭据（仅用于建删独立 *_test 临时库）
$envFile = $serverRoot . '/.env';
$dbUser = 'root';
$dbPass = '';
$dbHost = '127.0.0.1';
$dbPort = 3306;
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*USERNAME\s*=\s*(.*)$/', $line, $m)) $dbUser = trim($m[1], " \t\"'");
        if (preg_match('/^\s*PASSWORD\s*=\s*(.*)$/', $line, $m)) $dbPass = trim($m[1], " \t\"'");
        if (preg_match('/^\s*HOSTNAME\s*=\s*(.*)$/', $line, $m)) $dbHost = trim($m[1], " \t\"'");
        if (preg_match('/^\s*HOSTPORT\s*=\s*(.*)$/', $line, $m)) $dbPort = (int)trim($m[1], " \t\"'");
    }
}

$ts = date('YmdHis');
$testDb = "wedding_test_interact_p1_{$ts}";
$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

try {
    // 1. 建测试所需最小前置表（order / order_wedding_workspace / content_media_check_task / dev_crontab）
    $pdo->exec("USE `{$testDb}`");
    $pdo->exec("CREATE TABLE `qa_config` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `type` varchar(30) NOT NULL DEFAULT '',
        `name` varchar(60) NOT NULL DEFAULT '',
        `value` text,
        `create_time` int unsigned NOT NULL DEFAULT '0',
        `update_time` int unsigned NOT NULL DEFAULT '0'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_order` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `wedding_id` int unsigned NOT NULL DEFAULT '0',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_order_wedding_workspace` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `order_id` int unsigned NOT NULL DEFAULT '0',
        `memorial_status` varchar(24) NOT NULL DEFAULT 'none',
        `couple_share_token` varchar(64) NOT NULL DEFAULT '',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_content_media_check_task` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `user_id` int unsigned NOT NULL DEFAULT '0',
        `scene` tinyint unsigned NOT NULL DEFAULT '1',
        `biz_type` varchar(40) NOT NULL DEFAULT '',
        `biz_id` int unsigned NOT NULL DEFAULT '0',
        `media_type` tinyint unsigned NOT NULL DEFAULT '2',
        `media_urls` text,
        `media_count` int unsigned NOT NULL DEFAULT '1',
        `trace_id` varchar(128) NOT NULL DEFAULT '',
        `status` tinyint unsigned NOT NULL DEFAULT '0',
        `suggest` varchar(32) NOT NULL DEFAULT '',
        `label` int unsigned NOT NULL DEFAULT '0',
        `callback_detail` text,
        `callback_time` int unsigned NOT NULL DEFAULT '0',
        `create_time` int unsigned NOT NULL DEFAULT '0',
        `update_time` int unsigned NOT NULL DEFAULT '0'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_dev_crontab` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `name` varchar(64) NOT NULL DEFAULT '',
        `type` tinyint unsigned NOT NULL DEFAULT '1',
        `system` tinyint unsigned NOT NULL DEFAULT '1',
        `remark` varchar(255) NOT NULL DEFAULT '',
        `command` varchar(64) NOT NULL DEFAULT '',
        `params` varchar(255) NOT NULL DEFAULT '',
        `status` tinyint unsigned NOT NULL DEFAULT '1',
        `expression` varchar(64) NOT NULL DEFAULT '',
        `error` text,
        `last_time` int unsigned NOT NULL DEFAULT '0',
        `time` varchar(32) NOT NULL DEFAULT '0',
        `max_time` varchar(32) NOT NULL DEFAULT '0',
        `create_time` int unsigned NOT NULL DEFAULT '0',
        `update_time` int unsigned NOT NULL DEFAULT '0',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_user_auth` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `user_id` int(11) NOT NULL DEFAULT '0',
        `openid` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
        `unionid` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT '',
        `terminal` tinyint(1) NOT NULL DEFAULT '1',
        `create_time` int(10) DEFAULT NULL,
        `update_time` int(10) DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `openid` (`openid`),
        KEY `idx_user_id` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 初始化 ThinkPHP 容器绑定到隔离测试库
    $app = new App($serverRoot . DIRECTORY_SEPARATOR);
    $app->config->set(['default' => 'file', 'stores' => [
        'file' => ['type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-p1-cache-' . $testDb . '/'],
        'config' => ['type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-p1-config-' . $testDb . '/'],
    ]], 'cache');
    $app->config->set(['default' => 'file', 'channels' => ['file' => [
        'type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-p1-log-' . $testDb . '/',
    ]]], 'log');
    $app->config->set(['default' => 'mysql', 'connections' => ['mysql' => [
        'type' => 'mysql', 'hostname' => $dbHost, 'hostport' => $dbPort, 'database' => $testDb,
        'username' => $dbUser, 'password' => $dbPass, 'charset' => 'utf8mb4', 'prefix' => 'qa_', 'debug' => false,
    ]]], 'database');
    $app->config->set(['unique_identification' => 'phase1_test'], 'project');
    \think\Model::setDb($app->db);
    \think\Model::setEvent($app->event);

    // 2. 连续两次执行真实 Phase 1 迁移脚本，验证建表与严格幂等性
    define('WEDDING_MIGRATION_USE_EXISTING_DB', true);
    define('WEDDING_MIGRATION_FORCE_APPLY', true);
    $migScript = $serverRoot . '/database/migrations/20261221_wedding_interact_shake.php';
    ob_start();
    require $migScript;
    require $migScript;
    ob_end_clean();

    $cronCnt = (int)$pdo->query("SELECT COUNT(*) FROM `qa_dev_crontab` WHERE `command` IN ('settle_wedding_interact_rounds','cleanup_wedding_interact_avatars')")->fetchColumn();
    $assertSame(2, $cronCnt, '1. 重复执行迁移后 2 条定时任务保持幂等不重复');

    // 注入内存 Store + 生产 ProductionShakeRoundRepository，不依赖外置 Redis 服务即可验证完整生产仓储事务
    $memStore = new InMemoryShakeStore();
    $prodRepo = new ProductionShakeRoundRepository();
    $engine = new WeddingShakeEngine($memStore, $prodRepo);
    WeddingInteractService::setRuntimeFactoryOverride(static function () use ($memStore, $prodRepo, $engine): array {
        return ['redis' => null, 'store' => $memStore, 'repo' => $prodRepo, 'engine' => $engine];
    });

    // 3. V11 多订单婚礼聚合：同一婚礼下两个订单必须路由到唯一互动房间
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`) VALUES (1001, 500), (1002, 500)");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`) VALUES (10, 1001), (11, 1002)");

    $cfg1 = WeddingInteractService::resolveOrCreateConfigByOrderId(1001);
    $cfg2 = WeddingInteractService::resolveOrCreateConfigByOrderId(1002);
    $assertSame((int)$cfg1->id, (int)$cfg2->id, '2. 同婚礼多订单共享唯一互动房间配置');
    $assertSame(500, (int)$cfg1->active_wedding_id, '2. active_wedding_id 绑定婚礼主体 500');

    $liveRounds = OrderWeddingInteractRound::where('config_id', (int)$cfg1->id)->where('is_rehearsal', 0)->order('round_no', 'asc')->select();
    $rehRounds = OrderWeddingInteractRound::where('config_id', (int)$cfg1->id)->where('is_rehearsal', 1)->select();
    $assertSame(3, count($liveRounds), '2. 默认自动初始化 3 轮正式比赛');
    $assertSame(1, count($rehRounds), '2. 默认自动初始化 1 轮彩排比赛');

    // 4. 完整正式轮次流转 + 赛中禁止切入彩排 + 原子领奖核销
    $cid = (int)$cfg1->id;
    $r1 = $liveRounds[0];
    $r1Id = (int)$r1->id;

    $auth1 = WeddingInteractService::guestAuth($cid, '', 'wx_openid_champ');
    $auth2 = WeddingInteractService::guestAuth($cid, '', 'wx_openid_runner');
    $assertTrue(!empty($auth1['ws_ticket']), '3. 宾客鉴权成功签发 HMAC WS 票据');

    // 切快速入场免外部微信文本审核 HTTP 请求
    WeddingInteractService::saveConfig($cid, ['join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);
    $j1 = WeddingInteractService::guestJoin($auth1['ws_ticket'], ['round_id' => $r1Id]);
    $j2 = WeddingInteractService::guestJoin($auth2['ws_ticket'], ['round_id' => $r1Id]);
    $assertSame(true, (bool)($j1['joined'] ?? false), '3. 冠军宾客报名成功');
    $assertSame(true, (bool)($j2['joined'] ?? false), '3. 亚军宾客报名成功');

    $T0 = 1798000000000;
    $st = $engine->startRound($cid, false, $r1Id, 1, $T0, 'prod_run_live_1');
    $assertSame(true, $st['ok'], '3. ProductionShakeRoundRepository 两阶段开赛成功');
    $assertSame('preparing', OrderWeddingInteractRound::find($r1Id)->status, '3. 正式轮次落库为 preparing');

    // 正式赛进行中尝试切彩排 -> 必须被拦截！
    $modeBlocked = false;
    try {
        WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_REHEARSAL);
    } catch (Throwable $e) {
        $modeBlocked = str_contains($e->getMessage(), '禁止切换至彩排');
    }
    $assertSame(true, $modeBlocked, '3. 正式赛进行中严禁切入彩排模式');

    $rs = (int)$st['meta']['round_start_ms'];
    $re = (int)$st['meta']['round_end_ms'];
    $sa = (int)$st['meta']['settle_at_ms'];
    $engine->reportScore($cid, false, $r1Id, 'prod_run_live_1', 'wx_openid_champ', 180, $re - 100, true);
    $engine->reportScore($cid, false, $r1Id, 'prod_run_live_1', 'wx_openid_runner', 120, $re - 100, true);

    $settled = $engine->settleRound($r1Id, $sa);
    $assertSame(true, $settled['ok'], '3. 生产仓储事务结算成功');
    $assertSame('finished', OrderWeddingInteractRound::find($r1Id)->status, '3. DB 轮次状态落为 finished');
    $cfgAfter = OrderWeddingInteractConfig::find($cid);
    $assertSame($r1Id, (int)$cfgAfter->live_last_finished_round_id, '3. live_last_finished_round_id 指向已完赛轮次');

    $winnerRec = OrderWeddingInteractRecord::where('round_id', $r1Id)->where('openid', 'wx_openid_champ')->find();
    $assertSame(1, (int)$winnerRec->is_winner, '3. 冠军中奖标记落库');
    $claimCode = (string)$winnerRec->claim_code;
    $assertSame(4, strlen($claimCode), '3. 生成 4 位整场唯一领奖码');

    // 原子核销：第 1 次成功，第 2 次并发/重复核销返回 ALREADY_VERIFIED
    $v1 = WeddingInteractService::verifyPrizeClaim($cid, false, $claimCode, 'staff', 77);
    $assertSame(true, $v1['ok'], '4. 首次核销成功');
    $assertSame('OK', $v1['code'], '4. 首次核销返回 OK');
    $v2 = WeddingInteractService::verifyPrizeClaim($cid, false, $claimCode, 'admin', 1);
    $assertSame(false, $v2['ok'], '4. 重复核销必须失败');
    $assertSame('ALREADY_VERIFIED', $v2['code'], '4. 重复核销返回 ALREADY_VERIFIED');
    $vMissing = WeddingInteractService::verifyPrizeClaim($cid, false, '0000', 'admin', 1);
    $assertSame('CLAIM_CODE_NOT_FOUND', $vMissing['code'], '4. 无效领奖码返回 CLAIM_CODE_NOT_FOUND');

    // 5. 彩排数据隔离与一键清空绝不污染正式成绩
    WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_REHEARSAL);
    $rehRoundId = (int)$rehRounds[0]->id;
    $authReh = WeddingInteractService::guestAuth($cid, '', 'wx_openid_champ');
    $assertSame(1, $authReh['is_rehearsal'], '5. 切彩排后宾客鉴权签发彩排票据');
    WeddingInteractService::guestJoin($authReh['ws_ticket'], ['round_id' => $rehRoundId]);
    $stReh = $engine->startRound($cid, true, $rehRoundId, 1, $T0 + 60000, 'prod_run_reh_1');
    $assertSame(true, $stReh['ok'], '5. 彩排轮开赛成功');
    $engine->reportScore($cid, true, $rehRoundId, 'prod_run_reh_1', 'wx_openid_champ', 99, (int)$stReh['meta']['round_end_ms'] - 50, true);
    $engine->settleRound($rehRoundId, (int)$stReh['meta']['settle_at_ms']);

    WeddingInteractService::clearRehearsal($cid);
    $assertSame(0, (int)OrderWeddingInteractRecord::where('config_id', $cid)->where('is_rehearsal', 1)->count(), '5. 清空彩排彻底删除彩排成绩');
    $assertSame(2, (int)OrderWeddingInteractRecord::where('config_id', $cid)->where('is_rehearsal', 0)->count(), '5. 清空彩排绝不触碰正式场 2 条成绩');
    $assertSame($r1Id, (int)OrderWeddingInteractConfig::find($cid)->live_last_finished_round_id, '5. 正式场指针丝毫未动');

    // 切回正式模式，供后续正式场用例使用（彩排已清空且非进行中）
    WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_LIVE);

    // 6. 宾客头像异步审核回调 + trace_id 防旧图覆盖新图
    $guest = OrderWeddingInteractGuest::where('config_id', $cid)->where('is_rehearsal', 0)->where('openid', 'wx_openid_champ')->find();
    $guest->avatar = 'uploads/interact/avatar_v2.jpg';
    $guest->avatar_audit_status = 'pending';
    $guest->display_avatar = '';
    $guest->avatar_trace_id = 'trace_v2_current';
    $guest->save();

    // 创建两条任务：旧图 trace_v1_stale 与当前图 trace_v2_current
    ContentMediaCheckTask::create([
        'user_id' => 0, 'scene' => 1, 'biz_type' => ContentMediaCheckTask::BIZ_WEDDING_INTERACT_AVATAR,
        'biz_id' => (int)$guest->id, 'media_type' => 2, 'media_urls' => ['https://example.com/v1.jpg'],
        'media_count' => 1, 'trace_id' => 'trace_v1_stale', 'status' => ContentMediaCheckTask::STATUS_WAITING,
        'create_time' => time(), 'update_time' => time(),
    ]);
    ContentMediaCheckTask::create([
        'user_id' => 0, 'scene' => 1, 'biz_type' => ContentMediaCheckTask::BIZ_WEDDING_INTERACT_AVATAR,
        'biz_id' => (int)$guest->id, 'media_type' => 2, 'media_urls' => ['https://example.com/v2.jpg'],
        'media_count' => 1, 'trace_id' => 'trace_v2_current', 'status' => ContentMediaCheckTask::STATUS_WAITING,
        'create_time' => time(), 'update_time' => time(),
    ]);

    // 旧图回调先到（pass） -> 不得污染新图待审状态！
    MediaCheckService::handleCallback(['trace_id' => 'trace_v1_stale', 'result' => ['suggest' => 'pass', 'label' => 100]]);
    $guestReload = OrderWeddingInteractGuest::find((int)$guest->id);
    $assertSame('pending', (string)$guestReload->avatar_audit_status, '6a. 旧图 trace_id 回调绝不误放行新上传头像');
    $assertSame('', (string)$guestReload->display_avatar, '6a. 新图待审期间对外仍隐藏原图');

    // 当前图回调到达（pass） -> 精准放行！
    MediaCheckService::handleCallback(['trace_id' => 'trace_v2_current', 'result' => ['suggest' => 'pass', 'label' => 100]]);
    $guestReload2 = OrderWeddingInteractGuest::find((int)$guest->id);
    $assertSame('approved', (string)$guestReload2->avatar_audit_status, '6b. 匹配当前 trace_id 的通过回调正确更新 approved');
    $assertSame('uploads/interact/avatar_v2.jpg', (string)$guestReload2->display_avatar, '6b. 通过后正式对外展示新头像');

    // 7. 多屏只读签名令牌校验与防篡改
    $cfgFresh = OrderWeddingInteractConfig::find($cid);
    $mirrorTok = WeddingInteractService::issueSlaveScreenToken($cfgFresh, 'mirror');
    $resolvedMirror = WeddingInteractService::resolveConfigByScreenToken($mirrorTok);
    $assertSame($cid, (int)$resolvedMirror['config']->id, '7a. 副屏只读签名令牌正确解析房间');
    $assertSame('mirror', $resolvedMirror['screen_role'], '7a. 副屏角色为 mirror');
    $tamperCaught = false;
    try {
        WeddingInteractService::resolveConfigByScreenToken($mirrorTok . 'bad');
    } catch (Throwable $e) {
        $tamperCaught = true;
    }
    $assertSame(true, $tamperCaught, '7b. 篡改副屏令牌必须被拒绝');

    // 8. 30 天末次互动漏斗归因
    WeddingInteractService::recordFunnelEvent($cid, 'wx_openid_champ', 'card_click');
    WeddingInteractService::recordFunnelEvent($cid, 'wx_openid_champ', 'staff_view');
    $boundId = WeddingInteractService::bindFunnelUserByOpenid('wx_openid_champ', 8888, 90001);
    $assertTrue($boundId !== null && $boundId > 0, '8a. 30 天末次互动回绑注册用户与成单成功');
    $stats = WeddingInteractService::getFunnelStats($cid);
    $assertSame(2, $stats['scan_count'], '8b. 扫码统计正确');
    $assertSame(2, $stats['joined_count'], '8b. 入场统计正确');
    $assertSame(1, $stats['card_click_count'], '8b. 名片点击统计正确');
    $assertSame(1, $stats['registered_count'], '8b. 注册归因统计正确');
    $assertSame(1, $stats['booked_count'], '8b. 成单归因统计正确');

    // 8c. #1 公开快照脱敏：中奖者不泄漏领奖码，仅中奖者本人可在 guestState 获取
    $screenAfterSettle = WeddingInteractService::screenStateHot($cid, false, 10);
    $snapWinners = (array)($screenAfterSettle['final_snapshot']['winners'] ?? []);
    $assertTrue(!empty($snapWinners), '8c1. 结算后大屏终态快照含中奖名单');
    $snapLeaksClaim = false;
    foreach ($snapWinners as $w) {
        if (is_array($w) && (array_key_exists('claim_code', $w) || array_key_exists('active_claim_key', $w))) {
            $snapLeaksClaim = true;
        }
    }
    $assertSame(false, $snapLeaksClaim, '8c2. screenStateHot final_snapshot.winners 不含 claim_code/active_claim_key');

    $settleActionRes = WeddingInteractService::controlAction($cid, 'settle', ['round_id' => $r1Id, 'is_rehearsal' => 0]);
    $topWinners = (array)($settleActionRes['top_snapshot']['winners'] ?? []);
    $assertTrue(!empty($topWinners), '8c3. controlAction(settle) 返回 top_snapshot.winners');
    $topLeaksClaim = false;
    foreach ($topWinners as $w) {
        if (is_array($w) && (array_key_exists('claim_code', $w) || array_key_exists('active_claim_key', $w))) {
            $topLeaksClaim = true;
        }
    }
    $assertSame(false, $topLeaksClaim, '8c4. controlAction(settle) top_snapshot.winners 不含 claim_code/active_claim_key');

    $champGuestState = WeddingInteractService::guestStateHot($auth1['ws_ticket']);
    $assertSame($claimCode, (string)($champGuestState['claim_code'] ?? ''), '8c5. 中奖者本人 guestStateHot 正常拿到 claim_code');
    $nonWinnerAuth = WeddingInteractService::guestAuth($cid, '', 'wx_non_winner_guest');
    $nonWinnerState = WeddingInteractService::guestStateHot($nonWinnerAuth['ws_ticket']);
    $assertSame('', (string)($nonWinnerState['claim_code'] ?? ''), '8c6. 未中奖/未参赛宾客 guestStateHot 拿不到 claim_code');

    // 9. #2 团队名片票据强校验与漏斗事件白名单（真实控制器调用）
    $pdo->exec("CREATE TABLE `qa_order_item` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `order_id` int unsigned NOT NULL DEFAULT '0',
        `staff_id` int unsigned NOT NULL DEFAULT '0'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_staff` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `user_id` int unsigned NOT NULL DEFAULT '0',
        `name` varchar(64) NOT NULL DEFAULT '',
        `avatar` varchar(255) NOT NULL DEFAULT '',
        `list_intro` varchar(255) NOT NULL DEFAULT '',
        `category_id` int unsigned NOT NULL DEFAULT '0',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE `qa_service_category` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `name` varchar(64) NOT NULL DEFAULT '',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("UPDATE `qa_order_wedding_workspace` SET `memorial_status` = 'published', `couple_share_token` = 'tok_phase1_card' WHERE `id` = 10");
    $pdo->exec("INSERT INTO `qa_order_item` (`order_id`, `staff_id`) VALUES (1001, 77)");
    $pdo->exec("INSERT INTO `qa_staff` (`id`, `user_id`, `name`, `avatar`, `list_intro`, `category_id`) VALUES (77, 0, '测试司仪', '', '金牌主持', 5)");
    $pdo->exec("INSERT INTO `qa_service_category` (`id`, `name`) VALUES (5, '主持人')");

    $ctrl = new \app\api\controller\WeddingInteractController($app);
    $requestProp = new ReflectionProperty($ctrl, 'request');
    $requestProp->setAccessible(true);
    $callController = static function (string $method, array $params, string $httpMethod = 'GET') use ($ctrl, $requestProp): array {
        $freshRequest = new \think\Request();
        $freshRequest->withServer(['REMOTE_ADDR' => '127.0.0.1', 'REQUEST_METHOD' => strtoupper($httpMethod)]);
        if (strtoupper($httpMethod) === 'POST') {
            $freshRequest->withPost($params);
        } else {
            $freshRequest->withGet($params);
        }
        $requestProp->setValue($ctrl, $freshRequest);
        $response = $ctrl->{$method}();
        return $response->getData();
    };

    // 9a. 无票据即使传 config_id 也必须被拒
    $bodyNoTicket = $callController('guestTeamCard', ['config_id' => $cid]);
    $assertSame(0, (int)$bodyNoTicket['code'], '9a. 无票据传 config_id 访问团队名片被拒');

    // 9b. 票据房间与请求 config_id 不匹配必须被拒
    $bodyMismatch = $callController('guestTeamCard', ['config_id' => $cid + 999, 'ticket' => $auth1['ws_ticket']]);
    $assertSame(0, (int)$bodyMismatch['code'], '9b. config_id 与票据房间不匹配被拒');
    $assertTrue(str_contains((string)$bodyMismatch['msg'], '不匹配'), '9b. 拒绝提示为房间参数不匹配');

    // 9c. 合法 guest 票据正常返回团队名片与纪念卡数据
    $bodyCard = $callController('guestTeamCard', ['ticket' => $auth1['ws_ticket']]);
    $assertSame(1, (int)$bodyCard['code'], '9c. 合法 guest 票据访问团队名片成功');
    $assertSame($cid, (int)($bodyCard['data']['config_id'] ?? 0), '9c. 返回票据对应的 config_id');
    $assertSame(true, (bool)($bodyCard['data']['memorial_available'] ?? false), '9c. 已发布纪念卡可用');
    $assertSame('tok_phase1_card', (string)($bodyCard['data']['memorial_share_token'] ?? ''), '9c. 返回纪念卡分享 token');
    $assertSame(1, count((array)($bodyCard['data']['staff_list'] ?? [])), '9c. 返回团队服务人员列表');
    $assertSame('测试司仪', (string)($bodyCard['data']['staff_list'][0]['name'] ?? ''), '9c. 服务人员姓名正确');

    // 9d. guestFunnel 强制 POST 与白名单事件校验
    $bodyGetFunnel = $callController('guestFunnel', ['ticket' => $auth1['ws_ticket'], 'event' => 'card_click'], 'GET');
    $assertSame(0, (int)$bodyGetFunnel['code'], '9d0. guestFunnel GET 请求被强制 POST 拒绝');
    $assertTrue(str_contains((string)$bodyGetFunnel['msg'], '仅支持 POST 请求'), '9d0. 拒绝提示为仅支持 POST 请求');

    $bodyBadEvent = $callController('guestFunnel', ['ticket' => $auth1['ws_ticket'], 'event' => 'played'], 'POST');
    $assertSame(0, (int)$bodyBadEvent['code'], '9d. guestFunnel 非法事件名被拒');
    $assertTrue(str_contains((string)$bodyBadEvent['msg'], '无效的漏斗事件类型'), '9d. 拒绝提示为无效漏斗事件类型');

    $bodyGoodEvent = $callController('guestFunnel', ['ticket' => $auth1['ws_ticket'], 'event' => 'card_click'], 'POST');
    $assertSame(1, (int)$bodyGoodEvent['code'], '9d. guestFunnel POST 白名单事件 card_click 成功');

    // 10. #6 正式模式 0 人开赛拦截 & 彩排模式 0 人放行
    $freshCfg = OrderWeddingInteractConfig::find($cid);
    $liveRounds2 = OrderWeddingInteractRound::where('config_id', $cid)->where('is_rehearsal', 0)->where('status', 'waiting')->order('round_no', 'asc')->select();
    $r2Id = (int)$liveRounds2[0]->id;
    $emptyStart = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $r2Id, 'is_rehearsal' => 0]);
    $assertSame(false, (bool)($emptyStart['ok'] ?? false), '10a. 正式模式 0 人开赛被拦截');
    $assertSame('NO_PARTICIPANTS', (string)($emptyStart['code'] ?? ''), '10a. 返回 NO_PARTICIPANTS');

    $rehRound = OrderWeddingInteractRound::where('config_id', $cid)->where('is_rehearsal', 1)->where('status', 'waiting')->order('round_no', 'asc')->find();
    $assertTrue($rehRound !== null, '10b. 彩排等待轮存在');
    $rehRoundId2 = (int)$rehRound->id;
    $rehStart = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rehRoundId2, 'is_rehearsal' => 1]);
    $assertSame(true, (bool)($rehStart['ok'] ?? false), '10b. 彩排模式 0 人开赛放行');

    // 11. #4 原子单场上限（max_players=10）与第 1 人重入幂等
    WeddingInteractService::saveConfig($cid, ['max_players' => 10, 'join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);
    $capTickets = [];
    $capJoined = 0;
    for ($i = 1; $i <= 10; $i++) {
        $oid = 'wx_cap_guest_' . $i;
        $auth = WeddingInteractService::guestAuth($cid, '', $oid);
        $capTickets[$oid] = $auth['ws_ticket'];
        $joinRes = WeddingInteractService::guestJoin($auth['ws_ticket'], ['round_id' => $r2Id]);
        if (!empty($joinRes['joined'])) {
            $capJoined++;
        }
    }
    $assertSame(10, $capJoined, '11a. 10 名宾客全部原子入场成功');
    $auth11 = WeddingInteractService::guestAuth($cid, '', 'wx_cap_guest_11');
    $join11 = WeddingInteractService::guestJoin($auth11['ws_ticket'], ['round_id' => $r2Id]);
    $assertSame(false, (bool)($join11['joined'] ?? true), '11b. 第 11 人被单场上限拦截');
    $assertSame('ROOM_FULL', (string)($join11['code'] ?? ''), '11b. 返回 ROOM_FULL');
    $assertSame(10, (int)($join11['max_players'] ?? 0), '11b. 返回 max_players=10');
    $rejoin1 = WeddingInteractService::guestJoin($capTickets['wx_cap_guest_1'], ['round_id' => $r2Id]);
    $assertSame(true, (bool)($rejoin1['joined'] ?? false), '11c. 第 1 人满员后重入幂等成功');

    // 12. #4 全服活动人数上限（通过 ConfigService 覆盖 interact.global_max_active_players=100 下限）
    ConfigService::set('interact', 'global_max_active_players', 100);
    $assertSame(100, WeddingInteractService::getGlobalMaxActivePlayers(), '12a. 全服上限配置生效（下限 100）');
    // 放宽单场上限，使用全新正式等待轮次以避免被单场 ROOM_FULL 提前拦截
    WeddingInteractService::saveConfig($cid, ['max_players' => 2000]);
    $globalRound = OrderWeddingInteractRound::create([
        'config_id' => $cid,
        'is_rehearsal' => 0,
        'round_no' => 8,
        'title' => '全服上限测试轮',
        'duration_sec' => 5,
        'winner_limit' => 1,
        'allow_repeat_winner' => 0,
        'prize_name' => '测试奖品',
        'status' => 'waiting',
        'create_time' => time(),
        'update_time' => time(),
    ]);
    $globalRoundId = (int)$globalRound->id;
    $globalBlocked = null;
    for ($i = 1; $i <= 200; $i++) {
        $oid = 'wx_global_guest_' . $i;
        $auth = WeddingInteractService::guestAuth($cid, '', $oid);
        $jres = WeddingInteractService::guestJoin($auth['ws_ticket'], ['round_id' => $globalRoundId]);
        if (empty($jres['joined']) && ($jres['code'] ?? '') === 'GLOBAL_CAPACITY_FULL') {
            $globalBlocked = $jres;
            break;
        }
    }
    $assertTrue($globalBlocked !== null, '12b. 全服人数超过 100 时返回 GLOBAL_CAPACITY_FULL');
    $assertSame('GLOBAL_CAPACITY_FULL', (string)($globalBlocked['code'] ?? ''), '12b. 全服上限错误码正确');
    $assertSame(100, (int)($globalBlocked['global_max_active_players'] ?? 0), '12b. 返回 global_max_active_players=100');

    // 恢复默认全服上限，避免影响后续用例
    ConfigService::set('interact', 'global_max_active_players', 1500);

    // 13. #7 获客漏斗全链路：played / registered / booked（含防自归因）
    $funnelCfgId = $cid;
    $afterSettleStats = WeddingInteractService::getFunnelStats($funnelCfgId);
    $assertSame(2, (int)$afterSettleStats['played_count'], '13b. r1 结算后 played_count 与 2 名实际参玩者一致');

    // 构造一轮含 0 分未确认者的正式轮次，验证不误计
    $funnelRound = OrderWeddingInteractRound::create([
        'config_id' => $funnelCfgId,
        'is_rehearsal' => 0,
        'round_no' => 9,
        'title' => '漏斗测试轮',
        'duration_sec' => 5,
        'winner_limit' => 1,
        'allow_repeat_winner' => 0,
        'prize_name' => '测试奖品',
        'status' => 'waiting',
        'create_time' => time(),
        'update_time' => time(),
    ]);
    $funnelRoundId = (int)$funnelRound->id;
    $fAuthA = WeddingInteractService::guestAuth($cid, '', 'wx_funnel_played_a');
    $fAuthB = WeddingInteractService::guestAuth($cid, '', 'wx_funnel_zero_b');
    $fJoinA = WeddingInteractService::guestJoin($fAuthA['ws_ticket'], ['round_id' => $funnelRoundId]);
    $fJoinB = WeddingInteractService::guestJoin($fAuthB['ws_ticket'], ['round_id' => $funnelRoundId]);
    $assertSame(true, (bool)($fJoinA['joined'] ?? false), '13c0. 漏斗测试轮 A 入场成功');
    $assertSame(true, (bool)($fJoinB['joined'] ?? false), '13c0. 漏斗测试轮 B 入场成功');
    $fStart = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $funnelRoundId, 'is_rehearsal' => 0]);
    $assertSame(true, (bool)($fStart['ok'] ?? false), '13c. 漏斗测试轮开赛成功');
    $fRunId = (string)($fStart['run_instance_id'] ?? '');
    $fEndMs = (int)($fStart['meta']['round_end_ms'] ?? 0);
    $fSettleAt = (int)($fStart['meta']['settle_at_ms'] ?? 0);
    // A 有分且确认终值；B 零分未确认终值 -> 结算后 B 不应计入 played
    $engine->reportScore($cid, false, $funnelRoundId, $fRunId, 'wx_funnel_played_a', 88, $fEndMs - 100, true);
    // controlAction 使用真实当前时间，等待到达 settle_at_ms 结算窗口
    $waitDeadline = microtime(true) + max(1.0, ($fSettleAt - WeddingInteractService::nowMs()) / 1000.0 + 0.3);
    while (WeddingInteractService::nowMs() < $fSettleAt + 100 && microtime(true) < $waitDeadline + 5) {
        usleep(100000);
    }
    $fSettleRes = WeddingInteractService::controlAction($cid, 'settle', ['round_id' => $funnelRoundId, 'is_rehearsal' => 0]);
    $assertSame(true, (bool)($fSettleRes['ok'] ?? false), '13d. 漏斗测试轮结算成功: ' . json_encode(array_intersect_key($fSettleRes, ['code' => 1, 'status' => 1])));
    $playedRows = OrderWeddingInteractFunnel::where('config_id', $funnelCfgId)
        ->whereIn('openid', ['wx_funnel_played_a', 'wx_funnel_zero_b'])
        ->select();
    $playedMap = [];
    foreach ($playedRows as $row) {
        $playedMap[(string)$row->openid] = (int)$row->played_at;
    }
    $assertTrue(($playedMap['wx_funnel_played_a'] ?? 0) > 0, '13e. 有分参玩者 played_at 已写入');
    $assertSame(0, (int)($playedMap['wx_funnel_zero_b'] ?? 0), '13f. 零分未确认者不误计 played_at');
    // 零分未中奖者（B）在结算后也拿不到 claim_code
    $zeroWinnerState = WeddingInteractService::guestStateHot($fAuthB['ws_ticket']);
    $assertSame(0, (int)($zeroWinnerState['is_winner'] ?? 0), '13f2. 零分参玩者未中奖');
    $assertSame('', (string)($zeroWinnerState['claim_code'] ?? ''), '13f3. 非中奖者拿不到 claim_code');
    $statsAfterFunnelRound = WeddingInteractService::getFunnelStats($funnelCfgId);
    $assertSame(3, (int)$statsAfterFunnelRound['played_count'], '13g. played_count 精确累计为 3（2 名 r1 参玩者 + 1 名本轮有分者）');

    // 注册归因：bindFunnelUserByOpenid 后 registered_count 增长
    $regBefore = WeddingInteractService::getFunnelStats($funnelCfgId);
    $boundRegId = WeddingInteractService::bindFunnelUserByOpenid('wx_funnel_played_a', 66001);
    $assertTrue($boundRegId !== null && $boundRegId > 0, '13h. bindFunnelUserByOpenid 回绑成功');
    $regAfter = WeddingInteractService::getFunnelStats($funnelCfgId);
    $assertSame((int)$regBefore['registered_count'] + 1, (int)$regAfter['registered_count'], '13i. registered_count 增长 1');

    // 成单归因：主办新人自己订单号（本场婚礼 config.order_id=1001）必须跳过，不得自归因
    $ownOrderId = 1001;
    $bookedBefore = WeddingInteractService::getFunnelStats($funnelCfgId);
    $selfBindRes = WeddingInteractService::bindFunnelOrderByUserId(66001, $ownOrderId);
    $assertSame(null, $selfBindRes, '13j. 自归因订单号（本场婚礼自身 order_id）被跳过返回 null');
    $bookedAfterSelf = WeddingInteractService::getFunnelStats($funnelCfgId);
    $assertSame((int)$bookedBefore['booked_count'], (int)$bookedAfterSelf['booked_count'], '13k. 自归因不会误增 booked_count');

    // 新订单 9999：应准确归因并 booked_count 增长为 +1
    $newOrderBindRes = WeddingInteractService::bindFunnelOrderByUserId(66001, 9999);
    $assertTrue($newOrderBindRes !== null && $newOrderBindRes > 0, '13l. 新订单 9999 成单归因成功');
    $bookedAfterNew = WeddingInteractService::getFunnelStats($funnelCfgId);
    $assertSame((int)$bookedBefore['booked_count'] + 1, (int)$bookedAfterNew['booked_count'], '13m. 新订单成单后 booked_count 准确增长 1');

    // 14. A2 安全加固回归：只读脱敏 / 公开去 OpenID / 报名归属 / 漏斗白名单
    // 14a. #1 只读投屏脱敏（screenBoot screen_token 与 getConfigDetail / saveConfig / switchMode）
    $cfgFor14 = OrderWeddingInteractConfig::find($cid);
    $slaveToken = WeddingInteractService::issueSlaveScreenToken($cfgFor14, 'mirror');
    $bodyBootSlave = $callController('screenBoot', ['screen_token' => $slaveToken]);
    $assertSame(1, (int)($bodyBootSlave['code'] ?? 0), '14a1. 只读投屏 screenBoot 返回 code=1');
    $slaveData = (array)($bodyBootSlave['data'] ?? []);
    $assertSame(true, (bool)($slaveData['read_only'] ?? false), '14a2. 只读投屏返回 read_only=true');
    $assertSame(false, array_key_exists('screen_secret', (array)($slaveData['config'] ?? [])), '14a3. 只读投屏 config 不含 screen_secret');
    $slaveWs = (array)($slaveData['workspace_summary'] ?? []);
    foreach (['pad_console_code', 'pad_console_expire_at', 'pad_console_active', 'order_sn', 'order_id', 'workspace_id'] as $forbidKey) {
        $assertSame(false, array_key_exists($forbidKey, $slaveWs), '14a4. 只读投屏 workspace_summary 不含 ' . $forbidKey);
    }
    $assertSame(false, array_key_exists('slave_screen_tokens', $slaveData), '14a5. 只读投屏顶层不含 slave_screen_tokens');
    $assertSame(false, array_key_exists('screen_urls', $slaveData), '14a5. 只读投屏顶层不含 screen_urls');

    $detailFull14 = WeddingInteractService::getConfigDetail($cid, true);
    $assertSame(false, array_key_exists('screen_secret', (array)($detailFull14['config'] ?? [])), '14a6. getConfigDetail config 不含 screen_secret');
    $assertTrue(array_key_exists('pad_console_code', (array)($detailFull14['workspace_summary'] ?? [])), '14a7. 非只读 workspace_summary 保留 pad_console_code');
    $saveRes14 = WeddingInteractService::saveConfig($cid, ['skin_theme' => OrderWeddingInteractConfig::SKIN_RED_GOLD]);
    $assertSame(false, array_key_exists('screen_secret', (array)$saveRes14), '14a8. saveConfig 返回不含 screen_secret');
    $switchRes14 = WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_REHEARSAL);
    $assertSame(false, array_key_exists('screen_secret', (array)($switchRes14['config'] ?? [])), '14a9. switchMode 返回 config 不含 screen_secret');

    // 14b. #4 公开数据无 OpenID 与数据库 ID，统一 guest_key + seq_no
    $authGuest14 = (array)($auth1['guest'] ?? []);
    $assertSame(false, array_key_exists('openid', $authGuest14), '14b1. guestAuth guest 不含 openid');
    $assertSame(false, array_key_exists('id', $authGuest14), '14b1. guestAuth guest 不含 id');
    $assertTrue(str_starts_with((string)($authGuest14['guest_key'] ?? ''), 'g_'), '14b2. guestAuth guest 携带 g_ guest_key');
    $assertTrue((int)($authGuest14['seq_no'] ?? 0) > 0, '14b2. guestAuth guest 携带正整数 seq_no');

    $joinGuest14 = (array)($j1['guest'] ?? []);
    $assertSame(false, array_key_exists('openid', $joinGuest14), '14b3. guestJoin guest 不含 openid');
    $assertSame(false, array_key_exists('id', $joinGuest14), '14b3. guestJoin guest 不含 id');
    $assertTrue(str_starts_with((string)($joinGuest14['guest_key'] ?? ''), 'g_'), '14b4. guestJoin guest 携带 g_ guest_key');
    $assertTrue((int)($joinGuest14['seq_no'] ?? 0) > 0, '14b4. guestJoin guest 携带正整数 seq_no');

    $screenState14 = WeddingInteractService::screenStateHot($cid, false, 10);
    $top14 = (array)($screenState14['top'] ?? []);
    $assertTrue(!empty($top14), '14b5. screenStateHot top 非空');
    foreach ($top14 as $row14) {
        $assertSame(false, array_key_exists('openid', (array)$row14), '14b5. screenStateHot top 不含 openid');
        $assertSame(false, array_key_exists('id', (array)$row14), '14b5. screenStateHot top 不含 id');
        $assertTrue(str_starts_with((string)($row14['guest_key'] ?? ''), 'g_'), '14b6. screenStateHot top 携带 g_ guest_key');
        $assertTrue((int)($row14['seq_no'] ?? 0) > 0, '14b6. screenStateHot top 携带正整数 seq_no');
    }
    $snap14 = (array)($screenState14['final_snapshot'] ?? []);
    $winners14 = (array)($snap14['winners'] ?? []);
    $assertTrue(!empty($winners14), '14b7. screenStateHot final_snapshot.winners 非空');
    foreach ($winners14 as $row14) {
        $assertSame(false, array_key_exists('openid', (array)$row14), '14b7. screenStateHot winners 不含 openid');
        $assertSame(false, array_key_exists('id', (array)$row14), '14b7. screenStateHot winners 不含 id');
        $assertTrue(str_starts_with((string)($row14['guest_key'] ?? ''), 'g_'), '14b8. screenStateHot winners 携带 g_ guest_key');
        $assertTrue((int)($row14['seq_no'] ?? 0) > 0, '14b8. screenStateHot winners 携带正整数 seq_no');
    }
    $tie14 = (array)($snap14['tie_break'] ?? []);
    $assertSame(false, array_key_exists('tied_openids', $tie14) || array_key_exists('selected_openids', $tie14), '14b9. screenStateHot tie_break 不含 tied_openids/selected_openids');

    $recs14 = WeddingInteractService::listRecords($cid, ['is_rehearsal' => 0, 'limit' => 100]);
    $lists14 = (array)($recs14['lists'] ?? []);
    $assertTrue(!empty($lists14), '14b10. listRecords 返回成绩列表');
    foreach ($lists14 as $row14) {
        $assertSame(false, array_key_exists('openid', (array)$row14), '14b10. listRecords 每行不含 openid');
        $assertTrue(str_starts_with((string)($row14['guest_key'] ?? ''), 'g_'), '14b11. listRecords 每行携带 g_ guest_key');
        $guestRow14 = (array)($row14['guest'] ?? []);
        $assertTrue(!empty($guestRow14), '14b12. listRecords 每行 guest 非空');
        $assertSame(false, array_key_exists('openid', $guestRow14), '14b12. listRecords guest 不含 openid');
        $assertSame(false, array_key_exists('id', $guestRow14), '14b12. listRecords guest 不含 id');
        $assertTrue(str_starts_with((string)($guestRow14['guest_key'] ?? ''), 'g_'), '14b13. listRecords guest 携带 g_ guest_key');
        $assertTrue((int)($guestRow14['seq_no'] ?? 0) > 0, '14b13. listRecords guest 携带正整数 seq_no');
    }

    $record14 = (array)($v1['record'] ?? []);
    $assertSame(false, array_key_exists('openid', $record14), '14b14. verifyPrizeClaim record 不含 openid');
    $assertTrue(str_starts_with((string)($record14['guest_key'] ?? ''), 'g_'), '14b14. verifyPrizeClaim record 携带 g_ guest_key');
    $verifyGuest14 = (array)($v1['guest'] ?? []);
    $assertSame(false, array_key_exists('openid', $verifyGuest14), '14b15. verifyPrizeClaim guest 不含 openid');
    $assertSame(false, array_key_exists('id', $verifyGuest14), '14b15. verifyPrizeClaim guest 不含 id');
    $assertTrue(str_starts_with((string)($verifyGuest14['guest_key'] ?? ''), 'g_'), '14b16. verifyPrizeClaim guest 携带 g_ guest_key');
    $assertTrue((int)($verifyGuest14['seq_no'] ?? 0) > 0, '14b16. verifyPrizeClaim guest 携带正整数 seq_no');

    // 14c. #5 个人报名状态与轮次归属校验
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`) VALUES (1003, 0)");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`) VALUES (12, 1003)");
    $waitCfg = WeddingInteractService::resolveOrCreateConfigByOrderId(1003);
    $waitCid = (int)$waitCfg->id;
    WeddingInteractService::saveConfig($waitCid, ['join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);
    $waitRound = OrderWeddingInteractRound::where('config_id', $waitCid)
        ->where('is_rehearsal', 0)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->find();
    $waitRoundId = (int)$waitRound->id;
    $authWaitA = WeddingInteractService::guestAuth($waitCid, '', 'wx_wait_guest_a');
    $authWaitB = WeddingInteractService::guestAuth($waitCid, '', 'wx_wait_guest_b');
    $joinWaitA = WeddingInteractService::guestJoin($authWaitA['ws_ticket'], ['round_id' => $waitRoundId]);
    $assertSame(true, (bool)($joinWaitA['joined'] ?? false), '14c1. 等待轮宾客 A 报名成功');
    $stateWaitA = WeddingInteractService::guestStateHot($authWaitA['ws_ticket']);
    $assertSame(true, (bool)($stateWaitA['joined'] ?? false), '14c2. 宾客 A 个人状态 joined=true');
    $assertSame($waitRoundId, (int)($stateWaitA['joined_round_id'] ?? 0), '14c2. 宾客 A joined_round_id 指向等待轮');
    $stateWaitB = WeddingInteractService::guestStateHot($authWaitB['ws_ticket']);
    $assertSame(false, (bool)($stateWaitB['joined'] ?? true), '14c3. 未报名宾客 B joined=false');
    $assertSame(0, (int)($stateWaitB['joined_round_id'] ?? -1), '14c3. 未报名宾客 B joined_round_id=0');
    $crossRoundRejected = false;
    try {
        WeddingInteractService::guestJoin($authWaitB['ws_ticket'], ['round_id' => 999999]);
    } catch (RuntimeException $e) {
        $crossRoundRejected = str_contains($e->getMessage(), '指定轮次不存在或不属于当前房间');
    }
    $assertSame(true, $crossRoundRejected, '14c4. 不存在/跨房轮次报名被拒');

    // 14d. #9 漏斗服务层事件白名单
    $regRejected = false;
    try {
        WeddingInteractService::recordGuestFunnelEvent($cid, 'wx_openid_champ', 'registered');
    } catch (RuntimeException $e) {
        $regRejected = str_contains($e->getMessage(), '无效的漏斗事件类型');
    }
    $assertSame(true, $regRejected, '14d1. recordGuestFunnelEvent 拒绝 registered');
    $playedRejected = false;
    try {
        WeddingInteractService::recordGuestFunnelEvent($cid, 'wx_openid_champ', 'played');
    } catch (RuntimeException $e) {
        $playedRejected = str_contains($e->getMessage(), '无效的漏斗事件类型');
    }
    $assertSame(true, $playedRejected, '14d2. recordGuestFunnelEvent 拒绝 played');
    WeddingInteractService::recordGuestFunnelEvent($cid, 'wx_openid_champ', 'schedule_query');
    $funnelStats14 = WeddingInteractService::getFunnelStats($cid);
    $assertTrue((int)($funnelStats14['schedule_query_count'] ?? 0) >= 1, '14d3. schedule_query 事件写入且统计计数 >= 1');

    // ------------------------------------------------------------------
    // 15. 手动切换轮次（switch_round）与场景速切（screen_scene）同步回归
    // ------------------------------------------------------------------
    $liveWaitRound15 = OrderWeddingInteractRound::where('config_id', $cid)
        ->where('is_rehearsal', 0)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->find();
    $liveWaitRoundId15 = (int)$liveWaitRound15->id;
    $switchToWait = WeddingInteractService::controlAction($cid, 'switch_round', [
        'round_id' => $liveWaitRoundId15,
        'is_rehearsal' => 0,
    ]);
    $assertSame(true, (bool)($switchToWait['ok'] ?? false), '15a1. switch_round 切到等待轮成功');
    $assertSame($liveWaitRoundId15, (int)($switchToWait['round_id'] ?? 0), '15a2. switch_round 返回目标轮次 ID');
    $assertSame('waiting', (string)($switchToWait['status'] ?? ''), '15a3. switch_round 返回 waiting 状态');
    $assertSame('waiting', (string)($switchToWait['screen_scene'] ?? ''), '15a4. 从 result 切到等待轮自动同步 screen_scene=waiting');
    $cfgAfterWait = OrderWeddingInteractConfig::find($cid);
    $assertSame($liveWaitRoundId15, (int)$cfgAfterWait->live_active_round_id, '15a5. DB live_active_round_id 已更新为等待轮');
    $assertSame('waiting', (string)$cfgAfterWait->live_status, '15a6. DB live_status 已更新为 waiting');
    $assertSame('waiting', (string)$cfgAfterWait->live_screen_scene, '15a7. DB live_screen_scene 已更新为 waiting');
    $scrAfterWait = WeddingInteractService::screenStateHot($cid, false);
    $assertSame($liveWaitRoundId15, (int)($scrAfterWait['active_round_id'] ?? 0), '15a8. screenStateHot 返回新活跃轮次 ID');
    $assertSame('waiting', (string)($scrAfterWait['status'] ?? ''), '15a9. screenStateHot 返回 waiting 阶段');
    $assertSame('waiting', (string)($scrAfterWait['screen_scene'] ?? ''), '15a10. screenStateHot 附带 screen_scene=waiting');

    // 切回已结束轮次 r1：自动切到 result 场景并返回脱敏快照
    $switchToFin = WeddingInteractService::controlAction($cid, 'switch_round', [
        'round_id' => $r1Id,
        'is_rehearsal' => 0,
    ]);
    $assertSame(true, (bool)($switchToFin['ok'] ?? false), '15b1. switch_round 切回已结束轮次 r1 成功');
    $assertSame('finished', (string)($switchToFin['status'] ?? ''), '15b2. 切回 r1 返回 finished 状态');
    $assertSame('result', (string)($switchToFin['screen_scene'] ?? ''), '15b3. 切回已结束轮次自动同步 screen_scene=result');
    $assertTrue(!empty($switchToFin['final_snapshot']['winners']), '15b4. 切回 r1 返回中奖快照');
    $assertSame(false, array_key_exists('openid', $switchToFin['final_snapshot']['winners'][0] ?? []), '15b5. 切回 r1 快照不含 openid');
    $assertSame(false, array_key_exists('claim_code', $switchToFin['final_snapshot']['winners'][0] ?? []), '15b6. 切回 r1 快照不含 claim_code');

    // 场景速切：在 finished 阶段切换为 welcome 后，screenStateHot 实时反映 welcome
    $sceneRes = WeddingInteractService::controlAction($cid, 'switch_scene', ['screen_scene' => 'welcome', 'is_rehearsal' => 0]);
    $assertSame(true, (bool)($sceneRes['ok'] ?? false), '15c1. switch_scene 切到 welcome 成功');
    $scrAfterScene = WeddingInteractService::screenStateHot($cid, false);
    $assertSame('welcome', (string)($scrAfterScene['screen_scene'] ?? ''), '15c2. screenStateHot 实时返回 screen_scene=welcome');

    // 非法轮次被拒
    $badRoundRejected = false;
    try {
        WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => 999999, 'is_rehearsal' => 0]);
    } catch (RuntimeException $e) {
        $badRoundRejected = str_contains($e->getMessage(), '目标轮次不存在或不属于当前模式');
    }
    $assertSame(true, $badRoundRejected, '15d1. 不存在轮次 switch_round 被拒');

    // 比赛进行中禁止切换轮次（用独立房间 $waitCid 的彩排空场启动测试）
    $rehSwitchRound = OrderWeddingInteractRound::where('config_id', $waitCid)
        ->where('is_rehearsal', 1)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->find();
    $rehStart = WeddingInteractService::controlAction($waitCid, 'start', ['round_id' => (int)$rehSwitchRound->id, 'is_rehearsal' => 1]);
    $assertSame(true, (bool)($rehStart['ok'] ?? false), '15d2. 彩排轮开赛成功: ' . json_encode($rehStart));
    $activeSwitchRes = WeddingInteractService::controlAction($waitCid, 'switch_round', ['round_id' => (int)$rehSwitchRound->id, 'is_rehearsal' => 1]);
    $assertSame(false, (bool)($activeSwitchRes['ok'] ?? true), '15d3. 进行中阶段禁止 switch_round');
    $assertSame('ROUND_ALREADY_ACTIVE', (string)($activeSwitchRes['code'] ?? ''), '15d4. 进行中切换返回 ROUND_ALREADY_ACTIVE');
    WeddingInteractService::controlAction($waitCid, 'cancel', ['round_id' => (int)$rehSwitchRound->id, 'is_rehearsal' => 1]);

    // ------------------------------------------------------------------
    // 16. 扩展 6 套大屏皮肤主题与公开品牌展示信息回归
    // ------------------------------------------------------------------
    foreach (OrderWeddingInteractConfig::ALLOWED_SKINS as $skin) {
        $savedSkinCfg = WeddingInteractService::saveConfig($cid, ['skin_theme' => $skin]);
        $assertSame($skin, (string)($savedSkinCfg['skin_theme'] ?? ''), "16a. 支持保存皮肤主题 {$skin}");
    }
    $savedInvalidSkin = WeddingInteractService::saveConfig($cid, ['skin_theme' => 'invalid_theme_xyz']);
    $assertSame(OrderWeddingInteractConfig::SKIN_ROSE_VELVET, (string)($savedInvalidSkin['skin_theme'] ?? ''), '16b. 非法皮肤主题被忽略不覆写');
    $detailWithBrand = WeddingInteractService::getConfigDetail($cid, false);
    $brand = (array)($detailWithBrand['brand_showcase'] ?? []);
    $assertTrue(trim((string)($brand['name'] ?? '')) !== '', '16c. 只读投屏返回公开品牌名称');
    $assertTrue(trim((string)($brand['slogan'] ?? '')) !== '', '16d. 只读投屏返回公开品牌标语');
    $assertTrue(is_array($brand['service_team'] ?? null), '16e. 只读投屏返回公开服务团队数组');
    $assertSame(false, array_key_exists('screen_secret', (array)($detailWithBrand['config'] ?? [])), '16f. 扩展配置后仍不泄漏 screen_secret');

    // ------------------------------------------------------------------
    // 17. 删除轮次自动前调编号与手动排序（reorderRounds）回归
    // ------------------------------------------------------------------
    $seqRoundsBefore = OrderWeddingInteractRound::where('config_id', $waitCid)
        ->where('is_rehearsal', 0)
        ->order('round_no', 'asc')
        ->order('id', 'asc')
        ->select()
        ->toArray();
    $assertTrue(count($seqRoundsBefore) >= 3, '17a. $waitCid 至少包含 3 个正式轮次');
    $delMidId = (int)$seqRoundsBefore[1]['id'];
    $delRes17 = WeddingInteractService::deleteRound($waitCid, $delMidId);
    $assertSame(true, (bool)($delRes17['ok'] ?? false), '17b. 删除中间第 2 轮成功');
    $nosAfterDel = array_map(static fn (array $r): int => (int)$r['round_no'], (array)($delRes17['rounds'] ?? []));
    $assertSame(range(1, count($nosAfterDel)), $nosAfterDel, '17c. 删除中间轮次后剩余轮次编号自动连续前调为 1..N');

    $idsBeforeReorder = array_map(static fn (array $r): int => (int)$r['id'], (array)($delRes17['rounds'] ?? []));
    $reversedIds = array_reverse($idsBeforeReorder);
    $reorderRes = WeddingInteractService::reorderRounds($waitCid, false, $reversedIds);
    $assertSame(true, (bool)($reorderRes['ok'] ?? false), '17d. reorderRounds 调整轮次顺序成功');
    $idsAfterReorder = array_map(static fn (array $r): int => (int)$r['id'], (array)($reorderRes['rounds'] ?? []));
    $nosAfterReorder = array_map(static fn (array $r): int => (int)$r['round_no'], (array)($reorderRes['rounds'] ?? []));
    $assertSame($reversedIds, $idsAfterReorder, '17e. 排序后轮次顺序与请求完全一致');
    $assertSame(range(1, count($reversedIds)), $nosAfterReorder, '17f. 排序后编号连续为 1..N');

    // ------------------------------------------------------------------
    // 18. Batch 1B-1 服务层加固、缓存同步与全量逆向用例回归
    // ------------------------------------------------------------------

    // 18a. 结算人数与合格人数落库回归（la_order_wedding_interact_round.joined_count === roster_count 且不为 0）
    $r1Row18 = OrderWeddingInteractRound::find($r1Id);
    $assertSame(2, (int)$r1Row18->joined_count, '18a1. r1 结算落库 joined_count === roster_count(2) 不为 0');
    $assertSame(2, (int)$r1Row18->eligible_count, '18a2. r1 结算落库 eligible_count === 2');
    $funnelRow18 = OrderWeddingInteractRound::find($funnelRoundId);
    $assertSame(2, (int)$funnelRow18->joined_count, '18a3. funnelRound 结算落库 joined_count === roster_count(2)');
    $assertSame(1, (int)$funnelRow18->eligible_count, '18a4. funnelRound 仅 1 人有分，eligible_count === 1');

    // 18b. 等待态 meta.joined_count 实时同步回归
    $joinWaitB18 = WeddingInteractService::guestJoin($authWaitB['ws_ticket'], ['round_id' => $waitRoundId]);
    $assertSame(true, (bool)($joinWaitB18['joined'] ?? false), '18b1. 等待轮宾客 B 报名成功');
    $waitMeta18 = $memStore->getRoomMeta($waitCid, false);
    $assertSame(2, (int)($waitMeta18['joined_count'] ?? 0), '18b2. 等待态 2 人入场后 meta.joined_count 立即等于 2');

    // 18c. screen_urls 尾部 `/`、Redis 档案/场景缓存同步、V11 la_wedding_order 多订单聚合
    $detail18 = WeddingInteractService::getConfigDetail($cid, true);
    foreach (['console', 'main', 'mirror', 'qr'] as $urlKey18) {
        $urlVal18 = (string)($detail18['screen_urls'][$urlKey18] ?? '');
        $assertTrue(str_contains($urlVal18, '/pc/wedding-screen/?'), "18c1. screen_urls.{$urlKey18} 包含尾部斜杠 /pc/wedding-screen/?");
    }
    $champCached18 = $memStore->getGuestProfiles($cid, false, ['wx_openid_champ']);
    $assertTrue(!empty($champCached18['wx_openid_champ']), '18c2. 宾客过审头像后 Redis 档案热缓存已写入');
    $assertTrue(str_contains((string)($champCached18['wx_openid_champ']['display_avatar'] ?? ''), 'uploads/interact/avatar_v2.jpg'), '18c3. Redis 档案热缓存含最新过审头像');
    $assertTrue($memStore->getRoomScreenScene($cid, true) !== null, '18c4. getConfigDetail 同步当前模式大屏场景热缓存');

    $pdo->exec("CREATE TABLE `qa_wedding_order` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `wedding_id` int unsigned NOT NULL DEFAULT '0',
        `order_id` int unsigned NOT NULL DEFAULT '0',
        `link_status` tinyint unsigned NOT NULL DEFAULT '1'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`) VALUES (1004, 0), (1005, 0)");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`) VALUES (13, 1004), (14, 1005)");
    $pdo->exec("INSERT INTO `qa_wedding_order` (`wedding_id`, `order_id`, `link_status`) VALUES (777, 1004, 1), (777, 1005, 1)");
    $cfgV11A = WeddingInteractService::resolveOrCreateConfigByOrderId(1004);
    $cfgV11B = WeddingInteractService::resolveOrCreateConfigByOrderId(1005);
    $assertSame((int)$cfgV11A->id, (int)$cfgV11B->id, '18c5. V11 la_wedding_order 关联多订单共享唯一互动房间');
    $assertSame(777, (int)$cfgV11A->active_wedding_id, '18c6. V11 互动房间正确写入 active_wedding_id=777');

    // 18d. 逆向用例：guestJoin 在房间切模式后持旧票据返回 MODE_MISMATCH
    WeddingInteractService::switchMode($waitCid, OrderWeddingInteractConfig::MODE_REHEARSAL);
    $modeMismatchRes = WeddingInteractService::guestJoin($authWaitA['ws_ticket'], ['round_id' => $waitRoundId]);
    $assertSame(false, (bool)($modeMismatchRes['joined'] ?? true), '18d1. 切模式后持旧票据 guestJoin 返回 joined=false');
    $assertSame(false, (bool)($modeMismatchRes['admitted_to_current_run'] ?? true), '18d2. 切模式后返回 admitted_to_current_run=false');
    $assertSame('MODE_MISMATCH', (string)($modeMismatchRes['code'] ?? ''), '18d3. 切模式后返回 code=MODE_MISMATCH');
    $assertSame(OrderWeddingInteractConfig::MODE_REHEARSAL, (string)($modeMismatchRes['current_mode'] ?? ''), '18d4. 返回当前房间最新模式 rehearsal');
    $assertTrue(str_contains((string)($modeMismatchRes['message'] ?? ''), '现场模式已切换'), '18d5. 返回友好中文提示');
    WeddingInteractService::switchMode($waitCid, OrderWeddingInteractConfig::MODE_LIVE);

    // 18e. 逆向用例：guestUploadAvatar 拒绝目录遍历与外部 URL
    foreach (['../.env', 'uploads/../.env', 'https://evil.com/a.jpg', 'http://evil.com/a.jpg', 'etc/passwd', ''] as $badAvatarPath) {
        $avatarRejected = false;
        try {
            WeddingInteractService::guestUploadAvatar($authWaitA['ws_ticket'], $badAvatarPath);
        } catch (RuntimeException $e) {
            $avatarRejected = str_contains($e->getMessage(), '头像路径不合法');
        }
        $assertSame(true, $avatarRejected, '18e. guestUploadAvatar 拒绝非法路径: ' . ($badAvatarPath === '' ? '(empty)' : $badAvatarPath));
    }

    // 18f. 逆向用例：verifyPrizeClaim 重复核销、不存在领奖码与空码均返回中文 message 与核销信息
    $assertSame('核销成功', (string)($v1['message'] ?? ''), '18f1. 首次核销返回中文 message');
    $assertTrue((int)($v1['verified_at'] ?? 0) > 0, '18f2. 首次核销返回 verified_at');
    $assertSame('staff', (string)($v1['verified_by_type'] ?? ''), '18f3. 首次核销返回 verified_by_type=staff');
    $assertSame('该领奖码已核销，请勿重复发奖', (string)($v2['message'] ?? ''), '18f4. 重复核销返回中文 message');
    $assertTrue((int)($v2['verified_at'] ?? 0) > 0, '18f5. 重复核销保留 verified_at');
    $assertSame('未找到该领奖码，请核对当前模式（正式/彩排）或数字', (string)($vMissing['message'] ?? ''), '18f6. 不存在领奖码返回中文 message');
    $vEmpty18 = WeddingInteractService::verifyPrizeClaim($cid, false, '   ', 'admin', 1);
    $assertSame('EMPTY_CLAIM_CODE', (string)($vEmpty18['code'] ?? ''), '18f7. 空领奖码返回 EMPTY_CLAIM_CODE');
    $assertSame('请输入 4 位领奖码', (string)($vEmpty18['message'] ?? ''), '18f8. 空领奖码返回中文 message');

    // 18g. 逆向用例：deleteRound 删除当前 active_round_id 后配置表指针自动复位且不再悬空
    $waitRounds18 = OrderWeddingInteractRound::where('config_id', $waitCid)
        ->where('is_rehearsal', 0)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->select()
        ->toArray();
    $assertTrue(count($waitRounds18) >= 2, '18g0. $waitCid 至少包含 2 个待开赛正式轮次');
    $activeDelId = (int)$waitRounds18[0]['id'];
    $nextRemainId = (int)$waitRounds18[1]['id'];
    $swActive18 = WeddingInteractService::controlAction($waitCid, 'switch_round', ['round_id' => $activeDelId, 'is_rehearsal' => 0]);
    $assertSame(true, (bool)($swActive18['ok'] ?? false), '18g1. 切换活跃轮次到待删除轮次');
    $assertSame($activeDelId, (int)OrderWeddingInteractConfig::find($waitCid)->live_active_round_id, '18g2. 删除前 live_active_round_id 指向目标轮次');
    $delActiveRes = WeddingInteractService::deleteRound($waitCid, $activeDelId);
    $assertSame(true, (bool)($delActiveRes['ok'] ?? false), '18g3. 删除当前活跃等待轮次成功');
    $cfgAfterDelActive = OrderWeddingInteractConfig::find($waitCid);
    $assertSame($nextRemainId, (int)$cfgAfterDelActive->live_active_round_id, '18g4. 删除活跃轮后 live_active_round_id 自动复位至下一个等待轮');
    $assertSame('waiting', (string)$cfgAfterDelActive->live_status, '18g5. 删除活跃轮后 live_status=waiting');
    $assertSame($nextRemainId, (int)($memStore->getRoomMeta($waitCid, false)['active_round_id'] ?? 0), '18g6. Redis meta.active_round_id 同步复位不再悬空');

    // 18h. 逆向用例：reorderRounds 尝试移动已结束轮次被拒绝
    $liveRoundsAll18 = OrderWeddingInteractRound::where('config_id', $cid)
        ->where('is_rehearsal', 0)
        ->order('round_no', 'asc')
        ->select()
        ->toArray();
    $finishedId18 = 0;
    $waitingId18 = 0;
    foreach ($liveRoundsAll18 as $lr18) {
        if ($finishedId18 === 0 && (string)$lr18['status'] === 'finished') {
            $finishedId18 = (int)$lr18['id'];
        }
        if ($waitingId18 === 0 && (string)$lr18['status'] === 'waiting') {
            $waitingId18 = (int)$lr18['id'];
        }
    }
    $assertTrue($finishedId18 > 0 && $waitingId18 > 0, '18h0. 存在已结束轮次与待开赛轮次用于排序校验');
    $reorderFinRejected = false;
    try {
        WeddingInteractService::reorderRounds($cid, false, [$waitingId18, $finishedId18]);
    } catch (RuntimeException $e) {
        $reorderFinRejected = str_contains($e->getMessage(), '仅待开赛轮次支持调整顺序');
    }
    $assertSame(true, $reorderFinRejected, '18h1. reorderRounds 拒绝移动已结束轮次');
    $assertSame(1, (int)OrderWeddingInteractRound::find($r1Id)->round_no, '18h2. 被拒绝后已结束轮次 round_no 未被改动');

    // 18i. 逆向用例：controlAction('switch_scene', ['screen_scene' => 'race']) 非赛中被拒绝 + 赛中禁止手动切场景 + saveConfig(['enabled' => 0]) 赛中被拒绝
    $raceSceneRejected = false;
    try {
        WeddingInteractService::controlAction($cid, 'switch_scene', ['screen_scene' => 'race', 'is_rehearsal' => 0]);
    } catch (RuntimeException $e) {
        $raceSceneRejected = str_contains($e->getMessage(), '当前未在比赛中，无法切至竞速画面');
    }
    $assertSame(true, $raceSceneRejected, '18i1. 非赛中阶段切至 race 画面被拒绝');

    // 启动 $waitCid 彩排轮（进入 preparing 进行中阶段）
    $waitRehRound18 = OrderWeddingInteractRound::where('config_id', $waitCid)
        ->where('is_rehearsal', 1)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->find();
    if (!$waitRehRound18) {
        WeddingInteractService::clearRehearsal($waitCid);
        $waitRehRound18 = OrderWeddingInteractRound::where('config_id', $waitCid)
            ->where('is_rehearsal', 1)
            ->where('status', 'waiting')
            ->order('round_no', 'asc')
            ->find();
    }
    $rehStart18 = WeddingInteractService::controlAction($waitCid, 'start', ['round_id' => (int)$waitRehRound18->id, 'is_rehearsal' => 1]);
    $assertSame(true, (bool)($rehStart18['ok'] ?? false), '18i2. $waitCid 彩排轮开赛成功');

    $activeSceneRejected = false;
    try {
        WeddingInteractService::controlAction($waitCid, 'switch_scene', ['screen_scene' => 'welcome', 'is_rehearsal' => 1]);
    } catch (RuntimeException $e) {
        $activeSceneRejected = str_contains($e->getMessage(), '比赛进行中不支持手动切换大屏场景');
    }
    $assertSame(true, $activeSceneRejected, '18i3. 比赛进行中手动切换大屏场景被拒绝');

    $disableBlocked = false;
    try {
        WeddingInteractService::saveConfig($waitCid, ['enabled' => 0]);
    } catch (RuntimeException $e) {
        $disableBlocked = str_contains($e->getMessage(), '当前有轮次正在进行中，请先结束或作废后再关闭互动开关');
    }
    $assertSame(true, $disableBlocked, '18i4. 比赛进行中关闭互动开关被拒绝');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($waitCid)->enabled, '18i5. 被拒后 enabled 保持为 1');

    // 作废进行中彩排轮后，允许正常关闭开关与清空彩排同步场景缓存
    WeddingInteractService::controlAction($waitCid, 'cancel', ['round_id' => (int)$waitRehRound18->id, 'is_rehearsal' => 1]);
    $disabledOk18 = WeddingInteractService::saveConfig($waitCid, ['enabled' => 0]);
    $assertSame(0, (int)($disabledOk18['enabled'] ?? -1), '18i6. 非进行中阶段允许关闭互动开关');
    WeddingInteractService::clearRehearsal($waitCid);
    $assertSame('welcome', $memStore->getRoomScreenScene($waitCid, true), '18i7. clearRehearsal 复位彩排大屏场景缓存为 welcome');

    // 18j. 控制器写接口强制 POST 与 guard() 异常脱敏验证
    $bodyGetSaveCfg = $callController('screenSaveConfig', ['pad_code' => '12345678'], 'GET');
    $assertSame(0, (int)$bodyGetSaveCfg['code'], '18j1. screenSaveConfig 拒绝 GET 请求');
    $assertTrue(str_contains((string)$bodyGetSaveCfg['msg'], '仅支持 POST 请求'), '18j2. screenSaveConfig GET 返回仅支持 POST 请求');

    $guardMethod = new ReflectionMethod($ctrl, 'guard');
    $guardMethod->setAccessible(true);
    $maskedResp = $guardMethod->invoke($ctrl, static function (): array {
        throw new \LogicException('INTERNAL_SQL_SECRET_LEAK_XYZ');
    });
    $maskedBody = $maskedResp->getData();
    $assertSame(0, (int)$maskedBody['code'], '18j3. 非业务异常返回失败状态');
    $assertSame('系统繁忙，请稍后重试', (string)$maskedBody['msg'], '18j4. 非 debug 模式下 guard() 脱敏内部异常消息');

    // =========================================================================
    // 19. 平台用户资料继承、guestHistory 全轮次领奖码与脱敏、guestMyRooms 房间列表
    // =========================================================================
    // 19a. isDefaultRandomNickname 边界判定
    $isRandNickMethod = new ReflectionMethod(WeddingInteractService::class, 'isDefaultRandomNickname');
    $isRandNickMethod->setAccessible(true);
    $assertSame(true, $isRandNickMethod->invoke(null, ''), '19a1. 空字符串识别为默认随机昵称');
    $assertSame(true, $isRandNickMethod->invoke(null, '   '), '19a2. 纯空格识别为默认随机昵称');
    $assertSame(true, $isRandNickMethod->invoke(null, '幸运宾客001'), '19a3. 幸运宾客+数字识别为默认随机昵称');
    $assertSame(true, $isRandNickMethod->invoke(null, '宾客88'), '19a4. 宾客+数字识别为默认随机昵称');
    $assertSame(false, $isRandNickMethod->invoke(null, '陆沉舟'), '19a5. 真实昵称不被判为默认随机昵称');
    $assertSame(false, $isRandNickMethod->invoke(null, '幸运宾客'), '19a6. 无数字后缀不被判为默认随机昵称');
    $assertSame(false, $isRandNickMethod->invoke(null, '幸运宾客A1'), '19a7. 含字母后缀不被判为默认随机昵称');

    // 19b. 补齐 user 表及 order/workspace 展示列，验证平台资料继承与防覆盖
    $pdo->exec("CREATE TABLE `qa_user` (
        `id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `nickname` varchar(64) NOT NULL DEFAULT '',
        `avatar` varchar(255) NOT NULL DEFAULT '',
        `delete_time` int unsigned DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("ALTER TABLE `qa_order` ADD COLUMN `user_id` int unsigned NOT NULL DEFAULT '0', ADD COLUMN `service_date` varchar(32) NOT NULL DEFAULT '', ADD COLUMN `service_address` varchar(128) NOT NULL DEFAULT ''");
    $pdo->exec("ALTER TABLE `qa_order_wedding_workspace` ADD COLUMN `groom_name` varchar(64) NOT NULL DEFAULT '', ADD COLUMN `bride_name` varchar(64) NOT NULL DEFAULT ''");
    $pdo->exec("INSERT INTO `qa_user` (`id`, `nickname`, `avatar`) VALUES (3001, '陆沉舟', 'https://cdn.example.com/u3001.png'), (3002, '江晚吟', 'uploads/avatar/u3002.png')");
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`, `user_id`, `service_date`, `service_address`) VALUES (1009, 0, 0, '', '')");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`, `groom_name`, `bride_name`) VALUES (19, 1009, '', '')");
    $cfg19 = WeddingInteractService::resolveOrCreateConfigByOrderId(1009);
    $cid19 = (int)$cfg19->id;

    // 新建已登录宾客：直接继承平台昵称与头像
    $authU3001 = WeddingInteractService::guestAuth($cid19, '', 'wx_openid_u3001', 3001);
    $assertSame('陆沉舟', (string)($authU3001['guest']['display_nickname'] ?? ''), '19b1. 已登录新宾客直接继承平台昵称');
    $assertSame('https://cdn.example.com/u3001.png', (string)($authU3001['guest']['display_avatar'] ?? ''), '19b2. 已登录新宾客直接继承平台头像');
    $assertSame('approved', (string)($authU3001['guest']['nickname_audit_status'] ?? ''), '19b3. 继承平台昵称默认已过审');
    $assertSame('approved', (string)($authU3001['guest']['avatar_audit_status'] ?? ''), '19b4. 继承平台头像默认已过审');

    // 旧记录补全：先免登录随机名入场，再绑定 userId 自动回填平台昵称与头像
    $authU3002Anon = WeddingInteractService::guestAuth($cid19, '', 'wx_openid_u3002', 0);
    $assertSame(true, $isRandNickMethod->invoke(null, (string)($authU3002Anon['guest']['display_nickname'] ?? '')), '19b5. 未登录新宾客初始使用默认随机昵称');
    $assertSame('', (string)($authU3002Anon['guest']['display_avatar'] ?? ''), '19b6. 未登录新宾客初始头像为空');
    $authU3002Login = WeddingInteractService::guestAuth($cid19, '', 'wx_openid_u3002', 3002);
    $assertSame('江晚吟', (string)($authU3002Login['guest']['display_nickname'] ?? ''), '19b7. 既有默认随机名宾客登录后自动回填平台昵称');
    $assertTrue(str_contains((string)($authU3002Login['guest']['display_avatar'] ?? ''), 'uploads/avatar/u3002.png'), '19b8. 既有空头像宾客登录后自动回填平台头像');
    $guestU3002Row = OrderWeddingInteractGuest::where('config_id', $cid19)->where('is_rehearsal', 0)->where('openid', 'wx_openid_u3002')->find();
    $assertSame(3002, (int)$guestU3002Row->user_id, '19b9. 既有宾客记录成功绑定 user_id');

    // 不覆盖已自定义昵称，且 guestJoin 传入相同已过审昵称跳过重复审核
    $guestU3001Row = OrderWeddingInteractGuest::where('config_id', $cid19)->where('is_rehearsal', 0)->where('openid', 'wx_openid_u3001')->find();
    $guestU3001Row->nickname = '伴郎阿舟';
    $guestU3001Row->display_nickname = '伴郎阿舟';
    $guestU3001Row->nickname_audit_status = 'approved';
    $guestU3001Row->save();
    $authU3001Again = WeddingInteractService::guestAuth($cid19, '', 'wx_openid_u3001', 3001);
    $assertSame('伴郎阿舟', (string)($authU3001Again['guest']['display_nickname'] ?? ''), '19b10. 已有自定义昵称不被平台昵称覆盖');

    $waitRound19 = OrderWeddingInteractRound::where('config_id', $cid19)
        ->where('is_rehearsal', 0)
        ->where('status', 'waiting')
        ->order('round_no', 'asc')
        ->find();
    $assertTrue($waitRound19 !== null, '19b11. 存在待开赛正式轮次用于验证 guestJoin 跳过重复审核');
    WeddingInteractService::saveConfig($cid19, ['join_mode' => OrderWeddingInteractConfig::JOIN_PROFILE_FIRST]);
    $joinSkipRes = WeddingInteractService::guestJoin($authU3001Again['ws_ticket'], [
        'round_id' => (int)$waitRound19->id,
        'nickname' => '伴郎阿舟',
        'user_id' => 3001,
    ]);
    $assertSame(true, (bool)($joinSkipRes['joined'] ?? false), '19b12. 已登录宾客报名成功');
    $assertSame('approved', (string)($joinSkipRes['moderation']['check_status'] ?? ''), '19b13. 未修改已过审昵称直接 approved');
    $assertSame('UNCHANGED_APPROVED', (string)($joinSkipRes['moderation']['reason'] ?? ''), '19b14. 未修改已过审昵称跳过重复审核避免降级覆盖');
    $assertSame('伴郎阿舟', (string)($joinSkipRes['guest']['display_nickname'] ?? ''), '19b15. 报名后真实昵称保持不变');

    // 19c. guestHistory 全轮次获奖榜单、个人多轮领奖码与严格脱敏
    $allLiveRounds19 = OrderWeddingInteractRound::where('config_id', $cid19)
        ->where('is_rehearsal', 0)
        ->order('round_no', 'asc')
        ->order('id', 'asc')
        ->select();
    $assertTrue(count($allLiveRounds19) >= 2, '19c0. 正式场至少包含 2 个轮次');
    $histR1 = $allLiveRounds19[0];
    $histR2 = $allLiveRounds19[1];
    $histNow = time();
    OrderWeddingInteractRecord::create([
        'config_id' => $cid19,
        'is_rehearsal' => 0,
        'round_id' => (int)$histR1->id,
        'run_instance_id' => 'run_hist_1',
        'openid' => 'wx_openid_u3001',
        'score' => 188,
        'raw_rank_no' => 2,
        'winner_rank_no' => 2,
        'is_winner' => 1,
        'claim_code' => '7101',
        'active_claim_key' => '7101',
        'prize_status' => 1,
        'prize_verified_at' => $histNow - 60,
        'create_time' => $histNow - 120,
        'update_time' => $histNow - 60,
    ]);
    OrderWeddingInteractRecord::create([
        'config_id' => $cid19,
        'is_rehearsal' => 0,
        'round_id' => (int)$histR2->id,
        'run_instance_id' => 'run_hist_2',
        'openid' => 'wx_openid_u3001',
        'score' => 266,
        'raw_rank_no' => 1,
        'winner_rank_no' => 1,
        'is_winner' => 1,
        'claim_code' => '7202',
        'active_claim_key' => '7202',
        'prize_status' => 0,
        'prize_verified_at' => 0,
        'create_time' => $histNow - 30,
        'update_time' => $histNow - 30,
    ]);
    OrderWeddingInteractRecord::create([
        'config_id' => $cid19,
        'is_rehearsal' => 0,
        'round_id' => (int)$histR2->id,
        'run_instance_id' => 'run_hist_2',
        'openid' => 'wx_openid_u3002',
        'score' => 240,
        'raw_rank_no' => 2,
        'winner_rank_no' => 2,
        'is_winner' => 1,
        'claim_code' => '9876',
        'active_claim_key' => '9876',
        'prize_status' => 0,
        'prize_verified_at' => 0,
        'create_time' => $histNow - 20,
        'update_time' => $histNow - 20,
    ]);

    $histData = WeddingInteractService::guestHistory($authU3001Again['ws_ticket']);
    $assertSame($cid19, (int)($histData['config_id'] ?? 0), '19c1. guestHistory 返回正确 config_id');
    $assertSame(0, (int)($histData['is_rehearsal'] ?? -1), '19c2. guestHistory 返回正式场标记');
    $assertSame(2, count((array)($histData['my_vouchers'] ?? [])), '19c3. my_vouchers 返回全部 2 条个人领奖码');
    $assertSame((int)$histR2->round_no, (int)($histData['my_vouchers'][0]['round_no'] ?? 0), '19c4. my_vouchers 按最新轮次倒序排列');
    $assertSame('7202', (string)($histData['my_vouchers'][0]['claim_code'] ?? ''), '19c5. 最新轮次领奖码正确');
    $assertSame(false, (bool)($histData['my_vouchers'][0]['prize_verified'] ?? true), '19c6. 未核销领奖码标记为 false');
    $assertSame('7101', (string)($histData['my_vouchers'][1]['claim_code'] ?? ''), '19c7. 较早轮次领奖码正确');
    $assertSame(true, (bool)($histData['my_vouchers'][1]['prize_verified'] ?? false), '19c8. 已核销领奖码标记为 true');
    $assertTrue((int)($histData['my_vouchers'][1]['prize_verified_at'] ?? 0) > 1700000000, '19c9. prize_verified_at 为有效时间戳');
    $assertTrue((int)($histData['my_vouchers'][0]['created_at'] ?? 0) > 1700000000, '19c10. created_at 为有效时间戳');
    $assertSame(count($allLiveRounds19), count((array)($histData['rounds'] ?? [])), '19c11. rounds 包含当前场全部轮次');
    $histRound2Out = $histData['rounds'][1] ?? [];
    $assertSame(true, (bool)($histRound2Out['my_won'] ?? false), '19c12. 第2轮标记 my_won=true');
    $assertSame('7202', (string)($histRound2Out['my_claim_code'] ?? ''), '19c13. 第2轮返回本人 my_claim_code');
    $assertSame(2, (int)($histRound2Out['winner_count'] ?? 0), '19c14. 第2轮 winner_count 为 2');
    $assertSame(true, (bool)($histRound2Out['winners'][0]['is_me'] ?? false), '19c15. 第2轮第1名 is_me=true');
    $assertSame(false, (bool)($histRound2Out['winners'][1]['is_me'] ?? true), '19c16. 第2轮第2名 is_me=false');
    $assertSame('江晚吟', (string)($histRound2Out['winners'][1]['display_nickname'] ?? ''), '19c17. 他人中奖展示安全昵称');
    $histJson = json_encode($histData, JSON_UNESCAPED_UNICODE);
    $assertTrue(is_string($histJson) && !str_contains($histJson, 'wx_openid_u3001') && !str_contains($histJson, 'wx_openid_u3002'), '19c18. guestHistory 严格脱敏不泄露任何 openid');
    $assertTrue(is_string($histJson) && !str_contains($histJson, '"openid"'), '19c19. guestHistory 响应结构不含 openid 键');
    $assertTrue(is_string($histJson) && !str_contains($histJson, '9876'), '19c20. guestHistory 绝不泄露他人 claim_code');

    // 控制器路由与 $notNeedLogin 校验
    $assertTrue(in_array('guestHistory', $ctrl->notNeedLogin, true), '19c21. guestHistory 已加入 notNeedLogin');
    $assertTrue(in_array('guestMyRooms', $ctrl->notNeedLogin, true), '19c22. guestMyRooms 已加入 notNeedLogin');
    $ctrlHistBody = $callController('guestHistory', ['ticket' => $authU3001Again['ws_ticket']], 'GET');
    $assertSame(1, (int)($ctrlHistBody['code'] ?? 0), '19c23. 控制器 guestHistory 调用成功');
    $assertSame(2, count((array)($ctrlHistBody['data']['my_vouchers'] ?? [])), '19c24. 控制器 guestHistory 返回 2 条领奖码');

    // 19d. listUserInteractRooms & guestMyRooms（未登录空列表 + 本人婚礼优先 + 参与过场次中奖计数 + 忽略关闭房间）
    $assertSame(['rooms' => []], WeddingInteractService::listUserInteractRooms(0), '19d1. listUserInteractRooms(0) 返回空 rooms');
    $userIdProp = new ReflectionProperty($ctrl, 'userId');
    $userIdProp->setAccessible(true);
    $userIdProp->setValue($ctrl, 0);
    $ctrlRoomsAnon = $callController('guestMyRooms', [], 'GET');
    $assertSame(1, (int)($ctrlRoomsAnon['code'] ?? 0), '19d2. 未登录调用 guestMyRooms 不触发 401');
    $assertSame([], (array)($ctrlRoomsAnon['data']['rooms'] ?? ['x']), '19d3. 未登录 guestMyRooms 返回空数组');

    // 为用户 3001 创建属于他自己的婚礼房间（order 1010 + workspace 20）
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`, `user_id`, `service_date`, `service_address`) VALUES (1010, 0, 3001, '2026-10-01', '外滩一号宴会厅')");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`, `groom_name`, `bride_name`) VALUES (20, 1010, '陆沉舟', '沈清欢')");
    $myWedCfg = WeddingInteractService::resolveOrCreateConfigByOrderId(1010);
    $myWedCid = (int)$myWedCfg->id;

    // 同时将 $waitCid 设为 disabled 并挂载为 u3001 参与过，确认 disabled 房间会被过滤
    OrderWeddingInteractGuest::create([
        'config_id' => $waitCid,
        'is_rehearsal' => 0,
        'seq_no' => 99,
        'user_id' => 3001,
        'openid' => 'wx_openid_u3001',
        'nickname' => '陆沉舟',
        'nickname_audit_status' => 'approved',
        'display_nickname' => '陆沉舟',
        'avatar' => '',
        'avatar_audit_status' => 'approved',
        'display_avatar' => '',
        'create_time' => $histNow,
        'update_time' => $histNow,
    ]);

    $userIdProp->setValue($ctrl, 3001);
    $ctrlRoomsLogin = $callController('guestMyRooms', [], 'GET');
    $assertSame(1, (int)($ctrlRoomsLogin['code'] ?? 0), '19d4. 已登录调用 guestMyRooms 成功');
    $myRoomsList = (array)($ctrlRoomsLogin['data']['rooms'] ?? []);
    $assertSame(2, count($myRoomsList), '19d5. 返回 2 个已开启房间（自动过滤 enabled=0 的房间）');
    $assertSame($myWedCid, (int)($myRoomsList[0]['config_id'] ?? 0), '19d6. 本人婚礼房排在首位');
    $assertSame(true, (bool)($myRoomsList[0]['is_my_wedding'] ?? false), '19d7. 本人婚礼房 is_my_wedding=true');
    $assertSame('陆沉舟 & 沈清欢 的婚礼', (string)($myRoomsList[0]['title'] ?? ''), '19d8. 标题正确拼装新郎新娘姓名');
    $assertSame('2026-10-01', (string)($myRoomsList[0]['wedding_date'] ?? ''), '19d9. 返回婚礼日期');
    $assertSame('外滩一号宴会厅', (string)($myRoomsList[0]['venue'] ?? ''), '19d10. 返回婚礼场地');
    $assertSame(3, (int)($myRoomsList[0]['round_count'] ?? 0), '19d11. 本人婚礼房正式轮次数为 3');
    $assertSame($cid19, (int)($myRoomsList[1]['config_id'] ?? 0), '19d12. 参与过的他人婚礼房排在次位');
    $assertSame(false, (bool)($myRoomsList[1]['is_my_wedding'] ?? true), '19d13. 参与过的他人婚礼房 is_my_wedding=false');
    $assertSame(2, (int)($myRoomsList[1]['won_count'] ?? 0), '19d14. 参与过的房间准确统计正式场中奖次数为 2');
    $assertSame('婚礼现场互动', (string)($myRoomsList[1]['title'] ?? ''), '19d15. 无新郎新娘名时标题兜底为婚礼现场互动');
    $userIdProp->setValue($ctrl, 0);

    // 清理本次测试创建的临时缓存/配置/日志目录（临时 MySQL 库在 finally 中删除）
    $cacheDir = sys_get_temp_dir() . '/wedding-p1-cache-' . $testDb;
    $configDir = sys_get_temp_dir() . '/wedding-p1-config-' . $testDb;
    $logDir = sys_get_temp_dir() . '/wedding-p1-log-' . $testDb;
    foreach ([$cacheDir, $configDir, $logDir] as $tmpDir) {
        if (is_dir($tmpDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($tmpDir);
        }
    }

    echo sprintf("[PASS] WeddingInteractPhase1Test: %d assertions passed (isolated MySQL DB: %s).\n", $assertions, $testDb);
} finally {
    WeddingInteractService::setRuntimeFactoryOverride(null);
    $pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}
