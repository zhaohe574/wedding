<template>
    <div
        class="bw-stage"
        :class="[
            `is-${mode}`,
            `is-display-${displayMode}`,
            { 'is-light': isLightTheme, 'is-compact': compact }
        ]"
    >
        <!-- 顶部抬头 -->
        <header class="bw-head">
            <div class="bw-head__left">
                <span class="bw-mode-pill">浪漫祝福墙</span>
                <span class="bw-eyebrow">{{ roundTitle || '浪漫祝福弹幕墙' }}</span>
            </div>
            <div class="bw-head__right">
                <span class="bw-count-pill">已上墙 <strong>{{ blessings.length }}</strong> 条祝福</span>
                <span v-if="prizeName" class="bw-prize">锦鲤奖品 · {{ prizeName }}</span>
            </div>
        </header>

        <!-- ==================== 进行中：多轨道弹幕 + 精选卡片墙 ==================== -->
        <template v-if="mode === 'race'">
            <div v-if="blessings.length === 0" class="bw-empty">
                <div class="bw-empty__icon">囍</div>
                <div class="bw-empty__title">微信扫码送上新婚祝福</div>
                <div class="bw-empty__sub">祝福语与合影通过安全审核后将实时浪漫上墙</div>
            </div>

            <div v-else class="bw-live">
                <aside v-if="arrival" :key="arrival.id" class="arrival">
                    <img v-if="arrival.image_url && canRenderImg(arrival.image_url)" :src="arrival.image_url" alt="" @error="markImgFailed(arrival.image_url)" />
                    <p>{{ arrival.content }}</p>
                    <span>{{ arrival.display_nickname }}</span>
                </aside>
                <!-- 多轨道防重叠横向弹幕层 -->
                <div
                    v-if="displayMode === 'danmaku' || displayMode === 'mixed'"
                    class="bw-danmaku"
                    :class="{ 'is-full': displayMode === 'danmaku' }"
                >
                    <div
                        v-for="(track, tIdx) in danmakuTracks"
                        :key="`track_${tIdx}`"
                        class="bw-track"
                    >
                        <div
                            v-for="item in track"
                            :key="item.key"
                            class="bw-bullet"
                            :class="{
                                'is-highlight': item.styleType === 'highlight',
                                'is-photo': Boolean(item.imageUrl)
                            }"
                            :style="item.style"
                        >
                            <span class="bw-bullet__avatar">
                                <img
                                    v-if="canRenderImg(item.avatar)"
                                    :src="item.avatar"
                                    alt=""
                                    @error="markImgFailed(item.avatar)"
                                />
                                <span v-else>{{ avatarInitial(item.nickname) }}</span>
                            </span>
                            <span class="bw-bullet__name">{{ item.nickname }}：</span>
                            <span class="bw-bullet__content">{{ item.content }}</span>
                            <img
                                v-if="item.imageUrl && canRenderImg(item.imageUrl)"
                                :src="item.imageUrl"
                                class="bw-bullet__thumb"
                                alt=""
                                @error="markImgFailed(item.imageUrl)"
                            />
                        </div>
                    </div>
                </div>

                <!-- 精选照片 / 高亮祝福卡片轮播墙 -->
                <div
                    v-if="displayMode === 'card_wall' || displayMode === 'mixed'"
                    class="bw-cards-wrap"
                    :class="{ 'is-full': displayMode === 'card_wall' }"
                >
                    <div class="bw-card-grid" :class="{ 'is-dense': displayMode === 'card_wall' }">
                        <article
                            v-for="card in visibleCards"
                            :key="card.id"
                            class="bw-card"
                            :class="{
                                'has-photo': Boolean(card.image_url && canRenderImg(card.image_url)),
                                'is-highlight': card.style_type === 'highlight'
                            }"
                        >
                            <div v-if="card.image_url && canRenderImg(card.image_url)" class="bw-card__photo">
                                <img
                                    :src="card.image_url"
                                    alt=""
                                    @error="markImgFailed(card.image_url)"
                                />
                            </div>
                            <div class="bw-card__body">
                                <p class="bw-card__text">“{{ card.content }}”</p>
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
                            </div>
                        </article>
                    </div>
                </div>
            </div>
        </template>

        <!-- ==================== 结果：弹幕抓锦鲤聚光灯揭晓 ==================== -->
        <template v-else>
            <div class="bw-result">
                <div class="bw-result__banner">
                    <span class="bw-result__title">
                        {{ winnerRows.length ? '祝福锦鲤幸运揭晓' : '本轮暂无中奖锦鲤' }}
                    </span>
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
                        :style="{ animationDelay: `${Math.min(idx, 10) * 80}ms` }"
                    >
                        <div class="bw-winner-card__top">
                            <span class="bw-winner-card__rank">锦鲤 NO.{{ item.rank }}</span>
                            <span v-if="item.prizeName || prizeName" class="bw-winner-card__prize">
                                {{ item.prizeName || prizeName }}
                            </span>
                        </div>

                        <div
                            v-if="item.blessingImageUrl && canRenderImg(item.blessingImageUrl)"
                            class="bw-winner-card__photo"
                        >
                            <img
                                :src="item.blessingImageUrl"
                                alt=""
                                @error="markImgFailed(item.blessingImageUrl)"
                            />
                        </div>

                        <p class="bw-winner-card__quote">“{{ item.blessingContent }}”</p>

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
                            <span class="bw-winner-card__name">{{ item.display_nickname }}</span>
                        </div>
                    </article>
                </div>
            </div>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import type { BlessingDisplayMode, BlessingItem } from '~/utils/wedding-screen-protocol'

