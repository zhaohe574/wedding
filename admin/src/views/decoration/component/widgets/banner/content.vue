<template>
    <!-- 首屏主图：真机是「单图铺满 + 底部文案」，面板内只示意主图，不重复画文案 -->
    <div class="banner">
        <div v-if="!enabled" class="banner__plain" :style="{ background: bgColor }">
            <span class="banner__plain-title" :style="{ color: titleColor }">{{ plainTitle }}</span>
            <span class="banner__plain-note" :style="{ color: titleColor }">
                无主图模式 · 保留文案与按钮
            </span>
        </div>
        <template v-else>
            <decoration-img
                v-if="image"
                width="100%"
                :height="previewHeight"
                :src="image"
                fit="cover"
            />
            <div v-else class="banner__empty" :style="{ height: previewHeight }">
                未上传首屏主图，真机使用内置主图
            </div>
        </template>
    </div>
</template>
<script lang="ts" setup>
import type { PropType } from 'vue'

import DecorationImg from '../../decoration-img.vue'
import {
    HOME_HERO_FALLBACK,
    HOME_HERO_HEIGHT_DEFAULT,
    resolveHomeHeroHeight
} from '@shared/contracts/decorate'
import type options from './options'

type OptionsType = ReturnType<typeof options>
const props = defineProps({
    content: {
        type: Object as PropType<OptionsType['content']>,
        default: () => ({})
    },
    styles: {
        type: Object as PropType<OptionsType['styles']>,
        default: () => ({})
    }
})

const image = computed(() => props.content.data?.[0]?.image || '')

/** 整块显隐：关闭时面板内只保留一条紧凑提示 */
const enabled = computed(() => Number(props.content?.enabled ?? 1) !== 0)

/** 面板内小预览高度：1054rpx → 150px 基准，按装修配置的 hero_height 等比缩放 */
const heroHeight = computed(() => resolveHomeHeroHeight(props.content))
const previewHeight = computed(
    () => `${Math.round((heroHeight.value / HOME_HERO_HEIGHT_DEFAULT) * 150)}px`
)

/** 无主图模式：读取装修配色实时预览，未配置时跟随页面暖底与墨色文字 */
const bgColor = computed(
    () => String(props.content.data?.[0]?.bg_color || '').trim() || '#faf6ee'
)
const titleColor = computed(
    () => String(props.content.data?.[0]?.title_color || '').trim() || '#181614'
)
const plainTitle = computed(() => {
    const title = String(props.content.data?.[0]?.title || '').trim()
    return title ? title.split(/\r?\n/)[0] : HOME_HERO_FALLBACK.title.split('\n')[0]
})
</script>

<style lang="scss" scoped>
.banner {
    position: relative;
    width: 100%;
    background: #181614;

    &__empty {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 150px;
        color: rgba(255, 255, 255, 0.45);
        font-size: 12px;
    }

    &__plain {
        display: flex;
        flex-direction: column;
        justify-content: center;
        gap: 4px;
        min-height: 64px;
        padding: 12px 16px;
    }

    &__plain-title {
        font-size: 16px;
        font-weight: 600;
        line-height: 1.25;
        overflow: hidden;
        white-space: nowrap;
        text-overflow: ellipsis;
    }

    &__plain-note {
        font-size: 11px;
        line-height: 1.4;
        opacity: 0.62;
    }
}
</style>
