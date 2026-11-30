<template>
    <!-- 图文视频橱窗：面板内小预览，几何比例 rpx × 0.5，与真机同源 -->
    <div class="showcase">
        <div v-if="items.length" class="media-showcase">
            <div class="media-showcase__stage" :style="{ height: stageHeight }">
                <DecorationImg
                    v-if="currentItem.image"
                    width="100%"
                    height="100%"
                    :src="currentItem.image"
                    fit="cover"
                />
                <div v-else class="media-showcase__blank" />

                <template v-if="currentItem.type === 'video'">
                    <div class="media-showcase__scrim" />
                    <div class="media-showcase__play">
                        <div class="media-showcase__play-tri" />
                    </div>
                    <span v-if="currentItem.duration" class="media-showcase__duration">
                        {{ currentItem.duration }}
                    </span>
                </template>

                <div v-if="items.length > 1" class="media-showcase__dots">
                    <span
                        v-for="(item, i) in items"
                        :key="item.key"
                        class="media-showcase__dot"
                        :class="{ 'is-active': i === 0 }"
                    />
                </div>
            </div>
        </div>
        <div v-else class="showcase__empty">未配置图片或视频，真机不显示本区块</div>
    </div>
</template>

<script lang="ts" setup>
import type { PropType } from 'vue'

import {
    HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT,
    isHomeMediaShowcaseItemValid,
    normalizeHomeMediaShowcaseItem
} from '@shared/contracts/decorate'

import DecorationImg from '../../decoration-img.vue'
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

const items = computed(() => {
    const list = Array.isArray(props.content.data) ? props.content.data : []
    return list
        .map((item) => normalizeHomeMediaShowcaseItem(item))
        .filter(isHomeMediaShowcaseItemValid)
        .map((item, index) => ({
            key: `ms-${index}-${item.type}`,
            type: item.type,
            // 视频封面留空时回落到 image，与真机一致
            image: item.type === 'video' ? item.poster || item.image : item.image,
            duration: item.duration
        }))
})

const currentItem = computed(() => items.value[0] || { image: '', type: 'image', duration: '' })

const stageHeight = computed(
    () => `${Math.round(Number(props.content.height || HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT) * 0.5)}px`
)
</script>

<style lang="scss" scoped>
.showcase {
    padding: 18px 21px 0;

    &__empty {
        padding: 16px;
        color: #999999;
        font-size: 12px;
        text-align: center;
    }
}

.media-showcase {
    &__stage {
        position: relative;
        width: 100%;
        overflow: hidden;
        border-radius: 16px;
        background: #181614;
        box-shadow:
            0 0 0 0.5px rgba(64, 48, 28, 0.055),
            0 1px 2.5px -0.5px rgba(64, 48, 28, 0.07),
            0 6px 14px -7px rgba(64, 48, 28, 0.12);
    }

    &__blank {
        width: 100%;
        height: 100%;
        background: linear-gradient(135deg, #211d19 0%, #14110f 100%);
    }

    &__scrim {
        position: absolute;
        inset: 0;
        background: linear-gradient(180deg, rgba(24, 22, 20, 0) 42%, rgba(24, 22, 20, 0.34) 100%);
        pointer-events: none;
    }

    &__play {
        position: absolute;
        left: 50%;
        top: 50%;
        transform: translate(-50%, -50%);
        display: flex;
        align-items: center;
        justify-content: center;
        width: 52px;
        height: 52px;
        border-radius: 999px;
        background: rgba(20, 17, 15, 0.28);
    }

    &__play-tri {
        width: 0;
        height: 0;
        margin-left: 4px;
        border-left: 14px solid rgba(255, 255, 255, 0.92);
        border-top: 8px solid transparent;
        border-bottom: 8px solid transparent;
    }

    &__duration {
        position: absolute;
        right: 11px;
        bottom: 10px;
        padding: 2px 6px;
        border-radius: 4px;
        background: rgba(20, 17, 15, 0.42);
        font-size: 10px;
        line-height: 1;
        color: #ffffff;
    }

    &__dots {
        position: absolute;
        left: 50%;
        bottom: 9px;
        transform: translateX(-50%);
        display: flex;
        align-items: center;
        gap: 4px;
    }

    &__dot {
        width: 5px;
        height: 5px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.44);

        &.is-active {
            width: 14px;
            background: rgba(255, 255, 255, 0.96);
        }
    }
}
</style>
