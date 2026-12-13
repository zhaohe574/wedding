<template>
    <page-shell
        title="婚礼声音纪念卡"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
        :nav-capsule-avoid="true"
    >
        <template #nav-right>
            <button
                v-if="card"
                class="nav-share press-spring"
                open-type="share"
                aria-label="转发声音纪念卡"
            >
                <tn-icon name="share" :size="28" />
            </button>
        </template>
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <view v-if="loading" class="state">
                <view class="sk sk--hero" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="errorText && !card" class="state state--center">
                <text class="state__title">纪念卡暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn press-spring" @tap="load">
                    <text class="state__btn-t">重新加载</text>
                </view>
            </view>

            <template v-else-if="card">
                <!-- 电影感照片轮播（点图全屏预览保存） -->
                <view class="hero">
                    <swiper
                        v-if="photoUrls.length"
                        class="hero__swiper"
                        circular
                        autoplay
                        :interval="4600"
                        :duration="700"
                        @change="onSwiperChange"
                    >
                        <swiper-item v-for="(photo, idx) in photoUrls" :key="`${photo}-${idx}`">
                            <image
                                class="hero__img"
                                :src="photo"
                                mode="aspectFill"
                                @tap="previewHeroPhoto(idx)"
                            />
                        </swiper-item>
                    </swiper>
                    <view v-else class="hero__fallback" />
                    <view class="hero__shade" />

                    <view class="hero__content">
                        <text class="hero__eyebrow">WEDDING SOUND MEMORIAL</text>
                        <text class="hero__names t-balance">{{ card.couple_names || '婚礼声音纪念卡' }}</text>
                        <view class="hero__meta">
                            <text v-if="card.service_date" class="hero__meta-t t-num">{{
                                card.service_date
                            }}</text>
                            <text v-if="card.venue_name" class="hero__meta-t ellipsis">{{
                                card.venue_name
                            }}</text>
                        </view>
                    </view>

                    <view v-if="card.status !== 'published'" class="hero__draft">
                        <text class="hero__draft-t">内部预览 · 待点亮</text>
                    </view>

                    <view v-if="photoUrls.length > 1" class="hero__dots">
                        <view
                            v-for="(_, idx) in photoUrls"
                            :key="`dot-${idx}`"
                            class="hero__dot"
                            :class="{ 'is-on': idx === photoIndex }"
                        />
                    </view>
                </view>

                <!-- 声音章节回听 + 一键整场连播 -->
                <view class="chapters">
                    <view class="chapters__head">
                        <view>
                            <text class="chapters__title">原声章节回听</text>
                            <text class="chapters__meta t-num">{{ chapterCount }} 幕 · {{ trackCount }} 首</text>
                        </view>
                        <view
                            v-if="playableQueue.length"
                            class="playall press-spring"
                            @tap="startPlayAll"
                        >
                            <tn-icon name="play-fill" :size="20" />
                            <text class="playall__t">连播整场</text>
                        </view>
                    </view>

                    <view
                        v-for="(chapter, chapterIndex) in card.chapters"
                        :key="`${chapter.act_code}-${chapterIndex}`"
                        class="chapter"
                    >
                        <view class="chapter__head">
                            <text class="chapter__no t-num">ACT 0{{ chapterIndex + 1 }}</text>
                            <text class="chapter__title">{{ chapter.act_title || '仪式章节' }}</text>
                        </view>

                        <view
                            v-for="(track, trackIndex) in chapter.tracks"
                            :key="`${chapterIndex}-${trackIndex}`"
                            class="track"
                            :class="{ 'is-active': isTrackPlaying(chapterIndex, trackIndex) }"
                        >
                            <view
                                class="track__row"
                                @tap="playTrack(track, chapterIndex, trackIndex)"
                            >
                                <view
                                    class="track__play"
                                    :class="{ 'is-on': isTrackPlaying(chapterIndex, trackIndex) }"
                                >
                                    <view v-if="isTrackPlaying(chapterIndex, trackIndex)" class="pause-bars">
                                        <view class="pause-bar" />
                                        <view class="pause-bar" />
                                    </view>
                                    <view v-else class="play-tri">
                                        <tn-icon name="play-fill" :size="20" />
                                    </view>
                                </view>
                                <view class="track__meta">
                                    <text class="track__title ellipsis">{{
                                        track.track_title || '未命名配乐'
                                    }}</text>
                                    <text class="track__sub t-num">{{ track.scenes.length }} 场景 Cue</text>
                                </view>
                            </view>

                            <view v-if="track.scenes.length" class="chips">
                                <view
                                    v-for="scene in track.scenes"
                                    :key="scene.scene_no"
                                    class="chip press-spring"
                                    :class="{
                                        'is-on': isScenePlaying(chapterIndex, trackIndex, scene.scene_no)
                                    }"
                                    @tap.stop="playScene(track, scene, chapterIndex, trackIndex)"
                                >
                                    <text class="chip__sec t-num">{{ fmtTime(scene.cue_sec) }}</text>
                                    <text class="chip__label">{{ scene.cue_button_label || scene.title }}</text>
                                </view>
                            </view>
                        </view>
                    </view>

                    <view v-if="!card.chapters.length" class="empty">
                        <text class="empty__title">原声章节整理中</text>
                    </view>
                </view>

                <!-- 铁三角联名名片 -->
                <view v-if="card.crew_cards.length" class="crew">
                    <view class="crew__head">
                        <text class="crew__title">本场铁三角团队</text>
                        <text class="crew__sub">轻触查档期</text>
                    </view>
                    <view class="crew__list">
                        <view
                            v-for="member in card.crew_cards"
                            :key="member.staff_id"
                            class="member press-spring"
                            @tap="openProfile(member)"
                        >
                            <image
                                v-if="member.avatar"
                                class="member__avatar"
                                :src="imgUrl(member.avatar)"
                                mode="aspectFill"
                            />
                            <view v-else class="member__avatar member__avatar--init">
                                <text class="member__init">{{ member.name.slice(0, 1) }}</text>
                            </view>
                            <view class="member__main">
                                <text class="member__name">{{ member.name }}</text>
                                <text class="member__role ellipsis">{{
                                    member.category_name || member.role_label
                                }}</text>
                            </view>
                            <text class="member__tag">{{ member.role_label }}</text>
                            <tn-icon name="right" :size="20" />
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 吸底可拖动 Seek Mini-Player + 连播开关 -->
        <template #bottom>
            <wedding-mini-player
                v-if="card && card.chapters.length"
                :playing="player.playing"
                :title="player.currentTrackTitle"
                placeholder="轻触章节重温原声"
                :scene-no="player.currentSceneNo"
                :current-time="player.currentTime"
                :duration="player.duration"
                :has-right="true"
                @toggle="togglePlay"
                @seek="onSeek"
            >
                <template #right>
                    <view
                        class="loop-btn press-spring"
                        :class="{ 'is-on': autoAdvance }"
                        @tap="toggleAutoAdvance"
                    >
                        <text class="loop-btn__t">{{ autoAdvance ? '连播开' : '单曲' }}</text>
                    </view>
                </template>
            </wedding-mini-player>
        </template>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { onLoad, onShareAppMessage, onShareTimeline, onUnload } from '@dcloudio/uni-app'
