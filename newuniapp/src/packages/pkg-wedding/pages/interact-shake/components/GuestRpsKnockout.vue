<template>
    <view class="rps-root">
        <!-- 顶部战况栏 -->
        <view class="rps-head">
            <view class="rps-head__left">
                <text class="rps-round-tag t-num">第 {{ subRoundNo || 1 }} 局</text>
                <text class="rps-rule-tag">{{ advanceRuleText }}</text>
            </view>
            <view class="rps-survivor-pill">
                <text class="rps-survivor-pill__t t-num">幸存 {{ survivorCount }} 人</text>
            </view>
        </view>

        <!-- 观战加油席（已淘汰或未参战观众） -->
        <view v-if="isSpectatorOrEliminated" class="rps-card rps-card--cheer">
            <text class="rps-eyebrow">{{ myStatus === 'eliminated' ? 'ELIMINATED · CHEER ZONE' : 'SPECTATOR' }}</text>
            <text class="rps-card__title">{{
                myStatus === 'eliminated'
                    ? `止步第 ${myEliminatedAt || subRoundNo} 局 · 观战加油席`
                    : '观战加油席 · 为全场助威'
            }}</text>

            <!-- 揭晓态同步展示本局对决 -->
            <view v-if="subPhase === 'revealing' && hostMove" class="rps-duel-mini">
                <text class="rps-duel-mini__t">新人本局亮出：{{ moveFullText(hostMove) }}</text>
                <text v-if="lastResult?.revived" class="rps-duel-mini__revive">全场复活！</text>
                <text v-else class="rps-duel-mini__sub"
                    >淘汰 {{ lastResult?.eliminated_count || 0 }} 人 · 剩余 {{ survivorCount }} 人晋级</text
                >
            </view>

            <text class="rps-card__desc">点击下方应援口号，实时送上大屏为幸存王者加油！</text>
            <template v-if="subPhase === 'choosing'">
                <text class="cheer-sent-tip">猜猜新人会出什么？</text>
                <view class="cheer-grid">
                    <view v-for="item in GESTURES" :key="item.key" class="cheer-btn" @tap="predict(item.key)">
                        <text class="cheer-btn__t">{{ predictions[subRoundNo] === item.key ? '已选 · ' : '' }}{{ item.label }}</text>
                    </view>
                </view>
            </template>
            <text v-else-if="predictions[subRoundNo] && gameState?.host_move" class="cheer-sent-tip">{{ predictions[subRoundNo] === gameState.host_move ? '猜中了！' : '下局再猜' }}</text>
            <view class="cheer-grid">
                <view
                    v-for="item in CHEER_BUTTONS"
                    :key="item.index"
                    class="cheer-btn press-spring"
                    :class="{ 'is-disabled': cheerCooldown }"
                    @tap="onTapCheer(item.index, item.label)"
                >
                    <text class="cheer-btn__t">{{ item.label }}</text>
                </view>
            </view>
            <text v-if="lastCheerTip" class="cheer-sent-tip">{{ lastCheerTip }}</text>
        </view>

        <!-- 幸存者主舞台 -->
        <view v-else class="rps-card">
            <!-- 揭晓阶段 -->
            <template v-if="subPhase === 'revealing'">
                <text class="rps-eyebrow">第 {{ subRoundNo }} 局 · 揭晓</text>
                <view v-if="lastResult?.revived" class="rps-banner rps-banner--revive">
                    <text class="rps-banner__title">全场复活！</text>
                    <text class="rps-banner__sub">这一局无人胜出，大家再来一局</text>
                </view>
                <view v-else class="rps-banner rps-banner--win">
                    <text class="rps-banner__title">恭喜晋级！</text>
                    <text class="rps-banner__sub">稳住节奏，等待主持人开启下一小局</text>
                </view>

                <view class="vs-board">
                    <view class="vs-side">
                        <text class="vs-side__label">我的出招</text>
                        <text class="vs-side__icon">{{ moveMark(effectiveMyMove) }}</text>
                        <text class="vs-side__name">{{ moveName(effectiveMyMove) || '未出招' }}</text>
                    </view>
                    <text class="vs-mid">VS</text>
                    <view class="vs-side vs-side--host">
                        <text class="vs-side__label">新人出招</text>
                        <text class="vs-side__icon">{{ moveMark(hostMove) }}</text>
                        <text class="vs-side__name">{{ moveName(hostMove) || '—' }}</text>
                    </view>
                </view>

                <text class="rps-card__desc t-num"
                    >本局淘汰 {{ lastResult?.eliminated_count || 0 }} 人 · 场上幸存 {{ survivorCount }} 人</text
                >
            </template>

            <!-- 盲选出招阶段 -->
            <template v-else>
                <text class="rps-eyebrow">BLIND CHOICE</text>
                <text class="rps-card__title">{{
                    effectiveMyMove
                        ? '已锁定出招 · 等待倒计时结束揭晓'
                        : remainSec > 0
                          ? '请快速选择你的出招'
                          : hostMoveLocked
                            ? '即将同步揭晓新人出招'
                            : '盲选截止 · 等待新人亮牌'
                }}</text>

                <view v-if="hostMoveLocked && remainSec > 0" class="rps-host-locked-pill">
                    <text class="rps-host-locked-pill__t">✦ 新人已暗中锁定出招 · 倒计时结束同步开牌</text>
                </view>

                <!-- 倒计时条 -->
                <view class="rps-timer-wrap">
                    <view class="rps-timer-head">
                        <text class="rps-timer-label">{{
                            remainSec > 0
                                ? '盲选倒计时'
                                : hostMoveLocked
                                  ? '倒计时结束 · 同步开牌中'
                                  : '等待新人出招开牌'
                        }}</text>
                        <text v-if="remainSec > 0" class="rps-timer-val t-num">{{ remainSec }}s</text>
                    </view>
                    <view class="rps-progress">
                        <view class="rps-progress__fill" :style="{ width: timerPct + '%' }" />
                    </view>
                </view>

                <!-- 三枚超大触感手势卡 -->
                <view class="gesture-grid">
                    <view
                        v-for="g in GESTURES"
                        :key="g.key"
                        class="gesture-card press-spring"
                        :class="{
                            'is-selected': effectiveMyMove === g.key,
                            'is-dim': Boolean(effectiveMyMove) && effectiveMyMove !== g.key,
                            'is-busy': submittingMove === g.key
                        }"
                        @tap="onChooseMove(g.key)"
                    >
                        <text class="gesture-card__icon">{{ g.icon }}</text>
                        <text class="gesture-card__name">{{ g.label }}</text>
                        <text v-if="effectiveMyMove === g.key" class="gesture-card__lock">已锁定</text>
                    </view>
                </view>

                <text class="rps-card__desc">{{
                    effectiveMyMove
                        ? `已选${moveName(effectiveMyMove)} · ${gameConfig?.rules_version === 12 ? '已锁定' : '开牌前可切换'}`
                        : '超时未出招将视为放弃本局，立即点击手势锁定！'
                }}</text>
            </template>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { interactGuestGameAction } from '@/api/wedding-interact'
