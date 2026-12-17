import request from '@/request'
import type { RequestConfig } from '@/request/types'
import type {
    BlessingDisplayMode,
    BlessingWallGameConfig,
    HeartbeatStopGameConfig,
    InteractGameConfig,
    InteractGameMeta,
    InteractGameType,
    LuckyDrawGameConfig,
    LuckyDrawMode,
    RedPacketRainGameConfig,
    RedPacketRainTheme,
    RpsAdvanceRule,
    RpsHostMode,
    RpsKnockoutGameConfig,
    RpsMove
} from '@shared/contracts'
export {
    DEFAULT_BLESSING_PRESETS,
    INTERACT_GAME_LIST,
    INTERACT_GAME_META,
    INTERACT_GAME_TYPES,
    getDefaultInteractGameConfig,
    getInteractGameMeta,
    normalizeInteractGameType
} from '@shared/contracts'
export type {
    BlessingDisplayMode,
    BlessingWallGameConfig,
    HeartbeatStopGameConfig,
    InteractGameConfig,
    InteractGameMeta,
    InteractGameType,
    LuckyDrawGameConfig,
    LuckyDrawMode,
    RedPacketRainGameConfig,
    RedPacketRainTheme,
    RpsAdvanceRule,
    RpsHostMode,
    RpsKnockoutGameConfig,
    RpsMove
}

/**
 * 婚礼现场互动「摇一摇」宾客端 API（免平台登录，走互动票据）。
 *
 * - 0-SQL 热路径接口（guestState / guestReport）使用 auth: false + skipToken: true，避免高频轮询/上报触发平台 token 查库；
 * - 非热路径 MySQL 宾客接口（guestAuth / guestJoin / guestUploadAvatar / guestFunnel / guestTeamCard）使用 auth: false（不设 skipToken），
 *   使已登录小程序用户自然透传平台 token 以回填 la_order_wedding_interact_guest.user_id，未登录宾客仍可免登参与；
 * - 热路径接口额外 dedupe: false、retry: 0、silent: true，由页面与 shake-sync.ts 统一驱动。
 */

export type InteractJoinMode = 'profile_first' | 'quick_join'
export type InteractSkinTheme =
    | 'red_gold'
    | 'champagne_gold'
    | 'ivory_pearl'
    | 'starry_navy'
    | 'emerald_palace'
    | 'rose_velvet'

export interface InteractGuestProfile {
    id?: number
    guest_key?: string
    seq_no?: number
    openid?: string
    display_nickname?: string
    nickname_audit_status?: string
    display_avatar?: string
    avatar_audit_status?: string
}

export interface InteractGuestAuthResult {
    couple_names?: string
    service_date?: string
    bg_image_url?: string
    config_id: number
    is_rehearsal: 0 | 1
    join_mode: InteractJoinMode | string
    skin_theme: InteractSkinTheme | string
    ws_url: string
    ws_ticket: string
    guest: InteractGuestProfile
    server_now_ms: number
}

export interface InteractGuestJoinModeration {
    check_status?: string
    display_nickname?: string
    degraded?: boolean
    reason?: string
}

export interface InteractGuestJoinResult {
    joined: boolean
    code: string
    message?: string
    current_mode?: string
    round_id?: number
    joined_count?: number
    max_players?: number
    guest?: InteractGuestProfile
    moderation?: InteractGuestJoinModeration
}

export interface InteractGuestAvatarUploadResult {
    ok: boolean
    avatar_audit_status: string
    trace_id: string
    display_avatar: string
}

export interface InteractGuestBlessingImageUploadResult {
    relative_path: string
    url: string
}

export interface InteractBlessingItemDto {
    id: number
    config_id: number
    is_rehearsal: number
    round_id: number
    guest_key?: string
    seq_no?: number
    display_nickname?: string
    display_avatar?: string
    content: string
    image_url?: string
    style_type?: 'normal' | 'highlight' | 'photo' | string
    audit_status: 'pending' | 'approved' | 'rejected' | 'hidden' | string
    is_drawn_winner?: number
    create_time?: number
    [key: string]: unknown
}

export interface InteractBlessingsResult {
    total: number
    lists: InteractBlessingItemDto[]
}

