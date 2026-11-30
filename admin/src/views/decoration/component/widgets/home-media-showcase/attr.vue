<template>
    <el-form label-width="96px">
        <el-card shadow="never" class="!border-none flex mt-2">
            <div class="text-base text-[#101010] dark:text-[#ffffff] font-medium mb-4">
                图文视频橱窗
            </div>

            <el-form-item label="显示本区块">
                <el-switch v-model="contentData.enabled" :active-value="1" :inactive-value="0" />
            </el-form-item>

            <el-form-item label="窗口高度">
                <div class="flex items-center gap-3 w-full">
                    <el-slider
                        :model-value="contentData.height"
                        :min="HOME_MEDIA_SHOWCASE_HEIGHT_MIN"
                        :max="HOME_MEDIA_SHOWCASE_HEIGHT_MAX"
                        :step="4"
                        class="flex-1"
                        @update:model-value="setHeight"
                    />
                    <el-input-number
                        :model-value="contentData.height"
                        :min="HOME_MEDIA_SHOWCASE_HEIGHT_MIN"
                        :max="HOME_MEDIA_SHOWCASE_HEIGHT_MAX"
                        :step="4"
                        controls-position="right"
                        class="!w-32"
                        @update:model-value="setHeight"
                    />
                    <span class="text-xs text-tx-secondary">rpx</span>
                    <el-button
                        v-if="contentData.height !== HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT"
                        link
                        type="primary"
                        size="small"
                        @click="setHeight(HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT)"
                    >
                        默认
                    </el-button>
                </div>
            </el-form-item>

            <el-form-item label="自动轮播">
                <el-switch v-model="contentData.autoplay" :active-value="1" :inactive-value="0" />
            </el-form-item>

            <el-form-item v-if="contentData.autoplay === 1" label="轮播间隔">
                <div class="flex items-center gap-3">
                    <el-input-number
                        v-model="contentData.interval"
                        :min="HOME_MEDIA_SHOWCASE_INTERVAL_MIN"
                        :max="HOME_MEDIA_SHOWCASE_INTERVAL_MAX"
                        :step="1"
                        controls-position="right"
                        class="!w-32"
                    />
                    <span class="text-xs text-tx-secondary">秒</span>
                </div>
            </el-form-item>

            <draggable
                v-model="contentData.data"
                animation="300"
                handle=".drag-move"
                item-key="index"
            >
                <template #item="{ element: item, index }">
                    <del-wrap :key="index" @close="handleDelete(index)" class="w-full">
                        <div class="bg-fill-light w-full p-4 mt-4">
                            <el-form-item label="类型">
                                <el-radio-group v-model="item.type">
                                    <el-radio-button
                                        v-for="opt in HOME_MEDIA_SHOWCASE_TYPES"
                                        :key="opt.value"
                                        :value="opt.value"
                                    >
                                        {{ opt.label }}
                                    </el-radio-button>
                                </el-radio-group>
                            </el-form-item>

                            <template v-if="item.type === 'image'">
                                <el-form-item class="mt-[18px]" label="图片">
                                    <material-picker
                                        v-model="item.image"
                                        type="image"
                                        :limit="1"
                                        width="340px"
                                        height="148px"
                                        upload-class="bg-body"
                                        exclude-domain
                                    />
                                </el-form-item>
                                <el-form-item class="mt-[18px]" label="点击跳转">
                                    <link-picker v-if="type == 'mobile'" v-model="item.link" />
                                    <el-input
                                        v-if="type == 'pc'"
                                        v-model="item.link.path"
                                        placeholder="请输入链接"
                                    />
                                </el-form-item>
                            </template>

                            <template v-else>
                                <el-form-item label="视频">
                                    <material-picker
                                        v-model="item.video_url"
                                        type="video"
                                        :limit="1"
                                        upload-class="bg-body"
                                        exclude-domain
                                    />
                                </el-form-item>
                                <el-form-item class="mt-[18px]" label="视频封面">
                                    <material-picker
                                        v-model="item.poster"
                                        type="image"
                                        :limit="1"
                                        width="340px"
                                        height="148px"
                                        upload-class="bg-body"
                                        exclude-domain
                                    />
                                </el-form-item>
                                <el-form-item class="mt-[18px]" label="时长标注">
                                    <el-input
                                        v-model="item.duration"
                                        maxlength="16"
                                        placeholder="选填，如 02:45"
                                    />
                                </el-form-item>
                            </template>

                            <el-form-item label="显示此项" class="mt-[18px] !mb-0">
                                <div class="flex-1 flex items-center">
                                    <el-switch
                                        v-model="item.is_show"
                                        active-value="1"
                                        inactive-value="0"
                                    />
                                    <div class="drag-move cursor-move ml-auto">
                                        <icon name="el-icon-Rank" size="18" />
                                    </div>
                                </div>
                            </el-form-item>
                        </div>
                    </del-wrap>
                </template>
            </draggable>

            <div class="mt-4">
                <el-button
                    class="w-full"
                    type="primary"
                    :disabled="contentData.data.length >= HOME_MEDIA_SHOWCASE_MAX_ITEMS"
                    @click="handleAdd"
                >
                    添加素材
                </el-button>
            </div>
        </el-card>
    </el-form>
</template>

<script lang="ts" setup>
import { cloneDeep } from 'lodash-es'
import type { PropType } from 'vue'
import Draggable from 'vuedraggable'

import {
    HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT,
    HOME_MEDIA_SHOWCASE_HEIGHT_MAX,
    HOME_MEDIA_SHOWCASE_HEIGHT_MIN,
    HOME_MEDIA_SHOWCASE_INTERVAL_MAX,
    HOME_MEDIA_SHOWCASE_INTERVAL_MIN,
    HOME_MEDIA_SHOWCASE_MAX_ITEMS,
    HOME_MEDIA_SHOWCASE_TYPES
} from '@shared/contracts/decorate'

import type options from './options'

type OptionsType = ReturnType<typeof options>

const emits = defineEmits<(event: 'update:content', data: OptionsType['content']) => void>()
const props = defineProps({
    content: {
        type: Object as PropType<OptionsType['content']>,
        default: () => ({})
    },
    styles: {
        type: Object as PropType<OptionsType['styles']>,
        default: () => ({})
    },
    type: {
        type: String as PropType<'mobile' | 'pc'>,
        default: 'mobile'
    }
})

const contentData = computed({
    get: () => props.content,
    set: (newValue) => {
        emits('update:content', newValue)
    }
})

const setHeight = (value: number | number[] | null | undefined) => {
    const raw = Array.isArray(value) ? value[0] : value
    if (typeof raw !== 'number' || !Number.isFinite(raw)) return
    contentData.value.height = Math.min(
        HOME_MEDIA_SHOWCASE_HEIGHT_MAX,
        Math.max(HOME_MEDIA_SHOWCASE_HEIGHT_MIN, Math.round(raw))
    )
}

const handleAdd = () => {
    if (contentData.value.data.length >= HOME_MEDIA_SHOWCASE_MAX_ITEMS) return
    const content = cloneDeep(props.content)
    if (!Array.isArray(content.data)) {
        content.data = []
    }
    content.data.push({
        is_show: '1',
        type: 'image',
        image: '',
        video_url: '',
        poster: '',
        duration: '',
        link: {
            path: '',
            type: 'shop'
        }
    })
    emits('update:content', content)
}

const handleDelete = (index: number) => {
    const content = cloneDeep(props.content)
    if (!Array.isArray(content.data)) {
        content.data = []
    }
    content.data.splice(index, 1)
    emits('update:content', content)
}
</script>
