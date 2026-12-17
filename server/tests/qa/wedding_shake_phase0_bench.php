<?php
declare(strict_types=1);

/**
 * 婚礼现场摇一摇 Phase 0 并发协议与 Lua 引擎压测套件。
 *
 * 支持两种模式：
 *   1. --mode=inmemory（默认，本机无 Redis 可直接跑通全套协议、0-SQL、多场隔离、500人终值一致性验证）
 *   2. --mode=redis（在具备 phpredis + Redis 8.4 的隔离测试环境执行真实 Lua 脚本延迟与吞吐压测；
 *      仅使用独立测试命名空间 config_id=990001..990002，结束后仅清理自身测试 Key，严禁 FLUSHDB）
 *
 * 示例：
 *   php server/tests/qa/wedding_shake_phase0_bench.php --mode=inmemory
 *   php server/tests/qa/wedding_shake_phase0_bench.php --mode=redis --redis-host=127.0.0.1 --redis-port=6379
 */

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

use app\common\service\interact\InMemoryShakeStore;
use app\common\service\interact\RedisShakeStore;
use app\common\service\interact\RoundPersistenceInterface;
use app\common\service\interact\ShakeStoreInterface;
use app\common\service\interact\WeddingShakeEngine;

$opts = getopt('', ['mode::', 'redis-host::', 'redis-port::', 'redis-pass::']);
$mode = (string)($opts['mode'] ?? 'inmemory');

final class BenchRoundRepo implements RoundPersistenceInterface
{
    public array $rounds = [];
    public array $records = [];
    public array $rooms = [];
    public int $queryCount = 0;

    private function rk(int $cid, bool $reh): string
    {
        return $cid . ':' . ($reh ? '1' : '0');
    }

    public function seed(array $round): void
    {
        $this->rounds[(int)$round['id']] = $round;
    }

    public function findRoomState(int $configId, bool $isRehearsal): ?array
    {
        $this->queryCount++;
        return $this->rooms[$this->rk($configId, $isRehearsal)] ?? null;
    }

    public function findRound(int $roundId): ?array
    {
        $this->queryCount++;
        return $this->rounds[$roundId] ?? null;
    }

    public function findNextWaitingRound(int $configId, bool $isRehearsal): ?array
    {
        $this->queryCount++;
        foreach ($this->rounds as $r) {
            if ((int)$r['config_id'] === $configId && ((int)$r['is_rehearsal'] === 1) === $isRehearsal && (string)$r['status'] === 'waiting') {
                return $r;
            }
        }
        return null;
    }

    public function findRoundRecords(int $roundId): array
    {
        $this->queryCount++;
        return $this->records[$roundId] ?? [];
    }

    public function bumpRoundJoinedCount(int $roundId, string $runInstanceId, int $joinedCount): void
    {
        $this->queryCount++;
        if (isset($this->rounds[$roundId]) && (string)($this->rounds[$roundId]['run_instance_id'] ?? '') === $runInstanceId) {
            $this->rounds[$roundId]['joined_count'] = max((int)($this->rounds[$roundId]['joined_count'] ?? 0), $joinedCount);
        }
    }

    public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool
    {
        $this->queryCount++;
        if (!isset($this->rounds[$roundId]) || (string)($this->rounds[$roundId]['status'] ?? '') !== 'waiting') {
            return false;
        }
        $this->rounds[$roundId]['joined_count'] = max((int)($this->rounds[$roundId]['joined_count'] ?? 0), $joinedCount);
        return true;
    }

