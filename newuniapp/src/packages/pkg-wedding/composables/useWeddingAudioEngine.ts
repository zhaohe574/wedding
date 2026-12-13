import { reactive, readonly } from 'vue'

/**
 * 婚礼听觉彩排：全局单例精确 Cue 音控引擎。
 *
 * 为什么是模块顶层单例：彩排页可能同时存在 Cue 芯片、换歌抽屉试听、吸底 Mini-Player
 * 三个入口，如果每个组件各建一个 InnerAudioContext，快速切换时会出现两条音轨叠加、
 * 旧曲停不掉。这里全端共用同一个 ctx，所有播放入口都从这里走。
 *
 * iOS 未就绪跳秒：InnerAudioContext 在 onCanplay 之前 seek 会被忽略，导致点击
 * 「00:46 父亲托付」却从 0 秒开始。所以先把目标秒数记进 pendingSeekSec，
 * onCanplay 到达后立即补一次 seek，误差控制在 0.2s 内。
 *
 * 音量推拉：Ducking 不能直接赋值 ctx.volume —— 硬切会有明显爆音。这里按 50ms
 * 步进、余弦曲线（0.5 - 0.5 * cos(πt)）平滑过渡，压垫乐/推高潮都能听出「渐」。
 */

export interface WeddingCuePayload {
    url: string
    title?: string
    sceneNo?: number
    cueSec: number
    /** Batch 9 离线缓存音控台挂钩：返回本地路径时优先使用，返回空则用远端 url */
    resolveLocalSrc?: (url: string) => string | null | undefined
}

export interface WeddingAudioEngineState {
    playing: boolean
    loading: boolean
    currentUrl: string
    currentTrackTitle: string
    currentSceneNo: number
    currentTime: number
    duration: number
    volume: number
    isDucked: boolean
    error: string
}

const DEFAULT_VOLUME = 1
const RAMP_STEP_MS = 50

const state = reactive<WeddingAudioEngineState>({
    playing: false,
    loading: false,
    currentUrl: '',
    currentTrackTitle: '',
    currentSceneNo: 0,
    currentTime: 0,
    duration: 0,
    volume: DEFAULT_VOLUME,
    isDucked: false,
    error: ''
})

let ctx: any = null
let bound = false
/** onCanplay 已到达，ctx 可安全 seek */
let isReady = false
/** 等待 onCanplay 后补执行的跳秒目标 */
let pendingSeekSec: number | null = null
let rampTimer: ReturnType<typeof setInterval> | null = null
let rampResolve: (() => void) | null = null
let endedListener: (() => void) | null = null
/** 会话代次：reset() 时递增，异步淡出回调据此判断是否已被切场/退场打断 */
let sessionEpoch = 0

function clampVolume(value: number): number {
    return Math.min(1, Math.max(0, value))
}

function clearRamp(resolvePrevious = true) {
    if (rampTimer) {
        clearInterval(rampTimer)
        rampTimer = null
    }
    if (resolvePrevious && rampResolve) {
        const done = rampResolve
        rampResolve = null
        done()
    }
}

function bindContext(audio: any) {
    if (!audio || bound) return
    bound = true

    audio.onCanplay(() => {
        isReady = true
        state.loading = false
        if (pendingSeekSec !== null) {
            const target = pendingSeekSec
            pendingSeekSec = null
            try {
                audio.seek(target)
                state.currentTime = target
            } catch {
                /* seek 失败保持 0 秒播放，不阻断整条链路 */
            }
        }
    })

    audio.onPlay(() => {
        state.playing = true
        state.loading = false
    })

    audio.onPause(() => {
        state.playing = false
    })

    audio.onStop(() => {
        state.playing = false
        state.currentTime = 0
    })

    audio.onEnded(() => {
        state.playing = false
        state.currentTime = state.duration
        if (endedListener) {
            try {
                endedListener()
            } catch {
                /* 回调异常不影响引擎状态 */
            }
        }
    })

    audio.onWaiting(() => {
        state.loading = true
    })

    audio.onTimeUpdate(() => {
        const current = Number(audio.currentTime)
        const duration = Number(audio.duration)
        if (Number.isFinite(current)) state.currentTime = current
        if (Number.isFinite(duration) && duration > 0) state.duration = duration
    })

    audio.onError((err: any) => {
        state.error = String(err?.errMsg || '音频播放失败')
        state.playing = false
        state.loading = false
    })
}

