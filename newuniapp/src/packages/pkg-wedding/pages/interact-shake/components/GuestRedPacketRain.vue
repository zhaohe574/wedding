<template>
    <view class="rain-root" :class="{ 'is-candy': isCandyTheme, 'is-bomb-flash': bombFlash }">
        <!-- 顶部实时记分与倒计时 HUD -->
        <view class="rain-hud">
            <view class="rain-hud__score">
                <text class="rain-hud__label">{{ isCandyTheme ? '喜糖福气' : '红包福气' }}</text>
                <text class="rain-hud__val t-num">{{ score }}</text>
            </view>
            <view class="rain-hud__timer" :class="{ 'is-urgent': remainingSec > 0 && remainingSec <= 5 }">
                <text class="rain-hud__timer-label">{{ remainingSec > 0 && remainingSec <= 8 ? '黄金雨' : '剩余' }}</text>
                <text class="rain-hud__timer-val t-num">{{ remainingSec }}s</text>
            </view>
        </view>

        <!-- 进度条与连击提示 -->
        <view class="rain-bar-wrap">
            <view class="rain-progress">
                <view class="rain-progress__fill" :style="{ width: progressPct + '%' }" />
            </view>
            <view class="rain-combo-row">
                <view v-if="combo >= comboThreshold" class="combo-pill combo-pill--double">
                    <text class="combo-pill__text t-num">COMBO x{{ combo }} · 双倍福气!</text>
                </view>
                <view v-else-if="combo >= 2" class="combo-pill">
                    <text class="combo-pill__text t-num"
                        >连击 {{ combo }}/{{ comboThreshold }}（满{{ comboThreshold }}双倍）</text
                    >
                </view>
                <text v-else class="rain-tip">{{
                    enableBomb ? (sequence ? '避开酸柠檬，保持连击' : '避开酸柠檬（－3）') : '点中好礼，连击双倍'
                }}</text>
            </view>
        </view>

        <!-- 下落对象池竞技舞台（GPU translate3d 合成层动画，零卡顿） -->
        <view class="rain-arena">
            <view
                v-for="slot in pool"
                :key="slot.active ? slot.gen : `idle_${slot.idx}`"
                v-show="slot.active"
                class="rain-drop"
                :class="[`rain-drop--${slot.kind}`, { 'is-candy': isCandyTheme }]"
                :style="slotStyle(slot)"
                @touchstart.stop="onTapDrop(slot)"
            >
                <view class="rain-drop__body">
                    <text class="rain-drop__icon">{{ dropIcon(slot.kind) }}</text>
                    <text class="rain-drop__tag">{{ dropLabel(slot.kind) }}</text>
                </view>
            </view>

            <!-- 飘字反馈池 -->
            <view
                v-for="fx in floaters"
                :key="fx.id"
                class="rain-floater"
                :class="`rain-floater--${fx.tone}`"
                :style="{ left: fx.leftPct + '%', top: fx.topPct + '%' }"
            >
                <text class="rain-floater__text t-num">{{ fx.text }}</text>
            </view>

            <!-- 底部轻引导 -->
            <view class="rain-arena__floor">
                <text class="rain-arena__stat t-num">命中 {{ hitCount }}</text>
                <text v-if="jackpotCount > 0" class="rain-arena__stat rain-arena__stat--gold t-num"
                    >金喜蛋 {{ jackpotCount }}</text
                >
                <text v-if="maxCombo >= 2" class="rain-arena__stat t-num">最高连击 {{ maxCombo }}</text>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { interactGuestGameAction } from '@/api/wedding-interact'

export interface RainScoreSnapshot {
    hits?: { id: number; elapsed_ms: number }[]
    combo?: number
    score: number
    hit_count: number
    jackpot_count: number
    bomb_count: number
    max_combo: number
}

type DropKind = 'normal' | 'gold' | 'super' | 'bomb'

interface DropSlot {
    dropId?: number
    delay?: number
    idx: number
    gen: number
    active: boolean
    kind: DropKind
    leftPct: number
    durationMs: number
    sizeRpx: number
    rotDeg: number
    spawnedAt: number
}