import type { RpsMove } from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'

const GESTURES: ReadonlyArray<{ key: RpsMove; icon: string; label: string }> = [
    { key: 'rock', icon: '⬡', label: '石头' },
    { key: 'scissors', icon: '✂︎', label: '剪刀' },
    { key: 'paper', icon: '▤', label: '布' }
]

const CHEER_BUTTONS: ReadonlyArray<{ index: number; label: string }> = [
    { index: 0, label: '加油冲鸭！' },
    { index: 1, label: '这局稳了！' },
    { index: 2, label: '新人手下留情！' },
    { index: 3, label: '666 太强了！' }
]

const props = withDefaults(
    defineProps<{
        roundId: number
        runInstanceId: string
        gameConfig?: Record<string, any> | null
        gameState?: Record<string, any> | null
        serverOffsetMs: number
        ticket: string
    }>(),
    {
        gameConfig: () => ({}),
        gameState: null
    }
)

const emit = defineEmits<{
    (e: 'choice-locked', move: RpsMove): void
}>()

const subRoundNo = computed(() => Number(props.gameState?.sub_round_no || 0))
const subPhase = computed(() => String(props.gameState?.sub_phase || 'choosing'))
const choiceEndMs = computed(() => Number(props.gameState?.choice_end_ms || 0))
const choiceSec = computed(() => Math.max(5, Number(props.gameConfig?.choice_sec || 8)))
const survivorCount = computed(() => Number(props.gameState?.survivor_count || 0))
const myStatus = computed(() => String(props.gameState?.my_status || 'survivor'))
const myEliminatedAt = computed(() => Number(props.gameState?.my_eliminated_at || 0))
const hostMove = computed(() => String(props.gameState?.host_move || ''))
const hostMoveLocked = computed(() => Boolean(props.gameState?.host_move_locked))
const lastResult = computed<Record<string, any> | null>(() =>
    props.gameState?.last_result && typeof props.gameState.last_result === 'object'
        ? props.gameState.last_result
        : null
)
const advanceRuleText = computed(() =>
    String(props.gameConfig?.advance_rule || '') === 'win_only' ? '仅赢晋级' : '赢和平晋级'
)
const isSpectatorOrEliminated = computed(
    () => myStatus.value === 'eliminated' || myStatus.value === 'spectator'
)

