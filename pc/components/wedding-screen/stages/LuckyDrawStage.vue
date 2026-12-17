<template>
    <div
        class="lucky-stage"
        :class="[
            `is-${drawMode}`,
            `is-${mode}`,
            { 'is-light': isLightTheme, 'is-compact': compact }
        ]"
    >
        <!-- 顶部轮次与奖项抬头 -->
        <header class="lucky-head">
            <div class="lucky-head__left">
                <span class="lucky-mode-pill">{{ drawModeLabel }}</span>
                <span class="lucky-eyebrow">{{ roundTitle || '大屏星河抽奖' }}</span>
            </div>
            <div v-if="prizeName" class="lucky-prize">奖品 · {{ prizeName }}</div>
        </header>

        <!-- ==================== 模式 1：头像星河 ==================== -->
        <template v-if="drawMode === 'avatar_galaxy'">
            <!-- 滚屏抽选态 -->
            <div v-if="mode === 'rolling'" class="galaxy-rolling">
                <div class="galaxy-orbit" aria-hidden="true">
                    <span class="galaxy-orbit__ring galaxy-orbit__ring--outer" />
                    <span class="galaxy-orbit__ring galaxy-orbit__ring--mid" />
                    <span class="galaxy-orbit__ring galaxy-orbit__ring--inner" />
                    <span
                        v-for="node in orbitNodes"
                        :key="node.key"
                        class="galaxy-node"
                        :class="{ 'is-hot': node.isHot }"
                        :style="node.style"
                    >
                        <img
                            v-if="canRenderImg(node.avatar)"
                            :src="node.avatar"
                            alt=""
                            @error="markImgFailed(node.avatar)"
                        />
                        <span v-else>{{ avatarInitial(node.nickname) }}</span>
                    </span>
                </div>

                <div class="galaxy-spotlight">
                    <div class="galaxy-spotlight__halo" aria-hidden="true" />
                    <div class="galaxy-spotlight__avatar">
                        <img
                            v-if="spotlightCandidate && canRenderImg(spotlightCandidate.display_avatar)"
                            :src="spotlightCandidate.display_avatar"
                            alt=""
                            @error="markImgFailed(spotlightCandidate.display_avatar)"
                        />
                        <span v-else class="galaxy-spotlight__initial">
                            {{ spotlightCandidate ? avatarInitial(spotlightCandidate.display_nickname) : '★' }}
                        </span>
                    </div>
                    <div class="galaxy-spotlight__name">
                        {{ spotlightCandidate ? spotlightCandidate.display_nickname : '星河聚福中' }}
                    </div>
                    <div class="galaxy-spotlight__tag">
                        <span class="pulse-dot" />
                        <span>星河滚屏 · 候选中 {{ candidateCount }} 位宾客</span>
                    </div>
                </div>
            </div>

            <!-- 揭晓结果态 -->
            <div v-else class="galaxy-result">
                <div class="result-banner">
                    <span class="result-banner__title">
                        {{ winnerRows.length ? '恭喜中奖幸运星' : '本轮暂无中奖宾客' }}
                    </span>
                </div>

                <div v-if="winnerRows.length === 1" class="hero-winner" :style="{ animationDelay: revealDelay(0) }">
                    <div class="hero-winner__rays" aria-hidden="true" />
                    <div class="hero-winner__avatar">
                        <img
                            v-if="canRenderImg(winnerRows[0].display_avatar)"
                            :src="winnerRows[0].display_avatar"
                            alt=""
                            @error="markImgFailed(winnerRows[0].display_avatar)"
                        />
                        <span v-else>{{ avatarInitial(winnerRows[0].display_nickname) }}</span>
                    </div>
                    <div class="hero-winner__name">{{ winnerRows[0].display_nickname }}</div>
                    <div v-if="winnerRows[0].prize_name || prizeName" class="hero-winner__prize">
                        {{ winnerRows[0].prize_name || prizeName }}
                    </div>
                </div>

                <div
                    v-else-if="winnerRows.length > 1"
                    class="winner-grid"
                    :style="prizeGrid(winnerRows.length)"
                    :class="{
                        'is-trio': winnerRows.length <= 3,
                        'is-many': winnerRows.length > 6
                    }"
                >
                    <article
                        v-for="(item, idx) in winnerRows"
                        :key="item.guest_key || item.openid || idx"
                        class="winner-card"
                        :style="{ animationDelay: revealDelay(idx) }"
                    >
                        <span class="winner-card__rank">NO.{{ item.rank }}</span>
                        <div class="winner-card__avatar">
                            <img
                                v-if="canRenderImg(item.display_avatar)"
                                :src="item.display_avatar"
                                alt=""
                                @error="markImgFailed(item.display_avatar)"
                            />
                            <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                        </div>
                        <div class="winner-card__name">{{ item.display_nickname }}</div>
                    </article>
                </div>
            </div>
        </template>

        <!-- ==================== 模式 2：幸运桌号 ==================== -->
        <template v-else-if="drawMode === 'table_no'">
            <!-- 桌号高速滚动 -->
            <div v-if="mode === 'rolling'" class="table-rolling">
                <div class="table-drum">
                    <span class="table-drum__prefix">第</span>
                    <span class="table-drum__num">{{ formatTableNo(rollingTableNo) }}</span>
                    <span class="table-drum__suffix">桌</span>
                </div>
                <div class="table-rolling__meta">
                    <span class="pulse-dot" />
                    <span>共 {{ availableTables.length }} 桌参与幸运抽签</span>
                </div>
            </div>

            <!-- 幸运桌号揭晓 -->
            <div v-else class="table-result">
                <div class="result-banner">
                    <span class="result-banner__title">
                        {{ winningTables.length ? '幸运贵宾桌揭晓' : '暂无中奖桌号' }}
                    </span>
                </div>

                <div
                    v-if="winningTables.length"
                    class="table-cards"
                    :style="prizeGrid(winningTables.length)"
                    :class="{
                        'is-single': winningTables.length === 1,
                        'is-compact-grid': winningTables.length >= 5
                    }"
                >
                    <article
                        v-for="(tableNo, idx) in winningTables"
                        :key="`${tableNo}-${idx}`"
                        class="table-card"
                        :style="{ animationDelay: revealDelay(idx) }"
                    >
                        <div class="table-card__seal">幸运桌</div>
                        <div class="table-card__main">
                            <span class="table-card__prefix">第</span>
                            <span class="table-card__num">{{ formatTableNo(tableNo) }}</span>
                            <span class="table-card__suffix">桌</span>
                        </div>
                    </article>
                </div>
            </div>
        </template>

        <!-- ==================== 模式 3：烫金盲盒 ==================== -->
        <template v-else>
            <div class="blind-stage">
                <div class="blind-head">
                    <span class="blind-head__title">
                        {{ mode === 'rolling' ? '盲盒落位洗牌中' : '烫金盲盒逐个揭晓' }}
                    </span>
                    <span v-if="mode === 'result'" class="blind-head__progress">
                        已揭晓 {{ openedBoxSet.size }} / {{ boxCount }}
                    </span>
                </div>

                <div class="blind-grid" :style="blindGridStyle">
                    <button
                        v-for="box in boxItems"
                        :key="box.index"
                        type="button"
                        class="blind-box"
                        :class="{
                            'is-opened': box.isOpened,
                            'is-winner': box.isOpened && Boolean(box.winner),
                            'is-blessing': box.isOpened && !box.winner,
                            'is-sweeping': mode === 'rolling' && box.index === sweepBoxIndex,
                            'is-interactive': mode === 'result' && canControl && !box.isOpened
                        }"
                        :disabled="mode !== 'result' || !canControl || box.isOpened"
                        @click="onClickBox(box.index)"
                    >
                        <div class="blind-box__inner">
                            <!-- 未翻开：烫金礼盒封面 -->
                            <div class="blind-box__front">
                                <span class="blind-box__ribbon-v" aria-hidden="true" />
                                <span class="blind-box__ribbon-h" aria-hidden="true" />
                                <span class="blind-box__seal">{{ formatBoxNo(box.index) }}</span>
                                <span class="blind-box__label">
                                    {{ mode === 'result' && canControl ? '点击开启' : '礼盒' }}
                                </span>
                            </div>

                            <!-- 已翻开：中奖宾客 / 喜庆祝福 -->
                            <div class="blind-box__back">
                                <template v-if="box.winner">
                                    <span class="blind-box__crown">★ 中奖</span>
                                    <div class="blind-box__avatar">
                                        <img
                                            v-if="canRenderImg(box.winner.display_avatar)"
                                            :src="box.winner.display_avatar"
                                            alt=""
                                            @error="markImgFailed(box.winner.display_avatar)"
                                        />
                                        <span v-else>{{ avatarInitial(box.winner.display_nickname) }}</span>
                                    </div>
                                    <div class="blind-box__winner-name">{{ box.winner.display_nickname }}</div>
                                </template>
                                <template v-else>
                                    <span class="blind-box__bless-mark">囍</span>
                                    <div class="blind-box__bless-text">{{ box.blessing }}</div>
                                </template>
                            </div>
                        </div>
                    </button>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { drawRevealOffsetMs } from '@shared/contracts'
