<template>
    <view
        class="rain-root"
        :class="{
            'is-candy': isCandyTheme,
            'is-rush': isGoldenRush,
            'is-bomb-flash': bombFlash
        }"
    >
        <!-- 顶部实时记分与倒计时 HUD -->
        <view class="rain-hud">
            <view class="rain-hud__score">
                <text class="rain-hud__label">{{ isCandyTheme ? '喜糖福气' : '红包福气' }}</text>
                <text class="rain-hud__val t-num" :class="{ 'is-bump': scoreBump }">{{ score }}</text>
            </view>
            <view class="rain-hud__timer" :class="{ 'is-urgent': isGoldenRush }">
                <text class="rain-hud__timer-label">{{ isGoldenRush ? '✦ 黄金雨' : '剩余' }}</text>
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
                    enableBomb
                        ? sequence
                            ? '连点好礼攒连击，避开酸柠檬'
                            : '点中好礼，避开酸柠檬（-3）'
                        : '连点好礼攒连击，满额双倍福气'
                }}</text>
            </view>
        </view>

        <!-- 60fps 同坐标系 Canvas 2D 竞技舞台（零偏移精准触控 + 粒子爆裂 + 支持双指多点） -->
        <view
            id="rainArenaBox"
            class="rain-arena"
            :class="{ 'is-rush': isGoldenRush }"
        >
            <canvas
                v-if="!useDomFallback"
                id="rainStageCanvas"
                canvas-id="rainStageCanvas"
                type="2d"
                class="rain-canvas"
                :disable-scroll="true"
                @touchstart.stop.prevent="onCanvasTouchStart"
                @mousedown.stop="onCanvasMouseDown"
            />

            <!-- 降级模式：JS 实时同步坐标 + 舞台级统一数学命中（绝不使用 CSS keyframes 导致点击错位） -->
            <view
                v-else
                class="rain-fallback-layer"
                @touchstart.stop.prevent="onFallbackTouchStart"
                @mousedown.stop="onFallbackMouseDown"
            >
                <view
                    v-for="drop in fallbackRenderDrops"
                    :key="drop.uid"
                    class="rain-fb-drop"
                    :class="`rain-fb-drop--${drop.kind}`"
                    :style="{
                        width: drop.sizePx + 'px',
                        height: drop.sizePx + 'px',
                        transform: `translate3d(${drop.x - drop.sizePx / 2}px, ${drop.y - drop.sizePx / 2}px, 0) rotate(${drop.rot}rad)`
                    }"
                >
                    <image class="rain-fb-drop__img" :src="spriteSrc(drop.kind)" mode="aspectFit" />
                    <text class="rain-fb-drop__tag" :class="`is-${drop.kind}`">{{ dropBadgeText(drop.kind) }}</text>
                </view>
                <view
                    v-for="fx in fallbackFloaters"
                    :key="fx.id"
                    class="rain-floater"
                    :class="`rain-floater--${fx.tone}`"
                    :style="{ left: fx.x + 'px', top: fx.y + 'px' }"
                >
                    <text class="rain-floater__text t-num">{{ fx.text }}</text>
                </view>
            </view>

            <!-- 底部实时战绩条 -->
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
import { computed, getCurrentInstance, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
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

interface ActiveDrop {
    uid: number
    dropId?: number
    kind: DropKind
    baseX: number
    swayAmp: number
    swayPhase: number
    sizePx: number
    baseRot: number
    spawnedAt: number
    spawnElapsedMs: number
    durationMs: number
    x: number
    y: number
    rot: number
    active: boolean
}

interface BurstParticle {
    x: number
    y: number
    vx: number
    vy: number
    radius: number
    color: string
    alpha: number
    life: number
    maxLife: number
    shape: 'circle' | 'spark'
}

interface ShockRing {
    x: number
    y: number
    radius: number
    maxRadius: number
    color: string
    life: number
    maxLife: number
}

interface CanvasFloater {
    id: number
    x: number
    y: number
    text: string
    tone: DropKind
    life: number
    maxLife: number
}

interface BgStreak {
    xRatio: number
    yRatio: number
    len: number
    speed: number
    alpha: number
}

const SPRITE_PATHS: Record<DropKind | 'candy', string> = {
    normal: '/static/images/rain/red-packet.png',
    candy: '/static/images/rain/wedding-candy.png',
    gold: '/static/images/rain/gold-ingot.png',
    super: '/static/images/rain/super-egg.png',
    bomb: '/static/images/rain/sour-lemon.png'
}

const LANE_RATIOS = [0.13, 0.31, 0.5, 0.69, 0.87] as const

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

const instance = getCurrentInstance()

const sequence = computed(() => String(props.gameConfig?.drops || ''))
const isCandyTheme = computed(() => String(props.gameConfig?.rain_theme || '') === 'wedding_candy')
const enableBomb = computed(() => Boolean(props.gameConfig?.enable_bomb ?? true))
const comboThreshold = computed(() => {
    const n = Number(props.gameConfig?.combo_threshold || 8)
    return Number.isFinite(n) && n >= 3 ? Math.min(30, Math.floor(n)) : 8
})
const progressPct = computed(() => Math.round(Math.min(1, Math.max(0, Number(props.progress || 0))) * 100))
const isGoldenRush = computed(() => props.remainingSec > 0 && props.remainingSec <= 8)

const score = ref(Math.max(0, Number(props.initialScore || 0)))
const hitCount = ref(0)
const jackpotCount = ref(0)
const bombCount = ref(0)
const combo = ref(0)
const maxCombo = ref(0)
const bombFlash = ref(false)
const scoreBump = ref(false)
const useDomFallback = ref(false)

const fallbackRenderDrops = ref<ActiveDrop[]>([])
const fallbackFloaters = ref<Array<{ id: number; x: number; y: number; text: string; tone: DropKind }>>([])

// 竞技引擎状态（非响应式以保障 60fps 零 Vue diff 开销）
const hits: { id: number; elapsed_ms: number }[] = [...(props.initialSnapshot?.hits || [])]
const hitDropIds = new Set<number>(hits.map((h) => h.id))
let lastRecordedElapsedMs = hits.length > 0 ? hits[hits.length - 1].elapsed_ms : -1
let nextDrop = 0
let nextAt = 0

let uidSeq = 0
let floaterSeq = 0
let lastLaneIdx = -1
let lastHitAt = 0
let dirty = false
let pendingJackpot = false
let pendingJackpotBonus = 0
let lastHttpFallbackAt = 0
let lastTouchMs = 0

const drops: ActiveDrop[] = []
const particles: BurstParticle[] = []
const rings: ShockRing[] = []
const floaters: CanvasFloater[] = []

const bgStreaks: BgStreak[] = Array.from({ length: 16 }, (_, i) => ({
    xRatio: ((i * 37 + 11) % 96 + 2) / 100,
    yRatio: ((i * 53 + 7) % 100) / 100,
    len: 26 + (i % 4) * 14,
    speed: 0.24 + (i % 5) * 0.08,
    alpha: 0.14 + (i % 3) * 0.07
}))

// Canvas 2D 运行时句柄
let canvasNode: any = null
let ctx: any = null
let arenaW = 340
let arenaH = 480
let arenaRect = { left: 0, top: 0, width: 340, height: 480 }
let dpr = 2
let destroyed = false
let rafHandle: number | null = null
let lastFrameMs = 0
let legacySpawnAccumMs = 0

const loadedSprites: Partial<Record<DropKind | 'candy', any>> = {}

let reportTimer: ReturnType<typeof setInterval> | null = null
let bombFlashTimer: ReturnType<typeof setTimeout> | null = null
let scoreBumpTimer: ReturnType<typeof setTimeout> | null = null
let initRetryTimer: ReturnType<typeof setTimeout> | null = null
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

function spriteSrc(kind: DropKind): string {
    if (kind === 'normal' && isCandyTheme.value) return SPRITE_PATHS.candy
    return SPRITE_PATHS[kind]
}

function dropBadgeText(kind: DropKind): string {
    if (kind === 'bomb') return sequence.value ? '断连' : '-3'
    if (kind === 'super') return '+10'
    if (kind === 'gold') return '+5'
    return '+1'
}

function elapsed(): number {
    return Math.max(0, Math.floor(Date.now() + props.serverOffsetMs - props.roundStartMs))
}

function dropSizeForKind(kind: DropKind): number {
    const scale = Math.max(0.84, Math.min(1.16, arenaW / 360))
    if (kind === 'super') return Math.round(80 * scale)
    if (kind === 'gold') return Math.round(72 * scale)
    if (kind === 'bomb') return Math.round(64 * scale)
    return Math.round(68 * scale)
}

function pickDropKind(): DropKind {
    const r = Math.random()
    if (enableBomb.value && r < 0.11) return 'bomb'
    if (r < (enableBomb.value ? 0.19 : 0.09)) return 'super'
    if (r < (enableBomb.value ? 0.42 : 0.34)) return 'gold'
    return 'normal'
}

function computeDropPos(drop: ActiveDrop, now: number): number {
    const p = (now - drop.spawnedAt) / Math.max(1, drop.durationMs)
    const half = drop.sizePx * 0.5
    drop.y = -half * 1.15 + p * (arenaH + drop.sizePx * 1.25)
    const rawX = drop.baseX + Math.sin(p * Math.PI * 2 + drop.swayPhase) * drop.swayAmp
    const pad = Math.min(arenaW * 0.2, half + 8)
    drop.x = Math.max(pad, Math.min(arenaW - pad, rawX))
    drop.rot = drop.baseRot + Math.sin(p * Math.PI * 2.2 + drop.swayPhase) * 0.13
    return p
}

function spawnDeterministicDrops(now: number): void {
    const t = elapsed()
    const duration = Number(props.gameConfig?.duration_ms) || 30000
    while (nextDrop < sequence.value.length && t >= nextAt) {
        const id = nextDrop++
        const at = nextAt
        nextAt += at >= duration - 8000 ? 220 : at < 4000 ? 440 : 320
        // 严格对齐服务端 RainSequence::apply 的 [at, at + 2500] 窗口
        if (t - at >= 2450 || hitDropIds.has(id)) continue
        const ch = sequence.value[id]
        const kind: DropKind = ch === 'b' ? 'bomb' : ch === 's' ? 'super' : ch === 'g' ? 'gold' : 'normal'
        const laneIdx = (id * 3 + (id >> 2)) % LANE_RATIOS.length
        const jitter = (((id * 17) % 11) - 5) * 2.4
        const sizePx = dropSizeForKind(kind)
        const baseX = arenaW * LANE_RATIOS[laneIdx] + jitter
        const drop: ActiveDrop = {
            uid: ++uidSeq,
            dropId: id,
            kind,
            baseX,
            swayAmp: kind === 'super' ? 16 : 11,
            swayPhase: (id * 1.37) % (Math.PI * 2),
            sizePx,
            baseRot: ((id % 2 === 0 ? 1 : -1) * (5 + (id % 5))) * (Math.PI / 180),
            spawnedAt: now - (t - at),
            spawnElapsedMs: at,
            durationMs: 2500,
            x: baseX,
            y: -sizePx,
            rot: 0,
            active: true
        }
        computeDropPos(drop, now)
        drops.push(drop)
    }
}

function spawnLegacyDrop(now: number): void {
    if (drops.length >= 16) return
    let laneIdx = Math.floor(Math.random() * LANE_RATIOS.length)
    if (laneIdx === lastLaneIdx) {
        laneIdx = (laneIdx + 1 + Math.floor(Math.random() * (LANE_RATIOS.length - 1))) % LANE_RATIOS.length
    }
    lastLaneIdx = laneIdx
    const kind = pickDropKind()
    const sizePx = dropSizeForKind(kind)
    const durationMs =
        kind === 'super'
            ? 2300 + Math.floor(Math.random() * 360)
            : kind === 'gold'
              ? 2550 + Math.floor(Math.random() * 480)
              : kind === 'bomb'
                ? 2700 + Math.floor(Math.random() * 520)
                : 2850 + Math.floor(Math.random() * 640)
    const baseX = arenaW * LANE_RATIOS[laneIdx] + (Math.random() * 24 - 12)
    const drop: ActiveDrop = {
        uid: ++uidSeq,
        kind,
        baseX,
        swayAmp: 10 + Math.random() * 8,
        swayPhase: Math.random() * Math.PI * 2,
        sizePx,
        baseRot: (Math.random() * 22 - 11) * (Math.PI / 180),
        spawnedAt: now,
        spawnElapsedMs: elapsed(),
        durationMs,
        x: baseX,
        y: -sizePx,
        rot: 0,
        active: true
    }
    computeDropPos(drop, now)
    drops.push(drop)
}

function spawnHitEffects(x: number, y: number, kind: DropKind, label: string): void {
    const palette: Record<DropKind, string[]> = {
        normal: ['#ff4d6d', '#ffe18f', '#fff3c4', '#fb7185'],
        gold: ['#fde047', '#f59e0b', '#fffbeb', '#fbbf24'],
        super: ['#fef08a', '#fbbf24', '#ff6b8b', '#ffffff', '#f59e0b'],
        bomb: ['#bef264', '#84cc16', '#fca5a5', '#ef4444']
    }
    const colors = palette[kind]
    const count = kind === 'super' ? 20 : kind === 'gold' ? 14 : 10
    for (let i = 0; i < count; i++) {
        const angle = (Math.PI * 2 * i) / count + (Math.random() * 0.4 - 0.2)
        const speed = (kind === 'super' ? 150 : 115) + Math.random() * 125
        particles.push({
            x,
            y,
            vx: Math.cos(angle) * speed,
            vy: Math.sin(angle) * speed - 45,
            radius: (kind === 'super' ? 4.2 : 3.2) + Math.random() * 2.6,
            color: colors[i % colors.length],
            alpha: 1,
            life: 0,
            maxLife: 420 + Math.random() * 180,
            shape: i % 2 === 0 ? 'spark' : 'circle'
        })
    }

    rings.push({
        x,
        y,
        radius: 14,
        maxRadius: kind === 'super' ? 76 : kind === 'gold' ? 58 : 46,
        color: kind === 'bomb' ? '#a3e635' : kind === 'super' ? '#fef08a' : '#ffd166',
        life: 0,
        maxLife: 340
    })

    const fxX = Math.max(54, Math.min(arenaW - 54, x))
    const fxY = Math.max(36, Math.min(arenaH - 48, y - 10))
    const id = ++floaterSeq
    floaters.push({
        id,
        x: fxX,
        y: fxY,
        text: label,
        tone: kind,
        life: 0,
        maxLife: 700
    })

    if (useDomFallback.value) {
        fallbackFloaters.value = [...fallbackFloaters.value.slice(-7), { id, x: fxX, y: fxY, text: label, tone: kind }]
        const t = setTimeout(() => {
            floaterTimers.delete(t)
            fallbackFloaters.value = fallbackFloaters.value.filter((f) => f.id !== id)
        }, 660)
        floaterTimers.add(t)
    }
}

function triggerScoreBump(): void {
    scoreBump.value = true
    if (scoreBumpTimer) clearTimeout(scoreBumpTimer)
    scoreBumpTimer = setTimeout(() => {
        scoreBump.value = false
    }, 140)
}

function applyDropHit(drop: ActiveDrop): void {
    if (!drop.active) return
    drop.active = false
    const now = Date.now()
    const kind = drop.kind

    if (sequence.value && drop.dropId != null && !hitDropIds.has(drop.dropId)) {
        hitDropIds.add(drop.dropId)
        const duration = Number(props.gameConfig?.duration_ms) || 30000
        const minValid = Math.max(drop.spawnElapsedMs, lastRecordedElapsedMs)
        const maxValid = Math.min(duration - 1, drop.spawnElapsedMs + 2550)
        const rawT = elapsed()
        const safeT = Math.max(minValid, Math.min(maxValid, rawT))
        lastRecordedElapsedMs = safeT
        hits.push({ id: drop.dropId, elapsed_ms: safeT })
    }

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
        spawnHitEffects(drop.x, drop.y, 'bomb', sequence.value ? '连击中断!' : '-3 酸柠檬')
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
        triggerScoreBump()

        if (kind === 'super') {
            jackpotCount.value += 1
            pendingJackpot = true
            pendingJackpotBonus = gained
            spawnHitEffects(drop.x, drop.y, 'super', `+${gained} 金喜蛋!`)
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'heavy' } as any)
            } catch {
                // ignore
            }
        } else if (kind === 'gold') {
            spawnHitEffects(drop.x, drop.y, 'gold', isDouble ? `+${gained} 2x!` : `+${gained}`)
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'light' } as any)
            } catch {
                // ignore
            }
        } else {
            spawnHitEffects(drop.x, drop.y, 'normal', isDouble ? `+${gained} 2x` : `+${gained}`)
        }
    }

    dirty = true
    emit('score-change', getSnapshot())
}

