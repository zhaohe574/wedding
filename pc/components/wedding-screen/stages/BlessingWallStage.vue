<template>
    <div
        class="bw-stage"
        :class="[
            `is-${mode}`,
            `is-display-${displayMode}`,
            { 'is-light': isLightTheme, 'is-compact': compact }
        ]"
    >
        <!-- 高定喜宴柔光氛围背景与鎏金花纹边角（自适应深色/象牙白五大主题） -->
        <div class="bw-ambient" aria-hidden="true">
            <span class="bw-ambient__orb bw-ambient__orb--a" />
            <span class="bw-ambient__orb bw-ambient__orb--b" />
            <span
                v-for="mote in ambientMotes"
                :key="mote.id"
                class="bw-mote"
                :style="mote.style"
            />
            <svg class="bw-filigree bw-filigree--tl" viewBox="0 0 88 88" fill="none">
                <path d="M6 52V18C6 11.4 11.4 6 18 6H52" stroke="currentColor" stroke-width="1.4" />
                <path d="M14 40V20C14 16.7 16.7 14 20 14H40" stroke="currentColor" stroke-width="0.9" opacity="0.65" />
                <circle cx="14" cy="14" r="2.2" fill="currentColor" />
            </svg>
            <svg class="bw-filigree bw-filigree--tr" viewBox="0 0 88 88" fill="none">
                <path d="M6 52V18C6 11.4 11.4 6 18 6H52" stroke="currentColor" stroke-width="1.4" />
                <path d="M14 40V20C14 16.7 16.7 14 20 14H40" stroke="currentColor" stroke-width="0.9" opacity="0.65" />
                <circle cx="14" cy="14" r="2.2" fill="currentColor" />
            </svg>
            <svg class="bw-filigree bw-filigree--bl" viewBox="0 0 88 88" fill="none">
                <path d="M6 52V18C6 11.4 11.4 6 18 6H52" stroke="currentColor" stroke-width="1.4" />
                <path d="M14 40V20C14 16.7 16.7 14 20 14H40" stroke="currentColor" stroke-width="0.9" opacity="0.65" />
                <circle cx="14" cy="14" r="2.2" fill="currentColor" />
            </svg>
            <svg class="bw-filigree bw-filigree--br" viewBox="0 0 88 88" fill="none">
                <path d="M6 52V18C6 11.4 11.4 6 18 6H52" stroke="currentColor" stroke-width="1.4" />
                <path d="M14 40V20C14 16.7 16.7 14 20 14H40" stroke="currentColor" stroke-width="0.9" opacity="0.65" />
                <circle cx="14" cy="14" r="2.2" fill="currentColor" />
            </svg>
        </div>

        <!-- 仪式感顶部抬头 -->
        <header class="bw-head">
            <div class="bw-head__left">
                <span class="bw-seal" aria-hidden="true">囍</span>
                <div class="bw-head__titles">
                    <span class="bw-eyebrow">{{ roundTitle || '浪漫祝福弹幕墙' }}</span>
                    <span class="bw-subtag">WEDDING WISHES · 宾客寄语实时上墙</span>
                </div>
            </div>
            <div class="bw-head__right">
                <span class="bw-count-pill">
                    <span class="bw-count-pill__dot" aria-hidden="true" />
                    <span>已汇聚</span>
                    <strong>{{ blessings.length }}</strong>
                    <span>条祝福</span>
                </span>
                <span v-if="prizeName" class="bw-prize">锦鲤好礼 · {{ prizeName }}</span>
            </div>
        </header>

        <!-- ==================== 进行中：丝绒流光弹幕 + 喜帖诗笺墙 ==================== -->
        <template v-if="mode === 'race'">
            <div v-if="blessings.length === 0" class="bw-empty">
                <div class="bw-empty__crest" aria-hidden="true">
                    <span class="bw-empty__ring bw-empty__ring--outer" />
                    <span class="bw-empty__ring bw-empty__ring--inner" />
                    <span class="bw-empty__glyph">囍</span>
                </div>
                <div class="bw-empty__title">微信扫码送上新婚祝福</div>
                <div class="bw-empty__sub">每一句真挚祝愿，都将化作画卷实时浪漫上墙</div>
            </div>

            <div v-else class="bw-live">
                <!-- 新到祝福轻盈诗笺浮条（优雅呈现，不粗暴遮挡整屏） -->
                <Transition name="arrival-ribbon">
                    <aside v-if="arrival" :key="arrival.id" class="bw-arrival" role="status" aria-live="polite">
                        <span class="bw-arrival__badge">刚刚送达</span>
                        <span class="bw-arrival__avatar">
                            <img
                                v-if="canRenderImg(arrival.display_avatar)"
                                :src="arrival.display_avatar"
                                alt=""
                                @error="markImgFailed(arrival.display_avatar)"
                            />
                            <span v-else>{{ avatarInitial(arrival.display_nickname) }}</span>
                        </span>
                        <span class="bw-arrival__name">{{ arrival.display_nickname }}</span>
                        <span class="bw-arrival__sep" aria-hidden="true">·</span>
                        <p class="bw-arrival__text">“{{ arrival.content }}”</p>
                    </aside>
                </Transition>

                <!-- 连续无重叠、不断流的丝绒玻璃多轨道横向弹幕层 -->
                <div
                    v-if="displayMode === 'danmaku' || displayMode === 'mixed'"
                    class="bw-danmaku"
                    :class="{ 'is-full': displayMode === 'danmaku' }"
                >
                    <div
                        v-for="tIdx in trackIndices"
                        :key="`track_${tIdx}`"
                        class="bw-track"
                        :class="{ 'is-far': tIdx % 2 === 1 }"
                    >
                        <div
                            v-for="flight in flightsByTrack(tIdx)"
                            :key="flight.uid"
                            class="bw-bullet"
                            :class="`bw-bullet--${flight.variant}`"
                            :style="flight.style"
                            @animationend="removeFlight(flight.uid)"
                        >
                            <span class="bw-bullet__avatar">
                                <img
                                    v-if="canRenderImg(flight.avatar)"
                                    :src="flight.avatar"
                                    alt=""
                                    @error="markImgFailed(flight.avatar)"
                                />
                                <span v-else>{{ avatarInitial(flight.nickname) }}</span>
                            </span>
                            <span class="bw-bullet__name">{{ flight.nickname }}</span>
                            <span class="bw-bullet__dot" aria-hidden="true">·</span>
                            <span class="bw-bullet__content">{{ flight.content }}</span>
                        </div>
                    </div>
                </div>

                <!-- 烫金喜帖诗笺卡片轮播墙 -->
                <div
                    v-if="displayMode === 'card_wall' || displayMode === 'mixed'"
                    class="bw-cards-wrap"
                    :class="{ 'is-full': displayMode === 'card_wall' }"
                >
                    <Transition name="deck-fade" mode="out-in">
                        <div
                            :key="`page_${cardPage}_${visibleCards.map((c) => c.id).join('_')}`"
                            class="bw-card-grid"
                            :class="{
                                'is-dense': displayMode === 'card_wall',
                                'is-single': visibleCards.length === 1,
                                'is-pair': visibleCards.length === 2
                            }"
                        >
                            <article
                                v-for="(card, cIdx) in visibleCards"
                                :key="card.id"
                                class="bw-card"
                                :style="{ animationDelay: `${cIdx * 70}ms` }"
                            >
                                <span class="bw-card__frame" aria-hidden="true" />
                                <span class="bw-card__quote-mark" aria-hidden="true">“</span>
                                <div class="bw-card__body">
                                    <p
                                        class="bw-card__text"
                                        :class="{
                                            'is-short': String(card.content || '').length <= 16,
                                            'is-long': String(card.content || '').length > 44
                                        }"
                                    >
                                        {{ card.content }}
                                    </p>
                                    <div class="bw-card__footer">
                                        <div class="bw-card__author">
                                            <span class="bw-card__avatar">
                                                <img
                                                    v-if="canRenderImg(card.display_avatar)"
                                                    :src="card.display_avatar"
                                                    alt=""
                                                    @error="markImgFailed(card.display_avatar)"
                                                />
                                                <span v-else>{{ avatarInitial(card.display_nickname) }}</span>
                                            </span>
                                            <span class="bw-card__name">{{ card.display_nickname }}</span>
                                        </div>
                                        <span class="bw-card__sign" aria-hidden="true">谨祝</span>
                                    </div>
                                </div>
                            </article>
                        </div>
                    </Transition>

                    <div v-if="totalCardPages > 1" class="bw-pager" aria-hidden="true">
                        <span
                            v-for="p in Math.min(totalCardPages, 8)"
                            :key="p"
                            class="bw-pager__dot"
                            :class="{ 'is-active': (cardPage % Math.min(totalCardPages, 8)) === p - 1 }"
                        />
                    </div>
                </div>
            </div>
        </template>

        <!-- ==================== 结果：祝福锦鲤诗笺加冕 ==================== -->
        <template v-else>
            <div class="bw-result">
                <div class="bw-result__banner">
                    <span class="bw-result__rule" aria-hidden="true" />
                    <div class="bw-result__heading">
                        <span class="bw-result__eyebrow">LUCKY BLESSING WINNERS</span>
                        <span class="bw-result__title">
                            {{ winnerRows.length ? '祝福锦鲤 · 幸运揭晓' : '本轮暂无中奖锦鲤' }}
                        </span>
                    </div>
                    <span class="bw-result__rule" aria-hidden="true" />
                </div>

                <div
                    v-if="winnerRows.length"
                    class="bw-winners"
                    :class="{ 'is-single': winnerRows.length === 1 }"
                >
                    <article
                        v-for="(item, idx) in winnerRows"
                        :key="item.guest_key || idx"
                        class="bw-winner-card"
                        :style="{ animationDelay: `${Math.min(idx, 10) * 85}ms` }"
                    >
                        <span class="bw-winner-card__frame" aria-hidden="true" />
                        <div class="bw-winner-card__top">
                            <span class="bw-winner-card__rank">锦鲤 NO.{{ item.rank }}</span>
                            <span v-if="item.prizeName || prizeName" class="bw-winner-card__prize">
                                {{ item.prizeName || prizeName }}
                            </span>
                        </div>

                        <div class="bw-winner-card__quote-wrap">
                            <span class="bw-winner-card__mark" aria-hidden="true">“</span>
                            <p class="bw-winner-card__quote">{{ item.blessingContent }}</p>
                        </div>

                        <div class="bw-winner-card__author">
                            <span class="bw-winner-card__avatar">
                                <img
                                    v-if="canRenderImg(item.display_avatar)"
                                    :src="item.display_avatar"
                                    alt=""
                                    @error="markImgFailed(item.display_avatar)"
                                />
                                <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                            </span>
                            <div class="bw-winner-card__who">
                                <span class="bw-winner-card__name">{{ item.display_nickname }}</span>
                                <span class="bw-winner-card__tag">幸运锦鲤嘉宾</span>
                            </div>
                        </div>
                    </article>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import type { BlessingDisplayMode, BlessingItem } from '~/utils/wedding-screen-protocol'

