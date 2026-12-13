<template>
    <view class="mixer">
        <!-- 主播控与时间读数 -->
        <view class="mixer__top">
            <view
                class="play-btn press-spring"
                :class="{ 'is-on': playing }"
                @tap="emit('toggle')"
            >
                <view v-if="playing" class="pause-bars">
                    <view class="pause-bar" />
                    <view class="pause-bar" />
                </view>
                <view v-else class="play-tri">
                    <tn-icon name="play-fill" :size="28" />
                </view>
            </view>

            <view class="now">
                <view class="now__row">
                    <text class="now__track ellipsis">{{ trackTitle || '轻触下方 Cue 起播' }}</text>
                    <text class="now__remain t-num">{{ remainText }}</text>
                </view>

                <!-- 触控可拖动 Seek 进度条 -->
                <view
                    class="scrub"
                    @touchstart.stop="onSeekStart"
                    @touchmove.stop.prevent="onSeekMove"
                    @touchend.stop="onSeekEnd"
                    @touchcancel.stop="onSeekEnd"
                    @tap.stop="onSeekTap"
                >
                    <view class="scrub__track">
                        <view class="scrub__fill" :style="{ width: progressPct + '%' }" />
                        <view v-if="duration > 0" class="scrub__thumb" :style="{ left: progressPct + '%' }" />
                    </view>
                </view>

                <view class="now__foot">
                    <text class="now__clock t-num">{{ fmtTime(displayTime) }} / {{ fmtTime(duration) }}</text>
                    <view class="nudge">
                        <view class="nudge__btn" @tap="emit('seek-delta', -5)">
                            <text class="nudge__t t-num">-5s</text>
                        </view>
                        <view class="nudge__btn" @tap="emit('seek-delta', 5)">
                            <text class="nudge__t t-num">+5s</text>
                        </view>
                    </view>
                </view>
            </view>
        </view>

        <!-- 实时音量推子 -->
        <view class="vol">
            <text class="vol__label">VOL</text>
            <view
                class="scrub scrub--vol"
                @touchstart.stop="onVolStart"
                @touchmove.stop.prevent="onVolMove"
                @touchend.stop="onVolEnd"
                @touchcancel.stop="onVolEnd"
                @tap.stop="onVolTap"
            >
                <view class="scrub__track scrub__track--vol">
                    <view class="scrub__fill" :style="{ width: volPct + '%' }" />
                    <view class="scrub__thumb" :style="{ left: volPct + '%' }" />
                </view>
            </view>
            <text class="vol__num t-num">{{ volPct }}%</text>
        </view>

        <!-- 四大防误触演播控音键 -->
        <view class="keys">
            <view class="mkey mkey--duck press-spring" @tap="emit('duck')">
                <text class="mkey__title">压垫乐</text>
                <text class="mkey__sub t-num">28%</text>
            </view>
            <view class="mkey mkey--swell press-spring" @tap="emit('swell')">
                <text class="mkey__title">推高潮</text>
                <text class="mkey__sub t-num">100%</text>
            </view>
            <view
                class="mkey mkey--mute press-spring"
                :class="{ 'is-busy': fading }"
                @tap="emit('fade-only')"
            >
                <text class="mkey__title">仅淡出停</text>
                <text class="mkey__sub t-num">1.8s</text>
            </view>
            <view
                class="mkey mkey--next press-spring"
                :class="{ 'is-busy': fading }"
                @tap="emit('fade-next')"
            >
                <text class="mkey__title">{{ fading ? '淡出中' : '淡出切下环' }}</text>
                <text class="mkey__sub t-num">2.8s</text>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, getCurrentInstance, ref } from 'vue'
import { haptic } from '@/utils/haptics'

const props = defineProps<{
    playing: boolean
    trackTitle: string
    currentTime: number
    duration: number
    volume: number
    fading: boolean
}>()

const emit = defineEmits<{
    (e: 'toggle'): void
    (e: 'seek', sec: number): void
    (e: 'seek-delta', deltaSec: number): void
    (e: 'set-volume', vol: number): void
    (e: 'duck'): void
    (e: 'swell'): void
    (e: 'fade-only'): void
    (e: 'fade-next'): void
}>()

const instance = getCurrentInstance()
const seeking = ref(false)
const seekTarget = ref(0)
let seekRect = { left: 0, width: 0 }
let volRect = { left: 0, width: 0 }

const displayTime = computed(() => (seeking.value ? seekTarget.value : props.currentTime))
const progressPct = computed(() => {
    const dur = Number(props.duration) || 0
    if (dur <= 0) return 0
    return Math.min(100, Math.max(0, (Number(displayTime.value) / dur) * 100))
})
const volPct = computed(() => Math.round(Math.min(1, Math.max(0, Number(props.volume))) * 100))
const remainText = computed(() => {
    const dur = Number(props.duration) || 0
    if (dur <= 0) return '--:--'
    const left = Math.max(0, Math.floor(dur - Number(displayTime.value)))
    return `-${fmtTime(left)}`
})

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function measure(selector: string): Promise<{ left: number; width: number }> {
    return new Promise((resolve) => {
        if (!instance?.proxy) {
            resolve({ left: 0, width: 0 })
            return
        }
        uni.createSelectorQuery()
            .in(instance.proxy)
            .select(selector)
            .boundingClientRect((rect: any) => {
                resolve({ left: Number(rect?.left) || 0, width: Number(rect?.width) || 0 })
            })
            .exec()
    })
}

