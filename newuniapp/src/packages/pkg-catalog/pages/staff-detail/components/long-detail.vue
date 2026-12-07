<template>
    <view v-if="allBlocks.length" class="ld">
        <!-- 章节标记：细线 + 小字，不和作者自己的标题抢层级 -->
        <view class="ld__marker" aria-hidden="true">
            <view class="ld__marker-line" />
            <text class="ld__marker-text">更多介绍</text>
            <view class="ld__marker-line" />
        </view>

        <template v-for="block in stream.blocks" :key="block.key">
            <view
                v-if="block.type === 'text'"
                class="ld__text"
                :class="{ 'is-after-image': block.isAfterImage }"
            >
                <text class="ld__text-inner" :style="textStyle(block.style)">{{ block.content }}</text>
            </view>

            <view
                v-else
                class="ld__images"
                :class="{
                    'is-first': block.isFirst,
                    'is-flush': block.isFlush,
                    'is-card': block.isCard
                }"
            >
                <template v-for="item in block.images" :key="item.key">
                    <view
                        v-if="failedMap[item.key]"
                        class="ld__ph"
                        aria-role="button"
                        @tap="retryImage(item.key)"
                    >
                        <text class="ld__ph-text">加载失败，点击重试</text>
                    </view>
                    <view
                        v-else
                        class="ld__img-slot"
                        :class="{ 'is-loaded': loadedMap[item.key] || timedOutMap[item.key] }"
                    >
                        <view
                            v-if="!loadedMap[item.key] && !timedOutMap[item.key]"
                            class="ld__shimmer"
                            aria-hidden="true"
                        />
                        <image
                            v-if="activatedMap[item.key] && !retryingMap[item.key]"
                            class="ld__img"
                            :class="{ 'is-loaded': loadedMap[item.key] || timedOutMap[item.key] }"
                            :src="item.url"
                            mode="widthFix"
                            :aria-label="`长图详情第 ${item.imageIndex + 1} 张`"
                            @load="onImageLoad(item.key)"
                            @error="onImageError(item.key)"
                            @tap="preview(block.allImages, item.imageIndex)"
                        />
                    </view>
                </template>
            </view>
        </template>

        <!-- 流式尾哨兵：进入预加载区后追加下一批块 -->
        <view
            v-if="stream.hasMore"
            class="ld__sentinel"
            aria-role="button"
            aria-label="加载更多详情内容"
            @tap="forceStreamNext"
        >
            <view class="ld__spinner" aria-hidden="true" />
        </view>

        <view v-else class="ld__end">
            <text class="ld__source">以上图文由老师提供，最终以服务确认单为准</text>
            <view class="ld__more" hover-class="is-pressed" aria-role="button" @tap="emit('works')">
                <text class="ld__more-text">继续看作品</text>
                <tn-icon name="right" :size="20" class="ld__more-icon" />
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
/**
 * 长图详情（后台 long_detail 装修内容）。
 *
 * 后台是块结构：image.images[] 按顺序首尾无间距；text.content + style。
 * 前台不做二次排版：
 *  - 图片全宽、零间距、零圆角，连续图片块之间也合并；
 *  - 文本回到 42rpx 栏宽，字号 sm/md/lg → 26/30/34rpx；
 *  - 非 JSON 旧数据按纯文本分段兜底；空内容整段隐藏。
 *
 * 流式加载：按视口分批挂载块，图片按并发队列逐张激活解码，
 * 避免 widthFix 初始高度塌陷时整页图片同时请求。
 */
import { computed, getCurrentInstance, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useAppStore } from '@/stores/app'
import {
    IMAGE_SETTLE_TIMEOUT_MS,
    INITIAL_STREAM_IMAGES,
    INITIAL_STREAM_TEXTS,
    STREAM_BATCH_IMAGES,
    STREAM_BATCH_TEXTS,
    STREAM_PRELOAD_MARGIN_PX,
    canExpandStreamWindow,
    parseLongDetailBlocks,
    pickNextImageKeysToActivate,
    sliceLongDetailStream,
    type FontSize,
    type LongTextStyle
} from './long-detail-stream'

const props = withDefaults(
    defineProps<{
        content?: string
        scrollTop?: number
    }>(),
    { content: '', scrollTop: 0 }
)

const emit = defineEmits<{ (e: 'works'): void }>()

const appStore = useAppStore()
const instance = getCurrentInstance()

const SIZE_MAP: Record<FontSize, string> = {
    sm: 'var(--fs-26)',
    md: 'var(--fs-30)',
    lg: 'var(--fs-34)'
}

