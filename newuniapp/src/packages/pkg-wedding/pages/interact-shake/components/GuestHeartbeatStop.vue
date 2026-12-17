<template>
    <view class="hb-root">
        <view class="hb-card">
            <view v-if="!isBlindPhase && !lockedDetail" class="hb-card__head">
                <text class="hb-target-pill">目标 {{ targetSecText }} 秒</text>
            </view>

            <!-- 已定格结果态 -->
            <template v-if="lockedDetail">
                <view class="hb-locked">
                    <text class="hb-locked__time">已定格</text>
                    <text class="hb-locked__desc">请看向大屏，稍后揭晓误差</text>
                </view>
            </template>

            <!-- 计时 / 盲数态 -->
            <template v-else>
                <view class="hb-dial" :class="{ 'is-blind': isBlindPhase }">
                    <view class="hb-dial__ring hb-dial__ring--outer" />
                    <view class="hb-dial__ring hb-dial__ring--inner" />
                    <view class="hb-dial__core">
                        <text v-if="!isBlindPhase" class="hb-eyebrow">心动时刻</text>
                        <text v-if="!isBlindPhase" class="hb-dial__num t-num">{{ liveElapsedText }}s</text>
                        <view v-else class="hb-blind-heart">
                            <text class="hb-blind-heart__icon">♥</text>
                            <text class="hb-blind-heart__mask">用心默数</text>
                        </view>
                        <text class="hb-dial__hint">{{
                            isBlindPhase
                                ? '凭感觉，轻触定格'
                                : `${blindAfterSecText} 秒后进入迷雾盲数`
                        }}</text>
                    </view>
                </view>

                <!-- 巨型防误触单次定格按钮 -->
                <view
                    class="hb-stop-btn press-spring"
                    :class="{ 'is-busy': submitting }"
                    @touchstart.stop="onTapStop"
                >
                    <text class="hb-stop-btn__main">{{ submitting ? '定格中…' : '定格' }}</text>
                    <text v-if="!isBlindPhase" class="hb-stop-btn__sub">仅一次机会</text>
                </view>
            </template>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { interactGuestGameAction } from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'

export interface HeartbeatLockedDetail {
    elapsed_ms: number
    target_ms: number
    diff_ms: number
    is_perfect: boolean
    server_calibrated?: boolean
}

const props = withDefaults(
    defineProps<{
        roundId: number
        runInstanceId: string
        roundStartMs: number
        serverOffsetMs: number
        remainingSec: number
        gameConfig?: Record<string, any> | null
        ticket: string
        initialLocked?: HeartbeatLockedDetail | null
    }>(),
    {
        gameConfig: () => ({}),
        initialLocked: null
    }
)

const emit = defineEmits<{
    (e: 'locked', detail: HeartbeatLockedDetail): void
}>()

const targetMs = computed(() => Math.max(3000, Number(props.gameConfig?.target_ms || 13140)))
const blindAfterMs = computed(() => Math.max(1000, Number(props.gameConfig?.blind_after_ms || 3000)))
const targetSecText = computed(() => (targetMs.value / 1000).toFixed(2))
const blindAfterSecText = computed(() => (blindAfterMs.value / 1000).toFixed(1))

const elapsedMs = ref(0)
const submitting = ref(false)
const lockedDetail = ref<HeartbeatLockedDetail | null>(props.initialLocked ? { ...props.initialLocked } : null)

let clockTimer: ReturnType<typeof setInterval> | null = null
let mountedAtFallbackMs = Date.now()

watch(
    () => props.initialLocked,
    (next) => {
        if (next && !lockedDetail.value) {
            lockedDetail.value = { ...next }
            stopClock()
        }
    }
)

const isBlindPhase = computed(() => elapsedMs.value >= blindAfterMs.value)
const liveElapsedText = computed(() => formatSec(elapsedMs.value))

function formatSec(ms: number): string {
    const safe = Math.max(0, Math.round(Number(ms) || 0))
    const s = Math.floor(safe / 1000)
    const rem = safe % 1000
    const sStr = s < 10 ? `0${s}` : String(s)
    const msStr = String(rem).padStart(3, '0')
    return `${sStr}.${msStr}`
}

function currentElapsedMs(): number {
    const nowSrv = Date.now() + Number(props.serverOffsetMs || 0)
    if (props.roundStartMs > 0) {
        return Math.max(0, nowSrv - props.roundStartMs)
    }
    return Math.max(0, Date.now() - mountedAtFallbackMs)
}

function stopClock() {
    if (clockTimer) {
        clearInterval(clockTimer)
        clockTimer = null
    }
}

