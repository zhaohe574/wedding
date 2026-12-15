import {
    type DecorateLink,
    normalizeDecorateLink
} from './decorate-links'

export {
    type DecorateActionDef,
    type DecorateActionName,
    DECORATE_ACTION_DEFS,
    DECORATE_LEGACY_PATH_MAP,
    DECORATE_LINK_GROUPS,
    DECORATE_LINK_PAGES,
    type DecorateLink,
    type DecorateLinkGroupDef,
    type DecorateLinkPageDef,
    type DecorateLinkSummary,
    type DecorateLinkType,
    type DecorateParamDef,
    type DecorateParamKind,
    type DecorateParamOption,
    findDecorateLinkPage,
    formatDecorateLinkSummary,
    isDecorateLinkConfigured,
    isWechatContactLink,
    normalizeDecorateLink
} from './decorate-links'

// 移动端页面装修 —— 三端唯一事实源。
//
// 为什么要有这个文件：
//   后台装修编辑器、服务端归一化、小程序渲染原来各写各的字段名，
//   结果是「后台能配、前端不认」（home-popup-ad 配了但小程序没实现、
//   开屏广告只有 6 个字段、splash 页根本不存在）。
//
// 约定：
//   1. 页面结构（哪几页、每页允许哪些组件、顺序）只在这里定义；
//   2. 组件字段（默认值、取值范围、归一化）只在这里定义；
//   3. 后台编辑器按本文件的页面/组件清单渲染，不维护第二份列表；
//   4. 服务端 `app/common/service/SplashAdDecorateService.php`、
//      `app/common/service/HomeDecorateService.php` 与
//      `IndexLogic::HOME_WIDGET_ORDER` 必须与本文件保持同步（PHP 无法直接 import TS，
//      改动时两边一起改，`npm run decorate:check` 会比对字段与组件名）。

/* ------------------------------------------------------------------ *
 * 1. 页面结构
 * ------------------------------------------------------------------ */

export type DecoratePageKey = 'home' | 'user' | 'service' | 'splash' | 'login'

/** V11 第四期：后台装修五态预览身份（仅预览模拟，不入库、不影响配置保存） */
export type DecoratePreviewIdentity = 'guest' | 'solo' | 'dual' | 'wedding_day' | 'staff'

export const DECORATE_PREVIEW_IDENTITIES: Array<{
    value: DecoratePreviewIdentity
    label: string
    hint: string
}> = [
    { value: 'guest', label: '游客/未预约', hint: '展示品牌首屏与未预约引导' },
    { value: 'solo', label: '单人备婚', hint: '展示系统锁定婚礼入口与邀请另一半' },
    { value: 'dual', label: '双人备婚', hint: '展示双人头像、婚期与待办' },
    { value: 'wedding_day', label: '婚礼当天', hint: '自动跳过开屏与弹窗，直达今日安排' },
    { value: 'staff', label: '服务/管理', hint: '展示服务人员工作台快捷入口' }
]

export interface DecoratePageDef {
    /** 与 `la_decorate_page.id` 一致 */
    id: number
    /** 与 `la_decorate_page.type` 一致 */
    type: number
    key: DecoratePageKey
    /** 后台左侧菜单名 */
    name: string
    /** 允许的组件（数组顺序 = 默认渲染顺序） */
    widgets: string[]
    /** 是否支持 page-meta（标题 / 背景色 / 背景图） */
    hasMeta: boolean
    /**
     * 接入状态：
     *   live    —— 小程序已按本页配置渲染，保存即生效；
     *   pending —— 小程序尚未接入该页，后台可以配但**不会产生任何展示效果**。
     * 后台编辑器必须对 pending 页给出显式提示，避免运营以为「配了就上线了」。
     */
    status: 'live' | 'pending'
    /**
     * 该装修页对应的小程序页面路由（仅 status='live' 的页面有值）。
     * 后台预览是自绘同构版，**不打开**这个路由；它存在的意义是：
     *   1. 声明「这份配置最终落在哪个页面」，避免装修页与小程序页对不上；
     *   2. `npm run decorate:check` 会校验它确实注册在 newuniapp/src/pages.json 里。
     */
    previewRoute?: string
}

/**
 * 移动端四个装修页。
 * ⚠ 组件的 `name` 必须与小程序 `shared/contracts/widgets.ts` 的 KNOWN_WIDGETS 对得上，
 *   否则小程序会把该组件当未知类型跳过（并上报 skipped）。
 */
export const DECORATE_PAGES: DecoratePageDef[] = [
    {
        id: 1,
        type: 1,
        key: 'home',
        name: '首页装修',
        // home-feature-carousel 已下线：小程序从未渲染过它，留在白名单里只会让运营白配
        widgets: [
            'banner',
            'home-brand',
            'home-media-showcase',
            'home-service-categories',
            'home-recommend',
            'home-lucky-days',
            'home-flow',
            'home-popup-ad'
        ],
        hasMeta: true,
        status: 'live',
        previewRoute: '/pages/index/index'
    },
    {
        id: 2,
        type: 2,
        key: 'user',
        name: '个人中心',
        // 顶部用户信息区由 /v2/me 固定驱动，不再作为装修组件暴露；KNOWN_WIDGETS 仍保留 user-info 兼容历史存量 JSON
        widgets: ['wedding-countdown', 'quick-entry'],
        hasMeta: false,
        status: 'live',
        previewRoute: '/pages/user/user'
    },
    {
        id: 3,
        type: 3,
        key: 'service',
        name: '客服设置',
        widgets: ['customer-service'],
        hasMeta: false,
        status: 'live',
        previewRoute: '/pages/customer-service/customer-service'
    },
    {
        id: 6,
        type: 6,
        key: 'splash',
        name: '开屏广告页',
        widgets: ['splash-ad'],
        hasMeta: false,
        status: 'live',
        previewRoute: '/pages/splash/splash'
    },
    {
        id: 7,
        type: 7,
        key: 'login',
        name: '登录页',
        widgets: ['login-hero'],
        hasMeta: false,
        status: 'live',
        previewRoute: '/pages/login/login'
    }
]

export const DECORATE_PAGE_IDS = DECORATE_PAGES.map((p) => p.id)

/**
 * 首页组件在后台的显示名 —— 与真机页面上的区块叫法一致。
 *
 * ⚠ 这是**唯一 TS 源**：admin 各 widget 的 `options.ts` 读它，PHP 镜像在
 * `HomeDecorateService::WIDGET_TITLES`。名字存在 `la_decorate_page.data` 的
 * `widget.title` 里，老数据的旧名由服务端归一化 + 后台 `applyPageRules()` 强制覆盖。
 * 不要再把「首页轮播图 / 团队信息 / 服务分类」写回任何一处。
 */
export const HOME_WIDGET_TITLES: Record<string, string> = {
    banner: '首屏主图',
    'home-brand': '数据条',
    'home-media-showcase': '图文视频橱窗',
    'home-service-categories': '四宫格入口',
    'home-recommend': '本期推荐',
    'home-lucky-days': '近期吉日',
    'home-flow': '服务承诺',
    'home-popup-ad': '首页弹窗广告'
}

export function findDecoratePage(id: number | string): DecoratePageDef | null {
    const num = Number(id)
    return DECORATE_PAGES.find((p) => p.id === num) || null
}

/** 某页允许的组件名；未知页返回空数组 */
export function widgetsOfPage(id: number | string): string[] {
    return findDecoratePage(id)?.widgets || []
}

/** 该组件是否属于这一页（后台过滤、服务端裁剪都用它） */
export function isWidgetAllowed(pageId: number | string, widgetName: string): boolean {
    return widgetsOfPage(pageId).includes(widgetName)
}

/* ------------------------------------------------------------------ *
 * 2. 通用工具
 * ------------------------------------------------------------------ */

export type Int01 = 0 | 1

function toInt(value: unknown, fallback = 0): number {
    // null / undefined / '' 经 Number() 都会变成 0，必须先挡掉，
    // 否则 clampInt 会把「未配置」错误地夹到区间下限，而不是回落默认值
    if (value === null || value === undefined || value === '') return fallback
    const n = Number(value)
    return Number.isFinite(n) ? Math.round(n) : fallback
}

export function toInt01(value: unknown, fallback: Int01 = 0): Int01 {
    return toInt(value, fallback) === 1 ? 1 : 0
}

export function clampInt(value: unknown, min: number, max: number, fallback: number): number {
    const n = toInt(value, fallback)
    return Math.max(min, Math.min(max, n))
}

function toText(value: unknown): string {
    return typeof value === 'string' ? value.trim() : ''
}

/** 链接对象归一化：统一委托 decorate-links.ts */
export function normalizeLink(raw: unknown): DecorateLink {
    return normalizeDecorateLink(raw)
}

/* ------------------------------------------------------------------ *
 * 3. 开屏广告（splash-ad）
 * ------------------------------------------------------------------ */

