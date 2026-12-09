<template>
    <div ref="rootRef" class="manual-reader-shell">
        <div class="manual-reader">
        <div class="manual-reader__main admin-page-card">
            <header class="manual-head">
                <div class="manual-head__meta">
                    <h2 class="manual-title">{{ manual.meta.title }}</h2>
                    <span class="manual-updated">更新于 {{ manual.meta.updatedAt }}</span>
                </div>

                <el-button class="manual-toc-trigger" text @click="tocDrawerVisible = true">
                    目录
                </el-button>
            </header>

            <div ref="contentRef" class="manual-content" @click="handleContentClick">
                <div
                    v-if="manual.introHtml"
                    class="manual-intro"
                    v-html="renderHtml(manual.introHtml)"
                />

                <article v-for="section in manual.sections" :key="section.id" class="manual-section">
                    <h2
                        v-if="section.level === 2"
                        :id="`help-sec-${section.id}`"
                        class="manual-section__title is-level-2"
                        v-html="renderTitle(section.title)"
                    />
                    <h3
                        v-else
                        :id="`help-sec-${section.id}`"
                        class="manual-section__title is-level-3"
                        v-html="renderTitle(section.title)"
                    />
                    <div class="manual-section__body md-body" v-html="renderHtml(section.html)" />
                </article>
            </div>
        </div>

        <aside class="manual-toc">
            <div class="manual-toc__title">目录</div>
            <nav class="manual-toc__nav">
                <button
                    v-for="item in manual.toc"
                    :key="item.id"
                    type="button"
                    class="manual-toc__item"
                    :class="{ 'is-level-3': item.level === 3, 'is-active': activeId === item.id }"
                    @click="scrollToSection(item.id)"
                >
                    {{ item.text }}
                </button>
            </nav>
            <button type="button" class="manual-toc__top" @click="backToTop">回到顶部</button>
        </aside>

        <el-drawer v-model="tocDrawerVisible" title="目录" direction="rtl" size="272px">
            <nav class="manual-toc__nav">
                <button
                    v-for="item in manual.toc"
                    :key="`drawer-${item.id}`"
                    type="button"
                    class="manual-toc__item"
                    :class="{ 'is-level-3': item.level === 3, 'is-active': activeId === item.id }"
                    @click="handleDrawerNavigate(item)"
                >
                    {{ item.text }}
                </button>
            </nav>
        </el-drawer>

        <ElImageViewer
            v-if="previewVisible"
            :url-list="imageUrls"
            :initial-index="previewIndex"
            teleported
            @close="previewVisible = false"
        />

        <Teleport to="body">
            <div v-if="keyword.trim()" class="manual-hits-float" role="region" aria-label="文档搜索导航">
                <span class="manual-hits-float__count">
                    <template v-if="totalMarks > 0 && hitCursor >= 0">
                        {{ hitCursor + 1 }} / {{ totalMarks }}
                    </template>
                    <template v-else> 命中 {{ totalMarks }} 处 </template>
                </span>
                <span class="manual-hits-float__divider" />
                <button
                    type="button"
                    class="manual-hits-float__btn"
                    :disabled="totalMarks === 0"
                    @click="jumpHit(-1)"
                >
                    上一个
                </button>
                <button
                    type="button"
                    class="manual-hits-float__btn"
                    :disabled="totalMarks === 0"
                    @click="jumpHit(1)"
                >
                    下一个
                </button>
            </div>
        </Teleport>
        </div>
    </div>
</template>

<script setup lang="ts">
import { ElImageViewer } from 'element-plus'

import { escapeHtml, highlightHtml } from '../utils/manual-parser'
import type { ManualPlatform, ParsedManual, TocItem } from '../utils/manual-parser'

const props = withDefaults(
    defineProps<{
        manual: ParsedManual
        keyword?: string
        targetAnchor?: string
        jumpNonce?: number
    }>(),
    { keyword: '', targetAnchor: '', jumpNonce: 0 }
)

const emit = defineEmits<{
    (event: 'switch-manual', platform: ManualPlatform): void
}>()

const rootRef = ref<HTMLElement | null>(null)
const contentRef = ref<HTMLElement | null>(null)

