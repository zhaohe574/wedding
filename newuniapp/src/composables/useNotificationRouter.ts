/**
 * 消息跳转路由表 —— 唯一来源。
 *
 * 老端把 20+ 条 target_type → 路径的映射硬编码在 notification/index.vue 里，
 * 新增类型必漏。这里集中一张表，未知类型走兜底并上报。
 */
import { toast } from '@/composables/useToast'

import { navigate } from '@/utils/link'
import { report } from '@/platform/report'
import { notificationAliases, type NotificationTarget } from '@shared/contracts'

export interface NotificationLike {
    id?: number
    notify_type?: number
    target_type?: string
    target_id?: number
    audience?: string
    refund_order_id?: number
    params?: Record<string, any>
}

/** 通知类型（与后端 Notification::TYPE_* 对齐） */
export const NotifyType = {
    SYSTEM: 1,
    ORDER: 2,
    INTERACT: 3,
    ACTIVITY: 4
} as const

const routes: Record<NotificationTarget, string> = {
    order: '/packages/pkg-order/pages/detail/detail',
    staff_order: '/packages/pkg-staff/pages/order-detail/order-detail',
    change: '/packages/pkg-service/pages/change/detail',
    pause: '/packages/pkg-service/pages/change/detail',
    ticket: '/packages/pkg-service/pages/aftersale/ticket-detail',
    questionnaire: '/packages/pkg-service/pages/questionnaire/detail',
    complaint: '/packages/pkg-service/pages/aftersale/complaint-detail',
    callback: '/packages/pkg-service/pages/aftersale/callback-detail',
    dynamic: '/packages/pkg-catalog/pages/feed-detail/feed-detail',
    activity: '/packages/pkg-catalog/pages/feed-detail/feed-detail',
    article: '/packages/pkg-catalog/pages/article-detail/article-detail',
    staff: '/packages/pkg-catalog/pages/staff-detail/staff-detail',
    activity_registration: '/packages/pkg-user/pages/activity/activity',
    review_list: '/packages/pkg-order/pages/review/list',
    waitlist: '/packages/pkg-order/pages/waitlist/waitlist',
    staff_settlement: '/packages/pkg-staff/pages/settlement-list/settlement-list',
    staff_work: '/packages/pkg-staff/pages/work-list/work-list',
    staff_certificate: '/packages/pkg-staff/pages/certificate-list/certificate-list',
    staff_dynamic: '/packages/pkg-staff/pages/dynamic-list/dynamic-list',
    staff_schedule: '/packages/pkg-staff/pages/schedule/schedule',
    staff_order_list: '/packages/pkg-staff/pages/order-list/order-list',
    refund: '/packages/pkg-order/pages/detail/detail',
    wedding_invite: '/packages/pkg-wedding/pages/claim/claim',
    wedding_claim: '/packages/pkg-wedding/pages/claim/claim',
    my_funding: '/packages/pkg-user/pages/funding/funding',
    refund_objection: '/packages/pkg-order/pages/detail/detail',
    relation_verify: '/pages/user/user'
}

const fallback: Partial<Record<NotificationTarget, string>> = {
    order: '/pages/order/order', refund: '/pages/order/order', staff_order: routes.staff_order_list,
    change: '/packages/pkg-service/pages/change/list', pause: '/packages/pkg-service/pages/change/list',
    ticket: '/packages/pkg-service/pages/aftersale/ticket-list',
    complaint: '/packages/pkg-service/pages/aftersale/complaint-list',
    callback: '/packages/pkg-service/pages/aftersale/callback-list',
    staff: '/packages/pkg-catalog/pages/staff-list/staff-list',
    dynamic: '/pages/feed/feed', activity: '/pages/feed/feed',
    wedding_invite: '/packages/pkg-wedding/pages/claim/claim',
    wedding_claim: '/packages/pkg-wedding/pages/claim/claim',
    my_funding: '/packages/pkg-user/pages/funding/funding',
    refund_objection: '/packages/pkg-user/pages/funding/funding',
    relation_verify: '/pages/user/user'
}

export function notificationRoute(item: NotificationLike) {
    const raw = String(item.target_type || '').trim()
    const alias = Object.prototype.hasOwnProperty.call(notificationAliases, raw)
        ? notificationAliases[raw as keyof typeof notificationAliases] : raw
    if (!Object.prototype.hasOwnProperty.call(routes, alias)) return null
    let key = alias as NotificationTarget
    if (key === 'wedding_invite' || key === 'wedding_claim') {
        const inviteCode = String(item.params?.invite_code || '').trim()
        return inviteCode ? { path: routes[key], query: { code: inviteCode } } : { path: routes[key] }
    }
    if (key === 'my_funding' || key === 'relation_verify') {
        return { path: routes[key] }
    }
    const rawId = key === 'refund' || key === 'refund_objection'
        ? (item.refund_order_id || item.params?.order_id)
        : item.target_id
    const id = /^[1-9]\d*$/.test(String(rawId)) ? Number(rawId) : 0
    if ((key === 'order' || key === 'refund') && item.audience === 'staff') key = 'staff_order'
    if (key === 'change' && item.params?.type === 'pause') key = 'pause'
    if (!Number.isSafeInteger(id) || id <= 0) {
        if (['questionnaire', 'article'].includes(key)) return null
        return { path: fallback[key] || routes[key] }
    }
    const query: Record<string, string | number> = { id }
    if (key === 'pause' || key === 'change') query.type = key
    if (key === 'review_list' && item.audience === 'staff') query.audience = 'staff'
    return { path: routes[key], query }
}

export function resolveNotificationRoute(item: NotificationLike, inDetail = false) {
    const route = notificationRoute(item)
    if (route) return navigate(route)
    if (!inDetail && item.id) navigate({ path: '/pages/message/detail', query: { id: item.id } })
    report('page_error', { message: '失效消息目标', extra: { target_type: item.target_type } })
    toast.error('该消息的关联入口已失效')
}
