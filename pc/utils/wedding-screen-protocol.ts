/**
 * PC 婚礼现场投屏大屏与导播主控台纯函数协议层（零 DOM / Vue / Nuxt 依赖）。
 *
 * 约束：仅使用可被 Node 原生类型擦除（type stripping）的语法，
 * 禁止 `enum` 与构造函数参数属性，确保 `node --test` 可直接加载本文件。
 */

export type ScreenAccessType = 'slave_token' | 'stage' | 'console'
export type ScreenSkinTheme =
    | 'red_gold'
    | 'champagne_gold'
    | 'ivory_pearl'
    | 'starry_navy'
    | 'emerald_palace'
    | 'rose_velvet'
export type ScreenRole = 'console' | 'stage' | 'main' | 'mirror' | 'qr'
export type ScreenScene = 'welcome' | 'waiting' | 'race' | 'result'
export type StageViewMode = 'welcome' | 'waiting' | 'countdown' | 'race' | 'result' | 'notice'

export const INTERACT_GAME_TYPES = [
    'shake',
    'red_packet_rain',
    'heartbeat_stop',
    'lucky_draw',
    'blessing_wall',
    'rps_knockout',
    'light_together'
] as const

export type InteractGameType = (typeof INTERACT_GAME_TYPES)[number]
export type LuckyDrawMode = 'avatar_galaxy' | 'table_no' | 'blind_box'
export type RedPacketRainTheme = 'red_packet' | 'wedding_candy'
export type RpsMove = 'rock' | 'paper' | 'scissors'
export type RpsAdvanceRule = 'win_only' | 'win_or_draw'
export type RpsHostMode = 'manual' | 'auto_random'
export type BlessingDisplayMode = 'danmaku' | 'card_wall' | 'mixed'

export interface BlessingItem {
    id: number
    config_id?: number
    is_rehearsal?: number
    round_id: number
    guest_key: string
    seq_no?: number
    display_nickname: string
    display_avatar: string
    content: string
    image_url: string
    style_type: 'normal' | 'highlight' | 'photo' | string
    audit_status?: string
    is_drawn_winner?: number
    create_time?: number
}

export interface RpsCheerNotice {
    id: string
    guest_key: string
    display_nickname: string
    display_avatar: string
    phrase: string
    phrase_index: number
    at_ms: number
}

export interface InteractGameOption {
    type: InteractGameType
    label: string
    shortLabel: string
    subtitle: string
    sceneTag: string
    isUntimed: boolean
    defaultDurationSec: number
    minDurationSec: number
    maxDurationSec: number
    defaultWinnerLimit: number
    badgeColor: string
    /** 大屏端是否已完成专属舞台动效 */
    stageReady: boolean
}

export const DEFAULT_BLESSING_PRESETS: readonly string[] = [
    '新婚快乐，百年好合！',
    '永结同心，白头偕老！',
    '执子之手，与子偕老！',
    '郎才女貌，天作之合！',
    '甜甜蜜蜜，早生贵子！',
    '今生今世，幸福美满！'
]

