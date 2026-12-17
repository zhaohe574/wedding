<?php
declare(strict_types=1);

namespace app\common\service\interact\ws;

use app\common\service\interact\InteractGameRegistry;
use app\common\service\interact\RedisShakeStore;
use app\common\service\interact\WeddingShakeEngine;
use app\common\service\interact\games\RpsKnockoutGameHandler;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Connection\TcpConnection;
use app\common\service\interact\games\LightTogetherGameHandler;
use app\common\service\interact\games\RedPacketRainGameHandler;
use Workerman\Timer;
use Workerman\Worker;

/**
 * 婚礼现场摇一摇独立 Workerman WebSocket 实时网关（方案 A 核心）：
 * - 热路径 0 SQL：握手 HMAC 无状态鉴权 + 进程内复用本地 Redis 长连接直接执行 Lua 计分；
 * - 实时广播 <50ms：AsyncTcpConnection 非阻塞订阅 Redis Pub/Sub，实时推送开赛/取消/提前结束/出榜；
 * - 多屏投屏聚合：按房间每 250ms 统一查 1 次 Redis Top10 推给本房间全部大屏（N 块副屏 = 1 次 Redis 查询）；
 * - 强兜底：250ms 定时器同步核对房间 state_rev 与时间推进状态，即使 Pub/Sub 瞬断也在 250ms 内自动收敛。
 */
final class ShakeWsGatewayServer
{
    private array $config;
    private ShakeTicketSigner $signer;
    private ?\Redis $redis = null;
    private ?RedisShakeStore $store = null;
    private ?AsyncTcpConnection $subConn = null;
    private ShakeRoomPubSub $parser;

    /** @var array<string,array{config_id:int,is_rehearsal:bool,guests:array<string,TcpConnection>,screens:array<int,TcpConnection>,last_sig:string,last_finished_sig:string}> */
    private array $rooms = [];

    private int $msgCount = 0;
    private int $reportCount = 0;
    private int $pubsubEventCount = 0;
    private string $workerTag = 'w0';
    /** @var array<string,int> */
    private array $logThrottle = [];
    /** @var array<string,int> 房间级 500ms 红包雨大奖广播节流时间戳（ms） */
    private array $jackpotThrottleMs = [];
    private int $lastOnlineSyncAt = 0;

    /** @param array<string,mixed> $config */
    public function __construct(array $config)
    {
        $this->config = array_merge([
            'listen' => 'websocket://127.0.0.1:2346',
            'workers' => 1,
            'reuse_port' => false,
            'redis_host' => '127.0.0.1',
            'redis_port' => 6379,
            'redis_pass' => '',
            'redis_db' => 0,
            'channel' => ShakeRoomPubSub::CHANNEL,
            'ticket_secret' => 'wedding_shake_phase0_ws_secret_key_2026',
            'screen_tick_sec' => 0.25,
            'max_cps' => 16,
            'pid_file' => '',
            'log_file' => '',
        ], $config);
        $this->signer = new ShakeTicketSigner((string)$this->config['ticket_secret']);
        $this->parser = new ShakeRoomPubSub();
    }

    public function buildWorker(): Worker
    {
        if (!empty($this->config['pid_file'])) {
            Worker::$pidFile = (string)$this->config['pid_file'];
        }
        if (!empty($this->config['log_file'])) {
            Worker::$logFile = (string)$this->config['log_file'];
        }

        $worker = new Worker((string)$this->config['listen']);
        $worker->name = 'WeddingShakeWsGateway';
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $worker->count = $isWindows ? 1 : max(1, (int)$this->config['workers']);
        if (!$isWindows && !empty($this->config['reuse_port'])) {
            $worker->reusePort = true;
        }

        $worker->onWorkerStart = function (Worker $w): void {
            $this->workerTag = 'w' . (int)$w->id . '_' . getmypid();
            $this->ensureRedis();
            $this->connectPubSub();
            Timer::add((float)$this->config['screen_tick_sec'], function (): void {
                $this->tickActiveRooms();
            });
            Timer::add(30.0, function (): void {
                $this->pingPubSub();
            });
        };

        $worker->onWebSocketConnect = function (TcpConnection $conn, string $httpHeader): void {
            $this->handleHandshake($conn, $httpHeader);
        };

        $worker->onMessage = function (TcpConnection $conn, $data): void {
            $this->handleMessage($conn, (string)$data);
        };

        $worker->onClose = function (TcpConnection $conn): void {
            $this->handleClose($conn);
        };

        return $worker;
    }

    private function ensureRedis(): RedisShakeStore
    {
        if ($this->redis !== null && $this->store !== null) {
            return $this->store;
        }
        $r = new \Redis();
        $r->connect((string)$this->config['redis_host'], (int)$this->config['redis_port'], 2.0);
        if ((string)$this->config['redis_pass'] !== '') {
            $r->auth((string)$this->config['redis_pass']);
        }
        if ((int)$this->config['redis_db'] > 0) {
            $r->select((int)$this->config['redis_db']);
        }
        $this->redis = $r;
        $this->store = new RedisShakeStore($r);
        return $this->store;
    }

    private function resetRedis(): void
    {
        if ($this->redis !== null) {
            try {
                $this->redis->close();
            } catch (\Throwable $e) {
            }
        }
        $this->redis = null;
        $this->store = null;
    }