interface ScoreFloater {
    id: number
    text: string
    leftPct: number
    topPct: number
    tone: 'normal' | 'gold' | 'super' | 'bomb'
}

const POOL_SIZE = 14
const LANES = [6, 23, 41, 59, 76] as const

const props = withDefaults(
    defineProps<{
        roundId: number
        runInstanceId: string
        remainingSec: number
        progress: number
        gameConfig?: Record<string, any> | null
        initialSnapshot?: RainScoreSnapshot
        roundStartMs: number
        serverOffsetMs: number
        initialScore?: number
        ticket: string
        wsConnected: boolean
        sendGameAction: (msg: {
            req_id?: string
            game_type: string
            action: string
            round_id: number
            run_instance_id?: string
            payload?: Record<string, unknown>
        }) => boolean
    }>(),
    {
        gameConfig: () => ({}),
        initialScore: 0
    }
)

const emit = defineEmits<{
    (e: 'score-change', snapshot: RainScoreSnapshot): void
}>()

const sequence = computed(() => String(props.gameConfig?.drops || ''))
const hits = [...(props.initialSnapshot?.hits || [])]
let nextDrop = 0
let nextAt = 0
const elapsed = () => Math.max(0, Math.floor(Date.now() + props.serverOffsetMs - props.roundStartMs))
function spawnSequence() {
    const now = Date.now()
    const t = elapsed()
    recycleExpiredSlots(now)
    if (now - lastHitAt > 2400) combo.value = 0
    const duration = Number(props.gameConfig?.duration_ms)
    while (nextDrop < sequence.value.length && t >= nextAt) {
        const id = nextDrop++
        const at = nextAt
        nextAt += at >= duration - 8000 ? 220 : at < 4000 ? 440 : 320
        if (t - at >= 2500 || hits.some(h => h.id === id)) continue
        const slot = pool.value.find(s => !s.active)
        if (!slot) continue
        const kind = ({ b: 'bomb', s: 'super', g: 'gold', n: 'normal' } as Record<string, DropKind>)[sequence.value[id]]
        Object.assign(slot, { dropId: id, gen: ++genSeq, active: true, kind, leftPct: LANES[id * 3 % 5],
            rotDeg: id % 2 ? 8 : -8, spawnedAt: now - (t - at), delay: at - t, durationMs: 2500, sizeRpx: 112 })
    }
}
const isCandyTheme = computed(() => String(props.gameConfig?.rain_theme || '') === 'wedding_candy')
const enableBomb = computed(() => Boolean(props.gameConfig?.enable_bomb ?? true))
const comboThreshold = computed(() => {
    const n = Number(props.gameConfig?.combo_threshold || 8)
    return Number.isFinite(n) && n >= 3 ? Math.min(30, Math.floor(n)) : 8
})
const progressPct = computed(() => Math.round(Math.min(1, Math.max(0, Number(props.progress || 0))) * 100))

const score = ref(Math.max(0, Number(props.initialScore || 0)))
const hitCount = ref(0)
const jackpotCount = ref(0)
const bombCount = ref(0)
const combo = ref(0)
const maxCombo = ref(0)
const bombFlash = ref(false)

const pool = ref<DropSlot[]>(
    Array.from({ length: POOL_SIZE }, (_, idx) => ({
        idx,
        gen: idx,
        active: false,
        kind: 'normal' as DropKind,
        leftPct: LANES[idx % LANES.length],
        durationMs: 3200,
        sizeRpx: 118,
        rotDeg: 0,
        spawnedAt: 0
    }))
)

const floaters = ref<ScoreFloater[]>([])

let genSeq = POOL_SIZE
let floaterSeq = 0
let lastLaneIdx = -1
let lastHitAt = 0
let dirty = false
let pendingJackpot = false
let pendingJackpotBonus = 0
let lastHttpFallbackAt = 0
let spawnTimer: ReturnType<typeof setInterval> | null = null
let reportTimer: ReturnType<typeof setInterval> | null = null
let bombFlashTimer: ReturnType<typeof setTimeout> | null = null
const floaterTimers = new Set<ReturnType<typeof setTimeout>>()