export const INTERACT_GAME_OPTIONS: InteractGameOption[] = [
    {
        type: 'shake',
        label: '摇一摇竞速',
        shortLabel: '摇一摇',
        subtitle: '握稳手机，轻快摇动，向前一名发起挑战',
        sceneTag: '经典热场',
        isUntimed: false,
        defaultDurationSec: 30,
        minDurationSec: 5,
        maxDurationSec: 180,
        defaultWinnerLimit: 6,
        badgeColor: '#d97706',
        stageReady: true
    },
    {
        type: 'lucky_draw',
        label: '大屏星河抽奖',
        shortLabel: '星河抽奖',
        subtitle: '头像星河 / 幸运桌号 / 烫金盲盒三合一纯运气开奖',
        sceneTag: '压轴大奖',
        isUntimed: true,
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        defaultWinnerLimit: 3,
        badgeColor: '#dc2626',
        stageReady: true
    },
    {
        type: 'red_packet_rain',
        label: '红包雨 / 喜糖雨',
        shortLabel: '红包雨',
        subtitle: '点好礼攒连击，避开酸柠檬，最后八秒迎接黄金雨',
        sceneTag: '全民爽玩',
        isUntimed: false,
        defaultDurationSec: 30,
        minDurationSec: 10,
        maxDurationSec: 120,
        defaultWinnerLimit: 6,
        badgeColor: '#e11d48',
        stageReady: true
    },
    {
        type: 'heartbeat_stop',
        label: '13.14秒心动卡点',
        shortLabel: '心动卡点',
        subtitle: '3秒后盲数定格目标秒数，误差最小胜出、老少平等',
        sceneTag: '宴席间隙',
        isUntimed: false,
        defaultDurationSec: 22,
        minDurationSec: 8,
        maxDurationSec: 70,
        defaultWinnerLimit: 5,
        badgeColor: '#db2777',
        stageReady: true
    },
    {
        type: 'rps_knockout',
        label: '新人猜拳挑战',
        shortLabel: '挑战新人',
        subtitle: '选一张手势牌，和新人一起揭晓胜负',
        sceneTag: '主舞台高潮',
        isUntimed: true,
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        defaultWinnerLimit: 3,
        badgeColor: '#7c3aed',
        stageReady: true
    },
    {
        type: 'light_together',
        label: '点亮此刻',
        shortLabel: '点亮此刻',
        subtitle: '轻触送出一束光，和全场一起点亮新人合影',
        sceneTag: '全场合作',
        isUntimed: true,
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        defaultWinnerLimit: 0,
        badgeColor: '#c69a58',
        stageReady: true
    },
    {
        type: 'blessing_wall',
        label: '浪漫祝福弹幕墙',
        shortLabel: '祝福弹幕墙',
        subtitle: '祝福语与合影安全上墙，主持人随时定格弹幕抓锦鲤',
        sceneTag: '入场暖场',
        isUntimed: true,
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 3600,
        defaultWinnerLimit: 3,
        badgeColor: '#059669',
        stageReady: true
    }
]

export function normalizeInteractGameType(raw: unknown): InteractGameType {
    const val = String(raw || '').trim().toLowerCase()
    if ((INTERACT_GAME_TYPES as readonly string[]).includes(val)) {
        return val as InteractGameType
    }
    return 'shake'
}

export function getInteractGameOption(raw: unknown): InteractGameOption {
    const type = normalizeInteractGameType(raw)
    return INTERACT_GAME_OPTIONS.find((item) => item.type === type) || INTERACT_GAME_OPTIONS[0]
}

export function getDefaultGameConfig(raw: unknown): Record<string, unknown> {
    const type = normalizeInteractGameType(raw)
    switch (type) {
        case 'light_together':
            return { target_percent: 80 }
        case 'red_packet_rain':
            return {
                rain_theme: 'red_packet',
                enable_bomb: true,
                combo_threshold: 8
            }
        case 'heartbeat_stop':
            return {
                target_ms: 13140,
                blind_after_ms: 3000,
                max_window_ms: 21140
            }
        case 'lucky_draw':
            return {
                draw_mode: 'avatar_galaxy',
                table_count: 30,
                exclude_table_nos: [],
                box_count: 9
            }
        case 'rps_knockout':
            return {
                choice_sec: 8,
                advance_rule: 'win_or_draw',
                max_sub_rounds: 8,
                host_mode: 'manual'
            }
        case 'blessing_wall':
            return {
                allow_photo: true,
                display_mode: 'mixed',
                cooldown_sec: 5,
                preset_blessings: [...DEFAULT_BLESSING_PRESETS]
            }
        case 'shake':
        default:
            return {}
    }
}

export function resolveRoundGameType(
    round?: { game_type?: unknown } | null,
    fallbackGameType?: unknown
): InteractGameType {
    const roundRaw = String(round?.game_type || '').trim()
    if (roundRaw) return normalizeInteractGameType(roundRaw)
    const fallbackRaw = String(fallbackGameType || '').trim()
    if (fallbackRaw) return normalizeInteractGameType(fallbackRaw)
    return 'shake'
}

export interface RainJackpotNotice {
    id: string
    guest_key: string
    display_nickname: string
    display_avatar: string
    bonus: number
    jackpot_count: number
    at_ms: number
}