/**
 * 主按钮可点击时机（字段名沿用历史 skip_mode）：
 *   countdown —— 按钮一直显示但不可点，`skip_delay` 秒后才可点击（默认）
 *   always    —— 一进页面就可点击
 *   never     —— 一直不可点击，只能等自动进入；若关闭自动进入，前端兜底立即可点
 */
export type SplashSkipMode = 'countdown' | 'always' | 'never'

/**
 * 展示频次：
 *   every_time     每次冷启动都展示
 *   session        每个会话一次（小程序进程内只展示一次）
 *   daily          每天一次（自然日，Asia/Shanghai）
 *   once           只展示一次（卸载重装或清缓存后重置）
 *   interval_days  间隔 N 天展示一次
 */
export type SplashFrequency = 'every_time' | 'session' | 'daily' | 'once' | 'interval_days'

export const SPLASH_SKIP_MODES: Array<{ value: SplashSkipMode; label: string }> = [
    { value: 'countdown', label: '倒计时后可点击' },
    { value: 'always', label: '立即可点击' },
    { value: 'never', label: '不可点击（只自动进入）' }
]

export const SPLASH_FREQUENCIES: Array<{ value: SplashFrequency; label: string }> = [
    { value: 'every_time', label: '每次启动' },
    { value: 'session', label: '每会话一次' },
    { value: 'daily', label: '每天一次' },
    { value: 'once', label: '仅一次' },
    { value: 'interval_days', label: '间隔天数' }
]

export interface SplashAdContent {
    /** 总开关；关闭时小程序直接进首页 */
    enabled: Int01
    /** 主素材（竖版全屏图，建议 750×1624） */
    image: string
    /** 品牌标识（可选，居中偏上，透明 PNG） */
    logo_image: string
    /** 是否自动进入（0 = 只能手动点按钮/跳过） */
    auto_enter_enabled: Int01
    /** 展示时长（秒），到点自动进入 */
    auto_seconds: number
    /** 跳过方式 */
    skip_mode: SplashSkipMode
    /** countdown 模式下，第几秒出现跳过按钮（0 = 一开始就出现） */
    skip_delay: number
    /** 主按钮文案 */
    button_text: string
    /** 展示频次 */
    frequency: SplashFrequency
    /** 每日最多展示次数，0 = 不限制（frequency 之外的二次限流） */
    max_daily_count: number
    /** interval_days 模式下的间隔天数 */
    interval_days: number
    /** 生效开始时间 'YYYY-MM-DD HH:mm:ss'，空 = 立即生效 */
    start_time: string
    /** 生效结束时间，空 = 长期有效 */
    end_time: string
    /** 主按钮/主图点击跳转（留空表示只关闭开屏进入首页） */
    link: DecorateLink
}

export const SPLASH_DEFAULTS: SplashAdContent = {
    enabled: 0,
    image: '',
    logo_image: '',
    auto_enter_enabled: 1,
    auto_seconds: 3,
    skip_mode: 'countdown',
    skip_delay: 0,
    button_text: '点击进入',
    frequency: 'session',
    max_daily_count: 0,
    interval_days: 7,
    start_time: '',
    end_time: '',
    link: { path: '' }
}

const SKIP_MODE_SET = new Set(SPLASH_SKIP_MODES.map((m) => m.value))
const FREQUENCY_SET = new Set(SPLASH_FREQUENCIES.map((m) => m.value))

/**
 * 开屏广告内容归一化。永不抛异常。
 * 后台保存、服务端下发、小程序读取都走这一个函数，保证三端看到同一份数据。
 */
export function normalizeSplashContent(raw: unknown): SplashAdContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>

    const skipMode = toText(source.skip_mode) as SplashSkipMode
    const frequency = toText(source.frequency) as SplashFrequency

    return {
        enabled: toInt01(source.enabled, 0),
        image: toText(source.image),
        logo_image: toText(source.logo_image || source.logoImage || source.logo),
        auto_enter_enabled: toInt01(source.auto_enter_enabled ?? source.auto_enter, 1),
        auto_seconds: clampInt(source.auto_seconds, 1, 10, SPLASH_DEFAULTS.auto_seconds),
        skip_mode: SKIP_MODE_SET.has(skipMode) ? skipMode : SPLASH_DEFAULTS.skip_mode,
        // 跳过早于 0 秒或晚于展示时长都没有意义，统一夹在 [0, auto_seconds]
        skip_delay: clampInt(source.skip_delay, 0, 10, SPLASH_DEFAULTS.skip_delay),
        button_text: toText(source.button_text) || SPLASH_DEFAULTS.button_text,
        frequency: FREQUENCY_SET.has(frequency) ? frequency : SPLASH_DEFAULTS.frequency,
        max_daily_count: clampInt(source.max_daily_count, 0, 99, SPLASH_DEFAULTS.max_daily_count),
        interval_days: clampInt(source.interval_days, 1, 365, SPLASH_DEFAULTS.interval_days),
        start_time: toText(source.start_time),
        end_time: toText(source.end_time),
        link: normalizeLink(source.link)
    }
}

/** 归一化后 `skip_delay` 不超过展示时长 */
export function effectiveSkipDelay(content: SplashAdContent): number {
    return Math.min(content.skip_delay, content.auto_seconds)
}

/** 后台配置是否「有内容可展示」：开关打开 + 有主图 */
export function isSplashConfigured(content: SplashAdContent): boolean {
    return content.enabled === 1 && !!content.image
}

/* ------------------------------------------------------------------ *
 * 4. 展示频次判定（后台预览 / 小程序共用同一套规则）
 * ------------------------------------------------------------------ */

export interface SplashRuntimeState {
    /** 上次展示时间戳（ms） */
    lastShownAt: number
    /** 累计展示次数 */
    totalCount: number
    /** 上次展示的自然日 'YYYY-MM-DD' */
    lastShownDate: string
    /** 该自然日内已展示次数 */
    todayCount: number
    /** 本次进程内是否已展示过 */
    sessionShown: boolean
}

export const SPLASH_STATE_EMPTY: SplashRuntimeState = {
    lastShownAt: 0,
    totalCount: 0,
    lastShownDate: '',
    todayCount: 0,
    sessionShown: false
}

export type SplashSkipReason =
    | 'disabled'
    | 'no-image'
    | 'not-started'
    | 'ended'
    | 'session-shown'
    | 'daily-shown'
    | 'once-shown'
    | 'interval-not-reached'
    | 'daily-limit'

export interface SplashDecision {
    show: boolean
    reason?: SplashSkipReason
}

