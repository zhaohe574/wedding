<template>
    <div class="wf" tabindex="0" @keydown="onKeydown">
        <div class="wf__source">
            <el-button type="primary" plain :disabled="uploadAudioBusy" @click="openAudioMaterialPicker">
                从素材库选择
            </el-button>
            <MaterialPicker
                ref="audioPickerRef"
                type="audio"
                :limit="1"
                hidden-upload
                @select-items="handleMaterialSelect"
            />
            <upload
                type="audio"
                :limit="1"
                :data="{ scope: uploadScope || 'mine' }"
                @audio-busy="handleUploadAudioBusy"
                @success="handleUploadSuccess"
                @error="handleUploadError"
            >
                <el-button type="primary" plain :loading="uploadAudioBusy">
                    {{ uploadAudioBusy ? '上传解析中…' : '上传音频' }}
                </el-button>
            </upload>
            <el-input
                v-model="urlDraft"
                clearable
                placeholder="音频地址 URL（上传后自动填充）"
                @change="commitManualUrl"
                @clear="clearAudioSource"
            />
        </div>

        <!-- 交互式波形轨道与 Cue 旗标 -->
        <div class="wf__deck" :class="{ 'is-empty': !audioUrl }">
            <div class="wf__controls">
                <button
                    type="button"
                    class="wf__play"
                    :disabled="!audioUrl || isBlocked"
                    @click="togglePlay"
                >
                    {{ isPlaying ? '❚❚' : '▶' }}
                </button>
                <span class="wf__clock">
                    <strong>{{ formatSec(currentSec) }}</strong>
                    <span>/ {{ formatSec(effectiveDuration) }}</span>
                </span>
                <div class="wf__nudge">
                    <el-button size="small" :disabled="!audioUrl || isBlocked" @click="nudge(-5)">
                        -5s
                    </el-button>
                    <el-button size="small" :disabled="!audioUrl || isBlocked" @click="nudge(5)">
                        +5s
                    </el-button>
                </div>
                <el-button
                    type="primary"
                    size="small"
                    :disabled="!audioUrl || isBlocked"
                    @click="addCueAtCurrent"
                >
                    在当前播放点打 Cue [M]
                </el-button>
                <el-button size="small" plain @click="addManualCue">+ 手动 Cue</el-button>
            </div>

            <div ref="trackRef" class="wf__canvas-wrap" @click="onTrackClick">
                <canvas ref="canvasRef" class="wf__canvas" width="640" height="84" />
                <div class="wf__playhead" :style="{ left: `${playheadPct}%` }" />
                <button
                    v-for="(cue, idx) in cues"
                    :key="`pin-${cue.sec}-${idx}`"
                    type="button"
                    class="wf__pin"
                    :style="{ left: `${pinPct(cue.sec)}%` }"
                    :title="`${formatSec(cue.sec)} ${cue.label || '未命名'}`"
                    @click.stop="seekTo(cue)"
                >
                    <span class="wf__pin-sec">{{ formatSec(cue.sec) }}</span>
                </button>

                <div v-if="isBlocked" class="wf__overlay" @click.stop>
                    <template v-if="uploadAudioBusy || parseState === 'parsing'">
                        <el-icon class="wf__overlay-spin" :size="20"><Loading /></el-icon>
                        <span>
                            {{
                                uploadAudioBusy ? '正在上传并解析波形…' : '正在解析音频波形…'
                            }}
                        </span>
                        <el-button
                            v-if="!uploadAudioBusy && parseState === 'parsing'"
                            size="small"
                            plain
                            @click.stop="cancelRemoteParse"
                        >
                            取消
                        </el-button>
                    </template>
                    <template v-else-if="parseState === 'error'">
                        <span class="wf__overlay-error">{{ parseError }}</span>
                        <div class="wf__overlay-ops">
                            <el-button type="primary" size="small" @click.stop="retryParse">
                                重新解析
                            </el-button>
                            <el-button size="small" plain @click.stop="useFallbackWaveform">
                                使用估算波形继续
                            </el-button>
                        </div>
                    </template>
                </div>
            </div>

            <div class="wf__hint">
                <span>点击波形定位 · 空格播放 · M 打 Cue</span>
                <span v-if="parseState === 'fallback'" class="wf__hint-status">
                    <el-tag size="small" type="warning">估算波形</el-tag>
                    <el-button link type="primary" size="small" @click="retryParse">
                        重新解析
                    </el-button>
                </span>
            </div>

            <audio
                ref="audioRef"
                preload="metadata"
                :src="audioUrl"
                @loadedmetadata="handleLoadedMetadata"
                @timeupdate="handleTimeUpdate"
                @play="isPlaying = true"
                @pause="isPlaying = false"
                @ended="isPlaying = false"
            />
        </div>

        <!-- Cue 行内结构化编辑（含 ±1s 微调） -->
        <div v-if="cues.length" class="wf__rows">
            <div v-for="(cue, index) in cues" :key="`row-${index}`" class="cue-row">
                <div class="cue-row__time">
                    <el-button size="small" @click="updateCue(index, 'sec', Math.max(0, Number(cue.sec) - 1))">
                        -1s
                    </el-button>
                    <el-input-number
                        :model-value="cue.sec"
                        :min="0"
                        :step="1"
                        size="small"
                        :controls="false"
                        class="cue-row__sec"
                        @update:model-value="updateCue(index, 'sec', Number($event) || 0)"
                    />
                    <el-button size="small" @click="updateCue(index, 'sec', Number(cue.sec) + 1)">
                        +1s
                    </el-button>
                </div>
                <el-input
                    :model-value="cue.label"
                    size="small"
                    placeholder="Cue 名称（如 父亲托付）"
                    @update:model-value="updateCue(index, 'label', String($event))"
                />
                <el-input
                    :model-value="cue.action_tip"
                    size="small"
                    placeholder="动作提示（选填）"
                    @update:model-value="updateCue(index, 'action_tip', String($event))"
                />
                <div class="cue-row__ops">
                    <el-button
                        link
                        type="primary"
                        :disabled="!audioUrl || isBlocked"
                        @click="seekTo(cue)"
                    >
                        试听
                    </el-button>
                    <el-button link type="danger" @click="removeCue(index)">删除</el-button>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type { WeddingMusicCue } from '@shared/contracts'
