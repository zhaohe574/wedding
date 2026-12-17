<?php
declare(strict_types=1);

/**
 * Phase 0 独立测试环境真实 HTTP 入口（真实服务器时钟 + 真实 ModerationBulkhead + 真实 MySQL 行锁 + 完整 Db::listen()）。
 */

@ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$testDb = (string)(getenv('PHASE0_TEST_DB') ?: '');
$redisPort = (int)(getenv('PHASE0_REDIS_PORT') ?: 0);
$redisHost = (string)(getenv('PHASE0_REDIS_HOST') ?: '127.0.0.1');

if ($testDb === '' || !str_ends_with($testDb, '_test') || $redisPort <= 0) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 0, 'msg' => 'PHASE0_TEST_DB (*_test) and PHASE0_REDIS_PORT are required']);
    exit;
}

$serverRoot = dirname(__DIR__, 3);
require_once $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\api\http\middleware\IdempotencyMiddleware;
use app\api\http\middleware\LoginMiddleware;
use app\api\http\middleware\UserRiskControlMiddleware;
use app\common\service\WechatSecurityService;
use app\common\service\interact\ModerationBulkhead;
use app\common\service\interact\MySqlShakeRoundRepository;
use app\common\service\interact\RedisShakeStore;
use app\common\service\interact\WeddingShakeEngine;
use app\common\service\interact\ws\ShakeRoomPubSub;
use app\common\service\interact\ws\ShakeTicketSigner;
use think\App;
use think\facade\Config;
use think\facade\Db;
use think\Response;

