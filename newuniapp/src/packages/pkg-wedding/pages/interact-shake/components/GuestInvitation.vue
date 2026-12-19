<template>
    <view class="cover">
        <image v-if="photo && !failed" class="photo" mode="aspectFill" :src="photo" @error="failed = true" />
        <view class="shade" />
        <view class="caption">
            <text class="names">{{ names || '欢迎来到我们的婚礼' }}</text>
            <text v-if="date" class="date">{{ date }}</text>
        </view>
    </view>
</template>
<script setup lang="ts">
import { ref } from 'vue'
defineProps<{ names?: string; photo?: string; date?: string }>()
const failed = ref(false)
</script>
<style scoped>
.cover { position:relative; height:clamp(200rpx,25vh,440rpx); overflow:hidden; border-radius:32rpx; background:var(--interact-halo); animation:arrive var(--interact-enter); }
.photo,.shade { position:absolute; inset:0; width:100%; height:100%; }
.shade { background:var(--interact-veil); }
.caption { position:absolute; bottom:30rpx; left:34rpx; right:32rpx; display:flex; flex-direction:column; }
.names { font:500 48rpx var(--interact-serif); letter-spacing:3rpx; }
.date { margin-top:12rpx; font-size:23rpx; letter-spacing:6rpx; color:var(--c-stage-gold-soft); }
@keyframes arrive { from { opacity:0; transform:scale(.98) } }
@media (prefers-reduced-motion: reduce) {
    .cover { animation: none; }
}
</style>