const activeId = ref<string>(props.manual.toc[0]?.id ?? '')
const tocDrawerVisible = ref(false)
const previewVisible = ref(false)
const previewIndex = ref(0)
const hitCursor = ref(-1)
const totalMarks = ref(0)

const imageUrls = computed(() => props.manual.images.map((image) => image.src))

const renderHtml = (html: string): string => highlightHtml(html, props.keyword)
const renderTitle = (title: string): string => highlightHtml(escapeHtml(title), props.keyword)

const getHighlightMarks = (): HTMLElement[] =>
    Array.from(contentRef.value?.querySelectorAll<HTMLElement>('mark.help-highlight') ?? [])

const clearCurrentHitMark = () => {
    contentRef.value
        ?.querySelectorAll<HTMLElement>('mark.help-highlight.is-current-hit')
        .forEach((el) => el.classList.remove('is-current-hit'))
}

const syncMarkCount = () => {
    totalMarks.value = props.keyword.trim() ? getHighlightMarks().length : 0
}

const scrollContainer = (): HTMLElement | null =>
    (rootRef.value?.closest('.el-scrollbar__wrap') as HTMLElement | null) ?? null

let anchorStabilizeCleanup: (() => void) | null = null

const clearAnchorStabilizer = () => {
    anchorStabilizeCleanup?.()
    anchorStabilizeCleanup = null
}

const scrollToSection = (anchor: string, flash = false, stabilize = false) => {
    if (!anchor) {
        return
    }
    const element = document.getElementById(`help-sec-${anchor}`)
    if (!element) {
        return
    }
    clearAnchorStabilizer()
    element.scrollIntoView({ behavior: stabilize ? 'auto' : 'smooth', block: 'start' })
    activeId.value = anchor
    if (flash) {
        element.classList.add('is-target-flash')
        window.setTimeout(() => element.classList.remove('is-target-flash'), 1500)
    }

    if (stabilize && contentRef.value) {
        const host = contentRef.value
        const realign = () => {
            const targetEl = document.getElementById(`help-sec-${anchor}`)
            if (targetEl) {
                targetEl.scrollIntoView({ behavior: 'auto', block: 'start' })
                activeId.value = anchor
            }
        }
        const onImageSettled = () => realign()
        host.addEventListener('load', onImageSettled, true)
        const t1 = window.setTimeout(realign, 180)
        const t2 = window.setTimeout(realign, 450)
        const tEnd = window.setTimeout(() => clearAnchorStabilizer(), 1000)
        anchorStabilizeCleanup = () => {
            host.removeEventListener('load', onImageSettled, true)
            window.clearTimeout(t1)
            window.clearTimeout(t2)
            window.clearTimeout(tEnd)
        }
    }
}

const jumpHit = (step: number) => {
    const marks = getHighlightMarks()
    totalMarks.value = marks.length
    if (!marks.length) {
        return
    }
    const nextIndex =
        hitCursor.value < 0
            ? step > 0
                ? 0
                : marks.length - 1
            : ((hitCursor.value + step) % marks.length + marks.length) % marks.length
    hitCursor.value = nextIndex

    clearCurrentHitMark()
    const targetMark = marks[nextIndex]
    targetMark.classList.add('is-current-hit')

    const rect = targetMark.getBoundingClientRect()
    const farJump = Math.abs(rect.top) > 1200
    clearAnchorStabilizer()
    targetMark.scrollIntoView({ behavior: farJump ? 'auto' : 'smooth', block: 'center' })

    if (farJump && contentRef.value) {
        const host = contentRef.value
        const realign = () => {
            if (targetMark.isConnected) {
                targetMark.scrollIntoView({ behavior: 'auto', block: 'center' })
            }
        }
        host.addEventListener('load', realign, true)
        const t1 = window.setTimeout(realign, 180)
        const tEnd = window.setTimeout(() => clearAnchorStabilizer(), 700)
        anchorStabilizeCleanup = () => {
            host.removeEventListener('load', realign, true)
            window.clearTimeout(t1)
            window.clearTimeout(tEnd)
        }
    }

    const secTitle = targetMark
        .closest('.manual-section')
        ?.querySelector<HTMLElement>('.manual-section__title')
    if (secTitle?.id.startsWith('help-sec-')) {
        activeId.value = secTitle.id.slice('help-sec-'.length)
    }
}