/** 格式化心动卡点毫秒为 3 位小数秒串（如 13142 -> "13.142s"） */
export function formatHeartbeatMs(ms: number): string {
    const n = Number(ms)
    const safeMs = Number.isFinite(n) && n > 0 ? Math.round(n) : 0
    return `${(safeMs / 1000).toFixed(3)}s`
}

/** 格式化猜拳手势为图标与中文名 */
export function formatRpsMove(move: string): { icon: string; label: string } {
    const m = String(move || '').trim().toLowerCase()
    if (m === 'rock') return { icon: '⬡', label: '石头' }
    if (m === 'scissors') return { icon: '✂︎', label: '剪刀' }
    if (m === 'paper') return { icon: '▤', label: '布' }
    return { icon: '？', label: '未出招' }
}

export interface ScreenThemeOption {
    value: ScreenSkinTheme
    label: string
    subtitle: string
    previewBg: string
    accent: string
    isLight?: boolean
}

export const SCREEN_THEME_OPTIONS: ScreenThemeOption[] = [
    {
        value: 'red_gold',
        label: '红金盛典',
        subtitle: '中式喜宴',
        previewBg: 'linear-gradient(135deg, #520c18 0%, #1d050c 100%)',
        accent: '#ffd978'
    },
    {
        value: 'champagne_gold',
        label: '香槟鎏金',
        subtitle: '轻奢晚宴',
        previewBg: 'linear-gradient(135deg, #3b2810 0%, #100b05 100%)',
        accent: '#fbe6b8'
    },
    {
        value: 'ivory_pearl',
        label: '象牙珍珠',
        subtitle: '法式白宴',
        previewBg: 'linear-gradient(135deg, #fdfaf3 0%, #efe4cf 100%)',
        accent: '#a67b36',
        isLight: true
    },
    {
        value: 'starry_navy',
        label: '星夜深蓝',
        subtitle: '梦幻星空',
        previewBg: 'linear-gradient(135deg, #102046 0%, #070d1f 100%)',
        accent: '#d6e4ff'
    },
    {
        value: 'emerald_palace',
        label: '翡翠宫殿',
        subtitle: '复古庄园',
        previewBg: 'linear-gradient(135deg, #0d3b2e 0%, #061914 100%)',
        accent: '#ecd39b'
    },
    {
        value: 'rose_velvet',
        label: '玫瑰丝绒',
        subtitle: '浪漫花艺',
        previewBg: 'linear-gradient(135deg, #4b1d32 0%, #1c0a14 100%)',
        accent: '#f9cad7'
    }
]

export function normalizeScreenSkinTheme(raw: unknown): ScreenSkinTheme {
    const val = String(raw || '').trim()
    for (const opt of SCREEN_THEME_OPTIONS) {
        if (opt.value === val) return opt.value
    }
    return 'red_gold'
}

export interface BrandServiceStaff {
    name: string
    category_name: string
    avatar: string
}

export interface BrandShowcase {
    name: string
    slogan: string
    logo: string
    oa_qrcode?: string
    mnp_qrcode?: string
    service_team?: BrandServiceStaff[]
}

/**
 * 推导大屏当前展示视图：
 * - 进行中的强实时阶段（preparing/countdown -> countdown，无定时游戏直接进 race；running/draining/settling -> race）及异常态（anomaly -> notice）优先；
 * - 已结束（finished）：scene 为 race 或空时强制回落 result（防止结束后停留在空竞速页），仍允许导播切至 welcome / waiting；
 * - 已作废（cancelled）：scene 为 race 或空时展示作废公告 notice，允许切至 welcome / waiting / result；
 * - 待开赛（waiting / idle）：scene 为 race 时回落 waiting（禁止非比赛期展示空竞速页）。
 */
export function resolveStageViewMode(
    phase: string,
    screenScene: string,
    gameType?: unknown
): StageViewMode {
    const p = String(phase || 'waiting').toLowerCase()
    const isUntimed = gameType ? getInteractGameOption(gameType).isUntimed : false
    if (p === 'anomaly') return 'notice'
    if (p === 'preparing' || p === 'countdown') return isUntimed ? 'race' : 'countdown'
    if (p === 'running' || p === 'draining' || p === 'settling') return 'race'

    const scene = String(screenScene || '').toLowerCase()
    if (p === 'finished') {
        if (scene === 'welcome') return 'welcome'
        if (scene === 'waiting') return 'waiting'
        return 'result'
    }
    if (p === 'cancelled') {
        if (scene === 'welcome') return 'welcome'
        if (scene === 'waiting') return 'waiting'
        if (scene === 'result') return 'result'
        return 'notice'
    }
    if (scene === 'welcome') return 'welcome'
    if (scene === 'waiting') return 'waiting'
    if (scene === 'result') return 'result'
    if (scene === 'race') return 'waiting'
    return 'waiting'
}

