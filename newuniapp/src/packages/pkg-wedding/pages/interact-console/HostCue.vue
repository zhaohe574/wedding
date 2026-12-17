<template>
    <view class="cue">
        <view class="screen">
            <text class="dot">●</text>
            <text>大屏 · {{ scene }}</text>
            <text>{{ status }}</text>
        </view>
        <text class="speech">{{ speech }}</text>
    </view>
</template>
<script setup lang="ts">
defineProps<{ scene: string; status: string; speech: string }>()
</script>
<style scoped>
.cue { padding:28rpx; border:1rpx solid var(--c-stage-gold-border); border-radius:28rpx; background:var(--interact-halo); }
.screen { display:flex; align-items:center; gap:14rpx; color:var(--c-stage-gold-soft); font-size:24rpx; }
.dot { color:var(--c-stage-gold); }
.speech { display:block; margin-top:20rpx; font:500 34rpx/1.65 var(--interact-serif); color:var(--c-stage-ink); }
</style>