import type { LuckyDrawMode, ScreenTopItem } from '~/utils/wedding-screen-protocol'

interface LuckyWinnerRow {
    guest_key: string
    openid?: string
    rank: number
    display_nickname: string
    display_avatar: string
    prize_name: string
    box_index: number | null
}

const BOX_BLESSINGS = [
    '百年好合',
    '永结同心',
    '喜乐安康',
    '甜蜜美满',
    '好运连连',
    '幸福常伴',
    '吉星高照',
    '花好月圆'
]

const props = withDefaults(
    defineProps<{
        mode: 'rolling' | 'result'
        serverNowOffsetMs?: number
        phase: string
        roundTitle: string
        prizeName: string
        gameConfig?: Record<string, unknown> | null
        gameState?: Record<string, unknown> | null
        drawCandidates?: ScreenTopItem[]
        finalSnapshot?: any
        joinedCount?: number
        canControl?: boolean
        isLightTheme?: boolean
        compact?: boolean
    }>(),
    {
        gameConfig: null,
        gameState: null,
        drawCandidates: () => [],
        finalSnapshot: null,
        joinedCount: 0,
        canControl: false,
        isLightTheme: false,
        compact: false
    }
)

const emit = defineEmits<{
    (e: 'open-box', boxIndex: number): void
}>()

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

