<template>
    <view class="steps-shell" :class="{ 'is-scroll': scrollable }">
        <scroll-view
            v-if="scrollable"
            scroll-x
            class="steps-scroll"
            :scroll-into-view="scrollTargetId"
            scroll-with-animation
            :show-scrollbar="false"
        >
            <view
                class="steps steps--scroll"
                :aria-label="`流程进度，第 ${current + 1} 步，共 ${steps.length} 步：${
                    steps[current] || ''
                }`"
            >
                <view
                    v-for="(s, i) in steps"
                    :id="'step-item-' + i"
                    :key="i"
                    class="steps__item"
                    :class="{
                        'is-done': i < current,
                        'is-current': i === current,
                        'is-failed': i === failedIndex
                    }"
                    :aria-current="i === current ? 'step' : undefined"
                >
                    <view class="steps__head" aria-hidden="true">
                        <view
                            class="steps__seg"
                            :class="{
                                'is-hidden': i === 0,
                                'is-done': i <= current
                            }"
                        />
                        <view class="steps__dot">
                            <tn-icon v-if="i < current" name="check" :size="22" />
                            <text v-else class="steps__no t-num">{{ i + 1 }}</text>
                        </view>
                        <view
                            class="steps__seg"
                            :class="{
                                'is-hidden': i === steps.length - 1,
                                'is-done': i < current
                            }"
                        />
                    </view>
                    <text class="steps__label">{{ s }}</text>
                </view>
            </view>
        </scroll-view>

        <view
            v-else
            class="steps"
            :aria-label="`流程进度，第 ${current + 1} 步，共 ${steps.length} 步：${
                steps[current] || ''
            }`"
        >
            <view
                v-for="(s, i) in steps"
                :key="i"
                class="steps__item"
                :class="{
                    'is-done': i < current,
                    'is-current': i === current,
                    'is-failed': i === failedIndex
                }"
                :aria-current="i === current ? 'step' : undefined"
            >
                <view class="steps__head" aria-hidden="true">
                    <view
                        class="steps__seg"
                        :class="{
                            'is-hidden': i === 0,
                            'is-done': i <= current
                        }"
                    />
                    <view class="steps__dot">
                        <tn-icon v-if="i < current" name="check" :size="22" />
                        <text v-else class="steps__no t-num">{{ i + 1 }}</text>
                    </view>
                    <view
                        class="steps__seg"
                        :class="{
                            'is-hidden': i === steps.length - 1,
                            'is-done': i < current
                        }"
                    />
                </view>
                <text class="steps__label">{{ s }}</text>
            </view>
        </view>

        <view v-if="scrollable" class="steps-shell__fade" aria-hidden="true" />
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'

/**
 * 步骤条（只读展示，收编 booking.vue 内联 .steps2）。
 * 契约：不控制步骤切换（由页面 nextStep/prevStep + 底栏按钮）、无 @change、不可点、
 * 不写 STEPS 文案、不改业务步骤数 —— 调用方传几段就渲染几段。
 * > 4 步（附加项逐项独立成步）时转为横向滚动，节点按文案弹性伸缩并跟随当前步自动定位。
 */
const props = withDefaults(
    defineProps<{
        steps: string[]
        /** 0-based，由页面 step 驱动 */
        current: number
        /** 失败步索引，标 --c-danger */
        failedIndex?: number
    }>(),
    { failedIndex: -1 }
)

const scrollable = computed(() => props.steps.length > 4)
const scrollTargetId = computed(() => `step-item-${Math.max(0, props.current - 1)}`)
</script>

<style lang="scss" scoped>
.steps-shell {
    position: relative;
    width: 100%;

    &__fade {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        width: 56rpx;
        background: linear-gradient(90deg, rgba(255, 255, 255, 0) 0%, var(--c-bg) 88%);
        pointer-events: none;
        z-index: 2;
    }
}

.steps-scroll {
    width: 100%;
    white-space: nowrap;
}

.steps {
    display: flex;
    align-items: center;
    height: 116rpx;
    padding: 0 var(--page-gutter);
    box-sizing: border-box;

    &--scroll {
        display: inline-flex;
        min-width: 100%;
        padding: 0 56rpx 0 var(--page-gutter);
        box-sizing: border-box;
    }

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12rpx;
    }

    &--scroll &__item {
        flex: none;
        min-width: 144rpx;
        max-width: 248rpx;
    }

    &__head {
        align-self: stretch;
        width: 100%;
        height: 52rpx;
        display: flex;
        align-items: center;
    }

    &__seg {
        flex: 1;
        height: 2rpx;
        background: var(--c-line-strong);
        transition: background-color var(--dur-base) var(--ease-out);

        &.is-hidden {
            visibility: hidden;
        }

        &.is-done {
            background: var(--c-ink);
        }
    }

    &__dot {
        flex: none;
        width: 38rpx;
        height: 38rpx;
        border-radius: var(--r-pill);
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--c-surface);
        border: 2rpx solid var(--c-control-border);
        box-sizing: border-box;
        transition:
            background-color var(--dur-base) var(--ease-out),
            border-color var(--dur-base) var(--ease-out),
            box-shadow var(--dur-base) var(--ease-out);
    }

    &__no {
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--c-ink-3);
        line-height: var(--lh-none);
    }

    &__label {
        box-sizing: border-box;
        max-width: 100%;
        padding: 0 12rpx;
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink-3);
        line-height: var(--lh-tight);
        text-align: center;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    &--scroll &__label {
        padding: 0 18rpx;
    }

    .is-done &__dot {
        background: var(--c-ink);
        border-color: var(--c-ink);
        color: var(--c-ink-inverse);
    }

    .is-done &__label {
        color: var(--c-ink-2);
    }

    .is-current &__dot {
        background: var(--c-active-bg);
        border-color: var(--c-active-border);
        color: var(--c-active-fg);
        box-shadow:
            0 0 0 4rpx var(--c-bg),
            0 0 0 6rpx var(--c-brand);
    }

    .is-current &__no {
        color: var(--c-active-fg);
        font-weight: var(--fw-semibold);
    }

    .is-current &__label {
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    .is-failed &__dot {
        background: var(--c-danger);
        border-color: var(--c-danger);
        color: var(--c-on-danger);
    }

    .is-failed &__no {
        color: var(--c-on-danger);
    }
}

/* 减弱动效下状态色直接切换，不做过渡 */
@media (prefers-reduced-motion: reduce) {
    .steps__dot,
    .steps__seg {
        transition: none;
    }
}
</style>