const handleDrawerNavigate = (item: TocItem) => {
    tocDrawerVisible.value = false
    scrollToSection(item.id)
}

const backToTop = () => {
    const container = scrollContainer()
    if (container) {
        container.scrollTo({ top: 0, behavior: 'smooth' })
    } else {
        window.scrollTo({ top: 0, behavior: 'smooth' })
    }
}

const handleContentClick = (event: MouseEvent) => {
    const target = event.target as HTMLElement | null
    if (!target) {
        return
    }

    const image = target.closest('img[data-preview-index]') as HTMLElement | null
    if (image) {
        const index = Number(image.dataset.previewIndex ?? '0')
        previewIndex.value = Number.isNaN(index) ? 0 : index
        previewVisible.value = true
        return
    }

    const anchorLink = target.closest('a[data-help-anchor]') as HTMLElement | null
    if (anchorLink) {
        event.preventDefault()
        const anchor = anchorLink.dataset.helpAnchor ?? ''
        scrollToSection(anchor, true)
        return
    }

    const manualLink = target.closest('a[data-help-manual]') as HTMLElement | null
    if (manualLink) {
        event.preventDefault()
        const platform = manualLink.dataset.helpManual
        if (platform === 'backend' || platform === 'frontend') {
            emit('switch-manual', platform)
        }
    }
}

let observer: IntersectionObserver | null = null

const setupObserver = () => {
    observer?.disconnect()
    observer = null

    const content = contentRef.value
    if (!content || typeof IntersectionObserver === 'undefined') {
        return
    }

    observer = new IntersectionObserver(
        (entries) => {
            const visible = entries
                .filter((entry) => entry.isIntersecting)
                .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)
            const first = visible[0]
            if (first && first.target.id.startsWith('help-sec-')) {
                activeId.value = first.target.id.slice('help-sec-'.length)
            }
        },
        {
            root: scrollContainer(),
            rootMargin: '-8% 0px -76% 0px',
            threshold: 0
        }
    )

    content.querySelectorAll('.manual-section__title').forEach((element) => {
        observer?.observe(element)
    })
}

watch(
    () => props.manual.key,
    () => {
        activeId.value = props.manual.toc[0]?.id ?? ''
        hitCursor.value = -1
        clearCurrentHitMark()
        nextTick(() => {
            setupObserver()
            syncMarkCount()
        })
    }
)

watch(
    [() => props.targetAnchor, () => props.jumpNonce],
    ([anchor]) => {
        if (!anchor) {
            return
        }
        nextTick(() => scrollToSection(anchor, true, true))
    }
)

watch(
    () => props.keyword,
    () => {
        hitCursor.value = -1
        clearCurrentHitMark()
        nextTick(() => syncMarkCount())
    }
)

onMounted(() => {
    setupObserver()
    nextTick(() => syncMarkCount())
    if (props.targetAnchor) {
        nextTick(() => scrollToSection(props.targetAnchor, true, true))
    }
})

onBeforeUnmount(() => {
    clearAnchorStabilizer()
    observer?.disconnect()
    observer = null
})
</script>

<style lang="scss" scoped>
.manual-reader-shell {
    container-type: inline-size;
    width: 100%;
    min-width: 0;
}

.manual-reader {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 244px;
    gap: 18px;
    align-items: start;
}

.manual-reader__main {
    min-width: 0;
    padding: 18px 22px 26px;
}

.manual-head {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--admin-color-border);
}

.manual-head__meta {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 10px;
    min-width: 0;
}

.manual-title {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    line-height: 1.4;
    color: var(--admin-color-title);
}

.manual-updated {
    font-size: 12px;
    color: var(--admin-color-muted);
}

.manual-toc-trigger {
    display: none;
    margin-left: auto;
}

.manual-content {
    padding-top: 6px;
}