/** 精确数学命中检测：奖励掉落物给予 +22px 宽容热区且优先命中，酸柠檬保持公平紧凑热区 */
function hitTestPoint(tx: number, ty: number): void {
    const now = Date.now()
    let bestReward: ActiveDrop | null = null
    let bestRewardDist = Infinity
    let bestBomb: ActiveDrop | null = null
    let bestBombDist = Infinity

    for (let i = drops.length - 1; i >= 0; i--) {
        const d = drops[i]
        if (!d.active) continue
        const p = computeDropPos(d, now)
        if (p < -0.05 || p > 1.06) continue
        const dx = tx - d.x
        const dy = ty - d.y
        if (d.kind === 'bomb') {
            const r = d.sizePx * 0.42
            const distSq = dx * dx + dy * dy
            if (distSq <= r * r && distSq < bestBombDist) {
                bestBombDist = distSq
                bestBomb = d
            }
        } else {
            const halfW = d.sizePx * 0.56 + 22
            const halfH = d.sizePx * 0.56 + 26
            if (Math.abs(dx) <= halfW && Math.abs(dy) <= halfH) {
                const distSq = dx * dx + dy * dy
                if (distSq < bestRewardDist) {
                    bestRewardDist = distSq
                    bestReward = d
                }
            }
        }
    }

    if (bestReward) {
        applyDropHit(bestReward)
    } else if (bestBomb) {
        applyDropHit(bestBomb)
    }
}

