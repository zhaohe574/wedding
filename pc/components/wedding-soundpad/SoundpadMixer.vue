<template>
    <section class="mixer" aria-label="音频主控台">
        <!-- 顶部：播放键 + 曲目 + 真实 VU 电平条 + 剩余倒计时 -->
        <div class="mixer__top">
            <button
                type="button"
                class="play-btn"
                :class="{ 'is-on': isPlaying }"
                :aria-label="isPlaying ? '暂停播放' : '开始播放'"
                @click="emit('toggle')"
            >
                <span v-if="isPlaying" class="pause-ic" aria-hidden="true">
                    <span class="pause-bar" />
                    <span class="pause-bar" />
                </span>
                <span v-else class="play-tri" aria-hidden="true">▶</span>
            </button>

            <div class="now">
                <div class="now__head">
                    <span class="now__title">{{ trackTitle || '待起播 · 点击上方 Cue 垫片' }}</span>
                    <div class="now__clocks">
                        <span class="now__elapsed">{{ formatClock(currentSec) }} / {{ formatClock(durationSec) }}</span>
                        <span class="now__remain">{{ remainText }}</span>
                    </div>
                </div>

                <!-- 现代 Web 原生可访问进度拖动滑块 -->
                <input
                    class="studio-range"
                    type="range"
                    :min="0"
                    :max="safeDuration"
                    step="0.2"
                    :value="Math.min(safeDuration, currentSec)"
                    :disabled="durationSec <= 0"
                    :style="seekStyle"
                    aria-label="音频播放进度"
                    :aria-valuetext="`${formatClock(currentSec)} / ${formatClock(durationSec)}`"
                    @input="onSeekInput"
                />
            </div>

            <!-- 实时立体声 VU 电平条 -->
            <div class="vu" aria-hidden="true">
                <div
                    v-for="(level, idx) in vuLevels"
                    :key="idx"
                    class="vu__bar"
                    :style="{ transform: `scaleY(${Math.max(0.08, level)})` }"
                />
            </div>
        </div>

        <!-- 中部：实时音量推子滑块 -->
        <div class="fader-row">
            <label class="fader-row__label" for="studio-volume-fader">主推子</label>
            <input
                id="studio-volume-fader"
                class="studio-range studio-range--vol"
                type="range"
                min="0"
                max="100"
                step="1"
                :value="volumePercent"
                :style="volStyle"
                aria-label="主音量推子"
                :aria-valuetext="`${volumePercent}%`"
                @input="onVolumeInput"
            />
            <span class="fader-row__val">{{ volumePercent }}%</span>
        </div>

        <!-- 底部：演播快捷键大热区按钮 -->
        <div class="actions">
            <button type="button" class="act-btn act-btn--duck" @click="emit('duck')">
                <kbd class="act-btn__key">D</kbd>
                <span class="act-btn__name">压垫乐 28%</span>
                <span class="act-btn__sub">1.5s</span>
            </button>
            <button type="button" class="act-btn act-btn--swell" @click="emit('swell')">
                <kbd class="act-btn__key">U</kbd>
                <span class="act-btn__name">推高潮 100%</span>
                <span class="act-btn__sub">0.8s</span>
            </button>
            <button type="button" class="act-btn act-btn--mute" @click="emit('fade-only')">
                <kbd class="act-btn__key">X</kbd>
                <span class="act-btn__name">仅淡出停</span>
                <span class="act-btn__sub">1.8s</span>
            </button>
            <button type="button" class="act-btn act-btn--fade" @click="emit('fade-next')">
                <kbd class="act-btn__key">F</kbd>
                <span class="act-btn__name">淡出切下环</span>
                <span class="act-btn__sub">2.8s</span>
            </button>
            <button type="button" class="act-btn" @click="emit('replay')">
                <kbd class="act-btn__key">R</kbd>
                <span class="act-btn__name">重播 Cue</span>
                <span class="act-btn__sub">瞬跳</span>
            </button>
            <button type="button" class="act-btn" @click="emit('prev')">
                <kbd class="act-btn__key">←</kbd>
                <span class="act-btn__name">上一环</span>
                <span class="act-btn__sub">游标</span>
            </button>
            <button type="button" class="act-btn" @click="emit('next')">
                <kbd class="act-btn__key">→</kbd>
                <span class="act-btn__name">下一环</span>
                <span class="act-btn__sub">同步催场</span>
            </button>
        </div>

        <details class="shortcuts">
            <summary class="shortcuts__summary">键盘快捷键一览</summary>
            <div class="shortcuts__grid">
                <span><kbd>Space</kbd> 播放/暂停</span>
                <span><kbd>D</kbd> 压垫乐 28%</span>
                <span><kbd>U</kbd> 推高潮 100%</span>
                <span><kbd>X</kbd> 仅淡出暂停</span>
                <span><kbd>F</kbd> 淡出切下一环</span>
                <span><kbd>R</kbd> 重播当前 Cue</span>
                <span><kbd>← / →</kbd> 上/下一环游标</span>
                <span><kbd>0 / 1-4</kbd> 切全部/第 1-4 幕</span>
            </div>
        </details>
    </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'