.manual-intro {
    margin-top: 14px;
    padding: 12px 14px;
    border: 1px solid color-mix(in srgb, var(--el-color-primary) 22%, var(--admin-color-border));
    border-radius: var(--admin-radius-sm);
    background: color-mix(in srgb, var(--el-color-primary) 5%, var(--admin-surface-card));

    :deep(.md-quote) {
        margin: 0;
        padding: 0;
        border: none;
        background: transparent;
        color: var(--admin-color-muted);
        font-size: 13px;
        line-height: 1.75;
    }

    :deep(.md-quote-line) {
        margin: 0;
    }

    :deep(.md-link) {
        color: var(--el-color-primary);
        text-decoration: none;

        &:hover {
            text-decoration: underline;
        }
    }
}

.manual-section {
    margin-top: 26px;
}

.manual-section__title {
    margin: 0 0 10px;
    color: var(--admin-color-title);
    scroll-margin-top: 14px;
    border-radius: 4px;

    &.is-level-2 {
        padding-bottom: 8px;
        border-bottom: 1px solid var(--admin-color-border);
        font-size: 18px;
        font-weight: 600;
        line-height: 1.45;
    }

    &.is-level-3 {
        padding-left: 10px;
        border-left: 3px solid color-mix(in srgb, var(--el-color-primary) 55%, transparent);
        font-size: 15px;
        font-weight: 600;
        line-height: 1.5;
    }

    &.is-target-flash {
        animation: manual-target-flash 1.5s ease;
    }
}

@keyframes manual-target-flash {
    0% {
        background: color-mix(in srgb, var(--el-color-primary) 22%, transparent);
    }
    100% {
        background: transparent;
    }
}

.md-body {
    font-size: 13px;
    line-height: 1.8;
    color: var(--admin-color-title);

    :deep(p) {
        margin: 8px 0;
    }

    :deep(.md-h4) {
        margin: 18px 0 8px;
        font-size: 14px;
        font-weight: 600;
        color: var(--admin-color-title);
    }

    :deep(strong) {
        color: var(--admin-color-title);
        font-weight: 600;
    }

    :deep(.md-quote) {
        margin: 10px 0;
        padding: 10px 14px;
        border-left: 3px solid var(--el-color-primary);
        border-radius: 0 8px 8px 0;
        background: var(--admin-surface-soft);
        color: var(--admin-color-muted);
    }

    :deep(.md-quote-line) {
        margin: 0;
    }

    :deep(.md-quote .md-list) {
        margin: 4px 0 0;
    }

    :deep(.md-list) {
        margin: 8px 0;
        padding-left: 22px;
    }

    :deep(.md-list li) {
        margin: 4px 0;
    }

    :deep(.md-inline-code) {
        padding: 1px 5px;
        border-radius: 4px;
        background: var(--admin-surface-soft);
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12px;
        color: #b54708;
    }

    :deep(.md-link) {
        color: var(--el-color-primary);
        text-decoration: none;

        &:hover {
            text-decoration: underline;
        }
    }

    :deep(.md-divider) {
        margin: 20px 0 0;
        border: none;
        border-top: 1px solid var(--admin-color-border);
    }

    :deep(.md-table-wrap) {
        margin: 12px 0;
        overflow-x: auto;
        border: 1px solid var(--admin-color-border);
        border-radius: var(--admin-radius-sm);
    }

    :deep(.md-table) {
        width: 100%;
        border-collapse: collapse;
        font-size: 12.5px;
        line-height: 1.6;
    }

    :deep(.md-table th) {
        padding: 9px 12px;
        border-bottom: 1px solid var(--admin-color-border);
        background: var(--table-header-bg-color);
        color: var(--admin-color-title);
        font-weight: 600;
        text-align: left;
        white-space: nowrap;
    }

    :deep(.md-table td) {
        padding: 9px 12px;
        border-bottom: 1px solid var(--admin-color-border);
        vertical-align: top;
    }

    :deep(.md-table tr:last-child td) {
        border-bottom: none;
    }

    :deep(.md-figure) {
        margin: 14px 0;
        text-align: center;
    }

    :deep(.md-table .md-figure) {
        margin: 0;
    }

    :deep(.md-img) {
        display: block;
        width: auto;
        max-width: 100%;
        max-height: 540px;
        height: auto;
        margin: 0 auto;
        border: 1px solid var(--admin-color-border);
        border-radius: 8px;
        object-fit: contain;
        cursor: zoom-in;
    }

    :deep(.md-table .md-img) {
        max-height: 440px;
    }

    :deep(.md-figcaption) {
        margin-top: 6px;
        font-size: 12px;
        color: var(--admin-color-muted);
    }

    :deep(.help-highlight) {
        padding: 0 2px;
        border-radius: 3px;
        background: #fff1b8;
        color: #1f2937;
        transition: background-color 0.15s ease, box-shadow 0.15s ease;
    }

    :deep(.help-highlight.is-current-hit) {
        background: #f59e0b;
        color: #ffffff;
        box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.32);
    }
}

