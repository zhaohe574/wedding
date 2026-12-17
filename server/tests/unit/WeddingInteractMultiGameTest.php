<?php
declare(strict_types=1);

/**
 * 婚礼现场互动多游戏底座（M0-B）+ M1（G5 大屏星河抽奖 + G1 红包雨）自动化单元与逆向集成测试。
 *
 * 自动创建并回收隔离临时 MySQL 测试库（wedding_test_interact_mg_*），零触碰业务库。
 */

@ini_set('display_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$serverRoot = dirname(__DIR__, 2);
require_once $serverRoot . '/vendor/autoload.php';
require_once $serverRoot . '/vendor/topthink/framework/src/helper.php';

use app\common\model\ContentMediaCheckTask;
use app\common\model\wedding\OrderWeddingInteractBlessing;
use app\common\model\wedding\OrderWeddingInteractConfig;
use app\common\model\wedding\OrderWeddingInteractRecord;
use app\common\model\wedding\OrderWeddingInteractRound;
use app\common\service\MediaCheckService;
use app\common\service\WechatSecurityService;
use app\common\service\interact\InMemoryShakeStore;
use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\ProductionShakeRoundRepository;
use app\common\service\interact\WeddingInteractService;
use app\common\service\interact\WeddingShakeEngine;
use app\common\service\interact\games\BlessingWallGameHandler;
use think\App;
use think\facade\Db;

$assertions = 0;
$assertSame = static function ($expected, $actual, string $msg) use (&$assertions): void {
    $assertions++;
    if ($expected !== $actual) {
        fwrite(STDERR, sprintf(
            "[FAIL] %s\n  expected: %s\n  actual:   %s\n",
            $msg,
            var_export($expected, true),
            var_export($actual, true)
        ));
        throw new RuntimeException($msg);
    }
};
$assertTrue = static function (bool $cond, string $msg) use (&$assertions): void {
    $assertions++;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        throw new RuntimeException($msg);
    }
};

// 读取本地 MySQL 凭据（仅用于建删隔离临时测试库）
$envFile = $serverRoot . '/.env';
$dbUser = 'root';
$dbPass = '';
$dbHost = '127.0.0.1';
$dbPort = 3306;
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*USERNAME\s*=\s*(.*)$/', $line, $m)) {
            $dbUser = trim($m[1], " \t\"'");
        }
        if (preg_match('/^\s*PASSWORD\s*=\s*(.*)$/', $line, $m)) {
            $dbPass = trim($m[1], " \t\"'");
        }
        if (preg_match('/^\s*HOSTNAME\s*=\s*(.*)$/', $line, $m)) {
            $dbHost = trim($m[1], " \t\"'");
        }
        if (preg_match('/^\s*HOSTPORT\s*=\s*(.*)$/', $line, $m)) {
            $dbPort = (int)trim($m[1], " \t\"'");
        }
    }
}

$ts = date('YmdHis') . '_' . random_int(100, 999);
$testDb = "wedding_test_interact_mg_{$ts}";
$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$pdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