export interface InteractGuestStateMeta {
    prepare_start_ms?: number
    countdown_start_ms?: number
    round_start_ms?: number
    round_end_ms?: number
    settle_at_ms?: number
    duration_sec?: number
    active_round_id?: number
    active_run_instance_id?: string
    status?: string
    state_rev?: number
    joined_count?: number
    round_title?: string
    prize_name?: string
    winner_limit?: number
    current_mode?: string
    game_type?: InteractGameType | string
    game_config?: Record<string, unknown>
    game_state?: Record<string, unknown> | null
    is_untimed?: number | boolean
    [key: string]: unknown
}

export interface InteractGuestStateResult {
    config_id?: number
    is_rehearsal?: 0 | 1
    phase?: string
    status?: string
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    round_id?: number
    run_instance_id?: string
    joined_count?: number
    joined?: boolean
    joined_round_id?: number
    in_roster?: boolean
    game_type?: InteractGameType | string
    game_config?: Record<string, unknown>
    game_state?: Record<string, unknown> | null
    meta?: InteractGuestStateMeta | null
    confirmed_count?: number
    final_ack?: boolean
    raw_rank?: number
    is_winner?: number
    winner_rank?: number
    winner_rank_no?: number
    claim_code?: string
    prize_name?: string
    prize_verified?: boolean
    already_won_before?: boolean
    cache_missing?: boolean
    hydrated?: boolean
    result_status?: string
    server_now_ms?: number
    [key: string]: unknown
}

export interface InteractTeamStaffItem {
    staff_id: number
    name: string
    avatar: string
    category_name: string
    list_intro: string
}

export interface InteractTeamCardResult {
    config_id: number
    staff_list: InteractTeamStaffItem[]
    memorial_available: boolean
    memorial_share_token: string
}

export interface InteractGuestVoucherItem {
    record_id: number
    round_id: number
    round_no: number
    round_title: string
    game_type: InteractGameType | string
    prize_name: string
    winner_rank_no: number
    claim_code: string
    prize_verified: boolean
    prize_verified_at: number
    created_at: number
}

export interface InteractGuestRoundWinnerItem {
    guest_key: string
    display_nickname: string
    display_avatar: string
    winner_rank_no: number
    score: number
    prize_name: string
    is_me: boolean
}

export interface InteractGuestRoundHistoryItem {
    round_id: number
    round_no: number
    title: string
    game_type: InteractGameType | string
    status: string
    prize_name: string
    winner_limit: number
    winner_count: number
    my_won: boolean
    my_claim_code: string
    my_prize_verified: boolean
    winners: InteractGuestRoundWinnerItem[]
}

export interface InteractGuestHistoryResult {
    config_id: number
    is_rehearsal: number
    my_vouchers: InteractGuestVoucherItem[]
    rounds: InteractGuestRoundHistoryItem[]
}

export interface InteractGuestMyRoomItem {
    config_id: number
    order_id: number
    title: string
    wedding_date: string
    venue: string
    current_mode: string
    is_rehearsal: number
    is_my_wedding: boolean
    won_count: number
    round_count: number
    last_active_time: number
}

export interface InteractGuestMyRoomsResult {
    rooms: InteractGuestMyRoomItem[]
}

/** 非热路径 MySQL 宾客接口：免强制登录，但已登录时透传平台 token 以便归属 user_id */
const GUEST_BASE = {
    auth: false
} as const

/** 0-SQL 热路径宾客接口：跳过平台 token 注入，避免触发 UserTokenCache 查库 */
const GUEST_HOT_PATH = {
    auth: false,
    skipToken: true
} as const

/** @endpoint wedding_interact.guestAuth */
export function interactGuestAuth(data: {
    config_id?: number
    order_id?: number
    code: string
}): Promise<InteractGuestAuthResult> {
    return request.post<InteractGuestAuthResult>('/wedding_interact/guestAuth', data, {
        ...GUEST_BASE,
        silent: true
    })
}

/** @endpoint wedding_interact.guestJoin */
export function interactGuestJoin(
    ticket: string,
    data: { round_id?: number; nickname?: string; table_no?: number }
): Promise<InteractGuestJoinResult> {
    return request.post<InteractGuestJoinResult>('/wedding_interact/guestJoin', data, {
        ...GUEST_BASE,
        header: { 'X-Interact-Ticket': ticket },
        silent: true
    })
}