function resolveTouchLocalXY(touch: any, isCanvasNative: boolean): { x: number; y: number } | null {
    if (!touch) return null
    // 微信小程序原生 <canvas type="2d"> 的 touch.x / touch.y 直接为相对画布左上角的 CSS px
    if (isCanvasNative && typeof touch.x === 'number' && typeof touch.y === 'number' && Number.isFinite(touch.x) && Number.isFinite(touch.y)) {
        return { x: touch.x, y: touch.y }
    }
    // H5 / 降级容器：优先同步读取实时 getBoundingClientRect() 抵消页面滚动偏移
    // #ifdef H5
    if (typeof document !== 'undefined') {
        const el = document.getElementById(isCanvasNative ? 'rainStageCanvas' : 'rainArenaBox')
        if (el && typeof el.getBoundingClientRect === 'function') {
            const r = el.getBoundingClientRect()
            if (r.width > 0 && r.height > 0) {
                arenaRect = { left: r.left, top: r.top, width: r.width, height: r.height }
            }
        }
    }
    // #endif
    const cx = typeof touch.clientX === 'number' ? touch.clientX : touch.pageX
    const cy = typeof touch.clientY === 'number' ? touch.clientY : touch.pageY
    if (typeof cx === 'number' && typeof cy === 'number' && Number.isFinite(cx) && Number.isFinite(cy)) {
        return { x: cx - arenaRect.left, y: cy - arenaRect.top }
    }
    return null
}

