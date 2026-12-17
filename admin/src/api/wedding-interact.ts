import request from '@/utils/request'

/** 现场互动·摇一摇房间配置 */
export interface WeddingInteractConfigDto {
    id: number
    wedding_id?: number
    workspace_id: number
    order_id: number
    game_type?: string
    enabled: 0 | 1
    skin_theme:
        | 'red_gold'
        | 'champagne_gold'
        | 'ivory_pearl'
        | 'starry_navy'
        | 'emerald_palace'
        | 'rose_velvet'
        | string
    bg_image_url?: string
    bg_opacity?: number
    led_safe_margin_pct: number
    join_mode: 'profile_first' | 'quick_join' | string
    max_players: number
    current_mode: 'live' | 'rehearsal' | string
    live_status?: string
    live_screen_scene?: string
    live_state_rev?: number
    rehearsal_status?: string
    rehearsal_screen_scene?: string
    rehearsal_state_rev?: number
    create_time?: number
    update_time?: number
    [key: string]: any
}

/** 现场互动轮次 */
export interface WeddingInteractRoundDto {
    id: number
    config_id?: number
    is_rehearsal: 0 | 1
    round_no: number
    title: string
    game_type?: string
    game_config?: Record<string, any>
    duration_sec: number
    winner_limit: number
    allow_repeat_winner: 0 | 1
    prize_name: string
    status: string
    joined_count?: number
    active_shaker_count?: number
    winner_count?: number
    create_time?: number
    update_time?: number
    [key: string]: any
}

/** 现场互动获客漏斗指标 */
export interface WeddingInteractFunnelDto {
    scan_count: number
    joined_count: number
    played_count: number
    card_click_count: number
    staff_view_count: number
    schedule_query_count: number
    registered_count: number
    booked_count: number
}

/** 现场互动房间详情 */
export interface WeddingInteractDetailResult {
    config: WeddingInteractConfigDto
    workspace_summary: {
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
        [key: string]: any
    }
    brand_showcase?: Record<string, any>
    ws_url: string
    live_rounds: WeddingInteractRoundDto[]
    rehearsal_rounds: WeddingInteractRoundDto[]
    guest_count_live: number
    guest_count_rehearsal: number
    global_max_active_players: number
    guest_entry_page: string
    guest_entry_scene: string
    slave_screen_tokens: {
        main: string
        mirror: string
        qr: string
    }
    screen_urls?: {
        console: string
        main: string
        mirror: string
        qr: string
    }
    screen_ws_ticket: string
    funnel: WeddingInteractFunnelDto
}

/** 互动成绩记录项 */
export interface WeddingInteractRecordItem {
    id: number
    round_id?: number
    round_title?: string
    game_type?: string
    prize_name?: string
    is_rehearsal: 0 | 1
    guest_key?: string
    openid?: string
    final_count?: number
    score?: number
    detail?: Record<string, any> | null
    raw_rank_no: number
    is_winner: 0 | 1
    winner_rank_no: number
    claim_code: string
    prize_status?: 0 | 1
    prize_verified_at?: number
    prize_verified_by_type?: string
    guest?: {
        display_nickname: string
        display_avatar: string
        seq_no: number
    } | null
}

/** 互动成绩记录分页结果 */
export interface WeddingInteractRecordsResult {
    total: number
    page: number
    limit: number
    lists: WeddingInteractRecordItem[]
}

/** 祝福弹幕记录项 */
export interface WeddingInteractBlessingItem {
    id: number
    config_id?: number
    is_rehearsal: 0 | 1
    round_id: number
    guest_key?: string
    seq_no?: number
    display_nickname: string
    display_avatar?: string
    content: string
    image_url?: string
    style_type?: string
    audit_status: 'approved' | 'pending' | 'rejected' | 'hidden' | string
    is_drawn_winner: 0 | 1
    create_time: number
}

/** 祝福弹幕记录列表结果 */
export interface WeddingInteractBlessingsResult {
    total: number
    lists: WeddingInteractBlessingItem[]
}

/** 领奖码核销结果 */
export interface WeddingInteractVerifyPrizeResult {
    ok: boolean
    code: string
    message?: string
    verified_at?: number
    verified_by_type?: string
    record?: any
    guest?: any
    prize_name?: string
    round_title?: string
}

/** 开赛前自检项 */
export interface WeddingInteractPrecheckItem {
    key: string
    label: string
    ok: boolean
    detail: string
}

/** 开赛前自检结果 */
export interface WeddingInteractPrecheckResult {
    ready: boolean
    current_mode: string
    items: WeddingInteractPrecheckItem[]
    checked_at: number
}

/** 宾客入场小程序码结果 */
export interface WeddingInteractQrcodeResult {
    ok: boolean
    url: string
    page: string
    scene: string
    env_version: string
    source: string
    reason: string
}

