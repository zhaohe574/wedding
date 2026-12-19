// v2 聚合接口的响应 DTO。
//
// 这些接口解决的是「一个页面 5~8 次请求」的问题：
//   首页 4→1、人员详情 6→1、订单详情 5→1、我的 8→1。
//
// 字段命名以服务端返回为准；服务端未实现的字段一律标 optional，避免客户端假设。

import type { OrderStatus, OrderPayStatus, AfterSaleTicketStatus, QuestionnaireTaskStatus } from './generated/status'
import type { OrderTracks, MoneyValue } from './core'
import type { WeddingOrderAccessDto, WeddingSummaryDto } from './wedding-relation'

/** 统一分页响应（v2 接口） */
export interface Paged<T> {
    list: T[]
    total: number
    page: number
    page_size: number
    has_more: boolean
}

/**
 * 订单可执行动作矩阵 —— 由服务端计算，客户端只渲染。
 *
 * 只保留小程序真正有 UI 出口的 5 项。其余 6 项（confirm_complete / apply_refund /
 * delete / review / fill_questionnaire / upload_voucher）已于 2026-11 决策移除：
 * 评价与问卷改由「我的 → 待处理」与消息路由进入；退款、删单、凭证上传、确认完成不在小程序提供。
 * 服务端若仍下发多余字段，客户端忽略即可。
 */
export interface OrderActions {
    pay: boolean
    cancel: boolean
    change_date: boolean
    pause: boolean
    contact_advisor: boolean
}

export type OrderActionKey = keyof OrderActions

/** 动作不可用时的原因说明，解决「按钮置灰但不知道为什么」 */
export type OrderActionReasons = Partial<Record<OrderActionKey, string>>

export interface UnreadSummary {
    total: number
    system: number
    order: number
    interact: number
}

export interface FeatureSwitch {
    staff_center: number
    staff_admin: number
    staff_tag_review_enabled: number
    mini_program_review_mode: number
    admin_dashboard: number
}

/**
 * 后台「网站信息 → 前台设置」下发的品牌字段（小程序名称 / 图标 / Slogan 的唯一真源）。
 * 后端已把无效值（空串、likeadmin 模板默认值、模板占位图标）归一成空串，
 * 前端按「空 = 未配置」处理，回落到本地缓存或 `BRAND_FALLBACK`。
 */
export interface WebsiteConfig {
    shop_name: string
    shop_logo: string
    shop_slogan?: string
    [key: string]: unknown
}

export interface HomeConfig {
    domain: string
    website: WebsiteConfig
    feature_switch: FeatureSwitch
    app_update?: {
        version: string
        force_update: number
        url?: string
        content?: string
    }
}

export interface StaffAdminBadgeItem {
    id: number
    name: string
    style_key: string
    icon_key?: string
}

export interface StaffTeamBadgeItem {
    team_id: number
    team_name: string
    short_name?: string
    display_name: string
    role: 'leader' | 'member'
    role_label: string
    label: string
    show_badge?: number
}

export interface StaffCard {
    id: number
    name: string
    avatar: string
    cover?: string
    rating?: number | string
    order_count?: number
    price?: MoneyValue
    tags?: string[]
    is_favorite?: number
    is_recommend?: number
    is_top?: number
    top_sort?: number
    rank?: string
    rank_name?: string
    admin_badges?: StaffAdminBadgeItem[]
    team_badge?: StaffTeamBadgeItem | null
}

export interface ArticleCard {
    id: number
    title: string
    desc?: string
    abstract?: string
    image?: string
    author?: string
    click?: number | string
    create_time?: string
}

/** GET /api/v2/home */
export interface HomeResponse {
    config: HomeConfig
    page: {
        data: string
        meta: string
    }
    staff_recommend: StaffCard[]
    article_latest: ArticleCard[]
    unread: UnreadSummary
    server_time: number
}

export interface PackageItem {
    id: number
    name: string
    price: MoneyValue
    origin_price?: MoneyValue
    addon_ids?: number[]
    desc?: string
}

export interface AddonItem {
    id: number
    name: string
    price: MoneyValue
    desc?: string
}

export interface StaffReviewStats {
    total: number
    good: number
    medium: number
    bad: number
    score?: number | string
}

export interface ReviewCard {
    id: number
    score: number
    content: string
    images?: string[]
    create_time?: string
    user?: {
        nickname: string
        avatar: string
    }
}

export interface AvailabilityInfo {
    date: string
    is_available: boolean
    message?: string
    calendar?: Record<string, unknown>
}

export interface RoleConfig {
    role_key: string
    label: string
    required: boolean
}

/** 服务人员详情页「当前日期有效订单」 */
export interface StaffActiveOrder {
    order_id: number
    order_sn: string
    order_status: number
    order_status_text: string
    service_date: string
    time_slot: number
    time_slot_text: string
    package_name: string
    staff_name: string
}

/** GET /api/v2/staff/:id */
export interface StaffDetailResponse {
    staff: StaffCard & {
        intro?: string
        service_desc?: string
        certificates?: Array<{ id: number; name: string; image?: string }>
        works_count?: number
    }
    packages: PackageItem[]
    addons: AddonItem[]
    works: Paged<{ id: number; title: string; cover: string }>
    review: {
        stats: StaffReviewStats
        list: ReviewCard[]
    }
    availability: AvailabilityInfo
    my_order?: StaffActiveOrder | null
    role_configs: RoleConfig[]
    banner: {
        small_height: number
        large_height: number
    }
}