import { getWeddingMemorialCard } from '@/api/wedding-live'
import type {
    WeddingLiveMemorialCard,
    WeddingLiveMemorialCardChapterTrack,
    WeddingLiveMemorialCardCrew
} from '@/api/wedding-live'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload } from '@/utils/wedding-share'
import { useWeddingAudioEngine } from '../../composables/useWeddingAudioEngine'
import WeddingMiniPlayer from '../../components/wedding-mini-player.vue'

interface PlayableTrackRef {
    chapterIndex: number
    trackIndex: number
    track: WeddingLiveMemorialCardChapterTrack
}

const navPx = getNavBarHeight()
const engine = useWeddingAudioEngine()
const player = engine.state

const shareToken = ref('')
const orderId = ref(0)
const loading = ref(true)
const errorText = ref('')
const card = ref<WeddingLiveMemorialCard | null>(null)
const photoIndex = ref(0)
const playingKey = ref('')
const autoAdvance = ref(true)

const photoUrls = computed(() =>
    (card.value?.photos || []).map((u) => imgUrl(u)).filter(Boolean)
)
const chapterCount = computed(() => card.value?.chapters?.length || 0)
const playableQueue = computed<PlayableTrackRef[]>(() => {
    const q: PlayableTrackRef[] = []
    ;(card.value?.chapters || []).forEach((ch, ci) => {
        ;(ch.tracks || []).forEach((tr, ti) => {
            if (tr.audio_url) q.push({ chapterIndex: ci, trackIndex: ti, track: tr })
        })
    })
    return q
})
const trackCount = computed(() =>
    (card.value?.chapters || []).reduce((sum, ch) => sum + (ch.tracks?.length || 0), 0)
)

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function buildKey(ci: number, ti: number) {
    return `${ci}-${ti}`
}

