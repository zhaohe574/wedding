<template>
    <page-shell
        title="婚礼声音纪念卡"
        :show-back="true"
        nav-variant="transparent"
        nav-title-color="#f6efe2"
        nav-tone="light"
    >
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <!-- 加载 -->
            <view v-if="loading" class="state">
                <view class="state__sk state__sk--hero" />
                <view class="state__sk state__sk--block" />
                <view class="state__sk state__sk--block" />
            </view>

            <!-- 异常 -->
            <view v-else-if="errorText && !card" class="state state--center">
                <text class="state__title">纪念卡暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn" hover-class="is-pressed" @tap="load">
                    <text class="state__btn-text">重新加载</text>
                </view>
            </view>

            <template v-else-if="card">
                <!-- 电影感照片轮播 -->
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
                            <image class="hero__img" :src="photo" mode="aspectFill" />
                        </swiper-item>
                    </swiper>
                    <view v-else class="hero__fallback" />
                    <view class="hero__shade" />

                    <view class="hero__content">
                        <text class="hero__eyebrow">WEDDING SOUND MEMORIAL</text>
                        <text class="hero__names">{{ card.couple_names || '婚礼声音纪念卡' }}</text>
                        <view class="hero__meta">
                            <text v-if="card.service_date" class="hero__meta-text t-num">{{
                                card.service_date
                            }}</text>
                            <text v-if="card.venue_name" class="hero__meta-text ellipsis">{{
                                card.venue_name
                            }}</text>
                        </view>
                    </view>

                    <view v-if="card.status !== 'published'" class="hero__draft">
                        <text class="hero__draft-text">预览 · 待点亮</text>
                    </view>

                    <view v-if="photoUrls.length > 1" class="hero__dots">
                        <view
                            v-for="(photo, idx) in photoUrls"
                            :key="`dot-${idx}`"
                            class="hero__dot"
                            :class="{ 'is-on': idx === photoIndex }"
                        />
                    </view>
                </view>

                <!-- 声音章节回听 -->
                <view class="chapters">
                    <view class="chapters__head">
                        <text class="chapters__title">婚礼声音回听</text>
                        <text class="chapters__meta">{{ chapterCount }} 幕 · {{ trackCount }} 首</text>
                    </view>

                    <view
                        v-for="(chapter, chapterIndex) in card.chapters"
                        :key="`${chapter.act_code}-${chapterIndex}`"
                        class="chapter"
                    >
                        <view class="chapter__head">
                            <text class="chapter__no">ACT 0{{ chapterIndex + 1 }}</text>
                            <text class="chapter__title">{{ chapter.act_title || '仪式章节' }}</text>
                        </view>

                        <view
                            v-for="(track, trackIndex) in chapter.tracks"
                            :key="`${chapterIndex}-${trackIndex}`"
                            class="track"
                        >
                            <view
                                class="track__row"
                                hover-class="is-pressed"
                                @tap="playTrack(track, chapterIndex, trackIndex)"
                            >
                                <view
                                    class="track__play"
                                    :class="{ 'is-on': isTrackPlaying(chapterIndex, trackIndex) }"
                                >
                                    <view
                                        v-if="isTrackPlaying(chapterIndex, trackIndex)"
                                        class="track__pause"
                                    >
                                        <view class="track__pause-bar" />
                                        <view class="track__pause-bar" />
                                    </view>
                                    <tn-icon v-else name="play-fill" :size="18" />
                                </view>
                                <view class="track__meta">
                                    <text class="track__title ellipsis">{{
                                        track.track_title || '未命名配乐'
                                    }}</text>
                                    <text class="track__sub"
                                        >{{ track.scenes.length }} 个场景 Cue</text
                                    >
                                </view>
                            </view>

                            <view v-if="track.scenes.length" class="chips">
                                <view
                                    v-for="scene in track.scenes"
                                    :key="scene.scene_no"
                                    class="chip"
                                    :class="{
                                        'is-on': isScenePlaying(
                                            chapterIndex,
                                            trackIndex,
                                            scene.scene_no
                                        )
                                    }"
                                    hover-class="is-pressed"
                                    @tap.stop="playScene(track, scene, chapterIndex, trackIndex)"
                                >
                                    <text class="chip__time t-num">{{ fmtTime(scene.cue_sec) }}</text>
                                    <text class="chip__label">{{
                                        scene.cue_button_label || scene.title
                                    }}</text>
                                </view>
                            </view>
                        </view>
                    </view>

                    <view v-if="!card.chapters.length" class="empty">
                        <text class="empty__title">声音章节还在整理</text>
                        <text class="empty__desc">铁三角完成配乐编排后，这里可以永久回听</text>
                    </view>
                </view>

                <!-- 铁三角联名名片 -->
                <view v-if="card.crew_cards.length" class="crew">
                    <view class="crew__head">
                        <text class="crew__title">本场铁三角联名名片</text>
                        <text class="crew__meta">点开查档期</text>
                    </view>

                    <view class="crew__list">
                        <view
                            v-for="member in card.crew_cards"
                            :key="member.staff_id"
                            class="member"
                            hover-class="is-pressed"
                            @tap="openProfile(member)"
                        >
                            <image
                                v-if="member.avatar"
                                class="member__avatar"
                                :src="imgUrl(member.avatar)"
                                mode="aspectFill"
                            />
                            <view v-else class="member__avatar member__avatar--text">
                                <text class="member__initial">{{ member.name.slice(0, 1) }}</text>
                            </view>

                            <view class="member__main">
                                <text class="member__name">{{ member.name }}</text>
                                <text class="member__role ellipsis">{{
                                    member.category_name || member.role_label
                                }}</text>
                            </view>

                            <view class="member__tag">
                                <text class="member__tag-text">{{ member.role_label }}</text>
                            </view>
                            <tn-icon name="right" :size="22" class="member__arrow" />
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 吸底毛玻璃播放条 -->
        <template #bottom>
            <view v-if="card && card.chapters.length" class="dock">
                <view class="dock__inner">
                    <view class="dock__play" :class="{ 'is-on': player.playing }" @tap="togglePlay">
                        <view v-if="player.playing" class="dock__pause">
                            <view class="dock__pause-bar" />
                            <view class="dock__pause-bar" />
                        </view>
                        <tn-icon v-else name="play-fill" :size="22" />
                    </view>

                    <view class="dock__meta">
                        <view class="dock__title-row">
                            <text class="dock__title ellipsis">{{
                                player.currentTrackTitle || '轻触章节开始回听'
                            }}</text>
                            <text v-if="player.currentSceneNo" class="dock__scene t-num"
                                >NO.{{ padNo(player.currentSceneNo) }}</text
                            >
                        </view>
                        <view class="dock__bar">
                            <view class="dock__bar-fill" :style="{ width: progressPct + '%' }" />
                        </view>
                        <text class="dock__time t-num"
                            >{{ fmtTime(player.currentTime) }} / {{ fmtTime(player.duration) }}</text
                        >
                    </view>

                    <text class="dock__seal">纪念</text>
                </view>
            </view>
        </template>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
