<template>
    <view class="panel">
        <view class="stephead">
            <text class="stephead__title">选择附加项</text>
        </view>

        <view class="optlist">
            <view
                class="optcard"
                :class="{ 'is-on': selected }"
                hover-class="is-pressed"
                aria-role="checkbox"
                :aria-checked="selected"
                @tap="emit('toggle')"
            >
                <view class="optcard__top">
                    <view class="optcard__namewrap">
                        <text class="optcard__name ellipsis">{{ addon.name }}</text>
                        <view v-if="isRecommended" class="optcard__rec">
                            <tn-icon name="star-fill" :size="14" class="optcard__rec-ic" />
                            <text class="optcard__rec-text">推荐</text>
                        </view>
                    </view>
                    <view class="optcard__tick" aria-hidden="true">
                        <tn-icon v-if="selected" name="check" :size="18" />
                    </view>
                </view>
                <text v-if="descText" class="optcard__desc ellipsis-2">{{ descText }}</text>
                <view class="optcard__price">
                    <price
                        size="sm"
                        :content="addonPrice(addon)"
                        prefix="+¥"
                        :trim-zeros="true"
                    />
                    <price
                        v-if="origPrice > Number(addonPrice(addon))"
                        size="sm"
                        :content="origPrice"
                        line-through
                        :trim-zeros="true"
                    />
                </view>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { addonDesc, addonOriginalPrice, addonPrice, addonRecommend } from '../booking-helpers'

const props = defineProps<{
    addon: any
    selected: boolean
}>()

const emit = defineEmits<{
    (e: 'toggle'): void
}>()

const descText = computed(() => addonDesc(props.addon))
const origPrice = computed(() => addonOriginalPrice(props.addon))
const isRecommended = computed(() => addonRecommend(props.addon))
</script>

<style lang="scss" scoped>
.panel {
    padding: 24rpx 42rpx 0;
}

.stephead {
    margin-bottom: 20rpx;

    &__title {
        display: block;
        font-size: var(--fs-30);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-tight);
    }
}

.optlist {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.optcard {
    position: relative;
    min-width: 0;
    padding: 24rpx;
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-card-border);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);
    transition:
        border-color var(--dur-fast) var(--ease-out),
        box-shadow var(--dur-base) var(--ease-out);

    &.is-on {
        border-color: var(--c-active-border);
        box-shadow: var(--shadow-card-hover);

        .optcard__tick {
            background: var(--c-active-bg);
            border-color: var(--c-active-border);
            color: var(--c-active-fg);
        }
    }

    &__top {
        display: flex;
        align-items: flex-start;
        gap: var(--sp-2);
    }

    &__namewrap {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        gap: 10rpx;
    }

    &__name {
        min-width: 0;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-tight);
    }

    &__rec {
        flex: none;
        display: inline-flex;
        align-items: center;
        gap: 4rpx;
        height: 34rpx;
        padding: 0 10rpx;
        border-radius: var(--r-xs);
        background: var(--c-brand);
        color: var(--c-on-brand);
    }

    &__rec-ic,
    &__rec-text {
        color: var(--c-on-brand);
        font-size: var(--fs-18);
        line-height: var(--lh-none);
    }

    &__tick {
        flex: none;
        width: 36rpx;
        height: 36rpx;
        margin-top: 2rpx;
        border-radius: var(--r-pill);
        background: transparent;
        border: 2rpx solid var(--c-control-border);
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;
        opacity: 1;
        transition:
            background-color var(--dur-fast) var(--ease-out),
            border-color var(--dur-fast) var(--ease-out);
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__price {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
        margin-top: 14rpx;
    }
}
</style>