import { Loading } from '@element-plus/icons-vue'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'

import { fileSaveAudioMeta } from '@/api/file'
import MaterialPicker from '@/components/material/picker.vue'
import {
    decodeAudioFromUrl,
    generateFallbackPeaks,
    normalizePeaks,
    WaveformDecodeError,
    type WaveformStatus
} from '@/utils/audio-waveform'

const props = withDefaults(
    defineProps<{
        audioUrl: string
        audioFileId?: number
        durationSec: number
        waveformPeaks?: number[]
        waveformStatus?: WaveformStatus
        cues: WeddingMusicCue[]
        uploadScope?: 'mine' | 'public'
    }>(),
    {
        audioFileId: 0,
        waveformPeaks: () => [],
        waveformStatus: '',
        uploadScope: 'mine'
    }
)

export interface WaveformParsingState {
    blocking: boolean
    status: 'idle' | 'parsing' | 'ready' | 'fallback' | 'error'
    error?: string
}

const emit = defineEmits<{
    (event: 'update:audioUrl', value: string): void
    (event: 'update:audioFileId', value: number): void
    (event: 'update:durationSec', value: number): void
    (event: 'update:waveformPeaks', value: number[]): void
    (event: 'update:waveformStatus', value: WaveformStatus): void
    (event: 'update:cues', value: WeddingMusicCue[]): void
    (event: 'parsing-change', value: WaveformParsingState): void
}>()

const audioRef = ref<HTMLAudioElement | null>(null)
const canvasRef = ref<HTMLCanvasElement | null>(null)
const trackRef = ref<HTMLDivElement | null>(null)
const audioPickerRef = ref<InstanceType<typeof MaterialPicker>>()

const isPlaying = ref(false)
const currentSec = ref(0)
const detectedDuration = ref(0)
const peaks = ref<number[]>([])
const urlDraft = ref('')