watch(
    () => props.initialScore,
    (next) => {
        const val = Math.max(0, Number(next || 0))
        if (val > score.value && hitCount.value === 0 && bombCount.value === 0) {
            score.value = val
        }
    }
)

function pickDropKind(): DropKind {
    const r = Math.random()
    if (enableBomb.value && r < 0.11) return 'bomb'
    if (r < (enableBomb.value ? 0.19 : 0.09)) return 'super'
    if (r < (enableBomb.value ? 0.42 : 0.34)) return 'gold'
    return 'normal'
}

function dropIcon(kind: DropKind): string {
    if (kind === 'bomb') return '酸'
    if (kind === 'super') return '囍'
    return isCandyTheme.value ? '糖' : '福'
}

function dropLabel(kind: DropKind): string {
    if (kind === 'bomb') return sequence.value ? '断连' : '-3'
    if (kind === 'super') return '+10'
    if (kind === 'gold') return '+5'
    return '+1'
}

function slotStyle(slot: DropSlot): Record<string, string> {
    return {
        left: `${slot.leftPct}%`,
        width: `${slot.sizeRpx}rpx`,
        height: `${slot.sizeRpx}rpx`,
        animationDelay: (slot.delay || 0) + 'ms',
        animationDuration: `${slot.durationMs}ms`,
        '--drop-rot': `${slot.rotDeg}deg`
    } as Record<string, string>
}

function recycleExpiredSlots(now: number) {
    let changed = false
    for (const slot of pool.value) {
        if (slot.active && now - slot.spawnedAt >= slot.durationMs + 120) {
            slot.active = false
            changed = true
        }
    }
    return changed
}

function spawnOne(now: number) {
    const idleSlot = pool.value.find((s) => !s.active)
    if (!idleSlot) return
    let laneIdx = Math.floor(Math.random() * LANES.length)
    if (laneIdx === lastLaneIdx) {
        laneIdx = (laneIdx + 1 + Math.floor(Math.random() * (LANES.length - 1))) % LANES.length
    }
    lastLaneIdx = laneIdx
    const jitter = Math.round((Math.random() * 6 - 3) * 10) / 10
    const kind = pickDropKind()
    const durationMs =
        kind === 'super'
            ? 2350 + Math.floor(Math.random() * 400)
            : kind === 'gold'
              ? 2650 + Math.floor(Math.random() * 550)
              : kind === 'bomb'
                ? 2800 + Math.floor(Math.random() * 600)
                : 3000 + Math.floor(Math.random() * 750)
    const sizeRpx = kind === 'super' ? 136 : kind === 'gold' ? 126 : kind === 'bomb' ? 112 : 118

    idleSlot.gen = ++genSeq
    idleSlot.active = true
    idleSlot.kind = kind
    idleSlot.leftPct = Math.max(3, Math.min(81, LANES[laneIdx] + jitter))
    idleSlot.durationMs = durationMs
    idleSlot.sizeRpx = sizeRpx
    idleSlot.rotDeg = Math.round(Math.random() * 24 - 12)
    idleSlot.spawnedAt = now
}

function spawnFloater(text: string, leftPct: number, topPct: number, tone: ScoreFloater['tone']) {
    const id = ++floaterSeq
    floaters.value = [
        ...floaters.value.slice(-7),
        {
            id,
            text,
            leftPct: Math.max(12, Math.min(84, leftPct + 6)),
            topPct: Math.max(12, Math.min(78, topPct)),
            tone
        }
    ]
    const t = setTimeout(() => {
        floaterTimers.delete(t)
        floaters.value = floaters.value.filter((f) => f.id !== id)
    }, 650)
    floaterTimers.add(t)
}

function getSnapshot(): RainScoreSnapshot {
    return {
        hits: [...hits],
        combo: combo.value,
        score: score.value,
        hit_count: hitCount.value,
        jackpot_count: jackpotCount.value,
        bomb_count: bombCount.value,
        max_combo: maxCombo.value
    }
}