/** @endpoint wedding_interact.guestUploadAvatar */
export function interactGuestUploadAvatar(
    ticket: string,
    filePath: string
): Promise<InteractGuestAvatarUploadResult> {
    return request.upload<InteractGuestAvatarUploadResult>({
        url: '/wedding_interact/guestUploadAvatar',
        filePath,
        name: 'file',
        auth: false,
        header: { 'X-Interact-Ticket': ticket },
        silent: true
    })
}

/** @endpoint wedding_interact.guestUploadBlessingImage */
export function interactGuestUploadBlessingImage(
    ticket: string,
    filePath: string
): Promise<InteractGuestBlessingImageUploadResult> {
    return request.upload<InteractGuestBlessingImageUploadResult>({
        url: '/wedding_interact/guestUploadBlessingImage',
        filePath,
        name: 'file',
        auth: false,
        header: { 'X-Interact-Ticket': ticket },
        silent: true
    })
}

/** @endpoint wedding_interact.guestState */
export function interactGuestState(ticket: string): Promise<InteractGuestStateResult> {
    return request.get<InteractGuestStateResult>('/wedding_interact/guestState', undefined, {
        ...GUEST_HOT_PATH,
        header: { 'X-Interact-Ticket': ticket },
        dedupe: false,
        retry: 0,
        silent: true
    })
}

/** @endpoint wedding_interact.guestReport */
export function interactGuestReport<T = any>(config: RequestConfig): Promise<T> {
    return request.raw<T>(config)
}

/** @endpoint wedding_interact.guestGameAction */
export function interactGuestGameAction<T = Record<string, any>>(
    ticket: string,
    data: Record<string, unknown>,
    options: { timeout?: number } = {}
): Promise<T> {
    return request.post<T>('/wedding_interact/guestGameAction', data, {
        ...GUEST_HOT_PATH,
        header: { 'X-Interact-Ticket': ticket },
        dedupe: false,
        retry: 0,
        silent: true,
        ...(options.timeout ? { timeout: options.timeout } : {})
    })
}

/** @endpoint wedding_interact.guestFunnel */
export function interactGuestFunnel(
    ticket: string,
    event: 'card_click' | 'staff_view' | 'schedule_query'
): Promise<{ ok: boolean }> {
    return request.post<{ ok: boolean }>(
        '/wedding_interact/guestFunnel',
        { event },
        {
            ...GUEST_BASE,
            header: { 'X-Interact-Ticket': ticket },
            silent: true
        }
    )
}

const INTERACT_FUNNEL_CTX_KEY = 'wedding_interact_funnel_ctx_v1'
const INTERACT_FUNNEL_TTL_MS = 30 * 60 * 1000
const reportedScheduleConfigs = new Set<number>()

interface StoredInteractFunnelCtx {
    ticket: string
    configId: number
    expiresAt: number
    scheduleReported?: boolean
}

export function rememberInteractFunnelContext(
    ticket: string,
    configId: number,
    isRehearsal: boolean
): void {
    if (isRehearsal) return
    const cleanTicket = String(ticket || '').trim()
    const cid = Number(configId || 0)
    if (!cleanTicket || cid <= 0) return
    try {
        if (typeof uni === 'undefined' || typeof uni.setStorageSync !== 'function') return
        const existing = uni.getStorageSync(INTERACT_FUNNEL_CTX_KEY) as StoredInteractFunnelCtx | null
        const alreadyReported = Boolean(
            existing && Number(existing.configId) === cid && existing.scheduleReported
        )
        uni.setStorageSync(INTERACT_FUNNEL_CTX_KEY, {
            ticket: cleanTicket,
            configId: cid,
            expiresAt: Date.now() + INTERACT_FUNNEL_TTL_MS,
            scheduleReported: alreadyReported
        } as StoredInteractFunnelCtx)
    } catch {
        // ignore storage errors
    }
}