/** 'YYYY-MM-DD'（按设备本地时区，与后台 start_time/end_time 的解释一致） */
export function dateKey(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/** 'YYYY-MM-DD HH:mm:ss' / 'YYYY-MM-DD' → 时间戳；解析失败返回 null */
export function parseDateTime(value: string): number | null {
    const text = (value || '').trim()
    if (!text) return null
    // iOS 不认 '2026-01-01 08:00:00'，必须换成 '/' 分隔
    const normalized = text.includes('T') ? text : text.replace(/-/g, '/')
    const ts = new Date(normalized).getTime()
    return Number.isFinite(ts) ? ts : null
}

/**
 * 判定这次启动是否应该展示开屏广告。
 * 纯函数：不读存储、不发请求，方便后台预览和小程序复用同一套规则。
 */
export function shouldShowSplash(
    content: SplashAdContent,
    state: SplashRuntimeState = SPLASH_STATE_EMPTY,
    now: Date = new Date()
): SplashDecision {
    if (!isSplashConfigured(content)) {
        return { show: false, reason: content.enabled === 1 ? 'no-image' : 'disabled' }
    }

    const nowTs = now.getTime()

    const startTs = parseDateTime(content.start_time)
    if (startTs !== null && nowTs < startTs) return { show: false, reason: 'not-started' }

    const endTs = parseDateTime(content.end_time)
    if (endTs !== null && nowTs > endTs) return { show: false, reason: 'ended' }

    // 频次：先判主规则
    switch (content.frequency) {
        case 'session':
            if (state.sessionShown) return { show: false, reason: 'session-shown' }
            break
        case 'daily':
            if (state.lastShownDate && state.lastShownDate === dateKey(now)) {
                return { show: false, reason: 'daily-shown' }
            }
            break
        case 'once':
            if (state.totalCount > 0) return { show: false, reason: 'once-shown' }
            break
        case 'interval_days': {
            const days = Math.max(1, content.interval_days)
            const elapsed = nowTs - state.lastShownAt
            if (state.lastShownAt > 0 && elapsed < days * 86400000) {
                return { show: false, reason: 'interval-not-reached' }
            }
            break
        }
        case 'every_time':
        default:
            break
    }

    // 频次：再判每日上限（0 = 不限）
    if (content.max_daily_count > 0) {
        const today = dateKey(now)
        const used = state.lastShownDate === today ? state.todayCount : 0
        if (used >= content.max_daily_count) return { show: false, reason: 'daily-limit' }
    }

    return { show: true }
}

/** 判定结果的可读文案（后台预览、日志用） */
export const SPLASH_SKIP_REASON_TEXT: Record<SplashSkipReason, string> = {
    disabled: '总开关未开启',
    'no-image': '未上传开屏素材',
    'not-started': '未到生效开始时间',
    ended: '已过生效结束时间',
    'session-shown': '本次会话已展示过',
    'daily-shown': '今天已展示过',
    'once-shown': '已经展示过一次',
    'interval-not-reached': '未达到间隔天数',
    'daily-limit': '已达今日展示上限'
}

/** 记录一次展示后的新状态（小程序写入本地存储前调用） */
export function markSplashShown(
    state: SplashRuntimeState,
    now: Date = new Date()
): SplashRuntimeState {
    const today = dateKey(now)
    return {
        lastShownAt: now.getTime(),
        totalCount: state.totalCount + 1,
        lastShownDate: today,
        todayCount: state.lastShownDate === today ? state.todayCount + 1 : 1,
        sessionShown: true
    }
}

/* ------------------------------------------------------------------ *
 * 5. 首页弹窗广告（home-popup-ad）
 * ------------------------------------------------------------------ */

/**
 * 与开屏广告的区别：
 *   开屏 = 冷启动第一屏；弹窗 = 进首页之后才弹，用户已经在浏览了。
 * 所以弹窗多了「展示时机（立即 / 延迟）」和「总次数上限」，少了「跳过方式」。
 */
export type HomePopupFrequency =
    | 'daily'
    | 'session'
    | 'every_home_entry'
    | 'once'
    | 'interval_days'
    | 'custom_limit'

export type HomePopupType = 'image' | 'text' | 'image_text'

export interface HomePopupAdContent {
    enabled: Int01
    type: HomePopupType
    title: string
    content: string
    image: string
    background_color: string
    button_text: string
    link: DecorateLink
    frequency: HomePopupFrequency
    show_timing: 'page_ready' | 'delay'
    delay_seconds: number
    interval_days: number
    max_total_count: number
    max_daily_count: number
    start_time: string
    end_time: string
    /** 点关闭是否算一次曝光（影响频次计数口径） */
    close_counts_as_shown: Int01
    show_close: Int01
}

export const HOME_POPUP_DEFAULTS: HomePopupAdContent = {
    enabled: 0,
    type: 'image_text',
    title: '',
    content: '',
    image: '',
    background_color: '#FFFDF8',
    button_text: '查看详情',
    link: { path: '' },
    frequency: 'daily',
    show_timing: 'page_ready',
    delay_seconds: 0,
    interval_days: 7,
    max_total_count: 0,
    max_daily_count: 1,
    start_time: '',
    end_time: '',
    close_counts_as_shown: 1,
    show_close: 1
}

const POPUP_TYPES = new Set<HomePopupType>(['image', 'text', 'image_text'])
const POPUP_FREQUENCIES = new Set<HomePopupFrequency>([
    'daily',
    'session',
    'every_home_entry',
    'once',
    'interval_days',
    'custom_limit'
])

export function normalizeHomePopupContent(raw: unknown): HomePopupAdContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const type = toText(source.type) as HomePopupType
    const frequency = toText(source.frequency) as HomePopupFrequency

    return {
        enabled: toInt01(source.enabled, 0),
        type: POPUP_TYPES.has(type) ? type : HOME_POPUP_DEFAULTS.type,
        title: toText(source.title),
        content: toText(source.content),
        image: toText(source.image),
        background_color: toText(source.background_color) || HOME_POPUP_DEFAULTS.background_color,
        button_text: toText(source.button_text) || HOME_POPUP_DEFAULTS.button_text,
        link: normalizeLink(source.link),
        frequency: POPUP_FREQUENCIES.has(frequency)
            ? frequency
            : HOME_POPUP_DEFAULTS.frequency,
        show_timing: source.show_timing === 'delay' ? 'delay' : 'page_ready',
        delay_seconds: clampInt(source.delay_seconds, 0, 30, 0),
        interval_days: clampInt(source.interval_days, 1, 365, 7),
        max_total_count: clampInt(source.max_total_count, 0, 999, 0),
        max_daily_count: clampInt(source.max_daily_count, 0, 99, 1),
        start_time: toText(source.start_time),
        end_time: toText(source.end_time),
        close_counts_as_shown: toInt01(source.close_counts_as_shown, 1),
        show_close: toInt01(source.show_close, 1)
    }
}

/** 弹窗是否有可展示的内容 */
export function isPopupConfigured(content: HomePopupAdContent): boolean {
    if (content.enabled !== 1) return false
    if (content.type === 'image') return !!content.image
    if (content.type === 'text') return !!content.title || !!content.content
    return !!content.image || !!content.title || !!content.content
}

/**
 * 弹窗展示判定。
 * @param state 与开屏共用同一套运行时状态结构（不同业务用不同 storage key 隔离）
 */
export function shouldShowHomePopup(
    content: HomePopupAdContent,
    state: SplashRuntimeState = SPLASH_STATE_EMPTY,
    now: Date = new Date()
): SplashDecision {
    if (!isPopupConfigured(content)) {
        return { show: false, reason: content.enabled === 1 ? 'no-image' : 'disabled' }
    }

    const nowTs = now.getTime()
    const startTs = parseDateTime(content.start_time)
    if (startTs !== null && nowTs < startTs) return { show: false, reason: 'not-started' }
    const endTs = parseDateTime(content.end_time)
    if (endTs !== null && nowTs > endTs) return { show: false, reason: 'ended' }

    const today = dateKey(now)

    switch (content.frequency) {
        case 'session':
            if (state.sessionShown) return { show: false, reason: 'session-shown' }
            break
        case 'daily':
            if (state.lastShownDate === today) return { show: false, reason: 'daily-shown' }
            break
        case 'once':
            if (state.totalCount > 0) return { show: false, reason: 'once-shown' }
            break
        case 'interval_days': {
            const days = Math.max(1, content.interval_days)
            if (state.lastShownAt > 0 && nowTs - state.lastShownAt < days * 86400000) {
                return { show: false, reason: 'interval-not-reached' }
            }
            break
        }
        case 'custom_limit':
        case 'every_home_entry':
        default:
            break
    }

    if (content.max_total_count > 0 && state.totalCount >= content.max_total_count) {
        return { show: false, reason: 'once-shown' }
    }

    if (content.max_daily_count > 0) {
        const used = state.lastShownDate === today ? state.todayCount : 0
        if (used >= content.max_daily_count) return { show: false, reason: 'daily-limit' }
    }

    return { show: true }
}

/* ------------------------------------------------------------------ *
 * 5.1 首页数据条（home-brand）
 * ------------------------------------------------------------------ */

export interface HomeBrandStat {
    value: string
    label: string
}

/** 数据条卡片材质：磨砂浮层（叠压首屏）/ 暖白卡片 */
export type HomeBrandStyle = 'glass' | 'card'

export const HOME_BRAND_STYLES: Array<{
    value: HomeBrandStyle
    label: string
}> = [
    { value: 'glass', label: '磨砂浮层' },
    { value: 'card', label: '暖白卡片' }
]

export interface HomeBrandContent {
    enabled: Int01
    style: HomeBrandStyle
    stats: HomeBrandStat[]
}

/** 数据条固定 3 格：真机是三等分的一行，多出来的没有位置放 */
export const HOME_BRAND_MAX_STATS = 3

/**
 * 默认值刻意留空，不预写「1000+ / 98% / 30+」——
 * 装修未配置时真机整块不显示，比在新站首页编三个假数字更诚实。
 * 后台表单的 placeholder 仍会给示例，运营照着填即可。
 */
export const HOME_BRAND_DEFAULTS: HomeBrandContent = {
    enabled: 1,
    style: 'glass',
    stats: [
        { value: '', label: '' },
        { value: '', label: '' },
        { value: '', label: '' }
    ]
}

export function normalizeHomeBrandContent(raw: unknown): HomeBrandContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const list = Array.isArray(source.stats) ? source.stats : []
    const stats: HomeBrandStat[] = []
    for (let i = 0; i < HOME_BRAND_MAX_STATS; i += 1) {
        const item = list[i]
        const row = (item && typeof item === 'object' ? item : {}) as Record<string, any>
        stats.push({
            value: toText(row.value),
            label: toText(row.label)
        })
    }
    return {
        enabled: toInt01(source.enabled, 1),
        // 旧数据没有 style 时回落磨砂，只有明确 card 才切成暖白卡片
        style: source.style === 'card' ? 'card' : 'glass',
        stats
    }
}

/* ------------------------------------------------------------------ *
 * 5.2 首页图文视频橱窗（home-media-showcase）
 * ------------------------------------------------------------------ */