    public function beginStartRoundTransaction(int $configId, bool $isRehearsal, int $roundId, int $expectedStateRev, array $roundFields): array
    {
        $this->queryCount++;
        $rk = $this->rk($configId, $isRehearsal);
        $curRev = (int)(($this->rooms[$rk] ?? [])['state_rev'] ?? 1);
        if ($expectedStateRev > 0 && $curRev !== $expectedStateRev) {
            return ['ok' => false, 'code' => 'REV_CONFLICT', 'status' => 'waiting', 'prev_state_rev' => $curRev, 'room_state_rev' => $curRev, 'resumed_initializing' => false];
        }
        $nextRev = $curRev + 1;
        $runId = (string)($roundFields['run_instance_id'] ?? '');
        $this->rounds[$roundId] = array_merge($this->rounds[$roundId], [
            'status' => 'initializing',
            'run_instance_id' => $runId,
            'prepare_start_ms' => (int)($roundFields['prepare_start_ms'] ?? 0),
            'countdown_start_ms' => (int)($roundFields['countdown_start_ms'] ?? 0),
            'round_start_ms' => (int)($roundFields['round_start_ms'] ?? 0),
            'round_end_ms' => (int)($roundFields['round_end_ms'] ?? 0),
            'settle_at_ms' => (int)($roundFields['settle_at_ms'] ?? 0),
            'joined_count' => (int)($roundFields['joined_count'] ?? 0),
        ]);
        $this->rooms[$rk] = [
            'config_id' => $configId,
            'is_rehearsal' => $isRehearsal ? 1 : 0,
            'active_round_id' => $roundId,
            'active_run_instance_id' => $runId,
            'status' => 'initializing',
            'state_rev' => $nextRev,
        ];
        return ['ok' => true, 'code' => 'OK', 'status' => 'initializing', 'prev_state_rev' => $curRev, 'room_state_rev' => $nextRev, 'resumed_initializing' => false];
    }

    public function finalizeStartRoundTransaction(int $configId, bool $isRehearsal, int $roundId, string $runInstanceId, int $expectedStateRev, int $actualJoinedCount): array
    {
        $this->queryCount++;
        $rk = $this->rk($configId, $isRehearsal);
        $this->rounds[$roundId]['status'] = 'preparing';
        $this->rounds[$roundId]['joined_count'] = max((int)($this->rounds[$roundId]['joined_count'] ?? 0), $actualJoinedCount);
        $this->rooms[$rk]['status'] = 'preparing';
        return ['ok' => true, 'code' => 'OK', 'status' => 'preparing', 'room_state_rev' => $expectedStateRev];
    }

    public function abortStartRoundTransaction(int $configId, bool $isRehearsal, int $roundId, string $runInstanceId, int $expectedStateRev, string $reason): array
    {
        $this->queryCount++;
        $rk = $this->rk($configId, $isRehearsal);
        $nextRev = $expectedStateRev + 1;
        $this->rounds[$roundId]['status'] = 'waiting';
        $this->rounds[$roundId]['run_instance_id'] = '';
        $this->rooms[$rk]['status'] = 'waiting';
        $this->rooms[$rk]['active_run_instance_id'] = '';
        $this->rooms[$rk]['state_rev'] = $nextRev;
        return ['ok' => true, 'code' => 'OK', 'status' => 'waiting', 'room_state_rev' => $nextRev];
    }

    public function cancelCountdownTransaction(int $configId, bool $isRehearsal, int $roundId, string $expectedRunInstanceId, int $expectedStateRev): array
    {
        $this->queryCount++;
        return ['ok' => false, 'code' => 'UNSUPPORTED_IN_BENCH', 'status' => 'unknown', 'room_state_rev' => 1];
    }

    public function earlyStopRoundTransaction(int $configId, bool $isRehearsal, int $roundId, string $expectedRunInstanceId, int $expectedStateRev, int $newEndMs, int $newSettleMs, int $nowMs): array
    {
        $this->queryCount++;
        return ['ok' => false, 'code' => 'UNSUPPORTED_IN_BENCH', 'status' => 'unknown', 'room_state_rev' => 1];
    }

    public function getHistoricalWinnerOpenids(int $configId, bool $isRehearsal): array
    {
        $this->queryCount++;
        $out = [];
        foreach ($this->records as $rows) {
            foreach ($rows as $r) {
                if ((int)$r['config_id'] === $configId && ((int)$r['is_rehearsal'] === 1) === $isRehearsal && (int)$r['is_winner'] === 1) {
                    $out[(string)$r['openid']] = true;
                }
            }
        }
        return array_keys($out);
    }