try {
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
        `service_date` date DEFAULT NULL,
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

    $app = new App($serverRoot . DIRECTORY_SEPARATOR);
    $app->config->set(['default' => 'file', 'stores' => [
        'file' => ['type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-mg-cache-' . $testDb . '/'],
        'config' => ['type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-mg-config-' . $testDb . '/'],
    ]], 'cache');
    $app->config->set(['default' => 'file', 'channels' => ['file' => [
        'type' => 'File', 'path' => sys_get_temp_dir() . '/wedding-mg-log-' . $testDb . '/',
    ]]], 'log');
    $app->config->set(['default' => 'mysql', 'connections' => ['mysql' => [
        'type' => 'mysql', 'hostname' => $dbHost, 'hostport' => $dbPort, 'database' => $testDb,
        'username' => $dbUser, 'password' => $dbPass, 'charset' => 'utf8mb4', 'prefix' => 'qa_', 'debug' => false,
    ]]], 'database');
    $app->config->set(['unique_identification' => 'multigame_test'], 'project');
    \think\Model::setDb($app->db);
    \think\Model::setEvent($app->event);

    // =========================================================================
    // 1. 迁移幂等性：20261221 + 连续两次执行 20261228 不报错且列/表全部存在
    // =========================================================================
    define('WEDDING_MIGRATION_USE_EXISTING_DB', true);
    define('WEDDING_MIGRATION_FORCE_APPLY', true);
    $migBase = $serverRoot . '/database/migrations/20261221_wedding_interact_shake.php';
    $migMulti = $serverRoot . '/database/migrations/20261228_wedding_interact_multigame.php';
    ob_start();
    require $migBase;
    require $migMulti;
    require $migMulti;
    ob_end_clean();

    $colGameType = $pdo->query("SHOW COLUMNS FROM `qa_order_wedding_interact_round` LIKE 'game_type'")->fetchAll();
    $colGameCfg = $pdo->query("SHOW COLUMNS FROM `qa_order_wedding_interact_round` LIKE 'game_config_json'")->fetchAll();
    $colDetail = $pdo->query("SHOW COLUMNS FROM `qa_order_wedding_interact_record` LIKE 'detail_json'")->fetchAll();
    $tblBlessing = $pdo->query("SHOW TABLES LIKE 'qa_order_wedding_interact_blessing'")->fetchAll();
    $assertTrue(!empty($colGameType), '1. 迁移幂等：round.game_type 列存在');
    $assertTrue(!empty($colGameCfg), '1. 迁移幂等：round.game_config_json 列存在');
    $assertTrue(!empty($colDetail), '1. 迁移幂等：record.detail_json 列存在');
    $assertTrue(!empty($tblBlessing), '1. 迁移幂等：order_wedding_interact_blessing 表存在');

    // 注入内存 Store + 生产 ProductionShakeRoundRepository
    $memStore = new InMemoryShakeStore();
    if (in_array('--isolated-redis', $argv, true)) {
        $redis = new Redis();
        $port = (int)getenv('PHASE0_REDIS_PORT');
        if ($port < 10240 || !$redis->connect('127.0.0.1', $port, 1)
            || $redis->get('qa:show:owner') !== (string)getenv('PHASE0_TEST_DB')
            || !preg_match('/^wedding_shake_phase0_ws_[0-9]{14}_test$/D', (string)getenv('PHASE0_TEST_DB'))) {
            throw new RuntimeException('只允许连接由本次压测启动的临时缓存');
        }
        $redis->select(14);
        $memStore = new \app\common\service\interact\RedisShakeStore($redis);
    }
    $prodRepo = new ProductionShakeRoundRepository();
    $engine = new WeddingShakeEngine($memStore, $prodRepo);
    WeddingInteractService::setRuntimeFactoryOverride(static function () use ($memStore, $prodRepo, $engine): array {
        return ['redis' => null, 'store' => $memStore, 'repo' => $prodRepo, 'engine' => $engine];
    });

    // Store 新增 4 个方法单测（含 onlyIfAbsent 语义）
    $assertSame(true, $memStore->setGameState(999, false, 'run_unit_1', ['rolling' => true, 'step' => 1]), '1. Store setGameState 成功');
    $assertSame(['rolling' => true, 'step' => 1], $memStore->getGameState(999, false, 'run_unit_1'), '1. Store getGameState 准确读回');
    $assertSame(true, $memStore->setPlayerDetail(999, false, 'run_unit_1', 'oid_a', ['hits' => 5], true), '1. Store setPlayerDetail(onlyIfAbsent=true) 首次成功');
    $assertSame(false, $memStore->setPlayerDetail(999, false, 'run_unit_1', 'oid_a', ['hits' => 99], true), '1. Store setPlayerDetail(onlyIfAbsent=true) 重复写入返回 false');
    $assertSame(['oid_a' => ['hits' => 5]], $memStore->getAllPlayerDetails(999, false, 'run_unit_1'), '1. Store getAllPlayerDetails 保持首次值不被覆盖');
    $assertSame(true, $memStore->setPlayerDetail(999, false, 'run_unit_1', 'oid_a', ['hits' => 12], false), '1. Store setPlayerDetail(onlyIfAbsent=false) 覆盖成功');
    $assertSame(['oid_a' => ['hits' => 12]], $memStore->getAllPlayerDetails(999, false, 'run_unit_1'), '1. Store getAllPlayerDetails 反映更新值');

    // =========================================================================
    // 2. M0 轮次多游戏管理
    // =========================================================================
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`) VALUES (2001, 601), (2002, 602)");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`) VALUES (20, 2001), (21, 2002)");
    $cfg = WeddingInteractService::resolveOrCreateConfigByOrderId(2001);
    $cid = (int)$cfg->id;
    WeddingInteractService::saveConfig($cid, ['join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);

    // 清空默认 3 轮，新建 3 轮不同游戏（shake / lucky_draw / red_packet_rain）
    OrderWeddingInteractRound::where('config_id', $cid)->where('is_rehearsal', 0)->delete();

    $rShake = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'shake',
        'duration_sec' => 25,
        'winner_limit' => 2,
        'prize_name' => '摇一摇礼盒',
    ]);
    $rDraw1 = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'lucky_draw',
        'duration_sec' => 99, // 无固定时长游戏应被归 0
        'winner_limit' => 2,
        'allow_repeat_winner' => 0,
        'prize_name' => '星河一等奖',
        'game_config' => ['draw_mode' => 'avatar_galaxy', 'box_count' => 9],
    ]);
    $rRain = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'red_packet_rain',
        'duration_sec' => 20,
        'winner_limit' => 2,
        'allow_repeat_winner' => 1,
        'prize_name' => '红包雨大奖',
        'game_config' => ['rain_theme' => 'wedding_candy', 'enable_bomb' => true, 'combo_threshold' => 6],
    ]);

    $assertSame('shake', $rShake['game_type'], '2. 第1轮 game_type 为 shake');
    $assertSame('第1轮摇一摇', $rShake['title'], '2. 第1轮默认标题正确');
    $assertSame(25, (int)$rShake['duration_sec'], '2. shake duration_sec 保留 25');

    $assertSame('lucky_draw', $rDraw1['game_type'], '2. 第2轮 game_type 为 lucky_draw');
    $assertSame('第2轮星河抽奖', $rDraw1['title'], '2. 第2轮默认标题正确');
    $assertSame(0, (int)$rDraw1['duration_sec'], '2. lucky_draw duration_sec 被规范化为 0');
    $assertSame('avatar_galaxy', $rDraw1['game_config']['draw_mode'] ?? '', '2. lucky_draw game_config 规范化正确');

    $assertSame('red_packet_rain', $rRain['game_type'], '2. 第3轮 game_type 为 red_packet_rain');
    $assertSame('第3轮红包雨', $rRain['title'], '2. 第3轮默认标题正确');
    $assertSame(20, (int)$rRain['duration_sec'], '2. red_packet_rain duration_sec 为 20');
    $assertSame('wedding_candy', $rRain['game_config']['rain_theme'] ?? '', '2. red_packet_rain game_config 规范化正确');

    // 非法 game_type 被拒绝
    $badGameBlocked = false;
    try {
        WeddingInteractService::saveRound($cid, ['is_rehearsal' => 0, 'game_type' => 'invalid_game_xyz']);
    } catch (Throwable $e) {
        $badGameBlocked = str_contains($e->getMessage(), '不支持的游戏类型');
    }
    $assertSame(true, $badGameBlocked, '2. 非法 game_type 被拒绝');

    // getConfigDetail 返回的 live_rounds 均携带 game_type 与 game_config
    $detail = WeddingInteractService::getConfigDetail($cid, false);
    $assertSame(3, count($detail['live_rounds']), '2. getConfigDetail 返回 3 轮正式轮次');
    $assertSame('lucky_draw', $detail['live_rounds'][1]['game_type'], '2. detail live_rounds[1].game_type 准确');
    $assertTrue(is_array($detail['live_rounds'][1]['game_config']), '2. detail live_rounds[1].game_config 为数组');

    // 切轮次后 room_meta 准确反映 game_type 与 is_untimed
    $swDraw = WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rDraw1['id']]);
    $assertSame(true, $swDraw['ok'], '2. 切换至星河抽奖轮次成功');
    $metaDraw = $memStore->getRoomMeta($cid, false);
    $assertSame('lucky_draw', $metaDraw['game_type'] ?? '', '2. 切轮次后 meta.game_type 为 lucky_draw');
    $assertSame(1, (int)($metaDraw['is_untimed'] ?? 0), '2. 切轮次后 meta.is_untimed 为 1');
    $scrDraw = WeddingInteractService::screenStateHot($cid, false);
    $assertSame('lucky_draw', $scrDraw['game_type'], '2. screenStateHot 透传 game_type=lucky_draw');

    $swRain = WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rRain['id']]);
    $assertSame(true, $swRain['ok'], '2. 切换至红包雨轮次成功');
    $metaRain = $memStore->getRoomMeta($cid, false);
    $assertSame('red_packet_rain', $metaRain['game_type'] ?? '', '2. 切轮次后 meta.game_type 为 red_packet_rain');
    $assertSame(0, (int)($metaRain['is_untimed'] ?? 1), '2. 切轮次后 meta.is_untimed 为 0');

    // =========================================================================
    // 3. G5 大屏星河抽奖（正向 + 逆向）
    // =========================================================================
    // 入场 3 位宾客
    $guestTickets = [];
    $guestOpenids = ['wx_mg_g1', 'wx_mg_g2', 'wx_mg_g3'];
    foreach ($guestOpenids as $idx => $oid) {
        $auth = WeddingInteractService::guestAuth($cid, '', $oid);
        $guestTickets[$oid] = $auth['ws_ticket'];
        $j = WeddingInteractService::guestJoin($auth['ws_ticket'], ['round_id' => (int)$rShake['id'], 'nickname' => '宾客' . ($idx + 1)]);
        $assertSame(true, (bool)($j['joined'] ?? false), "3. 宾客 {$oid} 入场成功");
    }

    // 切回抽奖第 1 轮（avatar_galaxy, winner_limit=2, allow_repeat_winner=0）
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rDraw1['id']]);

    // draw_start 进入 running（无 3.5s/3s 倒计时延迟），且进行中修改 game_type 被拒绝
    $ds1 = WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => (int)$rDraw1['id']]);
    $assertSame(true, $ds1['ok'], '3. 星河抽奖 draw_start 成功');
    $assertSame('running', $ds1['status'], '3. draw_start 立即进入 running 无倒计时卡顿');
    $assertSame(true, (bool)($ds1['game_state']['rolling'] ?? false), '3. game_state.rolling=true');
    $assertSame(3, count($ds1['draw_candidates']), '3. draw_candidates 返回 3 位脱敏宾客');
    $assertTrue(!isset($ds1['draw_candidates'][0]['openid']), '3. draw_candidates 严格脱敏不含 openid');

    // 校验无固定倒计时游戏在未来任意时间 derivePhase 仍保持 running，永不自动 draining/settling
    $runningDrawMeta = $memStore->getRoomMeta($cid, false);
    $assertSame('running', WeddingShakeEngine::derivePhase($runningDrawMeta, WeddingInteractService::nowMs() + 3600000), '3. untimed 轮次 1 小时后仍保持 running');

    // 进行中轮次尝试修改 game_type -> 必须拒绝
    $editActiveBlocked = false;
    try {
        WeddingInteractService::saveRound($cid, [
            'id' => (int)$rDraw1['id'],
            'game_type' => 'shake',
        ]);
    } catch (Throwable $e) {
        $editActiveBlocked = str_contains($e->getMessage(), '仅待开赛轮次允许编辑');
    }
    $assertSame(true, $editActiveBlocked, '3. 进行中轮次试图修改 game_type 被拒绝');

    // 候奖集福气 bless_tap
    $blessRes = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], [
        'game_type' => 'lucky_draw',
        'action' => 'bless_tap',
    ]);
    $assertSame(true, $blessRes['ok'], '3. 宾客 bless_tap 轻量互动成功');

    // draw_pick 抽出 2 名中奖者
    $dp1 = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => (int)$rDraw1['id']]);
    $assertSame(true, $dp1['ok'], '3. 第1轮星河抽奖 draw_pick 成功');
    $assertSame('finished', $dp1['status'], '3. draw_pick 后轮次终态 finished');
    $assertSame(2, (int)$dp1['winner_count'], '3. 精确抽出 winner_limit=2 名中奖者');
    $assertSame(2, count($dp1['top_snapshot']['winners'] ?? []), '3. top_snapshot.winners 为 2 人');
    $assertTrue(!isset($dp1['top_snapshot']['winners'][0]['claim_code']), '3. 公开 top_snapshot 不泄漏 claim_code');
    $assertTrue(!isset($dp1['top_snapshot']['winners'][0]['openid']), '3. 公开 top_snapshot 不泄漏 openid');

    $r1Recs = OrderWeddingInteractRecord::where('round_id', (int)$rDraw1['id'])->select()->toArray();
    $assertSame(2, count($r1Recs), '3. DB 落库 2 条中奖记录');
    $r1WinnerOpenids = array_column($r1Recs, 'openid');
    $r1Codes = array_column($r1Recs, 'claim_code');
    $assertSame(2, count(array_unique($r1Codes)), '3. 2 位中奖者领奖码唯一不重复');
    $assertSame(4, strlen((string)$r1Codes[0]), '3. 领奖码为 4 位');

    // guestStateHot 验证中奖者立即可见自己的 claim_code，未中奖者无 claim_code
    $winnerOid = $r1WinnerOpenids[0];
    $winnerCode = (string)$r1Codes[0];
    $gsWinner = WeddingInteractService::guestStateHot($guestTickets[$winnerOid]);
    $assertSame('finished', $gsWinner['status'], '3. 中奖者 guestState 状态为 finished');
    $assertSame(1, (int)$gsWinner['is_winner'], '3. 中奖者 guestState.is_winner=1');
    $assertSame($winnerCode, (string)$gsWinner['claim_code'], '3. 中奖者 guestState 立即返回领奖码');
    $assertSame('星河一等奖', (string)$gsWinner['prize_name'], '3. 中奖者 guestState 返回奖品名');

    $loserOpenids = array_values(array_diff($guestOpenids, $r1WinnerOpenids));
    $assertSame(1, count($loserOpenids), '3. 剩余 1 位未中奖宾客');
    $gsLoser = WeddingInteractService::guestStateHot($guestTickets[$loserOpenids[0]]);
    $assertSame(0, (int)($gsLoser['is_winner'] ?? 0), '3. 未中奖宾客 is_winner=0');
    $assertSame('', (string)($gsLoser['claim_code'] ?? ''), '3. 未中奖宾客无领奖码');

    // 核销码原子核销 + 二次核销报错
    $v1 = WeddingInteractService::verifyPrizeClaim($cid, false, $winnerCode, 'staff', 88);
    $assertSame(true, $v1['ok'], '3. 星河抽奖领奖码首次核销成功');
    $v2 = WeddingInteractService::verifyPrizeClaim($cid, false, $winnerCode, 'staff', 88);
    $assertSame(false, $v2['ok'], '3. 星河抽奖领奖码二次核销失败');
    $assertSame('ALREADY_VERIFIED', $v2['code'], '3. 二次核销返回 ALREADY_VERIFIED');

    // 并发/重复连点 draw_pick 幂等校验
    $dp1Replay = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => (int)$rDraw1['id']]);
    $assertSame(true, $dp1Replay['ok'], '3. 已完成轮次重复 draw_pick 幂等返回 ok=true');
    $assertSame('ALREADY_FINISHED', $dp1Replay['code'], '3. 重复 draw_pick 返回 ALREADY_FINISHED');
    $assertSame(true, (bool)($dp1Replay['idempotent'] ?? false), '3. 重复 draw_pick 标记 idempotent=true');
    $assertSame(2, (int)OrderWeddingInteractRecord::where('round_id', (int)$rDraw1['id'])->count(), '3. 重复 draw_pick 绝不新增记录或双发领奖码');

    // 防重复中奖 + 候选人数不足安全降级：第 2 轮抽奖 allow_repeat_winner=0, winner_limit=3，但仅剩 1 位未中奖者
    $rDraw2 = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'lucky_draw',
        'winner_limit' => 3,
        'allow_repeat_winner' => 0,
        'prize_name' => '星河幸运奖',
        'game_config' => ['draw_mode' => 'avatar_galaxy'],
    ]);
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rDraw2['id']]);
    WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => (int)$rDraw2['id']]);
    $dp2 = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => (int)$rDraw2['id']]);
    $assertSame(true, $dp2['ok'], '3. 候选不足(1<3)安全降级抽签成功不报错');
    $assertSame(1, (int)$dp2['winner_count'], '3. 安全抽出仅剩的 1 人');
    $r2Recs = OrderWeddingInteractRecord::where('round_id', (int)$rDraw2['id'])->select()->toArray();
    $assertSame(1, count($r2Recs), '3. 第2轮 DB 仅落库 1 条');
    $assertSame($loserOpenids[0], (string)$r2Recs[0]['openid'], '3. 防重复中奖：绝不抽中第1轮已中奖者，必为剩余未中奖者');

    // 候选池彻底耗尽时抛出友好异常
    $rDraw3Empty = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'lucky_draw',
        'winner_limit' => 1,
        'allow_repeat_winner' => 0,
        'game_config' => ['draw_mode' => 'avatar_galaxy'],
    ]);
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rDraw3Empty['id']]);
    $emptyPoolThrown = false;
    try {
        WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => (int)$rDraw3Empty['id']]);
    } catch (Throwable $e) {
        $emptyPoolThrown = str_contains($e->getMessage(), '暂无可中奖的候选宾客');
    }
    $assertSame(true, $emptyPoolThrown, '3. 候选池为空抛出友好异常');

    // 桌号模式 (table_no)：在全新的 0 宾客房间也能开奖，排除 [1,2,3] 全部落在 [4..10] 且不重复
    $cfgZero = WeddingInteractService::resolveOrCreateConfigByOrderId(2002);
    $cidZero = (int)$cfgZero->id;
    $rTable = WeddingInteractService::saveRound($cidZero, [
        'is_rehearsal' => 0,
        'game_type' => 'lucky_draw',
        'winner_limit' => 3,
        'prize_name' => '幸运整桌奖',
        'game_config' => [
            'draw_mode' => 'table_no',
            'table_count' => 10,
            'exclude_table_nos' => [1, 2, 3],
        ],
    ]);
    WeddingInteractService::controlAction($cidZero, 'switch_round', ['round_id' => (int)$rTable['id']]);
    $dsTable = WeddingInteractService::controlAction($cidZero, 'draw_start', ['round_id' => (int)$rTable['id']]);
    $assertSame(true, $dsTable['ok'], '3. 桌号模式 0 宾客允许 draw_start');
    $dpTable = WeddingInteractService::controlAction($cidZero, 'draw_pick', ['round_id' => (int)$rTable['id']]);
    $assertSame(true, $dpTable['ok'], '3. 桌号模式 0 宾客允许 draw_pick');
    $winningTables = (array)($dpTable['top_snapshot']['winning_tables'] ?? []);
    $assertSame('table_no', (string)($dpTable['top_snapshot']['draw_mode'] ?? ''), '3. 桌号模式 draw_mode=table_no');
    $assertSame(3, count($winningTables), '3. 桌号模式抽出 3 个幸运桌号');
    $assertSame(3, count(array_unique($winningTables)), '3. 幸运桌号互不重复');
    foreach ($winningTables as $tNo) {
        $assertTrue($tNo >= 4 && $tNo <= 10, "3. 幸运桌号 {$tNo} 在 [4..10] 且排除了 [1,2,3]");
    }

    // 盲盒模式 (blind_box)：draw_start -> draw_pick -> draw_open_box 去重与越界拦截
    $rBlind = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'lucky_draw',
        'winner_limit' => 2,
        'allow_repeat_winner' => 1,
        'prize_name' => '盲盒惊喜奖',
        'game_config' => ['draw_mode' => 'blind_box', 'box_count' => 6],
    ]);
    // 先把刚才候选池耗尽停在 running/waiting 的空轮次作废或切走
    $r3Row = OrderWeddingInteractRound::find((int)$rDraw3Empty['id']);
    if ($r3Row && in_array((string)$r3Row->status, ['preparing', 'countdown', 'running'], true)) {
        WeddingInteractService::controlAction($cid, 'cancel', ['round_id' => (int)$rDraw3Empty['id']]);
    }
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => (int)$rBlind['id']]);
    WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => (int)$rBlind['id']]);
    $dpBlind = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => (int)$rBlind['id']]);
    $assertSame(true, $dpBlind['ok'], '3. 盲盒模式 draw_pick 成功');
    $assertSame('blind_box', (string)($dpBlind['top_snapshot']['draw_mode'] ?? ''), '3. 盲盒模式 draw_mode=blind_box');
    $assertSame(6, (int)($dpBlind['top_snapshot']['box_count'] ?? 0), '3. 盲盒模式 box_count=6');

    $ob1 = WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => (int)$rBlind['id'], 'box_index' => 2]);
    $assertSame([2], $ob1['opened_boxes'], '3. 翻开盲盒 2 记录正确');
    $ob2 = WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => (int)$rBlind['id'], 'box_index' => 5]);
    $assertSame([2, 5], $ob2['opened_boxes'], '3. 翻开盲盒 5 追加正确');
    $obDup = WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => (int)$rBlind['id'], 'box_index' => 2]);
    $assertSame([2, 5], $obDup['opened_boxes'], '3. 重复翻开盲盒 2 自动去重');

    $scrBlind = WeddingInteractService::screenStateHot($cid, false);
    $assertSame([2, 5], $scrBlind['game_state']['opened_boxes'] ?? [], '3. screenStateHot 实时透传 opened_boxes');

    $badBoxThrown = false;
    try {
        WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => (int)$rBlind['id'], 'box_index' => 99]);
    } catch (Throwable $e) {
        $badBoxThrown = str_contains($e->getMessage(), '超出范围');
    }
    $assertSame(true, $badBoxThrown, '3. 越界盲盒序号被拦截');

    // =========================================================================
    // 4. G1 红包雨 / 喜糖雨（正向 + 逆向限速 + 结算明细落库）
    // =========================================================================
    $rainId = (int)$rRain['id'];
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => $rainId]);

    // 逆向：红包雨 0 人报名开赛被拒绝
    $zeroRainStart = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rainId]);
    $assertSame(false, (bool)($zeroRainStart['ok'] ?? true), '4. 红包雨 0 人开赛被拒');
    $assertSame('NO_PARTICIPANTS', (string)($zeroRainStart['code'] ?? ''), '4. 红包雨 0 人开赛返回 NO_PARTICIPANTS');

    // 2 位宾客报名参加红包雨
    $jr1 = WeddingInteractService::guestJoin($guestTickets['wx_mg_g1'], ['round_id' => $rainId]);
    $jr2 = WeddingInteractService::guestJoin($guestTickets['wx_mg_g2'], ['round_id' => $rainId]);
    $assertSame(true, (bool)($jr1['joined'] ?? false), '4. 宾客1报名红包雨成功');
    $assertSame(true, (bool)($jr2['joined'] ?? false), '4. 宾客2报名红包雨成功');

    // 使用确定性时间戳开赛，便于精准检验限速钳制与窗口推进
    $T0 = WeddingInteractService::nowMs() - 12000; // 让 round_start_ms 刚好落在当前时刻附近
    $metaBeforeRain = $memStore->getRoomMeta($cid, false);
    $stRain = $engine->startRound($cid, false, $rainId, (int)$metaBeforeRain['state_rev'], $T0, 'run_rain_live_1');
    $assertSame(true, $stRain['ok'], '4. 红包雨两阶段开赛成功');
    $assertSame('red_packet_rain', (string)($stRain['meta']['game_type'] ?? ''), '4. 红包雨 meta.game_type 正确');

    $rainStartMs = (int)$stRain['meta']['round_start_ms'];
    $rainEndMs = (int)$stRain['meta']['round_end_ms'];
    $rainSettleMs = (int)$stRain['meta']['settle_at_ms'];
    $assertSame(20000, $rainEndMs - $rainStartMs, '4. 红包雨比赛窗口严格为 20s');

    // 宾客 1 通过 guestGameAction('rain_report') 正常上报
    $rep1 = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], [
        'game_type' => 'red_packet_rain',
        'action' => 'rain_report',
        'round_id' => $rainId,
        'run_instance_id' => 'run_rain_live_1',
        'score' => 88,
        'hit_count' => 24,
        'jackpot_count' => 2,
        'bomb_count' => 1,
        'max_combo' => 11,
        'just_hit_jackpot' => true,
        'bonus' => 30,
        'is_final' => false,
    ]);
    $assertSame(true, (bool)($rep1['accepted'] ?? false), '4. 宾客1红包雨上报被接受');
    $assertSame('red_packet_rain', (string)($rep1['game_type'] ?? ''), '4. 宾客1返回 game_type=red_packet_rain');
    $assertTrue((int)$rep1['confirmed_count'] > 0 && (int)$rep1['confirmed_count'] <= 88, '4. 宾客1确认分值有效');

    // 逆向：外挂单秒突击上报 score=9999，通过 Handler 直接注入开赛后 1 秒时刻，验证被限速钳制（<= ceil(1*45)+2 = 47）
    $rainHandler = InteractGameRegistry::getHandler('red_packet_rain');
    $assertTrue($rainHandler !== null, '4. RedPacketRainGameHandler 已注册');
    $cheatRes = $rainHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g2',
        'round_id' => $rainId,
        'run_instance_id' => 'run_rain_live_1',
        'now_ms' => $rainStartMs + 1000,
        'rt' => ['redis' => null, 'store' => $memStore, 'repo' => $prodRepo, 'engine' => $engine],
    ], 'rain_report', [
        'score' => 9999,
        'hit_count' => 50,
        'jackpot_count' => 1,
        'bomb_count' => 0,
        'max_combo' => 15,
        'is_final' => false,
    ]);
    $assertSame(true, (bool)($cheatRes['accepted'] ?? false), '4. 外挂突击包走原子钳制流程');
    $assertTrue((int)$cheatRes['confirmed_count'] <= 47, '4. 限速防外挂：开赛1秒突击 9999 被钳制在 47 分以内 (actual=' . (int)$cheatRes['confirmed_count'] . ')');
    $assertTrue((int)$cheatRes['confirmed_count'] < 9999, '4. 限速防外挂：绝不可接受 9999');

    // 终值上报：宾客1在接近结束时发送终值 160，宾客2发送终值（仍保持较低分）
    $final1 = $rainHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g1',
        'round_id' => $rainId,
        'run_instance_id' => 'run_rain_live_1',
        'now_ms' => $rainEndMs - 100,
        'rt' => ['redis' => null, 'store' => $memStore, 'repo' => $prodRepo, 'engine' => $engine],
    ], 'rain_report', [
        'score' => 160,
        'hit_count' => 42,
        'jackpot_count' => 3,
        'bomb_count' => 1,
        'max_combo' => 14,
        'is_final' => true,
    ]);
    $assertSame(true, (bool)($final1['final_ack'] ?? false), '4. 宾客1终值确认成功');

    // 结算红包雨轮次
    $settledRain = $engine->settleRound($rainId, $rainSettleMs);
    $assertSame(true, (bool)($settledRain['ok'] ?? false), '4. 红包雨结算成功');
    $assertSame('red_packet_rain', (string)($settledRain['top_snapshot']['game_type'] ?? ''), '4. 结算 top_snapshot.game_type=red_packet_rain');
    $assertTrue(!empty($settledRain['top_snapshot']['winners'][0]['detail']), '4. 结算 winners 附带命中明细 detail');
    $assertSame(42, (int)($settledRain['top_snapshot']['winners'][0]['detail']['hit_count'] ?? 0), '4. 结算 winners[0].detail.hit_count=42');

    // 验证 DB record.detail_json 落库与 listRecords 完整解码
    $rainRecRow = OrderWeddingInteractRecord::where('round_id', $rainId)->where('openid', 'wx_mg_g1')->find();
    $assertTrue($rainRecRow !== null, '4. 宾客1红包雨成绩记录已落库');
    $decodedDetail = json_decode((string)$rainRecRow->detail_json, true);
    $assertSame(42, (int)($decodedDetail['hit_count'] ?? 0), '4. DB record.detail_json.hit_count=42');
    $assertSame(3, (int)($decodedDetail['jackpot_count'] ?? 0), '4. DB record.detail_json.jackpot_count=3');
    $assertSame(14, (int)($decodedDetail['max_combo'] ?? 0), '4. DB record.detail_json.max_combo=14');

    $listRes = WeddingInteractService::listRecords($cid, ['round_id' => $rainId, 'is_rehearsal' => 0]);
    $assertSame(2, (int)$listRes['total'], '4. listRecords 返回 2 条红包雨成绩');
    $assertSame('red_packet_rain', (string)($listRes['lists'][0]['game_type'] ?? ''), '4. listRecords 附带 game_type');
    $assertSame('第3轮红包雨', (string)($listRes['lists'][0]['round_title'] ?? ''), '4. listRecords 附带 round_title');
    $assertSame('红包雨大奖', (string)($listRes['lists'][0]['prize_name'] ?? ''), '4. listRecords 附带 prize_name');
    $assertSame(42, (int)($listRes['lists'][0]['detail']['hit_count'] ?? 0), '4. listRecords 附带解码后的 detail');

    // =========================================================================
    // 5. 彩排隔离：彩排场抽奖 + 红包雨 + 祝福数据经 clearRehearsal 清理后正式场 0 影响
    // =========================================================================
    $liveRecCountBefore = (int)OrderWeddingInteractRecord::where('config_id', $cid)->where('is_rehearsal', 0)->count();
    $liveRoundCountBefore = (int)OrderWeddingInteractRound::where('config_id', $cid)->where('is_rehearsal', 0)->count();
    $liveCodesBefore = OrderWeddingInteractRecord::where('config_id', $cid)
        ->where('is_rehearsal', 0)
        ->where('is_winner', 1)
        ->order('id', 'asc')
        ->column('claim_code');

    WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_REHEARSAL);
    $authReh1 = WeddingInteractService::guestAuth($cid, '', 'wx_mg_g1');
    $rehDraw = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 1,
        'game_type' => 'lucky_draw',
        'winner_limit' => 1,
        'prize_name' => '彩排抽奖测试',
        'game_config' => ['draw_mode' => 'avatar_galaxy'],
    ]);
    WeddingInteractService::guestJoin($authReh1['ws_ticket'], ['round_id' => (int)$rehDraw['id']]);
    WeddingInteractService::controlAction($cid, 'switch_round', ['is_rehearsal' => 1, 'round_id' => (int)$rehDraw['id']]);
    $rehDs = WeddingInteractService::controlAction($cid, 'draw_start', ['is_rehearsal' => 1, 'round_id' => (int)$rehDraw['id']]);
    $rehRunId = (string)$rehDs['run_instance_id'];
    $rehDp = WeddingInteractService::controlAction($cid, 'draw_pick', ['is_rehearsal' => 1, 'round_id' => (int)$rehDraw['id']]);
    $assertSame(true, $rehDp['ok'], '5. 彩排场星河抽奖完成');
    $assertTrue($memStore->getGameState($cid, true, $rehRunId) !== null, '5. 彩排场 game_state 存在');

    // 插入 1 条彩排祝福记录 + 1 条正式祝福记录，验证 clearRehearsal 只清彩排不清正式
    Db::name('order_wedding_interact_blessing')->insertAll([
        [
            'config_id' => $cid,
            'is_rehearsal' => 1,
            'round_id' => (int)$rehDraw['id'],
            'openid' => 'wx_mg_g1',
            'guest_id' => 1,
            'content' => '彩排测试祝福',
            'create_time' => time(),
            'update_time' => time(),
        ],
        [
            'config_id' => $cid,
            'is_rehearsal' => 0,
            'round_id' => (int)$rDraw1['id'],
            'openid' => 'wx_mg_g1',
            'guest_id' => 1,
            'content' => '正式祝福百年好合',
            'create_time' => time(),
            'update_time' => time(),
        ],
    ]);

    WeddingInteractService::clearRehearsal($cid);

    $assertSame(0, (int)OrderWeddingInteractRecord::where('config_id', $cid)->where('is_rehearsal', 1)->count(), '5. clearRehearsal 清空彩排中奖记录');
    $assertSame(0, (int)Db::name('order_wedding_interact_blessing')->where('config_id', $cid)->where('is_rehearsal', 1)->count(), '5. clearRehearsal 清空彩排祝福记录');
    $assertSame(1, (int)Db::name('order_wedding_interact_blessing')->where('config_id', $cid)->where('is_rehearsal', 0)->count(), '5. clearRehearsal 保留正式场祝福记录');
    $assertSame(null, $memStore->getGameState($cid, true, $rehRunId), '5. clearRehearsal 清空彩排内存 game_state 无泄漏');

    $liveRecCountAfter = (int)OrderWeddingInteractRecord::where('config_id', $cid)->where('is_rehearsal', 0)->count();
    $liveRoundCountAfter = (int)OrderWeddingInteractRound::where('config_id', $cid)->where('is_rehearsal', 0)->count();
    $liveCodesAfter = OrderWeddingInteractRecord::where('config_id', $cid)
        ->where('is_rehearsal', 0)
        ->where('is_winner', 1)
        ->order('id', 'asc')
        ->column('claim_code');

    $assertSame($liveRecCountBefore, $liveRecCountAfter, '5. 正式场记录数 0 影响');
    $assertSame($liveRoundCountBefore, $liveRoundCountAfter, '5. 正式场轮次数 0 影响');
    $assertSame($liveCodesBefore, $liveCodesAfter, '5. 正式场领奖码 0 影响');

    // 切回正式模式继续 M2 & M3 完整正向 + 逆向测试
    WeddingInteractService::switchMode($cid, OrderWeddingInteractConfig::MODE_LIVE);

    // =========================================================================
    // 6. M2 · G3 13.14 秒心动卡点（精准定格 + 二次定格拦截 + 时钟防作弊校准 + 结算明细）
    // =========================================================================
    $rHb = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'heartbeat_stop',
        'winner_limit' => 2,
        'allow_repeat_winner' => 1,
        'prize_name' => '心动默契大奖',
        'game_config' => [
            'target_ms' => 13140,
            'blind_after_ms' => 3000,
            'max_window_ms' => 21140,
        ],
    ]);
    $hbRoundId = (int)$rHb['id'];
    $assertSame('heartbeat_stop', $rHb['game_type'], '6. 心动卡点 game_type 正确');
    $assertSame(22, (int)$rHb['duration_sec'], '6. 心动卡点 duration_sec 自动按 ceil(21140/1000)=22');

    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => $hbRoundId]);
    foreach ($guestOpenids as $oid) {
        $jh = WeddingInteractService::guestJoin($guestTickets[$oid], ['round_id' => $hbRoundId]);
        $assertSame(true, (bool)($jh['joined'] ?? false), "6. 宾客 {$oid} 报名心动卡点成功");
    }

    $hbMetaBefore = $memStore->getRoomMeta($cid, false);
    $hbT0 = WeddingInteractService::nowMs() - 25000;
    $stHb = $engine->startRound($cid, false, $hbRoundId, (int)$hbMetaBefore['state_rev'], $hbT0, 'run_hb_live_1');
    $assertSame(true, $stHb['ok'], '6. 心动卡点开赛成功');
    $hbStartMs = (int)$stHb['meta']['round_start_ms'];
    $hbSettleMs = (int)$stHb['meta']['settle_at_ms'];

    $hbHandler = InteractGameRegistry::getHandler('heartbeat_stop');
    $assertTrue($hbHandler !== null, '6. HeartbeatStopGameHandler 已注册');
    $rtArr = ['redis' => null, 'store' => $memStore, 'repo' => $prodRepo, 'engine' => $engine];

    // 宾客 1：精准定格（服务端 13155ms，客户端报 13148ms，偏差 7ms <= 600ms 采信客户端）
    $hbRes1 = $hbHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g1',
        'round_id' => $hbRoundId,
        'run_instance_id' => 'run_hb_live_1',
        'now_ms' => $hbStartMs + 13155,
        'rt' => $rtArr,
    ], 'heartbeat_stop', ['elapsed_ms' => 13148]);
    $assertSame(true, (bool)($hbRes1['accepted'] ?? false), '6. 宾客1首次定格成功');
    $assertSame(999992, (int)($hbRes1['confirmed_count'] ?? 0), '6. 宾客1排序分精确为 1000000 - 8 = 999992（不被 CPS 误拦）');
    $assertSame(13148, (int)($hbRes1['detail']['elapsed_ms'] ?? 0), '6. 600ms 内采信客户端 elapsed_ms');
    $assertSame(8, (int)($hbRes1['detail']['diff_ms'] ?? -1), '6. 误差 diff_ms=8');
    $assertSame(true, (bool)($hbRes1['detail']['is_perfect'] ?? false), '6. 误差<=20ms 判定 is_perfect=true');
    $assertSame(false, (bool)($hbRes1['detail']['server_calibrated'] ?? true), '6. 正常网络抖动不触发服务端强制校准');

    // 逆向：宾客 1 试图二次定格刷 0 误差 -> 必须被拒绝并返回首次定格成绩
    $hbRes1Retry = $hbHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g1',
        'round_id' => $hbRoundId,
        'run_instance_id' => 'run_hb_live_1',
        'now_ms' => $hbStartMs + 13200,
        'rt' => $rtArr,
    ], 'stop', ['elapsed_ms' => 13140]);
    $assertSame(false, (bool)($hbRes1Retry['accepted'] ?? true), '6. 逆向：二次定格必须被拒绝');
    $assertSame('ALREADY_STOPPED', (string)($hbRes1Retry['code'] ?? ''), '6. 逆向：二次定格返回 ALREADY_STOPPED');
    $assertSame(true, (bool)($hbRes1Retry['already_stopped'] ?? false), '6. 逆向：already_stopped=true');
    $assertSame(13148, (int)($hbRes1Retry['detail']['elapsed_ms'] ?? 0), '6. 逆向：二次定格返回原首次 detail 不被覆盖');
    $assertSame(999992, (int)($hbRes1Retry['confirmed_count'] ?? 0), '6. 逆向：二次定格确认分维持首次值');

    // 逆向：宾客 2 篡改客户端 elapsed_ms=13140（服务端真实耗时 16500ms，偏差 3360ms > 600ms）
    $hbRes2Cheat = $hbHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g2',
        'round_id' => $hbRoundId,
        'run_instance_id' => 'run_hb_live_1',
        'now_ms' => $hbStartMs + 16500,
        'rt' => $rtArr,
    ], 'heartbeat_stop', ['elapsed_ms' => 13140]);
    $assertSame(true, (bool)($hbRes2Cheat['accepted'] ?? false), '6. 宾客2篡改包被服务端校准落盘');
    $assertSame(true, (bool)($hbRes2Cheat['detail']['server_calibrated'] ?? false), '6. 偏差>600ms 触发服务端强制校准 server_calibrated=true');
    $assertSame(16500, (int)($hbRes2Cheat['detail']['elapsed_ms'] ?? 0), '6. 强制采用服务端真实 elapsed_ms=16500');
    $assertSame(3360, (int)($hbRes2Cheat['detail']['diff_ms'] ?? 0), '6. 校准后误差 diff_ms=3360');
    $assertSame(996640, (int)($hbRes2Cheat['confirmed_count'] ?? 0), '6. 校准后分值 996640');

    // 宾客 3：较准定格（diff_ms=250, score=999750）
    $hbRes3 = $hbHandler->handleGuestAction([
        'config_id' => $cid,
        'is_rehearsal' => false,
        'openid' => 'wx_mg_g3',
        'round_id' => $hbRoundId,
        'run_instance_id' => 'run_hb_live_1',
        'now_ms' => $hbStartMs + 13400,
        'rt' => $rtArr,
    ], 'heartbeat_stop', ['elapsed_ms' => 13390]);
    $assertSame(999750, (int)($hbRes3['confirmed_count'] ?? 0), '6. 宾客3分值 999750');

    // 结算验证：误差最小排名第 1（g1 > g3 > g2），明细写入 detail_json
    $settledHb = $engine->settleRound($hbRoundId, $hbSettleMs);
    $assertSame(true, (bool)($settledHb['ok'] ?? false), '6. 心动卡点结算成功');
    $assertSame('heartbeat_stop', (string)($settledHb['top_snapshot']['game_type'] ?? ''), '6. 心动卡点 top_snapshot.game_type 准确');
    $assertSame(2, count($settledHb['top_snapshot']['winners'] ?? []), '6. 心动卡点决出 2 位获奖者');
    $assertSame(999992, (int)($settledHb['top_snapshot']['winners'][0]['score'] ?? 0), '6. 第1名为误差最小的宾客1');
    $assertSame(999750, (int)($settledHb['top_snapshot']['winners'][1]['score'] ?? 0), '6. 第2名为宾客3');

    $hbRec1 = OrderWeddingInteractRecord::where('round_id', $hbRoundId)->where('openid', 'wx_mg_g1')->find();
    $hbRec2 = OrderWeddingInteractRecord::where('round_id', $hbRoundId)->where('openid', 'wx_mg_g2')->find();
    $hbD1 = json_decode((string)$hbRec1->detail_json, true);
    $hbD2 = json_decode((string)$hbRec2->detail_json, true);
    $assertSame(8, (int)($hbD1['diff_ms'] ?? -1), '6. DB detail_json 准确保存宾客1误差');
    $assertSame(true, (bool)($hbD1['is_perfect'] ?? false), '6. DB detail_json 保存 is_perfect');
    $assertSame(true, (bool)($hbD2['server_calibrated'] ?? false), '6. DB detail_json 记录宾客2服务端校准标记');
    $assertSame(0, (int)$hbRec2->is_winner, '6. 被校准的宾客2排名第3未中奖');

    // =========================================================================
    // 7. M2 · G8 全场猜拳大逃杀（淘汰 + 淘汰者禁出招 + 防全灭复活 + 自动终局发码 + 零 openid 泄漏）
    // =========================================================================
    $rRps = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'rps_knockout',
        'winner_limit' => 1,
        'allow_repeat_winner' => 1,
        'prize_name' => '猜拳拳王大奖',
        'game_config' => [
            'choice_sec' => 8,
            'advance_rule' => 'win_only',
            'max_sub_rounds' => 6,
            'host_mode' => 'manual',
        ],
    ]);
    $rpsRoundId = (int)$rRps['id'];
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => $rpsRoundId]);

    $rpsStart = WeddingInteractService::controlAction($cid, 'rps_start', ['round_id' => $rpsRoundId]);
    $assertSame(true, (bool)($rpsStart['ok'] ?? false), '7. 猜拳大逃杀 rps_start 成功');
    $assertSame(1, (int)($rpsStart['game_state']['sub_round_no'] ?? 0), '7. 第1小局开启');
    $assertSame('choosing', (string)($rpsStart['game_state']['sub_phase'] ?? ''), '7. 子状态为 choosing');
    $assertSame(3, (int)($rpsStart['game_state']['survivor_count'] ?? 0), '7. 初始幸存者 3 人');

    // 硬性安全审计：对外 screenState 与 guestState 严禁包含原始 openid
    $scrRps = WeddingInteractService::screenStateHot($cid, false);
    $scrRpsJson = (string)json_encode($scrRps, JSON_UNESCAPED_UNICODE);
    foreach ($guestOpenids as $oid) {
        $assertTrue(!str_contains($scrRpsJson, $oid), "7. 安全审计：screenState 严禁泄漏原始 openid ({$oid})");
    }
    $assertTrue(!isset($scrRps['game_state']['survivors']), '7. 安全审计：screenState 不含原始 survivors openid 数组');
    $assertTrue(!isset($scrRps['game_state']['choices']), '7. 安全审计：screenState 不含原始 choices map');
    $assertSame(3, (int)($scrRps['game_state']['survivor_count'] ?? 0), '7. screenState 透传 survivor_count=3');

    $gsRps1 = WeddingInteractService::guestStateHot($guestTickets['wx_mg_g1']);
    $gsRps1Json = (string)json_encode($gsRps1, JSON_UNESCAPED_UNICODE);
    foreach ($guestOpenids as $oid) {
        $assertTrue(!str_contains($gsRps1Json, $oid), "7. 安全审计：guestState 严禁泄漏原始 openid ({$oid})");
    }
    $assertSame('survivor', (string)($gsRps1['game_state']['my_status'] ?? ''), '7. 宾客1 guestState 显示 my_status=survivor');

    // 第 1 小局盲选：先仅 g1/g2 出招，主持人提前点出拳 -> 只能暗锁 pending_host_move，绝不能提前结算！
    $c1 = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'rock']);
    $c2 = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'rock']);
    $assertSame(true, (bool)($c1['accepted'] ?? false) && (bool)($c2['accepted'] ?? false), '7. 第1小局2位宾客先行出招成功');

    $hm1Locked = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rpsRoundId, 'move' => 'scissors']);
    $assertSame(true, (bool)($hm1Locked['ok'] ?? false), '7. 倒计时内主持点出拳成功暗锁');
    $assertSame('HOST_MOVE_LOCKED', (string)($hm1Locked['code'] ?? ''), '7. 倒计时内主持点出拳返回 HOST_MOVE_LOCKED');
    $assertSame(true, (bool)($hm1Locked['deferred'] ?? false), '7. 倒计时内主持点出拳不提前结算 (deferred=true)');
    $assertSame('choosing', (string)($hm1Locked['game_state']['sub_phase'] ?? ''), '7. 暗锁后仍保持 choosing');
    $assertSame('', (string)($hm1Locked['game_state']['host_move'] ?? ''), '7. 暗锁期间对外绝不泄露 host_move');
    $assertSame(true, (bool)($hm1Locked['game_state']['host_move_locked'] ?? false), '7. 暗锁状态标志 host_move_locked=true');

    // 暗锁后 g3 仍可在倒计时结束前出招，绝不被提前判超时淘汰
    $c3 = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'paper']);
    $assertSame(true, (bool)($c3['accepted'] ?? false), '7. 主持暗锁后第3位宾客仍可在倒计时内正常出招');

    // 倒计时截止后自动开牌（按暗锁 scissors 结算 -> g1/g2 晋级，g3 淘汰）
    $rpsRunId = (string)($rpsStart['run_instance_id'] ?? '');
    $expireRpsSub = static function (string $runId) use ($memStore, $cid): void {
        $st = $memStore->getGameState($cid, false, $runId);
        if (is_array($st)) {
            $st['choice_end_ms'] = WeddingInteractService::nowMs() - 1;
            $memStore->setGameState($cid, false, $runId, $st);
        }
    };
    $expireRpsSub($rpsRunId);
    $hm1 = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rpsRoundId, 'sub_round_no' => 1, 'auto_reveal' => 1]);
    $assertSame(true, (bool)($hm1['ok'] ?? false), '7. 第1小局倒计时结束后自动按暗锁 scissors 开牌成功');
    $assertSame('scissors', (string)($hm1['host_move'] ?? ''), '7. 自动开牌使用暗锁的 scissors');
    $hm1Dup = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rpsRoundId, 'sub_round_no' => 1, 'auto_reveal' => 1]);
    $assertSame('ALREADY_REVEALED', (string)($hm1Dup['code'] ?? ''), '7. 双端并发 auto_reveal 幂等返回 ALREADY_REVEALED');
    $assertSame(false, (bool)($hm1['revived'] ?? true), '7. 第1小局未触发复活');
    $assertSame(2, (int)($hm1['game_state']['survivor_count'] ?? 0), '7. 第1小局后幸存 2 人');
    $assertSame(1, (int)($hm1['game_state']['last_result']['eliminated_count'] ?? 0), '7. 第1小局淘汰 1 人');
    $assertSame('revealing', (string)($hm1['game_state']['sub_phase'] ?? ''), '7. 幸存>winner_limit 进入 revealing');

    // 开启第 2 小局
    $sub2 = WeddingInteractService::controlAction($cid, 'rps_next_sub', ['round_id' => $rpsRoundId]);
    $assertSame(2, (int)($sub2['game_state']['sub_round_no'] ?? 0), '7. 开启第2小局');

    // 逆向：已淘汰的宾客 3 再次出招 -> 必须被拒绝 (ALREADY_ELIMINATED)
    $elimChoice = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], [
        'game_type' => 'rps_knockout',
        'action' => 'rps_choice',
        'move' => 'rock',
    ]);
    $assertSame(false, (bool)($elimChoice['accepted'] ?? true), '7. 逆向：淘汰者再次出招必须被拒绝');
    $assertSame('ALREADY_ELIMINATED', (string)($elimChoice['code'] ?? ''), '7. 逆向：返回 ALREADY_ELIMINATED');

    // 淘汰观战席发预设喝彩
    $cheerRes = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], [
        'game_type' => 'rps_knockout',
        'action' => 'rps_cheer',
        'phrase_index' => 2,
    ]);
    $assertSame(true, (bool)($cheerRes['accepted'] ?? false), '7. 观战席喝彩成功');
    $assertSame('新人手下留情！', (string)($cheerRes['phrase'] ?? ''), '7. 喝彩严格映射白名单预设短语');

    // 逆向：全员淘汰触发防全灭复活保护（g1/g2 都出 scissors，新人出 rock -> 全输）
    WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'scissors']);
    WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'scissors']);
    $expireRpsSub($rpsRunId);
    $hm2Revive = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rpsRoundId, 'move' => 'rock']);
    $assertSame(true, (bool)($hm2Revive['ok'] ?? false), '7. 防全灭复活局执行成功');
    $assertSame(true, (bool)($hm2Revive['revived'] ?? false), '7. 全员淘汰触发 revived=true');
    $assertSame(true, (bool)($hm2Revive['game_state']['last_result']['revived'] ?? false), '7. last_result.revived=true');
    $assertSame(2, (int)($hm2Revive['game_state']['survivor_count'] ?? 0), '7. 防全灭保护：幸存数保持原 2 人不变');
    $assertSame(1, (int)($hm2Revive['game_state']['revived_count'] ?? 0), '7. revived_count 递增为 1');
    $assertSame('running', (string)($hm2Revive['status'] ?? ''), '7. 复活后比赛继续运行不结束');

    // 第 3 小局决胜：g1 出 paper，g2 出 scissors，新人出 rock -> 仅 g1 胜出并自动结算发 4 位领奖码
    $sub3 = WeddingInteractService::controlAction($cid, 'rps_next_sub', ['round_id' => $rpsRoundId]);
    $assertSame(3, (int)($sub3['game_state']['sub_round_no'] ?? 0), '7. 开启第3小局');
    WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'paper']);
    WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'scissors']);
    $expireRpsSub($rpsRunId);
    $hm3Fin = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rpsRoundId, 'move' => 'rock']);
    $assertSame(true, (bool)($hm3Fin['ok'] ?? false), '7. 第3小局收敛终局成功');
    $assertSame('finished', (string)($hm3Fin['status'] ?? ''), '7. 幸存<=winner_limit 自动结算进入 finished');
    $assertSame(1, (int)($hm3Fin['winner_count'] ?? 0), '7. 决出 1 位猜拳拳王');

    $gsRpsChamp = WeddingInteractService::guestStateHot($guestTickets['wx_mg_g1']);
    $assertSame(1, (int)($gsRpsChamp['is_winner'] ?? 0), '7. 冠军宾客1 guestState.is_winner=1');
    $rpsClaimCode = (string)($gsRpsChamp['claim_code'] ?? '');
    $assertSame(4, strlen($rpsClaimCode), '7. 猜拳冠军获得 4 位领奖码');
    $rpsVerify = WeddingInteractService::verifyPrizeClaim($cid, false, $rpsClaimCode, 'staff', 66);
    $assertSame(true, (bool)($rpsVerify['ok'] ?? false), '7. 猜拳领奖码核销成功');

    $rpsRecChamp = OrderWeddingInteractRecord::where('round_id', $rpsRoundId)->where('openid', 'wx_mg_g1')->find();
    $rpsDetail = json_decode((string)$rpsRecChamp->detail_json, true);
    $assertSame(3, (int)($rpsDetail['survived_rounds'] ?? 0), '7. DB detail_json 准确记录 survived_rounds=3');
    $assertSame('champion', (string)($rpsDetail['status'] ?? ''), '7. DB detail_json 记录 status=champion');

    $scrRpsFin = WeddingInteractService::screenStateHot($cid, false);
    $scrRpsFinJson = (string)json_encode($scrRpsFin, JSON_UNESCAPED_UNICODE);
    foreach ($guestOpenids as $oid) {
        $assertTrue(!str_contains($scrRpsFinJson, $oid), "7. 终局安全审计：screenState 严禁泄漏原始 openid ({$oid})");
    }

    // =========================================================================
    // 8. M3 · G7 浪漫祝福弹幕墙（上墙 + 冷却防刷屏 + 敏词拒绝 + 照片异步图审 + 隐藏 + 弹幕抓锦鲤）
    // =========================================================================
    $rBless = WeddingInteractService::saveRound($cid, [
        'is_rehearsal' => 0,
        'game_type' => 'blessing_wall',
        'winner_limit' => 1,
        'allow_repeat_winner' => 1,
        'prize_name' => '祝福锦鲤大奖',
        'game_config' => [
            'allow_photo' => true,
            'display_mode' => 'mixed',
            'cooldown_sec' => 5,
        ],
    ]);
    $blessRoundId = (int)$rBless['id'];
    WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => $blessRoundId]);
    $stBless = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $blessRoundId]);
    $assertSame(true, (bool)($stBless['ok'] ?? false), '8. 祝福弹幕墙允许 0 等待厅人数直接开赛');

    BlessingWallGameHandler::resetCooldowns();
    BlessingWallGameHandler::setTextModerationOverride(static function (string $oid, string $text): array {
        if (str_contains($text, '违禁词')) {
            return ['check_status' => 'risky', 'reason' => 'TEST_RISKY', 'elapsed_ms' => 12.0, 'suggest' => 'risky', 'label' => 20001];
        }
        return ['check_status' => 'passed', 'reason' => 'OK', 'elapsed_ms' => 8.0, 'suggest' => 'pass', 'label' => 100];
    });
    $traceSeq = 0;
    BlessingWallGameHandler::setMediaSubmitOverride(static function (string $oid, string $imageUrl, int $blessingId) use (&$traceSeq): array {
        $traceSeq++;
        $traceId = 'trace_bless_test_' . $blessingId . '_' . $traceSeq;
        ContentMediaCheckTask::create([
            'user_id' => 0,
            'scene' => WechatSecurityService::SCENE_COMMENT,
            'biz_type' => ContentMediaCheckTask::BIZ_WEDDING_INTERACT_BLESSING,
            'biz_id' => $blessingId,
            'media_type' => WechatSecurityService::MEDIA_TYPE_IMAGE,
            'media_urls' => ['https://cdn.example.test/' . ltrim($imageUrl, '/')],
            'media_count' => 1,
            'trace_id' => $traceId,
            'status' => ContentMediaCheckTask::STATUS_WAITING,
            'suggest' => '',
            'label' => 0,
            'callback_detail' => [],
            'callback_time' => 0,
            'create_time' => time(),
            'update_time' => time(),
        ]);
        return ['task_ids' => [$traceSeq], 'trace_ids' => [$traceId], 'submitted' => 1, 'total' => 1, 'message' => 'ok'];
    });

    // 8.1 正向发纯文本祝福 -> 立即 approved 上墙
    $b1Res = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '祝新人白头偕老，永浴爱河！',
        'style_type' => 'highlight',
    ]);
    $assertSame(true, (bool)($b1Res['accepted'] ?? false), '8. 宾客1纯文本祝福发送成功');
    $assertSame('approved', (string)($b1Res['audit_status'] ?? ''), '8. 纯文本祝福审核通过立即 approved');
    $b1Id = (int)($b1Res['blessing_id'] ?? 0);
    $assertTrue($b1Id > 0, '8. 祝福记录已落库');

    $wallList1 = WeddingInteractService::listBlessings($cid, false, $blessRoundId, false);
    $assertSame(1, (int)$wallList1['total'], '8. 大屏 approved 列表立即可见 1 条祝福');
    $assertTrue(!isset($wallList1['lists'][0]['openid']), '8. 祝福列表脱敏不含 openid');

    // 8.2 逆向：冷却期内连续发送被拦截
    $b1Cd = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '再发一条试试冷却',
    ]);
    $assertSame(false, (bool)($b1Cd['accepted'] ?? true), '8. 逆向：冷却期内重复发送被拦截');
    $assertSame('COOLDOWN', (string)($b1Cd['code'] ?? ''), '8. 逆向：返回 COOLDOWN');
    $assertTrue((int)($b1Cd['retry_after_sec'] ?? 0) >= 1, '8. 逆向：返回剩余冷却秒数');

    // 8.3 逆向：敏感文本审核拒绝，绝不入 approved 列表
    $bRisky = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '这是一条包含违禁词的测试弹幕',
    ]);
    $assertSame(false, (bool)($bRisky['accepted'] ?? true), '8. 逆向：敏感文本被拒绝');
    $assertSame('TEXT_RISKY', (string)($bRisky['code'] ?? ''), '8. 逆向：返回 TEXT_RISKY');
    $assertSame('rejected', (string)($bRisky['audit_status'] ?? ''), '8. 逆向：落库 audit_status=rejected');
    $wallListAfterRisky = WeddingInteractService::listBlessings($cid, false, $blessRoundId, false);
    $assertSame(1, (int)$wallListAfterRisky['total'], '8. 逆向：敏感文本绝不进入大屏 approved 列表');

    // 8.4 照片上墙：初始 pending 不可见 -> 异步回调 pass 后变为 approved 才可见
    $bPhotoPass = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '和新人合影留念！',
        'image_url' => 'uploads/interact/blessings/20261217/happy_photo.jpg',
    ]);
    $assertSame(true, (bool)($bPhotoPass['accepted'] ?? false), '8. 宾客2照片祝福提交成功');
    $assertSame('pending', (string)($bPhotoPass['audit_status'] ?? ''), '8. 照片祝福初始状态严格为 pending');
    $photoPassId = (int)($bPhotoPass['blessing_id'] ?? 0);
    $photoPassTrace = (string)($bPhotoPass['trace_id'] ?? '');
    $assertTrue($photoPassTrace !== '', '8. 照片祝福绑定异步图审 trace_id');

    $wallBeforeCb = WeddingInteractService::listBlessings($cid, false, $blessRoundId, false);
    $assertSame(1, (int)$wallBeforeCb['total'], '8. 图审回调前 pending 照片绝不可见于大屏列表');

    // 模拟微信推送图审通过回调
    $cbHandledPass = MediaCheckService::handleCallback([
        'trace_id' => $photoPassTrace,
        'result' => ['suggest' => 'pass', 'label' => 100],
    ]);
    $assertSame(true, $cbHandledPass, '8. MediaCheckService 成功处理祝福照片通过回调');
    $photoRowAfter = OrderWeddingInteractBlessing::find($photoPassId);
    $assertSame('approved', (string)$photoRowAfter->audit_status, '8. 图审通过后祝福状态转为 approved');

    $wallAfterCb = WeddingInteractService::listBlessings($cid, false, $blessRoundId, false);
    $assertSame(2, (int)$wallAfterCb['total'], '8. 图审通过后照片祝福立即可见于大屏 approved 列表');

    // 8.5 逆向：照片图审命中 risky 回调 -> 置为 rejected 永不上墙
    $bPhotoRisk = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '测试违规图',
        'image_url' => 'uploads/interact/blessings/20261217/risky_photo.jpg',
    ]);
    $photoRiskId = (int)($bPhotoRisk['blessing_id'] ?? 0);
    $photoRiskTrace = (string)($bPhotoRisk['trace_id'] ?? '');
    $cbHandledRisk = MediaCheckService::handleCallback([
        'trace_id' => $photoRiskTrace,
        'result' => ['suggest' => 'risky', 'label' => 20002],
    ]);
    $assertSame(true, $cbHandledRisk, '8. MediaCheckService 成功处理违规照片回调');
    $assertSame('rejected', (string)OrderWeddingInteractBlessing::find($photoRiskId)->audit_status, '8. 违规照片状态转为 rejected');
    $assertSame(2, (int)WeddingInteractService::listBlessings($cid, false, $blessRoundId, false)['total'], '8. 违规照片永不出现在大屏 approved 列表');

    // 8.6 主持人即时隐藏 blessing_hide -> 大屏立即移除，后台仍可查审计记录
    $hideRes = WeddingInteractService::controlAction($cid, 'blessing_hide', [
        'round_id' => $blessRoundId,
        'blessing_id' => $b1Id,
    ]);
    $assertSame(true, (bool)($hideRes['ok'] ?? false), '8. 主持人隐藏祝福成功');
    $assertSame('hidden', (string)($hideRes['audit_status'] ?? ''), '8. 隐藏后状态为 hidden');
    $wallAfterHide = WeddingInteractService::listBlessings($cid, false, $blessRoundId, false);
    $assertSame(1, (int)$wallAfterHide['total'], '8. 隐藏后大屏 approved 列表即时移除（仅剩宾客2的1条）');
    $adminAllBlessings = WeddingInteractService::listBlessings($cid, false, $blessRoundId, true);
    $assertSame(4, (int)$adminAllBlessings['total'], '8. 后台 includeAll=true 可审计全部 4 条（含 rejected/hidden）');

    // 8.7 弹幕抓锦鲤 blessing_draw_winners（同宾客多条祝福按 openid 去重 + 发 4 位领奖码 + 标 is_drawn_winner=1）
    BlessingWallGameHandler::resetCooldowns();
    $b2Extra = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], [
        'game_type' => 'blessing_wall',
        'action' => 'blessing_send',
        'round_id' => $blessRoundId,
        'content' => '再送一条祝福，祝永结同心！',
    ]);
    $assertSame('approved', (string)($b2Extra['audit_status'] ?? ''), '8. 宾客2再发一条纯文本祝福通过');

    $drawBless = WeddingInteractService::controlAction($cid, 'blessing_draw_winners', ['round_id' => $blessRoundId]);
    $assertSame(true, (bool)($drawBless['ok'] ?? false), '8. 弹幕抓锦鲤执行成功');
    $assertSame('finished', (string)($drawBless['status'] ?? ''), '8. 弹幕抓锦鲤后轮次 finished');
    $assertSame(1, (int)($drawBless['winner_count'] ?? 0), '8. 去重后抽出 1 位锦鲤（宾客2）');

    $gsBlessWin = WeddingInteractService::guestStateHot($guestTickets['wx_mg_g2']);
    $assertSame(1, (int)($gsBlessWin['is_winner'] ?? 0), '8. 锦鲤宾客2 guestState.is_winner=1');
    $blessClaimCode = (string)($gsBlessWin['claim_code'] ?? '');
    $assertSame(4, strlen($blessClaimCode), '8. 弹幕锦鲤获得 4 位领奖码');
    $blessVerify = WeddingInteractService::verifyPrizeClaim($cid, false, $blessClaimCode, 'admin', 1);
    $assertSame(true, (bool)($blessVerify['ok'] ?? false), '8. 弹幕锦鲤领奖码核销成功');

    $blessWinRec = OrderWeddingInteractRecord::where('round_id', $blessRoundId)->where('openid', 'wx_mg_g2')->find();
    $blessWinDetail = json_decode((string)$blessWinRec->detail_json, true);
    $drawnBlessId = (int)($blessWinDetail['blessing_id'] ?? 0);
    $assertTrue($drawnBlessId > 0, '8. DB record.detail_json 保存中奖 blessing_id');
    $assertTrue(!empty($blessWinDetail['blessing_content']), '8. DB record.detail_json 保存中奖 blessing_content');
    $assertSame(1, (int)OrderWeddingInteractBlessing::find($drawnBlessId)->is_drawn_winner, '8. 中奖祝福记录标记 is_drawn_winner=1');

    BlessingWallGameHandler::setTextModerationOverride(null);
    BlessingWallGameHandler::setMediaSubmitOverride(null);

    // =========================================================================
    // 9. 多游戏场景下 guestHistory 返回真实 game_type、多轮领奖码与脱敏校验
    // =========================================================================
    $mgHistoryG2 = WeddingInteractService::guestHistory($guestTickets['wx_mg_g2']);
    $assertSame($cid, (int)($mgHistoryG2['config_id'] ?? 0), '9. guestHistory 返回多游戏房间 config_id');
    $assertTrue(count((array)($mgHistoryG2['rounds'] ?? [])) >= 2, '9. guestHistory 返回全部多游戏轮次');
    $foundBlessRound = null;
    foreach ((array)($mgHistoryG2['rounds'] ?? []) as $rItem) {
        if ((int)($rItem['round_id'] ?? 0) === $blessRoundId) {
            $foundBlessRound = $rItem;
            break;
        }
    }
    $assertTrue($foundBlessRound !== null, '9. guestHistory 包含祝福墙轮次');
    $assertSame('blessing_wall', (string)($foundBlessRound['game_type'] ?? ''), '9. guestHistory 正确透传 blessing_wall 游戏类型');
    $assertSame(true, (bool)($foundBlessRound['my_won'] ?? false), '9. 宾客2在祝福墙轮次 my_won=true');
    $assertSame($blessClaimCode, (string)($foundBlessRound['my_claim_code'] ?? ''), '9. 宾客2在祝福墙轮次返回本人领奖码');
    $assertSame(true, (bool)($foundBlessRound['my_prize_verified'] ?? false), '9. 宾客2已核销领奖码标记为 true');
    $mgHistJson = json_encode($mgHistoryG2, JSON_UNESCAPED_UNICODE);
    $assertTrue(is_string($mgHistJson) && !str_contains($mgHistJson, 'wx_mg_g1') && !str_contains($mgHistJson, 'wx_mg_g2'), '9. 多游戏 guestHistory 严格脱敏不泄露 openid');

    $mgHistoryG3 = WeddingInteractService::guestHistory($guestTickets['wx_mg_g3']);
    $mgHistG3Json = json_encode($mgHistoryG3, JSON_UNESCAPED_UNICODE);
    $assertTrue(is_string($mgHistG3Json) && !str_contains($mgHistG3Json, $blessClaimCode), '9. 其他宾客调用 guestHistory 绝不泄露宾客2领奖码');

    // V12 使用新版编辑器的明确版本标记，前面的旧轮次仍按原规则运行。
    $makeV12 = static function (string $type, array $config = []) use ($cid, $assertTrue): int {
        $row = WeddingInteractService::saveRound($cid, [
            'game_type' => $type, 'game_config' => ['rules_version' => 12] + $config,
            'winner_limit' => 1, 'allow_repeat_winner' => 1, 'title' => '新版互动测试',
        ]);
        $id = (int)$row['id'];
        $assertTrue(WeddingInteractService::controlAction($cid, 'switch_round', ['round_id' => $id])['ok'], '切换新版轮次');
        return $id;
    };
    $joinV12 = static function (int $id, int $player, int $table = 0) use ($guestTickets, $assertTrue): void {
        $res = WeddingInteractService::guestJoin($guestTickets['wx_mg_g' . $player], ['round_id' => $id, 'table_no' => $table]);
        $assertTrue(!empty($res['joined']), '明确报名新版轮次');
    };
    $rid = $makeV12('light_together');
    $assertSame(0, (int)$prodRepo->findRound($rid)['winner_limit'], '合作局不设奖');
    $joinV12($rid, 1);
    $joinV12($rid, 2);
    $start = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rid]);
    $assertTrue(!empty($start['ok']), '送光开启');
    $light = ['game_type' => 'light_together', 'action' => 'light_send', 'round_id' => $rid, 'run_instance_id' => $start['run_instance_id']];
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], $light)['accepted'], '未报名不能送光');
    foreach ([1, 2] as $attempt) {
        $sent = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], $light);
        $assertSame(1, $sent['game_state']['light_count'], '重复送光不重复增加');
        $assertSame(2, $sent['game_state']['target'], '八成向上取整');
    }
    $assertSame(1, WeddingInteractService::screenStateHot($cid, false)['game_state']['light_count'], '大屏实时送光');
    $reveal = WeddingInteractService::controlAction($cid, 'light_reveal', ['round_id' => $rid]);
    $assertTrue(!empty($reveal['ok']), '支持主持人提前揭晓');
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], $light)['accepted'], '揭晓后封存');
    foreach ([1,2] as $i) {
        $res = WeddingInteractService::guestStateHot($guestTickets['wx_mg_g' . $i]);
        $assertSame($i === 1, $res['game_state']['sent'], '重连还原个人纪念卡');
        $assertSame('', $res['claim_code'], '送光无领奖码');
        $assertSame(1, $res['game_state']['light_count'], '揭晓人数保持');
    }
    WeddingInteractService::controlAction($cid, 'light_reveal', ['round_id' => $rid]);
    $assertSame(2, count($prodRepo->findRoundRecords($rid)), '重复揭晓不重复记账');
    $rid = $makeV12('light_together');
    $joinV12($rid, 2);
    $start = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rid]);
    $light['round_id'] = $rid;
    $light['run_instance_id'] = $start['run_instance_id'];
    $sent = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], $light);
    $assertSame(1, $sent['game_state']['target'], '一人也能达标');
    $assertSame('running', WeddingShakeEngine::derivePhase($memStore->getRoomMeta($cid, false), WeddingInteractService::nowMs()), '达标后仍等待主持人');
    $assertTrue(WeddingInteractService::controlAction($cid, 'light_reveal', ['round_id' => $rid])['ok'], '达标后手动绽放');

    $rid = $makeV12('lucky_draw', ['draw_mode' => 'blind_box', 'box_count' => 4]);
    $rejected = false;
    try {
        WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => $rid]);
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), '暂无有效候选');
    }
    $assertTrue($rejected && $prodRepo->findRound($rid)['status'] === 'waiting', '空奖池保留报名机会');
    $joinV12($rid, 2);
    $rejected = false;
    try {
        WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => $rid]);
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), '开始滚动');
    }
    $assertTrue($rejected, '新版必须先开始滚动');
    $draw = WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => $rid]);
    $assertSame(1, $draw['candidate_count'], '只抽本轮主动报名者');
    $assertSame('HOST_REVEAL_REQUIRED', $engine->settleRound($rid, WeddingInteractService::nowMs())['code'], '抽奖禁止通用结算');
    $assertSame('新版互动测试', $memStore->getRoomMeta($cid, false)['round_title'], '节目标题进入现场状态');
    $again = WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => $rid]);
    $assertTrue($again['idempotent'] && $again['game_state'] === $draw['game_state'], '重复开滚不重新锁定');
    $assertSame(false, WeddingInteractService::guestJoin($guestTickets['wx_mg_g1'], ['round_id' => $rid])['joined'], '滚动开始后禁止加入');
    $pick = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => $rid]);
    $assertSame([], $pick['top_snapshot']['winners'], '盲盒先锁定不展示中奖者');
    $again = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => $rid]);
    $assertSame([], $again['top_snapshot']['winners'], '重复开奖不泄露未开盲盒');
    $assertTrue(!str_contains(json_encode(WeddingInteractService::getConfigDetail($cid)['live_rounds']), 'top_snapshot_json'), '轮次列表不返回原始结果');
    $assertSame(0, WeddingInteractService::guestStateHot($guestTickets['wx_mg_g2'])['is_winner'], '未开盒不显示个人结果');
    $assertSame([], WeddingInteractService::screenStateHot($cid, false)['final_snapshot']['winners'], '大屏不提前展示');
    foreach (range(0, 3) as $i) {
        WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => $rid, 'box_index' => $i]);
    }
    $duplicate = WeddingInteractService::controlAction($cid, 'draw_open_box', ['round_id' => $rid, 'box_index' => 0]);
    $assertTrue(!empty($duplicate['idempotent']), '多人重复开盒只生效一次');
    $assertSame(1, WeddingInteractService::guestStateHot($guestTickets['wx_mg_g2'])['is_winner'], '翻盒后恢复个人结果');
    $rid = $makeV12('lucky_draw', ['draw_mode' => 'table_no', 'exclude_table_nos' => [2]]);
    $joinV12($rid, 1, 8);
    $joinV12($rid, 3, 8);
    $draw = WeddingInteractService::controlAction($cid, 'draw_start', ['round_id' => $rid]);
    $assertSame(1, $draw['candidate_count'], '重复桌号只算一桌');
    $draw = WeddingInteractService::controlAction($cid, 'draw_pick', ['round_id' => $rid]);
    $assertSame([8], $draw['top_snapshot']['winning_tables'], '从有效报名桌号抽取');
    $rid = $makeV12('red_packet_rain', ['enable_bomb' => false, 'combo_threshold' => 3]);
    $joinV12($rid, 1);
    $start = $engine->startRound($cid, false, $rid, 0, WeddingInteractService::nowMs() - 12000, 'v12_rain');
    $drops = $start['meta']['game_config']['drops'];
    $assertTrue(strlen($drops) > 50, '发放统一掉落序列');
    $points = ['n' => 1, 's' => 10, 'g' => 5];
    $expected = $points[$drops[0]] + $points[$drops[1]] + 2 * $points[$drops[2]];
    $packet = ['round_id' => $rid, 'run_instance_id' => 'v12_rain', 'game_type' => 'red_packet_rain',
        'action' => 'rain_report', 'score' => 9999, 'hits' => [
            ['id' => 0, 'elapsed_ms' => 300], ['id' => 0, 'elapsed_ms' => 310],
            ['id' => 1, 'elapsed_ms' => 740], ['id' => 2, 'elapsed_ms' => 1180],
            ['id' => 10, 'elapsed_ms' => 1300],
        ]];
    foreach ([1, 2] as $i) {
        $rain = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], $packet);
        $assertSame($expected, $rain['confirmed_count'], '仅计有效命中，重发不重复加分');
    }
    $assertSame(3, WeddingInteractService::screenStateHot($cid, false)['game_state']['max_combo'], '全场最高连击');
    $assertTrue($engine->settleRound($rid, $start['meta']['settle_at_ms'])['ok'], '新版喜糖雨结算');
    $rainMeta = ['game_config' => ['combo_threshold' => 3, 'enable_bomb' => true], 'round_start_ms' => 0,
        'duration_sec' => 30, 'active_run_instance_id' => 'lemon'];
    $drops = \app\common\service\interact\games\RainSequence::schedule('lemon', 30000, true);
    $lemon = array_search('b', array_column($drops, 1), true);
    $before = ['combo' => 8, 'score' => 42, 'last_ms' => $drops[$lemon][0] - 5];
    $after = \app\common\service\interact\games\RainSequence::apply($rainMeta, $before,
        [['id' => $lemon, 'elapsed_ms' => $drops[$lemon][0] + 50]], 30000);
    $assertSame(0, $after['combo'], '酸柠檬中断双倍');
    $assertSame(42, $after['score'], '酸柠檬不扣历史得分');

    $rid = $makeV12('rps_knockout', ['max_sub_rounds' => 2]);
    $joinV12($rid, 1);
    $joinV12($rid, 2);
    $duel = WeddingInteractService::controlAction($cid, 'rps_start', ['round_id' => $rid]);
    $assertSame(2, $duel['game_state']['survivor_count'], '仅两位报名宾客参赛');
    $choice = ['game_type' => 'rps_knockout', 'action' => 'rps_choice', 'move' => 'rock', 'sub_round_no' => 1];
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], $choice)['accepted'], '观战席不可出拳');
    $prediction = ['action' => 'rps_predict'] + $choice;
    $assertTrue(WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], $prediction)['accepted'], '观战席可预测');
    foreach ([1, 2] as $i) {
        $ticket = $guestTickets['wx_mg_g' . $i];
        $assertTrue(WeddingInteractService::guestGameAction($ticket, $choice)['accepted'], '正式出拳');
        $assertSame('rock', WeddingInteractService::guestGameAction($ticket, ['move' => 'paper'] + $choice)['move'], '重复出拳仍锁定首次选择');
    }
    $v12RpsRun = (string)($duel['run_instance_id'] ?? '');
    $lockEarly = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rid, 'move' => 'scissors']);
    $assertSame('HOST_MOVE_LOCKED', $lockEarly['code'], 'V12 手动模式倒计时内先暗锁不提前结算');
    $lockChange = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rid, 'move' => 'paper']);
    $assertSame('paper', $lockChange['pending_host_move'], '倒计时内支持改选暗锁出招');
    $expireRpsSub($v12RpsRun);
    $revive = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rid, 'sub_round_no' => 1, 'auto_reveal' => 1]);
    $assertTrue($revive['revived'], '全员落败后复活');
    WeddingInteractService::controlAction($cid, 'rps_next_sub', ['round_id' => $rid]);
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], $choice)['accepted'], '过期出拳无效');
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g3'], $prediction)['accepted'], '过期预测无效');
    $expireRpsSub($v12RpsRun);
    $last = WeddingInteractService::controlAction($cid, 'rps_host_move', ['round_id' => $rid, 'move' => 'paper']);
    $assertSame('finished', $last['status'], '最大局数全员落败也可收尾');
    $assertSame(2, count($prodRepo->findRoundRecords($rid)), '观众预测不入成绩');
    $rid = $makeV12('rps_knockout', ['host_mode' => 'auto_random']);
    $joinV12($rid, 1);
    $duel = WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rid]);
    $run = $duel['run_instance_id'];
    $play = ['round_id' => $rid, 'sub_round_no' => 1, 'move' => 'random'];
    $early = WeddingInteractService::controlAction($cid, 'rps_host_move', $play);
    $assertSame('STILL_CHOOSING', $early['code'], '自动出拳不能抢跑');
    $assertTrue(WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], $choice)['accepted'], '自动模式允许正式出拳');
    $state = $memStore->getGameState($cid, false, $run);
    $state['choice_end_ms'] = WeddingInteractService::nowMs() - 1;
    $memStore->setGameState($cid, false, $run, $state);
    $result = WeddingInteractService::controlAction($cid, 'rps_host_move', $play);
    $assertTrue($result['ok'], '倒计时结束后允许系统出拳');
    if ($result['status'] !== 'finished') WeddingInteractService::controlAction($cid, 'cancel', ['round_id' => $rid]);

    $rid = $makeV12('blessing_wall');
    $joinV12($rid, 1);
    $joinV12($rid, 3);
    WeddingInteractService::controlAction($cid, 'start', ['round_id' => $rid]);
    BlessingWallGameHandler::resetCooldowns();
    BlessingWallGameHandler::setTextModerationOverride(static fn () => ['check_status' => 'passed', 'suggest' => 'pass', 'label' => 100]);
    $send = ['game_type' => 'blessing_wall', 'action' => 'blessing_send', 'round_id' => $rid, 'content' => '新婚快乐'];
    $assertSame(false, WeddingInteractService::guestGameAction($guestTickets['wx_mg_g2'], $send)['accepted'], '未报名不能参与祝福抽奖');
    $sent = WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], $send);
    BlessingWallGameHandler::resetCooldowns();
    WeddingInteractService::guestGameAction($guestTickets['wx_mg_g1'], ['content' => '岁岁欢喜'] + $send);
    BlessingWallGameHandler::setTextModerationOverride(null);
    $assertTrue($sent['accepted'], '已报名可以送祝福');
    foreach ([(int)$sent['blessing_id'], 0] as $bid) {
        WeddingInteractService::controlAction($cid, 'blessing_focus', ['round_id' => $rid, 'blessing_id' => $bid]);
        $assertSame($bid, WeddingInteractService::screenStateHot($cid, false)['game_state']['focused_id'], '定格与恢复滚动');
    }
    $winner = WeddingInteractService::controlAction($cid, 'blessing_draw_winners', ['round_id' => $rid]);
    $assertTrue($winner['ok'], '已审核的报名宾客可抽奖');
    $wallRound = $prodRepo->findRound($rid);
    $assertSame(2, (int)$wallRound['joined_count'], '报名人数包含未留言宾客');
    $assertSame(1, (int)$wallRound['active_shaker_count'], '同人多条祝福不重复计数');
    $assertTrue(count(WeddingInteractService::getConfigDetail($cid)['live_rounds']) > 0, '后台核销统计');

    // =========================================================================
    // 12. 互动开关自动关闭（婚期次日 04:00 / 事后重开 +12h / 滞留无定时轮次自动作废 / 保护边界）
    // =========================================================================
    // 12.1 截止时间计算纯函数边界校验
    $assertSame(0, WeddingInteractService::computeAutoCloseDeadline('', strtotime('2026-12-17 20:00:00')), '12. 空婚期返回 0 不盲关');
    $assertSame(0, WeddingInteractService::computeAutoCloseDeadline('0000-00-00', strtotime('2026-12-17 20:00:00')), '12. 非法婚期返回 0');
    $assertSame(
        strtotime('2026-12-18 04:00:00'),
        WeddingInteractService::computeAutoCloseDeadline('2026-12-17', strtotime('2026-12-17 20:00:00')),
        '12. 婚期当日活跃 -> 次日 04:00:00 自动关闭'
    );
    $assertSame(
        strtotime('2026-12-18 04:00:00'),
        WeddingInteractService::computeAutoCloseDeadline('2026-12-17', strtotime('2026-12-18 03:59:59')),
        '12. 次日 03:59:59 活跃 -> 仍按次日 04:00:00 截止'
    );
    $assertSame(
        strtotime('2026-12-18 22:00:00'),
        WeddingInteractService::computeAutoCloseDeadline('2026-12-17', strtotime('2026-12-18 10:00:00')),
        '12. 婚期次日 04:00 后重开/活跃 -> 顺延 12 小时后自动关闭'
    );

    // 准备 4 个带婚期的测试订单与工作台：
    // 2010: 正常过期（2026-12-17），含历史已中奖待核销记录 + 正式/彩排滞留无定时轮次
    // 2011: 未来婚期（2026-12-25），提前演练绝不误关
    // 2012: 正常过期（2026-12-17），含限时摇一摇进行中轮次（应暂缓跳过直至结算）
    // 2013: 正常过期（2026-12-17），含孤立陈旧 live_status='running' 指针（无真实活动轮次）
    $pdo->exec("INSERT INTO `qa_order` (`id`, `wedding_id`, `service_date`) VALUES
        (2010, 610, '2026-12-17'),
        (2011, 611, '2026-12-25'),
        (2012, 612, '2026-12-17'),
        (2013, 613, '2026-12-17')");
    $pdo->exec("INSERT INTO `qa_order_wedding_workspace` (`id`, `order_id`) VALUES
        (30, 2010), (31, 2011), (32, 2012), (33, 2013)");

    // 12.2 订单 2010：先产出一条真实中奖记录（待核销），再同时开启正式祝福墙 + 彩排祝福墙且不手动结束
    $cfgExp = WeddingInteractService::resolveOrCreateConfigByOrderId(2010);
    $cidExp = (int)$cfgExp->id;
    WeddingInteractService::saveConfig($cidExp, ['join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);
    $authExp = WeddingInteractService::guestAuth($cidExp, '', 'wx_ac_g1');
    $ticketExp = (string)$authExp['ws_ticket'];

    // 完成一轮带中奖码的祝福墙抽奖，留下待核销领奖码
    $expWonRound = WeddingInteractService::saveRound($cidExp, [
        'is_rehearsal' => 0, 'game_type' => 'blessing_wall', 'winner_limit' => 1, 'prize_name' => '自动关闭后可核销大奖',
    ]);
    $expWonRoundId = (int)$expWonRound['id'];
    WeddingInteractService::controlAction($cidExp, 'switch_round', ['round_id' => $expWonRoundId, 'is_rehearsal' => 0]);
    WeddingInteractService::guestJoin($ticketExp, ['round_id' => $expWonRoundId]);
    WeddingInteractService::controlAction($cidExp, 'start', ['round_id' => $expWonRoundId, 'is_rehearsal' => 0]);
    BlessingWallGameHandler::resetCooldowns();
    BlessingWallGameHandler::setTextModerationOverride(static fn () => ['check_status' => 'passed', 'suggest' => 'pass', 'label' => 100]);
    WeddingInteractService::guestGameAction($ticketExp, [
        'game_type' => 'blessing_wall', 'action' => 'blessing_send', 'round_id' => $expWonRoundId, 'content' => '百年好合',
    ]);
    BlessingWallGameHandler::setTextModerationOverride(null);
    $expWinRes = WeddingInteractService::controlAction($cidExp, 'blessing_draw_winners', ['round_id' => $expWonRoundId, 'is_rehearsal' => 0]);
    $assertTrue(!empty($expWinRes['ok']), '12. 订单 2010 产出历史中奖记录');
    $expClaimCode = (string)(OrderWeddingInteractRecord::where('round_id', $expWonRoundId)->where('is_winner', 1)->value('claim_code') ?: '');
    $assertTrue($expClaimCode !== '', '12. 订单 2010 中奖领奖码非空');

    // 启动正式祝福墙（未结束）与彩排祝福墙（未结束）
    $expLiveWall = WeddingInteractService::saveRound($cidExp, ['is_rehearsal' => 0, 'game_type' => 'blessing_wall', 'title' => '滞留正式祝福墙']);
    $expLiveWallId = (int)$expLiveWall['id'];
    WeddingInteractService::controlAction($cidExp, 'switch_round', ['round_id' => $expLiveWallId, 'is_rehearsal' => 0]);
    $assertTrue(!empty(WeddingInteractService::controlAction($cidExp, 'start', ['round_id' => $expLiveWallId, 'is_rehearsal' => 0])['ok']), '12. 启动滞留正式祝福墙');

    $expRehWall = WeddingInteractService::saveRound($cidExp, ['is_rehearsal' => 1, 'game_type' => 'blessing_wall', 'title' => '滞留彩排祝福墙']);
    $expRehWallId = (int)$expRehWall['id'];
    WeddingInteractService::controlAction($cidExp, 'switch_round', ['round_id' => $expRehWallId, 'is_rehearsal' => 1]);
    $assertTrue(!empty(WeddingInteractService::controlAction($cidExp, 'start', ['round_id' => $expRehWallId, 'is_rehearsal' => 1])['ok']), '12. 启动滞留彩排祝福墙');

    // 12.3 订单 2011（未来婚期 2026-12-25）：提前 8 天彩排运行中
    $cfgFuture = WeddingInteractService::resolveOrCreateConfigByOrderId(2011);
    $cidFuture = (int)$cfgFuture->id;
    $futRehWall = WeddingInteractService::saveRound($cidFuture, ['is_rehearsal' => 1, 'game_type' => 'blessing_wall', 'title' => '未来婚期提前彩排']);
    $futRehWallId = (int)$futRehWall['id'];
    WeddingInteractService::controlAction($cidFuture, 'switch_round', ['round_id' => $futRehWallId, 'is_rehearsal' => 1]);
    $assertTrue(!empty(WeddingInteractService::controlAction($cidFuture, 'start', ['round_id' => $futRehWallId, 'is_rehearsal' => 1])['ok']), '12. 启动未来婚期彩排');

    // 12.4 订单 2012（婚期 2026-12-17）：运行带倒计时的限时摇一摇（settle_at_ms > 0）
    $cfgTimed = WeddingInteractService::resolveOrCreateConfigByOrderId(2012);
    $cidTimed = (int)$cfgTimed->id;
    WeddingInteractService::saveConfig($cidTimed, ['join_mode' => OrderWeddingInteractConfig::JOIN_QUICK]);
    $authTimed = WeddingInteractService::guestAuth($cidTimed, '', 'wx_ac_timed_g1');
    $timedShake = WeddingInteractService::saveRound($cidTimed, ['is_rehearsal' => 0, 'game_type' => 'shake', 'duration_sec' => 30]);
    $timedShakeId = (int)$timedShake['id'];
    WeddingInteractService::controlAction($cidTimed, 'switch_round', ['round_id' => $timedShakeId, 'is_rehearsal' => 0]);
    WeddingInteractService::guestJoin((string)$authTimed['ws_ticket'], ['round_id' => $timedShakeId]);
    $timedStart = $engine->startRound($cidTimed, false, $timedShakeId, 0, WeddingInteractService::nowMs(), 'ac_timed_shake');
    $assertTrue(!empty($timedStart['ok']) && (int)($timedStart['meta']['settle_at_ms'] ?? 0) > 0, '12. 启动限时摇一摇（settle_at_ms > 0）');

    // 12.5 订单 2013（婚期 2026-12-17）：模拟配置表孤立陈旧 live_status='running'（无真实活动轮次）
    $cfgStale = WeddingInteractService::resolveOrCreateConfigByOrderId(2013);
    $cidStale = (int)$cfgStale->id;
    Db::name('order_wedding_interact_config')->where('id', $cidStale)->update([
        'live_status' => 'running',
        'live_screen_scene' => 'race',
        'live_active_run_instance_id' => 'ghost_run_1',
    ]);

    // 将上述测试房间及原无婚期房间（$cid / 订单 2001）时间戳统一回拨至 2026-12-17 20:00:00
    $weddingEveningTs = strtotime('2026-12-17 20:00:00');
    Db::name('order_wedding_interact_config')
        ->whereIn('id', [$cid, $cidExp, $cidFuture, $cidTimed, $cidStale])
        ->update(['create_time' => $weddingEveningTs, 'update_time' => $weddingEveningTs]);
    Db::name('order_wedding_interact_round')
        ->whereIn('config_id', [$cid, $cidExp, $cidFuture, $cidTimed, $cidStale])
        ->update(['create_time' => $weddingEveningTs, 'update_time' => $weddingEveningTs]);

    // 边界 1：2026-12-18 03:59:59（差 1 秒到凌晨 4 点）-> 全部不关闭
    $before4am = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-18 03:59:59'));
    $assertSame(0, $before4am['closed'], '12. 次日 03:59:59 尚未到达关闭窗口');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cidExp)->enabled, '12. 次日 03:59:59 订单 2010 保持开启');
    $assertTrue(in_array((string)OrderWeddingInteractRound::find($expLiveWallId)->status, ['preparing', 'running'], true), '12. 次日 03:59:59 正式祝福墙保持运行');

    // 边界 2：2026-12-18 04:00:00 -> 2010 与 2013 关闭；2011(未来婚期)、2012(限时进行中)、2001(无婚期) 均保持开启
    $at4am = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-18 04:00:00'));
    $assertSame(2, $at4am['closed'], '12. 次日 04:00:00 精准关闭 2 个过期房间（2010 与 2013）');
    $assertSame(2, $at4am['cancelled_rounds'], '12. 订单 2010 自动作废 2 个滞留无定时轮次（正式 + 彩排）');
    $assertSame(1, $at4am['skipped_timed'], '12. 订单 2012 因存在限时摇一摇轮次被安全跳过');
    $assertTrue($at4am['skipped_no_date'] >= 1, '12. 无婚期房间（2001）被安全跳过');
    $assertSame(0, $at4am['errors'], '12. 自动关闭零报错');

    $cfgExpAfter = OrderWeddingInteractConfig::find($cidExp);
    $assertSame(0, (int)$cfgExpAfter->enabled, '12. 订单 2010 互动开关已自动关闭');
    $assertSame('cancelled', (string)$cfgExpAfter->live_status, '12. 订单 2010 live_status 已同步为 cancelled');
    $assertSame('cancelled', (string)$cfgExpAfter->rehearsal_status, '12. 订单 2010 rehearsal_status 已同步为 cancelled');
    $assertSame('waiting', (string)$cfgExpAfter->live_screen_scene, '12. 订单 2010 live_screen_scene 已复位为 waiting');
    $assertSame('waiting', (string)$cfgExpAfter->rehearsal_screen_scene, '12. 订单 2010 rehearsal_screen_scene 已复位为 waiting');
    $assertSame('cancelled', (string)OrderWeddingInteractRound::find($expLiveWallId)->status, '12. 正式滞留祝福墙已自动作废');
    $assertSame('cancelled', (string)OrderWeddingInteractRound::find($expRehWallId)->status, '12. 彩排滞留祝福墙已自动作废');

    // 自动关闭后：新宾客入场被拦截，但历史中奖核销仍正常放行
    $guestBlockedAfterClose = false;
    try {
        WeddingInteractService::guestAuth($cidExp, '', 'wx_ac_late_guest');
    } catch (Throwable $e) {
        $guestBlockedAfterClose = str_contains($e->getMessage(), '未开启');
    }
    $assertSame(true, $guestBlockedAfterClose, '12. 自动关闭后新宾客入场被正确拦截');
    $verifyAfterClose = WeddingInteractService::verifyPrizeClaim($cidExp, false, $expClaimCode, 'staff', 99);
    $assertSame(true, !empty($verifyAfterClose['ok']), '12. 自动关闭后历史中奖领奖码仍可正常核销');

    // 孤立指针房间 2013 自愈并关闭
    $cfgStaleAfter = OrderWeddingInteractConfig::find($cidStale);
    $assertSame(0, (int)$cfgStaleAfter->enabled, '12. 孤立状态指针房间 2013 已自动关闭');
    $assertSame('waiting', (string)$cfgStaleAfter->live_status, '12. 孤立状态指针房间 live_status 已自愈为 waiting');
    $assertSame('waiting', (string)$cfgStaleAfter->live_screen_scene, '12. 孤立状态指针房间 live_screen_scene 已自愈为 waiting');

    // 保护校验：2011(未来婚期)、2012(限时进行中)、2001(无婚期) 均未被误关
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cidFuture)->enabled, '12. 未来婚期房间 2011 保持开启');
    $assertTrue(in_array((string)OrderWeddingInteractRound::find($futRehWallId)->status, ['preparing', 'running'], true), '12. 未来婚期提前彩排不受影响');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cidTimed)->enabled, '12. 限时进行中房间 2012 保持开启');
    $assertTrue(in_array((string)OrderWeddingInteractRound::find($timedShakeId)->status, ['preparing', 'running'], true), '12. 限时摇一摇不被强行作废');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cid)->enabled, '12. 无婚期房间 2001 保持开启');

    // 订单 2012 限时摇一摇正常结算后，再触发扫描应顺利关闭且保留 finished 状态
    $settleTimed = $engine->settleRound($timedShakeId, (int)$timedStart['meta']['settle_at_ms']);
    $assertTrue(!empty($settleTimed['ok']), '12. 订单 2012 限时摇一摇正常结算');
    Db::name('order_wedding_interact_config')->where('id', $cidTimed)->update(['update_time' => $weddingEveningTs + 300]);
    Db::name('order_wedding_interact_round')->where('config_id', $cidTimed)->update(['update_time' => $weddingEveningTs + 300]);
    $afterTimedSettle = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-18 04:00:00'));
    $assertSame(1, $afterTimedSettle['closed'], '12. 限时轮次结算后房间 2012 顺利自动关闭');
    $assertSame(0, (int)OrderWeddingInteractConfig::find($cidTimed)->enabled, '12. 房间 2012 开关已关闭');
    $assertSame('finished', (string)OrderWeddingInteractRound::find($timedShakeId)->status, '12. 房间 2012 已结算轮次保持 finished');

    // 12.6 事后手动重开（12 小时保护期 + 轮次操作续期）
    $reopenTs = strtotime('2026-12-18 10:00:00');
    Db::name('order_wedding_interact_config')->where('id', $cidExp)->update([
        'enabled' => 1,
        'update_time' => $reopenTs,
    ]);
    Db::name('order_wedding_interact_round')->where('config_id', $cidExp)->update([
        'update_time' => $weddingEveningTs,
    ]);
    $reopenBefore12h = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-18 21:59:59'));
    $assertSame(0, $reopenBefore12h['closed'], '12. 事后重开后 11h59m59s 内不关闭');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cidExp)->enabled, '12. 事后重开保护期内开关保持开启');

    // 期间 14:00 启动一轮彩排祝福墙，顺延最后活跃时间至 14:00 -> 截止次日 02:00:00
    $reopenRehWall = WeddingInteractService::saveRound($cidExp, ['is_rehearsal' => 1, 'game_type' => 'blessing_wall', 'title' => '事后测试彩排']);
    $reopenRehWallId = (int)$reopenRehWall['id'];
    WeddingInteractService::controlAction($cidExp, 'switch_round', ['round_id' => $reopenRehWallId, 'is_rehearsal' => 1]);
    $assertTrue(!empty(WeddingInteractService::controlAction($cidExp, 'start', ['round_id' => $reopenRehWallId, 'is_rehearsal' => 1])['ok']), '12. 事后重开启动测试彩排');
    Db::name('order_wedding_interact_config')->where('id', $cidExp)->update(['update_time' => $reopenTs]);
    Db::name('order_wedding_interact_round')->where('id', $reopenRehWallId)->update(['update_time' => strtotime('2026-12-18 14:00:00')]);

    $assertSame(0, WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-19 01:59:59'))['closed'], '12. 轮次活跃续期 12 小时内不关闭');
    $reopenExpired = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-19 02:00:00'));
    $assertSame(1, $reopenExpired['closed'], '12. 事后重开静默满 12 小时自动关闭');
    $assertSame(1, $reopenExpired['cancelled_rounds'], '12. 事后重开滞留测试彩排同步作废');
    $assertSame(0, (int)OrderWeddingInteractConfig::find($cidExp)->enabled, '12. 事后重开房间已关闭');
    $assertSame('cancelled', (string)OrderWeddingInteractRound::find($reopenRehWallId)->status, '12. 事后测试彩排已作废');

    // 12.7 未来婚期房间 2011（2026-12-25）：婚期当天 23:59:59 与次日 03:59:59 均不关，次日 04:00:00 精准关闭
    $assertSame(0, WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-25 23:59:59'))['closed'], '12. 婚期当天深夜不关闭');
    $assertSame(0, WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-26 03:59:59'))['closed'], '12. 未来婚期次日 03:59:59 不关闭');
    $futureExpired = WeddingInteractService::autoCloseExpiredRooms(strtotime('2026-12-26 04:00:00'));
    $assertSame(1, $futureExpired['closed'], '12. 未来婚期次日 04:00:00 精准自动关闭');
    $assertSame(0, (int)OrderWeddingInteractConfig::find($cidFuture)->enabled, '12. 未来婚期房间 2011 已自动关闭');
    $assertSame('cancelled', (string)OrderWeddingInteractRound::find($futRehWallId)->status, '12. 未来婚期滞留彩排已自动作废');
    $assertSame(1, (int)OrderWeddingInteractConfig::find($cid)->enabled, '12. 无婚期房间 2001 始终不被盲关');

    echo "[PASS] WeddingInteractMultiGameTest: {$assertions} assertions passed (isolated MySQL DB: {$testDb})." . PHP_EOL;
} finally {
    try {
        $pdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    } catch (Throwable $ignored) {
    }
}
