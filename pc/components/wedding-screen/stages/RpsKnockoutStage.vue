<template>
    <div
        class="rps-stage"
        :class="[
            `is-${mode}`,
            { 'is-light': isLightTheme, 'is-compact': compact }
        ]"
    >
        <!-- 顶部战场状态栏 -->
        <header class="rps-head">
            <div class="rps-head__left">
                <span class="rps-round-pill">第 {{ Math.max(1, subRoundNo) }} 局</span>
                <span class="rps-eyebrow">{{ roundTitle || '全场猜拳 · 挑战新人' }}</span>
                <span class="rps-rule-pill">{{ advanceRuleLabel }}</span>
            </div>

            <div class="rps-head__right">
                <div v-if="mode === 'race'" class="rps-survivor-meter">
                    <span class="rps-survivor-meter__label">幸存人数</span>
                    <span v-if="prevSurvivorCount > 0 && prevSurvivorCount !== survivorCount" class="rps-survivor-meter__prev">
                        {{ prevSurvivorCount }} →
                    </span>
                    <span class="rps-survivor-meter__num">{{ survivorCount }}</span>
                </div>
                <span v-if="prizeName" class="rps-prize">奖品 · {{ prizeName }}</span>
            </div>
        </header>

        <!-- ==================== 赛中：盲选 / 等新人出招 / 开牌揭晓 ==================== -->
        <template v-if="mode === 'race'">
            <div class="rps-arena">
                <!-- 1. 手机盲选倒计时 -->
                <div v-if="effectiveSubPhase === 'choosing'" class="rps-choosing">
                    <div class="rps-countdown-orb" :class="{ 'is-urgent': choiceRemainingSec <= 3 }">
                        <span class="rps-countdown-orb__num">{{ choiceRemainingSec }}</span>
                        <span class="rps-countdown-orb__unit">秒</span>
                    </div>
                    <div class="rps-choosing__title">手机盲选石头 · 剪刀 · 布</div>
                    <div v-if="hostMoveLocked" class="rps-locked-pill" role="status">
                        <span class="rps-locked-pill__dot" aria-hidden="true" />
                        <span>新人已暗中锁定出招 · 倒计时结束同步开牌</span>
                    </div>
                    <div class="rps-move-trio" aria-hidden="true">
                        <span class="rps-move-chip">⬡ 石头</span>
                        <span class="rps-move-chip">✂︎ 剪刀</span>
                        <span class="rps-move-chip">▤ 布</span>
                    </div>
                    <div class="rps-choosing__progress">
                        已锁定出招 <strong>{{ choiceCount }}</strong> / {{ survivorCount }} 人
                    </div>
                </div>

                <!-- 2. 等待新人上台出招 -->
                <div v-else-if="effectiveSubPhase === 'awaiting_host'" class="rps-awaiting">
                    <div class="rps-awaiting__aura" aria-hidden="true" />
                    <div class="rps-awaiting__icons" aria-hidden="true">
                        <span>⬡</span>
                        <span>✂︎</span>
                        <span>▤</span>
                    </div>
                    <div class="rps-awaiting__title">
                        {{ hostMoveLocked ? '新人出招即将揭晓！' : '等待新人上台出招！' }}
                    </div>
                    <div class="rps-awaiting__sub">
                        全员手势已锁定 · {{ survivorCount }} 位幸存者屏息以待
                    </div>
                </div>

                <!-- 3. 新人开牌揭晓 + 防全灭复活特效 -->
                <div v-else class="rps-reveal">
                    <Transition name="revive-pop">
                        <div v-if="isRevived" class="rps-revive-banner" role="status" aria-live="polite">
                            <span class="rps-revive-banner__star">✦</span>
                            <span>新人太强全军覆没 · 全员复活重来！</span>
                            <span class="rps-revive-banner__star">✦</span>
                        </div>
                    </Transition>

                    <div class="rps-reveal__body">
                        <div class="rps-host-card">
                            <span class="rps-host-card__tag">新人大魔王出招</span>
                            <div class="rps-host-card__icon">{{ hostMoveView.icon }}</div>
                            <div class="rps-host-card__label">{{ hostMoveView.label }}</div>
                        </div>

                        <div class="rps-stats-card">
                            <div class="rps-stat-row">
                                <div class="rps-stat-row__head">
                                    <span class="rps-stat-row__name is-win">晋级幸存</span>
                                    <strong class="rps-stat-row__val is-win">{{ revealSurvivorCount }} 人</strong>
                                </div>
                                <div class="rps-stat-bar">
                                    <div
                                        class="rps-stat-bar__fill is-win"
                                        :style="{ transform: `scaleX(${advanceRatio})` }"
                                    />
                                </div>
                            </div>

                            <div class="rps-stat-row">
                                <div class="rps-stat-row__head">
                                    <span class="rps-stat-row__name is-out">本局淘汰</span>
                                    <strong class="rps-stat-row__val is-out">{{ revealEliminatedCount }} 人</strong>
                                </div>
                                <div class="rps-stat-bar">
                                    <div
                                        class="rps-stat-bar__fill is-out"
                                        :style="{ transform: `scaleX(${eliminatedRatio})` }"
                                    />
                                </div>
                            </div>

                            <div class="rps-breakdown">
                                <span class="rps-breakdown__chip">⬡ 石头 {{ moveCounts.rock }}</span>
                                <span class="rps-breakdown__chip">✂︎ 剪刀 {{ moveCounts.scissors }}</span>
                                <span class="rps-breakdown__chip">▤ 布 {{ moveCounts.paper }}</span>
                                <span v-if="moveCounts.timeout > 0" class="rps-breakdown__chip is-timeout">
                                    超时 {{ moveCounts.timeout }}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 底部观战席加油弹幕条 -->
            <div class="rps-cheer-lane">
                <Transition name="cheer-slide">
                    <div v-if="latestCheer" :key="latestCheer.id" class="rps-cheer-pill" role="status">
                        <div class="rps-cheer-pill__avatar">
                            <img
                                v-if="canRenderImg(latestCheer.display_avatar)"
                                :src="latestCheer.display_avatar"
                                alt=""
                                @error="markImgFailed(latestCheer.display_avatar)"
                            />
                            <span v-else>{{ avatarInitial(latestCheer.display_nickname) }}</span>
                        </div>
                        <span class="rps-cheer-pill__name">{{ latestCheer.display_nickname }}</span>
                        <span class="rps-cheer-pill__text">{{ latestCheer.phrase }}</span>
                    </div>
                </Transition>
            </div>
        </template>

        <!-- ==================== 结果：终极幸存王者加冕榜 ==================== -->
        <template v-else>
            <div class="rps-result">
                <div class="rps-result__head">
                    <span class="rps-result__crown">✦</span>
                    <span class="rps-result__title">
                        {{ championRows.length ? '终极幸存王者加冕' : '本轮暂无幸存王者' }}
                    </span>
                    <span v-if="subRoundsPlayed > 0" class="rps-result__meta">
                        历经 {{ subRoundsPlayed }} 局巅峰对决
                    </span>
                </div>

                <div
                    v-if="championRows.length"
                    class="rps-champions"
                    :class="{ 'is-single': championRows.length === 1 }"
                >
                    <article
                        v-for="(item, idx) in championRows"
                        :key="item.guest_key || idx"
                        class="rps-champ-card"
                        :style="{ animationDelay: `${Math.min(idx, 10) * 75}ms` }"
                    >
                        <span class="rps-champ-card__rank">NO.{{ item.rank }}</span>
                        <div class="rps-champ-card__avatar">
                            <img
                                v-if="canRenderImg(item.display_avatar)"
                                :src="item.display_avatar"
                                alt=""
                                @error="markImgFailed(item.display_avatar)"
                            />
                            <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                        </div>
                        <div class="rps-champ-card__name">{{ item.display_nickname }}</div>
                        <div class="rps-champ-card__meta">
                            <span>存活 {{ item.survivedRounds }} 局</span>
                            <span v-if="item.lastMoveLabel">· {{ item.lastMoveIcon }} {{ item.lastMoveLabel }}</span>
                        </div>
                        <div v-if="item.prizeName || prizeName" class="rps-champ-card__prize">
                            {{ item.prizeName || prizeName }}
                        </div>
                    </article>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { formatRpsMove, type RpsCheerNotice } from '~/utils/wedding-screen-protocol'

