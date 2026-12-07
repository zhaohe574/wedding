/**
 * 长图文流式加载的纯逻辑模块。
 *
 * 只做解析、切片与并发窗口计算，不依赖 vue / uni 全局对象：
 *  - 组件按视口把块窗口逐步放大，避免长图文一次性挂载全部 <image>；
 *  - 图片按队列限流激活，避免 widthFix 初始高度塌陷导致的并发雪崩。
 */

export const INITIAL_STREAM_IMAGES = 2
export const STREAM_BATCH_IMAGES = 2
export const INITIAL_STREAM_TEXTS = 6
export const STREAM_BATCH_TEXTS = 6
export const MAX_CONCURRENT_IMAGE_LOADS = 2
export const STREAM_PRELOAD_MARGIN_PX = 520
export const IMAGE_SETTLE_TIMEOUT_MS = 12000

export type Align = 'left' | 'center' | 'right'
export type FontSize = 'sm' | 'md' | 'lg'

export interface LongTextStyle {
    align: Align
    fontSize: FontSize
    color: string
    bold: boolean
}

export type LongBlock =
    | { type: 'text'; content: string; style: LongTextStyle }
    | { type: 'image'; images: string[] }

export interface StreamImageItem {
    key: string
    url: string
    imageIndex: number
    streamIndex: number
}

export interface StreamTextBlock {
    type: 'text'
    key: string
    blockIndex: number
    isAfterImage: boolean
    content: string
    style: LongTextStyle
}

export interface StreamImageBlock {
    type: 'image'
    key: string
    blockIndex: number
    isFirst: boolean
    isFlush: boolean
    isCard: boolean
    images: StreamImageItem[]
    allImages: string[]
    truncated: boolean
}

export type StreamBlock = StreamTextBlock | StreamImageBlock

export interface StreamSliceResult {
    blocks: StreamBlock[]
    renderedImageCount: number
    renderedTextCount: number
    totalImageCount: number
    totalTextCount: number
    hasMore: boolean
    mountedImageKeys: string[]
}

export const DEFAULT_LONG_TEXT_STYLE: LongTextStyle = {
    align: 'left',
    fontSize: 'md',
    color: 'var(--c-ink)',
    bold: false
}

function stripHtml(input: string) {
    return input
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/(p|div|li|h[1-6])>/gi, '\n')
        .replace(/<[^>]+>/g, '')
        .replace(/&nbsp;/gi, ' ')
        .replace(/&amp;/gi, '&')
        .replace(/&lt;/gi, '<')
        .replace(/&gt;/gi, '>')
        .replace(/&quot;/gi, '"')
        .replace(/&#39;/gi, "'")
        .replace(/\n{3,}/g, '\n\n')
        .trim()
}

function normalizeStyle(raw: any): LongTextStyle {
    const align: Align = ['left', 'center', 'right'].includes(raw?.align) ? raw.align : 'left'
    const fontSize: FontSize = ['sm', 'md', 'lg'].includes(raw?.fontSize) ? raw.fontSize : 'md'
    const color =
        typeof raw?.color === 'string' && /^#[0-9a-f]{3,8}$/i.test(raw.color.trim())
            ? raw.color.trim()
            : DEFAULT_LONG_TEXT_STYLE.color
    return { align, fontSize, color, bold: Boolean(raw?.bold) }
}

function imageUrlOf(item: any) {
    if (typeof item === 'string') return item.trim()
    return String(item?.url || item?.path || item?.src || '').trim()
}

