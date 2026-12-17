<template>
    <div
        class="hb-stage"
        :class="[
            `is-${mode}`,
            { 'is-light': isLightTheme, 'is-compact': compact, 'is-blind': isBlindPhase }
        ]"
    >
        <!-- 顶部抬头 -->
        <header v-if="!isBlindPhase" class="hb-head">
            <div class="hb-head__left">
                <span class="hb-mode-pill">心动卡点</span>
                <span class="hb-eyebrow">{{ roundTitle || '13.14秒心动卡点' }}</span>
                <span class="hb-target-pill">目标 {{ formattedTarget }}</span>
            </div>
            <div class="hb-head__right">
                <span v-if="prizeName" class="hb-prize">奖品 · {{ prizeName }}</span>
                <span v-if="mode === 'race' && (phase === 'draining' || phase === 'settling')" class="hb-status-pill">
                    {{ phase === 'settling' ? '正在揭晓精度榜' : '停止定格 · 统计中' }}
                </span>
                <div v-else-if="mode === 'race'" class="hb-timer">
                    <span class="hb-timer__num">{{ remainingSeconds }}</span>
                    <span class="hb-timer__unit">秒</span>
                </div>
            </div>
        </header>

        <!-- ==================== 赛中：复古机械翻页钟 + 金色盲数迷雾 ==================== -->
        <template v-if="mode === 'race'">
            <div class="hb-arena">
                <div class="hb-clock-frame" :class="{ 'is-mist': isBlindPhase }">
                    <!-- 机械翻页数字屏 -->
                    <div v-if="!isBlindPhase" class="hb-digits" :class="{ 'is-faded': isBlindPhase }" aria-live="off">
                        <span class="hb-flip-card">{{ clockParts.secTen }}</span>
                        <span class="hb-flip-card">{{ clockParts.secOne }}</span>
                        <span class="hb-flip-dot">.</span>
                        <span class="hb-flip-card hb-flip-card--ms">{{ clockParts.ms1 }}</span>
                        <span class="hb-flip-card hb-flip-card--ms">{{ clockParts.ms2 }}</span>
                        <span class="hb-flip-card hb-flip-card--ms">{{ clockParts.ms3 }}</span>
                        <span class="hb-flip-unit">s</span>
                    </div>

                    <!-- 金色迷雾盲数态覆盖层 -->
                    <Transition name="mist-fade">
                        <div v-if="isBlindPhase" class="hb-mist-overlay">
                            <div class="hb-pulse-rings" aria-hidden="true">
                                <span class="hb-ring hb-ring--1" />
                                <span class="hb-ring hb-ring--2" />
                                <span class="hb-ring hb-ring--3" />
                            </div>
                            <div class="hb-heart-core" aria-hidden="true">♥</div>
                            <div class="hb-mist-title">盲数心动时刻</div>
                            <div class="hb-mist-target">凭感觉，轻触手机定格</div>
                        </div>
                    </Transition>
                </div>

                <!-- 实时定格人数脉冲条 -->
                <div class="hb-locked-bar">
                    <span class="hb-locked-bar__dot" />
                    <span class="hb-locked-bar__text">
                        已有 <strong>{{ lockedCount }}</strong> 位宾客定格幸福
                    </span>
                    <span v-if="joinedCount > 0" class="hb-locked-bar__sub">
                        参与 {{ joinedCount }} 人
                    </span>
                </div>
            </div>

            <div v-if="!isBlindPhase" class="hb-progress">
                <div class="hb-progress__fill" :style="{ transform: `scaleX(${clampedRatio})` }" />
            </div>
        </template>

        <!-- ==================== 结果：误差精准领奖台 ==================== -->
        <template v-else>
            <div class="hb-result">
                <div class="hb-result__banner">
                    <span class="hb-result__title">
                        {{ winnerRows.length ? '心动卡点精准榜' : '本轮暂无定格成绩' }}
                    </span>
                </div>

                <template v-if="winnerRows.length">
                    <!-- 前三领奖台 -->
                    <div class="hb-podium">
                        <article
                            v-for="item in podiumOrdered"
                            :key="item.guest_key || item.rank"
                            class="hb-podium-slot" :style="{ animationDelay: placeDelay(item.rank) }"
                            :class="`is-rank-${item.rank}`"
                        >
                            <span v-if="item.isWinner || item.isPerfect" class="hb-perfect-badge">{{ item.isWinner ? '获奖' : '分秒不差' }}</span>
                            <div class="hb-podium-slot__avatar">
                                <img
                                    v-if="canRenderImg(item.display_avatar)"
                                    :src="item.display_avatar"
                                    alt=""
                                    @error="markImgFailed(item.display_avatar)"
                                />
                                <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                            </div>
                            <div class="hb-podium-slot__name">{{ item.display_nickname }}</div>
                            <div class="hb-podium-slot__time">{{ formatHeartbeatMs(item.elapsedMs) }}</div>
                            <div class="hb-podium-slot__diff">误差 {{ formatHeartbeatMs(item.diffMs) }}</div>
                            <div class="hb-podium-slot__pedestal">NO.{{ item.rank }}</div>
                        </article>
                    </div>

                    <!-- 第 4 名及以后 -->
                    <div v-if="restWinners.length" class="hb-rest-grid">
                        <div
                            v-for="item in restWinners"
                            :key="item.guest_key || item.rank"
                            class="hb-rest-card" :style="{ animationDelay: placeDelay(item.rank) }"
                        >
                            <span class="hb-rest-card__rank">{{ item.rank }}</span>
                            <div class="hb-rest-card__avatar">
                                <img
                                    v-if="canRenderImg(item.display_avatar)"
                                    :src="item.display_avatar"
                                    alt=""
                                    @error="markImgFailed(item.display_avatar)"
                                />
                                <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                            </div>
                            <div class="hb-rest-card__info">
                                <div class="hb-rest-card__name">
                                    <span>{{ item.display_nickname }}</span>
                                    <span v-if="item.isWinner || item.isPerfect" class="hb-perfect-tag">{{ item.isWinner ? '获奖' : '分秒不差' }}</span>
                                </div>
                                <div class="hb-rest-card__metrics">
                                    <strong>{{ formatHeartbeatMs(item.elapsedMs) }}</strong>
                                    <span>· 误差 {{ formatHeartbeatMs(item.diffMs) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div v-if="additionalWinners.length" class="hb-extra" :style="{ animationDelay: placeDelay(0) }">
                        同获好礼 · {{ additionalWinners.join('　') }}
                    </div>
                </template>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { formatHeartbeatMs } from '~/utils/wedding-screen-protocol'

interface HeartbeatWinnerRow {
    guest_key: string
    rank: number
    display_nickname: string
    display_avatar: string
    elapsedMs: number
    diffMs: number
    isPerfect: boolean
    isWinner: boolean
}

const props = withDefaults(
    defineProps<{
        mode: 'race' | 'result'
        phase: string
        roundTitle: string
        prizeName: string
        gameConfig?: Record<string, unknown> | null
        roundStartMs?: number
        serverNowOffsetMs?: number
        remainingMs?: number
        progressRatio?: number
        lockedCount?: number
        joinedCount?: number
        finalSnapshot?: any
        isLightTheme?: boolean
        compact?: boolean
    }>(),
    {
        gameConfig: null,
        roundStartMs: 0,
        serverNowOffsetMs: 0,
        remainingMs: 0,
        progressRatio: 0,
        lockedCount: 0,
        joinedCount: 0,
        finalSnapshot: null,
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
    return text ? text.slice(0, 1) : '心'
}

const targetMs = computed(() => {
    const raw = Number(props.gameConfig?.target_ms ?? props.finalSnapshot?.game_config?.target_ms ?? 13140)
    return Number.isFinite(raw) ? Math.max(3000, Math.min(60000, Math.round(raw))) : 13140
})

const blindAfterMs = computed(() => {
    const raw = Number(props.gameConfig?.blind_after_ms ?? 3000)
    return Number.isFinite(raw) ? Math.max(1000, Math.min(targetMs.value - 1000, Math.round(raw))) : 3000
})

const formattedTarget = computed(() => formatHeartbeatMs(targetMs.value))

const clampedRatio = computed(() => {
    const n = Number(props.progressRatio)
    return Number.isFinite(n) ? Math.min(1, Math.max(0, n)) : 0
})

const remainingSeconds = computed(() => {
    const ms = Number(props.remainingMs)
    return Number.isFinite(ms) && ms > 0 ? Math.ceil(ms / 1000) : 0
})

// ---------------- 平滑高精度时钟（仅在赛中可见前段跳动） ----------------

const liveElapsedMs = ref(0)
let rafId: number | null = null

function stopRaf() {
    if (rafId !== null && typeof window !== 'undefined') {
        window.cancelAnimationFrame(rafId)
        rafId = null
    }
}

function tickClock() {
    if (props.mode !== 'race') {
        stopRaf()
        return
    }
    const start = Number(props.roundStartMs || 0)
    if (start > 0) {
        const now = Date.now() + Number(props.serverNowOffsetMs || 0)
        liveElapsedMs.value = Math.max(0, Math.round(now - start))
    } else {
        liveElapsedMs.value = 0
    }
    if (typeof window !== 'undefined' && props.phase === 'running' && liveElapsedMs.value < blindAfterMs.value + 500) {
        rafId = window.requestAnimationFrame(tickClock)
    } else {
        rafId = null
    }
}

watch(
    () => [props.mode, props.phase, props.roundStartMs],
    () => {
        stopRaf()
        if (props.mode === 'race' && typeof window !== 'undefined') {
            tickClock()
        }
    },
    { immediate: true }
)

onUnmounted(() => {
    stopRaf()
})

const isBlindPhase = computed(() => {
    if (props.mode !== 'race') return false
    if (props.phase === 'draining' || props.phase === 'settling') return true
    return liveElapsedMs.value >= blindAfterMs.value
})

const clockParts = computed(() => {
    const ms = Math.min(99_999, Math.max(0, Math.round(liveElapsedMs.value)))
    const secs = Math.floor(ms / 1000)
    const rem = ms % 1000
    const secStr = String(secs).padStart(2, '0')
    const msStr = String(rem).padStart(3, '0')
    return {
        secTen: secStr[0] || '0',
        secOne: secStr[1] || '0',
        ms1: msStr[0] || '0',
        ms2: msStr[1] || '0',
        ms3: msStr[2] || '0'
    }
})

// ---------------- 结果榜 ----------------

const winnerRows = computed<HeartbeatWinnerRow[]>(() => {
    const snap = props.finalSnapshot
    const timed = Array.isArray(snap?.top10) ? snap.top10.filter((r: any) => r.detail?.elapsed_ms != null) : []
    const list = timed.length ? timed.slice(0, 5) : snap && Array.isArray(snap.winners) ? snap.winners : []
    return list.map((item: any, idx: number) => {
        const detail = item?.detail && typeof item.detail === 'object' ? item.detail : {}
        const fallbackDiff =
            Number(item?.score) > 0 ? Math.max(0, 1_000_000 - Math.round(Number(item.score))) : 0
        const diffMs =
            detail.diff_ms != null && Number.isFinite(Number(detail.diff_ms))
                ? Math.max(0, Math.round(Number(detail.diff_ms)))
                : fallbackDiff
        const elapsedMs =
            detail.elapsed_ms != null && Number.isFinite(Number(detail.elapsed_ms))
                ? Math.max(0, Math.round(Number(detail.elapsed_ms)))
                : Math.max(0, targetMs.value - diffMs)
        const isPerfect =
            detail.is_perfect !== undefined ? Boolean(detail.is_perfect) : diffMs <= 20
        return {
            guest_key: String(item?.guest_key || item?.openid || `hb_${idx}`),
            rank: timed.length ? idx + 1 : Number(item?.winner_rank_no || item?.rank || item?.raw_rank_no || 0) || idx + 1,
            display_nickname: String(item?.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item?.display_avatar || '').trim(),
            elapsedMs,
            diffMs,
            isWinner: Number(item?.winner_rank_no || 0) > 0,
            isPerfect
        }
    })
})

const elapsedAtMount = computed(() => {
    const start = Number(props.finalSnapshot?.finished_at_ms)
    return start ? Math.max(0, Date.now() + props.serverNowOffsetMs - start) : 0
})
function placeDelay(rank: number) {
    return Math.max(-1000, (Math.min(5, winnerRows.value.length) - rank) * 650 - elapsedAtMount.value) + 'ms'
}
const additionalWinners = computed<string[]>(() => {
    const visible = new Set(winnerRows.value.map(item => item.guest_key))
    return (props.finalSnapshot?.winners || []).filter((item: any) => !visible.has(item.guest_key || item.openid))
        .map((item: any) => item.display_nickname || '幸运宾客')
})

const podiumOrdered = computed(() => {
    const top3 = winnerRows.value.slice(0, 3)
    if (top3.length < 3) return top3
    return [top3[1], top3[0], top3[2]]
})

const restWinners = computed(() => winnerRows.value.slice(3, 12))
</script>

<style scoped>
.hb-stage {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
}

.hb-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.hb-head__left,
.hb-head__right {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.hb-mode-pill,
.hb-target-pill,
.hb-status-pill {
    padding: 4px 12px;
    border-radius: 999px;
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 700;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

.hb-target-pill {
    background: var(--stage-surface-pill);
    font-variant-numeric: tabular-nums;
}

.hb-eyebrow {
    font-size: clamp(15px, 1.8vw, 28px);
    font-weight: 800;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.hb-prize {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
    white-space: nowrap;
}

.hb-timer {
    display: inline-flex;
    align-items: baseline;
    gap: 3px;
    padding: 4px 14px;
    border-radius: 12px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
}

.hb-timer__num {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.hb-timer__unit {
    font-size: clamp(11px, 1vw, 15px);
    color: var(--stage-text-dim);
}

/* ==================== 赛中：机械翻页钟 + 盲数迷雾 ==================== */

.hb-arena {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(16px, 2.6vh, 30px);
}

.hb-clock-frame {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    min-width: min(88%, 820px);
    min-height: clamp(168px, 34vh, 320px);
    padding: clamp(22px, 3.2vw, 48px) clamp(24px, 4vw, 64px);
    border-radius: clamp(20px, 2.2vw, 34px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-border);
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.34), 0 0 42px var(--stage-glow);
    overflow: hidden;
}

.is-light .hb-clock-frame {
    box-shadow: 0 18px 46px rgba(140, 98, 32, 0.18), 0 0 24px var(--stage-glow);
}

.hb-digits {
    display: inline-flex;
    align-items: baseline;
    gap: clamp(6px, 0.9vw, 14px);
    transition: opacity 0.65s ease, filter 0.65s ease, transform 0.65s ease;
}

.hb-digits.is-faded {
    opacity: 0.08;
    filter: blur(18px);
    transform: scale(0.95);
}

.hb-flip-card {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: clamp(54px, 7.6vw, 120px);
    height: clamp(78px, 11.4vw, 174px);
    border-radius: clamp(10px, 1.2vw, 18px);
    background: linear-gradient(180deg, rgba(22, 14, 16, 0.92) 0%, rgba(12, 8, 10, 0.96) 49%, rgba(28, 18, 20, 0.92) 51%, rgba(15, 10, 12, 0.96) 100%);
    border: 1.5px solid var(--stage-border);
    box-shadow: 0 12px 28px rgba(0, 0, 0, 0.36), inset 0 1px 0 rgba(255, 255, 255, 0.12);
    font-size: clamp(46px, 6.8vw, 110px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
    text-shadow: 0 4px 20px var(--stage-glow);
}

.is-light .hb-flip-card {
    background: linear-gradient(180deg, #fffdf8 0%, #f5ead5 49%, #efe1c4 51%, #faf1de 100%);
    box-shadow: 0 10px 24px rgba(140, 98, 32, 0.16), inset 0 1px 0 rgba(255, 255, 255, 0.9);
}

.hb-flip-card::after {
    content: '';
    position: absolute;
    left: 4px;
    right: 4px;
    top: 50%;
    height: 1px;
    background: rgba(0, 0, 0, 0.35);
}

.is-light .hb-flip-card::after {
    background: rgba(140, 98, 32, 0.25);
}

.hb-flip-card--ms {
    width: clamp(44px, 6vw, 94px);
    height: clamp(66px, 9.4vw, 142px);
    font-size: clamp(36px, 5.2vw, 84px);
    color: var(--stage-gold);
}

.hb-flip-dot {
    font-size: clamp(40px, 5.5vw, 88px);
    font-weight: 900;
    color: var(--stage-gold-strong);
    line-height: 1;
}

.hb-flip-unit {
    font-size: clamp(24px, 2.8vw, 44px);
    font-weight: 700;
    color: var(--stage-gold);
    margin-left: 4px;
}

.hb-mist-overlay {
    position: absolute;
    inset: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(8px, 1.2vh, 14px);
    background: radial-gradient(circle at 50% 45%, var(--stage-gold-soft) 0%, var(--stage-surface-card) 74%);
    backdrop-filter: blur(10px);
}

.hb-pulse-rings {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    pointer-events: none;
}

.hb-ring {
    position: absolute;
    border-radius: 50%;
    border: 1.5px solid var(--stage-gold);
    opacity: 0;
    animation: heartWave 2.4s ease-out infinite;
}

.hb-ring--1 {
    width: 110px;
    height: 110px;
}
.hb-ring--2 {
    width: 110px;
    height: 110px;
    animation-delay: 0.8s;
}
.hb-ring--3 {
    width: 110px;
    height: 110px;
    animation-delay: 1.6s;
}

.hb-heart-core {
    position: relative;
    z-index: 2;
    font-size: clamp(44px, 5.4vw, 82px);
    line-height: 1;
    color: var(--stage-gold-strong);
    text-shadow: 0 0 32px var(--stage-glow);
    animation: heartBeat 1.15s ease-in-out infinite;
}

.hb-mist-title {
    position: relative;
    z-index: 2;
    font-size: clamp(22px, 2.8vw, 42px);
    font-weight: 900;
    letter-spacing: 0.12em;
    color: var(--stage-text);
}

.hb-mist-target {
    position: relative;
    z-index: 2;
    padding: 5px 16px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(13px, 1.3vw, 20px);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.hb-locked-bar {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: clamp(8px, 1vh, 12px) clamp(18px, 2.2vw, 30px);
    border-radius: 999px;
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-border);
    font-size: clamp(14px, 1.5vw, 24px);
    color: var(--stage-text);
}

.hb-locked-bar strong {
    font-size: 1.25em;
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.hb-locked-bar__dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--stage-gold-strong);
    box-shadow: 0 0 12px var(--stage-gold-strong);
}

.hb-locked-bar__sub {
    padding-left: 10px;
    border-left: 1px solid var(--stage-border);
    font-size: 0.8em;
    color: var(--stage-text-dim);
}

.hb-progress {
    height: clamp(6px, 0.7vh, 10px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
    flex-shrink: 0;
}

.hb-progress__fill {
    width: 100%;
    height: 100%;
    transform-origin: left center;
    background: var(--stage-bar);
    transition: transform 0.14s linear;
}

/* ==================== 结果：精准领奖台 ==================== */

.hb-result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(12px, 1.8vh, 22px);
}

.hb-result__title {
    font-size: clamp(22px, 2.6vw, 40px);
    font-weight: 900;
    letter-spacing: 0.08em;
    color: var(--stage-gold-strong);
}

.hb-podium {
    width: 100%;
    max-width: 980px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(160px, 22vw, 280px), 1fr));
    align-items: end;
    gap: clamp(12px, 1.8vw, 24px);
}

.hb-podium-slot {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(6px, 0.9vh, 10px);
    padding: clamp(16px, 2vw, 28px) clamp(12px, 1.5vw, 20px) 0;
    border-radius: clamp(16px, 1.6vw, 24px);
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-border);
    overflow: hidden;
}

.hb-podium-slot.is-rank-1 {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 18px 46px rgba(0, 0, 0, 0.3), 0 0 36px var(--stage-glow);
    padding-top: clamp(22px, 2.6vw, 36px);
}

.hb-perfect-badge {
    padding: 3px 10px;
    border-radius: 999px;
    background: linear-gradient(135deg, #ffe59e 0%, #e0a63b 100%);
    color: #3a1900;
    font-size: clamp(10px, 0.95vw, 13px);
    font-weight: 900;
    letter-spacing: 0.06em;
}

.hb-podium-slot__avatar {
    width: clamp(56px, 6.4vw, 96px);
    height: clamp(56px, 6.4vw, 96px);
    border-radius: 50%;
    overflow: hidden;
    border: 3px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(22px, 2.4vw, 36px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.hb-podium-slot__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.hb-podium-slot__name {
    font-size: clamp(15px, 1.6vw, 24px);
    font-weight: 800;
    color: var(--stage-text);
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.hb-podium-slot__time {
    font-size: clamp(20px, 2.4vw, 36px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.hb-podium-slot__diff {
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--stage-text-dim);
}

.hb-podium-slot__pedestal {
    width: 100%;
    margin-top: 6px;
    padding: clamp(6px, 0.9vh, 12px) 0;
    text-align: center;
    background: var(--stage-gold-soft);
    border-top: 1px solid var(--stage-border);
    font-size: clamp(12px, 1.2vw, 18px);
    font-weight: 900;
    color: var(--stage-gold-strong);
}

.hb-rest-grid {
    width: 100%;
    max-width: 1040px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(200px, 26vw, 300px), 1fr));
    gap: clamp(8px, 1vw, 14px);
}

.hb-rest-card {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 12px;
    border-radius: 12px;
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border-subtle);
}

.hb-rest-card__rank {
    width: 24px;
    text-align: center;
    font-size: clamp(13px, 1.2vw, 18px);
    font-weight: 900;
    color: var(--stage-gold-strong);
}

.hb-rest-card__avatar {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    overflow: hidden;
    border: 1.5px solid var(--stage-border);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
    font-weight: 700;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.hb-rest-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.hb-rest-card__info {
    min-width: 0;
    flex: 1;
}

.hb-rest-card__name {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: clamp(12px, 1.1vw, 16px);
    font-weight: 700;
    color: var(--stage-text);
}

.hb-perfect-tag {
    padding: 1px 6px;
    border-radius: 999px;
    background: linear-gradient(135deg, #ffe59e 0%, #e0a63b 100%);
    color: #3a1900;
    font-size: 10px;
    font-weight: 800;
}

.hb-rest-card__metrics {
    font-size: clamp(11px, 0.95vw, 14px);
    font-variant-numeric: tabular-nums;
    color: var(--stage-text-dim);
}

.hb-rest-card__metrics strong {
    color: var(--stage-gold-strong);
}

.mist-fade-enter-active,
.mist-fade-leave-active {
    transition: opacity 0.6s ease;
}

.mist-fade-enter-from,
.mist-fade-leave-to {
    opacity: 0;
}

@keyframes heartBeat {
    0%,
    100% {
        transform: scale(1);
    }
    20% {
        transform: scale(1.16);
    }
    40% {
        transform: scale(0.98);
    }
    60% {
        transform: scale(1.1);
    }
}

@keyframes heartWave {
    0% {
        transform: scale(0.8);
        opacity: 0.65;
    }
    100% {
        transform: scale(3.2);
        opacity: 0;
    }
}

@media (prefers-reduced-motion: reduce) {
    .hb-ring,
    .hb-heart-core {
        animation: none;
    }
    .hb-digits,
    .hb-progress__fill {
        transition: none;
    }
}
.is-blind .hb-ring,.is-blind .hb-heart-core,.is-blind .hb-locked-bar__dot { animation:none; }
.hb-extra { font-size:clamp(16px,1.5vw,32px); line-height:1.55; text-align:center; text-wrap:balance; }
.hb-result .hb-podium-slot,.hb-result .hb-rest-card,.hb-extra { animation:reveal-place .58s both; }
@media (prefers-reduced-motion: reduce) {
    .hb-result .hb-podium-slot,.hb-result .hb-rest-card,.hb-extra { animation-name:none; }
}
@keyframes reveal-place { from { opacity:0; filter:blur(10px); transform:translateY(20px); } }
</style>