interface RpsChampionRow {
    guest_key: string
    rank: number
    display_nickname: string
    display_avatar: string
    survivedRounds: number
    lastMoveIcon: string
    lastMoveLabel: string
    prizeName: string
}

const props = withDefaults(
    defineProps<{
        mode: 'race' | 'result'
        phase: string
        roundTitle: string
        prizeName: string
        gameConfig?: Record<string, unknown> | null
        gameState?: Record<string, unknown> | null
        finalSnapshot?: any
        nowMs?: number
        latestCheer?: RpsCheerNotice | null
        isLightTheme?: boolean
        compact?: boolean
    }>(),
    {
        gameConfig: null,
        gameState: null,
        finalSnapshot: null,
        nowMs: 0,
        latestCheer: null,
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
    return text ? text.slice(0, 1) : '王'
}

const stateObj = computed<Record<string, any>>(() =>
    props.gameState && typeof props.gameState === 'object' ? (props.gameState as Record<string, any>) : {}
)

const advanceRuleLabel = computed(() =>
    String(props.gameConfig?.advance_rule || 'win_or_draw') === 'win_only' ? '仅赢晋级' : '赢或平晋级'
)

const subRoundNo = computed(() => Math.max(0, Number(stateObj.value.sub_round_no || 0)))
const survivorCount = computed(() => Math.max(0, Number(stateObj.value.survivor_count || 0)))
const choiceCount = computed(() => Math.max(0, Number(stateObj.value.choice_count || 0)))
const choiceEndMs = computed(() => Math.max(0, Number(stateObj.value.choice_end_ms || 0)))
const hostMoveLocked = computed(() => Boolean(stateObj.value.host_move_locked))

const lastResult = computed<Record<string, any> | null>(() =>
    stateObj.value.last_result && typeof stateObj.value.last_result === 'object'
        ? stateObj.value.last_result
        : null
)

const prevSurvivorCount = computed(() => {
    const fromLast = Number(lastResult.value?.prev_survivor_count || 0)
    if (fromLast > 0) return fromLast
    return Math.max(0, Number(stateObj.value.initial_count || 0))
})

const choiceRemainingSec = computed(() => {
    if (choiceEndMs.value <= 0) return 0
    const now = Number(props.nowMs || 0) || Date.now()
    const rem = choiceEndMs.value - now
    return rem > 0 ? Math.ceil(rem / 1000) : 0
})

const effectiveSubPhase = computed<'choosing' | 'awaiting_host' | 'revealing'>(() => {
    const raw = String(stateObj.value.sub_phase || 'choosing').toLowerCase()
    if (raw === 'revealing' || raw === 'finished') return 'revealing'
    if (raw === 'awaiting_host') return 'awaiting_host'
    if (raw === 'choosing' && choiceEndMs.value > 0 && choiceRemainingSec.value <= 0) {
        return 'awaiting_host'
    }
    return 'choosing'
})

const isRevived = computed(() => Boolean(lastResult.value?.revived))

const hostMoveView = computed(() =>
    formatRpsMove(String(lastResult.value?.host_move || stateObj.value.host_move || ''))
)

const revealSurvivorCount = computed(() =>
    Math.max(0, Number(lastResult.value?.survivor_count ?? survivorCount.value))
)
const revealEliminatedCount = computed(() =>
    Math.max(0, Number(lastResult.value?.eliminated_count ?? 0))
)

const revealTotalBase = computed(() =>
    Math.max(1, Number(lastResult.value?.prev_survivor_count || revealSurvivorCount.value + revealEliminatedCount.value))
)

const advanceRatio = computed(() => Math.min(1, Math.max(0.04, revealSurvivorCount.value / revealTotalBase.value)))
const eliminatedRatio = computed(() =>
    revealEliminatedCount.value <= 0 ? 0.02 : Math.min(1, Math.max(0.04, revealEliminatedCount.value / revealTotalBase.value))
)

const moveCounts = computed(() => {
    const mc = lastResult.value?.move_counts && typeof lastResult.value.move_counts === 'object'
        ? lastResult.value.move_counts
        : {}
    return {
        rock: Math.max(0, Number(mc.rock || 0)),
        paper: Math.max(0, Number(mc.paper || 0)),
        scissors: Math.max(0, Number(mc.scissors || 0)),
        timeout: Math.max(0, Number(mc.timeout || 0))
    }
})

// ---------------- 终局幸存王者 ----------------

const subRoundsPlayed = computed(() =>
    Math.max(0, Number(props.finalSnapshot?.sub_rounds_played ?? subRoundNo.value))
)

const championRows = computed<RpsChampionRow[]>(() => {
    const snap = props.finalSnapshot
    const list = snap && Array.isArray(snap.winners) ? snap.winners : []
    return list.map((item: any, idx: number) => {
        const detail = item?.detail && typeof item.detail === 'object' ? item.detail : {}
        const lastMove = String(detail.last_move || '')
        const mv = lastMove ? formatRpsMove(lastMove) : null
        return {
            guest_key: String(item?.guest_key || item?.openid || `rps_${idx}`),
            rank: Number(item?.winner_rank_no || item?.rank || item?.raw_rank_no || 0) || idx + 1,
            display_nickname: String(item?.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item?.display_avatar || '').trim(),
            survivedRounds: Math.max(0, Number(detail.survived_rounds ?? subRoundsPlayed.value)),
            lastMoveIcon: mv ? mv.icon : '',
            lastMoveLabel: mv ? mv.label : '',
            prizeName: String(item?.prize_name || '').trim()
        }
    })
})
</script>

<style scoped>
.rps-stage {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
}

.rps-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.rps-head__left,
.rps-head__right {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.rps-round-pill {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 800;
    white-space: nowrap;
}

.rps-eyebrow {
    font-size: clamp(15px, 1.8vw, 28px);
    font-weight: 800;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.rps-rule-pill,
.rps-prize {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 600;
    white-space: nowrap;
}

.rps-survivor-meter {
    display: inline-flex;
    align-items: baseline;
    gap: 8px;
    padding: 5px 16px;
    border-radius: 999px;
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-gold);
}

.rps-survivor-meter__label {
    font-size: clamp(11px, 0.95vw, 14px);
    color: var(--stage-text-dim);
}

.rps-survivor-meter__prev {
    font-size: clamp(14px, 1.4vw, 22px);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: var(--stage-text-dim);
}

.rps-survivor-meter__num {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

/* ==================== 赛中主舞台 ==================== */

.rps-arena {
    flex: 1;
    min-height: 0;
    display: flex;
    align-items: center;
    justify-content: center;
}

.rps-choosing,
.rps-awaiting {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(12px, 2vh, 22px);
    padding: clamp(22px, 3vw, 44px) clamp(28px, 4vw, 64px);
    border-radius: clamp(20px, 2.2vw, 32px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-border);
    box-shadow: 0 22px 60px rgba(0, 0, 0, 0.3), 0 0 42px var(--stage-glow);
    text-align: center;
}

.is-light .rps-choosing,
.is-light .rps-awaiting {
    box-shadow: 0 16px 42px rgba(140, 98, 32, 0.16);
}

.rps-countdown-orb {
    width: clamp(92px, 11vw, 168px);
    height: clamp(92px, 11vw, 168px);
    border-radius: 50%;
    border: 4px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    box-shadow: 0 0 36px var(--stage-glow);
    display: flex;
    align-items: baseline;
    justify-content: center;
    gap: 2px;
    padding-top: clamp(22px, 2.8vw, 42px);
    box-sizing: border-box;
}

.rps-countdown-orb__num {
    font-size: clamp(42px, 5.4vw, 84px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
}

.rps-countdown-orb__unit {
    font-size: clamp(14px, 1.4vw, 22px);
    font-weight: 700;
    color: var(--stage-gold);
}

.rps-countdown-orb.is-urgent {
    border-color: #fb7185;
    box-shadow: 0 0 42px rgba(251, 113, 133, 0.52);
}

.rps-locked-pill {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: clamp(6px, 0.9vh, 10px) clamp(16px, 2vw, 26px);
    border-radius: 999px;
    background: linear-gradient(135deg, rgba(243, 212, 138, 0.24) 0%, rgba(210, 152, 62, 0.16) 100%);
    border: 1.5px solid var(--stage-gold-strong);
    box-shadow: 0 0 26px var(--stage-glow);
    color: var(--stage-gold-strong);
    font-size: clamp(13px, 1.35vw, 22px);
    font-weight: 800;
    letter-spacing: 0.04em;
}

.rps-locked-pill__dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: var(--stage-gold-strong);
    box-shadow: 0 0 12px var(--stage-gold-strong);
    flex-shrink: 0;
}

.rps-choosing__title,
.rps-awaiting__title {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 900;
    letter-spacing: 0.06em;
    color: var(--stage-text);
}

.rps-move-trio {
    display: flex;
    align-items: center;
    gap: clamp(10px, 1.6vw, 22px);
}

.rps-move-chip {
    padding: clamp(8px, 1vh, 12px) clamp(14px, 1.8vw, 24px);
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(15px, 1.6vw, 26px);
    font-weight: 800;
}

.rps-choosing__progress,
.rps-awaiting__sub {
    font-size: clamp(13px, 1.3vw, 20px);
    color: var(--stage-text-dim);
}

.rps-choosing__progress strong {
    color: var(--stage-gold-strong);
    font-variant-numeric: tabular-nums;
}

.rps-awaiting__aura {
    position: absolute;
    inset: -12px;
    border-radius: inherit;
    border: 1.5px solid var(--stage-gold);
    opacity: 0.45;
    animation: auraPulse 1.5s ease-in-out infinite;
    pointer-events: none;
}

.rps-awaiting__icons {
    display: flex;
    gap: clamp(18px, 2.6vw, 38px);
    font-size: clamp(42px, 5.2vw, 80px);
    animation: iconBounce 1.4s ease-in-out infinite;
}

/* ---------------- 开牌揭晓 + 防全灭复活横幅 ---------------- */

.rps-reveal {
    width: 100%;
    max-width: 1040px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(12px, 1.8vh, 22px);
}

.rps-revive-banner {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: clamp(8px, 1.1vh, 14px) clamp(20px, 2.6vw, 36px);
    border-radius: 999px;
    background: linear-gradient(135deg, #dc2626 0%, #b45309 100%);
    border: 2px solid #ffe18f;
    box-shadow: 0 12px 36px rgba(220, 38, 38, 0.42), 0 0 32px rgba(255, 225, 143, 0.55);
    color: #fff9ec;
    font-size: clamp(16px, 1.9vw, 30px);
    font-weight: 900;
    letter-spacing: 0.06em;
}

.rps-revive-banner__star {
    color: #ffe18f;
}

.rps-reveal__body {
    width: 100%;
    display: grid;
    grid-template-columns: minmax(0, 0.85fr) minmax(0, 1.15fr);
    gap: clamp(14px, 2vw, 28px);
    align-items: stretch;
}

.rps-host-card,
.rps-stats-card {
    border-radius: clamp(16px, 1.8vw, 26px);
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-border);
    padding: clamp(18px, 2.4vw, 32px);
    display: flex;
    flex-direction: column;
    justify-content: center;
}

.rps-host-card {
    align-items: center;
    gap: clamp(8px, 1.2vh, 14px);
    border-color: var(--stage-gold);
    box-shadow: 0 0 36px var(--stage-glow);
}

.rps-host-card__tag {
    padding: 3px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 700;
}

.rps-host-card__icon {
    font-size: clamp(64px, 8vw, 128px);
    line-height: 1;
}

.rps-host-card__label {
    font-size: clamp(22px, 2.6vw, 40px);
    font-weight: 900;
    color: var(--stage-gold-strong);
}

.rps-stats-card {
    gap: clamp(14px, 2vh, 22px);
}

.rps-stat-row {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.rps-stat-row__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}

.rps-stat-row__name {
    font-size: clamp(14px, 1.4vw, 22px);
    font-weight: 700;
}

.rps-stat-row__val {
    font-size: clamp(20px, 2.3vw, 34px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
}

.is-win {
    color: #34d399;
}

.is-light .is-win {
    color: #047857;
}

.is-out {
    color: #fb7185;
}

.is-light .is-out {
    color: #be123c;
}

.rps-stat-bar {
    height: clamp(12px, 1.5vh, 20px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
}

.rps-stat-bar__fill {
    width: 100%;
    height: 100%;
    border-radius: inherit;
    transform-origin: left center;
    transition: transform 0.45s cubic-bezier(0.22, 1, 0.36, 1);
}

.rps-stat-bar__fill.is-win {
    background: linear-gradient(90deg, #10b981 0%, #fbbf24 100%);
}

.rps-stat-bar__fill.is-out {
    background: linear-gradient(90deg, #f43f5e 0%, #fb923c 100%);
}

.rps-breakdown {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding-top: 6px;
    border-top: 1px dashed var(--stage-border-subtle);
}

.rps-breakdown__chip {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border-subtle);
    color: var(--stage-text);
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}

.rps-breakdown__chip.is-timeout {
    color: var(--stage-text-dim);
}

/* ---------------- 底部观战席加油弹幕 ---------------- */

.rps-cheer-lane {
    height: clamp(36px, 5vh, 52px);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.rps-cheer-pill {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 5px 16px 5px 6px;
    border-radius: 999px;
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-border);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.22);
    max-width: min(88%, 620px);
}

.rps-cheer-pill__avatar {
    width: clamp(24px, 2.4vw, 34px);
    height: clamp(24px, 2.4vw, 34px);
    border-radius: 50%;
    overflow: hidden;
    border: 1.5px solid var(--stage-gold);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 800;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.rps-cheer-pill__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.rps-cheer-pill__name {
    font-size: clamp(12px, 1.1vw, 16px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

.rps-cheer-pill__text {
    font-size: clamp(12px, 1.15vw, 17px);
    font-weight: 600;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* ==================== 结果：王者加冕 ==================== */

.rps-result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(16px, 2.4vh, 28px);
}

.rps-result__head {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
}

.rps-result__crown {
    font-size: clamp(32px, 3.8vw, 56px);
    line-height: 1;
}

.rps-result__title {
    font-size: clamp(24px, 3vw, 46px);
    font-weight: 900;
    letter-spacing: 0.08em;
    color: var(--stage-gold-strong);
}

.rps-result__meta {
    font-size: clamp(12px, 1.15vw, 18px);
    color: var(--stage-text-dim);
}

.rps-champions {
    width: 100%;
    max-width: 1020px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(160px, 20vw, 250px), 1fr));
    gap: clamp(12px, 1.8vw, 24px);
}

.rps-champions.is-single {
    max-width: 440px;
}

.rps-champ-card {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(8px, 1.2vh, 14px);
    padding: clamp(20px, 2.5vw, 34px) clamp(14px, 1.8vw, 24px);
    border-radius: clamp(16px, 1.8vw, 26px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-gold);
    box-shadow: 0 18px 46px rgba(0, 0, 0, 0.28), 0 0 32px var(--stage-glow);
    animation: cardRise 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.rps-champ-card__rank {
    position: absolute;
    top: 12px;
    left: 12px;
    padding: 2px 9px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: 12px;
    font-weight: 800;
}

.rps-champ-card__avatar {
    width: clamp(68px, 7.6vw, 114px);
    height: clamp(68px, 7.6vw, 114px);
    border-radius: 50%;
    overflow: hidden;
    border: 3px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(26px, 2.8vw, 44px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.rps-champ-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.rps-champ-card__name {
    font-size: clamp(18px, 2vw, 30px);
    font-weight: 800;
    color: var(--stage-text);
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.rps-champ-card__meta {
    font-size: clamp(12px, 1.15vw, 17px);
    font-weight: 600;
    color: var(--stage-text-dim);
}

.rps-champ-card__prize {
    padding: 4px 14px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 700;
}

.revive-pop-enter-active,
.revive-pop-leave-active,
.cheer-slide-enter-active,
.cheer-slide-leave-active {
    transition: opacity 0.3s ease, transform 0.3s cubic-bezier(0.22, 1, 0.36, 1);
}

.revive-pop-enter-from,
.revive-pop-leave-to {
    opacity: 0;
    transform: scale(0.88);
}

.cheer-slide-enter-from,
.cheer-slide-leave-to {
    opacity: 0;
    transform: translateY(12px);
}

@keyframes auraPulse {
    0%,
    100% {
        opacity: 0.28;
        transform: scale(1);
    }
    50% {
        opacity: 0.65;
        transform: scale(1.03);
    }
}

@keyframes iconBounce {
    0%,
    100% {
        transform: translateY(0);
    }
    50% {
        transform: translateY(-8px);
    }
}

@keyframes cardRise {
    from {
        opacity: 0;
        transform: translateY(16px) scale(0.95);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .rps-awaiting__aura,
    .rps-awaiting__icons,
    .rps-champ-card {
        animation: none;
    }
    .rps-stat-bar__fill {
        transition: none;
    }
}
</style>