const localMovesBySub = ref<Record<number, RpsMove>>({})
const submittingMove = ref('')
const remainMs = ref(0)
const cheerCooldown = ref(false)
const lastCheerTip = ref('')

let timer: ReturnType<typeof setInterval> | null = null
let cheerTimer: ReturnType<typeof setTimeout> | null = null

const effectiveMyMove = computed(() => {
    const serverMove = String(props.gameState?.my_move || '')
    if (serverMove) return serverMove
    return localMovesBySub.value[subRoundNo.value] || ''
})

const remainSec = computed(() => Math.max(0, Math.ceil(remainMs.value / 1000)))
const timerPct = computed(() => {
    if (choiceEndMs.value <= 0) return 0
    const total = choiceSec.value * 1000
    return Math.round(Math.min(1, Math.max(0, remainMs.value / total)) * 100)
})

watch(
    () => [props.roundId, props.runInstanceId],
    () => {
        localMovesBySub.value = {}
        lastCheerTip.value = ''
    }
)

function moveMark(move?: string): string {
    const m = String(move || '').toLowerCase()
    if (m === 'rock') return '⬡'
    if (m === 'scissors') return '✂︎'
    if (m === 'paper') return '▤'
    return '？'
}

function moveName(move?: string): string {
    const m = String(move || '').toLowerCase()
    if (m === 'rock') return '石头'
    if (m === 'scissors') return '剪刀'
    if (m === 'paper') return '布'
    return ''
}

function moveFullText(move?: string): string {
    const name = moveName(move)
    return name ? `${moveMark(move)} ${name}` : '未出招'
}

const predictions = ref<Record<number, string>>({})
async function predict(move: RpsMove) {
    const sub = subRoundNo.value
    if (predictions.value[sub]) return
    try {
        const res = await interactGuestGameAction(props.ticket, { game_type: 'rps_knockout', action: 'rps_predict',
            round_id: props.roundId, run_instance_id: props.runInstanceId, sub_round_no: sub, move })
        if (res.accepted) predictions.value[sub] = res.move
        else toast.info('本局预测已截止')
    } catch { toast.info('暂未确认，请重试') }
}
async function onChooseMove(move: RpsMove) {
    if (submittingMove.value || subPhase.value !== 'choosing') return
    if (props.gameConfig?.rules_version === 12 && effectiveMyMove.value) return
    submittingMove.value = move
    try {
        if (typeof uni?.vibrateShort === 'function') {
            uni.vibrateShort({ type: 'medium' } as any)
        }
    } catch {
        // ignore
    }
    try {
        const res = await interactGuestGameAction(
            props.ticket,
            {
                game_type: 'rps_knockout',
                action: 'rps_choice',
                sub_round_no: subRoundNo.value,
                round_id: props.roundId,
                run_instance_id: props.runInstanceId,
                move
            },
            { timeout: 2500 }
        )
        if (res?.accepted) {
            const subNo = Number(res.sub_round_no || subRoundNo.value || 1)
            localMovesBySub.value = { ...localMovesBySub.value, [subNo]: res.move || move }
            emit('choice-locked', move)
        } else {
            const code = String(res?.code || '')
            if (code === 'ALREADY_ELIMINATED') {
                toast.info('本轮你已进入观战席')
            } else if (code === 'NOT_CHOOSING') {
                toast.info('本局已锁定出招，等待开牌')
            } else {
                toast.info('出招未生效，请稍候')
            }
        }
    } catch {
        toast.error('网络抖动，请重新点击出招')
    } finally {
        submittingMove.value = ''
    }
}