const props = defineProps<{
    isPlaying: boolean
    trackTitle: string
    currentSec: number
    durationSec: number
    volumePercent: number
    vuLevels: number[]
}>()

const emit = defineEmits<{
    (e: 'toggle'): void
    (e: 'seek', sec: number): void
    (e: 'set-volume', percent: number): void
    (e: 'duck'): void
    (e: 'swell'): void
    (e: 'fade-only'): void
    (e: 'fade-next'): void
    (e: 'replay'): void
    (e: 'prev'): void
    (e: 'next'): void
}>()

const safeDuration = computed(() => Math.max(1, props.durationSec || 0))
const remainText = computed(() => {
    if (!props.durationSec || props.durationSec <= 0) return '--:--'
    const left = Math.max(0, Math.floor(props.durationSec - props.currentSec))
    return `-${formatClock(left)}`
})

const seekStyle = computed(() => ({
    '--attr-min': 0,
    '--attr-max': safeDuration.value,
    '--control-value': Math.min(safeDuration.value, Math.max(0, props.currentSec || 0))
}))

const volStyle = computed(() => ({
    '--attr-min': 0,
    '--attr-max': 100,
    '--control-value': Math.min(100, Math.max(0, props.volumePercent || 0))
}))

function formatClock(value: number) {
    if (!Number.isFinite(value) || value <= 0) return '00:00'
    const s = Math.floor(value)
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function onSeekInput(event: Event) {
    const val = Number((event.target as HTMLInputElement).value || 0)
    emit('seek', val)
}

function onVolumeInput(event: Event) {
    const val = Number((event.target as HTMLInputElement).value || 0)
    emit('set-volume', val)
}
</script>

<style scoped>
.mixer {
    padding: 18px 20px;
    border-radius: 20px;
    background: #1c1916;
    border: 1px solid rgba(219, 185, 119, 0.28);
    box-shadow: 0 14px 36px rgba(0, 0, 0, 0.42);
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.mixer__top {
    display: flex;
    align-items: center;
    gap: 16px;
}

.play-btn {
    flex-shrink: 0;
    width: 54px;
    height: 54px;
    border-radius: 50%;
    border: none;
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    color: #181410;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform 0.12s ease;
}

.play-btn:active {
    transform: scale(0.95);
}

.play-tri {
    font-size: 18px;
    transform: translateX(2px);
}

.pause-ic {
    display: flex;
    gap: 5px;
}

.pause-bar {
    width: 4px;
    height: 16px;
    border-radius: 2px;
    background: #181410;
}

.now {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.now__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
}

.now__title {
    font-size: 15px;
    font-weight: 600;
    color: #f3ede3;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.now__clocks {
    flex-shrink: 0;
    display: flex;
    align-items: baseline;
    gap: 10px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
}

.now__elapsed {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.56);
}

.now__remain {
    font-size: 14px;
    font-weight: 600;
    color: #ead19d;
}

.vu {
    flex-shrink: 0;
    display: flex;
    align-items: flex-end;
    gap: 3px;
    height: 36px;
    padding: 4px 8px;
    border-radius: 10px;
    background: #12100e;
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.vu__bar {
    width: 4px;
    height: 100%;
    border-radius: 2px;
    transform-origin: bottom center;
    background: linear-gradient(180deg, #f08b7d 0%, #dbb977 35%, #8fc294 100%);
    transition: transform 0.08s linear;
}

.fader-row {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 4px 12px;
    border-radius: 12px;
    background: #25211d;
}

.fader-row__label {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.65);
    flex-shrink: 0;
}

.fader-row__val {
    width: 44px;
    text-align: right;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 13px;
    font-weight: 600;
    color: #ead19d;
}

/* 现代原生 Range Slider（分离 WebKit 与 Firefox 伪元素，含 progress() 兼容回退） */
.studio-range {
    --slider-track-size: 6px;
    --slider-thumb-size: 16px;
    --slider-track-radius: 999px;
    --slider-thumb-radius: 50%;
    --slider-track-color: #4a4239;
    --slider-fill-color: #dbb977;
    --slider-thumb-color: #ead19d;
    --slider-progress: calc(progress(var(--control-value), var(--attr-min), var(--attr-max)) * 100%);

    appearance: none;
    -webkit-appearance: none;
    width: 100%;
    height: 28px;
    margin: 0;
    padding: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
}

@supports not (opacity: progress(1, 0, 100)) {
    .studio-range {
        --slider-progress: calc(
            (var(--control-value) - var(--attr-min)) / (var(--attr-max) - var(--attr-min)) * 100%
        );
    }
}

.studio-range:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.studio-range:focus-visible {
    outline: 2px solid #ead19d;
    outline-offset: 3px;
    border-radius: 6px;
}

.studio-range::-webkit-slider-runnable-track {
    height: var(--slider-track-size);
    border: 0;
    border-radius: var(--slider-track-radius);
    background: linear-gradient(
        to right,
        var(--slider-fill-color) var(--slider-progress),
        var(--slider-track-color) var(--slider-progress)
    );
}

.studio-range::-webkit-slider-thumb {
    -webkit-appearance: none;
    appearance: none;
    width: var(--slider-thumb-size);
    height: var(--slider-thumb-size);
    margin-top: calc((var(--slider-track-size) - var(--slider-thumb-size)) / 2);
    border: 0;
    border-radius: var(--slider-thumb-radius);
    background: var(--slider-thumb-color);
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.45);
}

.studio-range::-moz-range-track {
    height: var(--slider-track-size);
    border: 0;
    border-radius: var(--slider-track-radius);
    background: var(--slider-track-color);
}

.studio-range::-moz-range-progress {
    height: var(--slider-track-size);
    border-radius: var(--slider-track-radius);
    background: var(--slider-fill-color);
}

.studio-range::-moz-range-thumb {
    width: var(--slider-thumb-size);
    height: var(--slider-thumb-size);
    border: 0;
    border-radius: var(--slider-thumb-radius);
    background: var(--slider-thumb-color);
}

.actions {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 8px;
}

.act-btn {
    padding: 10px 6px;
    border-radius: 12px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.1);
    color: #f3ede3;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    transition: transform 0.1s ease, border-color 0.14s ease;
}