/**
 * 婚礼声音纪念卡（Batch 10）。
 *
 * 免登录链路：分享 token；服务人员内部预览：order_id 登录态（可看未点亮草稿）。
 * 回听复用全局单例音控引擎，离开页面即暂停，不会与其它页面抢音轨。
 */
import { computed, ref } from 'vue'
import { onLoad, onShareAppMessage, onShareTimeline, onUnload } from '@dcloudio/uni-app'
import type {
    WeddingLiveMemorialCard,
    WeddingLiveMemorialCardChapterTrack,
    WeddingLiveMemorialCardCrew
} from '@/api/wedding-live'
import { getWeddingMemorialCard } from '@/api/wedding-live'
import { useWeddingAudioEngine } from '@/packages/pkg-wedding/composables/useWeddingAudioEngine'
import { getNavBarHeight } from '@/platform/device'
import { enableShareMenu } from '@/utils/share'
import { toast } from '@/composables/useToast'

const navPx = getNavBarHeight()
const engine = useWeddingAudioEngine()
const player = engine.state

const token = ref('')
const orderId = ref(0)
const card = ref<WeddingLiveMemorialCard | null>(null)
const loading = ref(true)
const errorText = ref('')
const photoIndex = ref(0)
const playingKey = ref('')

const photoUrls = computed(() => (card.value?.photos || []).map((url) => imgUrl(url)))
const chapterCount = computed(() => card.value?.chapters?.length || 0)
const trackCount = computed(
    () => (card.value?.chapters || []).reduce((sum, chapter) => sum + chapter.tracks.length, 0)
)
const progressPct = computed(() => {
    const duration = Number(player.duration || 0)
    if (duration <= 0) return 0
    return Math.min(100, Math.max(0, (Number(player.currentTime || 0) / duration) * 100))
})