function onTapDrop(slot: DropSlot) {
    if (!slot.active) return
    const now = Date.now()
    const elapsedRatio = Math.min(0.85, Math.max(0.08, (now - slot.spawnedAt) / Math.max(1, slot.durationMs)))
    const approxTopPct = Math.round(elapsedRatio * 82)
    const kind = slot.kind
    const leftPct = slot.leftPct
    slot.active = false
    if (sequence.value && slot.dropId != null) hits.push({ id: slot.dropId, elapsed_ms: elapsed() })

    if (lastHitAt > 0 && now - lastHitAt > 2400) {
        combo.value = 0
    }
    lastHitAt = now

    if (kind === 'bomb') {
        combo.value = 0
        bombCount.value += 1
        if (!sequence.value) score.value = Math.max(0, score.value - 3)
        bombFlash.value = true
        if (bombFlashTimer) clearTimeout(bombFlashTimer)
        bombFlashTimer = setTimeout(() => {
            bombFlash.value = false
        }, 220)
        spawnFloater(sequence.value ? '连击中断' : '-3 酸柠檬', leftPct, approxTopPct, 'bomb')
        try {
            if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'medium' } as any)
        } catch {
            // ignore
        }
    } else {
        hitCount.value += 1
        combo.value += 1
        if (combo.value > maxCombo.value) maxCombo.value = combo.value
        const base = kind === 'super' ? 10 : kind === 'gold' ? 5 : 1
        const isDouble = combo.value >= comboThreshold.value
        const gained = isDouble ? base * 2 : base
        score.value += gained

        if (kind === 'super') {
            jackpotCount.value += 1
            pendingJackpot = true
            pendingJackpotBonus = gained
            spawnFloater(`+${gained} 金喜蛋!`, leftPct, approxTopPct, 'super')
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'heavy' } as any)
            } catch {
                // ignore
            }
        } else if (kind === 'gold') {
            spawnFloater(isDouble ? `+${gained} 2x!` : `+${gained}`, leftPct, approxTopPct, 'gold')
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'light' } as any)
            } catch {
                // ignore
            }
        } else {
            spawnFloater(isDouble ? `+${gained} 2x` : `+${gained}`, leftPct, approxTopPct, 'normal')
        }
    }

    dirty = true
    emit('score-change', getSnapshot())
}

function flushReport() {
    if (!dirty) return
    if (!props.roundId || !props.runInstanceId) return

    const snap = getSnapshot()
    const payload = {
        round_id: props.roundId,
        run_instance_id: props.runInstanceId,
        hits: snap.hits || [],
        score: snap.score,
        is_final: false,
        hit_count: snap.hit_count,
        jackpot_count: snap.jackpot_count,
        bomb_count: snap.bomb_count,
        max_combo: snap.max_combo,
        just_hit_jackpot: pendingJackpot,
        bonus: pendingJackpot ? pendingJackpotBonus : 0
    }

    if (props.wsConnected) {
        const sent = props.sendGameAction({
            game_type: 'red_packet_rain',
            action: 'rain_report',
            round_id: props.roundId,
            run_instance_id: props.runInstanceId,
            payload
        })
        if (sent) {
            dirty = false
            pendingJackpot = false
            pendingJackpotBonus = 0
            return
        }
    }

    // WS 断链时自动降级 HTTP 节流兜底上报
    const now = Date.now()
    if (props.ticket && now - lastHttpFallbackAt >= 900) {
        lastHttpFallbackAt = now
        dirty = false
        const hadJackpot = pendingJackpot
        const bonus = pendingJackpotBonus
        pendingJackpot = false
        pendingJackpotBonus = 0
        void interactGuestGameAction(
            props.ticket,
            {
                game_type: 'red_packet_rain',
                action: 'rain_report',
                round_id: props.roundId,
                run_instance_id: props.runInstanceId,
                hits: snap.hits || [],
                score: snap.score,
                is_final: 0,
                hit_count: snap.hit_count,
                jackpot_count: snap.jackpot_count,
                bomb_count: snap.bomb_count,
                max_combo: snap.max_combo,
                just_hit_jackpot: hadJackpot ? 1 : 0,
                bonus: hadJackpot ? bonus : 0
            },
            { timeout: 1500 }
        ).catch(() => {
            dirty = true
        })
    }
}

