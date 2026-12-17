<?php
declare(strict_types=1);

namespace app\common\service\interact;

/**
 * 婚礼现场摇一摇高频热态存储契约（Phase 0 P0-1~P0-4 加固版）。
 */
interface ShakeStoreInterface
{
    public function getRoomMeta(int $configId, bool $isRehearsal): ?array;

    /**
     * 统一原子版本约束的房间 Meta 写入器（全系统唯一合法的房间状态缓存写入通道）：
     * - meta 不存在：允许写入；
     * - meta 存在且 incoming.state_rev < current.state_rev：严格拒绝（严禁旧版本覆盖新状态）；
     * - meta 存在且 incoming.state_rev > current.state_rev：原子替换写入；
     * - meta 存在且 incoming.state_rev == current.state_rev：仅当 $allowSameRevRepair=true
     *   且 (active_round_id, active_run_instance_id, status) 完全一致时允许幂等刷新，否则严格拒绝。
     *
     * @return array{written:bool,code:string,current_rev:int}
     */
    public function writeRoomMetaGuarded(
        int $configId,
        bool $isRehearsal,
        array $meta,
        bool $allowSameRevRepair = false,
        int $ttlSec = 86400
    ): array;

    /**
     * 获取带唯一持有者令牌的分布式互斥锁；成功返回非空 token，失败返回 null。
     */
    public function acquireLock(string $lockKey, int $ttlSec = 5): ?string;

    /**
     * 原子校验持有者令牌后释放互斥锁，严禁误删其他进程在锁过期后获取的新锁。
     */
    public function releaseLock(string $lockKey, string $ownerToken): bool;