interface BlessingWinnerRow {
    guest_key: string
    rank: number
    display_nickname: string
    display_avatar: string
    blessingContent: string
    prizeName: string
}

interface DanmakuFlight {
    uid: number
    blessingId: number
    trackIdx: number
    nickname: string
    avatar: string
    content: string
    variant: 'silk' | 'warm' | 'soft'
    style: Record<string, string>
    expiresAt: number
}

const props = withDefaults(
    defineProps<{
        mode: 'race' | 'result'
        phase: string
        roundTitle: string
        prizeName: string
        gameConfig?: Record<string, unknown> | null
        blessings: BlessingItem[]
        finalSnapshot?: any
        joinedCount?: number
        isLightTheme?: boolean
        compact?: boolean
    }>(),
    {
        gameConfig: null,
        finalSnapshot: null,
        joinedCount: 0,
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

const displayMode = computed<BlessingDisplayMode>(() => {
    const raw = String(props.gameConfig?.display_mode || 'mixed').trim().toLowerCase()
    if (raw === 'danmaku' || raw === 'card_wall') return raw
    return 'mixed'
})

// 柔和微光浮动粒子（确定性坐标，零 SSR hydration 差异）
const ambientMotes = Array.from({ length: 12 }, (_, i) => {
    const left = ((i * 29 + 7) % 92) + 4
    const top = ((i * 41 + 13) % 84) + 8
    const size = 4 + (i % 4) * 2
    const dur = 6 + (i % 5) * 1.8
    const delay = -((i * 1.1) % dur)
    return {
        id: i,
        style: {
            left: `${left}%`,
            top: `${top}%`,
            width: `${size}px`,
            height: `${size}px`,
            animationDuration: `${dur.toFixed(1)}s`,
            animationDelay: `${delay.toFixed(1)}s`
        }
    }
})

// ---------------- 连续不断流、防重叠的多轨道弹幕调度器 ----------------

const trackCount = computed(() => (displayMode.value === 'danmaku' ? 6 : 4))
const trackIndices = computed(() => Array.from({ length: trackCount.value }, (_, i) => i))

const activeFlights = ref<DanmakuFlight[]>([])
let flightUid = 0
let schedulerTimer: number | null = null
let loopCursor = 0
const trackFreeAt: number[] = []
const priorityQueue: BlessingItem[] = []
const seenBlessingIds = new Set<number>()

function flightsByTrack(tIdx: number): DanmakuFlight[] {
    return activeFlights.value.filter((f) => f.trackIdx === tIdx)
}

function removeFlight(uid: number) {
    activeFlights.value = activeFlights.value.filter((f) => f.uid !== uid)
}

function pickOpenTrack(now: number): number {
    const count = trackCount.value
    while (trackFreeAt.length < count) trackFreeAt.push(0)
    const candidates: number[] = []
    for (let i = 0; i < count; i++) {
        if (now >= trackFreeAt[i]) candidates.push(i)
    }
    if (!candidates.length) return -1
    // 优先挑选最早空闲的轨道，保证各轨道疏密均匀
    candidates.sort((a, b) => trackFreeAt[a] - trackFreeAt[b])
    return candidates[0]
}

function launchFlight(item: BlessingItem, trackIdx: number, now: number, initialDelaySec = 0) {
    const content = String(item.content || '').trim()
    if (!content) return
    const nickname = String(item.display_nickname || '幸运宾客').trim() || '幸运宾客'
    const textWeight = nickname.length + content.length
    const isFar = trackIdx % 2 === 1
    // 远景轨稍慢、前景轨略快，营造空间层次感
    const baseDur = isFar ? 18.5 : 15.2
    const durationSec = Math.min(23, Math.max(13.5, baseDur + (trackIdx % 3) * 1.1 + textWeight * 0.04))
    // 根据文字长度精确计算下一条入轨安全间隔，杜绝同轨追尾重叠
    const guardGapMs = Math.max(3800, Math.min(8200, 2600 + textWeight * 125))
    trackFreeAt[trackIdx] = now + guardGapMs

    const variants: Array<'silk' | 'warm' | 'soft'> = ['silk', 'warm', 'soft']
    const variant = variants[(Number(item.id) + trackIdx) % variants.length]
    const uid = ++flightUid
    activeFlights.value = [
        ...activeFlights.value,
        {
            uid,
            blessingId: Number(item.id) || uid,
            trackIdx,
            nickname,
            avatar: String(item.display_avatar || ''),
            content,
            variant,
            style: {
                animationDuration: `${durationSec.toFixed(1)}s`,
                ...(initialDelaySec < 0 ? { animationDelay: `${initialDelaySec.toFixed(2)}s` } : {})
            },
            expiresAt: now + Math.round((durationSec + initialDelaySec + 1.2) * 1000)
        }
    ]
}

function seedInitialFlights() {
    const list = props.blessings || []
    if (!list.length || props.mode !== 'race' || displayMode.value === 'card_wall') return
    const now = Date.now()
    const count = trackCount.value
    const initialCount = Math.min(list.length, count * 2)
    for (let i = 0; i < initialCount; i++) {
        const b = list[i]
        const tIdx = i % count
        const wave = Math.floor(i / count)
        // 开屏立即错落分布，无冷场等待
        const preDelay = -(wave * 6.2 + tIdx * 1.35 + 0.8)
        launchFlight(b, tIdx, now, preDelay)
        trackFreeAt[tIdx] = now + (wave === 0 ? 1800 : 4600) + tIdx * 420
    }
    loopCursor = initialCount % Math.max(1, list.length)
}

function tickDanmakuScheduler() {
    if (props.mode !== 'race' || displayMode.value === 'card_wall') return
    const list = props.blessings || []
    const now = Date.now()

    // 兜底回收超时弹幕（防后台标签页暂停 animationend）
    if (activeFlights.value.some((f) => f.expiresAt <= now)) {
        activeFlights.value = activeFlights.value.filter((f) => f.expiresAt > now)
    }

    if (!list.length) return

    const maxConcurrent = trackCount.value * 3
    if (activeFlights.value.length >= maxConcurrent) return

    const openTrack = pickOpenTrack(now)
    if (openTrack < 0) return

    let nextItem: BlessingItem | undefined
    while (priorityQueue.length > 0 && !nextItem) {
        const candidate = priorityQueue.shift()
        if (candidate && list.some((b) => b.id === candidate.id)) {
            nextItem = candidate
        }
    }
    if (!nextItem) {
        nextItem = list[loopCursor % list.length]
        loopCursor = (loopCursor + 1) % list.length
    }
    if (nextItem) {
        launchFlight(nextItem, openTrack, now, 0)
    }
}

function stopScheduler() {
    if (schedulerTimer !== null) {
        window.clearInterval(schedulerTimer)
        schedulerTimer = null
    }
}

function startScheduler() {
    stopScheduler()
    if (typeof window === 'undefined') return
    if (props.mode !== 'race' || displayMode.value === 'card_wall') return
    if (activeFlights.value.length === 0 && (props.blessings || []).length > 0) {
        seedInitialFlights()
    }
    schedulerTimer = window.setInterval(tickDanmakuScheduler, 650)
}

watch(
    () => props.blessings,
    (list) => {
        const currentIds = new Set((list || []).map((b) => Number(b.id)))
        // 若主持人撤回某条祝福，立刻从正在飞行的弹幕中移除
        if (activeFlights.value.some((f) => !currentIds.has(f.blessingId))) {
            activeFlights.value = activeFlights.value.filter((f) => currentIds.has(f.blessingId))
        }
        if (seenBlessingIds.size === 0) {
            for (const b of list || []) seenBlessingIds.add(Number(b.id))
            if (activeFlights.value.length === 0 && (list || []).length > 0) {
                seedInitialFlights()
            }
            return
        }
        // 新上墙的祝福优先入队飞出
        const newcomers = (list || []).filter((b) => !seenBlessingIds.has(Number(b.id)))
        for (const nb of newcomers.reverse()) {
            seenBlessingIds.add(Number(nb.id))
            priorityQueue.push(nb)
        }
        if (newcomers.length > 0) {
            tickDanmakuScheduler()
        } else if (activeFlights.value.length === 0 && (list || []).length > 0) {
            seedInitialFlights()
        }
    },
    { immediate: true }
)

watch(
    () => `${props.mode}|${displayMode.value}`,
    (next, prev) => {
        if (next === prev) return
        activeFlights.value = []
        trackFreeAt.length = 0
        if (props.mode === 'race' && displayMode.value !== 'card_wall') {
            startScheduler()
        } else {
            stopScheduler()
        }
    }
)

// ---------------- 精选喜帖卡片轮播 ----------------

const cardPool = computed<BlessingItem[]>(() => props.blessings || [])
const cardsPerPage = computed(() => (displayMode.value === 'card_wall' ? 6 : 3))
const cardPage = ref(0)
let carouselTimer: number | null = null

const totalCardPages = computed(() =>
    Math.max(1, Math.ceil(cardPool.value.length / cardsPerPage.value))
)

const visibleCards = computed(() => {
    const start = (cardPage.value % totalCardPages.value) * cardsPerPage.value
    return cardPool.value.slice(start, start + cardsPerPage.value)
})

function clearCarousel() {
    if (carouselTimer !== null) {
        window.clearInterval(carouselTimer)
        carouselTimer = null
    }
}

watch(
    () => `${props.mode}|${totalCardPages.value}`,
    (next, prev) => {
        if (prev !== undefined && next === prev) return
        clearCarousel()
        if (props.mode === 'race' && totalCardPages.value > 1 && typeof window !== 'undefined') {
            carouselTimer = window.setInterval(() => {
                cardPage.value = (cardPage.value + 1) % totalCardPages.value
            }, 6500)
        } else {
            cardPage.value = 0
        }
    },
    { immediate: true }
)

// ---------------- 新到祝福优雅浮条 ----------------

const arrival = ref<BlessingItem | null>(null)
let focusTimer: ReturnType<typeof setTimeout> | undefined

watch(
    () => props.blessings?.[0]?.id,
    (id, old) => {
        if (arrival.value && !props.blessings.some((b) => b.id === arrival.value?.id)) {
            arrival.value = null
        }
        if (!id || !old || id <= old || props.mode !== 'race') return
        if (focusTimer) clearTimeout(focusTimer)
        arrival.value = props.blessings[0] || null
        focusTimer = setTimeout(() => {
            arrival.value = null
        }, 3600)
    }
)

onMounted(() => {
    startScheduler()
})

onUnmounted(() => {
    if (focusTimer) clearTimeout(focusTimer)
    clearCarousel()
    stopScheduler()
})

// ---------------- 抓锦鲤结果 ----------------

const winnerRows = computed<BlessingWinnerRow[]>(() => {
    const snap = props.finalSnapshot
    const list = snap && Array.isArray(snap.winners) ? snap.winners : []
    return list.map((item: any, idx: number) => {
        const detail = item?.detail && typeof item.detail === 'object' ? item.detail : {}
        return {
            guest_key: String(item?.guest_key || item?.openid || `bw_${idx}`),
            rank: Number(item?.winner_rank_no || item?.rank || item?.raw_rank_no || 0) || idx + 1,
            display_nickname: String(item?.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item?.display_avatar || '').trim(),
            blessingContent:
                String(detail.blessing_content || item?.blessing_content || '').trim() ||
                '新婚快乐，百年好合！',
            prizeName: String(item?.prize_name || '').trim()
        }
    })
})
</script>

<style scoped>
.bw-stage {
    --in-oklab: ;
    --bw-serif: "Songti SC", "STSong", "Noto Serif CJK SC", "SimSun", Georgia, serif;
    --bw-glass: rgba(26, 12, 16, 0.56);
    --bw-glass-soft: rgba(34, 16, 20, 0.44);
    --bw-glass-warm: rgba(48, 22, 22, 0.52);
    --bw-rim: rgba(255, 240, 205, 0.24);
    --bw-card-bg: linear-gradient(155deg var(--in-oklab), rgba(44, 16, 22, 0.78) 0%, rgba(22, 8, 13, 0.86) 100%);
    position: relative;
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
    overflow: hidden;
    isolation: isolate;
}

@supports (background: linear-gradient(in oklab, white, black)) {
    .bw-stage {
        --in-oklab: in oklab;
    }
}

.bw-stage.is-light {
    --bw-glass: rgba(255, 252, 246, 0.88);
    --bw-glass-soft: rgba(252, 246, 234, 0.82);
    --bw-glass-warm: rgba(255, 248, 236, 0.92);
    --bw-rim: rgba(154, 111, 42, 0.28);
    --bw-card-bg: linear-gradient(155deg var(--in-oklab), rgba(255, 253, 248, 0.95) 0%, rgba(249, 241, 227, 0.92) 100%);
}

/* ---------------- 氛围背景与鎏金花纹边角 ---------------- */

.bw-ambient {
    position: absolute;
    inset: 0;
    pointer-events: none;
    overflow: hidden;
    z-index: 0;
    contain: layout style paint;
}

.bw-ambient__orb {
    position: absolute;
    border-radius: 50%;
    filter: blur(48px);
    opacity: 0.34;
}

.bw-ambient__orb--a {
    width: 38vw;
    height: 38vw;
    top: -12vw;
    right: -6vw;
    background: radial-gradient(circle, var(--stage-glow) 0%, transparent 70%);
}

.bw-ambient__orb--b {
    width: 34vw;
    height: 34vw;
    bottom: -14vw;
    left: -6vw;
    background: radial-gradient(circle, rgba(244, 172, 138, 0.32) 0%, transparent 72%);
}

.is-light .bw-ambient__orb {
    opacity: 0.22;
}

.bw-mote {
    position: absolute;
    border-radius: 50%;
    background: var(--stage-gold-strong);
    opacity: 0;
    box-shadow: 0 0 12px var(--stage-glow);
    animation: moteFloat ease-in-out infinite;
    will-change: transform, opacity;
}

.bw-filigree {
    position: absolute;
    width: clamp(44px, 5vw, 76px);
    height: clamp(44px, 5vw, 76px);
    color: var(--stage-gold);
    opacity: 0.34;
}

.bw-filigree--tl {
    top: 2px;
    left: 2px;
}

.bw-filigree--tr {
    top: 2px;
    right: 2px;
    transform: scaleX(-1);
}

.bw-filigree--bl {
    bottom: 2px;
    left: 2px;
    transform: scaleY(-1);
}

.bw-filigree--br {
    bottom: 2px;
    right: 2px;
    transform: scale(-1, -1);
}

/* ---------------- 仪式感顶部抬头 ---------------- */

.bw-head,
.bw-empty,
.bw-live,
.bw-result {
    position: relative;
    z-index: 2;
}

.bw-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 4px clamp(6px, 0.8vw, 12px);
    flex-shrink: 0;
}

.bw-head__left,
.bw-head__right {
    display: flex;
    align-items: center;
    gap: clamp(8px, 1vw, 14px);
    min-width: 0;
}

.bw-seal {
    width: clamp(34px, 3.2vw, 48px);
    height: clamp(34px, 3.2vw, 48px);
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-family: var(--bw-serif);
    font-size: clamp(16px, 1.55vw, 24px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    border: 1.5px solid var(--stage-gold);
    box-shadow: 0 0 0 3px rgba(243, 212, 138, 0.12), 0 6px 20px rgba(0, 0, 0, 0.22);
    flex-shrink: 0;
}

.bw-head__titles {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}

.bw-eyebrow {
    font-family: var(--bw-serif);
    font-size: clamp(17px, 2vw, 32px);
    font-weight: 700;
    letter-spacing: 0.08em;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.bw-subtag {
    font-size: clamp(10px, 0.82vw, 13px);
    letter-spacing: 0.16em;
    color: var(--stage-text-dim);
    white-space: nowrap;
}

.bw-count-pill,
.bw-prize {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: clamp(5px, 0.6vh, 8px) clamp(12px, 1.2vw, 18px);
    border-radius: 999px;
    background: var(--bw-glass);
    backdrop-filter: blur(10px);
    border: 1px solid var(--stage-border);
    color: var(--stage-text);
    font-size: clamp(11px, 1vw, 16px);
    font-weight: 600;
    white-space: nowrap;
}

.bw-count-pill__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--stage-gold-strong);
    box-shadow: 0 0 10px var(--stage-gold-strong);
    animation: pulseDot 2s ease-in-out infinite;
}

.bw-count-pill strong,
.bw-prize {
    color: var(--stage-gold-strong);
    font-variant-numeric: tabular-nums;
}

/* ---------------- 高定空态 ---------------- */

.bw-empty {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(14px, 2vh, 24px);
    border-radius: 26px;
    background: var(--bw-card-bg);
    border: 1px solid var(--stage-border);
    box-shadow: 0 20px 56px rgba(0, 0, 0, 0.24), inset 0 1px 0 var(--bw-rim);
    padding: 32px;
    text-align: center;
}

.bw-empty__crest {
    position: relative;
    width: clamp(86px, 9vw, 136px);
    height: clamp(86px, 9vw, 136px);
    display: grid;
    place-items: center;
}

.bw-empty__ring {
    position: absolute;
    border-radius: 50%;
    border: 1px solid var(--stage-gold);
}

.bw-empty__ring--outer {
    inset: 0;
    opacity: 0.42;
}

.bw-empty__ring--inner {
    inset: 10px;
    opacity: 0.78;
    background: var(--stage-gold-soft);
    box-shadow: 0 0 36px var(--stage-glow);
}

.bw-empty__glyph {
    position: relative;
    font-family: var(--bw-serif);
    font-size: clamp(38px, 4.2vw, 62px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.bw-empty__title {
    font-family: var(--bw-serif);
    font-size: clamp(20px, 2.3vw, 36px);
    font-weight: 700;
    letter-spacing: 0.1em;
    color: var(--stage-gold-strong);
}

.bw-empty__sub {
    font-size: clamp(13px, 1.25vw, 20px);
    color: var(--stage-text-dim);
    max-width: 34em;
    text-wrap: balance;
}

/* ---------------- 进行中：主画卷布局 ---------------- */

.bw-live {
    position: relative;
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
}

/* 新到祝福轻盈诗笺浮条 */
.bw-arrival {
    position: absolute;
    top: 4px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 8;
    display: inline-flex;
    align-items: center;
    gap: clamp(8px, 0.9vw, 12px);
    max-width: min(86%, 820px);
    padding: clamp(7px, 0.9vh, 11px) clamp(16px, 1.8vw, 26px);
    border-radius: 999px;
    background: var(--bw-card-bg);
    backdrop-filter: blur(16px);
    border: 1.5px solid var(--stage-gold);
    box-shadow: 0 14px 40px rgba(0, 0, 0, 0.34), 0 0 28px var(--stage-glow);
    pointer-events: none;
}

.bw-arrival__badge {
    padding: 2px 10px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 700;
    letter-spacing: 0.06em;
    white-space: nowrap;
}

.bw-arrival__avatar {
    width: clamp(24px, 2.2vw, 34px);
    height: clamp(24px, 2.2vw, 34px);
    border-radius: 50%;
    overflow: hidden;
    border: 1.5px solid var(--stage-gold);
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    display: grid;
    place-items: center;
    font-size: 12px;
    font-weight: 800;
    flex-shrink: 0;
}

.bw-arrival__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-arrival__name {
    font-size: clamp(12px, 1.1vw, 17px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

.bw-arrival__sep {
    color: var(--stage-text-dim);
    opacity: 0.6;
}

.bw-arrival__text {
    margin: 0;
    font-family: var(--bw-serif);
    font-size: clamp(14px, 1.35vw, 22px);
    font-weight: 600;
    color: var(--stage-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.arrival-ribbon-enter-active,
.arrival-ribbon-leave-active {
    transition: opacity 0.36s ease, transform 0.36s cubic-bezier(0.22, 1, 0.36, 1);
}

.arrival-ribbon-enter-from,
.arrival-ribbon-leave-to {
    opacity: 0;
    transform: translate(-50%, -14px) scale(0.96);
}

/* ---------------- 丝绒玻璃多轨道横向弹幕层 ---------------- */

.bw-danmaku {
    flex: 1.05;
    min-height: 0;
    display: flex;
    flex-direction: column;
    justify-content: space-evenly;
    overflow: hidden;
    position: relative;
    contain: layout style paint;
    mask-image: linear-gradient(to right, transparent 0%, black 4%, black 96%, transparent 100%);
    -webkit-mask-image: linear-gradient(to right, transparent 0%, black 4%, black 96%, transparent 100%);
}

.bw-danmaku.is-full {
    flex: 1;
}

.bw-track {
    position: relative;
    height: clamp(46px, 6.4vh, 72px);
    overflow: visible;
}

.bw-track.is-far {
    opacity: 0.88;
}

.bw-bullet {
    position: absolute;
    top: 50%;
    left: 100%;
    display: inline-flex;
    align-items: center;
    gap: clamp(7px, 0.75vw, 11px);
    padding: clamp(6px, 0.75vh, 9px) clamp(16px, 1.5vw, 24px) clamp(6px, 0.75vh, 9px) clamp(7px, 0.65vw, 10px);
    border-radius: 999px;
    background: var(--bw-glass);
    backdrop-filter: blur(12px);
    border: 1px solid var(--bw-rim);
    box-shadow: 0 8px 24px rgba(0, 0, 0, 0.22), inset 0 1px 0 rgba(255, 255, 255, 0.14);
    color: var(--stage-text);
    white-space: nowrap;
    transform: translate3d(0, -50%, 0);
    animation-name: danmakuCruise;
    animation-timing-function: linear;
    animation-iteration-count: 1;
    animation-fill-mode: forwards;
    will-change: transform;
}

.bw-bullet--warm {
    background: var(--bw-glass-warm);
}

.bw-bullet--soft {
    background: var(--bw-glass-soft);
}

.is-light .bw-bullet {
    box-shadow: 0 6px 20px rgba(130, 88, 28, 0.12), inset 0 1px 0 rgba(255, 255, 255, 0.88);
}

.bw-bullet__avatar {
    width: clamp(26px, 2.4vw, 38px);
    height: clamp(26px, 2.4vw, 38px);
    border-radius: 50%;
    overflow: hidden;
    border: 1.5px solid var(--stage-gold);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(11px, 0.95vw, 14px);
    font-weight: 800;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.bw-bullet__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-bullet__name {
    font-size: clamp(12px, 1.05vw, 17px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.bw-bullet__dot {
    color: var(--stage-text-dim);
    opacity: 0.5;
}

.bw-bullet__content {
    font-size: clamp(14px, 1.38vw, 23px);
    font-weight: 600;
    letter-spacing: 0.02em;
    color: var(--stage-text);
}

/* ---------------- 烫金喜帖诗笺卡片墙 ---------------- */

.bw-cards-wrap {
    flex: 1.08;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.bw-cards-wrap.is-full {
    flex: 1;
}

.bw-card-grid {
    flex: 1;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: clamp(12px, 1.6vw, 24px);
    min-height: 0;
}

.bw-card-grid.is-single {
    grid-template-columns: minmax(0, 580px);
    justify-content: center;
}

.bw-card-grid.is-pair {
    grid-template-columns: repeat(2, minmax(0, 480px));
    justify-content: center;
}

.bw-card-grid.is-dense {
    grid-template-rows: repeat(2, minmax(0, 1fr));
}

.bw-card {
    position: relative;
    display: flex;
    flex-direction: column;
    border-radius: clamp(16px, 1.5vw, 24px);
    background: var(--bw-card-bg);
    backdrop-filter: blur(14px);
    border: 1px solid var(--stage-border);
    box-shadow:
        0 14px 36px rgba(0, 0, 0, 0.26),
        0 2px 8px rgba(0, 0, 0, 0.14),
        inset 0 1px 0 var(--bw-rim);
    overflow: hidden;
    min-height: 0;
    scale: 1;
    animation: cardRise 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .bw-card {
    box-shadow:
        0 12px 30px rgba(132, 92, 32, 0.12),
        0 2px 8px rgba(132, 92, 32, 0.06),
        inset 0 1px 0 rgba(255, 255, 255, 0.9);
}

/* 喜帖内衬双线画框 */
.bw-card__frame {
    position: absolute;
    inset: 8px;
    border-radius: clamp(10px, 1vw, 17px);
    border: 1px solid var(--stage-border-subtle);
    pointer-events: none;
}

.bw-card__quote-mark {
    position: absolute;
    top: clamp(2px, 0.5vh, 8px);
    left: clamp(14px, 1.4vw, 22px);
    font-family: Georgia, var(--bw-serif);
    font-size: clamp(44px, 4.8vw, 76px);
    line-height: 1;
    color: var(--stage-gold);
    opacity: 0.22;
    pointer-events: none;
    user-select: none;
}

.bw-card__body {
    position: relative;
    z-index: 1;
    flex: 1;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: clamp(10px, 1.2vh, 16px);
    padding: clamp(22px, 2.4vw, 34px) clamp(20px, 2.2vw, 32px) clamp(16px, 1.8vw, 24px);
    min-height: 0;
}

.bw-card__text {
    margin: auto 0;
    font-family: var(--bw-serif);
    font-size: clamp(16px, 1.65vw, 27px);
    font-weight: 600;
    line-height: 1.55;
    letter-spacing: 0.04em;
    color: var(--stage-text);
    text-wrap: balance;
    overflow-wrap: anywhere;
    display: -webkit-box;
    -webkit-line-clamp: 4;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.bw-card__text.is-short {
    font-size: clamp(19px, 2vw, 33px);
    text-align: center;
}

.bw-card__text.is-long {
    font-size: clamp(14px, 1.3vw, 21px);
    line-height: 1.5;
}

.bw-card__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding-top: clamp(8px, 1vh, 12px);
    border-top: 1px solid var(--stage-border-subtle);
}

.bw-card__author {
    display: flex;
    align-items: center;
    gap: 9px;
    min-width: 0;
}

.bw-card__avatar {
    width: clamp(26px, 2.4vw, 38px);
    height: clamp(26px, 2.4vw, 38px);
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

.bw-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-card__name {
    font-size: clamp(12px, 1.1vw, 18px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.bw-card__sign {
    font-family: var(--bw-serif);
    font-size: clamp(11px, 0.9vw, 14px);
    letter-spacing: 0.16em;
    color: var(--stage-text-dim);
    opacity: 0.72;
    flex-shrink: 0;
}

.bw-pager {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    flex-shrink: 0;
}

.bw-pager__dot {
    width: 7px;
    height: 7px;
    border-radius: 999px;
    background: var(--stage-border);
    transition: width 0.28s ease, background-color 0.28s ease;
}

.bw-pager__dot.is-active {
    width: 24px;
    background: var(--stage-gold-strong);
}

.deck-fade-enter-active,
.deck-fade-leave-active {
    transition: opacity 0.42s ease, transform 0.42s ease;
}

.deck-fade-enter-from {
    opacity: 0;
    transform: translateY(10px);
}

.deck-fade-leave-to {
    opacity: 0;
    transform: translateY(-8px);
}

/* ==================== 结果：祝福锦鲤加冕 ==================== */

.bw-result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(18px, 2.8vh, 32px);
    padding: clamp(8px, 1.2vh, 18px) 0;
}

.bw-result__banner {
    display: flex;
    align-items: center;
    gap: clamp(14px, 2vw, 28px);
}

.bw-result__rule {
    width: clamp(36px, 6vw, 96px);
    height: 1px;
    background: linear-gradient(90deg, transparent, var(--stage-gold), transparent);
}

.bw-result__heading {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    text-align: center;
}

.bw-result__eyebrow {
    font-size: clamp(10px, 0.85vw, 13px);
    letter-spacing: 0.26em;
    color: var(--stage-text-dim);
}

.bw-result__title {
    font-family: var(--bw-serif);
    font-size: clamp(24px, 3vw, 48px);
    font-weight: 700;
    letter-spacing: 0.12em;
    color: var(--stage-gold-strong);
    text-shadow: 0 4px 28px var(--stage-glow);
}

.bw-winners {
    width: 100%;
    max-width: 1180px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(250px, 27vw, 340px), 1fr));
    gap: clamp(14px, 2vw, 28px);
}

.bw-winners.is-single {
    max-width: 620px;
}

.bw-winner-card {
    position: relative;
    display: flex;
    flex-direction: column;
    gap: clamp(14px, 2vh, 22px);
    padding: clamp(22px, 2.5vw, 36px);
    border-radius: clamp(18px, 1.9vw, 28px);
    background: var(--bw-card-bg);
    backdrop-filter: blur(16px);
    border: 1.5px solid var(--stage-gold);
    box-shadow: 0 22px 54px rgba(0, 0, 0, 0.34), 0 0 38px var(--stage-glow);
    scale: 1;
    animation: cardRise 0.55s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .bw-winner-card {
    box-shadow: 0 16px 40px rgba(132, 92, 32, 0.16);
}

.bw-winner-card__frame {
    position: absolute;
    inset: 10px;
    border-radius: clamp(12px, 1.2vw, 20px);
    border: 1px solid var(--stage-border-subtle);
    pointer-events: none;
}

.bw-winner-card__top {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.bw-winner-card__rank,
.bw-winner-card__prize {
    padding: 4px 12px;
    border-radius: 999px;
    font-size: clamp(11px, 0.95vw, 15px);
    font-weight: 800;
}

.bw-winner-card__rank {
    background: linear-gradient(135deg, #ffe7a6 0%, #dda136 100%);
    color: #361600;
}

.bw-winner-card__prize {
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
}

.bw-winner-card__quote-wrap {
    position: relative;
    z-index: 1;
    padding: 8px 0;
}

.bw-winner-card__mark {
    display: block;
    font-family: Georgia, var(--bw-serif);
    font-size: clamp(36px, 3.6vw, 56px);
    line-height: 0.7;
    color: var(--stage-gold);
    opacity: 0.34;
    margin-bottom: 6px;
}

.bw-winner-card__quote {
    margin: 0;
    font-family: var(--bw-serif);
    font-size: clamp(18px, 1.95vw, 31px);
    font-weight: 700;
    line-height: 1.5;
    letter-spacing: 0.04em;
    color: var(--stage-text);
    text-wrap: balance;
    overflow-wrap: anywhere;
}

.bw-winner-card__author {
    position: relative;
    z-index: 1;
    margin-top: auto;
    display: flex;
    align-items: center;
    gap: 12px;
    padding-top: 12px;
    border-top: 1px dashed var(--stage-border);
}

.bw-winner-card__avatar {
    width: clamp(38px, 3.6vw, 54px);
    height: clamp(38px, 3.6vw, 54px);
    border-radius: 50%;
    overflow: hidden;
    border: 2px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    font-weight: 800;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.bw-winner-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-winner-card__who {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}

.bw-winner-card__name {
    font-size: clamp(15px, 1.45vw, 23px);
    font-weight: 800;
    color: var(--stage-gold-strong);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.bw-winner-card__tag {
    font-size: clamp(11px, 0.9vw, 14px);
    color: var(--stage-text-dim);
}

@keyframes danmakuCruise {
    0% {
        transform: translate3d(0, -50%, 0);
    }
    100% {
        transform: translate3d(calc(-100% - 108vw), -50%, 0);
    }
}

@keyframes cardRise {
    from {
        opacity: 0;
        transform: translateY(16px) scale(0.96);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

@keyframes moteFloat {
    0%,
    100% {
        opacity: 0;
        transform: translate3d(0, 12px, 0) scale(0.7);
    }
    45% {
        opacity: 0.65;
        transform: translate3d(6px, -14px, 0) scale(1.1);
    }
    85% {
        opacity: 0.2;
        transform: translate3d(-4px, -28px, 0) scale(0.85);
    }
}

@keyframes pulseDot {
    0%,
    100% {
        opacity: 1;
        transform: scale(1);
    }
    50% {
        opacity: 0.45;
        transform: scale(0.82);
    }
}

@media (forced-colors: active) {
    .bw-card,
    .bw-bullet,
    .bw-winner-card,
    .bw-arrival {
        border: 1px solid CanvasText;
    }
}

@media (prefers-reduced-motion: reduce) {
    .bw-mote,
    .bw-count-pill__dot {
        animation: none;
    }
    .bw-bullet {
        animation: none;
        position: static;
        transform: none;
    }
    .bw-track {
        display: flex;
        gap: 10px;
        align-items: center;
        overflow: hidden;
    }
    .bw-card,
    .bw-winner-card {
        animation: none;
    }
}
</style>
