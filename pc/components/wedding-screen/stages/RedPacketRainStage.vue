<template>
    <div
        class="rain-stage"
        :class="[
            `is-${rainTheme}`,
            { 'is-light': isLightTheme, 'is-compact': compact, 'is-rush': isGoldenRush }
        ]"
    >
        <!-- 下落红包 / 喜糖精美艺术精灵氛围层（透明 PNG + drop-shadow，零干扰榜单清晰度） -->
        <div class="rain-backdrop" aria-hidden="true">
            <span
                v-for="item in rainParticles"
                :key="item.id"
                class="rain-drop"
                :class="[`rain-drop--${item.variant}`, `is-${item.kind}`]"
                :style="item.style"
            >
                <img
                    class="rain-drop__img"
                    :src="item.src"
                    alt=""
                    decoding="async"
                />
            </span>
        </div>

        <!-- 顶部超级金喜蛋爆击快报 -->
        <Transition name="jackpot-pop">
            <div v-if="latestJackpot" :key="latestJackpot.id" class="jackpot-banner" role="status" aria-live="polite">
                <img
                    class="jackpot-banner__egg"
                    :src="superEggImg"
                    alt=""
                    aria-hidden="true"
                />
                <div class="jackpot-banner__avatar">
                    <img
                        v-if="canRenderImg(latestJackpot.display_avatar)"
                        :src="latestJackpot.display_avatar"
                        alt=""
                        @error="markImgFailed(latestJackpot.display_avatar)"
                    />
                    <span v-else>{{ avatarInitial(latestJackpot.display_nickname) }}</span>
                </div>
                <div class="jackpot-banner__copy">
                    <span class="jackpot-banner__name">{{ latestJackpot.display_nickname }}</span>
                    <span class="jackpot-banner__event">接住了璀璨金喜蛋</span>
                </div>
                <span class="jackpot-banner__bonus">+{{ latestJackpot.bonus }} 福气</span>
            </div>
        </Transition>

        <!-- 头部标题 + 倒计时 -->
        <header class="rain-head">
            <div class="rain-head__left">
                <div class="rain-head__title-row">
                    <span class="rain-theme-pill">{{ rainTheme === 'wedding_candy' ? '喜糖雨' : '红包雨' }}</span>
                    <div class="rain-eyebrow">{{ roundTitle || (rainTheme === 'wedding_candy' ? '喜糖雨狂欢' : '红包雨狂欢') }}</div>
                </div>
                <div class="rain-head__sub">
                    <span v-if="prizeName" class="rain-prize">奖品 · {{ prizeName }}</span>
                    <span class="rain-rule-chip">连击 ×2（{{ comboThreshold }}连）</span>
                    <span v-if="enableBomb" class="rain-rule-chip">避开酸柠檬</span>
                </div>
            </div>

            <div class="rain-head__right">
                <span v-if="phase === 'draining' || phase === 'settling'" class="rain-status-badge">
                    {{ phase === 'settling' ? '正在结算' : '停止点击 · 统计中' }}
                </span>
                <div class="rain-timer" :class="{ 'is-rush': isGoldenRush }">
                    <span v-if="isGoldenRush" class="rain-timer__rush-tag">黄金雨</span>
                    <span class="rain-timer__num">{{ remainingSeconds }}</span>
                    <span class="rain-timer__unit">秒</span>
                </div>
            </div>
        </header>

        <!-- 时间进度条 -->
        <div class="rain-progress">
            <div class="rain-progress__fill" :style="{ transform: `scaleX(${clampedRatio})` }" />
        </div>

        <div class="rain-meta">
            <span>已加入 {{ joinedCount }} 人</span>
            <span v-if="gameConfig?.rules_version === 12">全场最高连击 · {{ maxCombo || 0 }}</span>
            <span v-if="isGoldenRush" class="rain-meta__rush">✦ 最后 8 秒黄金雨暴击时刻</span>
        </div>

        <!-- Top 10 实时福气榜 -->
        <div class="rain-board">
            <div v-if="topRows.length === 0" class="rain-empty">
                <div class="rain-empty__showcase" aria-hidden="true">
                    <img
                        class="rain-empty__sprite is-side"
                        :src="rainTheme === 'wedding_candy' ? weddingCandyImg : redPacketImg"
                        alt=""
                    />
                    <img
                        class="rain-empty__sprite is-center"
                        :src="superEggImg"
                        alt=""
                    />
                    <img
                        class="rain-empty__sprite is-side"
                        :src="goldIngotImg"
                        alt=""
                    />
                </div>
                <div class="rain-empty__text">
                    {{ rainTheme === 'wedding_candy' ? '宾客轻点漫天喜糖，实时福气榜即将揭晓' : '宾客轻点漫天红包，实时福气榜即将揭晓' }}
                </div>
            </div>

            <div v-else class="rain-tracks">
                <div
                    v-for="(row, idx) in topRows.slice(0, 10)"
                    :key="row.guest_key || row.openid || idx"
                    class="rain-track"
                    :class="`rain-track--rank-${Math.min(10, idx + 1)}`"
                >
                    <div class="rain-track__rank">{{ row.rank }}</div>
                    <div class="rain-track__avatar">
                        <img
                            v-if="canRenderImg(row.display_avatar)"
                            :src="row.display_avatar"
                            alt=""
                            @error="markImgFailed(row.display_avatar)"
                        />
                        <span v-else>{{ avatarInitial(row.display_nickname) }}</span>
                    </div>
                    <div class="rain-track__main">
                        <div class="rain-track__name">{{ row.display_nickname }}</div>
                        <div class="rain-track__bar">
                            <div
                                class="rain-track__bar-fill"
                                :style="{ transform: `scaleX(${trackRatio(row.score)})` }"
                            />
                        </div>
                    </div>
                    <div class="rain-track__score">
                        <span class="rain-track__score-num">{{ row.score }}</span>
                        <span class="rain-track__score-unit">福气</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import goldIngotImg from '@/assets/images/rain/gold-ingot.png'