function onCanvasTouchStart(e: any): void {
    lastTouchMs = Date.now()
    const list = e?.changedTouches?.length ? e.changedTouches : e?.touches || []
    for (let i = 0; i < list.length; i++) {
        const pt = resolveTouchLocalXY(list[i], true)
        if (pt) hitTestPoint(pt.x, pt.y)
    }
}

function onCanvasMouseDown(e: any): void {
    if (Date.now() - lastTouchMs < 600) return
    const pt = resolveTouchLocalXY(e, false)
    if (pt) hitTestPoint(pt.x, pt.y)
}

function onFallbackTouchStart(e: any): void {
    lastTouchMs = Date.now()
    const list = e?.changedTouches?.length ? e.changedTouches : e?.touches || []
    for (let i = 0; i < list.length; i++) {
        const pt = resolveTouchLocalXY(list[i], false)
        if (pt) hitTestPoint(pt.x, pt.y)
    }
}

function onFallbackMouseDown(e: any): void {
    if (Date.now() - lastTouchMs < 600) return
    const pt = resolveTouchLocalXY(e, false)
    if (pt) hitTestPoint(pt.x, pt.y)
}

function drawRoundedPill(c: any, x: number, y: number, w: number, h: number, r: number): void {
    const rr = Math.min(r, w / 2, h / 2)
    c.beginPath()
    c.moveTo(x + rr, y)
    c.arcTo(x + w, y, x + w, y + h, rr)
    c.arcTo(x + w, y + h, x, y + h, rr)
    c.arcTo(x, y + h, x, y, rr)
    c.arcTo(x, y, x + w, y, rr)
    c.closePath()
}