/** 懒创建：避免模块加载期在 H5 等环境提前触碰音频 API */
function ensureContext(): any | null {
    if (ctx) return ctx
    try {
        if (typeof uni?.createInnerAudioContext !== 'function') {
            throw new Error('当前环境不支持音频播放')
        }
        ctx = uni.createInnerAudioContext()
        bindContext(ctx)
        return ctx
    } catch (err: any) {
        state.error = String(err?.message || '音频初始化失败')
        return null
    }
}

/** 50ms 步进余弦插值推拉音量（夹紧 [0,1]），返回过渡完成的 Promise */
function rampVolume(target: number, durationMs: number): Promise<void> {
    const audio = ensureContext()
    const to = clampVolume(target)
    clearRamp(true)
    if (!audio) return Promise.resolve()

    const from = clampVolume(Number(audio.volume ?? state.volume ?? DEFAULT_VOLUME))
    const duration = Math.max(0, Number(durationMs) || 0)
    if (duration === 0) {
        try {
            audio.volume = to
        } catch {
            /* 忽略 */
        }
        state.volume = to
        return Promise.resolve()
    }

    const steps = Math.max(1, Math.ceil(duration / RAMP_STEP_MS))
    let step = 0

    return new Promise<void>((resolve) => {
        rampResolve = resolve
        rampTimer = setInterval(() => {
            step += 1
            const t = Math.min(1, step / steps)
            const eased = 0.5 - 0.5 * Math.cos(Math.PI * t)
            const next = clampVolume(from + (to - from) * eased)
            try {
                audio.volume = next
            } catch {
                /* 忽略 */
            }
            state.volume = next
            if (t >= 1) {
                clearRamp(true)
            }
        }, RAMP_STEP_MS)
    })
}

/**
 * 精确 Cue 起播。
 * 同一首且已就绪 → 直接 seek + play（0 延迟）；
 * 换曲或尚未 onCanplay → 先记 pendingSeekSec，onCanplay 后补 seek。
 */
function playCue(payload: WeddingCuePayload): void {
    const url = String(payload?.url || '').trim()
    if (!url) return
    const audio = ensureContext()
    if (!audio) return

    const local = payload.resolveLocalSrc ? payload.resolveLocalSrc(url) : ''
    const finalSrc = String(local || '').trim() || url
    const cueSec = Math.max(0, Number(payload.cueSec) || 0)

    clearRamp(true)
    state.error = ''
    state.loading = true
    state.currentTrackTitle = String(payload.title || '')
    state.currentSceneNo = Number(payload.sceneNo || 0)

    if (state.volume <= 0.02) {
        state.volume = DEFAULT_VOLUME
        state.isDucked = false
        try {
            audio.volume = DEFAULT_VOLUME
        } catch {
            /* 忽略 */
        }
    }

    if (state.currentUrl === finalSrc && isReady) {
        state.currentTime = cueSec
        state.loading = false
        try {
            audio.seek(cueSec)
            audio.play()
        } catch (err: any) {
            state.loading = false
            state.error = String(err?.message || '音频播放失败')
        }
        return
    }

    pendingSeekSec = cueSec
    isReady = false
    state.currentUrl = finalSrc
    state.currentTime = cueSec
    state.duration = 0

    try {
        audio.volume = clampVolume(state.volume)
        audio.src = finalSrc
        audio.play()
    } catch (err: any) {
        state.loading = false
        state.error = String(err?.message || '音频播放失败')
    }
}

function togglePlay(): void {
    const audio = ensureContext()
    if (!audio || !state.currentUrl) return
    try {
        if (state.playing) audio.pause()
        else audio.play()
    } catch (err: any) {
        state.error = String(err?.message || '音频播放失败')
    }
}

function pause(): void {
    if (!ctx) return
    try {
        ctx.pause()
    } catch {
        /* 忽略 */
    }
    state.playing = false
}

function stop(): void {
    if (!ctx) return
    try {
        ctx.stop()
    } catch {
        /* 忽略 */
    }
    state.playing = false
    state.currentTime = 0
}

