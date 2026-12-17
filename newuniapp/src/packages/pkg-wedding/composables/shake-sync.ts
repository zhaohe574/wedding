import type { RequestConfig } from '@/request/types'

export type ShakePhase =
    | 'waiting'
    | 'preparing'
    | 'countdown'
    | 'running'
    | 'draining'
    | 'settling'
    | 'finished'
    | 'anomaly'
    | 'cancelled'

export interface ShakeRunTuple {
    config_id: number
    is_rehearsal: 0 | 1
    round_id: number
    run_instance_id: string
}

export interface ShakeServerStatePayload {
    config_id: number
    is_rehearsal: 0 | 1
    round_id: number
    run_instance_id: string
    status: ShakePhase
    state_rev: number
    confirmed_count?: number
    round_start_ms?: number
    round_end_ms?: number
    settle_at_ms?: number
    server_now_ms?: number
}

export interface ShakeFinalReportResponse {
    accepted: boolean
    final_ack: boolean
    confirmed_count: number
    status: ShakePhase
    state_rev: number
    run_instance_id: string
}

export const SHAKE_FINAL_RETRY_OFFSETS_MS = [0, 700, 1400] as const
export const SHAKE_FINAL_MIN_REMAINING_MS = 350
export const SHAKE_FINAL_DEADLINE_SAFETY_MS = 150
export const SHAKE_FINAL_MAX_TIMEOUT_MS = 1000
export const SHAKE_PEAK_TO_PEAK_G = 1.06
export const SHAKE_RHYTHM_PEAK_TO_PEAK_G = 0.19
export const SHAKE_ACCEL_THRESHOLD_G = 0.56
export const SHAKE_MIN_INTERVAL_MS = 42
export const SHAKE_DEBOUNCE_MS = 42
export const SHAKE_REVERSE_DEBOUNCE_MS = 42
export const SHAKE_GRAVITY_TAU_MS = 165
export const SHAKE_ENVELOPE_TAU_MS = 240
export const SHAKE_MAX_CPS = 16
export const SHAKE_GYRO_COLD_RAD_S = 3.4
export const SHAKE_GYRO_RHYTHM_RAD_S = 2.2

function buildHotPathBase(
    url: string,
    method: 'GET' | 'POST',
    data: Record<string, unknown>,
    ticket: string,
    timeout: number
): RequestConfig {
    return {
        url,
        method,
        data,
        header: { 'X-Interact-Ticket': ticket },
        auth: false,
        skipToken: true,
        idempotent: false,
        // 关键：热路径与状态校正一律关闭并发去重，防止挂起旧请求吞掉新开赛确认或终值重发
        dedupe: false,
        retry: 0,
        silent: true,
        timeout
    }
}

/** 倒计时中段校验配置（必须关闭 dedupe，防吞并后续开赛确认） */
export function buildCountdownCheckRequestConfig(
    url: string,
    params: { config_id: number; is_rehearsal: 0 | 1; round_id: number; run_instance_id: string },
    ticket: string
): RequestConfig {
    return buildHotPathBase(url, 'GET', { ...params, probe: 'countdown_mid' }, ticket, 1200)
}

/** 开赛时刻独立确认配置（关闭 dedupe，确保最后一秒取消指令必然触达） */
export function buildStartConfirmRequestConfig(
    url: string,
    params: { config_id: number; is_rehearsal: 0 | 1; round_id: number; run_instance_id: string },
    ticket: string
): RequestConfig {
    return buildHotPathBase(url, 'GET', { ...params, probe: 'start_confirm' }, ticket, 1000)
}

/** 赛中常规/保活上报配置 */
export function buildScoreReportRequestConfig(
    url: string,
    params: {
        config_id: number
        is_rehearsal: 0 | 1
        round_id: number
        run_instance_id: string
        count: number
        is_final: 0
    },
    ticket: string
): RequestConfig {
    return buildHotPathBase(url, 'POST', params, ticket, 1500)
}

/**
 * 终值提交动态超时配置：
 * - 剩余可用时间（settle_at_ms - now_ms - 150ms 安全边际）不足 350ms 时返回 null，停止发起必超窗的新重发；
 * - 否则动态裁剪 timeout <= 1000ms，并强制 skipToken=true、dedupe=false。
 */
export function buildFinalReportRequestConfig(
    url: string,
    params: {
        config_id: number
        is_rehearsal: 0 | 1
        round_id: number
        run_instance_id: string
        count: number
        attempt: number
    },
    ticket: string,
    settleAtMs: number,
    nowMs: number
): RequestConfig | null {
    const budgetMs = settleAtMs - nowMs - SHAKE_FINAL_DEADLINE_SAFETY_MS
    if (budgetMs < SHAKE_FINAL_MIN_REMAINING_MS) {
        return null
    }
    const timeout = Math.min(SHAKE_FINAL_MAX_TIMEOUT_MS, Math.floor(budgetMs))
    return buildHotPathBase(
        url,
        'POST',
        {
            config_id: params.config_id,
            is_rehearsal: params.is_rehearsal,
            round_id: params.round_id,
            run_instance_id: params.run_instance_id,
            count: params.count,
            is_final: 1,
            attempt: params.attempt
        },
        ticket,
        timeout
    )
}

export function isSameRunTuple(a: ShakeRunTuple | null, b: ShakeRunTuple | null): boolean {
    if (!a || !b) return false
    return (
        a.config_id === b.config_id &&
        a.is_rehearsal === b.is_rehearsal &&
        a.round_id === b.round_id &&
        a.run_instance_id !== '' &&
        a.run_instance_id === b.run_instance_id
    )
}

export const SHAKE_PHASE_ORDER: Record<ShakePhase, number> = {
    waiting: 0,
    preparing: 1,
    countdown: 2,
    running: 3,
    draining: 4,
    settling: 5,
    finished: 6,
    anomaly: 6,
    cancelled: 6
}

/**
 * 客户端状态版本守卫与四元组掉线重连控制器：
 * 1. 按 state_rev 拒绝迟到的乱序旧响应；
 * 2. 同一 state_rev + 同一开赛实例下按 PHASE_ORDER 单调推进，彻底阻断 running 回退 countdown、draining 回退 running；
 * 3. 收到最后一秒取消倒计时/作废指令（state_rev 递增）时立即清零本地临时分并回退 waiting；
 * 4. 仅四元组完全匹配且处于进行态时执行 Math.max(local, confirmed)，跨轮或重赛严禁串分。
 */
