import { useAppStore, type PageShareImageConfig } from '@/stores/app'

/**
 * 分享卡片统一出口。
 *
 * 微信分享卡片的标题 / 封面是「品牌名 + 图标」最容易被漏掉的展示位：
 * 页面里各自拼「品牌名 + 婚礼主持」会出现「后台改了名称，分享出去还是旧名」。
 * 所有 `onShareAppMessage` / `onShareTimeline` 一律走这里，标题缺省值由品牌配置补。
 *
 * query 规则：
 *  - 转发链接的 query 会原样带给接收方，凭证类参数（token / code / order_id …）
 *    必须剔除，否则「分享一次动态」等于把登录态或订单号送出去；
 *  - 落地页里的 query 会被解析（decode 失败保留原值）后与调用方传入的 query 合并，
 *    传入空值表示删除该键 —— 页面不需要自己拼 `?a=1&b=2`，也不怕拼错编码。
 */

/** 敏感 query 键（小写比对）：分享链接必须剔除，避免凭证 / 订单号随卡片外泄 */
const SENSITIVE_QUERY_KEYS = new Set([
    'token',
    'code',
    'password',
    'mobile',
    'phone',
    'session',
    'session_key',
    'openid',
    'unionid',
    'state',
    'order_id',
    'orderid'
])

export type ShareQuery = Record<string, string | number | boolean | null | undefined>

/** 分享渠道：好友卡片 5:4 横图，朋友圈单图 1:1 缩略图 */
export type ShareChannel = 'appMessage' | 'timeline'

/** 候选图允许缺省，调用方直接传接口字段不用先判 null */
export type ShareImageCandidate = string | null | undefined

/** 品牌内置首屏横图：所有候选都不可用时的最后一张 5:4 封面 */
export const DEFAULT_SHARE_COVER = '/static/images/hero-ceremony.jpg'

/** 后台默认占位头像：分享卡片里比品牌图更难看，直接跳过 */
const DEFAULT_AVATAR_PATH = '/static/images/user/default_avatar.png'

export interface SharePayload {
    title: string
    path: string
    imageUrl?: string
    /** 异步补全封面后的完整载荷（微信转发卡片等宽图裁剪完成后回填） */
    promise?: Promise<Omit<SharePayload, 'promise'>>
}

export interface TimelineSharePayload {
    title: string
    query?: string
    imageUrl?: string
}

export interface ShareOptions {
    /** 内容自身的标题（主持人名 / 动态标题）；为空则用「品牌名 + suffix」 */
    title?: string
    /** 分享落地页（可带 query，会被解析合并） */
    path: string
    /** 追加 / 覆盖的 query；敏感键与空值会被剔除 */
    query?: ShareQuery
    /** 内容封面；为空则用后台配置的品牌图标 */
    imageUrl?: string
    /** 好友转发（5:4）候选图，按顺序取第一张可用；imageUrl 排在最前保持兼容 */
    imageUrls?: ShareImageCandidate[]
    /** 朋友圈专用主候选（1:1 清晰图，通常是头像 / 品牌标） */
    timelineImageUrl?: string
    /** 朋友圈专用候选序列，优先于 imageUrl / imageUrls */
    timelineImageUrls?: ShareImageCandidate[]
    /** 标题后缀，如「婚礼主持」。只在 title 为空时参与拼接 */
    suffix?: string
    /** 标题长度上限（按 Unicode 码点），超出截断并补省略号 */
    maxTitleLength?: number
    /** 显式指定后台配置页标识（如电子名片页传 'card_poster'），不传则按 path 推导 */
    pageKey?: string
}

/** 朋友圈分享没有落地页 path，只带 title / query / imageUrl */
export type TimelineShareOptions = Omit<ShareOptions, 'path'> & { path?: string }

/**
 * 分享文案清洗：折叠连续空白、去首尾空格，并按码点截断。
 *
 * 微信卡片标题会被系统再截一次，长标题（尤其是拼接了动态正文的）留给用户的是
 * 「前半句 + 省略号」，这里先按统一上限收口，保证各页面标题观感一致。
 */