    private function connectPubSub(): void
    {
        $this->parser->reset();
        $addr = sprintf('tcp://%s:%d', (string)$this->config['redis_host'], (int)$this->config['redis_port']);
        $sub = new AsyncTcpConnection($addr);

        $sub->onConnect = function (AsyncTcpConnection $c): void {
            if ((string)$this->config['redis_pass'] !== '') {
                $c->send(ShakeRoomPubSub::encodeCommand(['AUTH', (string)$this->config['redis_pass']]));
            }
            $c->send(ShakeRoomPubSub::encodeCommand(['SUBSCRIBE', (string)$this->config['channel']]));
        };

        $sub->onMessage = function (AsyncTcpConnection $c, string $chunk): void {
            $msgs = $this->parser->feed($chunk);
            foreach ($msgs as $msg) {
                $decoded = json_decode($msg['payload'], true);
                if (is_array($decoded)) {
                    $this->handlePubSubEvent($decoded);
                }
            }
        };

        $sub->onClose = function (): void {
            $this->subConn = null;
            Timer::add(1.0, function (): void {
                $this->connectPubSub();
            }, [], false);
        };

        $sub->onError = function (AsyncTcpConnection $c): void {
            $c->close();
        };

        $this->subConn = $sub;
        $sub->connect();
    }

    private function pingPubSub(): void
    {
        if ($this->subConn === null) {
            return;
        }
        try {
            $this->subConn->send(ShakeRoomPubSub::encodeCommand(['PING']));
        } catch (\Throwable $e) {
            $this->logDiagnostic('pubsub_ping_err', 'PubSub PING failed: ' . $e->getMessage());
        }
    }

    private function logDiagnostic(string $key, string $message, int $cooldownSec = 5): void
    {
        $now = time();
        if (isset($this->logThrottle[$key]) && ($now - $this->logThrottle[$key]) < $cooldownSec) {
            return;
        }
        $this->logThrottle[$key] = $now;
        $line = sprintf("[%s][%s] %s\n", date('Y-m-d H:i:s'), $this->workerTag, $message);
        $logFile = (string)($this->config['log_file'] ?? '');
        if ($logFile !== '') {
            @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        }
    }

    private function handleHandshake(TcpConnection $conn, string $httpHeader): void
    {
        $ticket = '';
        if (isset($_GET['ticket']) && is_string($_GET['ticket'])) {
            $ticket = $_GET['ticket'];
        } elseif (preg_match('/^GET\s+([^\s]+)\s+HTTP/i', $httpHeader, $m)) {
            $query = parse_url($m[1], PHP_URL_QUERY);
            if (is_string($query)) {
                parse_str($query, $qs);
                if (isset($qs['ticket']) && is_string($qs['ticket'])) {
                    $ticket = $qs['ticket'];
                }
            }
        }

        $claims = $this->signer->verify($ticket);
        if ($claims === null) {
            $reason = $ticket === '' ? 'empty_ticket' : 'invalid_or_expired_ticket';
            $this->logDiagnostic('hs_401_' . $reason, 'Handshake 401 rejected: ' . $reason);
            $conn->close("HTTP/1.1 401 Unauthorized\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\nINVALID_TICKET", true);
            return;
        }

        $roomKey = self::roomKey($claims['config_id'], $claims['is_rehearsal']);
        $ctx = [
            'room_key' => $roomKey,
            'config_id' => $claims['config_id'],
            'is_rehearsal' => $claims['is_rehearsal'],
            'subject' => $claims['subject'],
            'role' => $claims['role'],
        ];
        $conn->shakeCtx = $ctx;

        if (!isset($this->rooms[$roomKey])) {
            $this->rooms[$roomKey] = [
                'config_id' => $claims['config_id'],
                'is_rehearsal' => $claims['is_rehearsal'],
                'guests' => [],
                'screens' => [],
                'last_sig' => '',
                'last_finished_sig' => '',
            ];
        }

        if ($claims['role'] === 'guest') {
            $old = $this->rooms[$roomKey]['guests'][$claims['subject']] ?? null;
            if ($old instanceof TcpConnection && $old !== $conn) {
                $old->shakeCtx = null;
                $old->close();
            }
            $this->rooms[$roomKey]['guests'][$claims['subject']] = $conn;
            $this->syncWorkerOnlineGuestsSafe($claims['config_id'], $claims['is_rehearsal'], count($this->rooms[$roomKey]['guests']));
        } else {
            $this->rooms[$roomKey]['screens'][$conn->id] = $conn;
        }

        $this->pushSyncState($conn, $ctx, 'hello');
    }

    private function handleClose(TcpConnection $conn): void
    {
        $ctx = $conn->shakeCtx ?? null;
        if (!is_array($ctx)) {
            return;
        }
        $roomKey = (string)$ctx['room_key'];
        if (!isset($this->rooms[$roomKey])) {
            return;
        }
        if ($ctx['role'] === 'guest') {
            $cur = $this->rooms[$roomKey]['guests'][$ctx['subject']] ?? null;
            if ($cur === $conn) {
                unset($this->rooms[$roomKey]['guests'][$ctx['subject']]);
                $this->syncWorkerOnlineGuestsSafe(
                    (int)$ctx['config_id'],
                    (bool)$ctx['is_rehearsal'],
                    count($this->rooms[$roomKey]['guests'])
                );
            }
        } else {
            unset($this->rooms[$roomKey]['screens'][$conn->id]);
        }
        if (empty($this->rooms[$roomKey]['guests']) && empty($this->rooms[$roomKey]['screens'])) {
            unset($this->rooms[$roomKey]);
        }
        $conn->shakeCtx = null;
    }