const parseState = ref<'idle' | 'parsing' | 'ready' | 'fallback' | 'error'>('idle')
const parseError = ref('')
const uploadAudioBusy = ref(false)

const isBlocked = computed(
    () => uploadAudioBusy.value || parseState.value === 'parsing' || parseState.value === 'error'
)

const effectiveDuration = computed(() =>
    Math.max(Number(props.durationSec) || 0, Math.round(detectedDuration.value || 0))
)
const playheadPct = computed(() => {
    const dur = effectiveDuration.value
    if (dur <= 0) return 0
    return Math.min(100, Math.max(0, (currentSec.value / dur) * 100))
})

let activeController: AbortController | null = null
let parseSeq = 0
let skipNextUrlWatch = false

watch(
    [isBlocked, parseState, parseError, uploadAudioBusy],
    () => {
        emit('parsing-change', {
            blocking: isBlocked.value,
            status: uploadAudioBusy.value ? 'parsing' : parseState.value,
            error: parseError.value || undefined
        })
    },
    { immediate: true }
)

function pinPct(sec: number) {
    const dur = effectiveDuration.value
    if (dur <= 0) return 0
    return Math.min(98, Math.max(2, (Number(sec) / dur) * 100))
}

function formatSec(sec: number) {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(safe / 60)
    const s = safe % 60
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
}

function drawWaveform() {
    const canvas = canvasRef.value
    if (!canvas) return
    const ctx = canvas.getContext('2d')
    if (!ctx) return

    const w = canvas.width
    const h = canvas.height
    ctx.clearRect(0, 0, w, h)

    const hasAudio = Boolean(props.audioUrl)
    const bars = peaks.value.length ? peaks.value : generateFallbackPeaks(props.audioUrl || 'empty')
    const progressRatio = playheadPct.value / 100
    const step = w / bars.length
    const barW = Math.max(2, step - 2)

    bars.forEach((amp, idx) => {
        const ratio = Math.max(0.1, Math.min(1, (Number(amp) || 0) / 100))
        const barH = Math.max(6, ratio * (h - 22))
        const x = idx * step + 1
        const y = (h - barH) / 2 + 4
        if (!hasAudio) {
            ctx.fillStyle = 'rgba(148, 163, 184, 0.16)'
        } else if (!peaks.value.length) {
            ctx.fillStyle = 'rgba(148, 163, 184, 0.22)'
        } else {
            const played = idx / bars.length <= progressRatio
            ctx.fillStyle = played ? '#c6a15b' : 'rgba(148, 163, 184, 0.42)'
        }
        ctx.beginPath()
        ctx.roundRect?.(x, y, barW, barH, 2)
        if (!ctx.roundRect) ctx.rect(x, y, barW, barH)
        ctx.fill()
    })
}

function abortActiveParse() {
    parseSeq += 1
    if (activeController) {
        activeController.abort()
        activeController = null
    }
}

function applyReadyPeaks(nextPeaks: number[], status: 'ready' | 'fallback') {
    peaks.value = normalizePeaks(nextPeaks)
    parseState.value = status
    parseError.value = ''
    drawWaveform()
}

async function parseRemoteWaveform(url: string, fileId = props.audioFileId || 0) {
    if (!url.trim()) {
        peaks.value = []
        parseState.value = 'idle'
        parseError.value = ''
        drawWaveform()
        return
    }
    abortActiveParse()
    const controller = new AbortController()
    activeController = controller
    const seq = ++parseSeq
    parseState.value = 'parsing'
    parseError.value = ''

    try {
        const decoded = await decodeAudioFromUrl(url, {
            signal: controller.signal,
            timeoutMs: 15000
        })
        if (seq !== parseSeq) return
        peaks.value = decoded.peaks
        parseState.value = 'ready'
        emit('update:waveformPeaks', decoded.peaks)
        emit('update:waveformStatus', 'ready')
        if (decoded.durationSec > 0) {
            detectedDuration.value = decoded.durationSec
            emit('update:durationSec', decoded.durationSec)
        }
        if (fileId > 0) {
            void fileSaveAudioMeta({
                id: fileId,
                duration_sec: decoded.durationSec,
                waveform_peaks: decoded.peaks,
                waveform_status: 'ready'
            }).catch(() => undefined)
        }
        drawWaveform()
    } catch (err) {
        if (seq !== parseSeq) return
        parseState.value = 'error'
        parseError.value =
            err instanceof WaveformDecodeError
                ? err.message
                : '波形解析失败，请重试或改用估算波形'
        peaks.value = []
        drawWaveform()
    }
}