function fallbackBlocks(raw: string): LongBlock[] {
    // 解析失败的 JSON（以 [ / { 开头）不把原文当正文展示，避免整页出现 JSON 字符串
    if (/^\s*[[{]/.test(raw)) return []
    const text = stripHtml(raw)
    if (!text) return []
    return text
        .split(/\n{2,}/)
        .map((content) => content.trim())
        .filter(Boolean)
        .map((content) => ({ type: 'text' as const, content, style: { ...DEFAULT_LONG_TEXT_STYLE } }))
}

export function parseLongDetailBlocks(
    rawContent: string,
    resolveUrl: (url?: string) => string
): LongBlock[] {
    const raw = String(rawContent || '').trim()
    if (!raw) return []

    let parsed: any
    try {
        parsed = JSON.parse(raw)
    } catch {
        return fallbackBlocks(raw)
    }
    if (!Array.isArray(parsed)) return fallbackBlocks(raw)

    const list: LongBlock[] = []
    for (const item of parsed) {
        if (!item || typeof item !== 'object') continue

        if (item.type === 'image') {
            const images = (Array.isArray(item.images) ? item.images : [])
                .map(imageUrlOf)
                .filter(Boolean)
                .map((url: string) => resolveUrl(url))
            if (images.length) list.push({ type: 'image', images })
            continue
        }

        if (item.type === 'text') {
            const content = String(item.content || '').trim()
            if (content) list.push({ type: 'text', content, style: normalizeStyle(item.style) })
        }
    }
    return list
}

export function sliceLongDetailStream(
    blocks: LongBlock[],
    imageLimit: number,
    textLimit: number
): StreamSliceResult {
    const totalImageCount = blocks.reduce(
        (sum, block) => sum + (block.type === 'image' ? block.images.length : 0),
        0
    )
    const totalTextCount = blocks.filter((block) => block.type === 'text').length

    const safeImageLimit = Math.max(0, imageLimit)
    const safeTextLimit = Math.max(0, textLimit)
    const out: StreamBlock[] = []
    const mountedImageKeys: string[] = []
    let usedImages = 0
    let usedTexts = 0
    let streamIndex = 0
    let stopped = false

    for (let blockIndex = 0; blockIndex < blocks.length; blockIndex += 1) {
        const block = blocks[blockIndex]

        if (block.type === 'text') {
            if (usedTexts >= safeTextLimit) {
                stopped = true
                break
            }
            out.push({
                type: 'text',
                key: `text-${blockIndex}`,
                blockIndex,
                isAfterImage: blockIndex > 0 && blocks[blockIndex - 1].type === 'image',
                content: block.content,
                style: block.style
            })
            usedTexts += 1
            continue
        }

        const remaining = safeImageLimit - usedImages
        if (remaining <= 0) {
            stopped = true
            break
        }

        const take = Math.min(block.images.length, remaining)
        const images: StreamImageItem[] = []
        for (let i = 0; i < take; i += 1) {
            const item: StreamImageItem = {
                key: `img-${blockIndex}-${i}`,
                url: block.images[i],
                imageIndex: i,
                streamIndex: streamIndex++
            }
            images.push(item)
            mountedImageKeys.push(item.key)
        }

        out.push({
            type: 'image',
            key: `images-${blockIndex}`,
            blockIndex,
            isFirst: blockIndex === 0,
            isFlush: blockIndex > 0 && blocks[blockIndex - 1].type === 'image',
            isCard: blockIndex === 0 || blocks[blockIndex - 1].type !== 'image',
            images,
            allImages: block.images,
            truncated: take < block.images.length
        })
        usedImages += take

        // 未渲染完的图片块不能跳过：顺序即排版契约
        if (take < block.images.length) {
            stopped = true
            break
        }
    }

    return {
        blocks: out,
        renderedImageCount: usedImages,
        renderedTextCount: usedTexts,
        totalImageCount,
        totalTextCount,
        hasMore: stopped || usedImages < totalImageCount || usedTexts < totalTextCount,
        mountedImageKeys
    }
}

export function pickNextImageKeysToActivate(
    mountedImageKeys: string[],
    activated: Record<string, boolean>,
    settled: Record<string, boolean>,
    maxConcurrent = MAX_CONCURRENT_IMAGE_LOADS
): string[] {
    const inFlight = mountedImageKeys.filter(
        (key) => Boolean(activated[key]) && !settled[key]
    ).length
    if (inFlight >= maxConcurrent) return []

    const pending: string[] = []
    let slots = maxConcurrent - inFlight
    for (const key of mountedImageKeys) {
        if (slots <= 0) break
        if (activated[key]) continue
        pending.push(key)
        slots -= 1
    }
    return pending
}

export function canExpandStreamWindow(
    mountedImageKeys: string[],
    activated: Record<string, boolean>,
    settled: Record<string, boolean>,
    maxConcurrent = MAX_CONCURRENT_IMAGE_LOADS
): boolean {
    // 背压：窗口内还有未激活图片时不追加新块，避免慢网下无限挂载
    if (mountedImageKeys.some((key) => !activated[key])) return false
    const inFlight = mountedImageKeys.filter(
        (key) => Boolean(activated[key]) && !settled[key]
    ).length
    return inFlight < maxConcurrent
}