function padNo(value: number): string {
    return String(Math.max(0, Number(value) || 0)).padStart(2, '0')
}

function fmtTime(sec: number): string {
    const total = Math.max(0, Math.floor(Number(sec) || 0))
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(
        2,
        '0'
    )}`
}

function imgUrl(url?: string): string {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function buildKey(chapterIndex: number, trackIndex: number, sceneNo = 0): string {
    return `${chapterIndex}-${trackIndex}-${sceneNo}`
}

function isTrackPlaying(chapterIndex: number, trackIndex: number): boolean {
    return player.playing && playingKey.value === buildKey(chapterIndex, trackIndex)
}

function isScenePlaying(chapterIndex: number, trackIndex: number, sceneNo: number): boolean {
    return player.playing && playingKey.value === buildKey(chapterIndex, trackIndex, sceneNo)
}

/* ---------------- 回听 ---------------- */

function playTrack(
    track: WeddingLiveMemorialCardChapterTrack,
    chapterIndex: number,
    trackIndex: number
): void {
    if (!track.audio_url) {
        toast.info('该章节暂未配置音乐')
        return
    }
    const firstScene = track.scenes[0]
    playingKey.value = buildKey(chapterIndex, trackIndex)
    engine.playCue({
        url: track.audio_url,
        title: track.track_title,
        sceneNo: firstScene?.scene_no || 0,
        cueSec: Number(firstScene?.cue_sec || 0)
    })
}

function playScene(
    track: WeddingLiveMemorialCardChapterTrack,
    scene: WeddingLiveMemorialCardChapterTrack['scenes'][number],
    chapterIndex: number,
    trackIndex: number
): void {
    if (!track.audio_url) {
        toast.info('该章节暂未配置音乐')
        return
    }
    playingKey.value = buildKey(chapterIndex, trackIndex, scene.scene_no)
    engine.playCue({
        url: track.audio_url,
        title: track.track_title,
        sceneNo: scene.scene_no,
        cueSec: Number(scene.cue_sec || 0)
    })
}

function firstPlayable(): {
    track: WeddingLiveMemorialCardChapterTrack
    chapterIndex: number
    trackIndex: number
} | null {
    const chapters = card.value?.chapters || []
    for (let chapterIndex = 0; chapterIndex < chapters.length; chapterIndex += 1) {
        const tracks = chapters[chapterIndex].tracks || []
        for (let trackIndex = 0; trackIndex < tracks.length; trackIndex += 1) {
            if (tracks[trackIndex].audio_url) {
                return { track: tracks[trackIndex], chapterIndex, trackIndex }
            }
        }
    }
    return null
}

function togglePlay(): void {
    if (!playingKey.value) {
        const target = firstPlayable()
        if (target) playTrack(target.track, target.chapterIndex, target.trackIndex)
        else toast.info('本场暂无可回听的声音章节')
        return
    }
    engine.togglePlay()
}

function onSwiperChange(e: any): void {
    photoIndex.value = Number(e?.detail?.current || 0)
}

function openProfile(member: WeddingLiveMemorialCardCrew): void {
    if (!member.profile_path) return
    uni.navigateTo({ url: member.profile_path })
}

/* ---------------- 数据加载 ---------------- */

async function load(): Promise<void> {
    if (!token.value && orderId.value <= 0) {
        loading.value = false
        errorText.value = '缺少访问凭证，请从分享链接或订单进入'
        return
    }
    loading.value = true
    errorText.value = ''
    try {
        card.value = await getWeddingMemorialCard({
            ...(token.value ? { token: token.value } : {}),
            ...(orderId.value > 0 ? { order_id: orderId.value } : {})
        })
    } catch (err: any) {
        card.value = null
        errorText.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

/* ---------------- 分享 ---------------- */

const SHARE_PAGE = '/packages/pkg-wedding/pages/memorial-card/memorial-card'

function shareQuery(): string {
    if (token.value) return `token=${encodeURIComponent(token.value)}`
    if (orderId.value > 0) return `order_id=${orderId.value}`
    return ''
}

function shareTitle(): string {
    return `${card.value?.couple_names || '我们'} 的婚礼声音纪念卡`
}

onShareAppMessage(() => {
    const query = shareQuery()
    return {
        title: shareTitle(),
        path: query ? `${SHARE_PAGE}?${query}` : SHARE_PAGE
    }
})

onShareTimeline(() => {
    const query = shareQuery()
    return {
        title: shareTitle(),
        ...(query ? { query } : {})
    }
})

/* ---------------- 生命周期 ---------------- */

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    enableShareMenu()
    void load()
})

onUnload(() => {
    engine.pause()
})
</script>

<style lang="scss" scoped>
.stage {
    --wm-bg: #0c0b0d;
    --wm-gold: #d6b26e;
    --wm-gold-line: rgba(214, 178, 110, 0.28);
    --wm-gold-fill: rgba(214, 178, 110, 0.12);
    --wm-ivory: #f6efe2;
    --wm-ivory-2: rgba(246, 239, 226, 0.64);
    --wm-ivory-3: rgba(246, 239, 226, 0.38);
    --wm-line: rgba(246, 239, 226, 0.1);

    min-height: 100vh;
    box-sizing: border-box;
    padding-left: 32rpx;
    padding-right: 32rpx;
    padding-bottom: 220rpx;
    background:
        radial-gradient(120% 36% at 50% 0%, rgba(214, 178, 110, 0.12) 0%, rgba(12, 11, 13, 0) 62%),
        linear-gradient(180deg, #131114 0%, var(--wm-bg) 30%, var(--wm-bg) 100%);
    color: var(--wm-ivory);
}

/* ========== 加载 / 异常 ========== */
.state {
    padding-top: 20rpx;

    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 200rpx;
    }

    &__sk {
        border-radius: 26rpx;
        background: rgba(246, 239, 226, 0.06);

        &--hero {
            height: 560rpx;
        }

        &--block {
            height: 220rpx;
            margin-top: 24rpx;
        }
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        color: var(--wm-ivory);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--wm-ivory-2);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 52rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wm-gold-line);
        background: var(--wm-gold-fill);
    }

    &__btn-text {
        font-size: var(--fs-xs);
        color: var(--wm-gold);
    }
}

/* ========== 电影感照片轮播 ========== */
.hero {
    position: relative;
    margin-top: 12rpx;
    height: 560rpx;
    border-radius: 30rpx;
    overflow: hidden;
    border: 1rpx solid var(--wm-gold-line);
    background: var(--wm-bg);
    box-shadow: 0 30rpx 90rpx rgba(0, 0, 0, 0.55);

    &__swiper {
        width: 100%;
        height: 100%;
    }

    &__img {
        width: 100%;
        height: 100%;
    }

    &__fallback {
        width: 100%;
        height: 100%;
        background:
            radial-gradient(80% 70% at 50% 30%, rgba(214, 178, 110, 0.32) 0%, rgba(12, 11, 13, 0) 70%),
            linear-gradient(160deg, #221c16 0%, #0c0b0d 100%);
    }

    &__shade {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: linear-gradient(
            180deg,
            rgba(8, 8, 10, 0.18) 0%,
            rgba(8, 8, 10, 0) 38%,
            rgba(8, 8, 10, 0.82) 100%
        );
        pointer-events: none;
    }

    &__content {
        position: absolute;
        left: 30rpx;
        right: 30rpx;
        bottom: 34rpx;
    }

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-17);
        letter-spacing: 0.32em;
        color: rgba(214, 178, 110, 0.86);
    }

    &__names {
        display: block;
        margin-top: 12rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-46);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--wm-ivory);
        text-shadow: 0 4rpx 24rpx rgba(0, 0, 0, 0.6);
    }

    &__meta {
        display: flex;
        align-items: center;
        gap: 14rpx;
        margin-top: 10rpx;
        min-width: 0;
    }

    &__meta-text {
        flex: none;
        font-size: var(--fs-20);
        color: rgba(246, 239, 226, 0.72);

        &.ellipsis {
            flex: 1;
            min-width: 0;
        }
    }

    &__draft {
        position: absolute;
        top: 24rpx;
        left: 24rpx;
        padding: 6rpx 16rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid rgba(245, 158, 11, 0.5);
        background: rgba(20, 14, 4, 0.72);
    }

    &__draft-text {
        font-size: var(--fs-17);
        letter-spacing: 0.08em;
        color: #f3c26b;
    }

    &__dots {
        position: absolute;
        right: 26rpx;
        bottom: 28rpx;
        display: flex;
        align-items: center;
        gap: 8rpx;
    }

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.28);
        transition: width 0.25s ease;

        &.is-on {
            width: 32rpx;
            background: var(--wm-gold);
        }
    }
}

/* ========== 声音章节 ========== */
.chapters {
    margin-top: var(--sp-4);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 16rpx;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        font-weight: var(--fw-medium);
        color: var(--wm-ivory);
    }

    &__meta {
        flex: none;
        font-size: var(--fs-18);
        color: var(--wm-ivory-3);
    }
}

.chapter {
    margin-top: 20rpx;
    padding: 22rpx;
    border-radius: 24rpx;
    border: 1rpx solid var(--wm-line);
    background: rgba(20, 19, 23, 0.92);

    &__head {
        display: flex;
        align-items: baseline;
        gap: 14rpx;
    }

    &__no {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.14em;
        color: var(--wm-gold);
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wm-ivory);
    }
}

.track {
    margin-top: 16rpx;
    padding-top: 16rpx;
    border-top: 1rpx solid rgba(246, 239, 226, 0.06);

    &:first-of-type {
        border-top: 0;
        padding-top: 8rpx;
    }

    &__row {
        display: flex;
        align-items: center;
        gap: 14rpx;
    }

    &__play {
        flex: none;
        width: 64rpx;
        height: 64rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wm-gold-line);
        background: var(--wm-gold-fill);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--wm-gold);

        &.is-on {
            border-color: transparent;
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
            color: #1a1510;
            box-shadow: 0 0 22rpx rgba(214, 178, 110, 0.35);
        }
    }

    &__pause {
        display: flex;
        align-items: center;
        gap: 6rpx;
    }

    &__pause-bar {
        width: 7rpx;
        height: 24rpx;
        border-radius: var(--r-pill);
        background: #1a1510;
    }

    &__meta {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-25);
        font-weight: var(--fw-medium);
        color: var(--wm-ivory);
    }

    &__sub {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-18);
        color: var(--wm-ivory-3);
    }
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 10rpx;
    margin-top: 14rpx;
    padding-left: 78rpx;
}

.chip {
    display: flex;
    align-items: center;
    gap: 10rpx;
    padding: 10rpx 16rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid var(--wm-line);
    background: rgba(255, 255, 255, 0.03);

    &__time {
        font-family: var(--font-serif);
        font-size: var(--fs-19);
        color: var(--wm-gold);
    }

    &__label {
        font-size: var(--fs-19);
        color: var(--wm-ivory-2);
    }

    &.is-on {
        border-color: var(--wm-gold-line);
        background: var(--wm-gold-fill);

        .chip__label {
            color: var(--wm-ivory);
        }
    }
}

/* ========== 铁三角名片 ========== */
.crew {
    margin-top: var(--sp-4);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 16rpx;
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        font-weight: var(--fw-medium);
        color: var(--wm-ivory);
    }

    &__meta {
        flex: none;
        font-size: var(--fs-18);
        color: var(--wm-gold);
    }

    &__list {
        margin-top: 18rpx;
        border-radius: 24rpx;
        border: 1rpx solid var(--wm-line);
        background: rgba(20, 19, 23, 0.92);
        overflow: hidden;
    }
}

.member {
    display: flex;
    align-items: center;
    gap: 16rpx;
    padding: 20rpx 22rpx;
    border-bottom: 1rpx solid rgba(246, 239, 226, 0.06);

    &:last-child {
        border-bottom: 0;
    }

    &__avatar {
        flex: none;
        width: 88rpx;
        height: 88rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wm-gold-line);
        background: rgba(12, 11, 13, 0.6);

        &--text {
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--wm-gold-fill);
        }
    }

    &__initial {
        font-family: var(--font-serif);
        font-size: var(--fs-34);
        color: var(--wm-gold);
    }

    &__main {
        flex: 1;
        min-width: 0;
    }

    &__name {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: var(--wm-ivory);
    }

    &__role {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-19);
        color: var(--wm-ivory-3);
    }

    &__tag {
        flex: none;
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wm-gold-line);
        background: var(--wm-gold-fill);
    }

    &__tag-text {
        font-size: var(--fs-18);
        color: var(--wm-gold);
    }

    &__arrow {
        flex: none;
        color: var(--wm-ivory-3);
    }
}

/* ========== 吸底播放条 ========== */
.dock {
    /* #bottom 插槽渲染在 .stage 之外，深色变量需在本作用域重新声明 */
    --wm-gold: #d6b26e;
    --wm-gold-line: rgba(214, 178, 110, 0.28);
    --wm-gold-fill: rgba(214, 178, 110, 0.12);
    --wm-ivory: #f6efe2;
    --wm-ivory-3: rgba(246, 239, 226, 0.38);

    position: fixed;
    left: 20rpx;
    right: 20rpx;
    bottom: calc(16rpx + env(safe-area-inset-bottom));
    z-index: 80;

    &__inner {
        display: flex;
        align-items: center;
        gap: 16rpx;
        padding: 16rpx 20rpx;
        border-radius: 26rpx;
        border: 1rpx solid var(--wm-gold-line);
        background: rgba(20, 19, 23, 0.72);
        backdrop-filter: blur(24px);
        box-shadow: 0 18rpx 54rpx rgba(0, 0, 0, 0.55);
    }

    &__play {
        flex: none;
        width: 72rpx;
        height: 72rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wm-gold-line);
        background: var(--wm-gold-fill);
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--wm-gold);

        &.is-on {
            border-color: transparent;
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
            color: #1a1510;
        }
    }

    &__pause {
        display: flex;
        align-items: center;
        gap: 7rpx;
    }

    &__pause-bar {
        width: 7rpx;
        height: 26rpx;
        border-radius: var(--r-pill);
        background: #1a1510;
    }

    &__meta {
        flex: 1;
        min-width: 0;
    }

    &__title-row {
        display: flex;
        align-items: center;
        gap: 10rpx;
        min-width: 0;
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-22);
        font-weight: var(--fw-medium);
        color: var(--wm-ivory);
    }

    &__scene {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-17);
        color: var(--wm-gold);
    }

    &__bar {
        height: 5rpx;
        margin-top: 10rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.14);
        overflow: hidden;
    }

    &__bar-fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--wm-gold);
        transition: width 0.2s linear;
    }

    &__time {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-16);
        color: var(--wm-ivory-3);
    }

    &__seal {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.1em;
        color: rgba(214, 178, 110, 0.55);
    }
}

/* ========== 空态 / 留白 ========== */
.empty {
    margin-top: 20rpx;
    padding: 56rpx 28rpx;
    border-radius: 24rpx;
    border: 1rpx dashed var(--wm-line);
    text-align: center;

    &__title {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-29);
        color: var(--wm-ivory-2);
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--wm-ivory-3);
    }
}

.foot-space {
    height: calc(80rpx + var(--safe-bottom));
}
</style>