export interface ScreenAccess {
    accessType: ScreenAccessType
    screenToken: string
    modeParam: string
}

export interface ScreenProfile {
    display_nickname?: string
    display_avatar?: string
    seq_no?: number
    [key: string]: unknown
}

export interface ScreenTopItem {
    guest_key?: string
    openid?: string
    seq_no?: number
    score?: number
    rank?: number
    display_nickname?: string
    display_avatar?: string
}

export interface ScreenTopRow {
    guest_key: string
    openid?: string
    seq_no?: number
    score: number
    rank: number
    display_nickname: string
    display_avatar: string
}

/** 解析宾客主标识：优先匿名 guest_key，兼容旧 openid */
export function resolveGuestKey(
    item: { guest_key?: unknown; openid?: unknown } | null | undefined
): string {
    return String(item?.guest_key || item?.openid || '').trim()
}

export interface ScreenMetaLike {
    prepare_start_ms?: number
    countdown_start_ms?: number
    round_start_ms?: number
    round_end_ms?: number
    settle_at_ms?: number
    duration_sec?: number
    active_round_id?: number
    active_run_instance_id?: string
    status?: string
    game_type?: string
    game_config?: Record<string, unknown>
    game_state?: Record<string, unknown> | null
    draw_candidates?: ScreenTopItem[]
    [key: string]: unknown
}

export interface CountdownView {
    label: string
    remainingMs: number
    progressRatio: number
}

export interface InteractRound {
    id: number
    config_id?: number
    is_rehearsal: number
    round_no: number
    title: string
    game_type?: string
    game_config?: Record<string, unknown>
    duration_sec: number
    winner_limit: number
    allow_repeat_winner: number
    prize_name: string
    status: string
    [key: string]: unknown
}

export interface ScreenConfig {
    id: number
    enabled: number
    current_mode: 'live' | 'rehearsal' | string
    skin_theme: ScreenSkinTheme | string
    bg_image_url?: string
    bg_opacity?: number
    led_safe_margin_pct: number
    join_mode: string
    max_players: number
    live_screen_scene: string
    rehearsal_screen_scene: string
    live_active_round_id?: number
    rehearsal_active_round_id?: number
    live_state_rev?: number
    rehearsal_state_rev?: number
    [key: string]: unknown
}

export interface WorkspaceSummary {
    workspace_id?: number
    order_id?: number
    order_sn?: string
    groom_name?: string
    bride_name?: string
    service_date?: string
    service_address?: string
    pad_console_code?: string
    pad_console_expire_at?: number
    pad_console_active?: boolean
}

export interface ScreenBootData {
    config: ScreenConfig
    workspace_summary: WorkspaceSummary
    brand_showcase?: BrandShowcase
    ws_url: string
    live_rounds: InteractRound[]
    rehearsal_rounds: InteractRound[]
    guest_count_live: number
    guest_count_rehearsal: number
    global_max_active_players: number
    guest_entry_page: string
    guest_entry_scene: string
    slave_screen_tokens?: { main?: string; mirror?: string; qr?: string }
    screen_ws_ticket?: string
    screen_role: ScreenRole | string
    read_only: boolean
}

export interface ScreenQrcodeData {
    ok: boolean
    url: string
    page?: string
    scene: string
    env_version?: string
    source?: string
    reason: string
}

export interface ScreenStateData {
    hydrated?: boolean
    config_id?: number
    is_rehearsal?: number | boolean
    phase?: string
    status?: string
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    joined_count?: number
    online_guests?: number
    game_type?: string
    game_config?: Record<string, unknown>
    game_state?: Record<string, unknown> | null
    draw_candidates?: ScreenTopItem[]
    locked_count?: number
    meta?: ScreenMetaLike | null
    top?: ScreenTopItem[]
    final_snapshot?: any
    screen_scene?: string
    bg_image_url?: string
    bg_opacity?: number
    server_now_ms?: number
}