const drawMode = computed<LuckyDrawMode>(() => {
    const raw = String(
        props.gameState?.draw_mode ||
            props.finalSnapshot?.draw_mode ||
            props.gameConfig?.draw_mode ||
            'avatar_galaxy'
    )
        .trim()
        .toLowerCase()
    if (raw === 'table_no' || raw === 'blind_box') return raw
    return 'avatar_galaxy'
})

const drawModeLabel = computed(() => {
    if (drawMode.value === 'table_no') return '幸运桌号'
    if (drawMode.value === 'blind_box') return '烫金盲盒'
    return '头像星河'
})

// ---------------- 候选人 & 中奖名单 ----------------

const normalizedCandidates = computed(() => {
    const list = Array.isArray(props.drawCandidates) ? props.drawCandidates : []
    return list.map((item, idx) => ({
        key: String(item?.guest_key || item?.openid || `cand_${idx}`),
        display_nickname: String(item?.display_nickname || '').trim() || '幸运宾客',
        display_avatar: String(item?.display_avatar || '').trim()
    }))
})

const candidateCount = computed(() =>
    Number(props.gameState?.candidate_count ?? Math.max(normalizedCandidates.value.length, Number(props.joinedCount) || 0))
)

const elapsedAtMount = computed(() => {
    const start = Number(props.finalSnapshot?.game_state?.finished_at_ms || props.gameState?.finished_at_ms)
    return start ? Math.max(0, Date.now() + Number(props.serverNowOffsetMs || 0) - start) : 0
})
function prizeGrid(count: number) {
    const rows = Math.ceil(count / 5)
    return { '--award-cols': Math.ceil(count / rows), '--award-rows': rows }
}

function revealDelay(index: number) {
    return Math.max(-1000, drawRevealOffsetMs(index) - elapsedAtMount.value) + 'ms'
}

const winnerRows = computed<LuckyWinnerRow[]>(() => {
    const snap = props.finalSnapshot
    const rawList = snap && Array.isArray(snap.winners) ? snap.winners : []
    return rawList.map((item: any, idx: number) => {
        const rank = Number(item?.winner_rank_no || item?.rank || item?.raw_rank_no || 0) || idx + 1
        const boxRaw = item?.box_index ?? item?.detail?.box_index
        const boxIdx = boxRaw !== undefined && boxRaw !== null && Number.isFinite(Number(boxRaw)) ? Number(boxRaw) : null
        return {
            guest_key: String(item?.guest_key || item?.openid || `win_${idx}`),
            openid: item?.openid ? String(item.openid) : undefined,
            rank,
            display_nickname: String(item?.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item?.display_avatar || '').trim(),
            prize_name: String(item?.prize_name || '').trim(),
            box_index: boxIdx
        }
    })
})