.act-btn:hover {
    border-color: rgba(219, 185, 119, 0.42);
}

.act-btn:active {
    transform: scale(0.97);
}

.act-btn--duck {
    background: rgba(147, 182, 219, 0.14);
    border-color: rgba(147, 182, 219, 0.36);
}

.act-btn--swell {
    background: rgba(219, 185, 119, 0.16);
    border-color: rgba(219, 185, 119, 0.42);
}

.act-btn--mute {
    background: rgba(240, 139, 125, 0.14);
    border-color: rgba(240, 139, 125, 0.38);
}

.act-btn--fade {
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    border-color: transparent;
    color: #181410;
}

.act-btn__key {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    padding: 1px 6px;
    border-radius: 4px;
    background: rgba(0, 0, 0, 0.25);
}

.act-btn--fade .act-btn__key {
    background: rgba(24, 20, 16, 0.16);
    color: #181410;
}

.act-btn__name {
    font-size: 12px;
    font-weight: 600;
}

.act-btn__sub {
    font-size: 10px;
    opacity: 0.72;
}

.shortcuts {
    border-top: 1px solid rgba(243, 237, 227, 0.08);
    padding-top: 10px;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.56);
}

.shortcuts__summary {
    cursor: pointer;
    user-select: none;
}

.shortcuts__grid {
    margin-top: 10px;
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 6px 12px;
}

.shortcuts__grid kbd {
    display: inline-block;
    padding: 1px 5px;
    border-radius: 4px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: #ead19d;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    margin-right: 4px;
}

@media (max-width: 960px) {
    .actions {
        grid-template-columns: repeat(4, minmax(0, 1fr));
    }
}
</style>