function isTrackPlaying(ci: number, ti: number) {
    return player.playing && playingKey.value === buildKey(ci, ti)
}

function isScenePlaying(ci: number, ti: number, sceneNo: number) {
    return isTrackPlaying(ci, ti) && player.currentSceneNo === sceneNo
}

function playTrack(track: WeddingLiveMemorialCardChapterTrack, ci: number, ti: number) {
    if (!track.audio_url) {
        toast.info('该章节未配置音频')
        return
    }
    const first = track.scenes?.[0]
    playingKey.value = buildKey(ci, ti)
    engine.playCue({
        url: track.audio_url,
        title: track.track_title || first?.title || '婚礼配乐',
        sceneNo: Number(first?.scene_no || 0),
        cueSec: Number(first?.cue_sec || 0)
    })
}

function playScene(
    track: WeddingLiveMemorialCardChapterTrack,
    scene: WeddingLiveMemorialCardChapterTrack['scenes'][number],
    ci: number,
    ti: number
) {
    if (!track.audio_url) {
        toast.info('该场景未配置音频')
        return
    }
    haptic('light', 'memorial-cue')
    playingKey.value = buildKey(ci, ti)
    engine.playCue({
        url: track.audio_url,
        title: track.track_title || scene.title || '婚礼配乐',
        sceneNo: Number(scene.scene_no || 0),
        cueSec: Number(scene.cue_sec || 0)
    })
}

function startPlayAll() {
    const first = playableQueue.value[0]
    if (!first) return
    autoAdvance.value = true
    haptic('light', 'memorial-playall')
    playTrack(first.track, first.chapterIndex, first.trackIndex)
}

function handleTrackEnded() {
    if (!autoAdvance.value) return
    const q = playableQueue.value
    if (!q.length) return
    const idx = q.findIndex((item) => buildKey(item.chapterIndex, item.trackIndex) === playingKey.value)
    const next = idx >= 0 && idx + 1 < q.length ? q[idx + 1] : null
    if (next) {
        playTrack(next.track, next.chapterIndex, next.trackIndex)
    }
}

function togglePlay() {
    if (!player.currentUrl) {
        startPlayAll()
        return
    }
    engine.togglePlay()
}

function onSeek(sec: number) {
    engine.seek(sec)
}

function toggleAutoAdvance() {
    autoAdvance.value = !autoAdvance.value
    toast.info(autoAdvance.value ? '已开启整场原声连播' : '已切换为单曲播放')
}

function onSwiperChange(e: any) {
    photoIndex.value = Number(e?.detail?.current || 0)
}

function previewHeroPhoto(idx: number) {
    if (!photoUrls.value.length) return
    uni.previewImage({ urls: photoUrls.value, current: photoUrls.value[idx] })
}

function openProfile(member: WeddingLiveMemorialCardCrew) {
    const url = member.profile_path || `/packages/pkg-catalog/pages/staff-detail/staff-detail?id=${member.staff_id}`
    uni.navigateTo({ url })
}

async function load() {
    if (!shareToken.value && orderId.value <= 0) {
        loading.value = false
        errorText.value = '缺少纪念卡参数'
        return
    }
    loading.value = true
    errorText.value = ''
    try {
        const data = await getWeddingMemorialCard({
            ...(shareToken.value ? { token: shareToken.value } : {}),
            ...(orderId.value > 0 ? { order_id: orderId.value } : {})
        })
        card.value = data
        if (!shareToken.value && data?.couple_share_token) {
            shareToken.value = String(data.couple_share_token).trim()
        }
    } catch (err: any) {
        card.value = null
        errorText.value = String(err?.message || '纪念卡加载失败')
    } finally {
        loading.value = false
    }
}

function shareQuery() {
    if (shareToken.value) return `token=${encodeURIComponent(shareToken.value)}`
    return orderId.value > 0 ? `order_id=${orderId.value}` : ''
}

function shareTitle() {
    const names = card.value?.couple_names
    return names ? `${names} · 婚礼声音纪念卡` : '婚礼声音纪念卡'
}

onShareAppMessage(() =>
    buildWeddingSharePayload('memorial_card', {
        token: shareToken.value,
        orderId: orderId.value,
        groomName: card.value?.groom_name,
        brideName: card.value?.bride_name,
        coupleNames: card.value?.couple_names,
        imageUrls: photoUrls.value
    })
)

onShareTimeline(() => ({
    title: shareTitle(),
    query: shareQuery(),
    imageUrl: photoUrls.value[0] || undefined
}))

onLoad((options: any) => {
    shareToken.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    engine.setOnEnded(handleTrackEnded)
    void load()
})