// ---------------- 桌号数据 ----------------

const tableCount = computed(() => {
    const raw = Number(props.gameState?.table_count ?? props.gameConfig?.table_count ?? 30)
    return Number.isFinite(raw) ? Math.max(2, Math.min(200, Math.round(raw))) : 30
})

const excludeTableSet = computed(() => {
    const raw = props.gameState?.exclude_table_nos ?? props.gameConfig?.exclude_table_nos
    const set = new Set<number>()
    if (Array.isArray(raw)) {
        for (const item of raw) {
            const n = Math.round(Number(item))
            if (Number.isFinite(n) && n > 0) set.add(n)
        }
    }
    return set
})

const availableTables = computed<number[]>(() => {
    if (props.gameConfig?.rules_version === 12 && Array.isArray(props.gameState?.available_tables)) return (props.gameState?.available_tables as unknown[]).map(Number)
    const out: number[] = []
    for (let t = 1; t <= tableCount.value; t += 1) {
        if (!excludeTableSet.value.has(t)) out.push(t)
    }
    return out.length ? out : [1]
})

const winningTables = computed<number[]>(() => {
    const raw = props.gameState?.winning_tables ?? props.finalSnapshot?.winning_tables
    if (!Array.isArray(raw)) return []
    return raw.map((n) => Math.round(Number(n))).filter((n) => Number.isFinite(n) && n > 0)
})

function formatTableNo(n: number): string {
    return n < 10 ? `0${n}` : String(n)
}

// ---------------- 盲盒数据 ----------------

const boxCount = computed(() => {
    const raw = Number(
        props.gameState?.box_count ?? props.finalSnapshot?.box_count ?? props.gameConfig?.box_count ?? 9
    )
    return Number.isFinite(raw) ? Math.max(3, Math.min(16, Math.round(raw))) : 9
})

const openedBoxSet = computed(() => {
    const raw = props.gameState?.opened_boxes ?? props.finalSnapshot?.opened_boxes ?? []
    const set = new Set<number>()
    if (Array.isArray(raw)) {
        for (const item of raw) {
            const n = Math.round(Number(item))
            if (Number.isFinite(n) && n >= 0 && n < boxCount.value) set.add(n)
        }
    }
    return set
})

const boxWinnerMap = computed(() => {
    const map = new Map<number, LuckyWinnerRow>()
    winnerRows.value.forEach((w, idx) => {
        const target = w.box_index !== null && w.box_index >= 0 && w.box_index < boxCount.value ? w.box_index : idx
        if (target >= 0 && target < boxCount.value && !map.has(target)) {
            map.set(target, w)
        }
    })
    return map
})

const boxItems = computed(() =>
    Array.from({ length: boxCount.value }, (_, index) => ({
        index,
        isOpened: props.mode === 'result' && openedBoxSet.value.has(index),
        winner: boxWinnerMap.value.get(index) || null,
        blessing: BOX_BLESSINGS[index % BOX_BLESSINGS.length]
    }))
)