export async function reportInteractScheduleQueryOnce(): Promise<void> {
    try {
        if (typeof uni === 'undefined' || typeof uni.getStorageSync !== 'function') return
        const ctx = uni.getStorageSync(INTERACT_FUNNEL_CTX_KEY) as StoredInteractFunnelCtx | null
        if (!ctx || !ctx.ticket || Number(ctx.configId) <= 0) return
        if (Date.now() > Number(ctx.expiresAt || 0)) {
            try {
                uni.removeStorageSync?.(INTERACT_FUNNEL_CTX_KEY)
            } catch {
                // ignore
            }
            return
        }
        const cid = Number(ctx.configId)
        if (ctx.scheduleReported || reportedScheduleConfigs.has(cid)) return
        reportedScheduleConfigs.add(cid)
        try {
            await interactGuestFunnel(ctx.ticket, 'schedule_query')
            uni.setStorageSync(INTERACT_FUNNEL_CTX_KEY, { ...ctx, scheduleReported: true })
        } catch {
            reportedScheduleConfigs.delete(cid)
        }
    } catch {
        // 归因上报失败静默忽略，绝不影响查档期主流程
    }
}

/** @endpoint wedding_interact.guestTeamCard */
export function interactGuestTeamCard(
    ticket: string,
    params: { config_id?: number } = {}
): Promise<InteractTeamCardResult> {
    return request.get<InteractTeamCardResult>('/wedding_interact/guestTeamCard', params, {
        ...GUEST_BASE,
        header: { 'X-Interact-Ticket': ticket },
        silent: true
    })
}

/** @endpoint wedding_interact.guestHistory */
export function interactGuestHistory(ticket: string): Promise<InteractGuestHistoryResult> {
    return request.get<InteractGuestHistoryResult>('/wedding_interact/guestHistory', undefined, {
        ...GUEST_HOT_PATH,
        header: { 'X-Interact-Ticket': ticket },
        silent: true
    })
}

/** @endpoint wedding_interact.guestMyRooms */
export function interactGuestMyRooms(): Promise<InteractGuestMyRoomsResult> {
    return request.get<InteractGuestMyRoomsResult>('/wedding_interact/guestMyRooms', undefined, {
        ...GUEST_BASE,
        silent: true
    })
}

// ----------------------------------------------------------------------
// 服务人员移动端「现场互动控制台」（登录态 + 订单铁三角权限透传）
// ----------------------------------------------------------------------

export interface InteractConfigDto {
    id: number
    order_id: number
    workspace_id: number
    enabled: number
    current_mode: 'live' | 'rehearsal' | string
    skin_theme: InteractSkinTheme | string
    led_safe_margin_pct: number
    join_mode: InteractJoinMode | string
    max_players: number
    live_active_round_id?: number
    live_active_run_instance_id?: string
    live_last_finished_round_id?: number
    live_screen_scene?: string
    live_status?: string
    live_state_rev?: number
    rehearsal_active_round_id?: number
    rehearsal_active_run_instance_id?: string
    rehearsal_last_finished_round_id?: number
    rehearsal_screen_scene?: string
    rehearsal_status?: string
    rehearsal_state_rev?: number
    [key: string]: unknown
}

export interface InteractRoundDto {
    id: number
    config_id: number
    is_rehearsal: number
    round_no: number
    title: string
    game_type?: InteractGameType | string
    game_config?: Record<string, unknown>
    game_config_json?: string
    duration_sec: number
    winner_limit: number
    allow_repeat_winner: number
    prize_name: string
    status: 'waiting' | 'running' | 'finished' | 'cancelled' | string
    [key: string]: unknown
}

export interface InteractWorkspaceSummaryDto {
    workspace_id: number
    order_id: number
    order_sn: string
    groom_name: string
    bride_name: string
    service_date: string
    service_address: string
    pad_console_code: string
    pad_console_expire_at?: number
    pad_console_active?: boolean
}

export interface InteractScreenUrlsDto {
    console: string
    main: string
    mirror: string
    qr: string
}

export interface InteractStaffBootResult {
    config: InteractConfigDto
    workspace_summary: InteractWorkspaceSummaryDto
    ws_url: string
    live_rounds: InteractRoundDto[]
    rehearsal_rounds: InteractRoundDto[]
    guest_count_live: number
    guest_count_rehearsal: number
    global_max_active_players: number
    guest_entry_page: string
    guest_entry_scene: string
    slave_screen_tokens?: { main: string; mirror: string; qr: string }
    screen_urls?: InteractScreenUrlsDto
    screen_ws_ticket?: string
}