function seek(sec: number): void {
    if (!ctx) return
    const maxSec = state.duration > 0 ? state.duration : Number.POSITIVE_INFINITY
    const target = Math.min(maxSec, Math.max(0, Number(sec) || 0))
    try {
        ctx.seek(target)
    } catch {
        /* 忽略 */
    }
    state.currentTime = target
}

/** 快捷增减秒数（-5s / +5s） */
function seekByDelta(deltaSec: number): void {
    seek(state.currentTime + (Number(deltaSec) || 0))
}

/** 直接设置实时音量（推子拖动专用，自动中断渐变计时器） */
function setVolume(vol: number): void {
    clearRamp(true)
    const next = clampVolume(Number(vol))
    state.volume = next
    state.isDucked = next < 0.6
    const audio = ensureContext()
    if (!audio) return
    try {
        audio.volume = next
    } catch {
        /* 忽略 */
    }
}

/** 压垫乐（默认淡到 0.28，1.5s） */
function duckTo(target = 0.28, durationMs = 1500): void {
    state.isDucked = target < 1
    void rampVolume(target, durationMs)
}

/** 推高潮（默认推到 1.0，0.8s） */
function swellTo(target = 1.0, durationMs = 800): void {
    state.isDucked = false
    void rampVolume(target, durationMs)
}

/** 仅平滑淡出暂停，不切歌且保持音量复位（应急静音 / 主持临时加词 / 无音乐环节） */
async function fadeOutOnly(durationMs = 1800): Promise<boolean> {
    const epoch = sessionEpoch
    if (!ctx || !state.playing) {
        pause()
        return true
    }
    await rampVolume(0, durationMs)
    if (epoch !== sessionEpoch) return false
    try {
        ctx.pause()
    } catch {
        /* 忽略 */
    }
    state.playing = false
    try {
        ctx.volume = DEFAULT_VOLUME
    } catch {
        /* 忽略 */
    }
    state.volume = DEFAULT_VOLUME
    state.isDucked = false
    return true
}

/** 平滑淡出至 0 后暂停，并把音量复位到默认值供下次播放 */
async function fadeOutAndPause(durationMs = 2800): Promise<boolean> {
    const epoch = sessionEpoch
    if (!ctx) return true
    await rampVolume(0, durationMs)
    if (epoch !== sessionEpoch) return false
    try {
        ctx.pause()
    } catch {
        /* 忽略 */
    }
    state.playing = false
    try {
        ctx.volume = DEFAULT_VOLUME
    } catch {
        /* 忽略 */
    }
    state.volume = DEFAULT_VOLUME
    state.isDucked = false
    return true
}

/**
 * 彻底重置音频会话（切场 / 退场 / 页面卸载时调用）。
 * 递增会话代次让在途的淡出 Promise 立即返回 false（不再执行后续 pause / 状态覆写），
 * 并清空 src 杜绝跨场残音。
 */
function reset(): void {
    sessionEpoch += 1
    // 必须带 resolvePrevious，确保外部 await 不悬挂
    clearRamp(true)
    endedListener = null
    pendingSeekSec = null
    isReady = false

    if (ctx) {
        try {
            ctx.stop()
        } catch {
            /* 忽略 */
        }
        try {
            ctx.src = ''
        } catch {
            /* 忽略 */
        }
        try {
            ctx.volume = DEFAULT_VOLUME
        } catch {
            /* 忽略 */
        }
    }

    state.playing = false
    state.loading = false
    state.currentUrl = ''
    state.currentTrackTitle = ''
    state.currentSceneNo = 0
    state.currentTime = 0
    state.duration = 0
    state.volume = DEFAULT_VOLUME
    state.isDucked = false
    state.error = ''
}

/** 注册单曲自然播放结束回调（用于声音纪念卡整场原声连播） */
function setOnEnded(cb: (() => void) | null): void {
    endedListener = cb
}

const engine = {
    state: readonly(state) as unknown as Readonly<WeddingAudioEngineState>,
    playCue,
    togglePlay,
    pause,
    stop,
    seek,
    seekByDelta,
    setVolume,
    duckTo,
    swellTo,
    fadeOutOnly,
    fadeOutAndPause,
    reset,
    setOnEnded
}

export function useWeddingAudioEngine() {
    return engine
}