    private function handleMessage(TcpConnection $conn, string $raw): void
    {
        $ctx = $conn->shakeCtx ?? null;
        if (!is_array($ctx)) {
            $conn->close();
            return;
        }
        $this->msgCount++;
        $msg = json_decode($raw, true);
        if (!is_array($msg) || !isset($msg['type'])) {
            return;
        }
        $type = (string)$msg['type'];
        $nowMs = self::nowMs();

        if ($type === 'ping') {
            $this->sendJson($conn, [
                'type' => 'pong',
                'client_ts' => $msg['client_ts'] ?? null,
                'server_now_ms' => $nowMs,
            ]);
            return;
        }

        if ($type === 'sync_state') {
            $this->pushSyncState($conn, $ctx, 'room_state');
            return;
        }

        if ($type === 'shake_report') {
            if ($ctx['role'] !== 'guest') {
                $this->sendJson($conn, [
                    'type' => 'report_ack',
                    'req_id' => $msg['req_id'] ?? null,
                    'accepted' => false,
                    'code' => 'ROLE_FORBIDDEN',
                    'server_now_ms' => $nowMs,
                ]);
                return;
            }
            $this->reportCount++;
            $roundId = (int)($msg['round_id'] ?? 0);
            $runInstanceId = (string)($msg['run_instance_id'] ?? '');
            $count = (int)($msg['count'] ?? 0);
            $isFinal = !empty($msg['is_final']);

            $res = $this->withStoreRetry(function (RedisShakeStore $store) use ($ctx, $roundId, $runInstanceId, $count, $nowMs, $isFinal): array {
                $meta = $store->getRoomMeta((int)$ctx['config_id'], (bool)$ctx['is_rehearsal']);
                if (($meta['game_config']['rules_version'] ?? 0) === 12 && $meta['game_type'] !== 'shake') {
                    return ['accepted' => false, 'code' => 'GAME_ACTION_REQUIRED'];
                }
                return $store->reportScoreAtomic(
                    (int)$ctx['config_id'],
                    (bool)$ctx['is_rehearsal'],
                    $roundId,
                    $runInstanceId,
                    (string)$ctx['subject'],
                    $count,
                    $nowMs,
                    $isFinal,
                    (int)$this->config['max_cps']
                );
            });

            $this->sendJson($conn, [
                'type' => 'report_ack',
                'req_id' => $msg['req_id'] ?? null,
                'is_final' => $isFinal,
                'accepted' => (bool)($res['accepted'] ?? false),
                'code' => (string)($res['code'] ?? 'ERROR'),
                'confirmed_count' => (int)($res['confirmed_count'] ?? 0),
                'raw_rank' => (int)($res['raw_rank'] ?? 0),
                'gap' => (int)($res['gap'] ?? 0),
                'final_ack' => (bool)($res['final_ack'] ?? false),
                'idempotent_replay' => (bool)($res['idempotent_replay'] ?? false),
                'status' => (string)($res['status'] ?? 'waiting'),
                'state_rev' => (int)($res['state_rev'] ?? 0),
                'run_instance_id' => (string)($res['run_instance_id'] ?? ''),
                'round_end_ms' => (int)($res['round_end_ms'] ?? 0),
                'settle_at_ms' => (int)($res['settle_at_ms'] ?? 0),
                'server_now_ms' => $nowMs,
            ]);
            return;
        }

        if ($type === 'game_action') {
            if ($ctx['role'] !== 'guest') {
                $this->sendJson($conn, [
                    'type' => 'game_action_ack',
                    'req_id' => $msg['req_id'] ?? null,
                    'accepted' => false,
                    'code' => 'ROLE_FORBIDDEN',
                    'server_now_ms' => $nowMs,
                ]);
                return;
            }
            $gameType = InteractGameRegistry::normalizeGameType($msg['game_type'] ?? '');
            $action = trim((string)($msg['action'] ?? ''));
            $payload = is_array($msg['payload'] ?? null) ? $msg['payload'] : $msg;

            if ($gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN && $action === 'rain_report') {
                $this->reportCount++;
                $configId = (int)$ctx['config_id'];
                $isRehearsal = (bool)$ctx['is_rehearsal'];
                $openid = (string)$ctx['subject'];
                $roundId = (int)($payload['round_id'] ?? ($msg['round_id'] ?? 0));
                $runInstanceId = trim((string)($payload['run_instance_id'] ?? ($msg['run_instance_id'] ?? '')));
                $meta = $this->withStoreRetry(fn (RedisShakeStore $s) => $s->getRoomMeta($configId, $isRehearsal));
                if (($meta['game_config']['rules_version'] ?? 0) === 12) {
                    $result = $this->withStoreRetry(fn (RedisShakeStore $s) => (new RedPacketRainGameHandler())->handleGuestAction([
                        'config_id' => $configId, 'is_rehearsal' => $isRehearsal, 'openid' => $openid,
                        'round_id' => $roundId, 'run_instance_id' => $runInstanceId, 'now_ms' => $nowMs,
                        'rt' => ['store' => $s, 'redis' => $this->redis],
                    ], 'rain_report', $payload));
                    $this->sendJson($conn, ['type' => 'game_action_ack', 'req_id' => $msg['req_id'] ?? null,
                        'game_type' => $gameType, 'action' => $action, 'is_final' => !empty($payload['is_final']),
                        'server_now_ms' => $nowMs] + $result);
                    return;
                }
                $score = max(0, (int)($payload['score'] ?? ($payload['count'] ?? 0)));
                $isFinal = !empty($payload['is_final']);
                $detail = [
                    'hit_count' => max(0, (int)($payload['hit_count'] ?? 0)),
                    'jackpot_count' => max(0, (int)($payload['jackpot_count'] ?? 0)),
                    'bomb_count' => max(0, (int)($payload['bomb_count'] ?? 0)),
                    'max_combo' => max(0, (int)($payload['max_combo'] ?? 0)),
                ];
                $justHitJackpot = !empty($payload['just_hit_jackpot']);
                $bonus = max(0, (int)($payload['bonus'] ?? 0));

                $res = $this->withStoreRetry(function (RedisShakeStore $store) use (
                    $configId,
                    $isRehearsal,
                    $roundId,
                    $runInstanceId,
                    $openid,
                    $score,
                    $nowMs,
                    $isFinal,
                    $detail
                ): array {
                    $r = $store->reportScoreAtomic(
                        $configId,
                        $isRehearsal,
                        $roundId,
                        $runInstanceId,
                        $openid,
                        $score,
                        $nowMs,
                        $isFinal,
                        WeddingShakeEngine::RED_PACKET_RAIN_MAX_CPS
                    );
                    if (!empty($r['accepted']) && $runInstanceId !== '') {
                        $store->setPlayerDetail($configId, $isRehearsal, $runInstanceId, $openid, $detail);
                    }
                    return $r;
                });

                $accepted = (bool)($res['accepted'] ?? false);
                $this->sendJson($conn, [
                    'type' => 'game_action_ack',
                    'req_id' => $msg['req_id'] ?? null,
                    'game_type' => InteractGameRegistry::GAME_RED_PACKET_RAIN,
                    'action' => 'rain_report',
                    'is_final' => $isFinal,
                    'accepted' => $accepted,
                    'code' => (string)($res['code'] ?? 'ERROR'),
                    'confirmed_count' => (int)($res['confirmed_count'] ?? 0),
                    'raw_rank' => (int)($res['raw_rank'] ?? 0),
                    'gap' => (int)($res['gap'] ?? 0),
                    'final_ack' => (bool)($res['final_ack'] ?? false),
                    'idempotent_replay' => (bool)($res['idempotent_replay'] ?? false),
                    'status' => (string)($res['status'] ?? 'waiting'),
                    'state_rev' => (int)($res['state_rev'] ?? 0),
                    'run_instance_id' => (string)($res['run_instance_id'] ?? ''),
                    'round_end_ms' => (int)($res['round_end_ms'] ?? 0),
                    'settle_at_ms' => (int)($res['settle_at_ms'] ?? 0),
                    'server_now_ms' => $nowMs,
                ]);

                if ($justHitJackpot && $accepted) {
                    $roomKey = (string)$ctx['room_key'];
                    $lastJackpotMs = $this->jackpotThrottleMs[$roomKey] ?? 0;
                    if (($nowMs - $lastJackpotMs) >= 500 && !empty($this->rooms[$roomKey]['screens'])) {
                        $this->jackpotThrottleMs[$roomKey] = $nowMs;
                        $profiles = $this->readGuestProfilesSafe($configId, $isRehearsal, [$openid]);
                        $prof = $profiles[$openid] ?? [];
                        $evtFrame = (string)json_encode([
                            'type' => 'game_event',
                            'event' => 'rain_jackpot',
                            'game_type' => InteractGameRegistry::GAME_RED_PACKET_RAIN,
                            'config_id' => $configId,
                            'is_rehearsal' => $isRehearsal,
                            'active_round_id' => $roundId,
                            'active_run_instance_id' => $runInstanceId,
                            'jackpot' => [
                                'guest_key' => (string)($prof['guest_key'] ?? $this->signer->publicGuestKey($configId, $isRehearsal, $openid)),
                                'display_nickname' => (string)($prof['display_nickname'] ?? '幸运宾客'),
                                'display_avatar' => (string)($prof['display_avatar'] ?? ''),
                                'bonus' => $bonus,
                                'jackpot_count' => $detail['jackpot_count'],
                            ],
                            'server_now_ms' => $nowMs,
                        ], JSON_UNESCAPED_UNICODE);
                        foreach ($this->rooms[$roomKey]['screens'] as $sConn) {
                            $sConn->send($evtFrame);
                        }
                    }
                }
                return;
            }

            $this->sendJson($conn, [
                'type' => 'game_action_ack',
                'req_id' => $msg['req_id'] ?? null,
                'game_type' => $gameType,
                'action' => $action,
                'accepted' => false,
                'code' => 'UNSUPPORTED_WS_GAME_ACTION',
                'server_now_ms' => $nowMs,
            ]);
            return;
        }

        if ($type === 'stats') {
            if ($ctx['role'] !== 'screen') {
                $this->sendJson($conn, [
                    'type' => 'error',
                    'code' => 'ROLE_FORBIDDEN',
                    'server_now_ms' => $nowMs,
                ]);
                return;
            }
            $roomKey = (string)$ctx['room_key'];
            $room = $this->rooms[$roomKey] ?? null;
            $localGuests = $room ? count($room['guests']) : 0;
            $aggGuests = $room
                ? $this->readRoomOnlineGuestsSafe((int)$ctx['config_id'], (bool)$ctx['is_rehearsal'], $localGuests)
                : 0;
            $this->sendJson($conn, [
                'type' => 'stats',
                'msg_count' => $this->msgCount,
                'report_count' => $this->reportCount,
                'pubsub_event_count' => $this->pubsubEventCount,
                'room_guests' => $aggGuests,
                'local_room_guests' => $localGuests,
                'room_screens' => $room ? count($room['screens']) : 0,
                'server_now_ms' => $nowMs,
            ]);
        }
    }