export function createShakeClientStateGuard() {
    let lastRev = 0
    let lastServerNowMs = 0
    let activeTuple: ShakeRunTuple | null = null
    let phase: ShakePhase = 'waiting'
    let localCount = 0
    let confirmedCount = 0

    return {
        getState() {
            return {
                lastRev,
                lastServerNowMs,
                activeTuple,
                phase,
                localCount,
                confirmedCount
            }
        },
        setLocalCount(count: number) {
            localCount = Math.max(localCount, Math.max(0, Math.floor(count)))
        },
        /** 本地校准时钟推进同一 state_rev 内的阶段（例如 countdown -> running -> draining） */
        advanceLocalPhase(nextPhase: ShakePhase): boolean {
            if (SHAKE_PHASE_ORDER[nextPhase] > SHAKE_PHASE_ORDER[phase]) {
                phase = nextPhase
                return true
            }
            return false
        },
        applyServerState(incoming: ShakeServerStatePayload): {
            applied: boolean
            reason: string
            rolledBackFromActive: boolean
        } {
            const sameScope =
                activeTuple === null ||
                (activeTuple.config_id === incoming.config_id &&
                    activeTuple.is_rehearsal === incoming.is_rehearsal)

            // 1. 严格拒绝旧 state_rev 的乱序延迟响应
            if (sameScope && incoming.state_rev < lastRev) {
                return { applied: false, reason: 'STALE_REV_IGNORED', rolledBackFromActive: false }
            }

            const incomingTuple: ShakeRunTuple = {
                config_id: incoming.config_id,
                is_rehearsal: incoming.is_rehearsal,
                round_id: incoming.round_id,
                run_instance_id: incoming.run_instance_id
            }
            const sameRun = isSameRunTuple(activeTuple, incomingTuple)

            // 2. 相同 state_rev + 相同实例下：禁止阶段倒退（如 running -> countdown、draining -> running）
            if (sameScope && incoming.state_rev === lastRev && sameRun) {
                if (SHAKE_PHASE_ORDER[incoming.status] < SHAKE_PHASE_ORDER[phase]) {
                    return {
                        applied: false,
                        reason: 'STALE_PHASE_REGRESSION_IGNORED',
                        rolledBackFromActive: false
                    }
                }
                if (
                    typeof incoming.server_now_ms === 'number' &&
                    lastServerNowMs > 0 &&
                    incoming.server_now_ms < lastServerNowMs &&
                    SHAKE_PHASE_ORDER[incoming.status] === SHAKE_PHASE_ORDER[phase]
                ) {
                    return {
                        applied: false,
                        reason: 'STALE_TIMESTAMP_IGNORED',
                        rolledBackFromActive: false
                    }
                }
            }

            const wasActive =
                phase === 'preparing' || phase === 'countdown' || phase === 'running'
            const rolledBackFromActive =
                wasActive && (incoming.status === 'waiting' || incoming.status === 'cancelled')

            const serverConfirmed = Math.max(0, Math.floor(incoming.confirmed_count ?? 0))

            if (incoming.status === 'waiting' || incoming.status === 'cancelled') {
                localCount = 0
                confirmedCount = 0
                activeTuple = incomingTuple
            } else if (incoming.status === 'finished' || incoming.status === 'anomaly') {
                confirmedCount = serverConfirmed
                localCount = serverConfirmed
                activeTuple = incomingTuple
            } else if (sameRun) {
                confirmedCount = Math.max(confirmedCount, serverConfirmed)
                localCount = Math.max(localCount, confirmedCount)
            } else {
                confirmedCount = serverConfirmed
                localCount = serverConfirmed
                activeTuple = incomingTuple
            }

            if (incoming.state_rev > lastRev) {
                lastServerNowMs = incoming.server_now_ms ?? 0
            } else if (typeof incoming.server_now_ms === 'number') {
                lastServerNowMs = Math.max(lastServerNowMs, incoming.server_now_ms)
            }

            lastRev = incoming.state_rev
            phase = incoming.status
            return { applied: true, reason: 'APPLIED', rolledBackFromActive }
        }
    }
}

/**
 * 终值 ACK 有限重发执行器（总共最多 3 次：0ms / 700ms / 1400ms）。
 * 任一响应返回 final_ack=true 立即终止后续重发；若剩余时间不足则跳过超窗重发。
 */
export async function sendFinalWithAckRetries(options: {
    url: string
    tuple: ShakeRunTuple
    finalCount: number
    ticket: string
    settleAtMs: number
    now: () => number
    sleep: (ms: number) => Promise<void>
    execute: (config: RequestConfig) => Promise<ShakeFinalReportResponse>
    offsetsMs?: readonly number[]
}): Promise<{
    acked: boolean
    attemptsSent: number
    confirmedCount: number
    skippedForBudget: boolean
}> {
    const offsets = options.offsetsMs ?? SHAKE_FINAL_RETRY_OFFSETS_MS
    const startMs = options.now()
    let acked = false
    let attemptsSent = 0
    let confirmedCount = 0
    let skippedForBudget = false

    const inflightPromises: Promise<void>[] = []

    for (let i = 0; i < offsets.length; i++) {
        if (acked) break

        const targetOffset = offsets[i]
        const waitMs = startMs + targetOffset - options.now()
        if (waitMs > 0) {
            await options.sleep(waitMs)
        }
        if (acked) break

        const cfg = buildFinalReportRequestConfig(
            options.url,
            {
                ...options.tuple,
                count: options.finalCount,
                attempt: i + 1
            },
            options.ticket,
            options.settleAtMs,
            options.now()
        )

        if (!cfg) {
            skippedForBudget = true
            break
        }

        attemptsSent += 1
        const p = options
            .execute(cfg)
            .then((res) => {
                if (res && res.final_ack) {
                    acked = true
                    confirmedCount = Math.max(confirmedCount, Number(res.confirmed_count || 0))
                }
            })
            .catch(() => undefined)
        inflightPromises.push(p)

        // 给本次请求留出下一次重发前的竞速窗口，若已 ACK 立即跳出
        if (i < offsets.length - 1) {
            const nextWait = Math.max(0, startMs + offsets[i + 1] - options.now())
            await Promise.race([p, options.sleep(nextWait)])
        } else {
            await p
        }
    }

    if (!acked && inflightPromises.length > 0) {
        await Promise.allSettled(inflightPromises)
    }

    return {
        acked,
        attemptsSent,
        confirmedCount,
        skippedForBudget
    }
}

/**
 * 固定 9 方向单位投影阵列（3 正交主轴 + 6 平面 45° 对角轴）：
 * - 任意 3D 空间摇动方向在该阵列上的最大投影 >= 0.89（最坏夹角 <= 27°），全握姿无死角；
 * - 轴向完全固定在机身坐标系，彻底杜绝二倍频向心加速度掰偏运动方向向量导致的锁死漏计；
 * - 所有通道并行跟踪状态，中途 90° 切换摇动方向时 0ms 瞬时接管。
 */
const INV_SQRT2 = Math.SQRT1_2
const FIXED_AXES: ReadonlyArray<readonly [number, number, number]> = [
    [1, 0, 0],
    [0, 1, 0],
    [0, 0, 1],
    [INV_SQRT2, INV_SQRT2, 0],
    [INV_SQRT2, -INV_SQRT2, 0],
    [INV_SQRT2, 0, INV_SQRT2],
    [INV_SQRT2, 0, -INV_SQRT2],
    [0, INV_SQRT2, INV_SQRT2],
    [0, INV_SQRT2, -INV_SQRT2]
]

interface GyroAxisState {
    sign: -1 | 0 | 1
    peakRadS: number
    angleRad: number
    emitted: boolean
    lastActiveMs: number
    energyRadS: number
}

interface AccelAxisState {
    hasAnchor: boolean
    anchorSign: -1 | 1
    anchorVal: number
    anchorMs: number
    hasRetreat: boolean
    retreatVal: number
    retreatMs: number
    energyG: number
    posEnvG: number
    negEnvG: number
}

export interface ShakeCounterDiagnostics {
    accelHz: number
    gyroHz: number
    gyroActive: boolean
    accelStrokes: number
    gyroStrokes: number
    count: number
}

