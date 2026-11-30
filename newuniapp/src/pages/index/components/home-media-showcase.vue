<template>
    <!-- 图文视频橱窗：装修 home-media-showcase 驱动；无有效素材时整块不渲染，不留空白 -->
    <view v-if="showcaseVisible" class="media-showcase">
        <view class="media-showcase__stage" :style="{ height: `${content.height}rpx` }">
            <swiper
                class="media-showcase__swiper"
                :current="current"
                :autoplay="canAutoplay"
                :interval="content.interval * 1000"
                :duration="420"
                :circular="visibleItems.length > 1"
                @change="onChange"
            >
                <swiper-item v-for="item in visibleItems" :key="item.key">
                    <view class="media-showcase__slide" @tap="onTapItem(item)">
                        <!-- 图片：整幅铺满 -->
                        <template v-if="item.type === 'image'">
                            <image
                                class="media-showcase__media"
                                :src="item.image"
                                mode="aspectFill"
                                lazy-load
                            />
                            <!-- 微信客服链接：透明 button 覆盖整块，点击直接拉起客服会话 -->
                            <!-- #ifdef MP-WEIXIN -->
                            <button
                                v-if="isWechatContactLink(item.link)"
                                open-type="contact"
                                class="media-showcase__contact"
                            />
                            <!-- #endif -->
                        </template>

                        <!-- 视频 -->
                        <template v-else>
                            <!-- 播放态：原地起播，不挂 @tap，避免截走原生控制条 -->
                            <video
                                v-if="playingKey === item.key"
                                class="media-showcase__video"
                                :src="item.videoUrl"
                                :poster="item.poster || undefined"
                                :autoplay="true"
                                :controls="true"
                                :show-fullscreen-btn="true"
                                :show-center-play-btn="false"
                                object-fit="contain"
                                @ended="stopVideo"
                                @error="onVideoError"
                            />
                            <!-- 封面态 -->
                            <template v-else>
                                <image
                                    v-if="item.poster && !failedPosterKeys.includes(item.key)"
                                    class="media-showcase__media"
                                    :src="item.poster"
                                    mode="aspectFill"
                                    lazy-load
                                    @error="onPosterError(item.key)"
                                />
                                <view v-else class="media-showcase__media media-showcase__media--blank" />
                                <view class="media-showcase__scrim" />
                                <view class="media-showcase__play">
                                    <view class="media-showcase__play-tri" />
                                </view>
                                <text v-if="item.duration" class="media-showcase__duration t-num">
                                    {{ item.duration }}
                                </text>
                            </template>
                        </template>
                    </view>
                </swiper-item>
            </swiper>

            <!-- 底部居中指示点：视频播放时收起，不与右下角时长打架 -->
            <view v-if="showIndicator" class="media-showcase__dots">
                <view
                    v-for="(item, i) in visibleItems"
                    :key="item.key"
                    class="media-showcase__dot"
                    :class="{ 'is-active': i === current }"
                />
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
/**
 * 首页图文视频橱窗（装修 home-media-showcase）。
 *
 * 口径：
 *  - `content.enabled !== 1` 或过滤后没有有效素材 → 整块不渲染；
 *  - 有效素材 = `is_show === '1'` 且类型对应素材非空（契约 isHomeMediaShowcaseItemValid）；
 *  - 图片点击优先跳装修链接，未配链接则预览全部图片项；
 *  - 视频点击封面原地起播（不弹全屏），播完 / 出错 / 滑走都会回到封面并恢复自动轮播。
 */
import { computed, ref, watch } from 'vue'
import { toast } from '@/composables/useToast'
import { isDecorateLinkConfigured, isWechatContactLink, navigate } from '@/utils/link'
import {
    isHomeMediaShowcaseItemValid,
    type HomeMediaShowcaseContent,
    type HomeMediaShowcaseItem
} from '@shared/contracts'

const props = defineProps<{
    content: HomeMediaShowcaseContent
    resolveUrl: (url?: string) => string
}>()

interface ShowcaseItem {
    key: string
    type: 'image' | 'video'
    image: string
    videoUrl: string
    poster: string
    duration: string
    link: HomeMediaShowcaseItem['link']
}

const current = ref(0)
/** 正在播放的视频 key；空串 = 没有视频在播 */
const playingKey = ref('')
/** 封面加载失败的 key，失败后退回深色渐变底，但仍可点播放 */
const failedPosterKeys = ref<string[]>([])

const visibleItems = computed<ShowcaseItem[]>(() => {
    const list = Array.isArray(props.content?.data) ? props.content.data : []
    return list.filter(isHomeMediaShowcaseItemValid).map((item, idx) => ({
        key: `ms-${idx}-${item.type}`,
        type: item.type,
        image: props.resolveUrl(item.image),
        videoUrl: props.resolveUrl(item.video_url),
        poster: props.resolveUrl(item.poster || item.image),
        duration: item.duration,
        link: item.link
    }))
})

const showcaseVisible = computed(
    () => props.content?.enabled === 1 && visibleItems.value.length > 0
)

const canAutoplay = computed(
    () => props.content?.autoplay === 1 && visibleItems.value.length > 1 && !playingKey.value
)

const showIndicator = computed(() => visibleItems.value.length > 1 && !playingKey.value)