// 与服务端 WeddingShakeEngine 常量保持一致
const PREPARE_MS = 3500
const COUNTDOWN_MS = 3000
const DRAINING_MS = 2500

function readQueryString(value: unknown): string {
    if (Array.isArray(value)) return readQueryString(value[0])
    if (value === null || value === undefined) return ''
    return String(value).trim()
}

/**
 * 根据路由 query 判定投屏访问类型：
 * 1. 带 screen_token → 只读副屏（优先于 mode）；
 * 2. mode=stage → 独立纯舞台窗（依赖本机场控码）；
 * 3. 其余 → console 导播主控台。
 */
export function resolveScreenAccess(query: Record<string, unknown>): ScreenAccess {
    const q = query || {}
    const screenToken = readQueryString(q.screen_token)
    const modeParam = readQueryString(q.mode).toLowerCase()
    if (screenToken) {
        return { accessType: 'slave_token', screenToken, modeParam }
    }
    if (modeParam === 'stage') {
        return { accessType: 'stage', screenToken: '', modeParam }
    }
    return { accessType: 'console', screenToken: '', modeParam }
}

function normalizeOrigin(origin: string): string {
    return String(origin || '')
        .trim()
        .replace(/\/+$/, '')
}

function normalizeBasePath(baseUrl: string): string {
    const raw = String(baseUrl || '').trim()
    if (!raw || raw === '/') return '/'
    const stripped = raw
        .replace(/^\/+/, '')
        .replace(/\/+$/, '')
        .replace(/\/{2,}/g, '/')
    if (!stripped) return '/'
    return `/${stripped}/`
}

/** 副屏投屏链接（携带只读 screen_token，无需场控码；保留尾斜杠避免 Nginx 301） */
export function buildSlaveScreenUrl(origin: string, baseUrl: string, token: string): string {
    return `${normalizeOrigin(origin)}${normalizeBasePath(baseUrl)}wedding-screen/?screen_token=${encodeURIComponent(String(token || ''))}`
}

/** 独立纯舞台窗口链接（复用本机已保存场控码；保留尾斜杠避免 Nginx 301） */
export function buildStageWindowUrl(origin: string, baseUrl: string): string {
    return `${normalizeOrigin(origin)}${normalizeBasePath(baseUrl)}wedding-screen/?mode=stage`
}

/** 中奖名单分页（默认每页 10 人；空名单返回 0 页） */
export function paginateWinners<T>(winners: T[], pageSize = 10): { pages: T[][]; totalPages: number } {
    const list = Array.isArray(winners) ? winners : []
    const size = Math.max(1, Math.floor(Number(pageSize) || 10))
    if (list.length === 0) return { pages: [], totalPages: 0 }
    const pages: T[][] = []
    for (let i = 0; i < list.length; i += size) {
        pages.push(list.slice(i, i + size))
    }
    return { pages, totalPages: pages.length }
}

/** 找出排行榜中尚未缓存昵称/头像的宾客标识（去重保序） */
export function findMissingProfileOpenids(
    top: Array<{ guest_key?: string; openid?: string }>,
    profileMap: Record<string, unknown>
): string[] {
    const list = Array.isArray(top) ? top : []
    const map = profileMap || {}
    const missing: string[] = []
    const seen = new Set<string>()
    for (const item of list) {
        const key = resolveGuestKey(item)
        if (!key || seen.has(key)) continue
        seen.add(key)
        const profile = (map as Record<string, any>)[key]
        if (!profile || typeof profile !== 'object') missing.push(key)
    }
    return missing
}

export const findMissingProfileKeys = findMissingProfileOpenids