set_exception_handler(static function (\Throwable $e): void {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'code' => 0,
        'msg' => get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

$app = new App($serverRoot . DIRECTORY_SEPARATOR);
$app->debug(false);
$app->initialize();
restore_exception_handler();
set_exception_handler(static function (\Throwable $e): void {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'code' => 0,
        'msg' => get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

$dbConfig = Config::get('database');
$baseMysql = $dbConfig['connections']['mysql'] ?? [];
$dbConfig['connections']['phase0_test'] = array_merge($baseMysql, [
    'hostname' => (string)(getenv('PHASE0_DB_HOST') ?: ($baseMysql['hostname'] ?? '127.0.0.1')),
    'hostport' => (string)(getenv('PHASE0_DB_PORT') ?: ($baseMysql['hostport'] ?? '3306')),
    'username' => (string)(getenv('PHASE0_DB_USER') ?: ($baseMysql['username'] ?? 'root')),
    'password' => (string)(getenv('PHASE0_DB_PASS') !== false ? getenv('PHASE0_DB_PASS') : ($baseMysql['password'] ?? '')),
    'database' => $testDb,
    'prefix' => 'la_',
    'trigger_sql' => true,
]);
$dbConfig['connections']['mysql']['trigger_sql'] = true;
Config::set($dbConfig, 'database');

$sqlCount = 0;
$sqlSample = [];
Db::listen(static function (string $sql, $runtime = 0) use (&$sqlCount, &$sqlSample): void {
    $sqlCount++;
    if (count($sqlSample) < 5) {
        $sqlSample[] = substr(preg_replace('/\s+/', ' ', trim($sql)), 0, 120);
    }
});

$redis = new \Redis();
if (!@$redis->pconnect($redisHost, $redisPort, 2.0, 'phase0_' . $redisPort)) {
    $redis->connect($redisHost, $redisPort, 2.0);
}
$store = new RedisShakeStore($redis);
$repo = new MySqlShakeRoundRepository('phase0_test', 'phase0_interact_round', 'phase0_interact_record', 'phase0_interact_room');
$engine = new WeddingShakeEngine($store, $repo);

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$rawBody = file_get_contents('php://input') ?: '';
$body = $rawBody !== '' ? (json_decode($rawBody, true) ?: []) : [];
$params = array_merge($_GET, is_array($body) ? $body : []);

$tpRequest = $app->request;
$tpRequest->setMethod($method);
$tpRequest->setPathinfo(ltrim($path, '/'));
$tpRequest->controllerObject = new class {
    public function isNotNeedLogin(): bool
    {
        return true;
    }
};

$txMsHeader = null;

$dispatch = static function () use ($path, $params, $redis, $store, $repo, $engine, $testDb, &$txMsHeader): Response {
    // 仅当显式传 clock_mode=simulated（用于确定性故障演练）才采用外部 now_ms；默认一律严格取真实服务器墙钟！
    $useSimulatedClock = (string)($params['clock_mode'] ?? '') === 'simulated' && isset($params['now_ms']);
    $nowMs = $useSimulatedClock ? (int)$params['now_ms'] : (int)round(microtime(true) * 1000);
    $configId = (int)($params['config_id'] ?? 1);
    $isRehearsal = (int)($params['is_rehearsal'] ?? 0) === 1;
    $roundId = (int)($params['round_id'] ?? 0);

    switch ($path) {
        case '/phase0/initSchema':
            $repo->ensurePhase0TestSchema($testDb, 'la_');
            return Response::create(['code' => 1, 'data' => ['ok' => true]], 'json');

        case '/phase0/seedRound':
            $repo->seedRound($params);
            return Response::create(['code' => 1, 'data' => ['ok' => true]], 'json');

        case '/phase0/join':
            $openid = (string)($params['openid'] ?? '');
            $joinMode = (string)($params['join_mode'] ?? 'profile_first');
            $simAuditMs = max(0, min(3000, (int)($params['simulate_audit_ms'] ?? 0)));
            $bulkheadLimit = max(1, min(50, (int)($params['bulkhead_limit'] ?? 12)));
            $timeoutMs = max(100, min(3000, (int)($params['audit_timeout_ms'] ?? 600)));
            $seqNo = max(1, (int)($params['seq_no'] ?? 1));

            $moderation = [
                'check_status' => 'skipped_quick_join',
                'display_nickname' => '幸运宾客' . str_pad((string)$seqNo, 3, '0', STR_PAD_LEFT),
                'degraded' => false,
                'reason' => 'QUICK_JOIN',
                'elapsed_ms' => 0.0,
            ];

            $mockWechatBase = trim((string)($params['mock_wechat_base'] ?? ''));

            if ($joinMode !== 'quick_join') {
                $bulkhead = new ModerationBulkhead($redis, $bulkheadLimit, $timeoutMs);
                $moderation = $bulkhead->checkNicknameWithBulkhead(
                    (string)($params['nickname'] ?? ('宾客' . $seqNo)),
                    $seqNo,
                    static function (int $budgetMs) use ($simAuditMs, $mockWechatBase, $openid, $params): array {
                        // 若传入真实本地 mock 微信 HTTP 服务地址，则走真实 WechatSecurityService 原生 curl 毫秒级硬超时
                        if ($mockWechatBase !== '') {
                            $fetchRealToken = !empty($params['fetch_real_token']);
                            return WechatSecurityService::checkTextByOpenidWithBudget(
                                $openid,
                                (string)($params['nickname'] ?? '宾客'),
                                WechatSecurityService::SCENE_PROFILE,
                                $budgetMs,
                                $mockWechatBase,
                                $fetchRealToken ? null : 'phase0_mock_token',
                                $fetchRealToken
                                    ? ['app_id' => 'phase0_mock_appid', 'secret' => 'phase0_mock_secret', 'skip_cache' => true]
                                    : null
                            );
                        }
                        if ($simAuditMs > 0) {
                            $sleepMs = min($simAuditMs, $budgetMs + 25);
                            usleep($sleepMs * 1000);
                            if ($simAuditMs > $budgetMs) {
                                return ['check_status' => 'degraded', 'reason' => 'HTTP_TIMEOUT'];
                            }
                        }
                        return ['check_status' => 'passed'];
                    },
                    $nowMs
                );
            }

            $res = $engine->joinRound($configId, $isRehearsal, $roundId, $openid, $nowMs);
            $res['moderation'] = $moderation;
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/issueTicket':
            $wsSecret = (string)(getenv('PHASE0_WS_TICKET_SECRET') ?: 'wedding_shake_phase0_ws_secret_key_2026');
            $signer = new ShakeTicketSigner($wsSecret);
            $role = (string)($params['role'] ?? 'guest');
            $subject = (string)($params['subject'] ?? ($params['openid'] ?? ''));
            $ttlMs = (int)($params['ttl_ms'] ?? 3600000);
            $ticket = $signer->issue($configId, $isRehearsal, $subject, $role, $ttlMs, $nowMs);
            return Response::create(['code' => 1, 'data' => ['ticket' => $ticket, 'server_now_ms' => $nowMs]], 'json');

        case '/phase0/start':
            $res = $engine->startRound(
                $configId,
                $isRehearsal,
                $roundId,
                (int)($params['expected_state_rev'] ?? 0),
                $nowMs,
                isset($params['run_instance_id']) ? (string)$params['run_instance_id'] : null
            );
            if (!empty($res['ok'])) {
                ShakeRoomPubSub::publish($redis, [
                    'event' => 'round_started',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'round_id' => $roundId,
                    'run_instance_id' => (string)($res['run_instance_id'] ?? ''),
                    'state_rev' => (int)($res['state_rev'] ?? 0),
                    'meta' => $res['meta'] ?? null,
                ]);
            }
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/report':
            $res = $engine->reportScore(
                $configId,
                $isRehearsal,
                $roundId,
                (string)($params['run_instance_id'] ?? ''),
                (string)($params['openid'] ?? ''),
                (int)($params['count'] ?? 0),
                $nowMs,
                (int)($params['is_final'] ?? 0) === 1
            );
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/guestState':
            $res = $engine->getGuestState(
                $configId,
                $isRehearsal,
                (string)($params['openid'] ?? ''),
                $nowMs
            );
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/screenState':
            $res = $engine->getScreenState($configId, $isRehearsal, $nowMs, (int)($params['limit'] ?? 10));
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/hydrate':
            $res = $engine->hydrateRoomFromDb($configId, $isRehearsal);
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/settle':
            $res = $engine->settleRound($roundId, $nowMs);
            if (isset($res['tx_ms'])) {
                $txMsHeader = (string)$res['tx_ms'];
            }
            if (!empty($res['ok'])) {
                $settledRound = $repo->findRound($roundId);
                if ($settledRound !== null) {
                    $sCid = (int)$settledRound['config_id'];
                    $sReh = !empty($settledRound['is_rehearsal']);
                    ShakeRoomPubSub::publish($redis, [
                        'event' => 'round_finished',
                        'config_id' => $sCid,
                        'is_rehearsal' => $sReh,
                        'round_id' => $roundId,
                        'status' => 'finished',
                        'meta' => $store->getRoomMeta($sCid, $sReh),
                        'final_snapshot' => $res['top_snapshot'] ?? null,
                    ]);
                }
            }
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/cancel':
            $res = $engine->cancelRound(
                $configId,
                $isRehearsal,
                $roundId,
                (int)($params['expected_state_rev'] ?? 0),
                (string)($params['reason'] ?? '')
            );
            if (!empty($res['ok'])) {
                ShakeRoomPubSub::publish($redis, [
                    'event' => 'round_cancelled',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'round_id' => $roundId,
                    'status' => 'cancelled',
                    'state_rev' => (int)($res['state_rev'] ?? 0),
                    'meta' => $store->getRoomMeta($configId, $isRehearsal),
                ]);
            }
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/cancelCountdown':
            $res = $engine->cancelCountdown(
                $configId,
                $isRehearsal,
                $roundId,
                (int)($params['expected_state_rev'] ?? 0),
                $nowMs
            );
            if (!empty($res['ok'])) {
                ShakeRoomPubSub::publish($redis, [
                    'event' => 'countdown_cancelled',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'round_id' => $roundId,
                    'status' => 'waiting',
                    'state_rev' => (int)($res['state_rev'] ?? 0),
                    'meta' => $res['meta'] ?? $store->getRoomMeta($configId, $isRehearsal),
                ]);
            }
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/earlyStop':
            $res = $engine->earlyStopRound(
                $configId,
                $isRehearsal,
                $roundId,
                (int)($params['expected_state_rev'] ?? 0),
                $nowMs
            );
            if (!empty($res['ok'])) {
                ShakeRoomPubSub::publish($redis, [
                    'event' => 'round_early_stop',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'round_id' => $roundId,
                    'status' => 'running',
                    'state_rev' => (int)($res['state_rev'] ?? 0),
                    'meta' => $res['meta'] ?? $store->getRoomMeta($configId, $isRehearsal),
                ]);
            }
            return Response::create(['code' => 1, 'data' => $res], 'json');

        case '/phase0/auditRoundRecords':
            $round = $repo->findRound($roundId);
            $records = $repo->findRoundRecords($roundId);
            $scoreMap = [];
            foreach ($records as $rec) {
                $scoreMap[(string)$rec['openid']] = [
                    'score' => (int)$rec['score'],
                    'raw_rank_no' => (int)$rec['raw_rank_no'],
                    'winner_rank_no' => (int)$rec['winner_rank_no'],
                    'is_winner' => (int)$rec['is_winner'],
                    'final_acked' => (int)$rec['final_acked'],
                    'claim_code' => (string)$rec['claim_code'],
                ];
            }
            return Response::create([
                'code' => 1,
                'data' => [
                    'round_status' => $round['status'] ?? 'missing',
                    'record_count' => count($records),
                    'score_map' => $scoreMap,
                ],
            ], 'json');

        case '/phase0/faultInject':
            $action = (string)($params['action'] ?? '');
            $ns = 'la:wshake:' . $configId . ':' . ($isRehearsal ? 'rehearsal' : 'live');
            $runId = (string)($params['run_instance_id'] ?? '');
            if ($action === 'drop_meta') {
                $redis->del($ns . ':meta');
            } elseif ($action === 'drop_final_players') {
                $redis->del($ns . ':round:' . $roundId . ':final_players');
            } elseif ($action === 'drop_roster_and_champ') {
                $redis->del($ns . ':run:' . $runId . ':roster');
                $redis->zRem($ns . ':run:' . $runId . ':rank', (string)($params['openid'] ?? ''));
            } elseif ($action === 'extra_rank_member') {
                $redis->zAdd($ns . ':run:' . $runId . ':rank', (int)($params['score'] ?? 160), (string)($params['openid'] ?? 'ghost_160'));
            } elseif ($action === 'drop_final_ack') {
                $redis->del($ns . ':run:' . $runId . ':final_ack');
            } elseif ($action === 'delete_single_finished_player') {
                $redis->hDel($ns . ':round:' . $roundId . ':final_players', (string)($params['openid'] ?? ''));
            } elseif ($action === 'wipe_room') {
                $it = null;
                while (($keys = $redis->scan($it, 'la:wshake:' . $configId . ':*', 500)) !== false) {
                    if (!empty($keys)) {
                        $redis->del($keys);
                    }
                }
            }
            return Response::create(['code' => 1, 'data' => ['ok' => true, 'action' => $action]], 'json');

        case '/phase0/orderProbe':
            // 若 Linux 预发环境配置了 PHASE0_REAL_ORDER_PROBE_URL，则真实探测订单/支付只读接口；
            // 本地隔离测试库无生产订单表，改用多语句索引+事务查询并显式标注 isolated_synthetic_tx
            $realUrl = trim((string)(getenv('PHASE0_REAL_ORDER_PROBE_URL') ?: ''));
            if ($realUrl !== '') {
                $ch = curl_init($realUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_NOSIGNAL => 1,
                    CURLOPT_CONNECTTIMEOUT_MS => 1000,
                    CURLOPT_TIMEOUT_MS => 4000,
                ]);
                $resp = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                return Response::create([
                    'code' => $code >= 200 && $code < 400 ? 1 : 0,
                    'data' => ['mode' => 'staging_real_endpoint', 'http_status' => $code, 'ok' => $resp !== false && $code < 400],
                ], 'json', $code >= 200 && $code < 400 ? 200 : 502);
            }
            $conn = Db::connect('phase0_test');
            $summary = $conn->transaction(static function () use ($conn): array {
                $rooms = (int)$conn->name('phase0_interact_room')->count();
                $rounds = (int)$conn->name('phase0_interact_round')->count();
                $latest = $conn->name('phase0_interact_round')->order('id', 'desc')->limit(5)->select()->toArray();
                return ['rooms' => $rooms, 'rounds' => $rounds, 'latest_count' => count($latest)];
            });
            return Response::create([
                'code' => 1,
                'data' => array_merge(['mode' => 'isolated_synthetic_tx'], $summary),
            ], 'json');

        default:
            return Response::create(['code' => 0, 'msg' => 'not found: ' . $path], 'json', 404);
    }
};

$pipeline = static function ($req) use ($dispatch) {
    return (new LoginMiddleware())->handle($req, static function ($req2) use ($dispatch) {
        return (new UserRiskControlMiddleware())->handle($req2, static function ($req3) use ($dispatch) {
            return (new IdempotencyMiddleware())->handle($req3, static function () use ($dispatch) {
                return $dispatch();
            });
        });
    });
};

try {
    /** @var Response $response */
    $response = $pipeline($tpRequest);
    $status = $response->getCode();
    $payload = $response->getData();
} catch (\Throwable $e) {
    $status = 500;
    $payload = ['code' => 0, 'msg' => $e->getMessage()];
}

http_response_code($status);
header('Content-Type: application/json; charset=utf-8');
header('X-Sql-Count: ' . $sqlCount);
if ($txMsHeader !== null) {
    header('X-Tx-Ms: ' . $txMsHeader);
}
if (!empty($sqlSample)) {
    header('X-Sql-Sample: ' . implode(' | ', $sqlSample));
}
echo json_encode($payload, JSON_UNESCAPED_UNICODE);
