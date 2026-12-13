<template>
    <div v-if="track" class="preview-bar">
        <button type="button" class="preview-bar__btn" @click="toggle">
            {{ playing ? '❚❚' : '▶' }}
        </button>

        <div class="preview-bar__meta">
            <div class="preview-bar__title">
                <strong>{{ track.title }}</strong>
                <span v-if="activeCueLabel" class="preview-bar__cue">{{ activeCueLabel }}</span>
            </div>
            <input
                class="preview-bar__range"
                type="range"
                :min="0"
                :max="safeDuration"
                step="0.5"
                :value="Math.min(safeDuration, currentSec)"
                :disabled="durationSec <= 0"
                aria-label="试听进度"
                @input="onSeek"
            />
        </div>

        <span class="preview-bar__clock">{{ fmt(currentSec) }} / {{ fmt(durationSec) }}</span>

        <div v-if="track.default_cues?.length" class="preview-bar__cues">
            <button
                v-for="(cue, idx) in track.default_cues.slice(0, 4)"
                :key="idx"
                type="button"
                class="preview-bar__chip"
                @click="jumpCue(cue.sec, cue.label)"
            >
                {{ fmt(cue.sec) }} {{ cue.label || 'Cue' }}
            </button>
        </div>

        <button type="button" class="preview-bar__close" aria-label="关闭试听条" @click="close">
            ×
        </button>

        <audio
            ref="audioRef"
            preload="auto"
            @loadedmetadata="onMeta"
            @timeupdate="onTime"
            @play="playing = true"
            @pause="playing = false"
            @ended="playing = false"
        />
    </div>
</template>

<script setup lang="ts">
import type { WeddingMusicTrackDto } from '@shared/contracts'
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'

const props = defineProps<{
    track: WeddingMusicTrackDto | null
    cueSec: number
    cueLabel?: string
    playSeq: number
}>()

const emit = defineEmits<{
    (e: 'close'): void
    (e: 'state-change', payload: { trackId: number; playing: boolean }): void
}>()

const audioRef = ref<HTMLAudioElement | null>(null)
const playing = ref(false)
const currentSec = ref(0)
const durationSec = ref(0)
const activeCueLabel = ref('')
let pendingSeek: number | null = null

const safeDuration = computed(() => Math.max(1, durationSec.value || 0))

watch(playing, (val) => {
    emit('state-change', { trackId: props.track?.id || 0, playing: val })
})

watch(
    () => props.playSeq,
    async () => {
        const t = props.track
        if (!t?.audio_url) return
        activeCueLabel.value = props.cueLabel || ''
        await nextTick()
        const el = audioRef.value
        if (!el) return
        if (el.src !== t.audio_url) {
            pendingSeek = Math.max(0, Number(props.cueSec) || 0)
            el.src = t.audio_url
            currentSec.value = pendingSeek
        } else {
            el.currentTime = Math.max(0, Number(props.cueSec) || 0)
            currentSec.value = el.currentTime
        }
        void el.play().catch(() => undefined)
    }
)

function fmt(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function onMeta() {
    const el = audioRef.value
    if (!el) return
    if (Number.isFinite(el.duration)) durationSec.value = el.duration
    if (pendingSeek !== null) {
        el.currentTime = pendingSeek
        pendingSeek = null
    }
}

function onTime() {
    const el = audioRef.value
    if (!el) return
    currentSec.value = el.currentTime || 0
    if (Number.isFinite(el.duration) && el.duration > 0) durationSec.value = el.duration
}

function toggle() {
    const el = audioRef.value
    if (!el) return
    if (el.paused) void el.play().catch(() => undefined)
    else el.pause()
}

function jumpCue(sec: number, label: string) {
    const el = audioRef.value
    if (!el) return
    activeCueLabel.value = label || ''
    el.currentTime = Math.max(0, Number(sec) || 0)
    currentSec.value = el.currentTime
    void el.play().catch(() => undefined)
}

function onSeek(event: Event) {
    const el = audioRef.value
    if (!el) return
    el.currentTime = Number((event.target as HTMLInputElement).value || 0)
    currentSec.value = el.currentTime
}

function close() {
    audioRef.value?.pause()
    playing.value = false
    emit('close')
}

onUnmounted(() => {
    audioRef.value?.pause()
})
</script>

<style scoped lang="scss">
.preview-bar {
    position: sticky;
    bottom: 12px;
    z-index: 30;
    margin-top: 16px;
    padding: 12px 16px;
    border-radius: 14px;
    background: #181614;
    border: 1px solid rgba(219, 185, 119, 0.36);
    box-shadow: 0 12px 32px rgba(16, 24, 40, 0.24);
    color: #f3ede3;
    display: flex;
    align-items: center;
    gap: 14px;
}

.preview-bar__btn {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c6a15b 100%);
    color: #181410;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    flex-shrink: 0;
}

.preview-bar__meta {
    flex: 1;
    min-width: 180px;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.preview-bar__title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
}

.preview-bar__cue {
    padding: 1px 8px;
    border-radius: 999px;
    background: rgba(219, 185, 119, 0.16);
    color: #ead19d;
    font-size: 11px;
}

.preview-bar__range {
    width: 100%;
    accent-color: #c6a15b;
    cursor: pointer;
}

.preview-bar__clock {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.72);
    flex-shrink: 0;
}

.preview-bar__cues {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.preview-bar__chip {
    padding: 4px 9px;
    border-radius: 999px;
    border: 1px solid rgba(219, 185, 119, 0.35);
    background: rgba(219, 185, 119, 0.1);
    color: #ead19d;
    font-size: 11px;
    cursor: pointer;
}

.preview-bar__chip:hover {
    background: rgba(219, 185, 119, 0.24);
}

.preview-bar__close {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    border: 1px solid rgba(243, 237, 227, 0.16);
    background: transparent;
    color: rgba(243, 237, 227, 0.7);
    font-size: 16px;
    cursor: pointer;
}
</style>
