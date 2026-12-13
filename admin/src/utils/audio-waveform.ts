export type WaveformStatus = '' | 'ready' | 'fallback'

export type WaveformErrorCode = 'aborted' | 'timeout' | 'unsupported' | 'network_or_cors' | 'decode_failed'

export class WaveformDecodeError extends Error {
    code: WaveformErrorCode
    constructor(code: WaveformErrorCode, message: string) {
        super(message)
        this.name = 'WaveformDecodeError'
        this.code = code
    }
}

export interface DecodedAudioWaveform {
    peaks: number[]
    durationSec: number
    waveformStatus: 'ready'
}

export interface DecodeWaveformOptions {
    count?: number
    timeoutMs?: number
    signal?: AbortSignal
}

const DEFAULT_COUNT = 96
const DEFAULT_TIMEOUT_MS = 15000
const TIMEOUT_MESSAGE = '波形解析超时，请重试或改用估算波形'
const ABORT_MESSAGE = '已取消解析'
const NETWORK_MESSAGE = '无法读取音频数据（可能是外链跨域限制或网络异常）'
const DECODE_MESSAGE = '音频编码异常，无法解析波形'

export function formatAudioDuration(sec?: number): string {
    const value = Number(sec)
    if (!Number.isFinite(value) || value <= 0) {
        return '--:--'
    }
    const total = Math.floor(value)
    const minutes = Math.floor(total / 60)
    const seconds = total % 60
    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`
}

export function normalizePeaks(raw: unknown): number[] {
    let list: unknown = raw
    if (typeof raw === 'string') {
        try {
            list = JSON.parse(raw)
        } catch {
            return []
        }
    }
    if (!Array.isArray(list)) {
        return []
    }
    const nums = list
        .map((item) => Number(item))
        .filter((item) => Number.isFinite(item))
    if (!nums.length) {
        return []
    }
    const max = Math.max(...nums)
    if (max > 0 && max <= 1) {
        return nums.map((item) => Math.round(Math.max(0, Math.min(1, item)) * 100))
    }
    return nums.map((item) => Math.round(Math.max(0, Math.min(100, item))))
}

export function generateFallbackPeaks(seedText: string, count = DEFAULT_COUNT): number[] {
    const total = Math.max(1, Math.floor(count) || DEFAULT_COUNT)
    const text = String(seedText || '')
    let seed = 0
    for (let i = 0; i < text.length; i++) {
        seed = (seed * 31 + text.charCodeAt(i)) % 2147483647
    }
    if (seed <= 0) {
        seed = 20261210
    }
    let state = seed
    const next = () => {
        state = (state * 48271) % 2147483647
        return state / 2147483647
    }
    const peaks: number[] = []
    for (let i = 0; i < total; i++) {
        const wave = Math.sin((i / total) * Math.PI)
        const value = 14 + Math.round((wave * 0.55 + next() * 0.45) * 81)
        peaks.push(Math.max(14, Math.min(95, value)))
    }
    return peaks
}

export async function decodeAudioBufferToPeaks(
    arrayBuffer: ArrayBuffer,
    count = DEFAULT_COUNT
): Promise<DecodedAudioWaveform> {
    const AudioCtor =
        window.AudioContext || (window as any).webkitAudioContext
    if (!AudioCtor) {
        throw new WaveformDecodeError('unsupported', '当前浏览器不支持音频波形解析')
    }
    const actx: AudioContext = new AudioCtor()
    try {
        const decoded = await actx.decodeAudioData(arrayBuffer.slice(0))
        const channel = decoded.getChannelData(0)
        const total = channel.length
        const points = Math.max(1, Math.floor(count) || DEFAULT_COUNT)
        const blockSize = Math.max(1, Math.floor(total / points))
        const stride = Math.max(1, Math.floor(blockSize / 2048))
        const means: number[] = []
        for (let i = 0; i < points; i++) {
            const start = i * blockSize
            const end = Math.min(total, start + blockSize)
            let sum = 0
            let sampled = 0
            for (let j = start; j < end; j += stride) {
                sum += Math.abs(channel[j])
                sampled++
            }
            means.push(sampled ? sum / sampled : 0)
        }
        const maxMean = Math.max(...means, 0)
        const peaks = means.map((mean) => {
            const normalized = maxMean > 0 ? mean / maxMean : 0
            return Math.max(10, Math.min(100, Math.round(10 + normalized * 90)))
        })
        const durationSec =
            Number.isFinite(decoded.duration) && decoded.duration > 0
                ? Math.round(decoded.duration)
                : 0
        return { peaks, durationSec, waveformStatus: 'ready' }
    } finally {
        void actx.close().catch(() => undefined)
    }
}

interface WaveformGuard {
    signal: AbortSignal
    isTimedOut: () => boolean
    cleanup: () => void
}

function createGuard(timeoutMs: number, externalSignal?: AbortSignal): WaveformGuard {
    const controller = new AbortController()
    let timedOut = false
    const timer = window.setTimeout(() => {
        timedOut = true
        controller.abort()
    }, Math.max(1, timeoutMs))
    const handleExternalAbort = () => controller.abort()
    if (externalSignal) {
        if (externalSignal.aborted) {
            controller.abort()
        } else {
            externalSignal.addEventListener('abort', handleExternalAbort, { once: true })
        }
    }
    return {
        signal: controller.signal,
        isTimedOut: () => timedOut,
        cleanup: () => {
            window.clearTimeout(timer)
            externalSignal?.removeEventListener('abort', handleExternalAbort)
        }
    }
}

function createAbortError(guard: WaveformGuard): WaveformDecodeError {
    if (guard.isTimedOut()) {
        return new WaveformDecodeError('timeout', TIMEOUT_MESSAGE)
    }
    return new WaveformDecodeError('aborted', ABORT_MESSAGE)
}

function raceWithAbort<T>(task: Promise<T>, guard: WaveformGuard): Promise<T> {
    return new Promise<T>((resolve, reject) => {
        if (guard.signal.aborted) {
            reject(createAbortError(guard))
            return
        }
        const handleAbort = () => reject(createAbortError(guard))
        guard.signal.addEventListener('abort', handleAbort, { once: true })
        task.then(
            (value) => {
                guard.signal.removeEventListener('abort', handleAbort)
                resolve(value)
            },
            (error) => {
                guard.signal.removeEventListener('abort', handleAbort)
                reject(error)
            }
        )
    })
}

export async function decodeAudioFromFile(
    file: File,
    options: DecodeWaveformOptions = {}
): Promise<DecodedAudioWaveform> {
    const { count = DEFAULT_COUNT, timeoutMs = DEFAULT_TIMEOUT_MS, signal } = options
    const guard = createGuard(timeoutMs, signal)
    try {
        if (guard.signal.aborted) {
            throw createAbortError(guard)
        }
        const arrayBuffer = await raceWithAbort(file.arrayBuffer(), guard)
        try {
            return await raceWithAbort(decodeAudioBufferToPeaks(arrayBuffer, count), guard)
        } catch (error) {
            if (error instanceof WaveformDecodeError) {
                throw error
            }
            throw new WaveformDecodeError('decode_failed', DECODE_MESSAGE)
        }
    } finally {
        guard.cleanup()
    }
}

export async function decodeAudioFromUrl(
    url: string,
    options: DecodeWaveformOptions = {}
): Promise<DecodedAudioWaveform> {
    const { count = DEFAULT_COUNT, timeoutMs = DEFAULT_TIMEOUT_MS, signal } = options
    const guard = createGuard(timeoutMs, signal)
    try {
        if (guard.signal.aborted) {
            throw createAbortError(guard)
        }
        let response: Response
        try {
            response = await raceWithAbort(fetch(url, { signal: guard.signal }), guard)
        } catch (error) {
            if (error instanceof WaveformDecodeError) {
                throw error
            }
            throw new WaveformDecodeError('network_or_cors', NETWORK_MESSAGE)
        }
        if (!response.ok) {
            throw new WaveformDecodeError('network_or_cors', NETWORK_MESSAGE)
        }
        let arrayBuffer: ArrayBuffer
        try {
            arrayBuffer = await raceWithAbort(response.arrayBuffer(), guard)
        } catch (error) {
            if (error instanceof WaveformDecodeError) {
                throw error
            }
            throw new WaveformDecodeError('network_or_cors', NETWORK_MESSAGE)
        }
        try {
            return await raceWithAbort(decodeAudioBufferToPeaks(arrayBuffer, count), guard)
        } catch (error) {
            if (error instanceof WaveformDecodeError) {
                throw error
            }
            throw new WaveformDecodeError('decode_failed', DECODE_MESSAGE)
        }
    } finally {
        guard.cleanup()
    }
}
