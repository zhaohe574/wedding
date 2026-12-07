/**
 * 微信小微页面接力总线（agent handoff）
 * ---------------------------------------------------------------
 * 微信 AI 开发模式下，SKILL 的原子接口通过 handoff 把结构化参数交还给页面。
 * 该模块只做「接收 / 暂存 / 消费」三件事，且必须跨端安全：
 *   · 小程序端由 App.vue 在 onLaunch 注册 wx.onAgentHandoff；
 *   · H5 / 其它平台不注册、不访问 wx，只返回空结果。
 *
 * 页面接力是「一次性」的：消费即删除，避免同一份 AI 参数被二次进入的页面误用。
 */

interface AgentHandoffEntry {
    pageId: string
    path: string
    query: string
    payload: Record<string, any>
    receivedAt: number
}

/** pageId → 最近一次 handoff（微信会带上当前页面标识） */
const byPageId = new Map<string, AgentHandoffEntry>()
/** 归一化 path → 最近一次 handoff（无 pageId 时的兜底） */
const byPath = new Map<string, AgentHandoffEntry>()
/** 最近一次收到 handoff 的时间戳，用于判定「本次冷启是否来自 AI」 */
let lastHandoffAt = 0
/** 幂等标记：确保 wx.onAgentHandoff 只绑定一次 */
let installed = false

/** 去 query / hash，统一以单个 `/` 开头 */
function normalizePath(raw: unknown): string {
    let path = String(raw || '')
        .split('?')[0]
        .split('#')[0]
        .trim()
        .replace(/\\/g, '/')
    if (!path) return ''
    path = path.replace(/^\/+/, '/')
    return path.startsWith('/') ? path : `/${path}`
}

/**
 * 注册 handoff 回调。可重复调用，内部只绑定一次。
 * 仅小程序端执行真正的 wx 检查与注册。
 */
export function setupAgentHandoff(): void {
    if (installed) return
    installed = true

    // #ifdef MP-WEIXIN
    const gWx = (globalThis as any).wx
    if (typeof gWx?.onAgentHandoff === 'function') {
        gWx.onAgentHandoff((params: any) => {
            const path = normalizePath(params?.path)
            const pageId =
                params?.pageId !== undefined && params?.pageId !== null
                    ? String(params.pageId)
                    : ''
            const entry: AgentHandoffEntry = {
                pageId,
                path,
                query: String(params?.query || ''),
                payload:
                    params?.payload && typeof params.payload === 'object'
                        ? (params.payload as Record<string, any>)
                        : {},
                receivedAt: Date.now()
            }
            if (entry.pageId) byPageId.set(entry.pageId, entry)
            if (entry.path) byPath.set(entry.path, entry)
            lastHandoffAt = Date.now()
        })
    }
    // #endif
}

/**
 * 消费一次 handoff。
 *
 * 优先用「当前栈顶页面的 pageId」精确命中；否则按期望路径（15s 内）兜底。
 * 命中后同步清理两个索引，保证只能被消费一次。
 */
export function consumeAgentHandoff<T = Record<string, any>>(
    expectedPath?: string
): { path: string; query: string; payload: T } | null {
    // 1. pageId 精确命中
    try {
        const pages = typeof getCurrentPages === 'function' ? getCurrentPages() : []
        const top = pages.length ? (pages[pages.length - 1] as any) : null
        const pageId =
            top && typeof top.getPageId === 'function' ? String(top.getPageId() || '') : ''
        const hit = pageId ? byPageId.get(pageId) : undefined
        if (hit) {
            byPageId.delete(pageId)
            if (hit.path) byPath.delete(hit.path)
            return { path: hit.path, query: hit.query, payload: hit.payload as T }
        }
    } catch {
        /* 取页面栈失败时走路径兜底 */
    }

    // 2. 期望路径兜底（限时 15s）
    if (expectedPath) {
        const path = normalizePath(expectedPath)
        const hit = path ? byPath.get(path) : undefined
        if (hit && Date.now() - hit.receivedAt <= 15000) {
            byPath.delete(path)
            if (hit.pageId) byPageId.delete(hit.pageId)
            return { path: hit.path, query: hit.query, payload: hit.payload as T }
        }
    }

    return null
}

/**
 * 判断本次冷启是否由微信 AI 入口触发：
 *   · scene 1435 / 1436（微信 AI 场景值）；
 *   · 入口 query 带 from=ai；
 *   · 5s 内刚收到过 handoff（AI 跳转后紧接的启动）。
 */
export function isAiAgentLaunch(options?: {
    scene?: number
    query?: Record<string, any>
}): boolean {
    const scene = Number(options?.scene)
    if (scene === 1435 || scene === 1436) return true
    if (String(options?.query?.from || '').toLowerCase() === 'ai') return true
    return Date.now() - lastHandoffAt <= 5000
}