export interface InteractTopItemDto {
    guest_key?: string
    seq_no?: number
    openid?: string
    score: number
    rank: number
    display_nickname?: string
    display_avatar?: string
}

export interface InteractStaffStateResult {
    phase?: string
    status?: string
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    joined_count?: number
    online_guests?: number
    game_type?: InteractGameType | string
    game_config?: Record<string, unknown>
    game_state?: Record<string, unknown> | null
    meta?: InteractGuestStateMeta | null
    top?: InteractTopItemDto[]
    final_snapshot?: {
        top10?: InteractTopItemDto[]
        winners?: InteractTopItemDto[]
        [key: string]: unknown
    } | null
    server_now_ms?: number
    [key: string]: unknown
}

export interface InteractRecordItemDto {
    id: number
    config_id: number
    round_id: number
    is_rehearsal: number
    guest_key?: string
    openid?: string
    final_count: number
    raw_rank_no: number
    is_winner: number
    winner_rank_no: number
    claim_code: string
    prize_status: number
    verified_at?: number
    score?: number
    game_type?: InteractGameType | string
    round_title?: string
    prize_name?: string
    detail?: Record<string, unknown> | null
    guest?: {
        display_nickname?: string
        display_avatar?: string
        [key: string]: unknown
    } | null
    [key: string]: unknown
}

export interface InteractRecordsResult {
    total: number
    page: number
    limit: number
    lists: InteractRecordItemDto[]
}

export interface InteractVerifyPrizeResult {
    ok: boolean
    code?: string
    message?: string
    record?: InteractRecordItemDto | null
    guest?: Record<string, any> | null
    prize_name?: string
    round_title?: string
}

export interface InteractQrcodeResult {
    ok: boolean
    url: string
    relative_path?: string
    page?: string
    scene?: string
    env_version?: string
    source?: string
    reason?: string
}

export interface InteractPrecheckItemDto {
    key: string
    label: string
    ok: boolean
    detail: string
}

export interface InteractPrecheckResult {
    ready: boolean
    current_mode: string
    items: InteractPrecheckItemDto[]
    checked_at: number
}

const STAFF_AUTH = {
    auth: true,
    silent: true
} as const

/** @endpoint wedding_interact.staffBoot */
export function interactStaffBoot(params: {
    order_id: number
}): Promise<InteractStaffBootResult> {
    return request.get<InteractStaffBootResult>('/wedding_interact/staffBoot', params, {
        ...STAFF_AUTH
    })
}

/** @endpoint wedding_interact.staffState */
export function interactStaffState(params: {
    order_id: number
    limit?: number
}): Promise<InteractStaffStateResult> {
    return request.get<InteractStaffStateResult>('/wedding_interact/staffState', params, {
        ...STAFF_AUTH,
        dedupe: false,
        retry: 0
    })
}

/** @endpoint wedding_interact.staffControl */
export function interactStaffControl(data: {
    order_id: number
    action:
        | 'start'
        | 'cancel_countdown'
        | 'early_stop'
        | 'cancel'
        | 'switch_scene'
        | 'switch_round'
        | 'draw_start'
        | 'draw_pick'
        | 'draw_open_box'
        | 'rps_start'
        | 'rps_next_sub'
        | 'rps_host_move'
        | 'blessing_hide'
        | 'blessing_draw_winners'
        | string
    round_id?: number
    expected_state_rev?: number
    screen_scene?: string
    reason?: string
    is_rehearsal?: 0 | 1
    box_index?: number
    move?: RpsMove | 'random' | string
    blessing_id?: number
    game_type?: InteractGameType | string
    game_action?: string
    [key: string]: unknown
}): Promise<{ ok?: boolean; [key: string]: unknown }> {
    return request.post<{ ok?: boolean; [key: string]: unknown }>(
        '/wedding_interact/staffControl',
        data,
        {
            ...STAFF_AUTH,
            dedupe: false
        }
    )
}

/** @endpoint wedding_interact.staffSettle */
export function interactStaffSettle(data: {
    order_id: number
    round_id?: number
    is_rehearsal?: 0 | 1
}): Promise<{ ok?: boolean; [key: string]: unknown }> {
    return request.post<{ ok?: boolean; [key: string]: unknown }>(
        '/wedding_interact/staffSettle',
        data,
        {
            ...STAFF_AUTH,
            dedupe: false
        }
    )
}