    /** @param array<string,mixed> $event */
    private function handlePubSubEvent(array $event): void
    {
        $configId = (int)($event['config_id'] ?? 0);
        $isRehearsal = !empty($event['is_rehearsal']);
        $roomKey = self::roomKey($configId, $isRehearsal);
        if (!isset($this->rooms[$roomKey])) {
            return;
        }
        $this->pubsubEventCount++;
        $nowMs = self::nowMs();
        $meta = is_array($event['meta'] ?? null) ? $event['meta'] : null;
        if ($meta === null) {
            $meta = $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getRoomMeta($configId, $isRehearsal));
        }
        $phase = $meta !== null ? WeddingShakeEngine::derivePhase($meta, $nowMs) : (string)($event['status'] ?? 'waiting');
        $stateRev = (int)($meta['state_rev'] ?? ($event['state_rev'] ?? 0));
        $roundId = (int)($meta['active_round_id'] ?? ($event['round_id'] ?? 0));
        $eventName = (string)($event['event'] ?? 'room_updated');

        $this->rooms[$roomKey]['last_sig'] = $roundId . ':' . $stateRev . ':' . $phase;

        $payload = [
            'type' => 'room_event',
            'event' => $eventName,
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal,
            'active_round_id' => $roundId,
            'active_run_instance_id' => (string)($meta['active_run_instance_id'] ?? ($event['run_instance_id'] ?? '')),
            'phase' => $phase,
            'status' => $phase,
            'state_rev' => $stateRev,
            'game_type' => InteractGameRegistry::normalizeGameType($event['game_type'] ?? ($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE)),
            'game_config' => is_array($event['game_config'] ?? null)
                ? $event['game_config']
                : (is_array($meta['game_config'] ?? null) ? $meta['game_config'] : []),
            'meta' => $meta,
            'server_now_ms' => $nowMs,
        ];
        if (isset($event['final_snapshot']) && is_array($event['final_snapshot'])) {
            $payload['final_snapshot'] = $this->anonymizeSnapshot($configId, $isRehearsal, $event['final_snapshot']);
            $this->rooms[$roomKey]['last_finished_sig'] = $roundId . ':' . $stateRev;
        }
        foreach ([
            'guest',
            'joined_count',
            'skin_theme',
            'bg_image_url',
            'bg_opacity',
            'led_safe_margin_pct',
            'join_mode',
            'screen_scene',
            'current_mode',
            'enabled',
            'max_players',
            'rounds_version',
            'game_type',
            'game_config',
            'game_event',
            'game_state',
            'sub_state',
            'jackpot',
            'blessing',
            'blessing_id',
            'cheer',
            'locked_count',
            'box_index',
            'draw_candidates',
            'opened_boxes',
        ] as $extraKey) {
            if (array_key_exists($extraKey, $event)) {
                $payload[$extraKey] = $extraKey === 'guest' && is_array($event[$extraKey])
                    ? $this->anonymizeGuestPayload($configId, $isRehearsal, $event[$extraKey])
                    : $event[$extraKey];
            }
        }