import redPacketImg from '@/assets/images/rain/red-packet.png'
import sourLemonImg from '@/assets/images/rain/sour-lemon.png'
import superEggImg from '@/assets/images/rain/super-egg.png'
import weddingCandyImg from '@/assets/images/rain/wedding-candy.png'
import type { RainJackpotNotice, RedPacketRainTheme, ScreenTopRow } from '~/utils/wedding-screen-protocol'

const props = withDefaults(
    defineProps<{
        phase: string
        roundTitle: string
        prizeName: string
        gameConfig?: Record<string, unknown> | null
        topRows: ScreenTopRow[]
        joinedCount: number
        onlineGuests: number
        maxCombo?: number
        remainingMs: number
        progressRatio: number
        latestJackpot?: RainJackpotNotice | null
        isLightTheme?: boolean
        compact?: boolean
    }>(),
    {
        gameConfig: null,
        latestJackpot: null,
        isLightTheme: false,
        compact: false
    }
)

const failedImgUrls = ref<Record<string, boolean>>({})

function markImgFailed(url: string | undefined | null) {
    const key = String(url || '').trim()
    if (!key || failedImgUrls.value[key]) return
    failedImgUrls.value = { ...failedImgUrls.value, [key]: true }
}

function canRenderImg(url: string | undefined | null): boolean {
    const key = String(url || '').trim()
    return Boolean(key) && !failedImgUrls.value[key]
}

function avatarInitial(name: string | undefined | null): string {
    const text = String(name || '').trim()
    return text ? text.slice(0, 1) : '福'
}

const rainTheme = computed<RedPacketRainTheme>(() => {
    const raw = String(props.gameConfig?.rain_theme || 'red_packet').trim().toLowerCase()
    return raw === 'wedding_candy' ? 'wedding_candy' : 'red_packet'
})

const enableBomb = computed(() => {
    if (props.gameConfig && 'enable_bomb' in props.gameConfig) {
        return Boolean(props.gameConfig.enable_bomb)
    }
    return true
})

const comboThreshold = computed(() => {
    const raw = Number(props.gameConfig?.combo_threshold ?? 8)
    return Number.isFinite(raw) ? Math.max(3, Math.min(20, Math.round(raw))) : 8
})

const clampedRatio = computed(() => {
    const n = Number(props.progressRatio)
    if (!Number.isFinite(n)) return 0
    return Math.min(1, Math.max(0, n))
})

const remainingSeconds = computed(() => {
    const ms = Number(props.remainingMs)
    if (!Number.isFinite(ms) || ms <= 0) return 0
    return Math.ceil(ms / 1000)
})