    public function getUsedClaimCodes(int $configId, bool $isRehearsal): array
    {
        $this->queryCount++;
        $out = [];
        foreach ($this->records as $rows) {
            foreach ($rows as $r) {
                if ((int)$r['config_id'] === $configId && ((int)$r['is_rehearsal'] === 1) === $isRehearsal && !empty($r['active_claim_key'])) {
                    $out[(string)$r['active_claim_key']] = true;
                }
            }
        }
        return array_keys($out);
    }

    public function cancelRoundTransaction(int $configId, bool $isRehearsal, int $roundId, int $expectedStateRev, string $reason): array
    {
        $this->queryCount++;
        return ['ok' => false, 'code' => 'UNSUPPORTED_IN_BENCH', 'status' => 'unknown', 'room_state_rev' => 1, 'is_room_current_round' => false];
    }

    public function markRoundAnomalyTransaction(int $configId, bool $isRehearsal, int $roundId, string $expectedRunInstanceId, string $reason): array
    {
        $this->queryCount++;
        return ['ok' => false, 'code' => 'UNSUPPORTED_IN_BENCH', 'status' => 'unknown', 'room_state_rev' => 1, 'is_room_current_round' => false];
    }

    public function commitSettlementTransaction(int $roundId, string $runInstanceId, array $records, array $roundUpdate): array
    {
        $this->queryCount++;
        $existing = $this->rounds[$roundId];
        $rk = $this->rk((int)$existing['config_id'], (int)$existing['is_rehearsal'] === 1);
        $curRev = (int)(($this->rooms[$rk] ?? [])['state_rev'] ?? 1);
        if ((string)$existing['status'] === 'finished') {
            $snap = (array)($existing['top_snapshot'] ?? []);
            return [
                'committed' => false,
                'status' => 'finished',
                'code' => 'ALREADY_FINISHED',
                'top_snapshot' => $snap,
                'tie_break' => (array)($existing['tie_break'] ?? []),
                'winner_openids' => array_map(static fn ($w) => (string)$w['openid'], (array)($snap['winners'] ?? [])),
                'records' => $this->records[$roundId] ?? [],
                'room_state_rev' => $curRev,
                'tx_ms' => 0.1,
            ];
        }
        $this->records[$roundId] = $records;
        $this->rounds[$roundId] = array_merge($existing, $roundUpdate);
        $nextRev = $curRev + 1;
        $this->rooms[$rk] = [
            'config_id' => (int)$existing['config_id'],
            'is_rehearsal' => (int)$existing['is_rehearsal'],
            'active_round_id' => $roundId,
            'active_run_instance_id' => $runInstanceId,
            'status' => 'finished',
            'state_rev' => $nextRev,
        ];
        $snap = (array)$roundUpdate['top_snapshot'];
        return [
            'committed' => true,
            'status' => 'finished',
            'code' => 'OK',
            'top_snapshot' => $snap,
            'tie_break' => (array)$roundUpdate['tie_break'],
            'winner_openids' => array_map(static fn ($w) => (string)$w['openid'], (array)$snap['winners']),
            'records' => $records,
            'room_state_rev' => $nextRev,
            'tx_ms' => 0.1,
        ];
    }
}

$percentile = static function (array $samples, float $p): float {
    if (empty($samples)) {
        return 0.0;
    }
    sort($samples, SORT_NUMERIC);
    $idx = (int)min(count($samples) - 1, max(0, (int)ceil(count($samples) * $p) - 1));
    return (float)$samples[$idx];
};

$redisClient = null;
/** @var ShakeStoreInterface $store */
if ($mode === 'redis') {
    if (!class_exists(\Redis::class)) {
        fwrite(STDERR, "[FAIL] phpredis extension is not loaded; run --mode=redis on a host with phpredis.\n");
        exit(1);
    }
    $redisClient = new \Redis();
    $host = (string)($opts['redis-host'] ?? '127.0.0.1');
    $port = (int)($opts['redis-port'] ?? 6379);
    $pass = (string)($opts['redis-pass'] ?? '');
    $redisClient->connect($host, $port, 2.0);
    if ($pass !== '') {
        $redisClient->auth($pass);
    }
    $store = new RedisShakeStore($redisClient);
} else {
    $store = new InMemoryShakeStore();
}

