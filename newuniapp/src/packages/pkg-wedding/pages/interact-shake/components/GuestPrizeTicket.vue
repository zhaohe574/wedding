<template>
    <view class="claim-card" @tap="$emit('show')">
        <view class="claim-card__notch claim-card__notch--l" />
        <view class="claim-card__notch claim-card__notch--r" />
        <text class="claim-card__eyebrow">恭喜中奖 · 专属领奖券</text>
        <text v-if="prize" class="claim-card__prize">{{ prize }}</text>
        <text class="claim-card__code">{{ code }}</text>
        <view class="claim-card__divider" />
        <view class="claim-card__status">
            <text class="claim-status-text">{{ verified ? '已核销' : '待核销 · 轻触放大领奖码' }}</text>
        </view>
    </view>
</template>
<script setup lang="ts">
defineProps<{ code: string; prize?: string; verified: boolean }>()
defineEmits<{ (e: 'show'): void }>()
</script>
<style scoped>
.claim-card {
    position: relative;
    overflow: hidden;
    margin-top: var(--sp-2);
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
    text-align: center;
}
.claim-card__notch {
    position: absolute;
    top: 56%;
    width: 28rpx;
    height: 28rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}
.claim-card__notch--l {
    left: -16rpx;
}
.claim-card__notch--r {
    right: -16rpx;
}
.claim-card__divider {
    width: 100%;
    height: 0;
    border-top: 2rpx dashed var(--c-stage-gold-border);
    opacity: 0.7;
}

.claim-card__eyebrow {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}
.claim-card__prize {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.claim-card__code {
    font-family: var(--interact-mono);
    font-size: 136rpx;
    font-weight: var(--fw-semibold);
    line-height: 1;
    letter-spacing: 0.18em;
    color: var(--c-stage-gold);
}
.claim-card__status {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}
.claim-status-text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}
</style>