onUnload(() => {
    engine.setOnEnded(null)
    engine.pause()
})
</script>

<style lang="scss" scoped>
.nav-share {
    width: 68rpx;
    height: 68rpx;
    margin: 0;
    padding: 0;
    line-height: 1;
    border-radius: var(--r-pill);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-ink);
    display: flex;
    align-items: center;
    justify-content: center;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}

.nav-share::after {
    border: none;
}

.stage {
    min-height: 100vh;
    background: linear-gradient(180deg, var(--c-stage-bg-top) 0%, var(--c-stage-bg) 36%, var(--c-stage-bg) 100%);
    color: var(--c-stage-ink);
}

.state {
    padding: var(--sp-4);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state--center {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.state__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.state__btn {
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.state__btn-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.sk {
    border-radius: var(--r-xl);
    background: var(--c-stage-surface);
}

.sk--hero {
    height: 460rpx;
}

.sk--card {
    height: 280rpx;
}

.hero {
    position: relative;
    margin: var(--sp-2) var(--page-gutter) 0;
    height: 520rpx;
    border-radius: var(--r-xl);
    overflow: hidden;
    border: 1rpx solid var(--c-stage-line-strong);
    box-shadow: var(--shadow-stage-gold);
}

.hero__swiper,
.hero__img,
.hero__fallback {
    width: 100%;
    height: 100%;
}

.hero__fallback {
    background: linear-gradient(135deg, var(--c-stage-surface-2) 0%, var(--c-stage-bg) 100%);
}

.hero__shade {
    position: absolute;
    inset: 0;
    background: linear-gradient(180deg, var(--c-stage-scrim-top) 0%, var(--c-stage-scrim-mid) 62%, var(--c-stage-scrim-bot) 100%);
    pointer-events: none;
}

.hero__content {
    position: absolute;
    left: var(--sp-4);
    right: var(--sp-4);
    bottom: var(--sp-5);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    pointer-events: none;
}

.hero__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-20);
    letter-spacing: 0.14em;
    color: var(--c-stage-gold);
}

.hero__names {
    font-size: var(--fs-46);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.hero__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.hero__meta-t {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.hero__draft {
    position: absolute;
    top: var(--sp-3);
    right: var(--sp-3);
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.hero__draft-t {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.hero__dots {
    position: absolute;
    left: 0;
    right: 0;
    bottom: var(--sp-2);
    display: flex;
    justify-content: center;
    gap: 10rpx;
}

.hero__dot {
    width: 12rpx;
    height: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-ink-muted);
}

.hero__dot.is-on {
    width: 32rpx;
    background: var(--c-stage-gold);
}

.chapters,
.crew {
    padding: var(--sp-4) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.chapters__head,
.crew__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.chapters__title,
.crew__title {
    display: block;
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.chapters__meta,
.crew__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.playall {
    padding: 12rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
}

.playall__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
}

.chapter {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.chapter__head {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
}

.chapter__no {
    font-family: var(--font-serif);
    font-size: var(--fs-20);
    color: var(--c-stage-gold);
    letter-spacing: 0.08em;
}

.chapter__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.track {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.track.is-active {
    border-color: var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
}

.track__row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.track__play {
    width: 68rpx;
    height: 68rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.track__play.is-on {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
    color: var(--c-stage-on-gold);
}

.play-tri {
    transform: translateX(2rpx);
}

.pause-bars {
    display: flex;
    gap: 6rpx;
}

.pause-bar {
    width: 6rpx;
    height: 20rpx;
    border-radius: var(--r-2);
    background: var(--c-stage-on-gold);
}

.track__meta {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.track__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.track__sub {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.chip {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.chip.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.chip__sec {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.chip__label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink);
}

.crew__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.member {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink-3);
    display: flex;
    align-items: center;
    gap: var(--sp-3);
}

.member__avatar {
    width: 80rpx;
    height: 80rpx;
    border-radius: var(--r-pill);
    overflow: hidden;
    flex-shrink: 0;
}

.member__avatar--init {
    background: var(--c-stage-gold-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.member__init {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.member__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.member__name {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.member__role {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}

.member__tag {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.empty {
    padding: var(--sp-5) 0;
    text-align: center;
}

.empty__title {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-3);
}

.foot-space {
    height: calc(176rpx + var(--safe-bottom));
}

.loop-btn {
    padding: 12rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.loop-btn.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.loop-btn__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-2);
}

.loop-btn.is-on .loop-btn__t {
    color: var(--c-stage-gold-soft);
}
</style>
