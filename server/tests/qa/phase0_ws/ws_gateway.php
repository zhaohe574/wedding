<?php
declare(strict_types=1);

/**
 * 婚礼现场摇一摇独立 Workerman WebSocket 网关启动入口（Phase 0 压测 & 生产原型共用）。
 *
 * Windows 调试：php -d extension=php_redis.dll server/tests/qa/phase0_ws/ws_gateway.php
 * Linux 启动：  php server/tests/qa/phase0_ws/ws_gateway.php start -d
 */

@ini_set('display_errors', '1');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$serverRoot = dirname(__DIR__, 3);
require_once $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\service\interact\ws\ShakeWsGatewayServer;
use Workerman\Worker;

$wsPort = (int)(getenv('PHASE0_WS_PORT') ?: 2346);
$wsHost = (string)(getenv('PHASE0_WS_HOST') ?: '127.0.0.1');
$workers = (int)(getenv('PHASE0_WS_WORKERS') ?: (DIRECTORY_SEPARATOR === '\\' ? 1 : 2));
$redisHost = (string)(getenv('PHASE0_REDIS_HOST') ?: '127.0.0.1');
$redisPort = (int)(getenv('PHASE0_REDIS_PORT') ?: 6379);
$redisPass = (string)(getenv('PHASE0_REDIS_PASS') ?: '');
$redisDb = (int)(getenv('PHASE0_REDIS_DB') ?: 0);
$ticketSecret = (string)(getenv('PHASE0_WS_TICKET_SECRET') ?: 'wedding_shake_phase0_ws_secret_key_2026');
$tickSec = (float)(getenv('PHASE0_WS_SCREEN_TICK_SEC') ?: 0.25);

$server = new ShakeWsGatewayServer([
    'listen' => sprintf('websocket://%s:%d', $wsHost, $wsPort),
    'workers' => $workers,
    'reuse_port' => DIRECTORY_SEPARATOR !== '\\',
    'redis_host' => $redisHost,
    'redis_port' => $redisPort,
    'redis_pass' => $redisPass,
    'redis_db' => $redisDb,
    'ticket_secret' => $ticketSecret,
    'screen_tick_sec' => $tickSec,
    'pid_file' => (string)(getenv('PHASE0_WS_PID_FILE') ?: ''),
    'log_file' => (string)(getenv('PHASE0_WS_LOG_FILE') ?: ''),
]);

$server->buildWorker();
Worker::runAll();