/** 将排行榜热路径数据与本地昵称头像表合并，缺省昵称为「幸运宾客」 */
export function mergeTopWithProfiles(
    top: Array<{
        guest_key?: string
        openid?: string
        seq_no?: number
        score?: number
        rank?: number
        display_nickname?: string
        display_avatar?: string
    }>,
    profileMap: Record<string, { display_nickname?: string; display_avatar?: string } | undefined>
): ScreenTopRow[] {
    const list = Array.isArray(top) ? top : []
    const map = profileMap || {}
    return list.map((item, index) => {
        const key = resolveGuestKey(item)
        const profile = map[key]
        const nickname = String(profile?.display_nickname || item?.display_nickname || '').trim() || '幸运宾客'
        const avatar = String(profile?.display_avatar || item?.display_avatar || '').trim()
        const seqNo = Number(item?.seq_no || 0)
        const row: ScreenTopRow = {
            guest_key: key,
            score: Math.max(0, Math.floor(Number(item?.score) || 0)),
            rank: Math.max(1, Math.floor(Number(item?.rank) || index + 1)),
            display_nickname: nickname,
            display_avatar: avatar
        }
        if (item?.openid) row.openid = String(item.openid)
        if (seqNo > 0) row.seq_no = seqNo
        return row
    })
}

function clamp01(value: number): number {
    if (!Number.isFinite(value)) return 0
    if (value <= 0) return 0
    if (value >= 1) return 1
    return value
}

function toPositiveMs(value: unknown): number {
    const n = Number(value)
    return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0
}

/**
 * 根据房间 meta 时间戳推导舞台倒计时展示数据（剩余毫秒 + 0~1 进度比）。
 * 覆盖 preparing / countdown / running / draining / settling，其余阶段返回空标签。
 */
export function deriveStageCountdownMs(
    meta: ScreenMetaLike | null | undefined,
    nowMs: number,
    phase: string
): CountdownView {
    const m = meta || {}
    const now = Number.isFinite(Number(nowMs)) ? Number(nowMs) : 0
    const p = String(phase || '').toLowerCase()
    const prepareStart = toPositiveMs(m.prepare_start_ms)
    const countdownStart = toPositiveMs(m.countdown_start_ms)
    const roundStart = toPositiveMs(m.round_start_ms)
    const roundEnd = toPositiveMs(m.round_end_ms)
    const settleAt = toPositiveMs(m.settle_at_ms)

    if (p === 'preparing') {
        const end = countdownStart > 0 ? countdownStart : prepareStart > 0 ? prepareStart + PREPARE_MS : 0
        const start = prepareStart > 0 ? prepareStart : Math.max(0, end - PREPARE_MS)
        const total = Math.max(0, end - start)
        const remaining = end > 0 ? Math.max(0, end - now) : 0
        const ratio = total > 0 ? clamp01((now - start) / total) : remaining > 0 ? 0 : end > 0 ? 1 : 0
        return { label: '准备', remainingMs: remaining, progressRatio: ratio }
    }

    if (p === 'countdown') {
        const end = roundStart > 0 ? roundStart : countdownStart > 0 ? countdownStart + COUNTDOWN_MS : 0
        const start = countdownStart > 0 ? countdownStart : Math.max(0, end - COUNTDOWN_MS)
        const total = Math.max(0, end - start)
        const remaining = end > 0 ? Math.max(0, end - now) : 0
        const ratio = total > 0 ? clamp01((now - start) / total) : remaining > 0 ? 0 : end > 0 ? 1 : 0
        const label = remaining > 0 ? String(Math.max(1, Math.ceil(remaining / 1000))) : '0'
        return { label, remainingMs: remaining, progressRatio: ratio }
    }

    if (p === 'running') {
        const end = roundEnd
        const durationSec = toPositiveMs(m.duration_sec)
        const start = roundStart > 0 ? roundStart : end > 0 && durationSec > 0 ? end - durationSec * 1000 : 0
        const total = Math.max(0, end - start)
        const remaining = end > 0 ? Math.max(0, end - now) : 0
        const ratio = total > 0 ? clamp01((now - start) / total) : 0
        return { label: String(Math.ceil(remaining / 1000)), remainingMs: remaining, progressRatio: ratio }
    }

    if (p === 'draining' || p === 'settling') {
        const end = settleAt > 0 ? settleAt : roundEnd > 0 ? roundEnd + DRAINING_MS : 0
        const start = roundEnd > 0 ? roundEnd : Math.max(0, end - DRAINING_MS)
        const total = Math.max(0, end - start)
        const remaining = end > 0 ? Math.max(0, end - now) : 0
        const ratio = total > 0 ? clamp01((now - start) / total) : remaining > 0 ? 0 : end > 0 ? 1 : 0
        return { label: '统计中', remainingMs: remaining, progressRatio: ratio }
    }

    if (p === 'finished') {
        return { label: '', remainingMs: 0, progressRatio: 1 }
    }

    return { label: '', remainingMs: 0, progressRatio: 0 }
}