/** 图片预览序列：只收图片项，视频封面不进相册 */
const imageUrls = computed(() =>
    visibleItems.value.filter((item) => item.type === 'image' && item.image).map((item) => item.image)
)

function onTapItem(item: ShowcaseItem) {
    if (item.type === 'video') {
        if (playingKey.value === item.key) return
        if (!item.videoUrl) {
            toast.info('视频暂时无法播放')
            return
        }
        playingKey.value = item.key
        return
    }

    if (isDecorateLinkConfigured(item.link)) {
        // 微信客服由覆盖层 button 承接，这里不再重复处理，避免点一次触发两种行为
        if (isWechatContactLink(item.link)) return
        navigate(item.link)
        return
    }
    const urls = imageUrls.value
    if (!item.image || !urls.length) return
    uni.previewImage({ urls, current: item.image })
}

function onChange(e: any) {
    const index = Number(e?.detail?.current ?? 0)
    // 播放中滑到别页：先结束内嵌播放，让自动轮播接着走
    if (playingKey.value) {
        const playingIndex = visibleItems.value.findIndex((it) => it.key === playingKey.value)
        if (playingIndex !== -1 && playingIndex !== index) stopVideo()
    }
    if (index !== current.value) current.value = index
}

function onPosterError(key: string) {
    if (!failedPosterKeys.value.includes(key)) {
        failedPosterKeys.value = [...failedPosterKeys.value, key]
    }
}

/** 结束内嵌播放：恢复封面 + 自动轮播 */
function stopVideo() {
    playingKey.value = ''
}

function onVideoError() {
    stopVideo()
    toast.info('视频暂时无法播放')
}

/** 素材列表变化：夹回当前页，正在播的视频不存在了就收掉 */
watch(
    () => visibleItems.value.map((item) => item.key).join('|'),
    () => {
        const max = visibleItems.value.length - 1
        if (max < 0) current.value = 0
        else if (current.value > max) current.value = max
        if (playingKey.value && !visibleItems.value.some((it) => it.key === playingKey.value)) {
            stopVideo()
        }
    }
)

defineExpose({ stopVideo })
</script>

<style lang="scss" scoped>
.media-showcase {
    /* 左右 42rpx 与下方 .tile-grid 完全对齐 */
    padding: 36rpx 42rpx 0;

    &__stage {
        position: relative;
        width: 100%;
        border-radius: var(--r-md);
        overflow: hidden;
        background: var(--c-dark-1);
        box-shadow: var(--shadow-card);
    }

    &__swiper {
        width: 100%;
        height: 100%;
    }

    &__slide {
        position: relative;
        width: 100%;
        height: 100%;
    }

    &__media {
        display: block;
        width: 100%;
        height: 100%;
        background: var(--c-dark-1);

        &--blank {
            background: linear-gradient(135deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
        }
    }

    &__video {
        display: block;
        width: 100%;
        height: 100%;
        background: var(--c-dark-1);
    }

    /* 微信客服透明承接层：盖住整张图，点击即拉起会话 */
    &__contact {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        left: 0;
        width: 100%;
        height: 100%;
        margin: 0;
        padding: 0;
        border: none;
        background: transparent;
        opacity: 0;

        &::after {
            border: none;
        }
    }

    /* 轻柔渐变遮罩：只压底部，保证播放键与时长角标可读 */
    &__scrim {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        left: 0;
        background: linear-gradient(
            180deg,
            rgba(24, 22, 20, 0) 42%,
            rgba(24, 22, 20, 0.34) 100%
        );
        pointer-events: none;
    }

    /* 居中播放键：半透明白三角，干净通透 */
    &__play {
        position: absolute;
        left: 50%;
        top: 50%;
        transform: translate(-50%, -50%);
        display: flex;
        align-items: center;
        justify-content: center;
        width: 104rpx;
        height: 104rpx;
        border-radius: var(--r-pill);
        background: rgba(20, 17, 15, 0.28);
        -webkit-backdrop-filter: blur(6px);
        backdrop-filter: blur(6px);
    }

    &__play-tri {
        width: 0;
        height: 0;
        margin-left: 8rpx;
        border-left: 28rpx solid rgba(255, 255, 255, 0.92);
        border-top: 16rpx solid transparent;
        border-bottom: 16rpx solid transparent;
    }

    /* 右下角时长：与指示点错开，简洁清晰 */
    &__duration {
        position: absolute;
        right: 22rpx;
        bottom: 20rpx;
        padding: 4rpx 12rpx;
        border-radius: var(--r-xs);
        background: rgba(20, 17, 15, 0.42);
        font-size: var(--fs-20);
        line-height: var(--lh-none);
        letter-spacing: 0.02em;
        color: var(--c-on-dark);
    }

    &__dots {
        position: absolute;
        left: 50%;
        bottom: 18rpx;
        transform: translateX(-50%);
        display: flex;
        align-items: center;
        gap: 8rpx;
        pointer-events: none;
    }

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: rgba(255, 255, 255, 0.44);
        transition: width 200ms ease, background 200ms ease;

        &.is-active {
            width: 28rpx;
            background: rgba(255, 255, 255, 0.96);
        }
    }
}
</style>