async function onTapCheer(phraseIndex: number, label: string) {
    if (cheerCooldown.value || !props.ticket) return
    cheerCooldown.value = true
    lastCheerTip.value = `已送上应援：「${label}」`
    try {
        if (typeof uni?.vibrateShort === 'function') {
            uni.vibrateShort({ type: 'light' } as any)
        }
    } catch {
        // ignore
    }
    if (cheerTimer) clearTimeout(cheerTimer)
    cheerTimer = setTimeout(() => {
        cheerCooldown.value = false
    }, 1000)

    try {
        await interactGuestGameAction(
            props.ticket,
            {
                game_type: 'rps_knockout',
                action: 'rps_cheer',
                round_id: props.roundId,
                run_instance_id: props.runInstanceId,
                phrase_index: phraseIndex
            },
            { timeout: 2000 }
        )
    } catch {
        // 静默忽略
    }
}

function updateClock() {
    if (choiceEndMs.value <= 0) {
        remainMs.value = 0
        return
    }
    const nowSrv = Date.now() + Number(props.serverOffsetMs || 0)
    remainMs.value = Math.max(0, choiceEndMs.value - nowSrv)
}

onMounted(() => {
    updateClock()
    timer = setInterval(updateClock, 100)
})

onUnmounted(() => {
    if (timer) {
        clearInterval(timer)
        timer = null
    }
    if (cheerTimer) {
        clearTimeout(cheerTimer)
        cheerTimer = null
    }
})
</script>

<style lang="scss" scoped>
.rps-root {
    position: relative;
    z-index: 2;
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.rps-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.rps-head__left {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.rps-round-tag {
    padding: 6rpx 20rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.rps-rule-tag {
    padding: 6rpx 16rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.rps-survivor-pill {
    padding: 6rpx 20rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rps-survivor-pill__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-card {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-3);
    text-align: center;
}

.rps-eyebrow {
    font-size: var(--fs-20);
    letter-spacing: 0.16em;
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.rps-card__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.rps-host-locked-pill {
    padding: 10rpx 22rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    align-self: center;
}

.rps-host-locked-pill__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-card__desc {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    line-height: 1.5;
}

.rps-timer-wrap {
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: 10rpx;
}

.rps-timer-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.rps-timer-label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.rps-timer-val {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-progress {
    width: 100%;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    overflow: hidden;
}

.rps-progress__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: linear-gradient(90deg, #a855f7 0%, #f59e0b 100%);
    transition: width 0.1s linear;
}

.gesture-grid {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--sp-2);
}

.gesture-card {
    min-height: 224rpx;
    padding: var(--sp-3) var(--sp-2);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface-2);
    border: 2rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 10rpx;
    box-sizing: border-box;
    transition: transform 0.15s ease, border-color 0.15s ease, opacity 0.15s ease;
}

.gesture-card.is-selected {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-soft);
    box-shadow: 0 10rpx 28rpx rgba(212, 162, 76, 0.35);
    transform: translateY(-6rpx);
}

.gesture-card.is-dim {
    opacity: 0.56;
}

.gesture-card__icon {
    font-size: 72rpx;
    line-height: 1;
}

.gesture-card__name {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.gesture-card.is-selected .gesture-card__name {
    color: var(--c-stage-gold-soft);
}

.gesture-card__lock {
    padding: 2rpx 14rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    font-size: 18rpx;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.rps-banner {
    width: 100%;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    display: flex;
    flex-direction: column;
    gap: 6rpx;
    box-sizing: border-box;
}

.rps-banner--win {
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}

.rps-banner--revive {
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rps-banner__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.rps-banner__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.vs-board {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.vs-side {
    flex: 1;
    padding: var(--sp-3) var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8rpx;
}

.vs-side--host {
    border-color: var(--c-stage-gold-border);
    background: var(--c-stage-gold-bg);
}

.vs-side__label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.vs-side__icon {
    font-size: 64rpx;
    line-height: 1;
}

.vs-side__name {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.vs-mid {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-duel-mini {
    width: 100%;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: 4rpx;
    box-sizing: border-box;
}

.rps-duel-mini__t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-duel-mini__revive {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
}

.rps-duel-mini__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.cheer-grid {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--sp-2);
}

.cheer-btn {
    min-height: 84rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: center;
}

.cheer-btn.is-disabled {
    opacity: 0.5;
}

.cheer-btn__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.cheer-sent-tip {
    font-size: var(--fs-22);
    color: var(--c-stage-success);
}
</style>
