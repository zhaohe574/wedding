<?php
declare(strict_types=1);

namespace app\common\service\interact;

/**
 * 互动轮次与房间权威状态持久化契约（P0-1 / P0-3：统一行锁互斥 + DB 权威房间指针）。
 */
interface RoundPersistenceInterface
{
    /**
     * 读取 DB 权威房间指针（active_round_id / active_run_instance_id / state_rev / status），
     * 用于 Redis meta 丢失时防止历史轮次接管或同轮重开清零。
     */
    public function findRoomState(int $configId, bool $isRehearsal): ?array;

    public function findRound(int $roundId): ?array;

    /**
     * 查找该房间待开赛（waiting）的第一个轮次，供全新等待厅缓存占位使用，避免 active_round_id=0。
     */
    public function findNextWaitingRound(int $configId, bool $isRehearsal): ?array;

    /** @return array<int,array<string,mixed>> */
    public function findRoundRecords(int $roundId): array;

    /**
     * 倒计时/准备期迟到入场时单调抬升 DB 独立持久化人数（绑定 run_instance_id 防止串实例）。
     */
    public function bumpRoundJoinedCount(int $roundId, string $runInstanceId, int $joinedCount): void;

    /**
     * 等待厅报名后持久化已报名人数，用于 Redis 全量丢失时阻止空名单继续开赛。
     */
    public function bumpWaitingRoundJoinedCount(int $roundId, int $joinedCount): bool;

    /**
     * 两阶段开赛第一阶段（waiting/anomaly -> initializing）：
     * - 校验 run_instance_id 跨轮全局唯一（绝不允许复用旧轮次实例 ID）；
     * - 同一实例幂等重试 initializing 时允许直接继续完成 Redis 初始化；
     * - 行锁 + state_rev 条件更新原子落盘 initializing，绝不在 Redis 就绪前提前对外宣布 preparing。
     *
     * @param array<string,mixed> $roundFields
     * @return array{ok:bool,code:string,status:string,prev_state_rev:int,room_state_rev:int,resumed_initializing:bool}
     */
    public function beginStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        array $roundFields
    ): array;

    /**
     * 两阶段开赛第二阶段（initializing -> preparing）：
     * Redis 初始化全部成功后原子转正为 preparing 并同步实际花名册人数。
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int}
     */
    public function finalizeStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        int $actualJoinedCount
    ): array;

    /**
     * 两阶段开赛补偿事务（initializing -> waiting）：
     * 当 Redis 初始化失败或前次进程中断遗留未完成 initializing 时，按版本安全回滚至 waiting，
     * 绝不遗留半启动活动轮次，也绝不把尚未开赛的轮次误判为 MID_RACE_CACHE_LOST(anomaly)。
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int}
     */
    public function abortStartRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $runInstanceId,
        int $expectedStateRev,
        string $reason
    ): array;

    /**
     * P0-2：取消倒计时走 DB 行锁 + 轮次/实例/state_rev 严格条件更新原子事务，
     * 锁过期后恢复的旧请求绝不可能覆盖新轮次或把已作废比赛改回 waiting！
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int}
     */
    public function cancelCountdownTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        int $expectedStateRev
    ): array;

    /**
     * P0-2：提前结束走 DB 行锁 + 轮次/实例/state_rev 严格条件更新原子事务。
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int}
     */
    public function earlyStopRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        int $expectedStateRev,
        int $newEndMs,
        int $newSettleMs,
        int $nowMs
    ): array;

    /** @return string[] */
    public function getHistoricalWinnerOpenids(int $configId, bool $isRehearsal): array;

    /** @return string[] */
    public function getUsedClaimCodes(int $configId, bool $isRehearsal): array;

    /**
     * P0-1：作废与结算共用同一轮次行锁（SELECT ... FOR UPDATE）与条件更新，
     * 返回 is_room_current_round 告知调用方是否允许触碰 Redis meta（P0-3：非当前轮作废严禁写 meta）。
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int,is_room_current_round:bool}
     */
    public function cancelRoundTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        int $expectedStateRev,
        string $reason
    ): array;

    /**
     * P0-1：异常暂停（anomaly）同样必须走同一轮次行锁事务，严禁覆盖已 finished / cancelled 终态，
     * 并严格校验 run_instance_id、合法前置态及 affected_rows === 1。
     *
     * @return array{ok:bool,code:string,status:string,room_state_rev:int,is_room_current_round:bool}
     */
    public function markRoundAnomalyTransaction(
        int $configId,
        bool $isRehearsal,
        int $roundId,
        string $expectedRunInstanceId,
        string $reason
    ): array;

    /**
     * P0-1：MySQL 单事务结算（与 cancelRoundTransaction 共用同一轮次 FOR UPDATE 行锁）：
     * - 校验 status、run_instance_id、合法前置态及 affected_rows === 1；
     * - 同事务内同步更新 DB 房间权威指针（递增 state_rev）；
     * - 返回 tx_ms（真实 MySQL 事务耗时毫秒）供性能观测。
     *
     * @param array<int,array<string,mixed>> $records
     * @param array<string,mixed> $roundUpdate
     * @return array{committed:bool,status:string,code:string,top_snapshot:array,tie_break:array,winner_openids:string[],records:array<int,array<string,mixed>>,room_state_rev:int,tx_ms:float}
     */
    public function commitSettlementTransaction(
        int $roundId,
        string $runInstanceId,
        array $records,
        array $roundUpdate
    ): array;
}
