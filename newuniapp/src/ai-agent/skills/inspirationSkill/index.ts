import {
    aiRequest,
    createWeddingSkill,
    errResult,
    okResult
} from '../../_shared/runtime'

const CASE_TYPES: Record<string, number> = { image: 1, video: 2, activity: 4 }
const ORDER_BY = ['create_time', 'hot']

function stripHtml(input: any): string {
    return String(input ?? '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;/gi, ' ')
        .replace(/\s+/g, ' ')
        .trim()
}

function truncate(text: string, max: number): string {
    return text.length > max ? `${text.slice(0, max - 1)}…` : text
}

function toStringList(value: any): string[] {
    if (Array.isArray(value)) {
        return value.map((item) => String(item).trim()).filter(Boolean)
    }
    if (typeof value === 'string' && value.trim()) {
        return value
            .split(/[,，、;；\s]+/)
            .map((item) => item.trim())
            .filter(Boolean)
    }
    return []
}

function pickList(data: any): any[] {
    if (Array.isArray(data)) return data
    if (!data || typeof data !== 'object') return []
    for (const key of ['lists', 'list', 'dataLists', 'data', 'items', 'rows']) {
        const value = (data as any)[key]
        if (Array.isArray(value)) return value
    }
    return []
}

function pickTotal(data: any, fallback: number): number {
    if (!data || typeof data !== 'object') return fallback
    const raw = Number((data as any).count ?? (data as any).total ?? (data as any).total_count)
    return Number.isFinite(raw) && raw >= 0 ? raw : fallback
}

function clampLimit(value: any, fallback = 6): number {
    const num = Number(value || fallback) || fallback
    return Math.min(8, Math.max(1, Math.floor(num)))
}

const { registerAPI } = createWeddingSkill('packages/pkg-ai-skills/inspirationSkill', [])

/* ------------------------------------------------------------------ */
/* 1. searchWeddingCases                                               */
/* ------------------------------------------------------------------ */

registerAPI('searchWeddingCases', async (args) => {
    const keyword = String(args?.keyword || '').trim()
    const tag = String(args?.tag || '').trim()
    const rawType = String(args?.dynamicType || 'all').trim()
    const dynamicType = CASE_TYPES[rawType] || undefined
    const rawOrder = String(args?.orderBy || '').trim()
    const orderBy = ORDER_BY.includes(rawOrder) ? rawOrder : 'create_time'
    const limit = clampLimit(args?.limit, 6)

    const listRes = await aiRequest<any>({
        url: '/dynamic/lists',
        method: 'GET',
        authMode: 'optional',
        data: {
            page: 1,
            page_size: limit,
            dynamic_type: dynamicType,
            order_by: orderBy,
            tag: tag || undefined,
            keyword: keyword || undefined
        }
    })

    if (!listRes.ok) {
        return errResult({
            fact: `婚礼案例检索失败：${listRes.message}`,
            nextAction: '稍后重试，或打开案例列表页面浏览。',
            forbidRepeat: true
        })
    }

    const rows = pickList(listRes.data)
    const items = rows.slice(0, 6).map((row: any) => {
        const caseId = Number(row?.id || 0)
        const rawSummary = stripHtml(row?.summary || row?.content || row?.description)
        const title =
            String(row?.title || '').trim() ||
            truncate(rawSummary, 30) ||
            `婚礼案例 ${caseId}`
        return {
            caseId,
            caseTitle: title,
            summary: truncate(rawSummary, 120),
            tags: toStringList(row?.tags).slice(0, 5),
            likeCount: Number(row?.like_count || 0) || 0,
            authorName: String(
                row?.user?.nickname || row?.user_nickname || row?.author_name || '格林社'
            ).trim(),
            casePath: `packages/pkg-catalog/pages/feed-detail/feed-detail?id=${caseId}`
        }
    })

    const total = pickTotal(listRes.data, items.length)

    if (!items.length) {
        return okResult({
            fact: '没有检索到匹配的婚礼案例。',
            nextAction: '可以换一个关键词或风格标签，或打开案例列表浏览全部。',
            structuredContent: { items: [], total: 0 }
        })
    }

    return okResult({
        fact: `找到 ${total} 条婚礼案例，先展示最相关的 ${items.length} 条。`,
        nextAction: '可以挑 2-3 条最贴合用户风格的案例，说明亮点，再给详情蓝链。',
        structuredContent: { items, total }
    })
})

/* ------------------------------------------------------------------ */
/* 2. searchWeddingGuides                                              */
/* ------------------------------------------------------------------ */

registerAPI('searchWeddingGuides', async (args) => {
    const keyword = String(args?.keyword || '').trim()
    const limit = clampLimit(args?.limit, 6)

    const [listRes, cateRes] = await Promise.all([
        aiRequest<any>({
            url: '/article/lists',
            method: 'GET',
            authMode: 'none',
            data: { page_no: 1, page_size: limit, keyword: keyword || undefined }
        }),
        aiRequest<any>({
            url: '/article/cate',
            method: 'GET',
            authMode: 'none'
        })
    ])

    if (!listRes.ok) {
        return errResult({
            fact: `备婚攻略检索失败：${listRes.message}`,
            nextAction: '稍后重试，或打开文章列表页面浏览。',
            forbidRepeat: true
        })
    }

    const cateMap: Record<string, string> = {}
    if (cateRes.ok) {
        for (const cate of pickList(cateRes.data)) {
            const cateId = String(cate?.id ?? '')
            const cateName = String(cate?.name || '').trim()
            if (cateId && cateName) cateMap[cateId] = cateName
        }
    }

    const rows = pickList(listRes.data)
    const items = rows.slice(0, 6).map((row: any) => {
        const articleId = Number(row?.id || 0)
        const summary = truncate(
            stripHtml(row?.desc || row?.abstract || row?.summary),
            120
        )
        const cateName = String(
            row?.cate_name ||
                row?.cateName ||
                cateMap[String(row?.cid ?? '')] ||
                ''
        ).trim()
        return {
            articleId,
            articleTitle: String(row?.title || '').trim() || `备婚攻略 ${articleId}`,
            summary,
            cateName,
            clickCount: Number(row?.click ?? row?.click_count ?? 0) || 0,
            articlePath: `packages/pkg-catalog/pages/article-detail/article-detail?id=${articleId}`
        }
    })

    const total = pickTotal(listRes.data, items.length)

    if (!items.length) {
        return okResult({
            fact: '没有检索到匹配的备婚攻略。',
            nextAction: '可以换一个关键词，或打开文章列表浏览全部。',
            structuredContent: { items: [], total: 0 }
        })
    }

    return okResult({
        fact: `找到 ${total} 篇备婚攻略，先展示最相关的 ${items.length} 篇。`,
        nextAction: '可以按备婚阶段或主题挑 2-3 篇介绍，再给文章详情蓝链。',
        structuredContent: { items, total }
    })
})