const isGoldenRush = computed(() => props.remainingMs > 0 && props.remainingMs <= 8000)

const maxTrackScore = computed(() => {
    let max = 1
    for (const row of props.topRows || []) {
        const s = Number(row?.score) || 0
        if (s > max) max = s
    }
    return max
})

function trackRatio(score: number): number {
    const ratio = (Number(score) || 0) / maxTrackScore.value
    if (!Number.isFinite(ratio)) return 0.04
    return Math.min(1, Math.max(0.04, ratio))
}

// 确定性氛围精灵分布（零随机数 SSR hydration 差异，18 个轻量 GPU 合成节点）
const rainParticles = computed(() => {
    const baseSrc = rainTheme.value === 'wedding_candy' ? weddingCandyImg : redPacketImg
    return Array.from({ length: 18 }, (_, i) => {
        const leftPct = ((i * 19 + 5) % 94) + 3
        const durationSec = 5.6 + (i % 5) * 1.15
        const delaySec = -((i * 0.77) % durationSec)
        const scale = 0.76 + (i % 4) * 0.14
        const driftDeg = (i % 2 === 0 ? 1 : -1) * (10 + (i % 3) * 6)
        const kind =
            i % 9 === 0
                ? 'super'
                : i % 4 === 0
                  ? 'gold'
                  : enableBomb.value && i === 13
                    ? 'bomb'
                    : 'normal'
        const src =
            kind === 'super'
                ? superEggImg
                : kind === 'gold'
                  ? goldIngotImg
                  : kind === 'bomb'
                    ? sourLemonImg
                    : baseSrc
        return {
            id: i,
            kind,
            src,
            variant: i % 3 === 0 ? 'lg' : i % 3 === 1 ? 'md' : 'sm',
            style: {
                left: `${leftPct}%`,
                animationDuration: `${durationSec.toFixed(2)}s`,
                animationDelay: `${delaySec.toFixed(2)}s`,
                '--drop-scale': scale.toFixed(2),
                '--drop-rot': `${driftDeg}deg`
            }
        }
    })
})
</script>

<style scoped>
.rain-stage {
    position: relative;
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(6px, 1.1vh, 14px);
    overflow: hidden;
    isolation: isolate;
}

/* ---------------- 下落红包 / 喜糖艺术精灵氛围层 ---------------- */

.rain-backdrop {
    position: absolute;
    inset: -20px 0 0;
    pointer-events: none;
    overflow: hidden;
    z-index: 0;
    contain: layout style paint;
}

.rain-drop {
    position: absolute;
    top: -14%;
    opacity: 0.48;
    animation: rainFall linear infinite;
    will-change: transform;
}

.is-rush .rain-drop {
    opacity: 0.62;
}

.is-light .rain-drop {
    opacity: 0.42;
}

.rain-drop__img {
    display: block;
    width: clamp(34px, 3.6vw, 62px);
    height: clamp(34px, 3.6vw, 62px);
    object-fit: contain;
    filter: drop-shadow(0 8px 14px rgba(0, 0, 0, 0.34));
}

.rain-drop.is-super .rain-drop__img {
    width: clamp(42px, 4.4vw, 76px);
    height: clamp(42px, 4.4vw, 76px);
    filter: drop-shadow(0 6px 18px rgba(251, 191, 36, 0.56));
}

.rain-drop.is-gold .rain-drop__img {
    width: clamp(38px, 4vw, 68px);
    height: clamp(38px, 4vw, 68px);
    filter: drop-shadow(0 6px 16px rgba(245, 158, 11, 0.44));
}

/* ---------------- 顶部爆金喜蛋快报 ---------------- */

.jackpot-banner {
    position: absolute;
    top: clamp(4px, 0.8vh, 10px);
    left: 50%;
    transform: translateX(-50%);
    z-index: 6;
    display: inline-flex;
    align-items: center;
    gap: clamp(8px, 1vw, 14px);
    padding: clamp(6px, 0.8vh, 10px) clamp(14px, 1.8vw, 24px);
    border-radius: 999px;
    background: linear-gradient(135deg, rgba(168, 22, 38, 0.96) 0%, rgba(120, 44, 12, 0.96) 100%);
    border: 2px solid #ffe18f;
    box-shadow: 0 14px 38px rgba(0, 0, 0, 0.44), 0 0 32px rgba(255, 215, 110, 0.58);
    color: #fff8e8;
    max-width: min(90%, 760px);
    pointer-events: none;
}