        // 新增、复制和排序未上场节目时，广播仍须保持当前轮次的玩法。
        if ($eventName === 'rounds_updated' && $meta !== null) {
            $payload['game_type'] = $meta['game_type'] ?? 'shake';
            $payload['game_config'] = $meta['game_config'] ?? [];
        }
        $encoded = (string)json_encode($payload, JSON_UNESCAPED_UNICODE);
        foreach ($this->rooms[$roomKey]['guests'] as $gConn) {
            $gConn->send($encoded);
        }
        foreach ($this->rooms[$roomKey]['screens'] as $sConn) {
            $sConn->send($encoded);
        }
    }

    private function tickActiveRooms(): void
    {
        if (empty($this->rooms)) {
            return;
        }
        $nowMs = self::nowMs();
        $nowSec = (int)floor($nowMs / 1000);
        $shouldRefreshOnline = ($nowSec - $this->lastOnlineSyncAt) >= 3;
        if ($shouldRefreshOnline) {
            $this->lastOnlineSyncAt = $nowSec;
        }
        foreach ($this->rooms as $roomKey => &$room) {
            if (empty($room['guests']) && empty($room['screens'])) {
                unset($this->rooms[$roomKey]);
                continue;
            }
            $configId = (int)$room['config_id'];
            $isRehearsal = (bool)$room['is_rehearsal'];
            if ($shouldRefreshOnline && !empty($room['guests'])) {
                $this->syncWorkerOnlineGuestsSafe($configId, $isRehearsal, count($room['guests']));
            }

            try {
                $meta = $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getRoomMeta($configId, $isRehearsal));
            } catch (\Throwable $e) {
                $this->logDiagnostic('tick_meta_err_' . $roomKey, 'tickActiveRooms getRoomMeta error: ' . $e->getMessage());
                continue;
            }
            if ($meta === null) {
                continue;
            }

            $phase = WeddingShakeEngine::derivePhase($meta, $nowMs);
            $roundId = (int)($meta['active_round_id'] ?? 0);
            $stateRev = (int)($meta['state_rev'] ?? 0);
            $runId = (string)($meta['active_run_instance_id'] ?? '');
            $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
            $gameConfig = is_array($meta['game_config'] ?? null) ? $meta['game_config'] : [];
            $gameState = ($runId !== '' && $gameType !== InteractGameRegistry::GAME_SHAKE)
                ? $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getGameState($configId, $isRehearsal, $runId))
                : null;
            if ($gameType === InteractGameRegistry::GAME_RPS_KNOCKOUT && $gameState !== null) {
                $gameState = RpsKnockoutGameHandler::projectPublicGameState(
                    $configId,
                    $isRehearsal,
                    $gameState,
                    null,
                    fn (string $oid): string => $this->signer->publicGuestKey($configId, $isRehearsal, $oid)
                );
            }
            $sig = $roundId . ':' . $stateRev . ':' . $phase;
            if ($gameType === InteractGameRegistry::GAME_LIGHT && $phase === 'running') {
                $gameState = $this->withStoreRetry(fn (RedisShakeStore $s) => LightTogetherGameHandler::progress($s, $configId, $isRehearsal, $meta));
                $sig .= ':' . $gameState['light_count'];
            }

            if ($gameType === InteractGameRegistry::GAME_RED_PACKET_RAIN && $phase === 'running') {
                $sig .= ':' . (int)($gameState['max_combo'] ?? 0);
            }
            // 状态变化自动广播（覆盖 preparing->countdown->running->draining->settling 及 Pub/Sub 兜底）
            if ($sig !== $room['last_sig']) {
                $room['last_sig'] = $sig;
                $cachedScene = $this->readRoomScreenSceneSafe($configId, $isRehearsal);
                if ($phase === 'finished' && ($cachedScene === null || $cachedScene === 'race')) {
                    $cachedScene = 'result';
                }
                $evt = [
                    'type' => 'room_event',
                    'event' => 'phase_tick',
                    'config_id' => $configId,
                    'is_rehearsal' => $isRehearsal,
                    'active_round_id' => $roundId,
                    'active_run_instance_id' => $runId,
                    'phase' => $phase,
                    'status' => $phase,
                    'state_rev' => $stateRev,
                    'game_type' => $gameType,
                    'game_config' => $gameConfig,
                    'game_state' => $gameState,
                    'meta' => $meta,
                    'server_now_ms' => $nowMs,
                ];
                if ($cachedScene !== null) {
                    $evt['screen_scene'] = $cachedScene;
                }
                if ($phase === 'finished' && $roundId > 0) {
                    $snap = $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getFinishedSnapshot($configId, $isRehearsal, $roundId));
                    if ($snap !== null) {
                        $evt['final_snapshot'] = $this->anonymizeSnapshot($configId, $isRehearsal, $snap);
                        $room['last_finished_sig'] = $roundId . ':' . $stateRev;
                    }
                }
                $encoded = (string)json_encode($evt, JSON_UNESCAPED_UNICODE);
                foreach ($room['guests'] as $gConn) {
                    $gConn->send($encoded);
                }
                foreach ($room['screens'] as $sConn) {
                    $sConn->send($encoded);
                }
            }

            // 大屏聚合推送：每房间每 250ms 仅查 1 次 Redis，广播给本房所有大屏（主屏 + 任意数量副屏）
            if (!empty($room['screens'])) {
                if (in_array($phase, ['running', 'draining'], true) && $runId !== '') {
                    $top = $this->withStoreRetry(fn (RedisShakeStore $s): array => $s->getTopScores($configId, $isRehearsal, $runId, 10));
                    if ($gameType === 'heartbeat_stop' || $gameType === 'light_together') {
                        $top = [];
                    }
                    $onlineGuests = $this->readRoomOnlineGuestsSafe($configId, $isRehearsal, count($room['guests']));
                    $rankFrame = (string)json_encode([
                        'type' => 'screen_rank',
                        'config_id' => $configId,
                        'active_round_id' => $roundId,
                        'active_run_instance_id' => $runId,
                        'phase' => $phase,
                        'state_rev' => $stateRev,
                        'game_type' => $gameType,
                        'game_config' => $gameConfig,
                        'game_state' => $gameState,
                        'joined_count' => (int)($meta['joined_count'] ?? 0),
                        'online_guests' => $onlineGuests,
                        'top' => $this->anonymizeTopList($configId, $isRehearsal, $top),
                        'server_now_ms' => $nowMs,
                    ], JSON_UNESCAPED_UNICODE);
                    foreach ($room['screens'] as $sConn) {
                        $sConn->send($rankFrame);
                    }
                } elseif ($phase === 'finished' && $roundId > 0 && $room['last_finished_sig'] !== ($roundId . ':' . $stateRev)) {
                    $snap = $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getFinishedSnapshot($configId, $isRehearsal, $roundId));
                    if ($snap !== null) {
                        $room['last_finished_sig'] = $roundId . ':' . $stateRev;
                        $finScene = $this->readRoomScreenSceneSafe($configId, $isRehearsal);
                        if ($finScene === null || $finScene === 'race') {
                            $finScene = 'result';
                        }
                        $finFrame = (string)json_encode([
                            'type' => 'screen_finished',
                            'config_id' => $configId,
                            'active_round_id' => $roundId,
                            'state_rev' => $stateRev,
                            'game_type' => $gameType,
                            'game_config' => $gameConfig,
                            'game_state' => $gameState,
                            'screen_scene' => $finScene,
                            'final_snapshot' => $this->anonymizeSnapshot($configId, $isRehearsal, $snap),
                            'server_now_ms' => $nowMs,
                        ], JSON_UNESCAPED_UNICODE);
                        foreach ($room['screens'] as $sConn) {
                            $sConn->send($finFrame);
                        }
                    }
                }
            }
        }
        unset($room);
    }

    /** @param array<string,mixed> $ctx */
    private function pushSyncState(TcpConnection $conn, array $ctx, string $msgType): void
    {
        $nowMs = self::nowMs();
        $configId = (int)$ctx['config_id'];
        $isRehearsal = (bool)$ctx['is_rehearsal'];
        $meta = $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getRoomMeta($configId, $isRehearsal));

        $cachedScene = $this->readRoomScreenSceneSafe($configId, $isRehearsal);
        $phaseForScene = $meta !== null ? WeddingShakeEngine::derivePhase($meta, $nowMs) : 'waiting';
        if ($phaseForScene === 'finished' && $cachedScene === 'race') {
            $cachedScene = 'result';
        }
        $gameType = InteractGameRegistry::normalizeGameType($meta['game_type'] ?? InteractGameRegistry::GAME_SHAKE);
        $gameConfig = is_array($meta['game_config'] ?? null) ? $meta['game_config'] : [];
        $activeRunId = (string)($meta['active_run_instance_id'] ?? '');
        $gameState = ($activeRunId !== '' && $gameType !== InteractGameRegistry::GAME_SHAKE)
            ? $this->withStoreRetry(fn (RedisShakeStore $s): ?array => $s->getGameState($configId, $isRehearsal, $activeRunId))
            : null;
        if ($gameType === InteractGameRegistry::GAME_RPS_KNOCKOUT && $gameState !== null) {
            $viewerOpenid = $ctx['role'] === 'guest' ? (string)($ctx['subject'] ?? '') : null;
            $gameState = RpsKnockoutGameHandler::projectPublicGameState(
                $configId,
                $isRehearsal,
                $gameState,
                $viewerOpenid,
                fn (string $oid): string => $this->signer->publicGuestKey($configId, $isRehearsal, $oid)
            );
        }
        if ($gameType === InteractGameRegistry::GAME_LIGHT && $phaseForScene === 'running') {
            $gameState = $this->withStoreRetry(fn (RedisShakeStore $s) => LightTogetherGameHandler::progress(
                $s, $configId, $isRehearsal, $meta, $ctx['role'] === 'guest' ? (string)$ctx['subject'] : null
            ));
        }
        $frame = [
            'type' => $msgType,
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal,
            'role' => $ctx['role'],
            'hydrated' => $meta !== null,
            'phase' => $phaseForScene,
            'state_rev' => (int)($meta['state_rev'] ?? 0),
            'active_round_id' => (int)($meta['active_round_id'] ?? 0),
            'active_run_instance_id' => $activeRunId,
            'game_type' => $gameType,
            'game_config' => $gameConfig,
            'game_state' => $gameState,
            'meta' => $meta,
            'server_now_ms' => $nowMs,
        ];
        if ($cachedScene !== null) {
            $frame['screen_scene'] = $cachedScene;
        }
        if ($ctx['role'] === 'screen') {
            $roomKey = (string)$ctx['room_key'];
            $localGuests = isset($this->rooms[$roomKey]) ? count($this->rooms[$roomKey]['guests']) : 0;
            $frame['online_guests'] = $this->readRoomOnlineGuestsSafe($configId, $isRehearsal, $localGuests);
        }

        if ($ctx['role'] === 'guest') {
            $frame['joined'] = false;
            $frame['joined_round_id'] = 0;
        }

        if ($meta !== null) {
            $phase = (string)$frame['phase'];
            $roundId = (int)$frame['active_round_id'];
            $runId = (string)$frame['active_run_instance_id'];
            if ($ctx['role'] === 'guest') {
                if ($phase === 'finished' && $roundId > 0) {
                    $lookup = $this->withStoreRetry(
                        fn (RedisShakeStore $s): array => $s->getFinishedPlayerLookup($configId, $isRehearsal, $roundId, (string)$ctx['subject'])
                    );
                    if (is_array($lookup['result'] ?? null)) {
                        unset($lookup['result']['openid']);
                    }
                    $frame['finished_lookup'] = $lookup;
                    $joinedFinished = !empty($lookup['participated']);
                    $frame['joined'] = $joinedFinished;
                    $frame['joined_round_id'] = $joinedFinished ? $roundId : 0;
                } elseif ($runId !== '' && in_array($phase, ['preparing', 'countdown', 'running', 'draining', 'settling'], true)) {
                    $frame['player_state'] = $this->withStoreRetry(
                        fn (RedisShakeStore $s): array => $s->getPlayerRunState($configId, $isRehearsal, $runId, (string)$ctx['subject'])
                    );
                    $inRoster = !empty($frame['player_state']['in_roster']);
                    if ($inRoster && in_array($gameType, ['red_packet_rain', 'heartbeat_stop'], true)) {
                        $frame['player_state']['detail'] = $this->withStoreRetry(
                            fn (RedisShakeStore $s): array => $s->playerDetail($configId, $isRehearsal, $runId, (string)$ctx['subject'])
                        );
                    }
                    $frame['joined'] = $inRoster;
                    $frame['joined_round_id'] = $inRoster ? $roundId : 0;
                } elseif ($phase === 'waiting' && $roundId > 0) {
                    $joinedWaiting = $this->withStoreRetry(
                        fn (RedisShakeStore $s): bool => $s->isJoinedWaiting($configId, $isRehearsal, $roundId, (string)$ctx['subject'])
                    );
                    $frame['joined'] = $joinedWaiting;
                    $frame['joined_round_id'] = $joinedWaiting ? $roundId : 0;
                }
            } else {
                if ($phase === 'finished' && $roundId > 0) {
                    $snap = $this->withStoreRetry(
                        fn (RedisShakeStore $s): ?array => $s->getFinishedSnapshot($configId, $isRehearsal, $roundId)
                    );
                    $frame['final_snapshot'] = $snap !== null ? $this->anonymizeSnapshot($configId, $isRehearsal, $snap) : null;
                } elseif ($runId !== '' && in_array($phase, ['running', 'draining'], true)) {
                    $top = $this->withStoreRetry(
                        fn (RedisShakeStore $s): array => $s->getTopScores($configId, $isRehearsal, $runId, 10)
                    );
                    $frame['top'] = $this->anonymizeTopList($configId, $isRehearsal, $top);
                }
            }
        }

        $this->sendJson($conn, $frame);
    }

    /** @param array<string,mixed> $guest */
    private function anonymizeGuestPayload(int $configId, bool $isRehearsal, array $guest): array
    {
        if (empty($guest['guest_key']) && !empty($guest['openid'])) {
            $guest['guest_key'] = $this->signer->publicGuestKey($configId, $isRehearsal, (string)$guest['openid']);
        }
        unset($guest['openid'], $guest['id']);
        return $guest;
    }

    /** @param array<int,array<string,mixed>> $top */
    private function anonymizeTopList(int $configId, bool $isRehearsal, array $top): array
    {
        $openids = [];
        foreach ($top as $item) {
            if (is_array($item) && !empty($item['openid'])) {
                $openids[] = (string)$item['openid'];
            }
        }
        $profiles = $this->readGuestProfilesSafe($configId, $isRehearsal, $openids);

        foreach ($top as $idx => $item) {
            if (is_array($item)) {
                $oid = (string)($item['openid'] ?? '');
                $prof = $oid !== '' ? ($profiles[$oid] ?? null) : null;
                if (is_array($prof)) {
                    if (empty($item['display_nickname']) && !empty($prof['display_nickname'])) {
                        $item['display_nickname'] = (string)$prof['display_nickname'];
                    }
                    if (empty($item['display_avatar']) && isset($prof['display_avatar'])) {
                        $item['display_avatar'] = (string)$prof['display_avatar'];
                    }
                    if (empty($item['seq_no']) && !empty($prof['seq_no'])) {
                        $item['seq_no'] = (int)$prof['seq_no'];
                    }
                }
                if (empty($item['guest_key']) && $oid !== '') {
                    $item['guest_key'] = !empty($prof['guest_key'])
                        ? (string)$prof['guest_key']
                        : $this->signer->publicGuestKey($configId, $isRehearsal, $oid);
                }
                unset($item['openid'], $item['id']);
                $top[$idx] = $item;
            }
        }
        return $top;
    }

    /** @param array<string,mixed> $snapshot */
    private function anonymizeSnapshot(int $configId, bool $isRehearsal, array $snapshot): array
    {
        $openids = [];
        foreach (['winners', 'top10'] as $k) {
            foreach ((array)($snapshot[$k] ?? []) as $row) {
                if (is_array($row) && !empty($row['openid'])) {
                    $openids[] = (string)$row['openid'];
                }
            }
        }
        $profiles = $this->readGuestProfilesSafe($configId, $isRehearsal, $openids);
        if (!empty($profiles)) {
            foreach (['winners', 'top10'] as $k) {
                if (!isset($snapshot[$k]) || !is_array($snapshot[$k])) {
                    continue;
                }
                foreach ($snapshot[$k] as $idx => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $oid = (string)($row['openid'] ?? '');
                    $prof = $oid !== '' ? ($profiles[$oid] ?? null) : null;
                    if (is_array($prof)) {
                        if (empty($row['display_nickname']) && !empty($prof['display_nickname'])) {
                            $row['display_nickname'] = (string)$prof['display_nickname'];
                        }
                        if (empty($row['display_avatar']) && isset($prof['display_avatar'])) {
                            $row['display_avatar'] = (string)$prof['display_avatar'];
                        }
                        if (empty($row['seq_no']) && !empty($prof['seq_no'])) {
                            $row['seq_no'] = (int)$prof['seq_no'];
                        }
                    }
                    $snapshot[$k][$idx] = $row;
                }
            }
        }
        return WeddingShakeEngine::anonymizePublicSnapshot(
            $snapshot,
            fn (string $oid): string => $this->signer->publicGuestKey($configId, $isRehearsal, $oid)
        );
    }

    /**
     * @param string[] $openids
     * @return array<string,array<string,mixed>>
     */
    private function readGuestProfilesSafe(int $configId, bool $isRehearsal, array $openids): array
    {
        if (empty($openids)) {
            return [];
        }
        try {
            return $this->withStoreRetry(
                fn (RedisShakeStore $s): array => $s->getGuestProfiles($configId, $isRehearsal, $openids)
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function readRoomScreenSceneSafe(int $configId, bool $isRehearsal): ?string
    {
        try {
            return $this->withStoreRetry(
                fn (RedisShakeStore $s): ?string => $s->getRoomScreenScene($configId, $isRehearsal)
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function syncWorkerOnlineGuestsSafe(int $configId, bool $isRehearsal, int $count): void
    {
        try {
            $this->withStoreRetry(function (RedisShakeStore $s) use ($configId, $isRehearsal, $count): void {
                $s->reportWorkerOnlineGuests($configId, $isRehearsal, $this->workerTag, $count, 10);
            });
        } catch (\Throwable $e) {
            // 非致命统计上报失败不影响连接主流程
        }
    }

    private function readRoomOnlineGuestsSafe(int $configId, bool $isRehearsal, int $fallbackCount): int
    {
        try {
            return $this->withStoreRetry(
                fn (RedisShakeStore $s): int => $s->getRoomOnlineGuests($configId, $isRehearsal, $fallbackCount)
            );
        } catch (\Throwable $e) {
            return max(0, $fallbackCount);
        }
    }

    /**
     * @template T
     * @param callable(RedisShakeStore):T $fn
     * @return T
     */
    private function withStoreRetry(callable $fn)
    {
        try {
            return $fn($this->ensureRedis());
        } catch (\Throwable $e) {
            $this->resetRedis();
            return $fn($this->ensureRedis());
        }
    }

    /** @param array<string,mixed> $data */
    private function sendJson(TcpConnection $conn, array $data): void
    {
        $conn->send((string)json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private static function roomKey(int $configId, bool $isRehearsal): string
    {
        return $configId . ':' . ($isRehearsal ? '1' : '0');
    }

    private static function nowMs(): int
    {
        return (int)round(microtime(true) * 1000);
    }
}