/** @endpoint wedding_interact.staffVerifyPrize */
export function interactStaffVerifyPrize(data: {
    order_id: number
    claim_code: string
}): Promise<InteractVerifyPrizeResult> {
    return request.post<InteractVerifyPrizeResult>('/wedding_interact/staffVerifyPrize', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_interact.staffRecords */
export function interactStaffRecords(params: {
    order_id: number
    is_rehearsal?: 0 | 1
    round_id?: number
    is_winner?: 0 | 1
    claim_code?: string
    page?: number
    limit?: number
}): Promise<InteractRecordsResult> {
    return request.get<InteractRecordsResult>('/wedding_interact/staffRecords', params, {
        ...STAFF_AUTH,
        dedupe: false,
        retry: 0
    })
}

/** @endpoint wedding_interact.staffSwitchMode */
export function interactStaffSwitchMode(data: {
    order_id: number
    mode: 'live' | 'rehearsal'
}): Promise<{ current_mode?: string; config?: InteractConfigDto }> {
    return request.post<{ current_mode?: string; config?: InteractConfigDto }>(
        '/wedding_interact/staffSwitchMode',
        data,
        {
            ...STAFF_AUTH,
            dedupe: false
        }
    )
}

/** @endpoint wedding_interact.staffClearRehearsal */
export function interactStaffClearRehearsal(data: {
    order_id: number
}): Promise<{ ok?: boolean; config_id?: number }> {
    return request.post<{ ok?: boolean; config_id?: number }>(
        '/wedding_interact/staffClearRehearsal',
        data,
        {
            ...STAFF_AUTH,
            dedupe: false
        }
    )
}

/** @endpoint wedding_interact.staffSaveConfig */
export function interactStaffSaveConfig(data: {
    order_id: number
    enabled?: 0 | 1
    skin_theme?: string
    join_mode?: string
    max_players?: number
    screen_scene?: string
}): Promise<InteractConfigDto> {
    return request.post<InteractConfigDto>('/wedding_interact/staffSaveConfig', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_interact.staffSaveRound */
export function interactStaffSaveRound(data: {
    order_id: number
    id?: number
    is_rehearsal?: 0 | 1
    title?: string
    game_type?: InteractGameType | string
    game_config?: Record<string, unknown>
    duration_sec?: number
    winner_limit?: number
    allow_repeat_winner?: 0 | 1
    prize_name?: string
}): Promise<InteractRoundDto> {
    return request.post<InteractRoundDto>('/wedding_interact/staffSaveRound', {
        ...data, game_config: { ...data.game_config, rules_version: 12 }
    }, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_interact.staffDeleteRound */
export function interactStaffDeleteRound(data: {
    order_id: number
    round_id: number
}): Promise<{ ok?: boolean; deleted_id?: number; rounds?: InteractRoundDto[]; [key: string]: unknown }> {
    return request.post<{
        ok?: boolean
        deleted_id?: number
        rounds?: InteractRoundDto[]
        [key: string]: unknown
    }>('/wedding_interact/staffDeleteRound', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_interact.staffQrcode */
export function interactStaffQrcode(params: {
    order_id: number
    refresh?: 0 | 1
}): Promise<InteractQrcodeResult> {
    return request.get<InteractQrcodeResult>('/wedding_interact/staffQrcode', params, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_interact.staffPrecheck */
export function interactStaffPrecheck(params: {
    order_id: number
}): Promise<InteractPrecheckResult> {
    return request.get<InteractPrecheckResult>('/wedding_interact/staffPrecheck', params, {
        ...STAFF_AUTH,
        dedupe: false,
        retry: 0
    })
}

/** @endpoint wedding_interact.staffBlessings */
export function interactStaffBlessings(params: {
    order_id: number
    is_rehearsal?: 0 | 1
    round_id?: number
    include_all?: 0 | 1
    limit?: number
}): Promise<InteractBlessingsResult> {
    return request.get<InteractBlessingsResult>('/wedding_interact/staffBlessings', params, {
        ...STAFF_AUTH,
        dedupe: false,
        retry: 0
    })
}