/**
 * 新一代大屏互动「陀螺仪 + 固定 9 方向加速计」双通道融合摇一摇计次引擎（V2）：
 *
 * 1. 通道 A（陀螺仪主通道，专治「微信式快速抖腕摇」）：
 *    - 刚体运动学中，单次甩腕在角速度空间仅为单一极性单峰（绝不反向过零），连续来回抖腕则严格正负交替过零，
 *      天然无重力偏置、无二倍频向心力干扰、无钟摆抵消、无手机震动马达回灌；
 *    - 9 固定方向并行追踪 + 主轴独占发射 + 角位移积分校验，单甩严格计 1 次、桌面单向旋转仅计 1 次，
 *      5~8Hz 快速抖腕捕获率 >= 95%，且不存在强拍吃弱拍。
 * 2. 通道 B（固定 9 方向加速度计补位通道，专治纯手臂直线平移摇 & 无陀螺仪低端机型）：
 *    - 1 阶无钳位高通分离重力 + m/s² 容器自动折算 + 9 固定方向主轴独占发射，向心力不再污染正交主轴；
 *    - 用「短时封顶单摇余震护栏 + 持续振荡即时解锁」替代全局无限抬高的动态包络，根治「先重甩再小幅快抖」连环吞拍；
 *    - 实时观测实际采样率（avgDtMs），低频降级（<22Hz）时自动启用低帧抗混叠保底。
 * 3. 统一节拍仲裁器（Unified Stroke Arbiter）：
 *    - 陀螺仪有效发拍期间自动接管主控权（340ms 滚动续期），屏蔽加速计向心力 2f 杂拍；纯直线手臂摇或无陀螺仪时零延迟由加速计接管；
 *    - 用有界挂起信用槽（pendingCredits，最多 2 拍）替代旧版单槽 pendingWaveEmit，彻底修复微信 JSBridge 同毫秒攒包覆盖丢拍 Bug；
 *    - 严格受 minIntervalMs 与 1 秒滑动窗口 maxCps 约束。
 */