export function sanitizeShareText(raw?: string, maxLen = 36): string {
    const text = String(raw ?? '')
        .replace(/\s+/g, ' ')
        .trim()
    if (!text) return ''
    if (maxLen <= 1) return text.slice(0, 1)
    const chars = [...text]
    if (chars.length <= maxLen) return text
    return `${chars.slice(0, Math.max(1, maxLen - 1)).join('')}…`
}

/**
 * 居中裁剪的纯计算：按目标宽高比在图片中心裁出最大区域。
 *
 * 微信转发卡片固定 5:4，默认从图片顶部 / 左上角裁剪，竖图只剩头、宽图丢两侧，
 * 这里先算好居中裁剪矩形，再配合 canvas 的 drawImage 精确输出 5:4。
 */
export function computeCenterCropRect(
    imgW: number,
    imgH: number,
    targetRatio: number
): { sx: number; sy: number; sw: number; sh: number } {
    if (imgW / imgH > targetRatio) {
        // 偏宽：高度取满，横向居中裁切
        const sh = imgH
        const sw = imgH * targetRatio
        return { sx: (imgW - sw) / 2, sy: 0, sw, sh }
    }
    // 偏高 / 竖图 / 方图：宽度取满，纵向居中裁切
    const sw = imgW
    const sh = imgW / targetRatio
    return { sx: 0, sy: (imgH - sh) / 2, sw, sh }
}

/**
 * 富文本首个图片地址：长详情 / 作品介绍里的首图常是唯一的横版素材。
 * 只做字符串提取，不解析 DOM（小程序没有可用的 DOMParser）。
 */
export function extractFirstHtmlImage(html?: string): string {
    const source = String(html ?? '')
    if (!source) return ''
    const hit = /<img\b[^>]*?\bsrc\s*=\s*(?:"([^"]+)"|'([^']+)'|([^\s"'=<>`]+))/i.exec(source)
    if (!hit) return ''
    return String(hit[1] || hit[2] || hit[3] || '')
        .replace(/&amp;/g, '&')
        .trim()
}

/**
 * 候选图可用性：分享卡片只认真实位图。
 * 默认头像、data: 内联图、矢量 / 音视频文件在接收方手机上要么空白要么不显示，统一跳过。
 */