/**
 * 橱窗整体高度（rpx，750 设计宽基准）。
 * 默认 374 = （750 - 左右各 42rpx 边距）按 16:9 算出的高度，改默认值前先对一遍设计稿。
 */
export const HOME_MEDIA_SHOWCASE_HEIGHT_MIN = 240
export const HOME_MEDIA_SHOWCASE_HEIGHT_MAX = 640
export const HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT = 374

/** 视频自动轮播间隔（秒） */
export const HOME_MEDIA_SHOWCASE_INTERVAL_MIN = 2
export const HOME_MEDIA_SHOWCASE_INTERVAL_MAX = 15
export const HOME_MEDIA_SHOWCASE_INTERVAL_DEFAULT = 5

/** 横向轮播条目上限：超过 10 条首页会过长，服务端保存时截断 */
export const HOME_MEDIA_SHOWCASE_MAX_ITEMS = 10

export type HomeMediaShowcaseItemType = 'image' | 'video'

export const HOME_MEDIA_SHOWCASE_TYPES: ReadonlyArray<{
    value: HomeMediaShowcaseItemType
    label: string
}> = [
    { value: 'image', label: '图片' },
    { value: 'video', label: '视频' }
]

export interface HomeMediaShowcaseItem {
    /** '0' = 这一条不显示（配置保留，随时可开回来） */
    is_show: '0' | '1'
    type: HomeMediaShowcaseItemType
    /** 图片素材；video 类型时作为封面兜底 */
    image: string
    video_url: string
    /** 视频封面；留空时前端回落到 image */
    poster: string
    /** 时长角标文案，如 00:32 */
    duration: string
    link: DecorateLink
}

export interface HomeMediaShowcaseContent {
    enabled: Int01
    /** 橱窗高度，rpx（750 宽基准），区间 [HOME_MEDIA_SHOWCASE_HEIGHT_MIN, HOME_MEDIA_SHOWCASE_HEIGHT_MAX] */
    height: number
    autoplay: Int01
    /** 自动轮播间隔（秒），区间 [HOME_MEDIA_SHOWCASE_INTERVAL_MIN, HOME_MEDIA_SHOWCASE_INTERVAL_MAX] */
    interval: number
    data: HomeMediaShowcaseItem[]
}

/**
 * 默认值刻意留空 data：运营没配素材时真机整块不显示，
 * 不在首页凭空造一张图或一段视频。
 */
export const HOME_MEDIA_SHOWCASE_DEFAULTS: HomeMediaShowcaseContent = {
    enabled: 1,
    height: HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT,
    autoplay: 1,
    interval: HOME_MEDIA_SHOWCASE_INTERVAL_DEFAULT,
    data: []
}

export function normalizeHomeMediaShowcaseItem(raw: any): HomeMediaShowcaseItem {
    return {
        is_show: String(raw?.is_show ?? '1') === '0' ? '0' : '1',
        type: raw?.type === 'video' ? 'video' : 'image',
        image: toText(raw?.image),
        video_url: toText(raw?.video_url),
        poster: toText(raw?.poster),
        duration: toText(raw?.duration).slice(0, 16),
        link: normalizeLink(raw?.link)
    }
}

export function normalizeHomeMediaShowcaseContent(raw: any): HomeMediaShowcaseContent {
    return {
        enabled: toInt01(raw?.enabled, HOME_MEDIA_SHOWCASE_DEFAULTS.enabled),
        height: clampInt(
            raw?.height,
            HOME_MEDIA_SHOWCASE_HEIGHT_MIN,
            HOME_MEDIA_SHOWCASE_HEIGHT_MAX,
            HOME_MEDIA_SHOWCASE_HEIGHT_DEFAULT
        ),
        autoplay: toInt01(raw?.autoplay, HOME_MEDIA_SHOWCASE_DEFAULTS.autoplay),
        interval: clampInt(
            raw?.interval,
            HOME_MEDIA_SHOWCASE_INTERVAL_MIN,
            HOME_MEDIA_SHOWCASE_INTERVAL_MAX,
            HOME_MEDIA_SHOWCASE_INTERVAL_DEFAULT
        ),
        // 不合并默认值：运营删空就是删空
        data: Array.isArray(raw?.data)
            ? raw.data.slice(0, HOME_MEDIA_SHOWCASE_MAX_ITEMS).map(normalizeHomeMediaShowcaseItem)
            : []
    }
}

/** 这一条是否真的能展示：类型对应的素材必须非空 */
export function isHomeMediaShowcaseItemValid(item: HomeMediaShowcaseItem): boolean {
    return (
        item.is_show === '1' &&
        (item.type === 'video' ? Boolean(item.video_url.trim()) : Boolean(item.image.trim()))
    )
}

/* ------------------------------------------------------------------ *
 * 5.3 首页四宫格入口（home-service-categories）
 * ------------------------------------------------------------------ */

/** 入口版式：大图（占两行）/ 小图（标准格）/ 通栏（占两列） */
export type HomeServiceCategorySize = 'large' | 'small' | 'wide'
/** 卡片文字的纵向位置 */
export type HomeServiceCategoryTextPosition = 'top' | 'middle' | 'bottom'
/** 卡片文字的水平对齐 */
export type HomeServiceCategoryTextAlign = 'left' | 'center' | 'right'

export const HOME_SERVICE_CATEGORY_SIZES: Array<{
    value: HomeServiceCategorySize
    label: string
}> = [
    { value: 'large', label: '大图' },
    { value: 'small', label: '小图' },
    { value: 'wide', label: '通栏' }
]

export const HOME_SERVICE_CATEGORY_TEXT_POSITIONS: Array<{
    value: HomeServiceCategoryTextPosition
    label: string
}> = [
    { value: 'top', label: '上' },
    { value: 'middle', label: '中' },
    { value: 'bottom', label: '下' }
]

export const HOME_SERVICE_CATEGORY_TEXT_ALIGNS: Array<{
    value: HomeServiceCategoryTextAlign
    label: string
}> = [
    { value: 'left', label: '左' },
    { value: 'center', label: '中' },
    { value: 'right', label: '右' }
]

export interface HomeServiceCategoryItem {
    /** '0' = 这个入口不显示（配置保留，随时可开回来） */
    is_show: '0' | '1'
    title: string
    subtitle: string
    image: string
    size: HomeServiceCategorySize
    text_position: HomeServiceCategoryTextPosition
    text_align: HomeServiceCategoryTextAlign
    /** 单卡自定义高度（rpx，750 设计宽基准）；0 = 跟随版式默认 */
    height: number
    link: DecorateLink
}

/** 四宫格整体布局：Bento 错落（1 大 + 2 小 + 1 通栏）/ 均分双列 */
export type HomeServiceCategoriesLayout = 'bento' | 'grid'

export const HOME_SERVICE_CATEGORIES_LAYOUTS: Array<{
    value: HomeServiceCategoriesLayout
    label: string
}> = [
    { value: 'bento', label: 'Bento 错落' },
    { value: 'grid', label: '均分双列' }
]

/**
 * 四宫格单个入口自定义高度（rpx，750 设计宽基准）。
 * 0 = 跟随版式默认（小图/通栏 168rpx，Bento 大图跨两行默认 354rpx）；
 * 正数区间 [HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MIN, HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MAX]。
 */
export const HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MIN = 100
export const HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MAX = 600
export const HOME_SERVICE_CATEGORY_DEFAULT_HEIGHT = 168
export const HOME_SERVICE_CATEGORY_LARGE_DEFAULT_HEIGHT = 354

export function normalizeHomeServiceCategoryItemHeight(raw: unknown): number {
    if (raw === null || raw === undefined || raw === '') return 0
    const n = Number(raw)
    if (!Number.isFinite(n) || n <= 0) return 0
    return Math.min(
        HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MAX,
        Math.max(HOME_SERVICE_CATEGORY_ITEM_HEIGHT_MIN, Math.round(n))
    )
}

export interface HomeServiceCategoriesContent {
    enabled: Int01
    layout: HomeServiceCategoriesLayout
    data: HomeServiceCategoryItem[]
}

/**
 * 默认四条与小程序 `QUICK_FALLBACK` 完全一致（同文案、同路由），
 * 保证「装修没配过」和「装修配了默认值」看到的是同一屏。
 * 版式沿用老版本经典非对称四格：1 大图 + 2 小图 + 1 通栏。
 */
