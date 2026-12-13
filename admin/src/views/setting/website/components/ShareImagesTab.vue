<template>
    <div v-loading="loading" class="share-tab">
        <div class="share-tab__layout">
            <aside class="share-tab__side">
                <div v-for="group in groupedPages" :key="group.key" class="share-tab__group">
                    <div class="share-tab__group-title">{{ group.label }}</div>
                    <button
                        v-for="item in group.pages"
                        :key="item.key"
                        type="button"
                        class="share-tab__item"
                        :class="{ 'is-active': item.key === activeKey }"
                        @click="activeKey = item.key"
                    >
                        <span class="share-tab__thumb">
                            <img v-if="thumbOf(item.key)" :src="thumbOf(item.key)" />
                            <span v-else class="share-tab__thumb-empty" />
                        </span>
                        <span class="share-tab__item-body">
                            <span class="share-tab__item-name">
                                {{ item.label }}
                                <span v-if="dirty[item.key]" class="share-tab__dot" />
                            </span>
                            <span
                                class="share-tab__item-state"
                                :class="{ 'is-on': drafts[item.key]?.enabled === 1 }"
                            >
                                {{ drafts[item.key]?.enabled === 1 ? '已启用' : '未启用' }}
                            </span>
                        </span>
                    </button>
                </div>
            </aside>

            <section v-if="activePage" class="share-tab__main">
                <div class="share-tab__head">
                    <div class="share-tab__head-main">
                        <div class="share-tab__title">
                            {{ activePage.label }}
                            <span class="share-tab__path">{{ activePage.path }}</span>
                        </div>
                        <div class="share-tab__head-controls">
                            <el-switch
                                :model-value="activePage.enabled"
                                :active-value="1"
                                :inactive-value="0"
                                size="small"
                                @update:model-value="handleEnabledChange"
                            />
                            <el-radio-group
                                v-if="activePage.supports_priority"
                                :model-value="activePage.priority"
                                size="small"
                                @update:model-value="handlePriorityChange"
                            >
                                <el-radio-button value="fallback">仅无图时兜底</el-radio-button>
                                <el-radio-button value="override">优先覆盖页面图</el-radio-button>
                            </el-radio-group>
                        </div>
                    </div>
                    <div class="share-tab__actions">
                        <el-button @click="handleClear">重置清空</el-button>
                        <el-button
                            v-perms="['setting.web.web_setting/setWebsite']"
                            type="primary"
                            :loading="saving"
                            @click="handleSave"
                        >
                            保存
                        </el-button>
                    </div>
                </div>

                <div class="share-tab__channel">
                    <el-radio-group
                        :model-value="channel"
                        size="small"
                        @update:model-value="handleChannelChange"
                    >
                        <el-radio-button value="app_message">好友转发 (5:4)</el-radio-button>
                        <el-radio-button value="timeline">朋友圈 (1:1)</el-radio-button>
                    </el-radio-group>
                    <div
                        v-if="channel === 'timeline'"
                        class="share-tab__same-source"
                    >
                        <el-switch
                            :model-value="activePage.timeline.use_same_source"
                            :active-value="1"
                            :inactive-value="0"
                            size="small"
                            @update:model-value="handleSameSourceChange"
                        />
                        <span>共用好友转发原图</span>
                    </div>
                </div>

                <div class="share-tab__workbench">
                    <div class="share-tab__editor">
                        <material-picker
                            v-if="showMaterialPicker"
                            v-model="sourceModel"
                            :limit="1"
                        />
                        <share-image-crop-stage
                            :image-url="stageImageUrl"
                            :ratio="channel === 'timeline' ? '1:1' : '5:4'"
                            :scale="activeChannel.scale"
                            :offset-x="activeChannel.offset_x"
                            :offset-y="activeChannel.offset_y"
                            :bg-color="activeChannel.bg_color"
                            @update:scale="(value) => patchChannel({ scale: value })"
                            @update:offset-x="(value) => patchChannel({ offset_x: value })"
                            @update:offset-y="(value) => patchChannel({ offset_y: value })"
                            @update:bg-color="handleBgColorChange"
                        />
                    </div>

                    <div class="share-tab__preview">
                        <div class="share-tab__preview-head">
                            <span>{{ channel === 'timeline' ? '朋友圈预览' : '微信转发预览' }}</span>
                            <el-tag
                                v-if="activeChannel.rendered_image"
                                size="small"
                                type="success"
                                effect="plain"
                            >
                                已生成 {{ channel === 'timeline' ? '480×480' : '750×600' }}
                            </el-tag>
                        </div>

                        <div
                            class="share-tab__preview-media"
                            :style="previewFrameStyle"
                        >
                            <img
                                v-if="stageImageUrl"
                                :src="stageImageUrl"
                                :style="previewImageStyle"
                                draggable="false"
                                @load="handlePreviewLoad"
                            />
                            <span v-else class="share-tab__preview-empty">未选择素材</span>
                        </div>

                        <div class="share-tab__preview-card">
                            <div class="share-tab__preview-text">
                                <div class="share-tab__preview-title">{{ activePage.label }}</div>
                                <div class="share-tab__preview-desc">
                                    {{ channel === 'timeline' ? '分享到朋友圈' : '发送给朋友' }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <el-empty v-else description="暂无分享页面配置" />
        </div>
    </div>
</template>

<script lang="ts" setup name="shareImagesTab">
import type { CSSProperties } from 'vue'

/**
 * 小程序分享图片配置：左侧 14 个页面入口，右侧可视化调图 + 微信卡片预览。
 *
 * 每页保存源图 + 归一化参数（缩放 / 位移 / 底色），成品图由服务端按
 * 好友转发 750×600、朋友圈 480×480 渲染，小程序端直接取成品图，不做二次裁剪。
 */
import { getShareImages, setShareImages } from '@/api/setting/website'
import feedback from '@/utils/feedback'

import ShareImageCropStage from './ShareImageCropStage.vue'

type SharePriority = 'override' | 'fallback'
type ShareChannelKey = 'app_message' | 'timeline'

interface ShareChannelConfig {
    source_image: string
    rendered_image: string
    signature?: string
    offset_x: number
    offset_y: number
    scale: number
    bg_color: string
    use_same_source?: number
}

interface SharePageDraft {
    key: string
    label: string
    path: string
    group: string
    description: string
    supports_priority: boolean
    default_priority: SharePriority
    enabled: number
    priority: SharePriority
    app_message: ShareChannelConfig
    timeline: ShareChannelConfig
    updated_at: number
}

const GROUP_ORDER: Array<{ key: string; label: string }> = [
    { key: 'global', label: '全站默认' },
    { key: 'main', label: '主页与入口' },
    { key: 'catalog', label: '目录列表' },
    { key: 'detail', label: '内容详情' }
]

const PREVIEW_FRAMES: Record<ShareChannelKey, { width: number; height: number }> = {
    app_message: { width: 240, height: 192 },
    timeline: { width: 220, height: 220 }
}

const loading = ref(false)
const saving = ref(false)
const pages = ref<SharePageDraft[]>([])
const drafts = reactive<Record<string, SharePageDraft>>({})
const dirty = reactive<Record<string, boolean>>({})
const activeKey = ref('')
const channel = ref<ShareChannelKey>('app_message')
const previewNatural = reactive({ width: 0, height: 0 })

const groupedPages = computed(() =>
    GROUP_ORDER.map((group) => ({
        ...group,
        pages: pages.value.filter((page) => page.group === group.key)
    })).filter((group) => group.pages.length > 0)
)

const activePage = computed<SharePageDraft | null>(() => drafts[activeKey.value] || null)

const EMPTY_CHANNEL: ShareChannelConfig = {
    source_image: '',
    rendered_image: '',
    offset_x: 0,
    offset_y: 0,
    scale: 1,
    bg_color: '#FFFFFF',
    use_same_source: 1
}

const activeChannel = computed<ShareChannelConfig>(() =>
    activePage.value ? activePage.value[channel.value] : EMPTY_CHANNEL
)

const useSameSource = computed(
    () => Boolean(activePage.value) && activePage.value?.timeline.use_same_source === 1
)

const showMaterialPicker = computed(
    () => channel.value === 'app_message' || !useSameSource.value
)

const stageImageUrl = computed(() => {
    const page = activePage.value
    if (!page) return ''
    if (channel.value === 'timeline' && page.timeline.use_same_source === 1) {
        return page.app_message.source_image
    }
    return page[channel.value].source_image
})

const sourceModel = computed<string>({
    get: () => stageImageUrl.value,
    set: (value) => {
        const page = activePage.value
        if (!page) return
        const url = String(value || '')
        if (channel.value === 'timeline' && page.timeline.use_same_source === 1) {
            page.app_message.source_image = url
        } else {
            page[channel.value].source_image = url
        }
        // 换图后位置与缩放回到默认，避免上一张图的构图串到新图
        const target = page[channel.value]
        target.scale = 1
        target.offset_x = 0
        target.offset_y = 0
        if (url && page.enabled === 0) page.enabled = 1
        markDirty()
    }
})

const previewFrameStyle = computed(() => {
    const frame = PREVIEW_FRAMES[channel.value]
    return {
        width: `${frame.width}px`,
        height: `${frame.height}px`,
        backgroundColor: activeChannel.value.bg_color || '#FFFFFF'
    }
})

const previewGeometry = computed(() => {
    const config = activeChannel.value
    if (!stageImageUrl.value || !previewNatural.width || !previewNatural.height) return null
    const frame = PREVIEW_FRAMES[channel.value]
    const baseScale = Math.max(
        frame.width / previewNatural.width,
        frame.height / previewNatural.height
    )
    const drawW = previewNatural.width * baseScale * config.scale
    const drawH = previewNatural.height * baseScale * config.scale
    const left = (frame.width - drawW) / 2 + (config.offset_x / 100) * frame.width
    const top = (frame.height - drawH) / 2 + (config.offset_y / 100) * frame.height
    return { drawW, drawH, left, top }
})

const previewImageStyle = computed<CSSProperties>(() => {
    if (!previewGeometry.value) return { display: 'none' }
    return {
        position: 'absolute',
        maxWidth: 'none',
        maxHeight: 'none',
        left: `${previewGeometry.value.left}px`,
        top: `${previewGeometry.value.top}px`,
        width: `${previewGeometry.value.drawW}px`,
        height: `${previewGeometry.value.drawH}px`,
        pointerEvents: 'none'
    }
})

function clampNumber(value: unknown, min: number, max: number, fallback: number): number {
    const num = Number(value)
    if (!Number.isFinite(num)) return fallback
    return Math.min(max, Math.max(min, num))
}

function normalizeHexColor(value: unknown): string {
    const text = String(value || '').trim()
    const match = /^#([0-9a-f]{6})$/i.exec(text)
    return match ? `#${match[1].toUpperCase()}` : '#FFFFFF'
}

function normalizeChannel(raw: any, isTimeline: boolean): ShareChannelConfig {
    const record: ShareChannelConfig = {
        source_image: String(raw?.source_image || ''),
        rendered_image: String(raw?.rendered_image || ''),
        signature: String(raw?.signature || ''),
        offset_x: clampNumber(raw?.offset_x, -100, 100, 0),
        offset_y: clampNumber(raw?.offset_y, -100, 100, 0),
        scale: clampNumber(raw?.scale, 0.5, 3, 1),
        bg_color: normalizeHexColor(raw?.bg_color)
    }
    if (isTimeline) {
        record.use_same_source = Number(raw?.use_same_source) === 0 ? 0 : 1
    }
    return record
}

function normalizePage(raw: any): SharePageDraft {
    const priority: SharePriority = raw?.priority === 'override' ? 'override' : 'fallback'
    return {
        key: String(raw?.key || ''),
        label: String(raw?.label || raw?.key || ''),
        path: String(raw?.path || ''),
        group: String(raw?.group || 'main'),
        description: String(raw?.description || ''),
        supports_priority: Boolean(raw?.supports_priority),
        default_priority: raw?.default_priority === 'override' ? 'override' : 'fallback',
        enabled: Number(raw?.enabled) === 1 ? 1 : 0,
        priority,
        app_message: normalizeChannel(raw?.app_message, false),
        timeline: normalizeChannel(raw?.timeline, true),
        updated_at: Number(raw?.updated_at) || 0
    }
}

function clonePage(page: SharePageDraft): SharePageDraft {
    return {
        ...page,
        app_message: { ...page.app_message },
        timeline: { ...page.timeline }
    }
}

function syncDrafts(list: SharePageDraft[]): void {
    pages.value = list
    for (const key of Object.keys(drafts)) {
        delete drafts[key]
    }
    for (const page of list) {
        drafts[page.key] = clonePage(page)
    }
    for (const key of Object.keys(dirty)) {
        delete dirty[key]
    }
    if (!activeKey.value || !drafts[activeKey.value]) {
        activeKey.value = list[0]?.key || ''
    }
}

function markDirty(): void {
    if (activeKey.value) dirty[activeKey.value] = true
}

function thumbOf(key: string): string {
    const page = drafts[key]
    if (!page) return ''
    return (
        page.app_message.rendered_image ||
        page.app_message.source_image ||
        page.timeline.rendered_image ||
        page.timeline.source_image
    )
}

function patchChannel(patch: Partial<ShareChannelConfig>): void {
    if (!activePage.value) return
    Object.assign(activeChannel.value, patch)
    markDirty()
}

function handleEnabledChange(value: string | number | boolean | undefined): void {
    if (!activePage.value) return
    activePage.value.enabled = Number(value) === 1 ? 1 : 0
    markDirty()
}

function handlePriorityChange(value: string | number | boolean | undefined): void {
    if (!activePage.value) return
    activePage.value.priority = value === 'override' ? 'override' : 'fallback'
    markDirty()
}

function handleChannelChange(value: string | number | boolean | undefined): void {
    channel.value = value === 'timeline' ? 'timeline' : 'app_message'
}

function handleSameSourceChange(value: string | number | boolean | undefined): void {
    if (!activePage.value) return
    activePage.value.timeline.use_same_source = Number(value) === 1 ? 1 : 0
    markDirty()
}

function handleBgColorChange(value: string): void {
    patchChannel({ bg_color: normalizeHexColor(value) })
}

function handlePreviewLoad(event: Event): void {
    const img = event.target as HTMLImageElement
    previewNatural.width = img.naturalWidth || 0
    previewNatural.height = img.naturalHeight || 0
}

function serializeChannel(config: ShareChannelConfig, isTimeline: boolean) {
    return {
        source_image: config.source_image || '',
        offset_x: config.offset_x,
        offset_y: config.offset_y,
        scale: config.scale,
        bg_color: config.bg_color,
        ...(isTimeline ? { use_same_source: config.use_same_source ?? 1 } : {})
    }
}

let unmounted = false

async function loadConfig(): Promise<void> {
    loading.value = true
    try {
        const data: any = await getShareImages()
        if (unmounted) return
        const list = Array.isArray(data?.pages) ? data.pages : []
        syncDrafts(list.map(normalizePage))
    } catch (error: any) {
        // 切 Tab 触发 router.replace(:key=route.fullPath) 重挂载时，前一次重复请求会被 axiosCancel 取消
        if (
            unmounted ||
            error?.code === 'ERR_CANCELED' ||
            error?.name === 'CanceledError'
        ) {
            return
        }
        feedback.msgError('分享图片配置加载失败')
    } finally {
        if (!unmounted) loading.value = false
    }
}

async function handleSave(): Promise<void> {
    const page = activePage.value
    if (!page || saving.value) return
    saving.value = true
    try {
        const data: any = await setShareImages({
            page_key: page.key,
            enabled: page.enabled,
            priority: page.priority,
            app_message: serializeChannel(page.app_message, false),
            timeline: serializeChannel(page.timeline, true)
        })
        const list: any[] = Array.isArray(data?.pages) ? data.pages : []
        const fresh = list.find((item) => item?.key === page.key)
        if (fresh) {
            const normalized = normalizePage(fresh)
            const index = pages.value.findIndex((item) => item.key === page.key)
            if (index >= 0) pages.value.splice(index, 1, normalized)
            drafts[page.key] = clonePage(normalized)
        }
        dirty[page.key] = false
        feedback.msgSuccess('分享图片设置已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

async function handleClear(): Promise<void> {
    const page = activePage.value
    if (!page) return
    try {
        await feedback.confirm('清空后该页面将不再使用后台分享图，确定清空吗？')
    } catch {
        return
    }
    page.app_message.source_image = ''
    page.timeline.source_image = ''
    page.enabled = 0
    markDirty()
    await handleSave()
}

watch(stageImageUrl, () => {
    previewNatural.width = 0
    previewNatural.height = 0
})

onMounted(() => {
    void loadConfig()
})

onBeforeUnmount(() => {
    unmounted = true
})
</script>

<style lang="scss" scoped>
.share-tab {
    min-height: 480px;

    &__layout {
        display: flex;
        gap: 20px;
        align-items: flex-start;
    }

    &__side {
        flex: none;
        width: 240px;
        max-height: 720px;
        overflow-y: auto;
        padding-right: 4px;
    }

    &__group {
        & + & {
            margin-top: 14px;
        }
    }

    &__group-title {
        margin-bottom: 6px;
        font-size: 12px;
        font-weight: 600;
        color: var(--el-text-color-secondary);
    }

    &__item {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 8px;
        margin-bottom: 6px;
        border: 1px solid var(--el-border-color-lighter);
        border-radius: 8px;
        background: var(--el-bg-color);
        cursor: pointer;
        text-align: left;
        transition:
            border-color 0.15s,
            background-color 0.15s;

        &:hover {
            border-color: var(--el-border-color);
        }

        &.is-active {
            border-color: var(--el-color-primary);
            background: var(--el-color-primary-light-9);
        }
    }

    &__thumb {
        flex: none;
        width: 40px;
        aspect-ratio: 5 / 4;
        border-radius: 4px;
        overflow: hidden;
        background: var(--el-fill-color-light);

        img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
    }

    &__thumb-empty {
        display: block;
        width: 100%;
        height: 100%;
        background: var(--el-fill-color);
    }

    &__item-body {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    &__item-name {
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 13px;
        font-weight: 500;
        color: var(--el-text-color-primary);
    }

    &__dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: var(--el-color-warning);
    }

    &__item-state {
        font-size: 11px;
        color: var(--el-text-color-secondary);

        &.is-on {
            color: var(--el-color-success);
        }
    }

    &__main {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 16px;
    }

    &__head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }

    &__head-main {
        display: flex;
        flex-direction: column;
        gap: 10px;
        min-width: 0;
    }

    &__title {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 16px;
        font-weight: 600;
        color: var(--el-text-color-primary);
    }

    &__path {
        padding: 1px 6px;
        border-radius: 4px;
        background: var(--el-fill-color-light);
        font-family: var(--el-font-family-mono, monospace);
        font-size: 11px;
        font-weight: 400;
        color: var(--el-text-color-secondary);
        word-break: break-all;
    }

    &__head-controls {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
    }

    &__actions {
        display: flex;
        gap: 8px;
        flex: none;
    }

    &__channel {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }

    &__same-source {
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        color: var(--el-text-color-secondary);
    }

    &__workbench {
        display: grid;
        grid-template-columns: minmax(0, 1fr) minmax(260px, 320px);
        gap: 24px;
        align-items: start;
    }

    &__editor {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    &__preview {
        display: flex;
        flex-direction: column;
        gap: 10px;
        padding: 16px;
        border: 1px solid var(--el-border-color-lighter);
        border-radius: 10px;
        background: var(--el-fill-color-lighter);
    }

    &__preview-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        font-size: 13px;
        font-weight: 600;
        color: var(--el-text-color-primary);
    }

    &__preview-media {
        position: relative;
        overflow: hidden;
        border-radius: 8px;
        border: 1px solid var(--el-border-color-lighter);
    }

    &__preview-empty {
        position: absolute;
        inset: 0;
        display: grid;
        place-items: center;
        font-size: 12px;
        color: var(--el-text-color-placeholder);
    }

    &__preview-card {
        padding: 10px 12px;
        border-radius: 8px;
        background: var(--el-bg-color);
        border: 1px solid var(--el-border-color-lighter);
    }

    &__preview-text {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }

    &__preview-title {
        font-size: 13px;
        font-weight: 600;
        color: var(--el-text-color-primary);
    }

    &__preview-desc {
        font-size: 11px;
        color: var(--el-text-color-secondary);
    }
}

@media (max-width: 1200px) {
    .share-tab {
        &__layout {
            flex-direction: column;
        }

        &__side {
            width: 100%;
            max-height: none;
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
        }

        &__group {
            min-width: 220px;

            & + & {
                margin-top: 0;
            }
        }

        &__workbench {
            grid-template-columns: minmax(0, 1fr);
        }
    }
}
</style>
