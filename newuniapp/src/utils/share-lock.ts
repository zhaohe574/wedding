/**
 * 分享单人独占锁定。
 *
 * 场景：用户从「某位服务人员」的分享卡片 / 扫码进入详情页时，本会话只应在这位
 * 人员相关的页面里活动 —— 不能顺着底部 tab、装修链接或返回键溜进别人的主页、
 * 列表和预约页。锁定只存在于当前会话（模块级响应式状态），不落 storage：
 * 冷启动重新判断入口即可，残留的锁比丢锁更危险。
 *
 * 白名单口径：下单履约链路（订单、排期、支付、售后、改期、客服等）不区分人员，
 * 一律放行；人员详情 / 预约 / 候补申请按 staffId 校验，只放行锁定的人；
 * 关联角色选人（pick_role=butler/director）是正常业务动作，放行。
 */

import { computed, readonly, ref } from 'vue'

const _lockedStaffId = ref<number>(0)

/** 当前会话锁定的服务人员 ID（0 = 未锁定），只读 */
export const lockedStaffId = readonly(_lockedStaffId)

/** 是否处于分享独占锁定态 */
export const isShareLocked = computed(() => _lockedStaffId.value > 0)

/** 人员详情页主路径 */
export const STAFF_DETAIL_PATH = '/packages/pkg-catalog/pages/staff-detail/staff-detail'

/** 人员详情页的新旧路径（旧包 / 后台历史数据仍可能给出） */
const STAFF_DETAIL_PATHS = new Set([
    STAFF_DETAIL_PATH,
    '/pages/staff_detail/staff_detail', // route-ignore 旧包历史兼容路径
    '/packages/pages/staff_detail/staff_detail' // route-ignore 旧包历史兼容路径
])

/** 微信分享类场景值（含朋友圈单页、长按识别等） */
const SHARE_SCENES = new Set([1007, 1008, 1036, 1044, 1096, 1154, 1155])

/** 扫码类场景值 */
const SCAN_SCENES = new Set([1011, 1012, 1013, 1047, 1048, 1049])

/** 允许在锁定态下打开人员详情 / 预约 / 候补选人的人员角色 */
const ALLOWED_PICK_ROLES = new Set(['butler', 'director'])

/** 锁定态下无条件放行的静态页（履约链路，与具体人员无关） */
const ALLOWED_STATIC_PATHS = new Set([
    '/packages/pkg-catalog/pages/work-detail/work-detail',
    '/packages/pkg-order/pages/waitlist/waitlist',
    '/packages/pkg-order/pages/detail/detail',
    '/packages/pkg-order/pages/payment-result/payment-result',
    '/packages/pkg-order/pages/review/publish',
    '/packages/pkg-user/pages/funding/funding',
    '/pages/customer-service/customer-service',
    '/packages/pkg-service/pages/concierge/concierge',
    '/packages/pkg-service/pages/questionnaire/detail',
    '/pages/login/login',
    '/pages/agreement/agreement',
    '/pages/oa_subscribe/oa_subscribe',
    '/pages/webview/webview'
])

/** 预约页主路径（分享进入时同样要激活单人锁） */
const BOOKING_PATH = '/packages/pkg-catalog/pages/booking/booking'

/** 锁定态下放行的路径前缀（售后 / 改期整条链路，备婚空间整包与人员无关） */
const ALLOWED_PATH_PREFIXES = [
    '/packages/pkg-service/pages/aftersale/',
    '/packages/pkg-service/pages/change/',
    '/packages/pkg-wedding/'
]