let lockedAt: number | null = null
async function onTapStop() {
    if (submitting.value || lockedDetail.value) return
    submitting.value = true
    lockedAt ??= currentElapsedMs()
    const frozenElapsed = lockedAt
    elapsedMs.value = frozenElapsed
    stopClock()

    try {
        if (typeof uni?.vibrateShort === 'function') {
            uni.vibrateShort({ type: 'heavy' } as any)
        }
    } catch {
        // ignore
    }

    try {
        const res = await interactGuestGameAction(
            props.ticket,
            {
                game_type: 'heartbeat_stop',
                action: 'heartbeat_stop',
                round_id: props.roundId,
                run_instance_id: props.runInstanceId,
                elapsed_ms: frozenElapsed
            },
            { timeout: 3000 }
        )
        const d = res?.detail && typeof res.detail === 'object' ? res.detail : null
        if (res?.accepted || res?.already_stopped) {
            const detail: HeartbeatLockedDetail = {
                elapsed_ms: Number(d?.elapsed_ms ?? frozenElapsed),
                target_ms: Number(d?.target_ms ?? targetMs.value),
                diff_ms: Number(d?.diff_ms ?? Math.abs(frozenElapsed - targetMs.value)),
                is_perfect: Boolean(d?.is_perfect),
                server_calibrated: Boolean(d?.server_calibrated)
            }
            lockedDetail.value = detail
            emit('locked', detail)
            return
        }
        const code = String(res?.code || '')
        if (code === 'NOT_STARTED') {
            toast.info('计时还未开始，请稍候')
        } else if (code === 'NOT_IN_ROSTER') {
            toast.info('你尚未加入本轮名单')
        } else {
            toast.info('本轮定格窗口已结束')
        }
        submitting.value = false
    } catch {
        // 网络瞬断兜底展示本地冻结值并允许重试一次
        submitting.value = false
        toast.error('网络开小差了，请再点一次定格')
    }
}

onMounted(() => {
    mountedAtFallbackMs = Date.now()
    if (lockedDetail.value) return
    elapsedMs.value = currentElapsedMs()
    clockTimer = setInterval(() => {
        if (lockedDetail.value) {
            stopClock()
            return
        }
        elapsedMs.value = currentElapsedMs()
    }, 31)
})

onUnmounted(() => {
    stopClock()
})
</script>

<style lang="scss" scoped>
.hb-root {
    position: relative;
    z-index: 2;
    width: 100%;
    flex: 1;
    display: flex;
    flex-direction: column;
}

.hb-card {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-4);
}

.hb-card__head {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.hb-target-pill {
    display: inline-flex;
    align-items: baseline;
    gap: 10rpx;
    padding: 8rpx 20rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
}

.hb-target-pill__label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.hb-target-pill__val {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.hb-timer-pill {
    padding: 8rpx 20rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.hb-timer-pill.is-urgent {
    background: rgba(225, 29, 72, 0.25);
    border-color: rgba(251, 113, 133, 0.7);
}

.hb-timer-pill__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.hb-eyebrow {
    font-size: var(--fs-20);
    letter-spacing: 0.16em;
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.hb-dial {
    position: relative;
    width: 440rpx;
    height: 440rpx;
    display: flex;
    align-items: center;
    justify-content: center;
}

.hb-dial__ring {
    position: absolute;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
}

.hb-dial__ring--outer {
    inset: 0;
    opacity: 0.45;
}

.hb-dial.is-blind .hb-dial__ring--outer {
    animation: hb-beat 1.15s ease-in-out infinite;
    border-color: #f472b6;
}

.hb-dial__ring--inner {
    inset: 28rpx;
    border-style: dashed;
    opacity: 0.7;
}

.hb-dial__core {
    position: relative;
    z-index: 2;
    width: 340rpx;
    height: 340rpx;
    border-radius: var(--r-pill);
    background: radial-gradient(circle, rgba(219, 39, 119, 0.22) 0%, var(--c-stage-surface-2) 75%);
    border: 2rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12rpx;
    padding: 20rpx;
    box-sizing: border-box;
    text-align: center;
}

.hb-dial__num {
    font-size: 68rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    letter-spacing: 2rpx;
}

.hb-blind-heart {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6rpx;
}

.hb-blind-heart__icon {
    font-size: 64rpx;
    line-height: 1;
    color: #f472b6;
    animation: hb-beat 1.15s ease-in-out infinite;
}

.hb-blind-heart__mask {
    font-size: 46rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    letter-spacing: 4rpx;
}

.hb-dial__hint {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.hb-stop-btn {
    width: 100%;
    padding: 34rpx var(--sp-4);
    border-radius: 36rpx;
    background: linear-gradient(135deg, #ec4899 0%, #db2777 45%, #be185d 100%);
    box-shadow: 0 16rpx 40rpx rgba(219, 39, 119, 0.42);
    border: 2rpx solid rgba(253, 242, 248, 0.45);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6rpx;
    box-sizing: border-box;
}

.hb-stop-btn.is-busy {
    opacity: 0.72;
}

.hb-stop-btn__en {
    font-size: 18rpx;
    letter-spacing: 0.2em;
    color: rgba(255, 255, 255, 0.8);
}

.hb-stop-btn__main {
    font-size: 46rpx;
    font-weight: var(--fw-semibold);
    color: #fff;
    letter-spacing: 6rpx;
}

.hb-stop-btn__sub {
    font-size: var(--fs-20);
    color: rgba(255, 241, 242, 0.9);
}

.hb-locked {
    width: 100%;
    padding: var(--sp-4) var(--sp-2);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
    text-align: center;
}

.hb-perfect-badge {
    padding: 8rpx 24rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.hb-perfect-badge__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.hb-locked__time {
    font-size: 88rpx;
    line-height: 1.05;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.hb-locked__diff-pill {
    padding: 8rpx 26rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.hb-locked__diff {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.hb-locked__desc {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    margin-top: var(--sp-1);
}

@keyframes hb-beat {
    0%,
    100% {
        transform: scale(0.95);
        opacity: 0.72;
    }
    50% {
        transform: scale(1.06);
        opacity: 1;
    }
}
.hb-root .hb-dial.is-blind .hb-dial__ring,.hb-root .hb-dial.is-blind .hb-blind-heart__icon { animation:none; }
.hb-root .hb-dial.is-blind { background:var(--interact-halo); }
.hb-root .hb-stop-btn { min-height:var(--interact-action); }
</style>