onMounted(() => {
    if (sequence.value) {
        const latest = hits[hits.length - 1]
        if (latest && elapsed() - latest.elapsed_ms <= 2400) {
            lastHitAt = Date.now() - (elapsed() - latest.elapsed_ms)
            combo.value = props.initialSnapshot?.combo || 0
        }
        hitCount.value = props.initialSnapshot?.hit_count || 0
        maxCombo.value = props.initialSnapshot?.max_combo || 0
        jackpotCount.value = props.initialSnapshot?.jackpot_count || 0
        bombCount.value = props.initialSnapshot?.bomb_count || 0
        spawnSequence()
        spawnTimer = setInterval(spawnSequence, 65)
        reportTimer = setInterval(flushReport, 400)
        return
    }
    const startNow = Date.now()
    // 开局预发 3 枚错落掉落物，消除冷场空白
    spawnOne(startNow)
    setTimeout(() => spawnOne(Date.now()), 120)
    setTimeout(() => spawnOne(Date.now()), 260)

    spawnTimer = setInterval(() => {
        const now = Date.now()
        recycleExpiredSlots(now)
        if (lastHitAt > 0 && now - lastHitAt > 2400 && combo.value > 0) {
            combo.value = 0
        }
        spawnOne(now)
        // 最后 8 秒冲刺期双倍密度爽感
        if (props.remainingSec > 0 && props.remainingSec <= 8 && Math.random() < 0.55) {
            spawnOne(now)
        }
    }, 280)

    reportTimer = setInterval(() => {
        flushReport()
    }, 300)
})

onUnmounted(() => {
    if (spawnTimer) {
        clearInterval(spawnTimer)
        spawnTimer = null
    }
    if (reportTimer) {
        clearInterval(reportTimer)
        reportTimer = null
    }
    if (bombFlashTimer) {
        clearTimeout(bombFlashTimer)
        bombFlashTimer = null
    }
    floaterTimers.forEach((t) => clearTimeout(t))
    floaterTimers.clear()
})

defineExpose({
    getSnapshot
})
</script>

<style lang="scss" scoped>
.rain-root {
    position: relative;
    z-index: 2;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    min-height: 76vh;
    transition: box-shadow 0.16s ease;
}

.rain-root.is-bomb-flash {
    box-shadow: inset 0 0 0 6rpx rgba(239, 68, 68, 0.72);
    border-radius: var(--r-lg);
}

