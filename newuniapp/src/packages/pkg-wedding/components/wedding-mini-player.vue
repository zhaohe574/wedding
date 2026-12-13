<template>
    <view class="dock">
        <view class="dock__inner">
            <view
                class="dock__play press-spring"
                :class="{ 'is-on': playing }"
                aria-role="button"
                :aria-label="playing ? '暂停' : '播放'"
                @tap="emit('toggle')"
            >
                <view v-if="playing" class="dock__pause" aria-hidden="true">
                    <view class="dock__pause-bar" />
                    <view class="dock__pause-bar" />
                </view>
                <view v-else class="dock__tri" aria-hidden="true">
                    <tn-icon name="play-fill" :size="26" />
                </view>
            </view>

            <view class="dock__meta">
                <view class="dock__title-row">
                    <text class="dock__title ellipsis">{{ title || placeholder }}</text>
                    <text v-if="sceneNo > 0" class="dock__scene t-num">NO.{{ padNo(sceneNo) }}</text>
                </view>

                <view
                    class="dock__scrub"
                    @touchstart.stop="onScrubStart"
                    @touchmove.stop.prevent="onScrubMove"
                    @touchend.stop="onScrubEnd"
                    @touchcancel.stop="onScrubEnd"
                    @tap.stop="onScrubTap"
                >
                    <view class="dock__track">
                        <view class="dock__fill" :style="{ width: progressPct + '%' }" />
                        <view
                            v-if="duration > 0"
                            class="dock__thumb"
                            :class="{ 'is-active': scrubbing }"
                            :style="{ left: progressPct + '%' }"
                        />
                    </view>
                </view>

                <view class="dock__time-row">
                    <text class="dock__time t-num">{{ fmtTime(displayTime) }}</text>
                    <text class="dock__time dock__time--dim t-num">{{ fmtTime(duration) }}</text>
                </view>
            </view>

            <view v-if="hasRight" class="dock__right">
                <slot name="right" />
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, getCurrentInstance, ref } from 'vue'
import { haptic } from '@/utils/haptics'

const props = withDefaults(
    defineProps<{
        playing: boolean
        title?: string
        placeholder?: string
        sceneNo?: number
        currentTime: number
        duration: number
        hasRight?: boolean
    }>(),
    {
        title: '',
        placeholder: '轻触 Cue 开始试听',
        sceneNo: 0,
        hasRight: true
    }
)

const emit = defineEmits<{
    (e: 'toggle'): void
    (e: 'seek', sec: number): void
}>()

const instance = getCurrentInstance()
const scrubbing = ref(false)
const scrubSec = ref(0)
let trackRect = { left: 0, width: 0 }

const displayTime = computed(() => (scrubbing.value ? scrubSec.value : props.currentTime))
const progressPct = computed(() => {
    const dur = Number(props.duration) || 0
    if (dur <= 0) return 0
    return Math.min(100, Math.max(0, (Number(displayTime.value) / dur) * 100))
})

function padNo(n: number) {
    return String(Math.max(0, Math.floor(n))).padStart(2, '0')
}

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function measureTrack(): Promise<{ left: number; width: number }> {
    return new Promise((resolve) => {
        if (!instance?.proxy) {
            resolve(trackRect)
            return
        }
        uni.createSelectorQuery()
            .in(instance.proxy)
            .select('.dock__track')
            .boundingClientRect((rect: any) => {
                if (rect && rect.width > 0) {
                    trackRect = { left: Number(rect.left) || 0, width: Number(rect.width) || 0 }
                }
                resolve(trackRect)
            })
            .exec()
    })
}

function calcSecFromClientX(clientX: number): number {
    const dur = Number(props.duration) || 0
    if (dur <= 0 || trackRect.width <= 0) return 0
    const ratio = Math.min(1, Math.max(0, (clientX - trackRect.left) / trackRect.width))
    return Math.round(ratio * dur)
}

function extractClientX(e: any): number | null {
    const touch = e?.touches?.[0] || e?.changedTouches?.[0]
    if (touch && Number.isFinite(Number(touch.clientX ?? touch.pageX))) {
        return Number(touch.clientX ?? touch.pageX)
    }
    if (Number.isFinite(Number(e?.detail?.x))) return Number(e.detail.x)
    return null
}

async function onScrubStart(e: any) {
    if (props.duration <= 0) return
    await measureTrack()
    const x = extractClientX(e)
    if (x === null) return
    scrubbing.value = true
    scrubSec.value = calcSecFromClientX(x)
}

function onScrubMove(e: any) {
    if (!scrubbing.value || props.duration <= 0) return
    const x = extractClientX(e)
    if (x === null) return
    scrubSec.value = calcSecFromClientX(x)
}

function onScrubEnd() {
    if (!scrubbing.value) return
    const target = scrubSec.value
    scrubbing.value = false
    haptic('light', 'wedding-seek')
    emit('seek', target)
}

async function onScrubTap(e: any) {
    if (props.duration <= 0) return
    await measureTrack()
    const x = extractClientX(e)
    if (x === null) return
    const target = calcSecFromClientX(x)
    haptic('light', 'wedding-seek')
    emit('seek', target)
}
</script>

<style lang="scss" scoped>
.dock {
    position: fixed;
    left: var(--sp-3);
    right: var(--sp-3);
    bottom: calc(var(--sp-3) + var(--safe-bottom));
    z-index: 40;
}

.dock__inner {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    padding: var(--sp-2) var(--sp-3);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-line-strong);
    border-radius: var(--r-lg);
    box-shadow: var(--shadow-stage-dock);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
}

.dock__play {
    flex-shrink: 0;
    width: 84rpx;
    height: 84rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
}

.dock__tri {
    display: flex;
    align-items: center;
    justify-content: center;
    /* 光学重心补偿：播放三角形视觉偏左，向尖端微调 3rpx */
    transform: translateX(3rpx);
}

.dock__pause {
    display: flex;
    align-items: center;
    gap: 8rpx;
}

.dock__pause-bar {
    width: 6rpx;
    height: 24rpx;
    border-radius: var(--r-2);
    background: var(--c-stage-on-gold);
}

.dock__meta {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.dock__title-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.dock__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.dock__scene {
    flex-shrink: 0;
    padding: 4rpx var(--sp-1);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    border-radius: var(--r-xs);
    line-height: var(--lh-none);
}

.dock__scrub {
    padding: 14rpx 0;
    margin: -8rpx 0;
}

.dock__track {
    position: relative;
    height: 8rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-line);
}

.dock__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.dock__thumb {
    position: absolute;
    top: 50%;
    width: 20rpx;
    height: 20rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-soft);
    transform: translate(-50%, -50%);
    transition: transform var(--dur-fast) var(--ease-spring);
}

.dock__thumb.is-active {
    transform: translate(-50%, -50%) scale(1.35);
}

.dock__time-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.dock__time {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
    line-height: var(--lh-none);
}

.dock__time--dim {
    color: var(--c-stage-ink-3);
}

.dock__right {
    flex-shrink: 0;
    display: flex;
    align-items: center;
}
</style>