/**
 * 是否应由导播主控台自动触发结算：
 * 仅 console 端、运行实例有效、到达 settle_at_ms、且该 run_instance_id 尚未触发过时返回 true。
 * 副屏（只读）与已结算过的实例恒为 false。
 */
export function shouldTriggerAutoSettle(
    meta: ScreenMetaLike | null | undefined,
    nowMs: number,
    isConsole: boolean,
    settledInstanceSet: Set<string> | { has: (value: string) => boolean }
): boolean {
    if (!isConsole) return false
    if (!meta) return false
    const status = String(meta.status || '').toLowerCase()
    if (status === 'finished' || status === 'cancelled' || status === 'anomaly') return false
    const runId = String(meta.active_run_instance_id || '').trim()
    if (!runId) return false
    const settleAt = Number(meta.settle_at_ms || 0)
    if (!Number.isFinite(settleAt) || settleAt <= 0) return false
    const now = Number(nowMs)
    if (!Number.isFinite(now) || now < settleAt) return false
    if (settledInstanceSet && typeof settledInstanceSet.has === 'function' && settledInstanceSet.has(runId)) {
        return false
    }
    return true
}

function decodeBase64UrlToUtf8(segment: string): string | null {
    if (!segment || !/^[A-Za-z0-9_-]+$/.test(segment)) return null
    let base64 = segment.replace(/-/g, '+').replace(/_/g, '/')
    const pad = base64.length % 4
    if (pad === 1) return null
    if (pad > 0) base64 += '='.repeat(4 - pad)
    try {
        if (typeof atob === 'function') {
            const bin = atob(base64)
            const bytes = new Uint8Array(bin.length)
            for (let i = 0; i < bin.length; i += 1) {
                bytes[i] = bin.charCodeAt(i)
            }
            if (typeof TextDecoder !== 'undefined') {
                return new TextDecoder('utf-8').decode(bytes)
            }
            return bin
        }
        const bufCtor = (globalThis as { Buffer?: { from: (s: string, enc: string) => { toString: (enc: string) => string } } }).Buffer
        if (bufCtor) {
            return bufCtor.from(base64, 'base64').toString('utf8')
        }
    } catch {
        return null
    }
    return null
}

/**
 * 检查无状态 WS 票据（`<base64url(json)>.<hmac>`）是否临近过期或已过期：
 * 仅做安全客户端预判（不验签），畸形票据安全返回 false。
 */
export function isWsTicketNearExpiry(
    ticket: string,
    nowMs = Date.now(),
    leewayMs = 60_000
): boolean {
    const raw = String(ticket || '').trim()
    const dotIdx = raw.indexOf('.')
    if (dotIdx <= 0) return false
    const decoded = decodeBase64UrlToUtf8(raw.slice(0, dotIdx))
    if (!decoded) return false
    try {
        const parsed = JSON.parse(decoded) as { exp?: unknown }
        const exp = parsed?.exp
        const now = Number.isFinite(nowMs) ? nowMs : Date.now()
        const leeway = Number.isFinite(leewayMs) ? Math.max(0, leewayMs) : 60_000
        return typeof exp === 'number' && Number.isFinite(exp) && now + leeway >= exp
    } catch {
        return false
    }
}

export type WsReconnectDecision =
    | { action: 'reconnect'; delayMs: number; refreshTicket: boolean; degraded: false }
    | { action: 'probe'; delayMs: number; refreshTicket: boolean; degraded: true }

export interface WsReconnectPolicyOptions {
    maxHandshakeFailures?: number
    handshakeBackoffMs?: number[]
    normalDelayMs?: number
    probeDelayMs?: number
}

/**
 * 判定 WS 关闭后的重连动作：
 * - openedBeforeClose=true：普通断网，按 1500ms 起步退避重连，默认不刷新票据（调用方可结合 isWsTicketNearExpiry 强制刷新）；
 * - openedBeforeClose=false：握手失败（含 401 票据失效 / 503 服务重启），每次重试前均刷新票据避免重复发旧票据；
 *   连续失败 1~4 次按 2s/5s/15s/30s 退避，第 5 次起进入 60s 慢探活（degraded=true），页面打开期间绝不永久死停。
 */