function isValidShareImageCandidate(value: string): boolean {
    if (!value) return false
    if (/^data:/i.test(value)) return false
    const path = value.split(/[?#]/)[0]
    if (!path) return false
    if (path === DEFAULT_AVATAR_PATH || path.endsWith(DEFAULT_AVATAR_PATH)) return false
    if (/\.(svg|mp4|mov|m4v|webm|m3u8|avi|mkv|mp3|wav|aac)$/i.test(path)) return false
    return true
}

/**
 * 单张候选图归一化：校验可用性并补全域名。
 * 分享卡片只认完整 URL；域名为空时相对路径直接判为不可用。
 */
function resolveShareImageUrl(value: string): string | undefined {
    const appStore = useAppStore()
    const domain = String(appStore.config?.domain || '')
        .trim()
        .replace(/\/+$/, '')
    if (!isValidShareImageCandidate(value)) return undefined
    if (/^https?:\/\//.test(value) || value.startsWith('/static/')) return value
    if (value.startsWith('/')) {
        return domain ? `${domain}${value}` : undefined
    }
    return domain ? `${domain}/${value}` : undefined
}

/**
 * 分享封面解析：候选图 → 品牌首屏横图 → 内置横图 → 品牌图标，逐个校验可用性。
 *
 * 后台下发的图片多是 `/storage/...` 这类相对路径，微信分享卡片只认完整 URL；
 * 但域名为空时拼出来的 `/storage/...` 在接收方手机上同样是坏图。
 * 所以：能用就返回完整地址，不能用就跳过，全部不可用时返回 undefined
 * （让微信回落到页面截图），绝不返回空串或缺域名的相对路径。
 *
 * 频道差异只在默认兜底顺序：好友卡片优先横版首屏图，朋友圈优先方形品牌标。
 */
export function resolveShareImage(
    raw?: ShareImageCandidate | ShareImageCandidate[],
    channel: ShareChannel = 'appMessage'
): string | undefined {
    const appStore = useAppStore()
    const shareCover = appStore.shareCoverUrl
    const brandLogo = appStore.brand.logo

    const ownCandidates = Array.isArray(raw) ? raw : [raw]
    const candidates =
        channel === 'appMessage'
            ? [...ownCandidates, shareCover, DEFAULT_SHARE_COVER, brandLogo]
            : [...ownCandidates, brandLogo, shareCover, DEFAULT_SHARE_COVER]

    for (const candidate of candidates) {
        const value = String(candidate ?? '').trim()
        const resolved = resolveShareImageUrl(value)
        if (resolved) return resolved
    }
    return undefined
}

/** 把 query 对象编码成 `k=v&k=v`；剔除敏感键与空值 */
export function buildShareQuery(query?: ShareQuery): string {
    if (!query) return ''
    const parts: string[] = []
    for (const key of Object.keys(query)) {
        if (SENSITIVE_QUERY_KEYS.has(key.toLowerCase())) continue
        const value = query[key]
        if (value === undefined || value === null || value === '') continue
        parts.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`)
    }
    return parts.join('&')
}

/** 拆分 `path?query`，query 保持原始编码，交给 parseQueryString 安全解码 */
function splitSharePath(path?: string): { pathname: string; rawQuery: string } {
    const raw = String(path || '')
    const qIndex = raw.indexOf('?')
    if (qIndex < 0) return { pathname: raw, rawQuery: '' }
    return { pathname: raw.slice(0, qIndex), rawQuery: raw.slice(qIndex + 1) }
}

/**
 * 页面路径 → 后台分享配置页标识（与 MiniappShareConfigService::PAGE_DEFINITIONS 一一对应）。
 * 详情页会带 id 等 query，匹配前统一去掉 query、补前导 `/`。
 */
export const PATH_TO_SHARE_PAGE_KEY: Record<string, string> = {
    '/pages/index/index': 'index',
    '/pages/feed/feed': 'feed',
    '/pages/query/query': 'query',
    '/pages/search/search': 'search',
    '/pages/about/about': 'about',
    '/pages/customer-service/customer-service': 'customer_service',
    '/packages/pkg-catalog/pages/staff-list/staff-list': 'staff_list',
    '/packages/pkg-catalog/pages/case-list/case-list': 'case_list',
    '/packages/pkg-catalog/pages/staff-detail/staff-detail': 'staff_detail',
    '/packages/pkg-catalog/pages/work-detail/work-detail': 'work_detail',
    '/packages/pkg-catalog/pages/article-detail/article-detail': 'article_detail',
    '/packages/pkg-catalog/pages/feed-detail/feed-detail': 'feed_detail',
    '/packages/pkg-staff/pages/card-poster/card-poster': 'card_poster'
}

/** 按分享落地页推导后台配置页标识；未收录的页面返回空串 */
function inferSharePageKey(path?: string): string {
    const pathname = splitSharePath(path).pathname.trim()
    if (!pathname) return ''
    const normalized = `/${pathname.replace(/^\/+/, '')}`
    return PATH_TO_SHARE_PAGE_KEY[normalized] || ''
}

/** decodeURIComponent 遇到非法百分号编码会抛错，此时保留原值而不是让整条分享链路崩掉 */
function safeDecode(value: string): string {
    try {
        return decodeURIComponent(value)
    } catch {
        return value
    }
}

/** 解析落地页自带 query，并按敏感键规则过滤 */
function parseQueryString(raw: string): Record<string, string> {
    const result: Record<string, string> = {}
    if (!raw) return result
    for (const pair of raw.split('&')) {
        if (!pair) continue
        const eq = pair.indexOf('=')
        const key = safeDecode(eq >= 0 ? pair.slice(0, eq) : pair)
        if (!key) continue
        if (SENSITIVE_QUERY_KEYS.has(key.toLowerCase())) continue
        result[key] = eq >= 0 ? safeDecode(pair.slice(eq + 1)) : ''
    }
    return result
}

/**
 * 落地页 query 与调用方 query 合并：
 * 调用方传入的键覆盖同名原值，传入 undefined / null / '' 表示删除该键。
 */
function composeShareQuery(path: string | undefined, query?: ShareQuery): string {
    const merged = parseQueryString(splitSharePath(path).rawQuery)
    if (query) {
        for (const key of Object.keys(query)) {
            const value = query[key]
            if (value === undefined || value === null || value === '') {
                delete merged[key]
                continue
            }
            merged[key] = String(value)
        }
    }
    return buildShareQuery(merged)
}

/**
 * 分享落地页：统一成以单个 `/` 开头，query 已清洗。
 * 空路径回退首页 —— 分享卡片点开必须有一个能打开的页面。
 */
export function buildSharePath(path: string, query?: ShareQuery): string {
    const trimmed = splitSharePath(path).pathname.trim()
    const base = trimmed ? `/${trimmed.replace(/^\/+/, '')}` : '/pages/index/index'
    const qs = composeShareQuery(path, query)
    return qs ? `${base}?${qs}` : base
}

/** buildShare / buildTimelineShare 共享的标题与封面解析，避免两条链路各写一套 */
function resolveShareMeta(
    options: Pick<
        ShareOptions,
        | 'title'
        | 'suffix'
        | 'maxTitleLength'
        | 'imageUrl'
        | 'imageUrls'
        | 'timelineImageUrl'
        | 'timelineImageUrls'
        | 'pageKey'
    > & { path?: string },
    channel: ShareChannel
): { title: string; imageUrl?: string; preFramed: boolean } {
    const appStore = useAppStore()
    const brand = appStore.brand
    const title =
        sanitizeShareText(options.title, options.maxTitleLength) ||
        sanitizeShareText(`${brand.name}${options.suffix || ''}`, options.maxTitleLength)

    const sharedCandidates: ShareImageCandidate[] = [
        options.imageUrl,
        ...(options.imageUrls || [])
    ]
    const timelineCandidates = [
        options.timelineImageUrl,
        ...(options.timelineImageUrls || [])
    ]
    const contentCandidates =
        channel === 'timeline' &&
        (Boolean(options.timelineImageUrl) || (options.timelineImageUrls || []).length > 0)
            ? [...timelineCandidates, ...sharedCandidates]
            : sharedCandidates

    // 后台分享图：override 覆盖页面内容图，fallback 只在页面无图时兜底；全局默认图再退一层
    const pageKey = options.pageKey || inferSharePageKey(options.path)
    const pageCfg = pageKey ? appStore.getPageShareImage(pageKey) : null
    const defaultCfg = appStore.getPageShareImage('default')
    const channelImage = (config: PageShareImageConfig | null): string => {
        if (!config) return ''
        return channel === 'timeline' ? config.timeline : config.app_message
    }
    const pageImage = channelImage(pageCfg)
    const defaultImage = channelImage(defaultCfg)

    const candidates: ShareImageCandidate[] = []
    const overrideImage =
        pageCfg && pageCfg.priority === 'override' && pageImage ? pageImage : ''
    if (overrideImage) candidates.push(overrideImage)
    candidates.push(...contentCandidates)
    if (pageImage && pageImage !== overrideImage) candidates.push(pageImage)
    if (defaultImage) candidates.push(defaultImage)

    const imageUrl = resolveShareImage(candidates, channel)
    // 后台成品图（覆盖 / 兜底 / 全站默认）均已按 5:4 / 1:1 渲染好，命中后跳过客户端离屏 Canvas 二次裁剪
    const preFramedUrls = [pageImage, defaultImage]
        .map((url) => (url ? resolveShareImageUrl(url) : undefined))
        .filter((url): url is string => Boolean(url))
    const preFramed = Boolean(imageUrl && preFramedUrls.includes(imageUrl))

    return { title, imageUrl, preFramed }
}

// #ifdef MP-WEIXIN
/* 微信小程序转发卡片居中裁剪：离屏 Canvas 2D 输出精确 5:4，规避默认从顶部裁剪 */
declare const wx: any

const SHARE_CARD_WIDTH = 600
const SHARE_CARD_HEIGHT = 480
/** 精确 5:4 */
const SHARE_CARD_RATIO = SHARE_CARD_WIDTH / SHARE_CARD_HEIGHT
/** 原图比例落在这个容差内就不重编码，直接用原图 */
const RATIO_TOLERANCE = 0.02
/** 透明 PNG 转 JPEG 会变黑底，先铺白底 */
const SHARE_CARD_BACKGROUND = 'rgb(255, 255, 255)'
const SHARE_CARD_QUALITY = 0.85
/** 固定 6 个槽位循环覆盖，避免缓存目录无限膨胀 */
const SHARE_SLOT_COUNT = 6
/** 早于微信 3 秒上限的超时保护 */
const SHARE_CROP_TIMEOUT = 2400

const croppedShareCache = new Map<string, string>()
const slotOwners: Array<string | null> = new Array(SHARE_SLOT_COUNT).fill(null)
const croppedShareInflight = new Map<string, Promise<string>>()
let shareSlotCursor = 0

function shareUserDataPath(): string {
    try {
        return String(wx?.env?.USER_DATA_PATH || '')
    } catch {
        return ''
    }
}

function shareSlotFilePath(slot: number): string {
    const dir = shareUserDataPath()
    return dir ? `${dir}/share_center_54_${slot}.jpg` : ''
}

/** 命中缓存：文件被系统清理过就失效重来 */
function getCachedCenteredShareImage(sourceUrl: string): string | undefined {
    const cached = croppedShareCache.get(sourceUrl)
    if (!cached) return undefined
    if (cached === sourceUrl) return cached
    try {
        uni.getFileSystemManager().accessSync(cached)
        return cached
    } catch {
        croppedShareCache.delete(sourceUrl)
        const slot = slotOwners.indexOf(sourceUrl)
        if (slot >= 0) slotOwners[slot] = null
        return undefined
    }
}

/** 领取槽位：优先空槽，占满后从 cursor 起循环覆盖，并清理旧 URL 的缓存映射 */
function claimShareSlot(sourceUrl: string): number {
    const owned = slotOwners.indexOf(sourceUrl)
    if (owned >= 0) return owned
    let slot = slotOwners.indexOf(null)
    if (slot < 0) {
        slot = shareSlotCursor % SHARE_SLOT_COUNT
        shareSlotCursor += 1
    }
    const previous = slotOwners[slot]
    if (previous && previous !== sourceUrl) croppedShareCache.delete(previous)
    slotOwners[slot] = sourceUrl
    return slot
}

/** 裁剪并写入槽位文件；任何失败都安静回退 sourceUrl */
function cropShareImageToCenter(sourceUrl: string): Promise<string> {
    return new Promise<string>((resolve) => {
        const finish = (value: string) => resolve(value || sourceUrl)
        try {
            const cached = getCachedCenteredShareImage(sourceUrl)
            if (cached) {
                finish(cached)
                return
            }
            if (typeof wx === 'undefined' || typeof wx.createOffscreenCanvas !== 'function') {
                finish(sourceUrl)
                return
            }
            if (!shareUserDataPath()) {
                finish(sourceUrl)
                return
            }
            uni.getImageInfo({
                src: sourceUrl,
                fail: () => finish(sourceUrl),
                success: (info) => {
                    try {
                        const imgW = Number(info.width)
                        const imgH = Number(info.height)
                        if (!Number.isFinite(imgW) || !Number.isFinite(imgH) || imgW <= 0 || imgH <= 0) {
                            finish(sourceUrl)
                            return
                        }
                        if (Math.abs(imgW / imgH - SHARE_CARD_RATIO) <= RATIO_TOLERANCE) {
                            croppedShareCache.set(sourceUrl, sourceUrl)
                            finish(sourceUrl)
                            return
                        }
                        const canvas = wx.createOffscreenCanvas({
                            type: '2d',
                            width: SHARE_CARD_WIDTH,
                            height: SHARE_CARD_HEIGHT
                        })
                        const ctx = canvas?.getContext?.('2d')
                        if (!canvas || !ctx) {
                            finish(sourceUrl)
                            return
                        }
                        const image = canvas.createImage()
                        const drawAndExport = () => {
                            try {
                                const drawW = Number(image.width) || imgW
                                const drawH = Number(image.height) || imgH
                                if (!Number.isFinite(drawW) || !Number.isFinite(drawH) || drawW <= 0 || drawH <= 0) {
                                    finish(sourceUrl)
                                    return
                                }
                                const rect = computeCenterCropRect(drawW, drawH, SHARE_CARD_RATIO)
                                ctx.fillStyle = SHARE_CARD_BACKGROUND
                                ctx.fillRect(0, 0, SHARE_CARD_WIDTH, SHARE_CARD_HEIGHT)
                                ctx.drawImage(
                                    image,
                                    rect.sx,
                                    rect.sy,
                                    rect.sw,
                                    rect.sh,
                                    0,
                                    0,
                                    SHARE_CARD_WIDTH,
                                    SHARE_CARD_HEIGHT
                                )
                                const dataUrl = String(
                                    canvas.toDataURL('image/jpeg', SHARE_CARD_QUALITY) || ''
                                )
                                const base64 = dataUrl.replace(/^data:image\/[^;]+;base64,/, '')
                                if (!base64 || base64 === dataUrl) {
                                    finish(sourceUrl)
                                    return
                                }
                                const slot = claimShareSlot(sourceUrl)
                                const filePath = shareSlotFilePath(slot)
                                if (!filePath) {
                                    slotOwners[slot] = null
                                    finish(sourceUrl)
                                    return
                                }
                                uni.getFileSystemManager().writeFile({
                                    filePath,
                                    data: base64,
                                    encoding: 'base64',
                                    success: () => {
                                        croppedShareCache.set(sourceUrl, filePath)
                                        finish(filePath)
                                    },
                                    fail: () => {
                                        if (slotOwners[slot] === sourceUrl) slotOwners[slot] = null
                                        finish(sourceUrl)
                                    }
                                })
                            } catch {
                                finish(sourceUrl)
                            }
                        }
                        image.onload = drawAndExport
                        image.onerror = () => {
                            // 代码包图片经 getImageInfo 拿到的路径偶尔不可读，再试一次原始地址
                            if (sourceUrl.startsWith('/static/') && info.path !== sourceUrl) {
                                image.onload = drawAndExport
                                image.onerror = () => finish(sourceUrl)
                                image.src = sourceUrl
                                return
                            }
                            finish(sourceUrl)
                        }
                        image.src = info.path || sourceUrl
                    } catch {
                        finish(sourceUrl)
                    }
                }
            })
        } catch {
            finish(sourceUrl)
        }
    })
}

/** 对外入口：同一 URL 只跑一次；2400ms 超时先回退，后台任务仍会写入缓存 */
function resolveCenteredShareImage(sourceUrl: string): Promise<string> {
    const cached = getCachedCenteredShareImage(sourceUrl)
    if (cached) return Promise.resolve(cached)

    let inflight = croppedShareInflight.get(sourceUrl)
    if (!inflight) {
        inflight = cropShareImageToCenter(sourceUrl)
            .catch(() => sourceUrl)
            .finally(() => {
                croppedShareInflight.delete(sourceUrl)
            })
        croppedShareInflight.set(sourceUrl, inflight)
    }
    const task: Promise<string> = inflight

    return new Promise<string>((resolve) => {
        let settled = false
        const timer = setTimeout(() => {
            if (settled) return
            settled = true
            resolve(sourceUrl)
        }, SHARE_CROP_TIMEOUT)
        task.then((value) => {
            if (settled) return
            settled = true
            clearTimeout(timer)
            resolve(value || sourceUrl)
        }).catch(() => {
            if (settled) return
            settled = true
            clearTimeout(timer)
            resolve(sourceUrl)
        })
    })
}
// #endif

export function buildShare(options: ShareOptions): SharePayload {
    const { title, imageUrl, preFramed } = resolveShareMeta(options, 'appMessage')
    const payload: SharePayload = { title, path: buildSharePath(options.path, options.query) }
    // imageUrl 传 undefined 时微信会用页面截图，比传空串更稳
    if (!imageUrl) return payload
    // 后台成品图已按 5:4 渲染完成，直接同步返回，不挂 promise、不再做离屏裁剪
    if (preFramed) {
        payload.imageUrl = imageUrl
        return payload
    }
    // #ifdef MP-WEIXIN
    // 已缓存就直接给裁剪结果，共享卡片不需要等待异步
    const cachedImage = getCachedCenteredShareImage(imageUrl)
    if (cachedImage) {
        payload.imageUrl = cachedImage
        return payload
    }
    // 先用原图兜底，裁剪完成后再通过 promise 回填精确 5:4 封面
    payload.imageUrl = imageUrl
    payload.promise = resolveCenteredShareImage(imageUrl).then((centeredUrl) => ({
        title,
        path: payload.path,
        imageUrl: centeredUrl || imageUrl
    }))
    // #endif
    // #ifndef MP-WEIXIN
    payload.imageUrl = imageUrl
    // #endif
    return payload
}

export function buildTimelineShare(options: TimelineShareOptions): TimelineSharePayload {
    const { title, imageUrl } = resolveShareMeta(options, 'timeline')
    // 朋友圈分享只有 query，没有 path：绝不能把 path 字段带出去
    const payload: TimelineSharePayload = { title }
    const query = composeShareQuery(options.path, options.query)
    if (query) payload.query = query
    if (imageUrl) payload.imageUrl = imageUrl
    return payload
}

/**
 * 打开右上角菜单的转发入口。
 *
 * `timeline: false` 用于受 StaffGuard 保护的页面：朋友圈单页模式下无法跳登录 /
 * 其它页面，导出这类入口只会让接收方看到空白，所以只保留「发送给朋友」。
 */
export function enableShareMenu(options?: { timeline?: boolean }): void {
    // #ifdef MP-WEIXIN
    if (options?.timeline === false) {
        uni.showShareMenu({
            withShareTicket: true,
            menus: ['shareAppMessage'],
            fail: () => undefined
        })
        uni.hideShareMenu({ hideShareItems: ['shareTimeline'], fail: () => undefined })
        return
    }
    uni.showShareMenu({
        withShareTicket: true,
        menus: ['shareAppMessage', 'shareTimeline'],
        fail: () => undefined
    })
    // #endif
}

/**
 * 是否处于朋友圈单页模式（scene=1154）。
 *
 * 单页模式下没有页面栈、不能跳转、隐私弹窗会直接盖住内容，冷启动阶段要跳过弹窗。
 */
export function isSinglePageMode(scene?: number): boolean {
    if (Number(scene) === 1154) return true
    // #ifdef MP-WEIXIN
    try {
        if (Number((uni as any).getLaunchOptionsSync?.()?.scene) === 1154) return true
    } catch {
        return false
    }
    // #endif
    return false
}