function drawFallbackVectorDrop(c: any, kind: DropKind, size: number): void {
    const half = size * 0.42
    c.save()
    if (kind === 'bomb') {
        c.fillStyle = '#d9f99d'
        c.beginPath()
        c.arc(0, 0, half, 0, Math.PI * 2)
        c.fill()
        c.strokeStyle = '#65a30d'
        c.lineWidth = 2.5
        c.stroke()
    } else if (kind === 'super') {
        c.fillStyle = '#fbbf24'
        c.beginPath()
        c.ellipse(0, 0, half * 0.85, half * 1.05, 0, 0, Math.PI * 2)
        c.fill()
        c.strokeStyle = '#fef08a'
        c.lineWidth = 3
        c.stroke()
    } else if (kind === 'gold') {
        c.fillStyle = '#f59e0b'
        drawRoundedPill(c, -half, -half, half * 2, half * 2, 14)
        c.fill()
        c.strokeStyle = '#fef08a'
        c.lineWidth = 2
        c.stroke()
    } else {
        c.fillStyle = isCandyTheme.value ? '#ec4899' : '#dc2626'
        drawRoundedPill(c, -half * 0.82, -half, half * 1.64, half * 2, 10)
        c.fill()
        c.strokeStyle = '#fde68a'
        c.lineWidth = 2
        c.stroke()
    }
    c.fillStyle = kind === 'bomb' ? '#365314' : '#fff8e7'
    c.font = `700 ${Math.round(size * 0.34)}px sans-serif`
    c.textAlign = 'center'
    c.textBaseline = 'middle'
    c.fillText(kind === 'bomb' ? '酸' : kind === 'super' ? '囍' : isCandyTheme.value ? '糖' : '福', 0, 0)
    c.restore()
}