/** 去空白、截断 query/hash、保证以单个 / 开头；空串原样返回 */
function normalizePath(raw?: string): string {
    const trimmed = String(raw || '').trim()
    if (!trimmed) return ''
    const cut = trimmed.search(/[?#]/)
    const path = cut >= 0 ? trimmed.slice(0, cut) : trimmed
    if (!path) return ''
    return `/${path.replace(/^\/+/, '')}`
}

/** 解析 query；key/value 安全 decode（失败保留原值） */
function parseQuery(rawUrl?: string): Record<string, string> {
    const result: Record<string, string> = {}
    const raw = String(rawUrl || '')
    const qIdx = raw.indexOf('?')
    if (qIdx < 0) return result
    const hashIdx = raw.indexOf('#', qIdx)
    const qs = hashIdx >= 0 ? raw.slice(qIdx + 1, hashIdx) : raw.slice(qIdx + 1)
    for (const part of qs.split('&')) {
        if (!part) continue
        const eqIdx = part.indexOf('=')
        const rawKey = eqIdx >= 0 ? part.slice(0, eqIdx) : part
        const rawVal = eqIdx >= 0 ? part.slice(eqIdx + 1) : ''
        const decode = (value: string): string => {
            try {
                return decodeURIComponent(value)
            } catch {
                return value
            }
        }
        const key = decode(rawKey)
        if (key) result[key] = decode(rawVal)
    }
    return result
}

/** 安全 decode；失败保留原值 */
function safeDecode(value: string): string {
    try {
        return decodeURIComponent(value)
    } catch {
        return value
    }
}

/**
 * 解析微信无限小程序码 `wxa/getwxacodeunlimit` 传入的 scene。
 *
 * 兼容 `id=12&s=1`、`sid=12`、纯数字 `12` 三种写法：纯数字视为人员 ID 并自动
 * 补上分享标记 `s=1`；无法解析时返回空对象。
 */
export function parseMiniappScene(rawScene?: unknown): Record<string, string> {
    const raw = String(rawScene ?? '').trim()
    if (!raw) return {}

    let decoded = safeDecode(raw)
    // 部分链路会把整串 scene 再编码一层，残留 %3D / %26 时安全再解一次
    if (/%3D|%26/i.test(decoded)) {
        decoded = safeDecode(decoded)
    }
    decoded = decoded.trim()
    if (!decoded) return {}

    if (/^\d+$/.test(decoded)) {
        return { id: decoded, s: '1' }
    }

    const result: Record<string, string> = {}
    for (const part of decoded.split('&')) {
        if (!part) continue
        const eqIdx = part.indexOf('=')
        const rawKey = eqIdx >= 0 ? part.slice(0, eqIdx) : part
        const rawVal = eqIdx >= 0 ? part.slice(eqIdx + 1) : ''
        const key = safeDecode(rawKey).trim()
        if (key) result[key] = safeDecode(rawVal).trim()
    }
    return result
}

/** 从 query（含扫码 scene）提取人员 ID；非正整数返回 0 */
export function extractStaffIdFromQuery(query?: Record<string, any>): number {
    const toStaffId = (value: unknown): number => {
        const id = Number(value || 0)
        return Number.isFinite(id) && id > 0 ? Math.floor(id) : 0
    }

    const direct = toStaffId(query?.id || query?.staff_id || query?.staffId)
    if (direct > 0) return direct

    if (query?.scene) {
        const sceneMap = parseMiniappScene(query.scene)
        return toStaffId(sceneMap.id || sceneMap.sid || sceneMap.staff_id || sceneMap.staffId)
    }
    return 0
}

/** query 是否带分享标记（兼容扫码 scene 内的 s/share 标记） */
function hasShareFlag(query?: Record<string, any>): boolean {
    if (
        String(query?.share || '') === '1' ||
        String(query?.from || '').toLowerCase() === 'share'
    ) {
        return true
    }
    if (query?.scene) {
        const sceneMap = parseMiniappScene(query.scene)
        if (sceneMap.s === '1' || sceneMap.share === '1') return true
    }
    return false
}

/** 场景值是否属于分享 / 扫码进入 */
function isShareOrScanScene(scene?: number): boolean {
    const value = Number(scene)
    return SHARE_SCENES.has(value) || SCAN_SCENES.has(value)
}

/** 读取小程序启动 / 进入参数；非微信端或异常返回 null */
function readMpEnterOptions(): { path?: string; query?: Record<string, any>; scene?: number } | null {
    // #ifdef MP-WEIXIN
    try {
        return (
            (uni as any).getEnterOptionsSync?.() ||
            (uni as any).getLaunchOptionsSync?.() ||
            null
        )
    } catch {
        return null
    }
    // #endif
    // #ifndef MP-WEIXIN
    return null
    // #endif
}

/** 激活锁定 */
export function activateShareLock(staffId: number): void {
    const id = Number(staffId || 0)
    if (Number.isFinite(id) && id > 0) _lockedStaffId.value = Math.floor(id)
}

/** 清除锁定 */
export function clearShareLock(): void {
    _lockedStaffId.value = 0
}

/** 锁定态下的唯一合法详情页地址；未锁定回首页 */
export function getLockedStaffDetailUrl(): string {
    return _lockedStaffId.value > 0
        ? `${STAFF_DETAIL_PATH}?id=${_lockedStaffId.value}&share=1`
        : '/pages/index/index'
}

/**
 * 根据启动 / 页面显示入口同步锁定态。
 *
 * 必须允许 options 缺省时直接返回：onShow 在部分平台上不带参数，
 * 若把「没有参数」当成「普通入口」处理，锁会在一次切后台后就被误清。
 */
export function syncShareLockFromLaunch(options?: {
    path?: string
    query?: Record<string, any>
    scene?: number
}): void {
    if (!options) return

    const path = normalizePath(options.path)
    const query = options.query || {}
    const scene = Number(options.scene || 0)

    if (STAFF_DETAIL_PATHS.has(path)) {
        const id = extractStaffIdFromQuery(query)
        if (id > 0 && (hasShareFlag(query) || isShareOrScanScene(scene))) {
            activateShareLock(id)
        }
        return
    }

    if (path === BOOKING_PATH) {
        const id = extractStaffIdFromQuery(query)
        if (id > 0 && (hasShareFlag(query) || isShareOrScanScene(scene))) {
            activateShareLock(id)
        }
        return
    }

    if (path) {
        const qs = Object.keys(query)
            .filter((k) => query[k] !== undefined && query[k] !== null && String(query[k]) !== '')
            .map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(String(query[k]))}`)
            .join('&')
        const fullUrl = qs ? `${path}?${qs}` : path
        if (!isUrlAllowedInShareLock(fullUrl)) clearShareLock()
    }
}

/**
 * 判断当前是否从「分享 / 扫码」直接进入人员详情（而不是站内正常跳转）。
 * 仅在没有页面栈（冷启根页）时读小程序进入参数，避免把后续页面切换误判成入口。
 */
export function detectStaffShareOrExternalEntry(options: Record<string, any> = {}): boolean {
    if (hasShareFlag(options)) return true

    let isRoot = false
    try {
        isRoot = getCurrentPages().length <= 1
    } catch {
        isRoot = false
    }
    if (!isRoot) return false

    const enter = readMpEnterOptions()
    if (
        enter &&
        isShareOrScanScene(enter.scene) &&
        (!enter.path || STAFF_DETAIL_PATHS.has(normalizePath(enter.path)))
    ) {
        return true
    }
    return false
}

/** 锁定态下该 URL 是否允许跳转 */
export function isUrlAllowedInShareLock(rawUrl?: string): boolean {
    if (_lockedStaffId.value <= 0) return true

    const path = normalizePath(rawUrl)
    const query = parseQuery(rawUrl)
    if (!path) return false

    if (STAFF_DETAIL_PATHS.has(path)) {
        // 允许关联角色选人对比，禁止查看其他普通人员
        return (
            extractStaffIdFromQuery(query) === _lockedStaffId.value ||
            ALLOWED_PICK_ROLES.has(String(query.pick_role || ''))
        )
    }

    if (path === BOOKING_PATH) {
        return extractStaffIdFromQuery(query) === _lockedStaffId.value
    }

    if (path === '/packages/pkg-order/pages/waitlist/apply') {
        return (
            Number(query.staff_id || query.staffId || query.hostId || query.id || 0) ===
            _lockedStaffId.value
        )
    }

    if (ALLOWED_STATIC_PATHS.has(path)) return true
    if (ALLOWED_PATH_PREFIXES.some((p) => path.startsWith(p))) return true

    return false
}

let interceptorInstalled = false

/** 安装全局跳转拦截器（幂等） */
export function installShareLockInterceptor(): void {
    if (interceptorInstalled) return
    interceptorInstalled = true

    const methods = ['switchTab', 'reLaunch', 'navigateTo', 'redirectTo'] as const
    for (const method of methods) {
        uni.addInterceptor(method, {
            invoke(args: any) {
                if (_lockedStaffId.value > 0 && !isUrlAllowedInShareLock(args?.url)) {
                    return false
                }
                return undefined
            }
        })
    }
}

/** 回到锁定人员的详情页；未锁定时回首页 */
export function safeReturnToLockedStaff(): void {
    if (_lockedStaffId.value <= 0) {
        uni.switchTab({ url: '/pages/index/index' })
        return
    }
    try {
        const pages = getCurrentPages()
        const top = pages[pages.length - 1] as any
        const topId = extractStaffIdFromQuery(top?.options)
        if (
            top?.route === 'packages/pkg-catalog/pages/staff-detail/staff-detail' &&
            (!topId || topId === _lockedStaffId.value)
        ) {
            return
        }
    } catch {
        /* 读不到页面栈时按需要跳转处理 */
    }
    uni.reLaunch({ url: getLockedStaffDetailUrl() })
}

/** 锁定态下隐藏微信原生「返回首页」按钮，避免绕过锁 */
export function hideNativeHomeButtonIfLocked(): void {
    if (_lockedStaffId.value <= 0) return
    // #ifdef MP-WEIXIN
    try {
        ;(uni as any).hideHomeButton?.({ fail: () => undefined })
    } catch {
        /* 非支持环境静默忽略 */
    }
    // #endif
}