function openAudioMaterialPicker() {
    audioPickerRef.value?.showPopup(-1)
}

function handleMaterialSelect(items: any[]) {
    const item = items?.[0]
    if (!item) return
    const url = String(item.url || item.uri || '').trim()
    if (!url) return
    const fileId = Number(item.id) || 0
    const itemDuration = Number(item.duration_sec) || 0
    const itemPeaks = normalizePeaks(item.waveform_peaks)
    const itemStatus: WaveformStatus =
        item.waveform_status === 'ready' || item.waveform_status === 'fallback'
            ? item.waveform_status
            : itemPeaks.length
              ? 'ready'
              : ''

    abortActiveParse()
    audioRef.value?.pause()
    isPlaying.value = false
    currentSec.value = 0
    detectedDuration.value = itemDuration

    if (url !== props.audioUrl) {
        skipNextUrlWatch = true
    }
    urlDraft.value = url
    emit('update:audioUrl', url)
    emit('update:audioFileId', fileId)
    emit('update:durationSec', itemDuration)

    if (itemPeaks.length > 0 && itemStatus) {
        emit('update:waveformPeaks', itemPeaks)
        emit('update:waveformStatus', itemStatus)
        applyReadyPeaks(itemPeaks, itemStatus)
    } else {
        emit('update:waveformPeaks', [])
        emit('update:waveformStatus', '')
        void parseRemoteWaveform(url, fileId)
    }
}

function handleUploadAudioBusy(busy: boolean) {
    uploadAudioBusy.value = busy
    if (busy) {
        audioRef.value?.pause()
        isPlaying.value = false
        abortActiveParse()
    }
}

function handleUploadSuccess(response: any) {
    const data = response?.data || {}
    const url = String(data.uri || data.url || '').trim()
    if (!url) return
    const fileId = Number(data.id) || 0
    const uploadedDuration = Number(data.duration_sec) || 0
    const uploadedPeaks = normalizePeaks(data.waveform_peaks)
    const decodeError = String(data.waveform_decode_error || '').trim()

    abortActiveParse()
    currentSec.value = 0
    detectedDuration.value = uploadedDuration

    if (url !== props.audioUrl) {
        skipNextUrlWatch = true
    }
    urlDraft.value = url
    emit('update:audioUrl', url)
    emit('update:audioFileId', fileId)
    emit('update:durationSec', uploadedDuration)

    if (uploadedPeaks.length > 0) {
        emit('update:waveformPeaks', uploadedPeaks)
        emit('update:waveformStatus', 'ready')
        applyReadyPeaks(uploadedPeaks, 'ready')
    } else if (decodeError) {
        emit('update:waveformPeaks', [])
        emit('update:waveformStatus', '')
        peaks.value = []
        parseState.value = 'error'
        parseError.value = decodeError
        drawWaveform()
    } else {
        emit('update:waveformPeaks', [])
        emit('update:waveformStatus', '')
        void parseRemoteWaveform(url, fileId)
    }
}

function handleUploadError() {
    uploadAudioBusy.value = false
}

function commitManualUrl(value: string) {
    const nextUrl = String(value || '').trim()
    if (nextUrl === props.audioUrl.trim()) return
    abortActiveParse()
    currentSec.value = 0
    detectedDuration.value = 0

    if (nextUrl !== props.audioUrl) {
        skipNextUrlWatch = true
    }
    emit('update:audioUrl', nextUrl)
    emit('update:audioFileId', 0)
    emit('update:durationSec', 0)
    emit('update:waveformPeaks', [])
    emit('update:waveformStatus', '')

    if (!nextUrl) {
        peaks.value = []
        parseState.value = 'idle'
        parseError.value = ''
        drawWaveform()
    } else {
        void parseRemoteWaveform(nextUrl, 0)
    }
}