$repo = new BenchRoundRepo();
$engine = new WeddingShakeEngine($store, $repo);

$runScenario = static function (
    string $name,
    int $configId,
    int $players,
    int $rounds,
    int $ticksPerRound = 10
) use ($engine, $repo, $percentile): array {
    $baseMs = 1766000000000 + $configId * 1000000;
    $reportLatenciesMs = [];
    $finalLatenciesMs = [];
    $settleLatenciesMs = [];
    $hotPathSqlDelta = 0;
    $finalTotal = 0;
    $finalAcked = 0;
    $consistencyMismatches = 0;

    for ($r = 1; $r <= $rounds; $r++) {
        $roundId = $configId * 100 + $r;
        $repo->seed([
            'id' => $roundId,
            'config_id' => $configId,
            'is_rehearsal' => 0,
            'status' => 'waiting',
            'duration_sec' => 30,
            'winner_limit' => 6,
            'allow_repeat_winner' => 0,
            'prize_name' => '伴手礼#' . $r,
        ]);

        $t0 = $baseMs + $r * 60000;
        for ($i = 1; $i <= $players; $i++) {
            $engine->joinRound($configId, false, $roundId, "g_{$configId}_{$i}", $t0 - 2000);
        }

        $runId = "bench_{$configId}_{$r}";
        $started = $engine->startRound($configId, false, $roundId, 0, $t0, $runId);
        if (!$started['ok']) {
            throw new RuntimeException("startRound failed in {$name} round {$r}: " . $started['code']);
        }
        $rs = $started['meta']['round_start_ms'];
        $re = $started['meta']['round_end_ms'];
        $sa = $started['meta']['settle_at_ms'];

        // 热路径：中段校验 + 开赛确认 + 赛中上报 + 500 人集中终值提交 + 大屏轮询（硬断言 0 SQL）
        $sqlBefore = $repo->queryCount;
        $expectedClientScores = [];

        // 1) 倒计时中段校验 & 2) 开赛确认（热路径只读）
        for ($i = 1; $i <= $players; $i++) {
            $oid = "g_{$configId}_{$i}";
            $engine->getGuestState($configId, false, $oid, $t0 + 4800);
            $engine->getGuestState($configId, false, $oid, $rs);
        }

        // 3) 赛中多轮错峰上报
        for ($tick = 1; $tick <= $ticksPerRound; $tick++) {
            $nowTick = $rs + (int)floor(($tick / $ticksPerRound) * 28000);
            for ($i = 1; $i <= $players; $i++) {
                $oid = "g_{$configId}_{$i}";
                $targetScore = $tick * (5 + ($i % 7));
                $s0 = microtime(true);
                $rep = $engine->reportScore($configId, false, $roundId, $runId, $oid, $targetScore, $nowTick, false);
                $reportLatenciesMs[] = (microtime(true) - $s0) * 1000.0;
                if (!$rep['accepted']) {
                    throw new RuntimeException("report rejected unexpectedly: {$rep['code']}");
                }
                $expectedClientScores[$oid] = $rep['confirmed_count'];
            }
            $engine->getScreenState($configId, false, $nowTick, 10);
        }

        // 4) 结束瞬间全员集中提交终值包
        for ($i = 1; $i <= $players; $i++) {
            $oid = "g_{$configId}_{$i}";
            $finalTarget = ($expectedClientScores[$oid] ?? 0) + ($i % 5) + 1;
            $s0 = microtime(true);
            $rep = $engine->reportScore($configId, false, $roundId, $runId, $oid, $finalTarget, $re + 200, true);
            $finalLatenciesMs[] = (microtime(true) - $s0) * 1000.0;
            $finalTotal++;
            if ($rep['accepted'] && $rep['final_ack']) {
                $finalAcked++;
                $expectedClientScores[$oid] = $rep['confirmed_count'];
            }
        }

        $hotPathSqlDelta += ($repo->queryCount - $sqlBefore);

        // 5) 冻结与结算
        $s0 = microtime(true);
        $settled = $engine->settleRound($roundId, $sa);
        $settleLatenciesMs[] = (microtime(true) - $s0) * 1000.0;
        if (!$settled['ok']) {
            throw new RuntimeException("settleRound failed in {$name} round {$r}: " . $settled['code']);
        }

        // 校验手机确认成绩 vs DB 落库成绩 vs 大屏快照 100% 一致
        $dbMap = [];
        foreach ($repo->records[$roundId] as $rec) {
            $dbMap[(string)$rec['openid']] = (int)$rec['score'];
        }
        foreach ($expectedClientScores as $oid => $score) {
            if (($dbMap[$oid] ?? -1) !== $score) {
                $consistencyMismatches++;
            }
        }
        $screenFinal = $engine->getScreenState($configId, false, $sa + 100, 10);
        if (($screenFinal['final_snapshot']['winners'] ?? []) !== ($settled['top_snapshot']['winners'] ?? [])) {
            $consistencyMismatches++;
        }
    }

    return [
        'name' => $name,
        'players' => $players,
        'rounds' => $rounds,
        'hot_path_sql' => $hotPathSqlDelta,
        'report_ops' => count($reportLatenciesMs),
        'report_p95_ms' => round($percentile($reportLatenciesMs, 0.95), 3),
        'final_ack_rate_pct' => $finalTotal > 0 ? round(($finalAcked / $finalTotal) * 100.0, 2) : 0.0,
        'final_p95_ms' => round($percentile($finalLatenciesMs, 0.95), 3),
        'settle_max_ms' => round(max($settleLatenciesMs), 3),
        'consistency_mismatches' => $consistencyMismatches,
    ];
};