function clientX(e: any): number | null {
    const t = e?.touches?.[0] || e?.changedTouches?.[0]
    if (t && Number.isFinite(Number(t.clientX ?? t.pageX))) return Number(t.clientX ?? t.pageX)
    if (Number.isFinite(Number(e?.detail?.x))) return Number(e.detail.x)
    return null
}

async function onSeekStart(e: any) {
    if (props.duration <= 0) return
    seekRect = await measure('.scrub__track')
    const x = clientX(e)
    if (x === null || seekRect.width <= 0) return
    seeking.value = true
    seekTarget.value = Math.round(Math.min(1, Math.max(0, (x - seekRect.left) / seekRect.width)) * props.duration)
}

function onSeekMove(e: any) {
    if (!seeking.value || props.duration <= 0 || seekRect.width <= 0) return
    const x = clientX(e)
    if (x === null) return
    seekTarget.value = Math.round(Math.min(1, Math.max(0, (x - seekRect.left) / seekRect.width)) * props.duration)
}

function onSeekEnd() {
    if (!seeking.value) return
    const sec = seekTarget.value
    seeking.value = false
    haptic('light', 'soundpad-seek')
    emit('seek', sec)
}

async function onSeekTap(e: any) {
    if (props.duration <= 0) return
    seekRect = await measure('.scrub__track')
    const x = clientX(e)
    if (x === null || seekRect.width <= 0) return
    const sec = Math.round(Math.min(1, Math.max(0, (x - seekRect.left) / seekRect.width)) * props.duration)
    emit('seek', sec)
}

async function onVolStart(e: any) {
    volRect = await measure('.scrub__track--vol')
    applyVolFromEvent(e)
}

function onVolMove(e: any) {
    applyVolFromEvent(e)
}

function onVolEnd() {
    haptic('light', 'soundpad-vol')
}

async function onVolTap(e: any) {
    volRect = await measure('.scrub__track--vol')
    applyVolFromEvent(e)
}

function applyVolFromEvent(e: any) {
    const x = clientX(e)
    if (x === null || volRect.width <= 0) return
    const ratio = Math.min(1, Math.max(0, (x - volRect.left) / volRect.width))
    emit('set-volume', Number(ratio.toFixed(2)))
}
</script>

<style lang="scss" scoped>
.mixer {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line-strong);
    border-radius: var(--r-lg);
    padding: var(--sp-3);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.mixer__top {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
}

.play-btn {
    flex-shrink: 0;
    width: 92rpx;
    height: 92rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
}

.play-tri {
    transform: translateX(3rpx);
}

.pause-bars {
    display: flex;
    gap: 8rpx;
}

.pause-bar {
    width: 7rpx;
    height: 26rpx;
    border-radius: var(--r-2);
    background: var(--c-stage-on-gold);
}

.now {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.now__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.now__track {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.now__remain {
    flex-shrink: 0;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.scrub {
    padding: 12rpx 0;
    margin: -6rpx 0;
}

.scrub--vol {
    flex: 1;
}

.scrub__track {
    position: relative;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-line);
}

.scrub__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.scrub__thumb {
    position: absolute;
    top: 50%;
    width: 22rpx;
    height: 22rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-soft);
    transform: translate(-50%, -50%);
}

.now__foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.now__clock {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.nudge {
    display: flex;
    gap: var(--sp-1);
}

.nudge__btn {
    padding: 4rpx 12rpx;
    border-radius: var(--r-xs);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.nudge__t {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.vol {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
}

.vol__label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
    letter-spacing: 0.06em;
}

.vol__num {
    width: 72rpx;
    text-align: right;
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.keys {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: var(--sp-1);
}

.mkey {
    height: 88rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2rpx;
}

.mkey--duck {
    border-color: var(--c-stage-info-border);
    background: var(--c-stage-info-bg);
}

.mkey--swell {
    border-color: var(--c-stage-gold-border);
    background: var(--c-stage-gold-bg);
}

.mkey--mute {
    border-color: var(--c-stage-danger-border);
    background: var(--c-stage-danger-bg);
}

.mkey--next {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.mkey.is-busy {
    opacity: 0.5;
}

.mkey__title {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.mkey__sub {
    font-size: var(--fs-18);
    color: var(--c-stage-ink-2);
}

.mkey--next .mkey__title,
.mkey--next .mkey__sub {
    color: var(--c-stage-on-gold);
}
</style>