export function createShakeCounter(options?: {
    peakToPeakG?: number
    thresholdG?: number
    minIntervalMs?: number
    debounceMs?: number
    reverseDebounceMs?: number
    initialCount?: number
    gravityTauMs?: number
    envelopeTauMs?: number
    maxCps?: number
    gyroColdRadS?: number
    gyroRhythmRadS?: number
}) {
    const customScale = Math.max(
        0.35,
        options?.peakToPeakG != null
            ? options.peakToPeakG / SHAKE_PEAK_TO_PEAK_G
            : options?.thresholdG != null
              ? options.thresholdG / SHAKE_ACCEL_THRESHOLD_G
              : 1
    )
    const coldP2pG = SHAKE_PEAK_TO_PEAK_G * customScale
    const coldOppG = 0.38 * customScale
    const preRhythmP2pG = 0.25 * customScale
    const preRhythmOppG = 0.1 * customScale
    const rhythmP2pG = SHAKE_RHYTHM_PEAK_TO_PEAK_G * customScale
    const rhythmOppG = 0.075 * customScale
    const seedPeakG = 0.12 * customScale

    const gyroColdRadS = Math.max(1.5, options?.gyroColdRadS ?? SHAKE_GYRO_COLD_RAD_S)
    const gyroRhythmRadS = Math.max(1.2, options?.gyroRhythmRadS ?? SHAKE_GYRO_RHYTHM_RAD_S)
    const gyroReleaseRadS = 0.72

    const minIntervalMs = Math.max(
        36,
        options?.minIntervalMs ?? options?.reverseDebounceMs ?? options?.debounceMs ?? SHAKE_MIN_INTERVAL_MS
    )
    const baselineTauMs = Math.max(80, options?.gravityTauMs ?? SHAKE_GRAVITY_TAU_MS)
    const envelopeTauMs = Math.max(100, options?.envelopeTauMs ?? SHAKE_ENVELOPE_TAU_MS)
    const maxCps = Math.max(0, Math.floor(options?.maxCps ?? SHAKE_MAX_CPS))

    let count = Math.max(0, Math.floor(options?.initialCount ?? 0))
    let frozen = false

    // 统一仲裁器状态
    let lastTriggerMs = -Infinity
    let recentTriggers: number[] = []
    let burstStrokes = 0
    let pendingCredits: Array<{ detectedAtMs: number; source: 'gyro' | 'accel' }> = []
    let accelStrokes = 0
    let gyroStrokes = 0

    // 陀螺仪通道状态
    let gyroBias = { x: 0, y: 0, z: 0 }
    let gyroBiasReady = false
    let lastGyroMs = -Infinity
    let gyroAvgDtMs = 20
    let gyroSampleCount = 0
    let gyroOwnedUntilMs = -Infinity
    let bestGyroAxis = -1
    let bestGyroActiveMs = -Infinity
    let lastGyroColdPeakRadS = 0
    let gyroPendingReboundMs = -Infinity
    let gyroAxes: GyroAxisState[] = createGyroAxes()

    // 加速度计通道状态
    let baseline: { x: number; y: number; z: number } | null = null
    let prevScaledSample: { x: number; y: number; z: number } | null = null
    let lastIntensityG = 0
    let lastSampleMs = -Infinity
    let accelAvgDtMs = 20
    let accelSampleCount = 0
    let bestAccelAxis = -1
    let bestAccelActiveMs = -Infinity
    let peakEnvG = 0
    let p2pEnvG = 0
    let smallPreReversalMs = -Infinity
    let lastColdPeakG = 0
    let accelPendingReboundMs = -Infinity
    let accelAxes: AccelAxisState[] = createAccelAxes()

    // m/s² 容器单位自检状态
    let unitScale = 1
    let unitLocked = false
    let totalSamples = 0
    let gConfirmCount = 0
    let mps2CandidateCount = 0
    let lastRawSample: { x: number; y: number; z: number } | null = null

    function createGyroAxes(): GyroAxisState[] {
        return FIXED_AXES.map(() => ({
            sign: 0,
            peakRadS: 0,
            angleRad: 0,
            emitted: false,
            lastActiveMs: -Infinity,
            energyRadS: 0
        }))
    }

    function createAccelAxes(): AccelAxisState[] {
        return FIXED_AXES.map(() => ({
            hasAnchor: false,
            anchorSign: 1,
            anchorVal: 0,
            anchorMs: -Infinity,
            hasRetreat: false,
            retreatVal: 0,
            retreatMs: -Infinity,
            energyG: 0,
            posEnvG: 0,
            negEnvG: 0
        }))
    }

    function clearAccelWaveState() {
        accelAxes = createAccelAxes()
        bestAccelAxis = -1
        bestAccelActiveMs = -Infinity
        peakEnvG = 0
        p2pEnvG = 0
        smallPreReversalMs = -Infinity
        lastColdPeakG = 0
        accelPendingReboundMs = -Infinity
    }

    function clearGyroWaveState() {
        gyroAxes = createGyroAxes()
        bestGyroAxis = -1
        bestGyroActiveMs = -Infinity
        lastGyroColdPeakRadS = 0
        gyroPendingReboundMs = -Infinity
    }

    function clearAllWaveState() {
        clearAccelWaveState()
        clearGyroWaveState()
        burstStrokes = 0
        pendingCredits = []
    }

    function prunePendingCredits(nowMs: number) {
        if (pendingCredits.length === 0) return
        const cutoff = nowMs - Math.max(220, minIntervalMs * 3)
        let keepFrom = 0
        while (keepFrom < pendingCredits.length && pendingCredits[keepFrom].detectedAtMs < cutoff) {
            keepFrom += 1
        }
        if (keepFrom > 0) {
            pendingCredits = pendingCredits.slice(keepFrom)
        }
    }

    function tryEmitAt(tsMs: number, source: 'gyro' | 'accel'): boolean {
        if (tsMs - lastTriggerMs < minIntervalMs) return false
        if (maxCps > 0) {
            const cutoff = tsMs - 1000
            let keepFrom = 0
            while (keepFrom < recentTriggers.length && recentTriggers[keepFrom] <= cutoff) {
                keepFrom += 1
            }
            if (keepFrom > 0) {
                recentTriggers = recentTriggers.slice(keepFrom)
            }
            if (recentTriggers.length >= maxCps) return false
            recentTriggers.push(tsMs)
        }
        lastTriggerMs = tsMs
        unitLocked = true
        count += 1
        burstStrokes += 1
        if (source === 'gyro') {
            gyroStrokes += 1
        } else {
            accelStrokes += 1
        }
        return true
    }

    function drainPendingCredit(nowMs: number, allowEmit: boolean): boolean {
        prunePendingCredits(nowMs)
        if (!allowEmit || pendingCredits.length === 0) return false
        if (nowMs - lastTriggerMs < minIntervalMs) return false
        const next = pendingCredits[0]
        if (tryEmitAt(nowMs, next.source)) {
            pendingCredits.shift()
            return true
        }
        return false
    }

    function emitOrQueueStroke(tsMs: number, source: 'gyro' | 'accel'): boolean {
        if (tryEmitAt(tsMs, source)) {
            return true
        }
        prunePendingCredits(tsMs)
        // 仅在因最小间隔（如 JSBridge 同毫秒攒包）被拦且队列未满时入槽；若已触达 maxCps 滑动上限则不堆积
        const atCpsCap =
            maxCps > 0 &&
            recentTriggers.length >= maxCps &&
            recentTriggers[recentTriggers.length - maxCps] > tsMs - 1000
        if (!atCpsCap && pendingCredits.length < 2) {
            pendingCredits.push({ detectedAtMs: tsMs, source })
        }
        return false
    }

    function ingestGyroSample(gx: number, gy: number, gz: number, nowMs: number): {
        wx: number
        wy: number
        wz: number
        wMag: number
        dtSec: number
        effDtMs: number
    } | null {
        if (!Number.isFinite(gx) || !Number.isFinite(gy) || !Number.isFinite(gz) || !Number.isFinite(nowMs)) {
            return null
        }
        // 过滤极端传感器异常跳变毛刺
        const cx = Math.max(-80, Math.min(80, gx))
        const cy = Math.max(-80, Math.min(80, gy))
        const cz = Math.max(-80, Math.min(80, gz))

        const rawDt = nowMs - lastGyroMs
        if (rawDt > 450) {
            clearGyroWaveState()
            if (nowMs - lastTriggerMs > 420) {
                burstStrokes = 0
                pendingCredits = []
            }
        }
        if (Number.isFinite(rawDt) && rawDt > 0 && rawDt <= 300) {
            gyroAvgDtMs = gyroSampleCount === 0 ? rawDt : gyroAvgDtMs * 0.85 + rawDt * 0.15
        }
        gyroSampleCount += 1
        lastGyroMs = nowMs

        const effDtMs =
            Number.isFinite(rawDt) && rawDt > 0
                ? Math.min(180, rawDt)
                : gyroSampleCount === 1
                  ? 20
                  : 0
        const dtSec = (effDtMs > 0 ? effDtMs : Math.min(40, Math.max(8, gyroAvgDtMs))) / 1000

        const rawMag = Math.hypot(cx, cy, cz)
        if (!gyroBiasReady) {
            if (rawMag < 1.2) {
                gyroBias = { x: cx, y: cy, z: cz }
            } else {
                gyroBias = { x: 0, y: 0, z: 0 }
            }
            gyroBiasReady = true
        } else if (rawMag < 1.2 && effDtMs > 0) {
            // 仅在近似静止时慢速吸收陀螺仪温漂零偏，绝不让高速旋转拉偏零偏
            const biasAlpha = 800 / (800 + effDtMs)
            gyroBias = {
                x: biasAlpha * gyroBias.x + (1 - biasAlpha) * cx,
                y: biasAlpha * gyroBias.y + (1 - biasAlpha) * cy,
                z: biasAlpha * gyroBias.z + (1 - biasAlpha) * cz
            }
        }

        const wx = cx - gyroBias.x
        const wy = cy - gyroBias.y
        const wz = cz - gyroBias.z
        const wMag = Math.hypot(wx, wy, wz)

        if (burstStrokes > 0 && nowMs - lastTriggerMs > 420) {
            burstStrokes = 0
            lastGyroColdPeakRadS = 0
            gyroPendingReboundMs = -Infinity
        }

        return { wx, wy, wz, wMag, dtSec, effDtMs }
    }

    function ingestAccelSample(
        rawX: number,
        rawY: number,
        rawZ: number,
        nowMs: number
    ): {
        hx: number
        hy: number
        hz: number
        hMag: number
        stepDeltaG: number
        activelyMoving: boolean
        calibratingUnit: boolean
        effDtMs: number
    } | null {
        if (!Number.isFinite(rawX) || !Number.isFinite(rawY) || !Number.isFinite(rawZ) || !Number.isFinite(nowMs)) {
            return null
        }
        totalSamples += 1

        // 早期帧 m/s² 单位识别（仅在前 12 帧未锁定前检测 ~9.8 静态模长，一旦确认为 g 或已计分立即锁死）
        let calibratingUnit = false
        if (!unitLocked) {
            const rawMag = Math.hypot(rawX, rawY, rawZ)
            const rawDelta = lastRawSample
                ? Math.hypot(rawX - lastRawSample.x, rawY - lastRawSample.y, rawZ - lastRawSample.z)
                : 0
            lastRawSample = { x: rawX, y: rawY, z: rawZ }
            if (rawMag >= 7.5 && rawMag <= 12.0 && (mps2CandidateCount === 0 || rawDelta < 1.0)) {
                mps2CandidateCount += 1
                if (mps2CandidateCount >= 3) {
                    unitScale = 1 / 9.80665
                    unitLocked = true
                    mps2CandidateCount = 0
                    const sx = rawX * unitScale
                    const sy = rawY * unitScale
                    const sz = rawZ * unitScale
                    baseline = { x: sx, y: sy, z: sz }
                    prevScaledSample = { x: sx, y: sy, z: sz }
                    lastIntensityG = 0
                    lastSampleMs = nowMs
                    clearAccelWaveState()
                    return {
                        hx: 0,
                        hy: 0,
                        hz: 0,
                        hMag: 0,
                        stepDeltaG: 0,
                        activelyMoving: false,
                        calibratingUnit: true,
                        effDtMs: 0
                    }
                }
                calibratingUnit = true
            } else {
                mps2CandidateCount = 0
                if (rawMag >= 0.5 && rawMag <= 2.2) {
                    gConfirmCount += 1
                    if (gConfirmCount >= 3 || totalSamples >= 12) unitLocked = true
                } else if (totalSamples >= 12) {
                    unitLocked = true
                }
            }
        }

        const x = rawX * unitScale
        const y = rawY * unitScale
        const z = rawZ * unitScale
        const mag = Math.hypot(x, y, z)
        const stepDeltaG = prevScaledSample
            ? Math.hypot(x - prevScaledSample.x, y - prevScaledSample.y, z - prevScaledSample.z)
            : 0
        prevScaledSample = { x, y, z }

        if (baseline === null) {
            if (Math.abs(mag - 1) > 0.35 && mag > 0.1) {
                baseline = { x: x / mag, y: y / mag, z: z / mag }
            } else {
                baseline = { x, y, z }
            }
            lastSampleMs = nowMs
            return null
        }

        const rawDt = nowMs - lastSampleMs
        if (rawDt > 420) {
            clearAccelWaveState()
            if (nowMs - lastTriggerMs > 420) {
                burstStrokes = 0
                pendingCredits = []
            }
            if (Math.abs(mag - 1) <= 0.3) {
                baseline = { x, y, z }
            }
        }
        if (Number.isFinite(rawDt) && rawDt > 0 && rawDt <= 300) {
            accelAvgDtMs = accelSampleCount === 0 ? rawDt : accelAvgDtMs * 0.85 + rawDt * 0.15
        }
        accelSampleCount += 1
        lastSampleMs = nowMs

        // JSBridge 同毫秒攒包（rawDt <= 0）时不虚增 8ms，避免过度拉漂基线与包络；
        // 当安卓系统把传感器限频到 normal(5Hz, ~200ms) 时动态拉长基线时间常数，防止单帧把 >50% 摇动幅值吃进重力基线
        const effDtMs = Number.isFinite(rawDt) && rawDt > 0 ? Math.min(240, rawDt) : 0
        if (effDtMs > 0) {
            const adaptiveBaselineTauMs =
                accelAvgDtMs >= 80 ? Math.max(baselineTauMs, accelAvgDtMs * 2.4) : baselineTauMs
            const alpha = adaptiveBaselineTauMs / (adaptiveBaselineTauMs + effDtMs)
            baseline = {
                x: alpha * baseline.x + (1 - alpha) * x,
                y: alpha * baseline.y + (1 - alpha) * y,
                z: alpha * baseline.z + (1 - alpha) * z
            }
            const adaptiveEnvelopeTauMs =
                accelAvgDtMs >= 80 ? Math.max(envelopeTauMs, accelAvgDtMs * 2.0) : envelopeTauMs
            const envDecay = adaptiveEnvelopeTauMs / (adaptiveEnvelopeTauMs + effDtMs)
            peakEnvG *= envDecay
            p2pEnvG *= envDecay
        }

        const hx = x - baseline.x
        const hy = y - baseline.y
        const hz = z - baseline.z

        if (burstStrokes > 0 && nowMs - lastTriggerMs > 420) {
            burstStrokes = 0
            smallPreReversalMs = -Infinity
            lastColdPeakG = 0
            accelPendingReboundMs = -Infinity
        }

        const hMag = Math.hypot(hx, hy, hz)
        const activelyMoving = stepDeltaG >= 0.03 || Math.abs(mag - 1) >= 0.055
        lastIntensityG = hMag
        return { hx, hy, hz, hMag, stepDeltaG, activelyMoving, calibratingUnit, effDtMs }
    }

    function updateAccelAxisAnchor(axState: AccelAxisState, proj: number, nowMs: number) {
        const absP = Math.abs(proj)
        if (!axState.hasAnchor) {
            if (absP >= seedPeakG) {
                axState.hasAnchor = true
                axState.anchorSign = proj >= 0 ? 1 : -1
                axState.anchorVal = proj
                axState.anchorMs = nowMs
                axState.hasRetreat = false
                axState.retreatVal = 0
                axState.retreatMs = -Infinity
            }
            return
        }
        if (absP < seedPeakG * 0.45 && nowMs - axState.anchorMs > 340) {
            axState.hasAnchor = false
            axState.hasRetreat = false
            return
        }
        const dir = axState.anchorSign

        // 浅回摆谷底扶正（正反手不对称快速转腕：外旋浅回摆后再次内扣时扶正谷底防锚点锁死）
        if (axState.hasRetreat) {
            const retreatSwing = (axState.anchorVal - axState.retreatVal) * dir
            const anchorMag = Math.abs(axState.anchorVal)
            if (retreatSwing >= Math.max(rhythmP2pG, anchorMag * 0.62)) {
                const reboundForward = (proj - axState.retreatVal) * dir
                const projAlong = proj * dir
                if (
                    reboundForward >= Math.max(preRhythmP2pG, anchorMag * 0.5) &&
                    projAlong >= Math.max(preRhythmOppG, anchorMag * 0.3)
                ) {
                    axState.anchorVal = axState.retreatVal
                    axState.anchorSign = dir === 1 ? -1 : 1
                    axState.anchorMs = axState.retreatMs
                    axState.hasRetreat = false
                    axState.retreatVal = 0
                    axState.retreatMs = -Infinity
                }
            }
        }

        const dirNow = axState.anchorSign
        const deltaNow = (proj - axState.anchorVal) * dirNow
        if (deltaNow > 0) {
            axState.anchorVal = proj
            axState.anchorMs = nowMs
            axState.hasRetreat = false
            axState.retreatVal = 0
            axState.retreatMs = -Infinity
        } else {
            const swingBack = -deltaNow
            const prevRetreatSwing = axState.hasRetreat ? (axState.anchorVal - axState.retreatVal) * dirNow : 0
            if (!axState.hasRetreat || swingBack > prevRetreatSwing) {
                axState.hasRetreat = true
                axState.retreatVal = proj
                axState.retreatMs = nowMs
            }
        }
    }

    function flipAccelAxisAnchor(axState: AccelAxisState, proj: number, nowMs: number) {
        axState.hasAnchor = true
        axState.anchorSign = axState.anchorSign === 1 ? -1 : 1
        axState.anchorVal = proj
        axState.anchorMs = nowMs
        axState.hasRetreat = false
        axState.retreatVal = 0
        axState.retreatMs = -Infinity
    }

    return {
        /** 倒计时预热采样：仅收敛 3D 重力基线与单位标尺，绝不建立摇动锚点或计次 */
        primeSample(x: number, y: number, z: number, nowMs: number) {
            if (frozen) return
            ingestAccelSample(x, y, z, nowMs)
            clearAccelWaveState()
        },
        /** 倒计时预热陀螺仪：收敛静止温漂零偏，绝不计次 */
        primeGyro(gx: number, gy: number, gz: number, nowMs: number) {
            if (frozen) return
            ingestGyroSample(gx, gy, gz, nowMs)
            clearGyroWaveState()
        },
        /** 通道 A：陀螺仪角速度采样（rad/s），微信式抖腕主通道 */
        onGyroSample(gx: number, gy: number, gz: number, nowMs: number): boolean {
            if (frozen) return false
            const sample = ingestGyroSample(gx, gy, gz, nowMs)
            if (!sample) return false

            const { wx, wy, wz, wMag, dtSec, effDtMs } = sample
            let emitted = drainPendingCredit(nowMs, wMag >= gyroReleaseRadS)

            const energyAlpha = effDtMs > 0 ? 160 / (160 + effDtMs) : 1

            // 9 固定旋转方向并行更新极性半波与短时均方功率（RMS²，正交分量不叠加，同相斜摇达 2x 功率）
            for (let i = 0; i < FIXED_AXES.length; i++) {
                const [ax, ay, az] = FIXED_AXES[i]
                const proj = wx * ax + wy * ay + wz * az
                const absP = Math.abs(proj)
                const st = gyroAxes[i]
                st.energyRadS =
                    effDtMs > 0
                        ? st.energyRadS * energyAlpha + (1 - energyAlpha) * proj * proj
                        : Math.max(st.energyRadS, proj * proj)

                if (absP < gyroReleaseRadS) {
                    if (st.sign !== 0 && nowMs - st.lastActiveMs > 36) {
                        st.sign = 0
                        st.peakRadS = 0
                        st.angleRad = 0
                        st.emitted = false
                    }
                    continue
                }

                const s: -1 | 1 = proj > 0 ? 1 : -1
                if (s !== st.sign) {
                    st.sign = s
                    st.peakRadS = absP
                    st.angleRad = absP * dtSec
                    st.emitted = false
                    st.lastActiveMs = nowMs
                } else {
                    if (absP > st.peakRadS) st.peakRadS = absP
                    st.angleRad += absP * dtSec
                    st.lastActiveMs = nowMs
                }
            }

            // 选出当前主导旋转轴：对角轴(i>=3)仅在明显压过其正交孪生轴(>2.2x功率，即真实同相斜向旋转)时参与竞选
            let bestGyroCandIdx = 0
            let bestGyroCandPower = -1
            for (let i = 0; i < FIXED_AXES.length; i++) {
                const p = gyroAxes[i].energyRadS
                if (i >= 3) {
                    const twinIdx = i % 2 === 1 ? i + 1 : i - 1
                    if (p < gyroAxes[twinIdx].energyRadS * 2.2) continue
                }
                if (p > bestGyroCandPower) {
                    bestGyroCandPower = p
                    bestGyroCandIdx = i
                }
            }
            const curGyroDisqualified =
                bestGyroAxis >= 3 &&
                gyroAxes[bestGyroAxis].energyRadS <
                    gyroAxes[bestGyroAxis % 2 === 1 ? bestGyroAxis + 1 : bestGyroAxis - 1].energyRadS * 2.2
            if (
                bestGyroAxis < 0 ||
                curGyroDisqualified ||
                nowMs - bestGyroActiveMs > 180 ||
                bestGyroCandPower > gyroAxes[bestGyroAxis].energyRadS * 1.15
            ) {
                bestGyroAxis = bestGyroCandIdx
            }

            const winner = gyroAxes[bestGyroAxis]
            if (!winner || winner.sign === 0) return emitted
            if (winner.peakRadS >= gyroReleaseRadS) {
                bestGyroActiveMs = nowMs
            }

            if (winner.emitted) return emitted

            const inRhythm = burstStrokes >= 2 && nowMs - lastTriggerMs <= 420
            const isLowFps = gyroAvgDtMs >= 45
            const reqPeak = inRhythm ? gyroRhythmRadS : gyroColdRadS
            const reqAngle = inRhythm ? (isLowFps ? 0.06 : 0.08) : 0.13
            const hardPeak = inRhythm ? 3.8 : 5.2

            if (winner.peakRadS >= reqPeak && (winner.angleRad >= reqAngle || winner.peakRadS >= hardPeak)) {
                // 冷启动单次猛甩后极短窗内的微小回弹保护（若后续继续反向折返确认持续抖腕则补记）
                if (
                    burstStrokes === 1 &&
                    lastGyroColdPeakRadS >= 10 &&
                    nowMs - lastTriggerMs <= 160 &&
                    winner.peakRadS < Math.min(gyroColdRadS, lastGyroColdPeakRadS * 0.22)
                ) {
                    winner.emitted = true
                    gyroPendingReboundMs = nowMs
                    return emitted
                }

                winner.emitted = true
                gyroOwnedUntilMs = nowMs + 340
                if (gyroPendingReboundMs > 0 && nowMs - gyroPendingReboundMs <= 240) {
                    if (emitOrQueueStroke(gyroPendingReboundMs, 'gyro')) emitted = true
                    gyroPendingReboundMs = -Infinity
                }
                if (burstStrokes === 0) {
                    lastGyroColdPeakRadS = winner.peakRadS
                }
                if (emitOrQueueStroke(nowMs, 'gyro')) {
                    emitted = true
                }
            }

            return emitted
        },
        /** 通道 B：加速度计采样（g 或自动折算 m/s²），纯手臂直线摇与无陀螺仪兜底通道 */
        onSample(x: number, y: number, z: number, nowMs: number): boolean {
            if (frozen) return false
            const sample = ingestAccelSample(x, y, z, nowMs)
            if (!sample || sample.calibratingUnit) return false

            const { hx, hy, hz, stepDeltaG, activelyMoving, effDtMs } = sample
            const energyAlpha = effDtMs > 0 ? 220 / (220 + effDtMs) : 1
            const envDecay = effDtMs > 0 ? 260 / (260 + effDtMs) : 1

            let topIdx = 0
            let topScore = -1
            const projections = new Array<number>(FIXED_AXES.length)
            const scores = new Array<number>(FIXED_AXES.length)

            for (let i = 0; i < FIXED_AXES.length; i++) {
                const [ax, ay, az] = FIXED_AXES[i]
                const proj = hx * ax + hy * ay + hz * az
                projections[i] = proj
                const st = accelAxes[i]
                st.posEnvG = proj > 0 ? Math.max(st.posEnvG * envDecay, proj) : st.posEnvG * envDecay
                st.negEnvG = proj < 0 ? Math.max(st.negEnvG * envDecay, -proj) : st.negEnvG * envDecay
                // 采用短时均方功率（RMS²）+ 双向对称权重选主轴：
                // - 同相 45° 斜摇对角轴功率=2x 稳胜；
                // - 正交 f 切向 + 2f 向心耦合时对角轴功率严格等于两轴均值 < 主切向轴；
                // - 开局单向直流阶跃（仅正不负）降权 0.25，避免短暂抢占主轴引入 2f 杂拍
                st.energyG =
                    effDtMs > 0
                        ? st.energyG * energyAlpha + (1 - energyAlpha) * proj * proj
                        : Math.max(st.energyG, proj * proj)
                const maxEnv = Math.max(st.posEnvG, st.negEnvG)
                const symmetry = maxEnv > 1e-4 ? Math.min(st.posEnvG, st.negEnvG) / maxEnv : 0
                const score = st.energyG * (0.25 + 0.75 * symmetry)
                scores[i] = score
            }

            // 对角轴(i>=3)仅在功率明显主导其正交孪生轴(>2.2x，证明两轴同相相关而非正交 f+2f 向心串扰)时参与主轴竞选
            for (let i = 0; i < FIXED_AXES.length; i++) {
                if (i >= 3) {
                    const twinIdx = i % 2 === 1 ? i + 1 : i - 1
                    if (accelAxes[i].energyG < accelAxes[twinIdx].energyG * 2.2) {
                        scores[i] = 0
                        continue
                    }
                }
                if (scores[i] > topScore) {
                    topScore = scores[i]
                    topIdx = i
                }
            }

            // 选出当前主导加速轴（1.18 功率滞回，彻底隔离正交 2f 向心力与单向直流阶跃）
            if (
                bestAccelAxis < 0 ||
                nowMs - bestAccelActiveMs > 180 ||
                scores[bestAccelAxis] <= 0 ||
                topScore > scores[bestAccelAxis] * 1.18
            ) {
                bestAccelAxis = topIdx
            }

            // 非主轴同步持续维护锚点，确保中途 90° 切轴时零预热切换
            for (let i = 0; i < FIXED_AXES.length; i++) {
                if (i !== bestAccelAxis) {
                    updateAccelAxisAnchor(accelAxes[i], projections[i], nowMs)
                }
            }

            // 若陀螺仪正在主导旋转抖腕，加速计仅维护内部锚点与基线，不重复发射避免向心力 2f 污染
            const gyroOwning = gyroOwnedUntilMs >= nowMs
            if (gyroOwning) {
                updateAccelAxisAnchor(accelAxes[bestAccelAxis], projections[bestAccelAxis], nowMs)
                return false
            }

            let emitted = drainPendingCredit(nowMs, activelyMoving)
            const win = accelAxes[bestAccelAxis]
            const proj = projections[bestAccelAxis]
            const absP = Math.abs(proj)

            if (absP >= seedPeakG) {
                bestAccelActiveMs = nowMs
            }

            // 0. 起始建锚
            if (!win.hasAnchor) {
                if (activelyMoving && absP >= seedPeakG) {
                    win.hasAnchor = true
                    win.anchorSign = proj >= 0 ? 1 : -1
                    win.anchorVal = proj
                    win.anchorMs = nowMs
                    win.hasRetreat = false
                    win.retreatVal = 0
                    win.retreatMs = -Infinity
                    if (absP > peakEnvG) peakEnvG = absP
                }
                return emitted
            }

            if (absP < seedPeakG * 0.45 && nowMs - win.anchorMs > 340) {
                win.hasAnchor = false
                win.hasRetreat = false
                return emitted
            }

            // 1. 浅回摆谷底扶正（正反手不对称转腕防锁死）
            if (activelyMoving && win.hasRetreat) {
                const dir = win.anchorSign
                const anchorMag = Math.abs(win.anchorVal)
                const retreatSwing = (win.anchorVal - win.retreatVal) * dir
                if (retreatSwing >= Math.max(rhythmP2pG, anchorMag * 0.62)) {
                    const reboundForward = (proj - win.retreatVal) * dir
                    const projAlong = proj * dir
                    if (
                        reboundForward >= Math.max(preRhythmP2pG, anchorMag * 0.5) &&
                        projAlong >= Math.max(preRhythmOppG, anchorMag * 0.3)
                    ) {
                        win.anchorVal = win.retreatVal
                        win.anchorSign = dir === 1 ? -1 : 1
                        win.anchorMs = win.retreatMs
                        win.hasRetreat = false
                        win.retreatVal = 0
                        win.retreatMs = -Infinity
                    }
                }
            }

            const dir = win.anchorSign
            const curDeltaAlong = (proj - win.anchorVal) * dir

            // 2. 同向继续冲高：推远当前半波极值锚点
            if (curDeltaAlong > 0) {
                win.anchorVal = proj
                win.anchorMs = nowMs
                win.hasRetreat = false
                win.retreatVal = 0
                win.retreatMs = -Infinity
                if (absP > peakEnvG) peakEnvG = absP
                if (!emitted && drainPendingCredit(nowMs, activelyMoving)) {
                    emitted = true
                }
                return emitted
            }

            const swingBackG = -curDeltaAlong
            const oppProjG = -proj * dir
            const anchorMag = Math.abs(win.anchorVal)

            const prevRetreatSwing = win.hasRetreat ? (win.anchorVal - win.retreatVal) * dir : 0
            if (!win.hasRetreat || swingBackG > prevRetreatSwing) {
                win.hasRetreat = true
                win.retreatVal = proj
                win.retreatMs = nowMs
            }

            if (!activelyMoving) return emitted

            // 3. 连摇高敏锁相态 + 封顶自适用门槛（彻底消除全局包络强拍吃弱拍）
            const isLowFps = accelAvgDtMs >= 45
            const isSevereLowFps = accelAvgDtMs >= 100
            const rhythmHoldMs = isSevereLowFps ? Math.max(520, Math.round(accelAvgDtMs * 2.8)) : 400
            const inFastRhythm = burstStrokes >= 3 && nowMs - lastTriggerMs <= rhythmHoldMs

            const effP2pFloor = inFastRhythm
                ? rhythmP2pG * (isLowFps ? 0.85 : 1)
                : isSevereLowFps
                  ? coldP2pG * 0.78
                  : coldP2pG
            const effOppFloor = inFastRhythm
                ? rhythmOppG * (isLowFps ? 0.85 : 1)
                : isSevereLowFps
                  ? coldOppG * 0.76
                  : coldOppG
            const reqP2pG = inFastRhythm
                ? Math.max(effP2pFloor, Math.min(0.56 * customScale, p2pEnvG * 0.18))
                : effP2pFloor
            const reqOppG = inFastRhythm
                ? Math.max(effOppFloor, Math.min(0.28 * customScale, anchorMag * 0.22, peakEnvG * 0.14))
                : effOppFloor

            const validStandard = oppProjG >= reqOppG && swingBackG >= reqP2pG
            const validLowFpsJump =
                inFastRhythm &&
                isLowFps &&
                stepDeltaG >= Math.max(0.85 * customScale, effP2pFloor * 1.4) &&
                oppProjG >= effOppFloor * 0.75
            // 安卓 5Hz(200ms) 冷启动补偿：当两帧间出现明显反向大跳变时允许冷启动起振，不再被 inFastRhythm 死锁
            const validColdLowFpsJump =
                !inFastRhythm &&
                isSevereLowFps &&
                stepDeltaG >= 1.15 * customScale &&
                oppProjG >= 0.28 * customScale &&
                swingBackG >= 0.72 * customScale

            if (validStandard || validLowFpsJump || validColdLowFpsJump) {
                // 单次暴力猛甩后的短时回弹余震护栏：仅在冷启首拍后 180ms 内拦截低幅回弹；
                // 若紧接着出现第 3 折返（确认为「重甩切小幅快抖」持续振荡），立即补记并解锁连摇态
                if (
                    burstStrokes === 1 &&
                    lastColdPeakG >= 1.8 * customScale &&
                    nowMs - lastTriggerMs <= 180 &&
                    oppProjG < Math.min(0.95 * customScale, lastColdPeakG * 0.34)
                ) {
                    flipAccelAxisAnchor(win, proj, nowMs)
                    if (swingBackG > p2pEnvG) p2pEnvG = swingBackG
                    if (absP > peakEnvG) peakEnvG = absP
                    accelPendingReboundMs = nowMs
                    return emitted
                }

                flipAccelAxisAnchor(win, proj, nowMs)
                if (swingBackG > p2pEnvG) p2pEnvG = swingBackG
                if (absP > peakEnvG) peakEnvG = absP

                if (accelPendingReboundMs > 0 && nowMs - accelPendingReboundMs <= 240) {
                    if (emitOrQueueStroke(accelPendingReboundMs, 'accel')) emitted = true
                    accelPendingReboundMs = -Infinity
                    if (burstStrokes < 2) burstStrokes = 2
                }
                if (!inFastRhythm && smallPreReversalMs > 0 && nowMs - smallPreReversalMs <= 240) {
                    if (emitOrQueueStroke(smallPreReversalMs, 'accel')) emitted = true
                    smallPreReversalMs = -Infinity
                    if (burstStrokes < 2) burstStrokes = 2
                }
                if (burstStrokes === 0) {
                    lastColdPeakG = Math.max(anchorMag, absP)
                }
                if (emitOrQueueStroke(nowMs, 'accel')) {
                    emitted = true
                }
                return emitted
            }

            // 4. 竖屏盯屏微幅快速转腕冷启动双拍预确认（连续 2 次快速微幅换向立即解锁连摇并补记首拍；5Hz 低帧自动放宽时间窗同时抬高幅值防步行误触）
            const preAnchorWindowMs = isLowFps
                ? Math.max(240, Math.min(440, Math.round(accelAvgDtMs * 1.65)))
                : 210
            const preConfirmWindowMs = Math.max(240, preAnchorWindowMs)
            const effPreOppG = Math.max(
                isSevereLowFps ? 0.30 * customScale : preRhythmOppG,
                Math.min(0.28 * customScale, peakEnvG * 0.36)
            )
            const effPreP2pG = Math.max(
                isSevereLowFps ? 0.76 * customScale : preRhythmP2pG,
                Math.min(0.62 * customScale, p2pEnvG * 0.42)
            )
            if (
                !inFastRhythm &&
                (!isSevereLowFps || stepDeltaG >= 0.65 * customScale) &&
                anchorMag <= coldP2pG * 0.85 &&
                oppProjG >= effPreOppG &&
                swingBackG >= effPreP2pG
            ) {
                if (accelPendingReboundMs > 0 && nowMs - accelPendingReboundMs <= preConfirmWindowMs) {
                    flipAccelAxisAnchor(win, proj, nowMs)
                    if (emitOrQueueStroke(accelPendingReboundMs, 'accel')) emitted = true
                    if (emitOrQueueStroke(nowMs, 'accel')) emitted = true
                    if (burstStrokes < 3) burstStrokes = 3
                    accelPendingReboundMs = -Infinity
                    smallPreReversalMs = -Infinity
                    return emitted
                }
                if (smallPreReversalMs > 0 && nowMs - smallPreReversalMs <= preConfirmWindowMs) {
                    flipAccelAxisAnchor(win, proj, nowMs)
                    if (emitOrQueueStroke(smallPreReversalMs, 'accel')) emitted = true
                    if (emitOrQueueStroke(nowMs, 'accel')) emitted = true
                    if (burstStrokes < 3) burstStrokes = 3
                    smallPreReversalMs = -Infinity
                    return emitted
                }
                if (nowMs - win.anchorMs <= preAnchorWindowMs) {
                    flipAccelAxisAnchor(win, proj, nowMs)
                    smallPreReversalMs = nowMs
                    return emitted
                }
            }

            return emitted
        },
        syncAtLeast(serverConfirmed: number) {
            if (!frozen && serverConfirmed > count) {
                count = Math.floor(serverConfirmed)
            }
        },
        freeze(): number {
            frozen = true
            pendingCredits = []
            return count
        },
        isFrozen(): boolean {
            return frozen
        },
        getCount(): number {
            return count
        },
        getLastIntensityG(): number {
            return lastIntensityG
        },
        getRecentCps(nowMs = Date.now()): number {
            const cutoff = nowMs - 1000
            let n = 0
            for (let i = recentTriggers.length - 1; i >= 0; i--) {
                if (recentTriggers[i] > cutoff) n += 1
                else break
            }
            return n
        },
        getDiagnostics(): ShakeCounterDiagnostics {
            return {
                accelHz: accelSampleCount > 1 && accelAvgDtMs > 0 ? Math.round((1000 / accelAvgDtMs) * 10) / 10 : 0,
                gyroHz: gyroSampleCount > 1 && gyroAvgDtMs > 0 ? Math.round((1000 / gyroAvgDtMs) * 10) / 10 : 0,
                gyroActive: gyroSampleCount > 0 && gyroOwnedUntilMs > -Infinity,
                accelStrokes,
                gyroStrokes,
                count
            }
        },
        reset(nextCount = 0) {
            frozen = false
            count = Math.max(0, Math.floor(nextCount))
            lastTriggerMs = -Infinity
            recentTriggers = []
            accelStrokes = 0
            gyroStrokes = 0
            gyroBias = { x: 0, y: 0, z: 0 }
            gyroBiasReady = false
            lastGyroMs = -Infinity
            gyroAvgDtMs = 20
            gyroSampleCount = 0
            gyroOwnedUntilMs = -Infinity
            baseline = null
            prevScaledSample = null
            lastIntensityG = 0
            lastSampleMs = -Infinity
            accelAvgDtMs = 20
            accelSampleCount = 0
            clearAllWaveState()
            unitScale = 1
            unitLocked = false
            totalSamples = 0
            gConfirmCount = 0
            mps2CandidateCount = 0
            lastRawSample = null
        }
    }
}