export function resolveWsReconnectDecision(
    openedBeforeClose: boolean,
    consecutiveHandshakeFailures: number,
    options: WsReconnectPolicyOptions = {}
): WsReconnectDecision {
    if (openedBeforeClose) {
        return {
            action: 'reconnect',
            delayMs: Math.max(500, Number(options.normalDelayMs ?? 1500)),
            refreshTicket: false,
            degraded: false
        }
    }
    const maxFailures = Math.max(1, Number(options.maxHandshakeFailures ?? 4))
    const failures = Math.max(1, Math.floor(consecutiveHandshakeFailures))
    if (failures > maxFailures) {
        return {
            action: 'probe',
            delayMs: Math.max(5000, Number(options.probeDelayMs ?? 60_000)),
            refreshTicket: true,
            degraded: true
        }
    }
    const schedule =
        options.handshakeBackoffMs && options.handshakeBackoffMs.length
            ? options.handshakeBackoffMs
            : [2000, 5000, 15000, 30000]
    const delayMs = schedule[Math.min(failures - 1, schedule.length - 1)]
    return { action: 'reconnect', delayMs, refreshTicket: true, degraded: false }
}

export interface ConsoleRecordsKey {
    isRehearsal: boolean
    phase: string
    activeRoundId?: number
}

/**
 * 仅在以下场景触发中奖名单刷新，避免比赛进行中（preparing/countdown/running/draining/settling）
 * 或切换待开赛轮次时产生无效查询风暴：
 * 1. 首次加载（prev 为空）；
 * 2. 彩排/正式模式切换；
 * 3. 阶段刚进入 finished；
 * 4. 同为 finished 阶段但切换到了另一场已结算轮次。
 */
export function shouldRefreshConsoleRecords(
    prev: ConsoleRecordsKey | null | undefined,
    next: ConsoleRecordsKey
): boolean {
    if (!prev) return true
    if (prev.isRehearsal !== next.isRehearsal) return true
    const prevPhase = String(prev.phase || '').toLowerCase()
    const nextPhase = String(next.phase || '').toLowerCase()
    if (nextPhase === 'finished') {
        if (prevPhase !== 'finished') return true
        const prevRoundId = Number(prev.activeRoundId || 0)
        const nextRoundId = Number(next.activeRoundId || 0)
        if (nextRoundId > 0 && nextRoundId !== prevRoundId) return true
    }
    return false
}

const MONOTONIC_PHASE_RANK: Record<string, number> = {
    waiting: 0,
    preparing: 1,
    countdown: 2,
    running: 3,
    draining: 4,
    settling: 5,
    finished: 6
}

/**
 * 防止在途 WS 250ms 帧或 HTTP 轮询与本地 100ms 推进时钟产生阶段倒退抖动：
 * - 同一 (roundId, stateRev) 下禁止阶段单调回退（如 running->countdown、draining->running、settling->draining、finished->settling）；
 * - stateRev 递增或切换到新轮次始终放行；同轮次且 stateRev 严格更旧的过时帧直接丢弃。
 */
export function shouldIgnorePhaseRegression(
    curPhase: string,
    curRoundId: number,
    curStateRev: number,
    nextPhase: string,
    nextRoundId: number,
    nextStateRev: number
): boolean {
    const cur = String(curPhase || '').toLowerCase()
    const next = String(nextPhase || '').toLowerCase()
    if (!cur || !next || cur === next) return false

    const cRound = Number(curRoundId || 0)
    const nRound = Number(nextRoundId || 0)
    if (cRound > 0 && nRound > 0 && cRound !== nRound) return false

    const cRev = Number(curStateRev || 0)
    const nRev = Number(nextStateRev || 0)
    if (nRev > cRev) return false
    if (cRev > 0 && nRev > 0 && nRev < cRev) return true

    const curRank = MONOTONIC_PHASE_RANK[cur]
    const nextRank = MONOTONIC_PHASE_RANK[next]
    if (curRank !== undefined && nextRank !== undefined && nextRank < curRank) {
        return true
    }
    return false
}