function drawCanvasFrame(now: number, dtMs: number): void {
    if (!ctx) return
    const c = ctx
    const dtSec = Math.min(0.06, Math.max(0.008, dtMs / 1000))
    const rush = isGoldenRush.value

    c.clearRect(0, 0, arenaW, arenaH)

    // 1. 氛围流光雨丝（最后 8 秒黄金雨期间自动点亮璀璨流光）
    c.save()
    for (let i = 0; i < bgStreaks.length; i++) {
        const st = bgStreaks[i]
        st.yRatio += st.speed * (rush ? 2.1 : 1) * dtSec
        if (st.yRatio > 1.15) st.yRatio = -0.15
        const sx = st.xRatio * arenaW
        const sy = st.yRatio * arenaH
        const grad = c.createLinearGradient(sx, sy - st.len, sx, sy)
        grad.addColorStop(0, 'rgba(255, 225, 143, 0)')
        grad.addColorStop(1, rush ? `rgba(255, 225, 143, ${Math.min(0.55, st.alpha * 2.1)})` : `rgba(255, 218, 160, ${st.alpha})`)
        c.strokeStyle = grad
        c.lineWidth = rush ? 2 : 1.2
        c.beginPath()
        c.moveTo(sx, sy - st.len)
        c.lineTo(sx, sy)
        c.stroke()
    }
    c.restore()

    // 2. 掉落物精灵 + 专属光晕 + 分值徽章
    for (let i = 0; i < drops.length; i++) {
        const d = drops[i]
        if (!d.active) continue
        c.save()
        c.translate(d.x, d.y)

        // 金喜蛋 / 元宝福袋专属辉光
        if (d.kind === 'super') {
            const pulse = 1 + Math.sin(now * 0.009 + d.uid) * 0.08
            const glowR = d.sizePx * 0.72 * pulse
            const g = c.createRadialGradient(0, 0, d.sizePx * 0.14, 0, 0, glowR)
            g.addColorStop(0, 'rgba(254, 240, 138, 0.52)')
            g.addColorStop(0.6, 'rgba(245, 158, 11, 0.22)')
            g.addColorStop(1, 'rgba(245, 158, 11, 0)')
            c.fillStyle = g
            c.beginPath()
            c.arc(0, 0, glowR, 0, Math.PI * 2)
            c.fill()
        } else if (d.kind === 'gold') {
            const glowR = d.sizePx * 0.62
            const g = c.createRadialGradient(0, 0, d.sizePx * 0.12, 0, 0, glowR)
            g.addColorStop(0, 'rgba(253, 224, 71, 0.34)')
            g.addColorStop(1, 'rgba(245, 158, 11, 0)')
            c.fillStyle = g
            c.beginPath()
            c.arc(0, 0, glowR, 0, Math.PI * 2)
            c.fill()
        }

        c.rotate(d.rot)
        const spriteKey: DropKind | 'candy' = d.kind === 'normal' && isCandyTheme.value ? 'candy' : d.kind
        const img = loadedSprites[spriteKey]
        if (img) {
            c.drawImage(img, -d.sizePx / 2, -d.sizePx / 2, d.sizePx, d.sizePx)
        } else {
            drawFallbackVectorDrop(c, d.kind, d.sizePx)
        }
        c.restore()

        // 底部精致分值胶囊（水平不随摇摆倾斜，高速下依然一眼可读）
        const badge = dropBadgeText(d.kind)
        const bw = d.kind === 'bomb' ? 38 : d.kind === 'super' ? 36 : 30
        const bh = 16
        const bx = d.x - bw / 2
        const by = d.y + d.sizePx * 0.42
        c.save()
        drawRoundedPill(c, bx, by, bw, bh, 8)
        if (d.kind === 'super') {
            c.fillStyle = 'rgba(254, 240, 138, 0.96)'
        } else if (d.kind === 'gold') {
            c.fillStyle = 'rgba(251, 191, 36, 0.94)'
        } else if (d.kind === 'bomb') {
            c.fillStyle = 'rgba(54, 83, 20, 0.92)'
        } else {
            c.fillStyle = 'rgba(159, 18, 57, 0.9)'
        }
        c.fill()
        c.strokeStyle = d.kind === 'bomb' ? 'rgba(190, 242, 100, 0.85)' : 'rgba(255, 248, 220, 0.82)'
        c.lineWidth = 1
        c.stroke()
        c.fillStyle = d.kind === 'super' || d.kind === 'gold' ? '#451a03' : d.kind === 'bomb' ? '#ecfccb' : '#fff8e8'
        c.font = '700 10px -apple-system, BlinkMacSystemFont, sans-serif'
        c.textAlign = 'center'
        c.textBaseline = 'middle'
        c.fillText(badge, d.x, by + bh / 2 + 0.5)
        c.restore()
    }

    // 3. 命中扩散光环
    for (let i = rings.length - 1; i >= 0; i--) {
        const rg = rings[i]
        rg.life += dtMs
        if (rg.life >= rg.maxLife) {
            rings.splice(i, 1)
            continue
        }
        const prog = rg.life / rg.maxLife
        const ease = 1 - (1 - prog) * (1 - prog)
        const rad = rg.radius + (rg.maxRadius - rg.radius) * ease
        c.save()
        c.globalAlpha = Math.max(0, 1 - prog)
        c.strokeStyle = rg.color
        c.lineWidth = Math.max(1, 3.5 * (1 - prog))
        c.beginPath()
        c.arc(rg.x, rg.y, rad, 0, Math.PI * 2)
        c.stroke()
        c.restore()
    }

    // 4. 金币星屑粒子爆裂
    for (let i = particles.length - 1; i >= 0; i--) {
        const pt = particles[i]
        pt.life += dtMs
        if (pt.life >= pt.maxLife) {
            particles.splice(i, 1)
            continue
        }
        pt.x += pt.vx * dtSec
        pt.y += pt.vy * dtSec
        pt.vy += 320 * dtSec
        const prog = pt.life / pt.maxLife
        c.save()
        c.globalAlpha = Math.max(0, 1 - prog)
        c.fillStyle = pt.color
        if (pt.shape === 'spark') {
            const s = pt.radius * (1.2 - prog * 0.5)
            c.translate(pt.x, pt.y)
            c.rotate(prog * 3)
            c.beginPath()
            c.moveTo(0, -s * 1.3)
            c.lineTo(s * 0.45, -s * 0.45)
            c.lineTo(s * 1.3, 0)
            c.lineTo(s * 0.45, s * 0.45)
            c.lineTo(0, s * 1.3)
            c.lineTo(-s * 0.45, s * 0.45)
            c.lineTo(-s * 1.3, 0)
            c.lineTo(-s * 0.45, -s * 0.45)
            c.closePath()
            c.fill()
        } else {
            c.beginPath()
            c.arc(pt.x, pt.y, pt.radius * (1 - prog * 0.35), 0, Math.PI * 2)
            c.fill()
        }
        c.restore()
    }

    // 5. 弹性上浮飘字
    for (let i = floaters.length - 1; i >= 0; i--) {
        const fl = floaters[i]
        fl.life += dtMs
        if (fl.life >= fl.maxLife) {
            floaters.splice(i, 1)
            continue
        }
        const prog = fl.life / fl.maxLife
        const lift = 58 * (1 - Math.pow(1 - prog, 2.2))
        const scale = prog < 0.2 ? 0.78 + (prog / 0.2) * 0.34 : 1.12 - ((prog - 0.2) / 0.8) * 0.14
        const alpha = prog < 0.7 ? 1 : Math.max(0, 1 - (prog - 0.7) / 0.3)
        c.save()
        c.translate(fl.x, fl.y - lift)
        c.scale(scale, scale)
        c.globalAlpha = alpha
        const fontSize = fl.tone === 'super' ? 22 : fl.tone === 'gold' ? 19 : 16
        c.font = `800 ${fontSize}px -apple-system, BlinkMacSystemFont, sans-serif`
        c.textAlign = 'center'
        c.textBaseline = 'middle'
        c.lineWidth = 3.5
        c.strokeStyle = 'rgba(20, 8, 6, 0.85)'
        c.strokeText(fl.text, 0, 0)
        c.fillStyle =
            fl.tone === 'super'
                ? '#fef08a'
                : fl.tone === 'gold'
                  ? '#fde047'
                  : fl.tone === 'bomb'
                    ? '#fca5a5'
                    : '#fff8ee'
        c.fillText(fl.text, 0, 0)
        c.restore()
    }
}