// 互动房间详情
export function weddingInteractDetail(params: { order_id: number }) {
    return request.get<WeddingInteractDetailResult>({
        url: '/ops.weddingInteract/detail',
        params
    })
}

export function weddingInteractUploadPhoto(orderId: number, file: File) {
    const data = new FormData()
    data.append('order_id', String(orderId))
    data.append('photo', file)
    return request.post<{ bg_image_url: string }>({
        url: '/ops.weddingInteract/saveConfig',
        headers: { 'Content-Type': 'multipart/form-data' },
        data
    })
}

// 保存互动配置
export function weddingInteractSaveConfig(params: {
    order_id: number
    enabled?: 0 | 1
    skin_theme?: string
    bg_opacity?: number
    bg_image?: string
    led_safe_margin_pct?: number
    join_mode?: string
    max_players?: number
    screen_scene?: string
}) {
    return request.post<WeddingInteractConfigDto>({
        url: '/ops.weddingInteract/saveConfig',
        params
    })
}

// 新增 / 编辑轮次
export function weddingInteractSaveRound(params: {
    order_id: number
    id?: number
    is_rehearsal: 0 | 1
    title: string
    game_type?: string
    game_config?: Record<string, any>
    duration_sec: number
    winner_limit: number
    allow_repeat_winner: 0 | 1
    prize_name: string
    round_no?: number
}) {
    return request.post<WeddingInteractRoundDto>({
        url: '/ops.weddingInteract/saveRound',
        params
    })
}

// 删除轮次
export function weddingInteractDeleteRound(params: { order_id: number; round_id: number }) {
    return request.post<{ ok: boolean; deleted_id: number; rounds?: WeddingInteractRoundDto[] }>({
        url: '/ops.weddingInteract/deleteRound',
        params
    })
}

// 调整轮次顺序
export function weddingInteractReorderRounds(params: {
    order_id: number
    is_rehearsal: 0 | 1
    round_ids: number[]
}) {
    return request.post<{ ok: boolean; rounds: WeddingInteractRoundDto[] }>({
        url: '/ops.weddingInteract/reorderRounds',
        params
    })
}

// 切换正式 / 彩排模式
export function weddingInteractSwitchMode(params: {
    order_id: number
    mode: 'live' | 'rehearsal'
}) {
    return request.post<{ current_mode: string; config: WeddingInteractConfigDto }>({
        url: '/ops.weddingInteract/switchMode',
        params
    })
}

// 清空彩排数据
export function weddingInteractClearRehearsal(params: { order_id: number }) {
    return request.post<{ ok: boolean; config_id: number }>({
        url: '/ops.weddingInteract/clearRehearsal',
        params
    })
}

// 成绩记录分页查询
export function weddingInteractRecords(params: {
    order_id: number
    is_rehearsal?: 0 | 1
    round_id?: number
    is_winner?: 0 | 1
    claim_code?: string
    page?: number
    limit?: number
}) {
    return request.get<WeddingInteractRecordsResult>({
        url: '/ops.weddingInteract/records',
        params
    })
}

// 祝福弹幕记录列表
export function weddingInteractBlessings(params: {
    order_id: number
    is_rehearsal?: 0 | 1
    round_id?: number
    include_all?: 0 | 1
    limit?: number
}) {
    return request.get<WeddingInteractBlessingsResult>({
        url: '/ops.weddingInteract/blessings',
        params
    })
}

// 隐藏撤回单条祝福弹幕
export function weddingInteractHideBlessing(params: {
    order_id: number
    blessing_id: number
    round_id?: number
    is_rehearsal?: 0 | 1
}) {
    return request.post<{
        ok: boolean
        code: string
        blessing_id: number
        audit_status: string
    }>({
        url: '/ops.weddingInteract/hideBlessing',
        params
    })
}

// 领奖码原子核销
export function weddingInteractVerifyPrize(params: {
    order_id: number
    claim_code: string
    is_rehearsal?: 0 | 1
}) {
    return request.post<WeddingInteractVerifyPrizeResult>({
        url: '/ops.weddingInteract/verifyPrize',
        params
    })
}

// 获客漏斗统计
export function weddingInteractFunnelStats(params: { order_id: number }) {
    return request.get<WeddingInteractFunnelDto>({
        url: '/ops.weddingInteract/funnelStats',
        params
    })
}

// 开赛前 6 项自检
export function weddingInteractPrecheck(params: { order_id: number }) {
    return request.get<WeddingInteractPrecheckResult>({
        url: '/ops.weddingInteract/precheck',
        params
    })
}

// 宾客入场小程序码
export function weddingInteractQrcode(params: { order_id: number; refresh?: 0 | 1 }) {
    return request.get<WeddingInteractQrcodeResult>({
        url: '/ops.weddingInteract/qrcode',
        params
    })
}
