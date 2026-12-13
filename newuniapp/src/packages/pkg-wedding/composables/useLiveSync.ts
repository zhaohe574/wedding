import { ref } from 'vue'
import type { WeddingLiveStateDto, WeddingLiveVersionsDto } from '@shared/contracts'
import { createLiveSyncGuard } from '@shared/utils/live-sync-guard'
import type { LiveSyncWatermarks } from '@shared/utils/live-sync-guard'

export type LiveSyncStatus = 'idle' | 'live' | 'syncing' | 'offline'

export interface UseLiveSyncOptions {
    /** 心跳周期（毫秒），默认 4000ms */
    intervalMs?: number
    /** 本地刚主动写入后的静默防抖期（毫秒），避免旧回包回写覆盖本地乐观更新 */
    localGraceMs?: number
    /** 执行一次心跳拉取（透传 5 个水位，完全向后兼容只解构 timelineAt / propsAt 的调用方） */
    fetchState: (watermarks: LiveSyncWatermarks) => Promise<WeddingLiveStateDto | null>
    /** 收到新状态回调 */
    onState: (state: WeddingLiveStateDto) => void
}

/**
 * 婚礼现场 4s 轻量心跳同步器。
 *
 * - 切后台/离页自动停止，不耗电不漏定时器；
 * - 网络闪断切入 offline 指示，不弹窗打断现场操作，网络恢复自动回到 live；
 * - 本地刚推进游标/核销道具时调用 markLocalMutation() 进入短防抖保护；
 * - 水位由单调修订号守卫托管：先成功执行 onState 再推进水位，
 *   回调抛错不推进（下次心跳自动补同步），乱序旧包 / 切场旧请求一律拒收。
 */
export function useLiveSync(options: UseLiveSyncOptions) {
    const intervalMs = Math.max(2000, Number(options.intervalMs || 4000))
    const localGraceMs = Math.max(800, Number(options.localGraceMs || 1500))

    const status = ref<LiveSyncStatus>('idle')
    const lastSyncedAt = ref(0)

    const guard = createLiveSyncGuard()

    let timer: ReturnType<typeof setInterval> | null = null
    let inFlight = false
    let active = false
    let localMutatedAt = 0

    /** 新快照 / 切场必用：清空旧场次高水位并递增 epoch，使在途旧请求失效 */
    function resetWatermarks(versions?: Partial<WeddingLiveVersionsDto> | null) {
        guard.seedFromVersions(versions || null)
    }

    /** 向后兼容：仅推进时间戳水位 */
    function setWatermarks(timelineAt: number, propsAt: number) {
        const current = guard.getWatermarks()
        guard.reset({
            ...current,
            timelineAt: Math.max(current.timelineAt, Number(timelineAt) || 0),
            propsAt: Math.max(current.propsAt, Number(propsAt) || 0)
        })
    }

    function markLocalMutation() {
        localMutatedAt = Date.now()
    }

    async function tick() {
        if (!active || inFlight) return
        if (Date.now() - localMutatedAt < localGraceMs) return

        inFlight = true
        if (status.value === 'idle') status.value = 'syncing'
        try {
            const ticket = guard.beginRequest()
            const data = await options.fetchState(guard.getWatermarks())
            if (!active) return
            if (data) {
                if (Date.now() - localMutatedAt >= localGraceMs) {
                    // 严格先成功执行 onState，再推进水位
                    guard.applyResponse(ticket, data, options.onState)
                }
                lastSyncedAt.value = Date.now()
                status.value = 'live'
            }
        } catch {
            if (active) status.value = 'offline'
        } finally {
            inFlight = false
        }
    }

    function start(immediate = false) {
        if (active) return
        active = true
        status.value = 'live'
        if (immediate) void tick()
        timer = setInterval(() => {
            void tick()
        }, intervalMs)
    }

    function stop() {
        active = false
        if (timer) {
            clearInterval(timer)
            timer = null
        }
    }

    return {
        status,
        lastSyncedAt,
        resetWatermarks,
        setWatermarks,
        markLocalMutation,
        tick,
        start,
        stop
    }
}