function scheduleNextFrame(): void {
    if (destroyed) return
    if (canvasNode && typeof canvasNode.requestAnimationFrame === 'function') {
        rafHandle = canvasNode.requestAnimationFrame(stepLoop)
    } else if (typeof requestAnimationFrame === 'function') {
        rafHandle = requestAnimationFrame(stepLoop)
    } else {
        rafHandle = setTimeout(() => stepLoop(), 16) as unknown as number
    }
}

function stepLoop(): void {
    if (destroyed) return
    const now = Date.now()
    const dtMs = lastFrameMs > 0 ? Math.min(80, Math.max(8, now - lastFrameMs)) : 16
    lastFrameMs = now

    // 连击超时归零
    if (lastHitAt > 0 && now - lastHitAt > 2400 && combo.value > 0) {
        combo.value = 0
    }

    // 生成新掉落物
    if (sequence.value) {
        spawnDeterministicDrops(now)
    } else {
        legacySpawnAccumMs += dtMs
        const interval = isGoldenRush.value ? 200 : 280
        if (legacySpawnAccumMs >= interval) {
            legacySpawnAccumMs = 0
            spawnLegacyDrop(now)
        }
    }

    // 更新全部掉落物位置并回收落出底部的节点
    for (let i = drops.length - 1; i >= 0; i--) {
        const d = drops[i]
        if (!d.active) {
            drops.splice(i, 1)
            continue
        }
        const p = computeDropPos(d, now)
        if (p >= 1.04) {
            drops.splice(i, 1)
        }
    }

    if (useDomFallback.value) {
        fallbackRenderDrops.value = drops.map((d) => ({ ...d }))
    } else {
        drawCanvasFrame(now, dtMs)
    }

    scheduleNextFrame()
}

function preloadSprites(): void {
    const keys: Array<DropKind | 'candy'> = ['normal', 'candy', 'gold', 'super', 'bomb']
    for (const k of keys) {
        const src = SPRITE_PATHS[k]
        try {
            const img =
                canvasNode && typeof canvasNode.createImage === 'function'
                    ? canvasNode.createImage()
                    : typeof Image !== 'undefined'
                      ? new Image()
                      : null
            if (!img) continue
            img.onload = () => {
                loadedSprites[k] = img
            }
            img.src = src
        } catch {
            // 保留矢量兜底
        }
    }
}

function initArenaCanvas(attempt = 0): void {
    if (destroyed) return
    const proxy = instance?.proxy
    if (!proxy) {
        enableFallbackMode()
        return
    }
    const query = uni.createSelectorQuery().in(proxy)
    query
        .select('#rainStageCanvas')
        .fields({ node: true, size: true, rect: true } as any, () => {})
        .select('#rainArenaBox')
        .boundingClientRect(() => {})
        .exec((res: any[]) => {
            if (destroyed) return
            const cInfo = res?.[0]
            const boxInfo = res?.[1]
            const w = Math.floor(Number(cInfo?.width || boxInfo?.width || 0))
            const h = Math.floor(Number(cInfo?.height || boxInfo?.height || 0))
            if ((w < 40 || h < 60) && attempt < 6) {
                initRetryTimer = setTimeout(() => initArenaCanvas(attempt + 1), 65)
                return
            }
            arenaW = w > 40 ? w : 340
            arenaH = h > 60 ? h : 480
            arenaRect = {
                left: Number(cInfo?.left ?? boxInfo?.left ?? 0),
                top: Number(cInfo?.top ?? boxInfo?.top ?? 0),
                width: arenaW,
                height: arenaH
            }

            const node = cInfo?.node
            let resolvedNode: any = node && typeof node.getContext === 'function' ? node : null
            // #ifdef H5
            if (!resolvedNode && typeof document !== 'undefined') {
                const h5Canvas =
                    (document.querySelector('#rainStageCanvas canvas') as HTMLCanvasElement | null) ||
                    (document.getElementById('rainStageCanvas') as HTMLCanvasElement | null)
                if (h5Canvas && typeof h5Canvas.getContext === 'function') {
                    resolvedNode = h5Canvas
                }
            }
            // #endif

            if (!resolvedNode) {
                enableFallbackMode()
                return
            }

            try {
                const winInfo =
                    typeof uni.getWindowInfo === 'function'
                        ? uni.getWindowInfo()
                        : typeof uni.getSystemInfoSync === 'function'
                          ? uni.getSystemInfoSync()
                          : null
                dpr = Math.min(2, Math.max(1, Number(winInfo?.pixelRatio || 2)))
            } catch {
                dpr = 2
            }

            canvasNode = resolvedNode
            canvasNode.width = Math.round(arenaW * dpr)
            canvasNode.height = Math.round(arenaH * dpr)
            ctx = canvasNode.getContext('2d')
            if (!ctx) {
                enableFallbackMode()
                return
            }
            if (typeof ctx.setTransform === 'function') {
                ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
            } else {
                ctx.scale(dpr, dpr)
            }
            preloadSprites()
            startEngineLoop()
        })
}

function enableFallbackMode(): void {
    useDomFallback.value = true
    startEngineLoop()
}