function toUrl(url?: string) {
    const value = String(url || '').trim()
    if (!value) return ''
    if (/^(https?:)?\/\//.test(value) || value.startsWith('data:')) return value
    const domain = (appStore.config && appStore.config.domain) || ''
    return domain ? `${domain}${value}` : value
}

const allBlocks = computed(() => parseLongDetailBlocks(props.content, toUrl))

const imageLimit = ref(INITIAL_STREAM_IMAGES)
const textLimit = ref(INITIAL_STREAM_TEXTS)

const activatedMap = ref<Record<string, boolean>>({})
const loadedMap = ref<Record<string, boolean>>({})
const failedMap = ref<Record<string, boolean>>({})
const timedOutMap = ref<Record<string, boolean>>({})
const retryingMap = ref<Record<string, boolean>>({})

const stream = computed(() => sliceLongDetailStream(allBlocks.value, imageLimit.value, textLimit.value))

const settledMap = computed<Record<string, boolean>>(() => ({
    ...loadedMap.value,
    ...failedMap.value,
    ...timedOutMap.value
}))

let observer: any = null
const imageTimers = new Map<string, ReturnType<typeof setTimeout>>()
let scrollCheckTimer: ReturnType<typeof setTimeout> | null = null
let windowHeightPx = 800
let destroyed = false

function initWindowHeight() {
    try {
        const info = uni.getSystemInfoSync()
        if (info?.windowHeight) windowHeightPx = Number(info.windowHeight)
    } catch {
        // 取不到窗口高度时沿用默认值，只影响预加载触发时机
    }
}

function clearImageTimer(key: string) {
    const timer = imageTimers.get(key)
    if (!timer) return
    clearTimeout(timer)
    imageTimers.delete(key)
}

function startImageTimer(key: string) {
    clearImageTimer(key)
    const timer = setTimeout(() => {
        imageTimers.delete(key)
        if (destroyed) return
        if (loadedMap.value[key] || failedMap.value[key]) return
        // 慢图/死链兜底：释放并发槽位，避免整条流被单张图卡死
        timedOutMap.value = { ...timedOutMap.value, [key]: true }
        onQueueProgress()
    }, IMAGE_SETTLE_TIMEOUT_MS)
    imageTimers.set(key, timer)
}

function clearAllTimers() {
    imageTimers.forEach((timer) => clearTimeout(timer))
    imageTimers.clear()
    if (scrollCheckTimer) {
        clearTimeout(scrollCheckTimer)
        scrollCheckTimer = null
    }
}

function pumpImageQueue() {
    if (destroyed) return
    const keys = pickNextImageKeysToActivate(
        stream.value.mountedImageKeys,
        activatedMap.value,
        settledMap.value
    )
    if (!keys.length) return

    const next = { ...activatedMap.value }
    for (const key of keys) next[key] = true
    activatedMap.value = next
    for (const key of keys) startImageTimer(key)
}

function expandNextBatch(force = false) {
    if (destroyed || !stream.value.hasMore) return
    if (
        !force &&
        !canExpandStreamWindow(stream.value.mountedImageKeys, activatedMap.value, settledMap.value)
    ) {
        return
    }

    imageLimit.value += STREAM_BATCH_IMAGES
    textLimit.value += STREAM_BATCH_TEXTS
    pumpImageQueue()

    nextTick(() => {
        if (destroyed) return
        setupObserver()
        scheduleSentinelCheck()
    })
}

function checkSentinelRect() {
    if (destroyed || !stream.value.hasMore || !instance?.proxy) return
    uni.createSelectorQuery()
        .in(instance.proxy as any)
        .select('.ld__sentinel')
        .boundingClientRect((rect: any) => {
            const box = Array.isArray(rect) ? rect[0] : rect
            if (destroyed || !box) return
            // 同时覆盖哨兵进入预加载区与快速滑动越过哨兵两种场景
            if (Number(box.top) <= windowHeightPx + STREAM_PRELOAD_MARGIN_PX) {
                expandNextBatch(false)
            }
        })
        .exec()
}

function scheduleSentinelCheck() {
    if (scrollCheckTimer) return
    scrollCheckTimer = setTimeout(() => {
        scrollCheckTimer = null
        checkSentinelRect()
    }, 120)
}

function disconnectObserver() {
    if (!observer) return
    try {
        observer.disconnect()
    } catch {
        // observer 已失效时忽略
    }
    observer = null
}

function setupObserver() {
    disconnectObserver()
    if (destroyed || !stream.value.hasMore || !instance?.proxy) return
    try {
        // uni-mp-weixin 未对 uni.createIntersectionObserver 做组件代理垫片，组件内需优先调 proxy.createIntersectionObserver()
        const proxy = instance.proxy as any
        const nextObserver =
            typeof proxy.createIntersectionObserver === 'function'
                ? proxy.createIntersectionObserver()
                : uni.createIntersectionObserver(proxy)
        if (!nextObserver) return
        nextObserver.relativeToViewport({ bottom: STREAM_PRELOAD_MARGIN_PX })
        nextObserver.observe('.ld__sentinel', (res: any) => {
            if (destroyed) return
            const ratio = Number(res?.intersectionRatio || 0)
            const top = Number(res?.boundingClientRect?.top ?? Number.POSITIVE_INFINITY)
            if (ratio > 0 || top <= windowHeightPx + STREAM_PRELOAD_MARGIN_PX) {
                expandNextBatch(false)
            }
        })
        observer = nextObserver
    } catch {
        observer = null
    }
}

function onQueueProgress() {
    pumpImageQueue()
    if (stream.value.hasMore) scheduleSentinelCheck()
}

function onImageLoad(key: string) {
    clearImageTimer(key)
    loadedMap.value = { ...loadedMap.value, [key]: true }
    if (failedMap.value[key]) {
        const next = { ...failedMap.value }
        delete next[key]
        failedMap.value = next
    }
    if (timedOutMap.value[key]) {
        const next = { ...timedOutMap.value }
        delete next[key]
        timedOutMap.value = next
    }
    onQueueProgress()
}

function onImageError(key: string) {
    clearImageTimer(key)
    failedMap.value = { ...failedMap.value, [key]: true }
    if (loadedMap.value[key]) {
        const next = { ...loadedMap.value }
        delete next[key]
        loadedMap.value = next
    }
    if (timedOutMap.value[key]) {
        const next = { ...timedOutMap.value }
        delete next[key]
        timedOutMap.value = next
    }
    onQueueProgress()
}

function retryImage(key: string) {
    clearImageTimer(key)

    const failed = { ...failedMap.value }
    delete failed[key]
    failedMap.value = failed

    const loaded = { ...loadedMap.value }
    delete loaded[key]
    loadedMap.value = loaded

    const timedOut = { ...timedOutMap.value }
    delete timedOut[key]
    timedOutMap.value = timedOut

    retryingMap.value = { ...retryingMap.value, [key]: true }
    activatedMap.value = { ...activatedMap.value, [key]: true }
    nextTick(() => {
        if (destroyed) return
        const retrying = { ...retryingMap.value }
        delete retrying[key]
        retryingMap.value = retrying
        startImageTimer(key)
    })
}

function forceStreamNext() {
    expandNextBatch(true)
}

function failedUrlSet() {
    const failed = new Set<string>()
    for (const block of stream.value.blocks) {
        if (block.type !== 'image') continue
        for (const item of block.images) {
            if (failedMap.value[item.key]) failed.add(item.url)
        }
    }
    return failed
}

function preview(images: string[], index: number) {
    const failed = failedUrlSet()
    const urls = images.filter((image) => !failed.has(image))
    const current = images[index]
    if (!current || !urls.length) return
    uni.previewImage({ urls, current })
}

function resetStream() {
    clearAllTimers()
    disconnectObserver()

    imageLimit.value = INITIAL_STREAM_IMAGES
    textLimit.value = INITIAL_STREAM_TEXTS
    activatedMap.value = {}
    loadedMap.value = {}
    failedMap.value = {}
    timedOutMap.value = {}
    retryingMap.value = {}

    pumpImageQueue()
    nextTick(() => {
        if (destroyed) return
        pumpImageQueue()
        setupObserver()
        checkSentinelRect()
    })
}

// 首批图片在 setup 同步激活，首帧即可发起首批加载，不依赖 onMounted 时序
pumpImageQueue()

watch(
    [() => props.content, () => (appStore.config && appStore.config.domain) || ''],
    ([nextContent, nextDomain], [prevContent, prevDomain]) => {
        if (nextContent === prevContent && nextDomain === prevDomain) return
        resetStream()
    }
)

watch(
    () => props.scrollTop,
    () => {
        if (stream.value.hasMore) scheduleSentinelCheck()
    }
)

onMounted(() => {
    initWindowHeight()
    pumpImageQueue()
    nextTick(() => {
        setupObserver()
        checkSentinelRect()
    })
})

onBeforeUnmount(() => {
    destroyed = true
    clearAllTimers()
    disconnectObserver()
})

function textStyle(style: LongTextStyle) {
    return {
        textAlign: style.align,
        fontSize: SIZE_MAP[style.fontSize] || SIZE_MAP.md,
        color: style.color || 'var(--c-ink-2)',
        fontWeight: style.bold ? 600 : 400
    }
}
</script>

<style lang="scss" scoped>
/* 图片占位流光（与 base-skeleton 同一套暖调 sheen，GPU 友好只动 background-position） */
@keyframes ld-sheen {
    0% {
        background-position: 180% 0;
    }
    100% {
        background-position: -60% 0;
    }
}

@keyframes ld-spin {
    0% {
        transform: rotate(0deg);
    }
    100% {
        transform: rotate(360deg);
    }
}

.ld {
    padding-bottom: var(--sp-3);

    &__marker {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        margin: var(--sp-4) 42rpx var(--sp-3);
    }

    &__marker-line {
        flex: 1;
        height: 1rpx;
        background: var(--c-line);
    }

    &__marker-text {
        font-size: var(--fs-20);
        letter-spacing: 4rpx;
        color: var(--c-ink-3);
        line-height: var(--lh-none);
    }

    &__text {
        padding: 0 42rpx;

        &.is-after-image {
            margin-top: var(--sp-4);
        }
    }

    &__text + &__text {
        margin-top: var(--sp-3);
    }

    &__text-inner {
        display: block;
        max-width: 516px;
        margin: 0 auto;
        font-size: var(--fs-30);
        line-height: var(--lh-loose);
        color: var(--c-ink-2);
        white-space: pre-wrap;
        word-break: break-word;
    }

    /* 图片块：全宽铺满，块内/块间都不留缝；
       只有「新起一段」的图块带圆角/描边/暖影，连续图片之间保持无缝拼接（原文排版契约） */
    &__images {
        width: 100%;
        margin-top: var(--sp-4);
        font-size: 0;
        line-height: 0;

        &.is-first,
        &.is-flush {
            margin-top: 0;
        }

        &.is-card {
            margin: var(--sp-4) 42rpx 0;
            width: auto;
            overflow: hidden;
            border-radius: var(--r-md);
            border: 1rpx solid var(--c-card-border);
            box-shadow: var(--shadow-card);
        }

        &.is-card.is-first {
            margin-top: 0;
        }
    }

    /* 图片槽位：未解码前保留骨架高度，避免 widthFix 高度塌陷引起整页跳动 */
    &__img-slot {
        position: relative;
        width: 100%;
        min-height: 420rpx;
        background: var(--c-surface-2);
        overflow: hidden;

        &.is-loaded {
            min-height: 0;
            background: transparent;
            overflow: visible;
        }
    }

    &__shimmer {
        position: absolute;
        top: 0;
        right: 0;
        bottom: 0;
        left: 0;
        pointer-events: none;
        background: linear-gradient(
                100deg,
                transparent 20%,
                var(--sk-sheen) 40%,
                transparent 60%
            )
            var(--c-surface-2);
        background-size: 220% 100%;
        animation: ld-sheen 1.4s linear infinite;
    }

    &__img {
        display: block;
        width: 100%;
        background: var(--c-surface-2);
        opacity: 0;
        transition: opacity 200ms ease-out;

        &.is-loaded {
            opacity: 1;
        }
    }

    &__ph {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 360rpx;
        background: var(--c-surface-2);
    }

    &__ph-text {
        font-size: var(--fs-22);
        color: var(--c-ink-3);
    }

    &__sentinel {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 80rpx;
        margin-top: var(--sp-2);
    }

    &__spinner {
        width: 28rpx;
        height: 28rpx;
        border-radius: var(--r-pill);
        border: 3rpx solid var(--c-line);
        border-top-color: var(--c-ink-3);
        animation: ld-spin 0.8s linear infinite;
    }

    &__end {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: var(--sp-2);
        padding: var(--sp-5) 42rpx 0;
    }

    &__source {
        font-size: var(--fs-18);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        text-align: center;
    }

    &__more {
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        padding: 8rpx 0;
    }

    &__more-text {
        font-size: var(--fs-24);
        color: var(--c-brand-text);
    }

    &__more-icon {
        color: var(--c-brand-text);
    }
}

@media (prefers-reduced-motion: reduce) {
    .ld {
        &__shimmer,
        &__spinner {
            animation: none;
        }
    }
}

@media screen and (max-width: 359px) {
    .ld {
        &__marker {
            margin-left: var(--sp-3);
            margin-right: var(--sp-3);
        }

        &__text {
            padding-left: var(--sp-3);
            padding-right: var(--sp-3);
        }

        &__end {
            padding-left: var(--sp-3);
            padding-right: var(--sp-3);
        }
    }
}
</style>