    /**
     * 原子入场准入：
     * - waiting：入等待名单；
     * - preparing / countdown：同步入花名册 + rank(ZADD NX 0) 并刷新 joined_count；
     * - running 及之后：明确拒绝 ROUND_ALREADY_STARTED。
     * - $maxPlayers > 0 时在单次原子操作内强制单场人数上限（未入场且已满则 ROOM_FULL）；
     * - $globalMaxActivePlayers > 0 时在单次原子操作内强制全服活动人数上限（未在全服集合且已满则 GLOBAL_CAPACITY_FULL）。
     *
     * @return array{joined:bool,admitted_to_current_run:bool,code:string,phase:string,run_instance_id:string,joined_count:int}
     */
    public function joinRoundAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $openid,
        int $nowMs,
        int $maxPlayers = 0,
        int $globalMaxActivePlayers = 0,
        int $globalWindowMs = 1800000
    ): array;

    /**
     * 原子 CAS 开赛初始化（单次 Lua 校验活跃轮次、state_rev、幂等 init_done）。
     *
     * @return array{ok:bool,code:string,initialized:bool,joined_count:int,state_rev:int,meta:array}
     */
    public function casStartRunOnce(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        int $nowMs,
        array $nextMeta,
        int $ttlSec = 86400
    ): array;

    /**
     * 数据库确认开赛后，将 Redis 从 initializing 原子转为 preparing，避免未提交状态提前计分。
     *
     * @return array{ok:bool,code:string,state_rev:int}
     */
    public function activateStartRun(int $configId, bool $isRehearsal, int $roundId, string $runInstanceId, int $stateRev, int $joinedCount): array;

    /**
     * 原子记分与真幂等终值确认。
     */
    public function reportScoreAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        string $openid,
        int $clientCount,
        int $nowMs,
        bool $isFinal,
        int $maxCps = 16
    ): array;

    /**
     * 原子冻结排行榜与四重严格核验（P0-2 彻底封堵所有局部异常与多出成员）：
     * 1) alive_marker 存在；
     * 2) roster 存在且 SCARD(roster) >= required_count，且 frozen_rank 与 roster 成员【双向完全一致】（防删人、防换人、防多出未报名成员）；
     * 3) final_ack 与 final_scores 成员【双向完全一致】且每个已确认终值与冻结榜分数【严格相等】；
     * 4) PHP 读回数量必须与 Lua 冻结返回数量严格一致（防冻结与读回之间数据丢失）。
     *
     * @return array{
     *   ok:bool,
     *   anomaly_reason:string,
     *   scores:array<string,int>,
     *   final_acked_openids:string[],
     *   roster_count:int,
     *   active_shaker_count:int,
     *   final_ack_count:int,
     *   missing_roster_count:int,
     *   regressed_final_count:int
     * }
     */
    public function freezeRunAtomic(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $nowMs,
        int $expectedJoinedCount = 0
    ): array;

    /**
     * 检查进行中开赛实例的核心 Redis 数据（alive_marker 归属 round_id / roster / rank）是否完整，
     * 严格校对 alive_marker === (string)$roundId，彻底杜绝跨轮复用旧实例 ID 串分。
     */
    public function isRunDataIntact(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedJoinedCount
    ): bool;

    /** @return array<int,array{openid:string,score:int,raw_rank:int}> */
    public function getTopScores(int $configId, bool $isRehearsal, string $runInstanceId, int $limit = 10): array;

    /** @return array{in_roster:bool,confirmed_count:int,raw_rank:int,final_ack:bool} */
    public function getPlayerRunState(int $configId, bool $isRehearsal, string $runInstanceId, string $openid): array;

    /** 仅供开赛前检查，正式候选人以开赛时冻结的名单为准。 */
    public function waitingRoster(int $id, bool $mode, int $roundId): array;

    /** 返回当前场次开赛时冻结的报名名单，仅用于服务端。 */
    public function roster(int $id, bool $mode, string $run): array;

    public function playerDetail(int $id, bool $mode, string $run, string $oid): array;

    /** 空宾客标识表示封存，返回真实人数，封存后送光返回 -1。 */
    public function light(int $id, bool $mode, string $run, string $oid): int;

    public function recordRainCombo(int $id, bool $mode, string $run, int $combo): void;

    public function detailCount(int $id, bool $mode, string $run): int;

    public function getJoinedCount(int $configId, bool $isRehearsal, int $roundId): int;

    public function isJoinedWaiting(int $configId, bool $isRehearsal, int $roundId, string $openid): bool;

    /**
     * 等待厅人数落库节流门：高频集中入场时按固定窗口（默认 500ms）合并触发 DB UPDATE，
     * 消除 500 人同时入场对同一轮次行的写锁热点，同时保证 Redis 全丢后 DB 留存非零人数拦截空场开赛。
     */
    public function shouldSyncWaitingJoinedCountToDb(int $configId, bool $isRehearsal, int $roundId, int $throttleMs = 500): bool;

    /**
     * 写入终态缓存（含 __ready__ 哨兵的 final_players Hash），并通过 $allowWriteMeta
     * 结合 DB 权威当前轮次与 writeRoomMetaGuarded() 严格控制是否允许写 meta，
     * 且同时校验 final_snapshot / final_players / winners_history / meta 的真实写入结果。
     *
     * @param array<string,array<string,mixed>> $playerResults
     * @param string[] $newWinnerOpenids
     * @return array{ok:bool,snapshot_written:bool,players_written:bool,meta_written:bool,code:string}
     */
    public function saveFinishedCache(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        ?array $metaIfAllowed,
        bool $allowWriteMeta,
        array $finalSnapshot,
        array $playerResults,
        array $newWinnerOpenids,
        int $ttlSec = 86400
    ): array;

    public function getFinishedSnapshot(int $configId, bool $isRehearsal, int $roundId): ?array;

    /**
     * 三态读取已结束轮次的宾客冻结成绩（P0-4：严格区分缓存缺失 / 未参赛 / 真实零分或得分）：
     * - cache_ready=false: final_players 缓存缺失，绝不返回假 0 分，应触发统一重建；
     * - cache_ready=true, participated=false: 缓存完整，该宾客未参加本轮；
     * - cache_ready=true, participated=true: result 为真实冻结成绩（含准确 final_acked）。
     *
     * @return array{cache_ready:bool,participated:bool,result:?array}
     */
    public function getFinishedPlayerLookup(int $configId, bool $isRehearsal, int $roundId, string $openid): array;

    /**
     * 释放指定房间已入场宾客在全服活跃集合中的占用名额；$openids 为空时按房间前缀清理。
     *
     * @param string[] $openids
     */
    public function releaseGlobalActivePlayers(int $configId, bool $isRehearsal, array $openids = []): void;

    public function clearRehearsalNamespace(int $configId): void;

    /**
     * 写入单房宾客公开档案热缓存（供 Workerman WS 零 SQL 补齐实时榜与领奖台头像昵称）。
     *
     * @param array<string,mixed> $profile
     */
    public function upsertGuestProfile(
        int $configId,
        bool $isRehearsal,
        string $openid,
        array $profile,
        int $ttlSec = 86400
    ): void;

    /**
     * 批量读取单房宾客公开档案热缓存（1 次 Redis HMGET，严格 0 SQL）。
     *
     * @param string[] $openids
     * @return array<string,array<string,mixed>>
     */
    public function getGuestProfiles(int $configId, bool $isRehearsal, array $openids): array;

    /**
     * 缓存房间当前大屏场景（welcome/waiting/race/result），供 Workerman WS 零 SQL 透传。
     */
    public function setRoomScreenScene(int $configId, bool $isRehearsal, string $scene, int $ttlSec = 86400): void;

    public function getRoomScreenScene(int $configId, bool $isRehearsal): ?string;

    /**
     * 多 Worker 房间在线宾客计数上报与聚合查询（解决 reusePort 多进程只看单 Worker 连接数的问题）。
     */
    public function reportWorkerOnlineGuests(
        int $configId,
        bool $isRehearsal,
        string $workerTag,
        int $count,
        int $ttlSec = 10
    ): void;

    public function getRoomOnlineGuests(int $configId, bool $isRehearsal, int $fallbackCount = 0): int;

    /**
     * 原子分配单房单模式下严格递增的宾客序号（替代并发竞态的 MAX(seq_no)+1）。
     */
    public function nextGuestSeqNo(int $configId, bool $isRehearsal, int $dbMaxSeqNo = 0): int;

    /**
     * 写入指定开赛实例的通用游戏状态（如星河抽奖滚屏/盲盒翻牌状态、猜拳局态等）。
     *
     * @param array<string,mixed> $state
     */
    public function setGameState(
        int $configId,
        bool $isRehearsal,
        string $runInstanceId,
        array $state,
        int $ttlSec = 86400
    ): bool;

    /**
     * 读取指定开赛实例的通用游戏状态；不存在时返回 null。
     *
     * @return array<string,mixed>|null
     */
    public function getGameState(int $configId, bool $isRehearsal, string $runInstanceId): ?array;

    /**
     * 写入指定开赛实例中单个宾客的游戏明细（如红包雨命中/连击统计、心动卡点耗时等）。
     * $onlyIfAbsent === true 时仅当该宾客尚无明细记录时写入（底层对应 HSETNX），已存在返回 false。
     *
     * @param array<string,mixed> $detail
     */
    public function setPlayerDetail(
        int $configId,
        bool $isRehearsal,
        string $runInstanceId,
        string $openid,
        array $detail,
        bool $onlyIfAbsent = false,
        int $ttlSec = 86400
    ): bool;

    /**
     * 读取指定开赛实例中全部宾客的游戏明细映射（openid => decodedArray）。
     *
     * @return array<string,array<string,mixed>>
     */
    public function getAllPlayerDetails(int $configId, bool $isRehearsal, string $runInstanceId): array;
}
