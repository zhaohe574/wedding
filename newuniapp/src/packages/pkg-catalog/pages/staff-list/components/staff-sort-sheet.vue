<template>
    <view v-if="rendered" class="sort-sheet">
        <view
            class="sort-sheet__mask"
            :class="{ 'is-open': shown }"
            @tap="close"
            @touchmove.stop.prevent="blockTouch"
        />

        <view
            class="sort-sheet__panel"
            :class="{ 'is-open': shown }"
            aria-role="dialog"
            aria-label="排序方式"
        >
            <view class="sort-sheet__handle" />

            <view class="sort-sheet__head">
                <text class="sort-sheet__title">排序方式</text>
                <view class="sort-sheet__close hit-88" aria-role="button" aria-label="关闭" @tap="close">
                    <tn-icon name="close" :size="30" class="sort-sheet__close-ic" />
                </view>
            </view>

            <scroll-view class="sort-sheet__list" scroll-y :show-scrollbar="false">
                <view
                    v-for="(opt, i) in options"
                    :key="opt.key"
                    class="sort-sheet__row hit-88"
                    :class="{ 'is-last': i === options.length - 1 }"
                    hover-class="is-pressed"
                    aria-role="button"
                    :aria-label="opt.label"
                    @tap="pick(opt.key)"
                >
                    <text class="sort-sheet__label" :class="{ 'is-on': opt.key === current }">{{
                        opt.label
                    }}</text>
                    <tn-icon
                        v-if="opt.key === current"
                        name="check"
                        :size="32"
                        class="sort-sheet__check"
                    />
                </view>
            </scroll-view>
        </view>
    </view>
</template>

<script setup lang="ts">
/**
 * 排序方式底部抽屉（暖白纸感，替代系统 uni.showActionSheet）。
 *
 * 只做单选：点中即回写并收起，副标题/解释文案一律不加。
 * 显隐用 rendered + shown 两拍：先挂节点再抬升，关闭等过渡结束再卸载。
 */
import { onUnmounted, ref, watch } from 'vue'
import { haptic } from '@/utils/haptics'

const props = defineProps<{
    modelValue: boolean
    current: string
    options: Array<{ key: string; label: string }>
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'select', key: string): void
}>()

const OPEN_REVEAL_MS = 24
const CLOSE_MS = 240

function readReducedMotion(): boolean {
    try {
        const matchMedia = (globalThis as any).matchMedia
        return typeof matchMedia === 'function'
            ? !!matchMedia('(prefers-reduced-motion: reduce)').matches
            : false
    } catch {
        return false
    }
}

const rendered = ref(false)
const shown = ref(false)
const reducedMotion = ref(readReducedMotion())

let revealTimer: ReturnType<typeof setTimeout> | null = null
let closeTimer: ReturnType<typeof setTimeout> | null = null

function clearTimers() {
    if (revealTimer) {
        clearTimeout(revealTimer)
        revealTimer = null
    }
    if (closeTimer) {
        clearTimeout(closeTimer)
        closeTimer = null
    }
}

function open() {
    clearTimers()
    reducedMotion.value = readReducedMotion()
    rendered.value = true
    shown.value = false
    // 先画一帧关闭态，再抬起来，否则框架合并两次状态看不到上滑
    revealTimer = setTimeout(() => {
        revealTimer = null
        if (!props.modelValue) return
        shown.value = true
    }, OPEN_REVEAL_MS)
}

function playClose() {
    clearTimers()
    shown.value = false
    closeTimer = setTimeout(
        () => {
            closeTimer = null
            rendered.value = false
        },
        reducedMotion.value ? 20 : CLOSE_MS
    )
}

function close() {
    if (!props.modelValue) return
    emit('update:modelValue', false)
    playClose()
}

function pick(key: string) {
    haptic('light', 'staff-sort')
    emit('select', key)
    emit('update:modelValue', false)
    playClose()
}

/** 遮罩上的 touchmove 只用于吃掉事件，锁住底层页面滚动 */
function blockTouch() {
    // no-op：拦截由 .stop.prevent 完成
}

watch(
    () => props.modelValue,
    (visible) => {
        if (visible) open()
        else if (rendered.value) playClose()
    }
)

if (props.modelValue) open()

onUnmounted(clearTimers)
</script>

<style lang="scss" scoped>
.sort-sheet {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 300;
}

.sort-sheet__mask {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: var(--c-mask);
    opacity: 0;
    transition: opacity var(--dur-base) var(--ease-out);

    &.is-open {
        opacity: 1;
    }
}

.sort-sheet__panel {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    max-height: 45vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background: var(--c-surface);
    border-radius: var(--r-xl) var(--r-xl) 0 0;
    padding-bottom: calc(20rpx + env(safe-area-inset-bottom, 0px));
    transform: translate3d(0, 100%, 0);
    transition: transform var(--dur-base) var(--ease-out);

    &.is-open {
        transform: translate3d(0, 0, 0);
    }
}

.sort-sheet__handle {
    flex: none;
    width: 72rpx;
    height: 8rpx;
    margin: var(--sp-2) auto var(--sp-1);
    border-radius: var(--r-pill);
    background: var(--c-line-strong);
}

.sort-sheet__head {
    flex: none;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    min-height: 88rpx;
    padding: 0 var(--sp-3) 0 36rpx;
}

.sort-sheet__title {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    line-height: var(--lh-tight);
    color: var(--c-ink);
}

.sort-sheet__close {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 56rpx;
    height: 56rpx;
    flex: none;
}

.sort-sheet__close-ic {
    color: var(--c-ink-3);
}

.sort-sheet__list {
    flex: 1;
    min-height: 0;
    max-height: calc(45vh - 140rpx);
}

.sort-sheet__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    min-height: 92rpx;
    padding: 0 36rpx;
    border-bottom: 1rpx solid var(--c-line);

    &.is-last {
        border-bottom: none;
    }
}

.sort-sheet__label {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-md);
    line-height: var(--lh-tight);
    color: var(--c-ink-2);

    &.is-on {
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }
}

.sort-sheet__check {
    flex: none;
    color: var(--c-brand-text);
}

@media (prefers-reduced-motion: reduce) {
    .sort-sheet__mask {
        transition: none;
    }

    .sort-sheet__panel {
        transition-duration: 1ms;
    }
}
</style>
