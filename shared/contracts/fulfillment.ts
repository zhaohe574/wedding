import type { OrderItemStatus } from './generated/status'

export type ServiceAction = 'arrive' | 'start' | 'complete' | 'exception' | 'verify'

export interface ServiceCheckItem {
    id: number
    staff_name: string
    package_name: string
    mine: boolean
    arrived: boolean
    item_status: OrderItemStatus
    status_text: string
    actions: ServiceAction[]
}

export interface OrderExecution {
    version: string
    responsible: boolean
    can_start: boolean
    can_check: boolean
    can_complete: boolean
    blocked_reason: string
    balance_effect: string
    items: ServiceCheckItem[]
}

export interface OrderExecutionDetail {
    id: number
    order_sn: string
    execution?: OrderExecution
}

export interface OrderHandover {
    id: number
    execution_version: string
    handover_confirmed: 1
}

export interface WaitlistIntent {
    id: number
    invite?: 0 | 1
}

export interface WaitlistProgress {
    stage: 'waiting' | 'available' | 'notified' | 'pending_order' | 'ordered' | 'booked' | 'verify' | 'closed'
    stage_text: string
    order_id: number
    reserved_until: number
    has_reservation: boolean
}

export const notificationAliases = {
    order_detail: 'order', order_change: 'change', schedule_change: 'change',
    ticket_detail: 'ticket', aftersale: 'ticket', couple_questionnaire: 'questionnaire',
    review_detail: 'review_list', dynamic_detail: 'dynamic', staff_detail: 'staff',
    refund_apply: 'refund', settlement: 'staff_settlement'
} as const

export type NotificationTarget = typeof notificationAliases[keyof typeof notificationAliases]
    | 'staff_order' | 'pause' | 'complaint' | 'callback' | 'article' | 'activity' | 'activity_registration'
    | 'waitlist' | 'staff_order_list' | 'staff_schedule' | 'staff_dynamic' | 'staff_work' | 'staff_certificate'
    | 'wedding_invite' | 'wedding_claim' | 'my_funding' | 'refund_objection' | 'relation_verify'
