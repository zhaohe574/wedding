import { ref } from 'vue'
import type { WeddingLiveStateDto } from '@shared/contracts'

export type LiveSyncStatus = 'idle' | 'live' | 'syncing' | 'offline'

export interface UseLiveSyncOptions {
    /** 心跳周期（毫秒），默认 4000ms */
    intervalMs?: number
    /** 本地刚主动写入后的静默防抖期（毫秒），避免旧回包回写覆盖本地乐观更新 */
    localGraceMs?: number
    /** 执行一次心跳拉取 */
    fetchState: (watermarks: { timelineAt: number; propsAt: number }) => Promise<WeddingLiveStateDto | null>
    /** 收到新状态回调 */
    onState: (state: WeddingLiveStateDto) => void
}

/**
 * 婚礼现场 4s 轻量心跳同步器。
 *
 * - 切后台/离页自动停止，不耗电不漏定时器；
 * - 网络闪断切入 offline 指示，不弹窗打断现场操作，网络恢复自动回到 live；
 * - 本地刚推进游标/核销道具时调用 markLocalMutation() 进入短防抖保护。
 */
export function useLiveSync(options: UseLiveSyncOptions) {
    const intervalMs = Math.max(2000, Number(options.intervalMs || 4000))
    const localGraceMs = Math.max(800, Number(options.localGraceMs || 1500))

    const status = ref<LiveSyncStatus>('idle')
    const lastSyncedAt = ref(0)

    let timer: ReturnType<typeof setInterval> | null = null
    let inFlight = false
    let active = false
    let localMutatedAt = 0
    let timelineWatermark = 0
    let propsWatermark = 0

    function setWatermarks(timelineAt: number, propsAt: number) {
        if (timelineAt > timelineWatermark) timelineWatermark = timelineAt
        if (propsAt > propsWatermark) propsWatermark = propsAt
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
            const data = await options.fetchState({
                timelineAt: timelineWatermark,
                propsAt: propsWatermark
            })
            if (!active) return
            if (data) {
                if (Date.now() - localMutatedAt >= localGraceMs) {
                    setWatermarks(Number(data.timeline_updated_at || 0), Number(data.props_updated_at || 0))
                    options.onState(data)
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
        setWatermarks,
        markLocalMutation,
        tick,
        start,
        stop
    }
}