.jackpot-banner__egg {
    width: clamp(26px, 2.8vw, 42px);
    height: clamp(26px, 2.8vw, 42px);
    object-fit: contain;
    filter: drop-shadow(0 2px 8px rgba(255, 225, 143, 0.65));
    flex-shrink: 0;
}

.jackpot-banner__avatar {
    width: clamp(26px, 2.8vw, 40px);
    height: clamp(26px, 2.8vw, 40px);
    border-radius: 50%;
    overflow: hidden;
    border: 2px solid #ffe18f;
    background: rgba(255, 225, 143, 0.2);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(12px, 1.1vw, 16px);
    font-weight: 800;
    color: #ffe18f;
    flex-shrink: 0;
}

.jackpot-banner__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.jackpot-banner__copy {
    display: flex;
    align-items: baseline;
    gap: 8px;
    min-width: 0;
}

.jackpot-banner__name {
    font-size: clamp(13px, 1.3vw, 20px);
    font-weight: 800;
    color: #ffe9aa;
    max-width: 14ch;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.jackpot-banner__event {
    font-size: clamp(12px, 1.1vw, 17px);
    font-weight: 600;
    white-space: nowrap;
}

.jackpot-banner__bonus {
    padding: 3px 12px;
    border-radius: 999px;
    background: linear-gradient(135deg, #ffe59e 0%, #f3b848 100%);
    color: #421700;
    font-size: clamp(12px, 1.15vw, 18px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.jackpot-pop-enter-active,
.jackpot-pop-leave-active {
    transition: opacity 0.28s ease, transform 0.28s cubic-bezier(0.22, 1, 0.36, 1);
}

.jackpot-pop-enter-from,
.jackpot-pop-leave-to {
    opacity: 0;
    transform: translate(-50%, -18px) scale(0.92);
}

/* ---------------- 头部与进度条 ---------------- */

.rain-head,
.rain-progress,
.rain-meta,
.rain-board {
    position: relative;
    z-index: 2;
}

.rain-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.rain-head__left {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}

.rain-head__title-row {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.rain-theme-pill {
    padding: 3px 10px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.95vw, 14px);
    font-weight: 800;
    white-space: nowrap;
}

.rain-eyebrow {
    font-size: clamp(16px, 2vw, 30px);
    font-weight: 800;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.rain-head__sub {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.rain-prize {
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
    color: var(--stage-gold-strong);
}

.rain-rule-chip {
    padding: 2px 8px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border-subtle);
    color: var(--stage-text-dim);
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 600;
}

.rain-head__right {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-shrink: 0;
}

.rain-status-badge {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 16px);
    font-weight: 700;
    white-space: nowrap;
}

.rain-timer {
    display: inline-flex;
    align-items: baseline;
    gap: 6px;
    padding: 4px 14px;
    border-radius: 14px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
}

.rain-timer.is-rush {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 0 24px var(--stage-glow);
}

.rain-timer__rush-tag {
    font-size: clamp(10px, 0.9vw, 14px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.rain-timer__num {
    font-size: clamp(24px, 3.2vw, 50px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.rain-timer__unit {
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
    color: var(--stage-text-dim);
}

.rain-progress {
    height: clamp(6px, 0.7vh, 10px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
    flex-shrink: 0;
}

.rain-progress__fill {
    width: 100%;
    height: 100%;
    transform-origin: left center;
    background: var(--stage-bar);
    transition: transform 0.14s linear;
}

.rain-meta {
    display: flex;
    align-items: center;
    gap: 16px;
    font-size: clamp(11px, 1vw, 15px);
    color: var(--stage-text-dim);
    flex-shrink: 0;
}

.rain-meta__rush {
    color: var(--stage-gold-strong);
    font-weight: 800;
}

/* ---------------- Top 10 福气榜 ---------------- */

.rain-board {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
}

.rain-empty {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 18px;
    border-radius: 22px;
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
    box-shadow: 0 18px 46px rgba(0, 0, 0, 0.24);
    padding: 28px;
    text-align: center;
}

.rain-empty__showcase {
    display: flex;
    align-items: flex-end;
    justify-content: center;
    gap: clamp(12px, 2vw, 28px);
}

.rain-empty__sprite {
    object-fit: contain;
    filter: drop-shadow(0 12px 22px rgba(0, 0, 0, 0.34));
}

.rain-empty__sprite.is-side {
    width: clamp(54px, 5.8vw, 96px);
    height: clamp(54px, 5.8vw, 96px);
    transform: rotate(-8deg);
}

.rain-empty__sprite.is-side:last-child {
    transform: rotate(8deg);
}

.rain-empty__sprite.is-center {
    width: clamp(72px, 7.6vw, 126px);
    height: clamp(72px, 7.6vw, 126px);
    filter: drop-shadow(0 12px 28px rgba(245, 158, 11, 0.45));
}

.rain-empty__text {
    font-size: clamp(14px, 1.45vw, 22px);
    font-weight: 700;
    color: var(--stage-text-dim);
}

.rain-tracks {
    flex: 1;
    min-height: 0;
    display: grid;
    grid-template-rows: repeat(3, minmax(0, 1.7fr)) repeat(7, minmax(0, 1fr));
    gap: clamp(4px, 0.65vh, 8px);
}

.rain-track {
    display: grid;
    grid-template-columns: clamp(26px, 2.6vw, 42px) clamp(28px, 2.8vw, 44px) minmax(0, 1fr) auto;
    align-items: center;
    gap: clamp(8px, 1vw, 14px);
    padding: 0 clamp(10px, 1.2vw, 18px);
    border-radius: clamp(8px, 0.9vw, 14px);
    background: var(--stage-track-base);
    border: 1px solid var(--stage-border-subtle);
    backdrop-filter: blur(8px);
    min-height: 0;
}

.rain-track--rank-1 {
    background: var(--stage-track-1);
    border-color: var(--stage-border);
    box-shadow: inset 4px 0 var(--stage-gold);
}
.rain-track--rank-2 {
    background: var(--stage-track-2);
}
.rain-track--rank-3 {
    background: var(--stage-track-3);
}

.rain-track__rank {
    text-align: center;
    font-size: clamp(13px, 1.35vw, 22px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.rain-track__avatar {
    width: clamp(26px, 2.6vw, 40px);
    height: clamp(26px, 2.6vw, 40px);
    border-radius: 50%;
    overflow: hidden;
    border: 1.5px solid var(--stage-border);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(11px, 1vw, 16px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.rain-track__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.rain-track__main {
    display: flex;
    align-items: center;
    gap: clamp(8px, 1.2vw, 16px);
    min-width: 0;
}

.rain-track__name {
    width: clamp(72px, 10vw, 156px);
    font-size: clamp(12px, 1.15vw, 18px);
    font-weight: 700;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    flex-shrink: 0;
}

.rain-track__bar {
    flex: 1;
    height: clamp(8px, 1vh, 14px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
}

.rain-track__bar-fill {
    width: 100%;
    height: 100%;
    border-radius: inherit;
    transform-origin: left center;
    background: var(--stage-bar);
    transition: transform 0.22s ease-out;
}

.rain-track__score {
    display: inline-flex;
    align-items: baseline;
    gap: 4px;
    min-width: 6.5ch;
    justify-content: flex-end;
    font-variant-numeric: tabular-nums;
}

.rain-track__score-num {
    font-size: clamp(14px, 1.5vw, 24px);
    font-weight: 900;
    color: var(--stage-gold-strong);
}

.rain-track__score-unit {
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 600;
    color: var(--stage-text-dim);
}

@keyframes rainFall {
    0% {
        transform: translate3d(0, -10vh, 0) scale(var(--drop-scale, 1)) rotate(0deg);
    }
    100% {
        transform: translate3d(0, 112vh, 0) scale(var(--drop-scale, 1)) rotate(var(--drop-rot, 12deg));
    }
}

@media (prefers-reduced-motion: reduce) {
    .rain-drop {
        animation: none;
        display: none;
    }
    .rain-progress__fill,
    .rain-track__bar-fill {
        transition: none;
    }
}
.rain-track:nth-child(-n+3) .rain-track__score-num { font-size: 3.6vh; }
.rain-track:nth-child(-n+3) .rain-track__name { font-size: 2.8vh; }
.rain-track:nth-child(n+4) .rain-track__avatar { width: 3vh; height: 3vh; }
.rain-track:nth-child(n+4) { opacity: 0.78; }
</style>