function clearAudioSource() {
    urlDraft.value = ''
    commitManualUrl('')
}

function useFallbackWaveform() {
    const fallback = generateFallbackPeaks(props.audioUrl || 'audio', 96)
    emit('update:waveformPeaks', fallback)
    emit('update:waveformStatus', 'fallback')
    applyReadyPeaks(fallback, 'fallback')
    if ((props.audioFileId || 0) > 0) {
        void fileSaveAudioMeta({
            id: props.audioFileId,
            duration_sec: effectiveDuration.value || undefined,
            waveform_peaks: fallback,
            waveform_status: 'fallback'
        }).catch(() => undefined)
    }
}

function cancelRemoteParse() {
    abortActiveParse()
    parseState.value = 'error'
    parseError.value = '已取消波形解析，可重新解析或使用估算波形继续'
}

function retryParse() {
    if (!props.audioUrl.trim()) return
    void parseRemoteWaveform(props.audioUrl.trim(), props.audioFileId || 0)
}

watch(
    () => props.audioUrl,
    () => {
        urlDraft.value = props.audioUrl || ''
        if (skipNextUrlWatch) {
            skipNextUrlWatch = false
            return
        }
        abortActiveParse()
        currentSec.value = 0
        detectedDuration.value = 0
        isPlaying.value = false

        if (!props.audioUrl.trim()) {
            peaks.value = []
            parseState.value = 'idle'
            parseError.value = ''
            drawWaveform()
            return
        }
        const cached = normalizePeaks(props.waveformPeaks)
        if (cached.length > 0) {
            const status = props.waveformStatus === 'fallback' ? 'fallback' : 'ready'
            applyReadyPeaks(cached, status)
            return
        }
        void parseRemoteWaveform(props.audioUrl.trim(), props.audioFileId || 0)
    },
    { immediate: true }
)

watch([currentSec, () => props.durationSec], () => drawWaveform())

function handleLoadedMetadata() {
    const audio = audioRef.value
    if (!audio || !Number.isFinite(audio.duration)) return
    detectedDuration.value = audio.duration
    emit('update:durationSec', Math.round(audio.duration))
}

function handleTimeUpdate() {
    const audio = audioRef.value
    if (!audio) return
    currentSec.value = audio.currentTime || 0
    if (Number.isFinite(audio.duration) && audio.duration > 0) {
        detectedDuration.value = audio.duration
        if (props.durationSec <= 0) emit('update:durationSec', Math.round(audio.duration))
    }
}

function togglePlay() {
    if (isBlocked.value) return
    const audio = audioRef.value
    if (!audio || !props.audioUrl) return
    if (audio.paused) void audio.play().catch(() => undefined)
    else audio.pause()
}

function nudge(delta: number) {
    if (isBlocked.value) return
    const audio = audioRef.value
    if (!audio) return
    audio.currentTime = Math.max(0, Math.min(effectiveDuration.value || 9999, audio.currentTime + delta))
    currentSec.value = audio.currentTime
}

function onTrackClick(event: MouseEvent) {
    if (isBlocked.value) return
    const el = trackRef.value
    const audio = audioRef.value
    const dur = effectiveDuration.value
    if (!el || !audio || dur <= 0) return
    const rect = el.getBoundingClientRect()
    const ratio = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width))
    audio.currentTime = ratio * dur
    currentSec.value = audio.currentTime
}

const sortCues = (list: WeddingMusicCue[]) =>
    [...list].sort((a, b) => Number(a.sec) - Number(b.sec))

function addCueAtCurrent() {
    if (isBlocked.value) return
    const sec = Math.max(0, Math.floor(audioRef.value?.currentTime || currentSec.value || 0))
    emit('update:cues', sortCues([...props.cues, { sec, label: '', action_tip: '' }]))
}

function addManualCue() {
    const lastSec = props.cues.length
        ? Math.max(...props.cues.map((c) => Number(c.sec) || 0))
        : 0
    emit('update:cues', sortCues([...props.cues, { sec: lastSec + 10, label: '', action_tip: '' }]))
}