export const HOME_SERVICE_CATEGORIES_DEFAULTS: HomeServiceCategoriesContent = {
    enabled: 1,
    layout: 'bento',
    data: [
        {
            is_show: '1',
            title: '查档期',
            subtitle: 'SCHEDULE QUERY',
            image: '',
            size: 'large',
            text_position: 'bottom',
            text_align: 'left',
            height: 0,
            link: { path: '/pages/query/query', type: 'shop', name: '查档期', canTab: true }
        },
        {
            is_show: '1',
            title: '选主持',
            subtitle: 'WEDDING HOST',
            image: '',
            size: 'small',
            text_position: 'bottom',
            text_align: 'left',
            height: 0,
            link: {
                path: '/packages/pkg-catalog/pages/staff-list/staff-list',
                type: 'shop',
                name: '服务人员列表'
            }
        },
        {
            is_show: '1',
            title: '真实案例',
            subtitle: 'REAL CASES',
            image: '',
            size: 'small',
            text_position: 'bottom',
            text_align: 'left',
            height: 0,
            link: {
                path: '/packages/pkg-catalog/pages/case-list/case-list',
                type: 'shop',
                name: '真实案例'
            }
        },
        {
            is_show: '1',
            title: '在线咨询',
            subtitle: 'CONCIERGE SERVICE',
            image: '',
            size: 'wide',
            text_position: 'bottom',
            text_align: 'left',
            height: 0,
            link: {
                path: '/pages/customer-service/customer-service',
                type: 'shop',
                name: '客服管家'
            }
        }
    ]
}

export function normalizeHomeServiceCategoryItem(raw: unknown): HomeServiceCategoryItem {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const size = source.size
    const textPosition = source.text_position
    const textAlign = source.text_align
    return {
        is_show: String(source.is_show ?? '1') === '0' ? '0' : '1',
        title: toText(source.title),
        subtitle: toText(source.subtitle),
        image: toText(source.image),
        // 老数据没有这三个字段（或配了非法值）时回落默认版式，不让渲染端猜
        size: size === 'large' || size === 'wide' ? size : 'small',
        text_position: textPosition === 'top' || textPosition === 'middle' ? textPosition : 'bottom',
        text_align: textAlign === 'center' || textAlign === 'right' ? textAlign : 'left',
        height: normalizeHomeServiceCategoryItemHeight(source.height),
        link: normalizeLink(source.link)
    }
}

export function normalizeHomeServiceCategoriesContent(
    raw: unknown
): HomeServiceCategoriesContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const list = Array.isArray(source.data) ? source.data : []
    return {
        enabled: toInt01(source.enabled, 1),
        // 旧数据没有 layout 时回落 Bento，只有明确 grid 才切成均分双列
        layout: source.layout === 'grid' ? 'grid' : 'bento',
        // 不合并默认值：运营删空就是删空，真机不该凭空冒出四条
        data: list.map((item) => normalizeHomeServiceCategoryItem(item))
    }
}

/* ------------------------------------------------------------------ *
 * 5.4 首页「本期推荐」与「近期吉日」（仅后台显隐开关）
 * ------------------------------------------------------------------ */

export interface HomeRecommendContent {
    enabled: Int01
}

export const HOME_RECOMMEND_DEFAULTS: HomeRecommendContent = {
    enabled: 1
}

export function normalizeHomeRecommendContent(raw: unknown): HomeRecommendContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    return {
        enabled: toInt01(source.enabled, 1)
    }
}

export interface HomeLuckyDaysContent {
    enabled: Int01
}

export const HOME_LUCKY_DAYS_DEFAULTS: HomeLuckyDaysContent = {
    enabled: 1
}

export function normalizeHomeLuckyDaysContent(raw: unknown): HomeLuckyDaysContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    return {
        enabled: toInt01(source.enabled, 1)
    }
}

/* ------------------------------------------------------------------ *
 * 6. 首页首屏「图片上浮文字」（banner.content.data[0]）
 * ------------------------------------------------------------------ */

/**
 * 首屏主图高度（rpx，750 设计宽基准）。
 * ⚠ 字段名刻意叫 `hero_height` 而不是 `height`：老数据里已废弃的旧版轮播图
 * 留有 `banner.content.height` 脏字段，撞名会让老页面高度异常收缩。
 */
export const HOME_HERO_HEIGHT_MIN = 600
export const HOME_HERO_HEIGHT_MAX = 1400
export const HOME_HERO_HEIGHT_DEFAULT = 1054

/** 首屏主标题字号（rpx，750 设计宽基准），默认 52 与设计稿 --fs-52 一致 */
export const HOME_HERO_TITLE_FONT_SIZE_MIN = 32
export const HOME_HERO_TITLE_FONT_SIZE_MAX = 80
export const HOME_HERO_TITLE_FONT_SIZE_DEFAULT = 52

/** 首屏主按钮尺寸档位：等比缩放高度、内边距、字号、箭头图标与间距 */
export type HomeHeroPrimarySize = 'sm' | 'md' | 'lg'
export const HOME_HERO_PRIMARY_SIZE_DEFAULT: HomeHeroPrimarySize = 'md'
export const HOME_HERO_PRIMARY_SIZES: ReadonlyArray<{
    value: HomeHeroPrimarySize
    label: string
}> = [
    { value: 'sm', label: '小' },
    { value: 'md', label: '标准' },
    { value: 'lg', label: '大' }
]

export interface HomeHeroPrimarySizeSpec {
    /** 按钮高度（rpx） */
    height: number
    /** 左侧内边距（rpx） */
    paddingLeft: number
    /** 右侧内边距（rpx，图标侧略窄保持视觉重心居中） */
    paddingRight: number
    /** 文案字号（rpx） */
    fontSize: number
    /** 右侧箭头图标尺寸（rpx） */
    iconSize: number
    /** 文案与箭头间距（rpx） */
    gap: number
}

export const HOME_HERO_PRIMARY_SIZE_SPECS: Record<HomeHeroPrimarySize, HomeHeroPrimarySizeSpec> = {
    sm: { height: 72, paddingLeft: 34, paddingRight: 24, fontSize: 26, iconSize: 24, gap: 10 },
    md: { height: 88, paddingLeft: 46, paddingRight: 34, fontSize: 28, iconSize: 28, gap: 12 },
    lg: { height: 104, paddingLeft: 56, paddingRight: 42, fontSize: 32, iconSize: 32, gap: 14 }
}

export function normalizeHomeHeroTitleFontSize(value: unknown): number {
    return clampInt(
        value,
        HOME_HERO_TITLE_FONT_SIZE_MIN,
        HOME_HERO_TITLE_FONT_SIZE_MAX,
        HOME_HERO_TITLE_FONT_SIZE_DEFAULT
    )
}

export function normalizeHomeHeroPrimarySize(value: unknown): HomeHeroPrimarySize {
    return value === 'sm' || value === 'lg' ? value : HOME_HERO_PRIMARY_SIZE_DEFAULT
}

export function resolveHomeHeroPrimarySpec(size: unknown): HomeHeroPrimarySizeSpec {
    return HOME_HERO_PRIMARY_SIZE_SPECS[normalizeHomeHeroPrimarySize(size)]
}

/** 首屏主按钮宽度模式：auto 按文案自适应 / full 铺满横屏 */
export type HomeHeroPrimaryWidth = 'auto' | 'full'
export const HOME_HERO_PRIMARY_WIDTH_DEFAULT: HomeHeroPrimaryWidth = 'auto'
export const HOME_HERO_PRIMARY_WIDTHS: ReadonlyArray<{
    value: HomeHeroPrimaryWidth
    label: string
}> = [
    { value: 'auto', label: '自适应' },
    { value: 'full', label: '铺满横屏' }
]

export function normalizeHomeHeroPrimaryWidth(value: unknown): HomeHeroPrimaryWidth {
    return value === 'full' ? 'full' : HOME_HERO_PRIMARY_WIDTH_DEFAULT
}

/**
 * 首屏主图的数据项。
 *
 * 首屏只有一张图，`data` 长度恒为 1（服务端保存时截断），
 * 不再保留 `is_show / bg / bg_color / name / slogan_top / link` 这些
 * 旧版轮播图时代、真机从未消费的字段。
 */
export interface HomeHeroItem {
    image: string
    slogan: string
    slogan_show: '0' | '1'
    slogan_color: string
    title: string
    title_show: '0' | '1'
    title_font_size: number
    subtitle: string
    subtitle_show: '0' | '1'
    primary_text: string
    primary_show: '0' | '1'
    primary_size: HomeHeroPrimarySize
    primary_width: HomeHeroPrimaryWidth
    primary_link: DecorateLink
    secondary_text: string
    secondary_show: '0' | '1'
    secondary_link: DecorateLink
    title_color: string
    subtitle_color: string
    /** 首屏背景色：仅无主图模式生效，留空跟随页面底色 */
    bg_color: string
    /** 主按钮底色，留空用默认色 */
    primary_bg_color: string
    /** 主按钮文字与右侧箭头颜色，留空用默认色 */
    primary_text_color: string
    /** 次按钮文字与下划线颜色，留空用默认色 */
    secondary_color: string
}

export interface HomeHeroContent {
    enabled: Int01
    /** 首屏主图高度，rpx（750 宽基准），区间 [HOME_HERO_HEIGHT_MIN, HOME_HERO_HEIGHT_MAX] */
    hero_height: number
    data: HomeHeroItem[]
}

