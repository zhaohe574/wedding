<template>
    <view class="practice">
        <text class="caption">提前练手 · 不计入本轮</text>
        <view v-if="game === 'rps_knockout'" class="choices">
            <button v-for="(label, i) in hands" :key="label" @tap="duel(i)">{{ label }}</button>
        </view>
        <view v-else-if="game === 'red_packet_rain'" class="choices">
            <button v-for="(item, i) in gifts" :key="item" @tap="collect(i)">{{ item }}</button>
        </view>
        <button v-else-if="game === 'heartbeat_stop'" @tap="stopwatch">
            {{ started ? '定格' : '试着默数 ' + Number(config.target_ms || 13140) / 1000 + ' 秒' }}
        </button>
        <button v-else-if="game === 'light_together'" @tap="spark = !spark">
            <view class="spark" :class="{ lit: spark }" />试送一束光
        </button>
        <button v-else @tap="nextWish">换一句祝福</button>
        <text class="hint">{{ hint }}</text>
    </view>
</template>
<script setup lang="ts">
import { computed, ref } from 'vue'
const props = defineProps<{ game: string; config: Record<string, any> }>()
const spark = ref(false)
const started = ref(0)
const hands = ['石头', '剪刀', '布']
const gifts = computed(() => [props.config.rain_theme === 'wedding_candy' ? '喜糖' : '红包', '金喜蛋', ...(props.config.enable_bomb ? ['酸柠檬'] : [])])
const wishes = ['愿你们三餐四季，岁岁相依。', '愿每一个平凡日子，都有今天的笑容。', '百年好合，永结同心。']
let wish = 0
const feedback = ref('')
const hint = computed(() => {
    if (props.game === 'light_together') return spark.value ? '一人一束光，一起点亮合影' : '开场后再送出正式的一束光'
    if (feedback.value) return feedback.value
    if (props.game === 'rps_knockout') return '选一张牌，和新人试一局'
    if (props.game === 'red_packet_rain') return '点一点，看看不同礼物的分值'
    if (props.game === 'heartbeat_stop') return '开始后凭感觉定格'
    return wishes[0]
})
function nextWish() {
    wish = (wish + 1) % wishes.length
    feedback.value = wishes[wish]
}
function duel(i: number) {
    const rival = Math.floor(Math.random() * hands.length)
    feedback.value = '新人出' + hands[rival] + ' · ' + (i === rival ? '平局' : (i + 1) % 3 === rival ? '你赢了' : '再试一次')
}
let last = 0
let streak = 0
function collect(i: number) {
    const now = Date.now()
    if (now - last > 2400) streak = 0
    last = now
    streak = i === 2 ? 0 : streak + 1
    const factor = streak >= Number(props.config.combo_threshold || 8) ? 2 : 1
    feedback.value = streak ? '+' + ((i ? 10 : 1) * factor) + ' 分 · ' + streak + ' 连击' + (factor === 2 ? ' · 双倍' : '') : '连击中断，重新积累'
}
function stopwatch() {
    if (!started.value) {
        started.value = Date.now()
        feedback.value = '用心默数，准备定格'
        return
    }
    const diff = Date.now() - started.value - Number(props.config.target_ms || 13140)
    feedback.value = diff === 0 ? '分秒不差' : (diff > 0 ? '晚了 ' : '早了 ') + (Math.abs(diff) / 1000).toFixed(2) + ' 秒'
    started.value = 0
}
</script>
<style scoped>
.practice { padding:var(--sp-4); text-align:center; background:var(--interact-halo); color:var(--c-stage-ink); }
.caption,.hint { display:block; margin:var(--sp-3) 0; font-size:26rpx; }
.caption { color:var(--c-stage-gold); letter-spacing:3rpx; }
.choices { display:flex; gap:var(--sp-2); }
button { flex:1; display:flex; justify-content:center; align-items:center; min-height:var(--interact-action); font-size:30rpx; padding:0; color:var(--c-stage-gold-soft); border:1rpx solid var(--c-stage-gold-bg-strong); background:var(--c-stage-gold-bg); transition:transform var(--interact-press); }
button:active { transform:scale(.96); }
.spark { width:44rpx; height:44rpx; margin-right:16rpx; border-radius:50%; background:var(--interact-orb); transition:transform var(--interact-enter); }
.lit { transform:translateY(-26rpx) scale(1.45); box-shadow:var(--shadow-interact-cta); }
</style>