$results = [];
try {
    if ($mode === 'inmemory') {
        foreach ([10, 100, 300, 500, 2000] as $size) {
            $results[] = $runScenario("V12 {$size}人单轮", 991000 + $size, $size, 1, 5);
        }
    }
    $results[] = $runScenario('200人 x 10轮稳定性', 990001, 200, 10, 8);
    $results[] = $runScenario('500人 x 5轮高并发+终值峰值', 990002, 500, 5, 8);
    $results[] = $runScenario('双场隔离验证-场A(250人)', 990003, 250, 2, 6);
    $results[] = $runScenario('双场隔离验证-场B(250人)', 990004, 250, 2, 6);

    echo "=== Wedding Shake Phase 0 Benchmark ({$mode}) ===\n";
    foreach ($results as $r) {
        echo sprintf(
            "- %-24s | SQL=%d | ops=%d | report_P95=%.3fms | final_ACK=%.2f%% (P95=%.3fms) | settle_max=%.3fms | mismatch=%d\n",
            $r['name'],
            $r['hot_path_sql'],
            $r['report_ops'],
            $r['report_p95_ms'],
            $r['final_ack_rate_pct'],
            $r['final_p95_ms'],
            $r['settle_max_ms'],
            $r['consistency_mismatches']
        );
        if ($r['hot_path_sql'] !== 0 || $r['final_ack_rate_pct'] < 100.0 || $r['consistency_mismatches'] !== 0) {
            throw new RuntimeException('Phase 0 bench gate failed on scenario: ' . $r['name']);
        }
    }
    echo "[PASS] All Phase 0 benchmark scenarios satisfied 0-SQL, 100% final ACK, and 100% consistency gates.\n";
} finally {
    if ($redisClient instanceof \Redis) {
        foreach ([990001, 990002, 990003, 990004] as $cid) {
            $it = null;
            while (($keys = $redisClient->scan($it, 'la:wshake:' . $cid . ':*', 500)) !== false) {
                if (!empty($keys)) {
                    $redisClient->del($keys);
                }
            }
        }
    }
}