export const HOME_HERO_DEFAULTS: HomeHeroContent = {
    enabled: 1,
    hero_height: HOME_HERO_HEIGHT_DEFAULT,
    data: [
        {
            image: '',
            slogan: '',
            slogan_show: '1',
            slogan_color: '',
            title: '',
            title_show: '1',
            title_font_size: HOME_HERO_TITLE_FONT_SIZE_DEFAULT,
            subtitle: '',
            subtitle_show: '1',
            primary_text: '',
            primary_show: '1',
            primary_size: HOME_HERO_PRIMARY_SIZE_DEFAULT,
            primary_width: HOME_HERO_PRIMARY_WIDTH_DEFAULT,
            primary_link: { path: '' },
            secondary_text: '',
            secondary_show: '1',
            secondary_link: { path: '' },
            title_color: '',
            subtitle_color: '',
            bg_color: '',
            primary_bg_color: '',
            primary_text_color: '',
            secondary_color: ''
        }
    ]
}

function heroShowFlag(value: unknown): '0' | '1' {
    return String(value ?? '1') === '0' ? '0' : '1'
}

function normalizeHomeHeroItem(raw: unknown): HomeHeroItem {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    return {
        image: toText(source.image),
        slogan: toText(source.slogan),
        slogan_show: heroShowFlag(source.slogan_show),
        slogan_color: toText(source.slogan_color),
        title: toText(source.title),
        title_show: heroShowFlag(source.title_show),
        title_font_size: normalizeHomeHeroTitleFontSize(source.title_font_size),
        subtitle: toText(source.subtitle),
        subtitle_show: heroShowFlag(source.subtitle_show),
        primary_text: toText(source.primary_text),
        primary_show: heroShowFlag(source.primary_show),
        primary_size: normalizeHomeHeroPrimarySize(source.primary_size),
        primary_width: normalizeHomeHeroPrimaryWidth(source.primary_width),
        primary_link: normalizeLink(source.primary_link),
        secondary_text: toText(source.secondary_text),
        secondary_show: heroShowFlag(source.secondary_show),
        secondary_link: normalizeLink(source.secondary_link),
        title_color: toText(source.title_color),
        subtitle_color: toText(source.subtitle_color),
        bg_color: toText(source.bg_color),
        primary_bg_color: toText(source.primary_bg_color),
        primary_text_color: toText(source.primary_text_color),
        secondary_color: toText(source.secondary_color)
    }
}

/**
 * 首屏主图归一化。
 *
 * `enabled === 0` 表示隐藏首屏主图（切换为无主图排版态，保留文案与按钮），
 * 不再表示整块隐藏；老数据里的 `data[0].is_show === '0'` 表示「运营关掉了这张图」，
 * 语义等价于「没配自定义首屏」→ 归一化成空 item，
 * `enabled === 1` 且 `data[0]` 留空时真机仍回落内置主图 + 默认文案。
 */
export function normalizeHomeHeroContent(raw: unknown): HomeHeroContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const list = Array.isArray(source.data) ? source.data : []
    const first = list[0]
    const item = first && typeof first === 'object' ? (first as Record<string, any>) : {}
    const disabled = String(item.is_show ?? '1') === '0'

    return {
        enabled: toInt01(source.enabled, 1),
        hero_height: clampInt(
            source.hero_height,
            HOME_HERO_HEIGHT_MIN,
            HOME_HERO_HEIGHT_MAX,
            HOME_HERO_HEIGHT_DEFAULT
        ),
        data: [normalizeHomeHeroItem(disabled ? {} : item)]
    }
}

/**
 * 真机 / 预览统一入口：始终返回归一化后的 item。
 * `enabled === 0` 只表示隐藏首屏主图，文案、按钮与配色仍要读取运营配置。
 */
export function resolveHomeHeroItem(raw: unknown): HomeHeroItem | null {
    return normalizeHomeHeroContent(raw).data[0] || null
}

/**
 * 首屏主图高度解析（rpx）：真机与后台整页预览共用此函数。
 * `enabled === 0`（隐藏首屏主图）或 banner 缺失时回落默认值（1054），老数据未配置时视觉 0 变化。
 */
export function resolveHomeHeroHeight(raw: unknown): number {
    const content = normalizeHomeHeroContent(raw)
    if (content.enabled !== 1) return HOME_HERO_HEIGHT_DEFAULT
    return content.hero_height
}

/** 首屏主图显隐：widget 缺失默认显示（兼容老数据），enabled === 0 时隐藏首屏主图但保留文案与按钮 */
export function isHomeHeroEnabled(raw: unknown): boolean {
    return normalizeHomeHeroContent(raw).enabled === 1
}

/**
 * 运营未配置时的兜底文案。
 *
 * 后台装修预览与小程序**引用同一份**，避免「预览写死一份、真机写死另一份」。
 * 字段与 banner.content.data[0] 一一对应；留空一律回落到这里。
 */
export interface HomeHeroFallback {
    /** 宣传语（eyebrow）。留空时小程序还会再尝试品牌 Slogan，两者都空则整行不渲染 */
    slogan: string
    /** 主标题，`\n` 分行 */
    title: string
    /** 副标题 / 服务范围 */
    subtitle: string
    /** 主按钮文案 */
    primary_text: string
    /** 次按钮文案；留空时页面拼「了解 + 品牌名」 */
    secondary_text: string
}

export const HOME_HERO_FALLBACK: HomeHeroFallback = {
    slogan: '',
    title: '把一生一次的仪式\n交给值得信赖的声音',
    subtitle: '西式 · 中式 · 商务主持 · 全程统筹',
    primary_text: '查询档期',
    secondary_text: ''
}

/** Hero 主标题硬上限：超过 4 行会把 CTA 顶出首屏 */
export const HERO_TITLE_MAX_LINES = 4

/**
 * 主标题分行：空值走兜底，按 `\n` 拆分，逐行 trim 去空，最多 4 行。
 * 后台预览与小程序共用，保证断行一致。
 */
export function splitHeroTitle(raw: unknown, fallback: string = HOME_HERO_FALLBACK.title): string[] {
    const text = typeof raw === 'string' && raw.trim() ? raw : fallback
    const lines = text
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter(Boolean)
        .slice(0, HERO_TITLE_MAX_LINES)
    return lines.length ? lines : fallback.split('\n')
}

/* ------------------------------------------------------------------ *
 * 7. 首页底部「服务承诺」（home-flow）
 * ------------------------------------------------------------------ */

export interface HomeFlowItem {
    /** 左侧时间标记，如 T-30 / T-01 / T-0 */
    tag: string
    title: string
    desc: string
    is_show: '0' | '1'
}

export interface HomeFlowContent {
    enabled: Int01
    title: string
    data: HomeFlowItem[]
}

/** 服务承诺默认值：与改造前小程序写死的三行逐字一致，升级后视觉不变 */
export const HOME_FLOW_DEFAULTS: HomeFlowContent = {
    enabled: 1,
    title: '一次交付，全程在场',
    data: [
        {
            tag: 'T-30',
            title: '流程梳理与台本共创',
            desc: '一对一访谈，把两个家庭的故事写成台上五分钟。',
            is_show: '1'
        },
        {
            tag: 'T-01',
            title: '全流程彩排',
            desc: '主持人到场走位，音乐、灯光、动线与伴郎伴娘逐一确认。',
            is_show: '1'
        },
        {
            tag: 'T-0',
            title: '提前两小时到场',
            desc: '全程在场控场，突发状况由主持人兜底，不让新人分心。',
            is_show: '1'
        }
    ]
}

/** 服务承诺步骤硬上限：超过 6 条首页会过长 */
export const HOME_FLOW_MAX_ITEMS = 6

function flowText(value: unknown, max: number): string {
    return typeof value === 'string' ? value.trim().slice(0, max) : ''
}

function cloneHomeFlowDefaults(): HomeFlowContent {
    return {
        enabled: HOME_FLOW_DEFAULTS.enabled,
        title: HOME_FLOW_DEFAULTS.title,
        data: HOME_FLOW_DEFAULTS.data.map((item) => ({ ...item }))
    }
}

/** 标题留空时回退默认标题，避免出现只有列表没有标题的区块 */
export function homeFlowTitle(raw: unknown): string {
    return flowText(raw, 24) || HOME_FLOW_DEFAULTS.title
}

/**
 * 归一化 home-flow.content。
 *
 * - widget 缺失（null / 非对象）→ 返回默认 3 条（克隆，不返回常量引用）；
 * - widget 存在但 data 为空 / 条目全被隐藏 → 返回空 data，由页面整块隐藏。
 */