function updateCue(index: number, key: keyof WeddingMusicCue, value: string | number) {
    const next = props.cues.map((cue, idx) => (idx === index ? { ...cue, [key]: value } : { ...cue }))
    emit('update:cues', key === 'sec' ? sortCues(next) : next)
}

function removeCue(index: number) {
    emit(
        'update:cues',
        props.cues.filter((_, idx) => idx !== index)
    )
}

function seekTo(cue: WeddingMusicCue) {
    if (isBlocked.value) return
    const audio = audioRef.value
    if (!audio) return
    audio.currentTime = Math.max(0, Number(cue.sec) || 0)
    currentSec.value = audio.currentTime
    void audio.play().catch(() => undefined)
}

function onKeydown(event: KeyboardEvent) {
    const tag = (event.target as HTMLElement | null)?.tagName
    if (tag === 'INPUT' || tag === 'TEXTAREA') return
    if (isBlocked.value) return
    if (event.code === 'Space') {
        event.preventDefault()
        togglePlay()
    } else if (event.code === 'KeyM' && props.audioUrl) {
        event.preventDefault()
        addCueAtCurrent()
    }
}

onMounted(() => drawWaveform())
onUnmounted(() => {
    abortActiveParse()
    audioRef.value?.pause()
})
</script>

<style scoped lang="scss">
.wf {
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: 12px;
    outline: none;
}

.wf__source {
    display: flex;
    gap: 10px;
    align-items: center;

    .el-input {
        flex: 1;
    }
}

.wf__deck {
    padding: 14px;
    border-radius: 12px;
    background: #181614;
    border: 1px solid #2e2923;
    color: #f3ede3;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.wf__controls {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.wf__play {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c6a15b 100%);
    color: #181410;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
}

.wf__play:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.wf__clock {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 13px;
    display: inline-flex;
    gap: 4px;
    margin-right: auto;
    color: rgba(243, 237, 227, 0.65);

    strong {
        color: #ead19d;
    }
}

.wf__nudge {
    display: inline-flex;
    gap: 4px;
}

.wf__canvas-wrap {
    position: relative;
    height: 84px;
    border-radius: 8px;
    background: #12100e;
    border: 1px solid rgba(243, 237, 227, 0.08);
    cursor: pointer;
    overflow: hidden;
}

.wf__canvas {
    width: 100%;
    height: 100%;
    display: block;
}

.wf__playhead {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 2px;
    background: #ead19d;
    pointer-events: none;
}

.wf__pin {
    position: absolute;
    top: 4px;
    transform: translateX(-50%);
    padding: 1px 6px;
    border-radius: 999px;
    border: 1px solid rgba(234, 209, 157, 0.7);
    background: rgba(24, 20, 16, 0.9);
    color: #ead19d;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    cursor: pointer;
    z-index: 2;
}

.wf__pin:hover {
    background: #c6a15b;
    color: #181410;
}

.wf__overlay {
    position: absolute;
    inset: 0;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 6px 12px;
    text-align: center;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.85);
    background: rgba(18, 16, 14, 0.78);
    backdrop-filter: blur(1px);
    cursor: default;
}

.wf__overlay-spin {
    animation: wf-spin 1s linear infinite;
}

@keyframes wf-spin {
    to {
        transform: rotate(360deg);
    }
}

.wf__overlay-error {
    max-width: 420px;
    line-height: 1.5;
    color: #f0b9a4;
}

.wf__overlay-ops {
    display: inline-flex;
    gap: 8px;
}

.wf__hint {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.5);
}

.wf__hint-status {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.wf__rows {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.cue-row {
    display: grid;
    grid-template-columns: 168px 1fr 1fr 84px;
    gap: 8px;
    align-items: center;
}

.cue-row__time {
    display: flex;
    align-items: center;
    gap: 4px;
}

.cue-row__sec {
    width: 68px;
}

.cue-row__ops {
    display: flex;
    justify-content: flex-end;
    gap: 4px;
}
</style>