.rain-hud {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: 16rpx 24rpx;
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rain-hud__score {
    display: flex;
    align-items: baseline;
    gap: 12rpx;
}

.rain-hud__label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.rain-hud__val {
    font-size: 56rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rain-hud__timer {
    display: inline-flex;
    align-items: baseline;
    gap: 8rpx;
    padding: 10rpx 22rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rain-hud__timer.is-urgent {
    background: rgba(225, 29, 72, 0.28);
    border-color: rgba(251, 113, 133, 0.75);
}

.rain-hud__timer-label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.rain-hud__timer-val {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.rain-bar-wrap {
    display: flex;
    flex-direction: column;
    gap: 10rpx;
}

.rain-progress {
    width: 100%;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    overflow: hidden;
}

.rain-progress__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    transition: width 0.25s linear;
}

.rain-combo-row {
    min-height: 44rpx;
    display: flex;
    align-items: center;
    justify-content: center;
}

.combo-pill {
    padding: 6rpx 22rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.combo-pill--double {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
    animation: combo-pulse 0.6s ease-in-out infinite alternate;
}

.combo-pill__text {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.combo-pill--double .combo-pill__text {
    color: var(--c-stage-on-gold);
}

.rain-tip {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.rain-arena {
    position: relative;
    flex: 1;
    min-height: 62vh;
    border-radius: var(--r-lg);
    background: linear-gradient(180deg, rgba(16, 12, 18, 0.36) 0%, rgba(16, 12, 18, 0.16) 100%);
    border: 1rpx solid var(--c-stage-line);
    overflow: hidden;
}

.rain-drop {
    position: absolute;
    top: -150rpx;
    z-index: 3;
    display: flex;
    align-items: center;
    justify-content: center;
    will-change: transform;
    animation-name: rain-fall;
    animation-timing-function: linear;
    animation-fill-mode: forwards;
}

.rain-drop__body {
    width: 100%;
    height: 100%;
    border-radius: 26rpx;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2rpx;
    box-shadow: 0 10rpx 24rpx rgba(0, 0, 0, 0.28);
}

.rain-drop--normal .rain-drop__body {
    background: linear-gradient(160deg, #e11d48 0%, #9f1239 100%);
    border: 2rpx solid rgba(253, 224, 71, 0.65);
}

.rain-drop--normal.is-candy .rain-drop__body {
    background: linear-gradient(160deg, #f472b6 0%, #db2777 100%);
    border: 2rpx solid rgba(255, 241, 242, 0.78);
    border-radius: var(--r-pill);
}

.rain-drop--gold .rain-drop__body {
    background: linear-gradient(155deg, #fde68a 0%, #d97706 100%);
    border: 3rpx solid #fffbeb;
    box-shadow: 0 0 26rpx rgba(245, 158, 11, 0.55);
}

.rain-drop--super .rain-drop__body {
    background: radial-gradient(circle at 30% 25%, #fffbeb 0%, #fbbf24 45%, #b45309 100%);
    border: 4rpx solid #fef08a;
    border-radius: var(--r-pill);
    box-shadow: 0 0 36rpx rgba(251, 191, 36, 0.8);
}

.rain-drop--bomb .rain-drop__body {
    background: linear-gradient(160deg, #4d7c0f 0%, #365314 100%);
    border: 2rpx solid rgba(190, 242, 100, 0.7);
    border-radius: var(--r-pill);
}

.rain-drop__icon {
    font-size: 46rpx;
    line-height: 1;
}

.rain-drop--super .rain-drop__icon {
    font-size: 54rpx;
}

.rain-drop__tag {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: #fff;
}

.rain-drop--gold .rain-drop__tag,
.rain-drop--super .rain-drop__tag {
    color: #451a03;
}

.rain-floater {
    position: absolute;
    z-index: 6;
    pointer-events: none;
    animation: rain-pop-up 0.62s ease-out forwards;
}

.rain-floater__text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    white-space: nowrap;
    text-shadow: 0 4rpx 12rpx rgba(0, 0, 0, 0.6);
}

.rain-floater--normal .rain-floater__text {
    color: #fff;
}

.rain-floater--gold .rain-floater__text {
    color: #fde047;
    font-size: var(--fs-xl);
}

.rain-floater--super .rain-floater__text {
    color: #fef08a;
    font-size: 40rpx;
}

.rain-floater--bomb .rain-floater__text {
    color: #fca5a5;
}

.rain-arena__floor {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 16rpx;
    z-index: 4;
    pointer-events: none;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
}

.rain-arena__stat {
    padding: 4rpx 16rpx;
    border-radius: var(--r-pill);
    background: rgba(16, 12, 18, 0.55);
    border: 1rpx solid var(--c-stage-line);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.rain-arena__stat--gold {
    color: var(--c-stage-gold-soft);
    border-color: var(--c-stage-gold-border);
}

@keyframes rain-fall {
    0% {
        transform: translate3d(0, 0, 0) rotate(var(--drop-rot, 0deg));
    }
    100% {
        transform: translate3d(0, 1180rpx, 0) rotate(var(--drop-rot, 0deg));
    }
}

@keyframes rain-pop-up {
    0% {
        opacity: 0;
        transform: translate3d(-50%, 8rpx, 0) scale(0.8);
    }
    25% {
        opacity: 1;
        transform: translate3d(-50%, -22rpx, 0) scale(1.1);
    }
    100% {
        opacity: 0;
        transform: translate3d(-50%, -88rpx, 0) scale(1);
    }
}

@keyframes combo-pulse {
    from {
        transform: scale(0.98);
    }
    to {
        transform: scale(1.04);
    }
}
.rain-drop .rain-drop__icon { font:700 42rpx var(--interact-serif); }
.rain-drop--super .rain-drop__body { border-radius:52% 52% 46% 46%; background:var(--c-stage-gold-grad); color:var(--c-stage-on-gold); }
.rain-drop--bomb .rain-drop__body { background:var(--interact-emerald); color:var(--c-stage-on-gold); border-radius:50% 20%; }
</style>