export function normalizeHomeFlowContent(raw: unknown): HomeFlowContent {
    if (!raw || typeof raw !== 'object') return cloneHomeFlowDefaults()

    const source = raw as Record<string, any>
    const list = Array.isArray(source.data) ? source.data : []
    const data = list
        .filter((item: unknown) => !!item && typeof item === 'object')
        .slice(0, HOME_FLOW_MAX_ITEMS)
        .map((item: any) => ({
            tag: flowText(item.tag, 8),
            title: flowText(item.title, 32),
            desc: flowText(item.desc, 80),
            is_show: String(item.is_show ?? '1') === '0' ? ('0' as const) : ('1' as const)
        }))
        .filter((item) => !!item.title)

    return {
        enabled: Number(source.enabled) === 0 ? 0 : 1,
        title: homeFlowTitle(source.title),
        data
    }
}

/* ------------------------------------------------------------------ *
 * 8. 首页首屏上浮文字：显示开关 + 样式
 * ------------------------------------------------------------------ */

export interface HomeHeroStyle {
    /** 空串 = 用设计稿默认色，不写死具体色值 */
    bg_color: string
    slogan_color: string
    title_color: string
    subtitle_color: string
    primary_bg_color: string
    primary_text_color: string
    secondary_color: string
    title_font_size: number
    primary_size: HomeHeroPrimarySize
    primary_width: HomeHeroPrimaryWidth
}

export const HOME_HERO_STYLE_DEFAULTS: HomeHeroStyle = {
    bg_color: '',
    slogan_color: '',
    title_color: '',
    subtitle_color: '',
    primary_bg_color: '',
    primary_text_color: '',
    secondary_color: '',
    title_font_size: HOME_HERO_TITLE_FONT_SIZE_DEFAULT,
    primary_size: HOME_HERO_PRIMARY_SIZE_DEFAULT,
    primary_width: HOME_HERO_PRIMARY_WIDTH_DEFAULT
}

export interface HomeHeroText {
    slogan: string
    titleLines: string[]
    subtitle: string
    primaryText: string
    secondaryText: string
    showSlogan: boolean
    showTitle: boolean
    showSubtitle: boolean
    showPrimary: boolean
    showSecondary: boolean
    style: HomeHeroStyle
}

/** 只有明确配成 '0' 才隐藏；未配置一律显示，老数据升级后视觉不变 */
function heroFlag(value: unknown): boolean {
    return String(value ?? '1') !== '0'
}

function heroText(value: unknown): string {
    return typeof value === 'string' ? value.trim() : ''
}

/**
 * 首屏上浮文字的最终形态：显示开关 + 兜底文案 + 样式。
 *
 * 后台预览与小程序都调这一个函数 —— 谁也别再自己拼一份 `||` 回退链，
 * 否则「预览有、真机没有」会再次出现。
 */
export function resolveHomeHeroText(
    item: unknown,
    options: { brandName?: string; brandSlogan?: string } = {}
): HomeHeroText {
    const raw = (item && typeof item === 'object' ? item : {}) as Record<string, any>
    const brandName = heroText(options.brandName)
    const brandSlogan = heroText(options.brandSlogan)

    // 宣传语的回退链：装修 → 站点 Slogan → 不显示
    const slogan = heroText(raw.slogan) || brandSlogan
    const subtitle = heroText(raw.subtitle) || HOME_HERO_FALLBACK.subtitle
    const primaryText = heroText(raw.primary_text) || HOME_HERO_FALLBACK.primary_text
    const secondaryText =
        heroText(raw.secondary_text) ||
        (brandName ? `了解${brandName}` : HOME_HERO_FALLBACK.secondary_text)

    return {
        slogan,
        titleLines: splitHeroTitle(raw.title),
        subtitle,
        primaryText,
        secondaryText,
        showSlogan: heroFlag(raw.slogan_show) && !!slogan,
        showTitle: heroFlag(raw.title_show),
        showSubtitle: heroFlag(raw.subtitle_show),
        showPrimary: heroFlag(raw.primary_show),
        showSecondary: heroFlag(raw.secondary_show) && !!secondaryText,
        style: {
            bg_color: heroText(raw.bg_color),
            slogan_color: heroText(raw.slogan_color),
            title_color: heroText(raw.title_color),
            subtitle_color: heroText(raw.subtitle_color),
            primary_bg_color: heroText(raw.primary_bg_color),
            primary_text_color: heroText(raw.primary_text_color),
            secondary_color: heroText(raw.secondary_color),
            title_font_size: normalizeHomeHeroTitleFontSize(raw.title_font_size),
            primary_size: normalizeHomeHeroPrimarySize(raw.primary_size),
            primary_width: normalizeHomeHeroPrimaryWidth(raw.primary_width)
        }
    }
}

/* ------------------------------------------------------------------ *
 * 9. 个人中心婚期卡片（wedding-countdown）
 * ------------------------------------------------------------------ */

/**
 * 婚期卡片的可配置文案。
 *
 * 数字（剩余天数）、待确认事项、场地都来自 `/v2/me`，不在装修里配；
 * 这里只保留运营真正会改的文案与总开关，避免后台出现「配了没反应」的字段。
 */
export interface WeddingCountdownContent {
    /** 总开关；关闭后个人中心不渲染婚期卡（含未填婚期引导） */
    enabled: Int01
    /** 卡片顶部英文小标 */
    label: string
    /** 有婚期时的单位文案，如「天后，就是我们的婚礼」 */
    unit_text: string
    /** 未填婚期时的标题 */
    empty_title: string
    /** 未填婚期时的说明 */
    empty_desc: string
    /** 未填婚期时的按钮文案 */
    empty_action_text: string
    /** 是否显示真实备婚进度（5 段里程碑），默认开 */
    show_progress: Int01
}

export const WEDDING_COUNTDOWN_DEFAULTS: WeddingCountdownContent = {
    enabled: 1,
    label: 'COUNTDOWN TO THE DAY',
    unit_text: '天后，就是我们的婚礼',
    empty_title: '还没预约',
    empty_desc: '预约档期后，这里会显示婚礼倒计时',
    empty_action_text: '去预约',
    show_progress: 1
}

/** 婚期卡片内容归一化。永不抛异常，三端共用。 */
export function normalizeWeddingCountdownContent(raw: unknown): WeddingCountdownContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const emptyTitle = toText(source.empty_title)
    const emptyDesc = toText(source.empty_desc)
    const emptyAction = toText(source.empty_action_text)

    return {
        enabled: toInt01(source.enabled, WEDDING_COUNTDOWN_DEFAULTS.enabled),
        show_progress: toInt01(source.show_progress, WEDDING_COUNTDOWN_DEFAULTS.show_progress),
        label: toText(source.label) || WEDDING_COUNTDOWN_DEFAULTS.label,
        unit_text: toText(source.unit_text) || WEDDING_COUNTDOWN_DEFAULTS.unit_text,
        // 旧默认值「还没填婚期 / 填上婚期… / 去填写」以手填为前提，统一迁到预约口径
        empty_title:
            !emptyTitle || emptyTitle === '还没填婚期'
                ? WEDDING_COUNTDOWN_DEFAULTS.empty_title
                : emptyTitle,
        empty_desc:
            !emptyDesc || emptyDesc === '填上婚期，我们帮你倒排筹备节奏'
                ? WEDDING_COUNTDOWN_DEFAULTS.empty_desc
                : emptyDesc,
        empty_action_text:
            !emptyAction || emptyAction === '去填写'
                ? WEDDING_COUNTDOWN_DEFAULTS.empty_action_text
                : emptyAction
    }
}

/* ------------------------------------------------------------------ *
 * 10. 个人中心「我的服务」快捷入口（quick-entry）
 * ------------------------------------------------------------------ */

export interface QuickEntryItem {
    /** 用于匹配实时统计（favorite / activity / waitlist…） */
    key: string
    title: string
    subtitle?: string
    /** 历史字段：图片图标地址；为空时前端按 key 回退内置图标 */
    icon?: string
    link: DecorateLink
    is_show: '0' | '1'
}

export interface QuickEntryContent {
    enabled: Int01
    /** 面板标题，默认「我的服务」 */
    title: string
    data: QuickEntryItem[]
}

/**
 * 默认值 = 个人中心现在硬编码的四行，接入后界面不变。
 * ⚠ 不要改回旧模板那 8 条（订单/活动/评价/通知…），会和「我的订单」面板重复。
 */
export const QUICK_ENTRY_DEFAULTS: QuickEntryContent = {
    enabled: 1,
    title: '我的服务',
    data: [
        {
            key: 'schedule',
            title: '我的档期',
            link: { path: '/pages/order/order', type: 'shop', name: '我的订单' },
            is_show: '1'
        },
        {
            key: 'favorite',
            title: '我的收藏',
            link: {
                path: '/packages/pkg-user/pages/favorite/favorite',
                type: 'shop',
                name: '我的收藏'
            },
            is_show: '1'
        },
        {
            key: 'activity',
            title: '我的活动',
            link: {
                path: '/packages/pkg-user/pages/activity/activity',
                type: 'shop',
                name: '我的活动'
            },
            is_show: '1'
        },
        {
            key: 'consult',
            title: '我的咨询',
            link: {
                path: '/packages/pkg-service/pages/concierge/concierge',
                type: 'shop',
                name: '我的咨询'
            },
            is_show: '1'
        }
    ]
}