function startEngineLoop(): void {
    if (destroyed) return
    const now = Date.now()
    if (!sequence.value && drops.length === 0) {
        spawnLegacyDrop(now)
        spawnLegacyDrop(now - 260)
        spawnLegacyDrop(now - 520)
    } else if (sequence.value) {
        spawnDeterministicDrops(now)
    }
    lastFrameMs = now
    scheduleNextFrame()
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

function flushReport(): void {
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
    }
    reportTimer = setInterval(flushReport, sequence.value ? 360 : 300)
    void nextTick(() => {
        initArenaCanvas(0)
    })
})

onUnmounted(() => {
    destroyed = true
    if (rafHandle !== null) {
        if (canvasNode && typeof canvasNode.cancelAnimationFrame === 'function') {
            canvasNode.cancelAnimationFrame(rafHandle)
        } else if (typeof cancelAnimationFrame === 'function') {
            cancelAnimationFrame(rafHandle)
        } else {
            clearTimeout(rafHandle as unknown as ReturnType<typeof setTimeout>)
        }
        rafHandle = null
    }
    if (initRetryTimer) {
        clearTimeout(initRetryTimer)
        initRetryTimer = null
    }
    if (reportTimer) {
        clearInterval(reportTimer)
        reportTimer = null
    }
    if (bombFlashTimer) {
        clearTimeout(bombFlashTimer)
        bombFlashTimer = null
    }
    if (scoreBumpTimer) {
        clearTimeout(scoreBumpTimer)
        scoreBumpTimer = null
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
    box-shadow: inset 0 0 0 6rpx rgba(239, 68, 68, 0.78);
    border-radius: var(--r-lg);
}

.rain-hud {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: 18rpx 26rpx;
    border-radius: var(--r-lg);
    background: linear-gradient(145deg, rgba(46, 18, 22, 0.88) 0%, rgba(24, 15, 16, 0.92) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: 0 10rpx 28rpx rgba(0, 0, 0, 0.34), inset 0 1rpx 0 rgba(255, 232, 178, 0.16);
}

.rain-hud__score {
    display: flex;
    align-items: baseline;
    gap: 12rpx;
}

.rain-hud__label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
    letter-spacing: 1rpx;
}

.rain-hud__val {
    font-size: 60rpx;
    line-height: 1;
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    text-shadow: 0 4rpx 18rpx rgba(234, 209, 157, 0.38);
    transition: transform 0.12s cubic-bezier(0.22, 1, 0.36, 1);
}

.rain-hud__val.is-bump {
    transform: scale(1.16);
}

.rain-hud__timer {
    display: inline-flex;
    align-items: baseline;
    gap: 8rpx;
    padding: 10rpx 24rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.rain-hud__timer.is-urgent {
    background: linear-gradient(135deg, rgba(225, 29, 72, 0.42) 0%, rgba(217, 119, 6, 0.38) 100%);
    border-color: rgba(254, 240, 138, 0.88);
    box-shadow: 0 0 22rpx rgba(251, 191, 36, 0.42);
}

.rain-hud__timer-label {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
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
    padding: 6rpx 24rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.combo-pill--double {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
    box-shadow: 0 0 24rpx rgba(234, 209, 157, 0.48);
    animation: combo-pulse 0.55s ease-in-out infinite alternate;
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
    background:
        radial-gradient(ellipse at 50% 8%, rgba(235, 180, 92, 0.16) 0%, transparent 56%),
        linear-gradient(180deg, rgba(46, 12, 20, 0.72) 0%, rgba(22, 10, 14, 0.62) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: inset 0 0 36rpx rgba(0, 0, 0, 0.36);
    overflow: hidden;
    touch-action: none;
    user-select: none;
}

.rain-arena.is-rush {
    border-color: rgba(254, 240, 138, 0.78);
    box-shadow: inset 0 0 42rpx rgba(245, 158, 11, 0.28), 0 0 28rpx rgba(251, 191, 36, 0.22);
}

.rain-canvas,
.rain-fallback-layer {
    position: relative;
    display: block;
    width: 100%;
    height: 100%;
    min-height: 62vh;
    touch-action: none;
}

.rain-fb-drop {
    position: absolute;
    left: 0;
    top: 0;
    pointer-events: none;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    will-change: transform;
}

.rain-fb-drop__img {
    width: 100%;
    height: 100%;
}

.rain-fb-drop__tag {
    margin-top: -12rpx;
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: 20rpx;
    font-weight: var(--fw-semibold);
    background: rgba(159, 18, 57, 0.92);
    color: #fff8e8;
    border: 1rpx solid rgba(255, 240, 200, 0.78);
}

.rain-fb-drop__tag.is-gold,
.rain-fb-drop__tag.is-super {
    background: #fde047;
    color: #451a03;
}

.rain-fb-drop__tag.is-bomb {
    background: #365314;
    color: #ecfccb;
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
    text-shadow: 0 4rpx 12rpx rgba(0, 0, 0, 0.72);
}

.rain-floater--normal .rain-floater__text {
    color: #fff8ee;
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
    bottom: 18rpx;
    z-index: 4;
    pointer-events: none;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
}

.rain-arena__stat {
    padding: 6rpx 18rpx;
    border-radius: var(--r-pill);
    background: rgba(18, 10, 12, 0.68);
    border: 1rpx solid var(--c-stage-line-strong);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.rain-arena__stat--gold {
    color: var(--c-stage-gold-soft);
    border-color: var(--c-stage-gold-border);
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
</style>