interface BlessingWinnerRow {
    guest_key: string
    rank: number
    display_nickname: string
    display_avatar: string
    blessingContent: string
    blessingImageUrl: string
    prizeName: string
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

// ---------------- 多轨道防重叠弹幕 ----------------

const danmakuTracks = computed(() => {
    const trackCount = displayMode.value === 'danmaku' ? 6 : 3
    const tracks: Array<
        Array<{
            key: string
            nickname: string
            avatar: string
            content: string
            imageUrl: string
            styleType: string
            style: Record<string, string>
        }>
    > = Array.from({ length: trackCount }, () => [])

    const pool = (props.blessings || []).slice(0, 24)
    pool.forEach((b, idx) => {
        const trackIdx = idx % trackCount
        const slotInTrack = Math.floor(idx / trackCount)
        const durationSec = 15 + (trackIdx % 3) * 2.5
        // 同轨道按 slot 错峰 4.5s，确保气泡首尾分离不重叠
        const delaySec = -(slotInTrack * 4.6 + trackIdx * 1.15)
        tracks[trackIdx].push({
            key: `dm_${b.id}_${idx}`,
            nickname: String(b.display_nickname || '幸运宾客'),
            avatar: String(b.display_avatar || ''),
            content: String(b.content || ''),
            imageUrl: String(b.image_url || ''),
            styleType: String(b.style_type || 'normal'),
            style: {
                animationDuration: `${durationSec.toFixed(1)}s`,
                animationDelay: `${delaySec.toFixed(2)}s`
            }
        })
    })
    return tracks
})

// ---------------- 精选卡片轮播 ----------------

const cardPool = computed<BlessingItem[]>(() => {
    const list = props.blessings || []
    const featured = list.filter((b) => Boolean(b.image_url) || b.style_type === 'highlight')
    const regular = list.filter((b) => !b.image_url && b.style_type !== 'highlight')
    return [...featured, ...regular]
})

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
    () => [props.mode, totalCardPages.value],
    () => {
        clearCarousel()
        if (props.mode === 'race' && totalCardPages.value > 1 && typeof window !== 'undefined') {
            carouselTimer = window.setInterval(() => {
                cardPage.value = (cardPage.value + 1) % totalCardPages.value
            }, 6000)
        } else {
            cardPage.value = 0
        }
    },
    { immediate: true }
)

const arrival = ref<BlessingItem | null>(null)
let focusTimer: ReturnType<typeof setTimeout> | undefined
watch(() => props.blessings?.[0]?.id, (id, old) => {
    if (arrival.value && !props.blessings.some(b => b.id === arrival.value?.id)) arrival.value = null
    if (!id || id <= (old || 0) || props.mode !== 'race') return
    if (arrival.value) return
    arrival.value = props.blessings[0] || null
    focusTimer = setTimeout(() => { arrival.value = null }, 3200)
})
onUnmounted(() => {
    clearTimeout(focusTimer)
    clearCarousel()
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
            blessingImageUrl: String(detail.blessing_image_url || item?.blessing_image_url || '').trim(),
            prizeName: String(item?.prize_name || '').trim()
        }
    })
})
</script>