.manual-section__title {
    :deep(.help-highlight) {
        padding: 0 2px;
        border-radius: 3px;
        background: #fff1b8;
        color: #1f2937;
    }

    :deep(.help-highlight.is-current-hit) {
        background: #f59e0b;
        color: #ffffff;
        box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.32);
    }
}

.manual-toc {
    position: sticky;
    top: 16px;
    display: flex;
    flex-direction: column;
    max-height: calc(100vh - 180px);
    padding: 14px 12px 10px;
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    background: var(--admin-surface-card);
    box-shadow: var(--admin-shadow-soft);
    overflow-y: auto;
}

.manual-toc__title {
    padding: 0 8px 8px;
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.04em;
    color: var(--admin-color-muted);
}

.manual-toc__nav {
    display: flex;
    flex-direction: column;
    gap: 1px;
}

.manual-toc__item {
    padding: 5px 8px;
    border: none;
    border-radius: 6px;
    background: transparent;
    font-size: 12.5px;
    line-height: 1.55;
    color: var(--admin-color-muted);
    text-align: left;
    cursor: pointer;
    transition: all 0.15s ease;

    &:hover {
        color: var(--admin-color-title);
        background: var(--admin-surface-soft);
    }

    &.is-level-3 {
        padding-left: 18px;
        font-size: 12px;
    }

    &.is-active {
        background: color-mix(in srgb, var(--el-color-primary) 10%, transparent);
        color: var(--el-color-primary);
        font-weight: 600;
    }
}

.manual-toc__top {
    margin-top: 10px;
    padding: 7px 8px 2px;
    border: none;
    border-top: 1px solid var(--admin-color-border);
    background: transparent;
    font-size: 12px;
    color: var(--admin-color-muted);
    text-align: left;
    cursor: pointer;

    &:hover {
        color: var(--el-color-primary);
    }
}

@container (max-width: 979px) {
    .manual-reader {
        grid-template-columns: minmax(0, 1fr) 212px;
        gap: 14px;
    }

    .manual-reader__main {
        padding: 16px 18px 22px;
    }
}

@container (max-width: 719px) {
    .manual-reader {
        grid-template-columns: minmax(0, 1fr);
    }

    .manual-toc {
        display: none;
    }

    .manual-toc-trigger {
        display: inline-flex;
    }
}

@media (max-width: 768px) {
    .manual-reader__main {
        padding: 14px;
    }
}
</style>

<style lang="scss">
.manual-hits-float {
    position: fixed;
    right: 28px;
    bottom: 24px;
    z-index: 40;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 6px 8px 6px 14px;
    border: 1px solid var(--admin-color-border);
    border-radius: 999px;
    background: color-mix(in srgb, var(--admin-surface-card) 94%, transparent);
    backdrop-filter: blur(10px);
    box-shadow: 0 10px 28px rgba(16, 24, 40, 0.14);
}

.manual-hits-float__count {
    min-width: 58px;
    font-size: 12.5px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--admin-color-title);
}

.manual-hits-float__divider {
    width: 1px;
    height: 14px;
    margin: 0 4px;
    background: var(--admin-color-border);
}

.manual-hits-float__btn {
    height: 28px;
    padding: 0 10px;
    border: none;
    border-radius: 999px;
    background: transparent;
    font-size: 12.5px;
    font-weight: 500;
    color: var(--el-color-primary);
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease;

    &:hover:not(:disabled) {
        background: color-mix(in srgb, var(--el-color-primary) 10%, transparent);
    }

    &:disabled {
        color: var(--el-text-color-placeholder);
        cursor: not-allowed;
    }
}

@media (max-width: 768px) {
    .manual-hits-float {
        right: 14px;
        bottom: 16px;
    }
}
</style>