const blindGridStyle = computed(() => {
    const count = boxCount.value
    const cols = count <= 4 ? count : count <= 6 ? 3 : count <= 9 ? 3 : count <= 12 ? 4 : 4
    return { gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))` }
})

function formatBoxNo(index: number): string {
    const no = index + 1
    return no < 10 ? `0${no}` : String(no)
}

function onClickBox(boxIndex: number) {
    if (props.mode !== 'result' || !props.canControl || openedBoxSet.value.has(boxIndex)) return
    emit('open-box', boxIndex)
}

// ---------------- 滚屏定时器 ----------------

const rollingTick = ref(0)
let rollTimer: number | null = null

function clearRollTimer() {
    if (rollTimer !== null) {
        window.clearInterval(rollTimer)
        rollTimer = null
    }
}

function syncRollTimer() {
    clearRollTimer()
    if (props.mode !== 'rolling') return
    const intervalMs = drawMode.value === 'table_no' ? 72 : drawMode.value === 'blind_box' ? 140 : 95
    rollTimer = window.setInterval(() => {
        rollingTick.value += 1
    }, intervalMs)
}

watch(
    () => [props.mode, drawMode.value],
    () => syncRollTimer(),
    { immediate: true }
)

onUnmounted(() => {
    clearRollTimer()
})

const spotlightCandidate = computed(() => {
    const list = normalizedCandidates.value
    if (!list.length) return null
    return list[rollingTick.value % list.length]
})

const orbitNodes = computed(() => {
    const list = normalizedCandidates.value.slice(0, 20)
    const total = list.length
    if (!total) return []
    const hotIndex = rollingTick.value % total
    return list.map((item, idx) => {
        const ring = idx % 2 === 0 ? 0 : 1
        const angle = (idx / total) * Math.PI * 2 + ring * 0.25
        const rx = ring === 0 ? 41 : 30
        const ry = ring === 0 ? 39 : 27
        const left = 50 + Math.cos(angle) * rx
        const top = 50 + Math.sin(angle) * ry
        return {
            key: item.key,
            avatar: item.display_avatar,
            nickname: item.display_nickname,
            isHot: idx === hotIndex,
            style: {
                left: `${left.toFixed(1)}%`,
                top: `${top.toFixed(1)}%`
            }
        }
    })
})

const rollingTableNo = computed(() => {
    const pool = availableTables.value
    return pool[rollingTick.value % pool.length] || 1
})

const sweepBoxIndex = computed(() => rollingTick.value % Math.max(1, boxCount.value))
</script>

<style scoped>
.lucky-stage {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.6vh, 20px);
}

.lucky-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.lucky-head__left {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.lucky-mode-pill {
    padding: 4px 12px;
    border-radius: 999px;
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 700;
    letter-spacing: 0.08em;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

.lucky-eyebrow {
    font-size: clamp(15px, 1.8vw, 28px);
    font-weight: 700;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.lucky-prize {
    padding: 5px 14px;
    border-radius: 999px;
    font-size: clamp(12px, 1.15vw, 18px);
    font-weight: 600;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

/* ==================== 头像星河：滚屏态 ==================== */

.galaxy-rolling {
    position: relative;
    flex: 1;
    min-height: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
}

.galaxy-orbit {
    position: absolute;
    inset: 0;
    pointer-events: none;
}

.galaxy-orbit__ring {
    position: absolute;
    left: 50%;
    top: 50%;
    border-radius: 50%;
    border: 1px dashed var(--stage-border);
    transform: translate(-50%, -50%);
    opacity: 0.42;
}

.galaxy-orbit__ring--outer {
    width: min(74%, 640px);
    aspect-ratio: 1;
    animation: orbitSpin 36s linear infinite;
}

.galaxy-orbit__ring--mid {
    width: min(54%, 460px);
    aspect-ratio: 1;
    border-style: solid;
    opacity: 0.28;
    animation: orbitSpinReverse 24s linear infinite;
}

.galaxy-orbit__ring--inner {
    width: min(34%, 290px);
    aspect-ratio: 1;
    opacity: 0.55;
    animation: orbitSpin 16s linear infinite;
}

.galaxy-node {
    position: absolute;
    width: clamp(32px, 3.6vw, 56px);
    height: clamp(32px, 3.6vw, 56px);
    transform: translate(-50%, -50%);
    border-radius: 50%;
    overflow: hidden;
    border: 2px solid var(--stage-border);
    background: var(--stage-surface-card);
    color: var(--stage-gold-strong);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(13px, 1.3vw, 20px);
    font-weight: 700;
    opacity: 0.72;
    transition: transform 0.16s ease, opacity 0.16s ease, box-shadow 0.16s ease;
}

.galaxy-node img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.galaxy-node.is-hot {
    opacity: 1;
    transform: translate(-50%, -50%) scale(1.24);
    border-color: var(--stage-gold-strong);
    box-shadow: 0 0 24px var(--stage-glow);
    z-index: 2;
}

.galaxy-spotlight {
    position: relative;
    z-index: 3;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(10px, 1.5vh, 18px);
    padding: clamp(18px, 2.6vw, 36px) clamp(26px, 3.8vw, 56px);
    border-radius: clamp(18px, 2vw, 30px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-border);
    box-shadow: 0 18px 60px rgba(0, 0, 0, 0.32), 0 0 42px var(--stage-glow);
    backdrop-filter: blur(12px);
}

.is-light .galaxy-spotlight {
    box-shadow: 0 16px 42px rgba(140, 98, 32, 0.18), 0 0 24px var(--stage-glow);
}

.galaxy-spotlight__halo {
    position: absolute;
    inset: -14px;
    border-radius: inherit;
    border: 1px solid var(--stage-gold);
    opacity: 0.35;
    animation: haloPulse 1.6s ease-in-out infinite;
    pointer-events: none;
}

.galaxy-spotlight__avatar {
    width: clamp(86px, 10vw, 156px);
    height: clamp(86px, 10vw, 156px);
    border-radius: 50%;
    overflow: hidden;
    border: 4px solid var(--stage-gold-strong);
    box-shadow: 0 0 32px var(--stage-glow);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--stage-gold-strong);
    font-size: clamp(32px, 4vw, 60px);
    font-weight: 800;
}

.galaxy-spotlight__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.galaxy-spotlight__name {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 800;
    color: var(--stage-text);
    letter-spacing: 0.04em;
    max-width: 24ch;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.galaxy-spotlight__tag {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 5px 14px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 600;
}

.pulse-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--stage-gold-strong);
    box-shadow: 0 0 10px var(--stage-gold-strong);
    animation: dotBlink 0.9s ease-in-out infinite;
}

/* ==================== 头像星河：结果揭晓 ==================== */

.galaxy-result,
.table-result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(14px, 2.2vh, 28px);
}

.result-banner__title {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 800;
    letter-spacing: 0.08em;
    color: var(--stage-gold-strong);
    text-shadow: 0 4px 24px var(--stage-glow);
}

.hero-winner {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(12px, 1.8vh, 22px);
    padding: clamp(24px, 3vw, 46px) clamp(38px, 5vw, 84px);
    border-radius: clamp(20px, 2.2vw, 32px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-gold);
    box-shadow: 0 22px 60px rgba(0, 0, 0, 0.34), 0 0 48px var(--stage-glow);
    animation: cardRise 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .hero-winner {
    box-shadow: 0 18px 44px rgba(140, 98, 32, 0.2), 0 0 24px var(--stage-glow);
}

.hero-winner__rays {
    position: absolute;
    inset: -10px;
    border-radius: inherit;
    border: 1px solid var(--stage-border);
    pointer-events: none;
}

.hero-winner__avatar {
    width: clamp(96px, 11.5vw, 172px);
    height: clamp(96px, 11.5vw, 172px);
    border-radius: 50%;
    overflow: hidden;
    border: 4px solid var(--stage-gold-strong);
    box-shadow: 0 0 36px var(--stage-glow);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(36px, 4.4vw, 68px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.hero-winner__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.hero-winner__name {
    font-size: clamp(26px, 3.2vw, 50px);
    font-weight: 800;
    color: var(--stage-text);
}

.hero-winner__prize {
    padding: 6px 18px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(13px, 1.3vw, 20px);
    font-weight: 700;
}

.winner-grid, .table-cards {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    width: min(100%, 152vh);
    gap: 1.5vh;
}
.winner-grid.is-trio { max-width: 110vh; }
.winner-card, .table-card {
    box-sizing: border-box;
    flex: 0 0 calc((100% + 1.5vh) / var(--award-cols) - 1.5vh);
    min-width: 0;
    height: min(35vh, calc(55vh / var(--award-rows)));
    overflow: hidden;
}
.winner-grid.is-many .winner-card { padding: .8vh 1vh; gap: .6vh; }
.winner-grid.is-many .winner-card__rank { inset: .6vh auto auto .6vh; padding: 0 .45vh; font-size: 1.55vh; }
.winner-grid .winner-card__avatar { width: min(12vh, calc(28vh / var(--award-rows))); height: min(12vh, calc(28vh / var(--award-rows))); font-size: 3.2vh; }
.winner-grid .winner-card__name { font-size: min(2.9vh, 1.8vw); }
.lucky-stage:not(.is-light) .winner-card, .lucky-stage:not(.is-light) .table-card {
    background: linear-gradient(150deg, rgba(48,31,20,.75), rgba(17,10,7,.8));
}
.lucky-stage:not(.is-light) .result-banner__title { text-shadow: 0 2px 14px #2b1907; }

.winner-card {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(8px, 1.1vh, 14px);
    padding: clamp(14px, 2vw, 26px) clamp(10px, 1.3vw, 18px);
    border-radius: clamp(14px, 1.5vw, 22px);
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.22);
    animation: cardRise 0.48s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .winner-card {
    box-shadow: 0 10px 26px rgba(140, 98, 32, 0.14);
}

.winner-card__rank {
    position: absolute;
    top: 10px;
    left: 10px;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 700;
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    border: 1px solid var(--stage-border);
}

.winner-card__avatar {
    width: clamp(56px, 6.2vw, 96px);
    height: clamp(56px, 6.2vw, 96px);
    border-radius: 50%;
    overflow: hidden;
    border: 3px solid var(--stage-gold);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(20px, 2.2vw, 34px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.winner-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.winner-card__name {
    width: 100%;
    text-align: center;
    font-size: clamp(14px, 1.5vw, 24px);
    font-weight: 700;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* ==================== 幸运桌号 ==================== */

.table-rolling {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(16px, 2.4vh, 30px);
}

.table-drum {
    display: inline-flex;
    align-items: baseline;
    gap: clamp(12px, 1.8vw, 26px);
    padding: clamp(24px, 3.6vw, 56px) clamp(40px, 6vw, 96px);
    border-radius: clamp(20px, 2.2vw, 34px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-gold);
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.34), 0 0 48px var(--stage-glow);
}

.is-light .table-drum {
    box-shadow: 0 18px 46px rgba(140, 98, 32, 0.2), 0 0 26px var(--stage-glow);
}

.table-drum__prefix,
.table-drum__suffix {
    font-size: clamp(24px, 3.2vw, 52px);
    font-weight: 700;
    color: var(--stage-gold);
}

.table-drum__num {
    min-width: 2.3ch;
    text-align: center;
    font-size: clamp(72px, 11vw, 178px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
    text-shadow: 0 6px 32px var(--stage-glow);
}

.table-rolling__meta {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 16px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-text-dim);
    font-size: clamp(12px, 1.15vw, 18px);
    font-weight: 600;
}

.table-cards.is-single { max-width: 60vh; }
.table-cards.is-compact-grid .table-card { padding: 1vh; gap: .65vh; }
.table-cards.is-compact-grid .table-card__num { font-size: min(4.6vw, calc(28vh / var(--award-rows))); }
.table-cards.is-compact-grid .table-card__seal { font-size: 1.7vh; }
.table-cards.is-compact-grid .table-card__prefix,
.table-cards.is-compact-grid .table-card__suffix { font-size: 2.4vh; }
.table-cards.is-compact-grid .table-card__main { gap: .4vh; }

.table-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(8px, 1.2vh, 14px);
    padding: clamp(20px, 2.8vw, 40px) clamp(16px, 2vw, 28px);
    border-radius: clamp(18px, 2vw, 28px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-gold);
    box-shadow: 0 18px 46px rgba(0, 0, 0, 0.3), 0 0 32px var(--stage-glow);
    animation: cardRise 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .table-card {
    box-shadow: 0 14px 34px rgba(140, 98, 32, 0.18);
}

.table-card__seal {
    padding: 3px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 700;
    letter-spacing: 0.12em;
}

.table-card__main {
    display: inline-flex;
    align-items: baseline;
    gap: 8px;
}

.table-card__prefix,
.table-card__suffix {
    font-size: clamp(18px, 2.1vw, 32px);
    font-weight: 700;
    color: var(--stage-gold);
}

.table-card__num {
    font-size: clamp(46px, 6.4vw, 108px);
    font-weight: 900;
    line-height: 1;
    font-variant-numeric: tabular-nums;
    color: var(--stage-gold-strong);
    text-shadow: 0 4px 24px var(--stage-glow);
}

/* ==================== 烫金盲盒 ==================== */

.blind-stage {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
}

.blind-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.blind-head__title {
    font-size: clamp(16px, 1.8vw, 28px);
    font-weight: 800;
    color: var(--stage-gold-strong);
    letter-spacing: 0.06em;
}

.blind-head__progress {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.blind-grid {
    flex: 1;
    min-height: 0;
    display: grid;
    gap: clamp(8px, 1.2vw, 18px);
    align-content: center;
}

.blind-box {
    position: relative;
    perspective: 1000px;
    min-height: clamp(86px, 14vh, 178px);
    padding: 0;
    border: none;
    background: transparent;
    cursor: default;
}

.blind-box.is-interactive {
    cursor: pointer;
}

.blind-box.is-interactive:hover .blind-box__front {
    transform: translateY(-3px);
    border-color: var(--stage-gold-strong);
    box-shadow: 0 14px 34px rgba(0, 0, 0, 0.34), 0 0 26px var(--stage-glow);
}

.blind-box__inner {
    position: relative;
    width: 100%;
    height: 100%;
    transform-style: preserve-3d;
    transition: transform 0.62s cubic-bezier(0.22, 1, 0.36, 1);
}

.blind-box.is-opened .blind-box__inner {
    transform: rotateY(180deg);
}

.blind-box__front,
.blind-box__back {
    position: absolute;
    inset: 0;
    backface-visibility: hidden;
    border-radius: clamp(12px, 1.3vw, 20px);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 10px;
    box-sizing: border-box;
    overflow: hidden;
}

.blind-box__front {
    background: linear-gradient(145deg, rgba(164, 24, 42, 0.88) 0%, rgba(92, 12, 24, 0.94) 100%);
    border: 2px solid var(--stage-border);
    box-shadow: 0 10px 26px rgba(0, 0, 0, 0.28);
    transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
}

.is-light .blind-box__front {
    background: linear-gradient(145deg, #f9edd4 0%, #ead2a2 100%);
    border-color: rgba(140, 98, 32, 0.56);
    box-shadow: 0 8px 22px rgba(140, 98, 32, 0.16);
}

.blind-box.is-sweeping .blind-box__front {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 0 28px var(--stage-glow);
    transform: scale(1.03);
}

.blind-box__ribbon-v,
.blind-box__ribbon-h {
    position: absolute;
    background: linear-gradient(135deg, rgba(255, 225, 143, 0.32), rgba(212, 165, 76, 0.14));
    pointer-events: none;
}

.blind-box__ribbon-v {
    width: 14px;
    top: 0;
    bottom: 0;
    left: 50%;
    transform: translateX(-50%);
}

.blind-box__ribbon-h {
    height: 14px;
    left: 0;
    right: 0;
    top: 50%;
    transform: translateY(-50%);
}

.blind-box__seal {
    position: relative;
    z-index: 1;
    width: clamp(36px, 3.8vw, 56px);
    height: clamp(36px, 3.8vw, 56px);
    border-radius: 50%;
    background: linear-gradient(135deg, #ffe59e 0%, #d8a54a 100%);
    color: #3a1a04;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(14px, 1.5vw, 22px);
    font-weight: 900;
    font-variant-numeric: tabular-nums;
    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.26);
}

.blind-box__label {
    position: relative;
    z-index: 1;
    font-size: clamp(10px, 0.9vw, 13px);
    font-weight: 600;
    color: #fff2d2;
    letter-spacing: 0.08em;
}

.is-light .blind-box__label {
    color: #5c3b0e;
}

.blind-box__back {
    transform: rotateY(180deg);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-border);
}

.blind-box.is-winner .blind-box__back {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 0 28px var(--stage-glow);
}

.blind-box__crown {
    padding: 2px 8px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.85vw, 12px);
    font-weight: 800;
}

.blind-box__avatar {
    width: clamp(38px, 4.2vw, 66px);
    height: clamp(38px, 4.2vw, 66px);
    border-radius: 50%;
    overflow: hidden;
    border: 2px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(15px, 1.6vw, 24px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.blind-box__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.blind-box__winner-name {
    width: 100%;
    text-align: center;
    font-size: clamp(12px, 1.25vw, 19px);
    font-weight: 800;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.blind-box__bless-mark {
    font-size: clamp(20px, 2.2vw, 34px);
    font-weight: 800;
    color: var(--stage-gold);
    opacity: 0.86;
}

.blind-box__bless-text {
    font-size: clamp(12px, 1.15vw, 18px);
    font-weight: 700;
    color: var(--stage-text-dim);
    letter-spacing: 0.1em;
}

.is-compact .blind-box {
    min-height: 76px;
}

@keyframes orbitSpin {
    from {
        transform: translate(-50%, -50%) rotate(0deg);
    }
    to {
        transform: translate(-50%, -50%) rotate(360deg);
    }
}

@keyframes orbitSpinReverse {
    from {
        transform: translate(-50%, -50%) rotate(360deg);
    }
    to {
        transform: translate(-50%, -50%) rotate(0deg);
    }
}

@keyframes haloPulse {
    0%,
    100% {
        opacity: 0.25;
        transform: scale(1);
    }
    50% {
        opacity: 0.6;
        transform: scale(1.03);
    }
}

@keyframes dotBlink {
    0%,
    100% {
        opacity: 0.45;
    }
    50% {
        opacity: 1;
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
    .galaxy-orbit__ring,
    .galaxy-spotlight__halo,
    .pulse-dot,
    .hero-winner,
    .winner-card,
    .table-card {
        animation: none;
    }
    .blind-box__inner {
        transition: none;
    }
}
</style>