<style scoped>
.bw-stage {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.4vh, 16px);
    overflow: hidden;
}

.bw-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.bw-head__left,
.bw-head__right {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.bw-mode-pill {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 800;
    white-space: nowrap;
}

.bw-eyebrow {
    font-size: clamp(15px, 1.8vw, 28px);
    font-weight: 800;
    color: var(--stage-text);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.bw-count-pill,
.bw-prize {
    padding: 4px 12px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-text);
    font-size: clamp(11px, 1vw, 15px);
    font-weight: 600;
    white-space: nowrap;
}

.bw-count-pill strong,
.bw-prize {
    color: var(--stage-gold-strong);
}

/* ---------------- 空态 ---------------- */

.bw-empty {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    border-radius: 20px;
    background: var(--stage-surface-card);
    border: 1px dashed var(--stage-border);
    padding: 24px;
    text-align: center;
}

.bw-empty__icon {
    font-size: clamp(40px, 4.6vw, 68px);
}

.bw-empty__title {
    font-size: clamp(18px, 2vw, 30px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

.bw-empty__sub {
    font-size: clamp(12px, 1.15vw, 18px);
    color: var(--stage-text-dim);
}

/* ---------------- 进行中：弹幕 + 卡片 ---------------- */

.bw-live {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.4vh, 18px);
}

.bw-danmaku {
    flex: 0.95;
    min-height: 0;
    display: flex;
    flex-direction: column;
    justify-content: space-around;
    overflow: hidden;
    position: relative;
}

.bw-danmaku.is-full {
    flex: 1;
}

.bw-track {
    position: relative;
    height: clamp(40px, 5.8vh, 62px);
    overflow: hidden;
}

.bw-bullet {
    position: absolute;
    top: 50%;
    left: 100%;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 5px 14px 5px 6px;
    border-radius: 999px;
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.2);
    color: var(--stage-text);
    white-space: nowrap;
    transform: translate3d(0, -50%, 0);
    animation: danmakuScroll linear infinite;
    will-change: transform;
}

.is-light .bw-bullet {
    box-shadow: 0 4px 14px rgba(140, 98, 32, 0.14);
}

.bw-bullet.is-highlight,
.bw-bullet.is-photo {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 6px 24px var(--stage-glow);
}

.bw-bullet__avatar {
    width: clamp(24px, 2.3vw, 34px);
    height: clamp(24px, 2.3vw, 34px);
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

.bw-bullet__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-bullet__name {
    font-size: clamp(12px, 1.1vw, 17px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.bw-bullet__content {
    font-size: clamp(13px, 1.25vw, 19px);
    font-weight: 600;
    color: var(--stage-text);
}

.bw-bullet__thumb {
    width: clamp(24px, 2.4vw, 34px);
    height: clamp(24px, 2.4vw, 34px);
    border-radius: 6px;
    object-fit: cover;
    border: 1px solid var(--stage-border);
}

/* ---------------- 精选卡片墙 ---------------- */

.bw-cards-wrap {
    flex: 1.15;
    min-height: 0;
    display: flex;
    align-items: stretch;
}

.bw-cards-wrap.is-full {
    flex: 1;
}

.bw-card-grid {
    flex: 1;
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: clamp(10px, 1.4vw, 20px);
    min-height: 0;
}

.bw-card-grid.is-dense {
    grid-template-rows: repeat(2, minmax(0, 1fr));
}

.bw-card {
    display: flex;
    flex-direction: column;
    border-radius: clamp(14px, 1.4vw, 22px);
    background: var(--stage-surface-card);
    border: 1.5px solid var(--stage-border);
    overflow: hidden;
    min-height: 0;
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.22);
}

.is-light .bw-card {
    box-shadow: 0 10px 24px rgba(140, 98, 32, 0.14);
}

.bw-card.is-highlight {
    border-color: var(--stage-gold-strong);
    box-shadow: 0 12px 32px var(--stage-glow);
}

.bw-card__photo {
    flex: 1.1;
    min-height: 0;
    overflow: hidden;
    background: rgba(0, 0, 0, 0.18);
}

.bw-card__photo img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.bw-card__body {
    flex: 1;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 8px;
    padding: clamp(12px, 1.4vw, 20px);
    min-height: 0;
}

.bw-card__text {
    margin: 0;
    font-size: clamp(13px, 1.35vw, 22px);
    font-weight: 700;
    line-height: 1.45;
    color: var(--stage-text);
    display: -webkit-box;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.bw-card__author {
    display: flex;
    align-items: center;
    gap: 8px;
}

.bw-card__avatar {
    width: clamp(24px, 2.3vw, 34px);
    height: clamp(24px, 2.3vw, 34px);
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
    font-size: clamp(12px, 1.05vw, 16px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* ==================== 结果：弹幕锦鲤聚光灯 ==================== */

.bw-result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(14px, 2.2vh, 26px);
}

.bw-result__title {
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 900;
    letter-spacing: 0.08em;
    color: var(--stage-gold-strong);
    text-shadow: 0 4px 24px var(--stage-glow);
}

.bw-winners {
    width: 100%;
    max-width: 1120px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(220px, 26vw, 320px), 1fr));
    gap: clamp(12px, 1.8vw, 24px);
}

.bw-winners.is-single {
    max-width: 560px;
}

.bw-winner-card {
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.4vh, 16px);
    padding: clamp(16px, 2vw, 28px);
    border-radius: clamp(16px, 1.8vw, 26px);
    background: var(--stage-surface-card);
    border: 2px solid var(--stage-gold);
    box-shadow: 0 18px 46px rgba(0, 0, 0, 0.3), 0 0 36px var(--stage-glow);
    animation: cardRise 0.5s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.is-light .bw-winner-card {
    box-shadow: 0 14px 34px rgba(140, 98, 32, 0.18);
}

.bw-winner-card__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.bw-winner-card__rank,
.bw-winner-card__prize {
    padding: 3px 10px;
    border-radius: 999px;
    font-size: clamp(11px, 0.95vw, 14px);
    font-weight: 800;
}

.bw-winner-card__rank {
    background: linear-gradient(135deg, #ffe59e 0%, #e0a63b 100%);
    color: #3a1900;
}

.bw-winner-card__prize {
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
}

.bw-winner-card__photo {
    height: clamp(110px, 18vh, 200px);
    border-radius: 12px;
    overflow: hidden;
    border: 1px solid var(--stage-border);
}

.bw-winner-card__photo img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.bw-winner-card__quote {
    margin: 0;
    font-size: clamp(16px, 1.7vw, 26px);
    font-weight: 800;
    line-height: 1.45;
    color: var(--stage-text);
}

.bw-winner-card__author {
    margin-top: auto;
    display: flex;
    align-items: center;
    gap: 10px;
    padding-top: 8px;
    border-top: 1px dashed var(--stage-border-subtle);
}

.bw-winner-card__avatar {
    width: clamp(32px, 3.2vw, 46px);
    height: clamp(32px, 3.2vw, 46px);
    border-radius: 50%;
    overflow: hidden;
    border: 2px solid var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
    font-weight: 800;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.bw-winner-card__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.bw-winner-card__name {
    font-size: clamp(14px, 1.4vw, 22px);
    font-weight: 800;
    color: var(--stage-gold-strong);
}

@keyframes danmakuScroll {
    0% {
        transform: translate3d(0, -50%, 0);
    }
    100% {
        transform: translate3d(calc(-100% - 105vw), -50%, 0);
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
    .bw-bullet {
        animation: none;
        position: static;
        transform: none;
    }
    .bw-track {
        display: flex;
        gap: 10px;
        align-items: center;
    }
    .bw-winner-card {
        animation: none;
    }
}
.arrival { position:absolute; z-index:5; inset:12% 20%; display:grid; place-content:center; justify-items:center; padding:4%; background:radial-gradient(ellipse,#4c3428,#170f0bf5); color:#ffe7bf; text-align:center; border:1px solid #f2d09266; border-radius:2vh; box-shadow:0 3vh 7vh #02000066; animation:arrive 3.2s both; }
.arrival img { max-height:22vh; max-width:80%; border-radius:1vh; }
.arrival p { font:500 4vh/1.4 "Songti SC",SimSun,serif; margin:2vh 0; overflow-wrap:anywhere; display:-webkit-box; -webkit-line-clamp:3; -webkit-box-orient:vertical; overflow:hidden; }
.arrival span { font-size:2.6vh; }
@keyframes arrive { 0%,100% { opacity:0; transform:translateY(2vh); } 16%,86% { opacity:1; transform:none; } }
</style>