/** 旧模板默认的 8 条；检测到就迁到新默认，避免真机突然多出一排重复入口 */
const LEGACY_QUICK_ENTRY_KEYS = [
    'order',
    'activity',
    'review',
    'notification',
    'favorite',
    'aftersale',
    'waitlist',
    'settings'
]

function normalizeQuickEntryItem(raw: unknown): QuickEntryItem | null {
    if (!raw || typeof raw !== 'object') return null
    const source = raw as Record<string, any>
    const title = toText(source.title)
    if (!title) return null

    return {
        key: toText(source.key),
        title,
        subtitle: toText(source.subtitle) || undefined,
        icon: toText(source.icon) || undefined,
        link: normalizeLink(source.link),
        is_show: String(source.is_show ?? '1') === '0' ? '0' : '1'
    }
}

export function normalizeQuickEntryContent(raw: unknown): QuickEntryContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>
    const rawList = Array.isArray(source.data) ? source.data : []
    const list = rawList
        .map((item) => normalizeQuickEntryItem(item))
        .filter((item): item is QuickEntryItem => !!item)

    const isLegacyDefault =
        list.length === LEGACY_QUICK_ENTRY_KEYS.length &&
        LEGACY_QUICK_ENTRY_KEYS.every((key, index) => list[index].key === key)

    return {
        enabled: toInt01(source.enabled, QUICK_ENTRY_DEFAULTS.enabled),
        title: toText(source.title) || QUICK_ENTRY_DEFAULTS.title,
        data: (!list.length || isLegacyDefault
            ? QUICK_ENTRY_DEFAULTS.data.map((item) => ({ ...item, link: { ...item.link } }))
            : list)
    }
}

/* ------------------------------------------------------------------ *
 * 8. 客服设置页（customer-service）
 * ------------------------------------------------------------------ */

export type CustomerServiceAssuranceIcon =
    | 'check'
    | 'pay'
    | 'clock'
    | 'like'
    | 'star'
    | 'notice'

export const CUSTOMER_SERVICE_ASSURANCE_ICONS: Array<{
    value: CustomerServiceAssuranceIcon
    label: string
}> = [
    { value: 'check', label: '认证勾选' },
    { value: 'pay', label: '结算保障' },
    { value: 'clock', label: '快速响应' },
    { value: 'like', label: '全程用心' },
    { value: 'star', label: '甄选品质' },
    { value: 'notice', label: '消息通知' }
]

const ALLOWED_ASSURANCE_ICONS = new Set<string>(
    CUSTOMER_SERVICE_ASSURANCE_ICONS.map((item) => item.value)
)

export interface CustomerServiceAssuranceItem {
    icon: CustomerServiceAssuranceIcon
    title: string
    desc: string
}

export interface CustomerServiceFaqItem {
    q: string
    a: string
}

export interface CustomerServiceDecorateContent {
    enabled: Int01
    eyebrow: string
    button_text: string
    phone_button_text: string
    tips: string
    show_quick_bar: Int01
    show_assurance: Int01
    assurance_title: string
    assurance_subtitle: string
    assurances: CustomerServiceAssuranceItem[]
    show_faq: Int01
    faq_title: string
    faq_subtitle: string
    faqs: CustomerServiceFaqItem[]
    footer_text: string
}

export const CUSTOMER_SERVICE_DEFAULTS: CustomerServiceDecorateContent = {
    enabled: 1,
    eyebrow: 'CONCIERGE',
    button_text: '微信在线咨询',
    phone_button_text: '电话专线',
    tips: '排期查询、履约协助与售后处理，直接在此联系我们。',
    show_quick_bar: 1,
    show_assurance: 1,
    assurance_title: '服务保障',
    assurance_subtitle: '全程守护备婚与礼成',
    assurances: [
        { icon: 'check', title: '实名甄选', desc: '服务人员严格认证' },
        { icon: 'pay', title: '按节点结算', desc: '验收确认后付尾款' },
        { icon: 'clock', title: '快速响应', desc: '时段内 2 小时跟进' },
        { icon: 'like', title: '全程跟进', desc: '排期履约闭环协调' }
    ],
    show_faq: 1,
    faq_title: '常见问题',
    faq_subtitle: '点击展开指引',
    faqs: [
        {
            q: '遇到档期调整或时间变更怎么处理',
            a: '在订单详情进入「订单售后」，提交改期申请并选期望的新档期。顾问会在 24 小时内与你确认档期与差价；审核期间原档期仍然保留，不会二次售出。'
        },
        {
            q: '服务过程中有分歧或不满意怎么办',
            a: '直接联系专属客服管家，或在订单售后里提交诉求。平台会跟进到闭环，处理结果通过服务号通知。'
        },
        {
            q: '怎么查服务合同与尾款结算',
            a: '订单详情里可以查看合同与每次支付的记录；尾款开放支付时会通过服务号提醒，金额以服务端账单为准。'
        }
    ],
    footer_text: '客服管家由平台统一安排 · 非服务时段留言将在下一时段优先回复'
}

export function normalizeCustomerServiceContent(raw: unknown): CustomerServiceDecorateContent {
    const source = (raw && typeof raw === 'object' ? raw : {}) as Record<string, any>

    const assurances: CustomerServiceAssuranceItem[] = Array.isArray(source.assurances)
        ? source.assurances.slice(0, 6).map((item: any) => {
              const rawIcon = toText(item?.icon)
              const icon = (
                  ALLOWED_ASSURANCE_ICONS.has(rawIcon) ? rawIcon : 'check'
              ) as CustomerServiceAssuranceIcon
              return {
                  icon,
                  title: toText(item?.title),
                  desc: toText(item?.desc)
              }
          })
        : CUSTOMER_SERVICE_DEFAULTS.assurances.map((item) => ({ ...item }))

    const faqs: CustomerServiceFaqItem[] = Array.isArray(source.faqs)
        ? source.faqs.slice(0, 10).map((item: any) => ({
              q: toText(item?.q),
              a: toText(item?.a)
          }))
        : CUSTOMER_SERVICE_DEFAULTS.faqs.map((item) => ({ ...item }))

    return {
        enabled: toInt01(source.enabled, CUSTOMER_SERVICE_DEFAULTS.enabled),
        eyebrow:
            typeof source.eyebrow === 'string'
                ? source.eyebrow.trim()
                : CUSTOMER_SERVICE_DEFAULTS.eyebrow,
        button_text:
            toText(source.button_text ?? source.buttonText) ||
            CUSTOMER_SERVICE_DEFAULTS.button_text,
        phone_button_text:
            toText(source.phone_button_text) || CUSTOMER_SERVICE_DEFAULTS.phone_button_text,
        tips: toText(source.tips) || CUSTOMER_SERVICE_DEFAULTS.tips,
        show_quick_bar: toInt01(source.show_quick_bar, CUSTOMER_SERVICE_DEFAULTS.show_quick_bar),
        show_assurance: toInt01(source.show_assurance, CUSTOMER_SERVICE_DEFAULTS.show_assurance),
        assurance_title:
            toText(source.assurance_title) || CUSTOMER_SERVICE_DEFAULTS.assurance_title,
        assurance_subtitle:
            typeof source.assurance_subtitle === 'string'
                ? source.assurance_subtitle.trim()
                : CUSTOMER_SERVICE_DEFAULTS.assurance_subtitle,
        assurances,
        show_faq: toInt01(source.show_faq, CUSTOMER_SERVICE_DEFAULTS.show_faq),
        faq_title: toText(source.faq_title) || CUSTOMER_SERVICE_DEFAULTS.faq_title,
        faq_subtitle:
            typeof source.faq_subtitle === 'string'
                ? source.faq_subtitle.trim()
                : CUSTOMER_SERVICE_DEFAULTS.faq_subtitle,
        faqs,
        footer_text:
            typeof source.footer_text === 'string'
                ? source.footer_text.trim()
                : CUSTOMER_SERVICE_DEFAULTS.footer_text
    }
}

/* ------------------------------------------------------------------ *
 * 9. 登录页顶部背景（login-hero）
 * ------------------------------------------------------------------ */

export interface LoginHeroContent {
    /** 顶部品牌氛围背景图，留空时小程序使用内置默认头图 */
    background_image: string
}

export const LOGIN_HERO_DEFAULTS: LoginHeroContent = {
    background_image: ''
}

export function normalizeLoginHeroContent(raw: unknown): LoginHeroContent {
    const source =
        raw && typeof raw === 'object' && 'content' in (raw as any)
            ? (raw as any).content || {}
            : (raw as any) || {}

    return {
        background_image: toText(source.background_image ?? source.image)
    }
}
