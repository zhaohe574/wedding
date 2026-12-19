<template>
    <view class="light" :class="{ complete: finished, offered: sent }">
        <image v-if="photo && !failed" class="photo" :src="photo" mode="aspectFill" @error="failed = true" />
        <view class="veil" />
        <text class="names">{{ names || '致今夜的新人' }}</text>
        <text class="date">{{ date }}</text>
        <view class="glow" :class="{ pulse }" @tap="send">
            <view class="orbit" /><view class="orb" />
        </view>
        <text class="line">{{ finished ? '谢谢你们，点亮了我们的今天。' : '今晚，有你们在，才完整。' }}</text>
        <text class="total">{{ total }} 束光 · {{ finished ? (sent ? '其中一束来自你' : '为新人送上祝福') : '汇聚成今晚的星光' }}</text>
        <button v-if="!finished && joined" class="send" :disabled="busy" @tap="send">{{ sent ? '已送出我的光' : busy ? '正在送出…' : '送出我的光' }}</button>
        <button v-else-if="finished" class="send" @tap="$emit('next')">返回现场</button>
        <text v-else class="total">观战中 · 请看向大屏</text>
    </view>
</template>

<script setup lang="ts">
import { computed, ref, onUnmounted } from 'vue'
import { interactGuestGameAction } from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'

const props = defineProps<{
    ticket: string
    roundId: number
    runId: string
    joined: boolean
    finished: boolean
    photo?: string
    names?: string
    date?: string
    state: Record<string, any> | null
}>()
defineEmits<{ (event: 'next'): void }>()
const failed = ref(false)
const busy = ref(false)
const pulse = ref(false)
const confirmed = ref(0)
const total = computed(() => Math.max(confirmed.value, Number(props.state?.light_count || 0)))
const sent = computed(() => Boolean(props.state?.sent || confirmed.value))
let timer: ReturnType<typeof setTimeout> | undefined
onUnmounted(() => clearTimeout(timer))

async function send() {
    if (props.finished || !props.joined || busy.value || !props.runId) return
    pulse.value = true
    clearTimeout(timer)
    timer = setTimeout(() => pulse.value = false, 750)
    if (sent.value) return
    busy.value = true
    try {
        const result = await interactGuestGameAction(props.ticket, {
            action: 'light_send', game_type: 'light_together', round_id: props.roundId, run_instance_id: props.runId
        })
        if (!result.accepted) return toast.info('送光已结束，请看向大屏')
        confirmed.value = result.game_state.light_count
    } catch {
        toast.info('暂未确认，轻触重试')
    } finally {
        busy.value = false
    }
}
</script>

<style scoped>
.light { position:relative; isolation:isolate; overflow:hidden; display:flex; flex-direction:column; align-items:center; justify-content:center; min-height:72vh; padding:36rpx; border-radius:32rpx; background:var(--interact-halo); animation:rise var(--interact-enter); }
.photo,.veil { position:absolute; inset:0; width:100%; height:100%; z-index:-2; }
.photo { opacity:.2; transition:opacity .8s; }
.complete .photo { opacity:.85; }
.veil { z-index:-1; background:var(--interact-veil); }
.names,.line { font: 500 46rpx var(--interact-serif); text-align:center; text-shadow:var(--shadow-stage-card); }
.date,.total { margin-top:20rpx; color:var(--c-stage-gold-soft); font-size:26rpx; letter-spacing:4rpx; }
.glow { position:relative; display:flex; align-items:center; justify-content:center; height:32vh; width:100%; background:var(--interact-halo); }
.orbit,.orb { position:absolute; border-radius:50%; }
.orbit { width:260rpx; height:260rpx; border:1px solid var(--c-stage-gold-border); animation:breathe 3.2s ease-in-out infinite alternate; }
.orb { width:152rpx; height:152rpx; background:var(--interact-orb); box-shadow:var(--shadow-stage-gold); }
.pulse .orb { animation:offer .75s ease-out; }
.offered .orb { transform:scale(.64); }
.complete .glow { opacity:0; }
.line { font-size:34rpx; }
.send { width:100%; margin-top:52rpx; border-radius:80rpx; background:var(--c-stage-gold-grad); color:var(--c-stage-on-gold); font-size:32rpx; font-weight:600; line-height:var(--interact-action); }
@keyframes rise { from { opacity:0; transform:translateY(18rpx) } }
@keyframes offer { to { transform:translateY(-25vh) scale(.15); opacity:0; } }
@keyframes breathe { to { transform:scale(1.35); opacity:.3; } }
@media (prefers-reduced-motion: reduce) {
    .light, .orbit, .pulse .orb { animation: none; }
    .photo { transition: none; }
}
</style>