export interface OrderItemCard {
    id: number
    item_type: number
    staff?: { id: number; name: string; avatar: string }
    package?: { id: number; name: string; price: MoneyValue }
    addons?: Array<{ id: number; name: string; price: MoneyValue }>
    subtotal: MoneyValue
}

export interface PaymentCard {
    id?: number
    payment_sn: string
    pay_amount: MoneyValue
    pay_status: number
    pay_time?: number | string
    pay_way?: number
}

export interface OrderLogItem {
    id: number
    content: string
    create_time: string
}

export interface OrderPayInfo {
    need_pay: string
    need_pay_amount: MoneyValue
    pay_remain_seconds: number
    current_pay_stage?: string
}

/** GET /api/v2/order/:id */
export interface OrderDetailResponse {
    order: Partial<OrderTracks> & {
        id: number
        order_sn: string
        order_status: OrderStatus
        order_status_desc: string
        pay_status: OrderPayStatus
        total_amount: MoneyValue
        pay_amount: MoneyValue
        paid_amount?: MoneyValue
        service_date?: string
        contact_name?: string
        contact_mobile?: string
        address?: string
        create_time: string
    }
    items: OrderItemCard[]
    payments: PaymentCard[]
    logs: OrderLogItem[]
    actions: OrderActions
    action_reasons: OrderActionReasons
    pending_review: { id: number; order_id: number } | null
    pending_questionnaire: {
        id: number
        title: string
        status: QuestionnaireTaskStatus
    } | null
    pay: OrderPayInfo
    offline: {
        enabled: boolean
        available: boolean
        contact: string
    }
    access?: WeddingOrderAccessDto
    wedding_summary?: WeddingSummaryDto | null
    refund_detail?: Record<string, any> | null
}

export interface OrderStats {
    pending_confirm: number
    pending_pay: number
    pending_service: number
    in_service: number
    completed: number
    refunding: number
    refunded?: number
    all?: number
}

export interface UserTodo {
    pending_review: number
    pending_questionnaire: number
    pending_questionnaire_id?: number
    pending_waitlist: number
    aftersale_unfinished: number
}

export type WeddingMilestoneKey = 'deposit' | 'questionnaire' | 'balance' | 'wedding_day' | 'completed'

export interface WeddingMilestone {
    key: WeddingMilestoneKey
    label: string
    done: boolean
    date_text: string
}

export interface WeddingProgress {
    percent: number
    done_count: number
    total_count: number
    current_key: string
    milestones: WeddingMilestone[]
}

export interface WeddingInfo {
    date: string
    days_remaining: number
    venue?: string
    order_sn?: string
    order_id?: number
    has_order?: boolean
    schedule_locked?: boolean
    progress?: WeddingProgress | null
    summary?: WeddingSummaryDto | null
    list?: WeddingSummaryDto[]
}

/** 个人中心资产计数（聚合失败时为 null，不伪造 0） */
export interface UserAssetCounts {
    favorite_count: number | null
    activity_count: number | null
}

/** 服务人员头部职业摘要（仅 is_staff=1 时有值） */
export interface StaffProfileBrief {
    staff_id?: number
    name: string
    category_name: string
}

/** 服务人员可操作待办摘要（仅 is_staff=1 且 staff_center 开关开启时有值） */
export interface StaffTodoSummary {
    pending_confirm_orders: number
    today_service_count: number
    pending_settlement_count: number
    pending_waitlist_count: number
    pending_followup_count: number
    total: number
}

/** GET /api/v2/me */
export interface MeResponse {
    user: {
        id: number
        nickname: string
        avatar: string
        mobile: string
        is_new_user: number
        sex?: number
        gender?: number
    }
    counts?: UserAssetCounts
    staff_profile?: StaffProfileBrief | null
    order_stats: OrderStats
    todo: UserTodo
    staff_todo?: StaffTodoSummary
    wedding: WeddingInfo
    funding?: {
        order_count: number
        total_paid_amount: MoneyValue
        active_refund_count: number
    }
    unread: UnreadSummary
    roles: {
        is_staff: number
        admin_dashboard_access: number
        activity_checkin_access?: number
    }
    feature_switch: FeatureSwitch
}

export interface QuoteSummary {
    service_amount: MoneyValue
    addon_amount: MoneyValue
    total_amount: MoneyValue
    pay_amount: MoneyValue
    deposit_amount: MoneyValue
    balance_amount: MoneyValue
    payment_mode: string
    payment_mode_desc: string
}

export interface PreviewValidation {
    code: string
    level: 'error' | 'warn'
    field?: string
    message: string
}

/** POST /api/v2/booking/preview */
export interface BookingPreviewResponse {
    quote: QuoteSummary
    items: OrderItemCard[]
    validations: PreviewValidation[]
    quote_hash: string
    expires_at: number
    contact_default: {
        name: string
        mobile: string
    }
}

/** 订单列表行（复用列表接口，但收敛状态分组） */
export interface OrderListItem extends Partial<OrderTracks> {
    id: number
    order_sn: string
    order_status: OrderStatus
    order_status_desc: string
    pay_status: OrderPayStatus
    total_amount: MoneyValue
    pay_amount: MoneyValue
    service_date?: string
    create_time: string
    items?: OrderItemCard[]
}

/** 售后工单行 */
export interface TicketListItem {
    id: number
    ticket_sn: string
    type: number
    status: AfterSaleTicketStatus
    status_desc: string
    content: string
    create_time: string
}