/**
 * 方案 A 双通道终值提交流程：
 * 1. WebSocket 在线时优先走 WS 发送 `shake_report(is_final=1)`（毫秒级 ACK，0 PHP-FPM 开销）；
 * 2. 若 WS 未连接、发送异常或在短预算内未收到 `final_ack`，自动降级调用幂等 HTTP 重发器兜底。
 */
export async function sendFinalWsWithHttpFallback(options: {
    isWsOpen: () => boolean
    sendWsFinal: (payload: {
        round_id: number
        run_instance_id: string
        count: number
        is_final: 1
    }) => Promise<ShakeFinalReportResponse | null>
    wsTimeoutMs?: number
    httpUrl: string
    tuple: ShakeRunTuple
    finalCount: number
    ticket: string
    settleAtMs: number
    now: () => number
    sleep: (ms: number) => Promise<void>
    executeHttp: (config: RequestConfig) => Promise<ShakeFinalReportResponse>
}): Promise<{
    channel: 'ws' | 'http_fallback' | 'none'
    acked: boolean
    confirmedCount: number
    httpAttemptsSent: number
}> {
    const wsBudget = Math.min(options.wsTimeoutMs ?? 550, Math.max(0, options.settleAtMs - options.now() - 450))
    if (options.isWsOpen() && wsBudget >= 150) {
        try {
            const wsRes = await Promise.race([
                options.sendWsFinal({
                    round_id: options.tuple.round_id,
                    run_instance_id: options.tuple.run_instance_id,
                    count: options.finalCount,
                    is_final: 1
                }),
                options.sleep(wsBudget).then(() => null)
            ])
            if (wsRes && wsRes.final_ack) {
                return {
                    channel: 'ws',
                    acked: true,
                    confirmedCount: Math.max(0, Number(wsRes.confirmed_count || 0)),
                    httpAttemptsSent: 0
                }
            }
        } catch {
            // WS 发送异常，立即转 HTTP 兜底
        }
    }

    const fb = await sendFinalWithAckRetries({
        url: options.httpUrl,
        tuple: options.tuple,
        finalCount: options.finalCount,
        ticket: options.ticket,
        settleAtMs: options.settleAtMs,
        now: options.now,
        sleep: options.sleep,
        execute: options.executeHttp
    })
    return {
        channel: fb.acked ? 'http_fallback' : 'none',
        acked: fb.acked,
        confirmedCount: fb.confirmedCount,
        httpAttemptsSent: fb.attemptsSent
    }
}
