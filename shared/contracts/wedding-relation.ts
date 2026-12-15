import type { MoneyValue } from './core'

export type WeddingSeatRole = 'groom' | 'bride' | 'proxy'
export type WeddingBookingRole = '' | 'groom' | 'bride' | 'proxy'
export type WeddingMemberStatus =
    | 'placeholder'
    | 'invited'
    | 'joined'
    | 'handover_done'
    | 'disputed'
    | 'exited'

export type WeddingBindingStage =
    | 'solo'
    | 'invited'
    | 'bound'
    | 'proxy_pending'
    | 'proxy_partial'
    | 'disputed'
    | 'exited'

export type WeddingLifecycleStatus =
    | 'booking'
    | 'preparing'
    | 'wedding_day'
    | 'post_wedding'
    | 'closed'

export type WeddingInviteKind = 'partner' | 'dual_claim' | 'admin_invite'
export type WeddingInviteTargetRole = 'groom' | 'bride' | 'any'
export type WeddingInviteStatus =
    | 'sent'
    | 'opened'
    | 'accepted'
    | 'rejected'
    | 'revoked'
    | 'expired'
    | 'conflict'

export interface WeddingMemberDto {
    id: number
    wedding_id: number
    seat_role: WeddingSeatRole
    seat_role_label: string
    user_id: number
    member_status: WeddingMemberStatus
    display_name: string
    avatar: string
    contact_mobile: string
    masked_mobile: string
    is_primary_contact: boolean
    is_self: boolean
    joined_at: number
}

export interface WeddingOrderAccessDto {
    allowed: boolean
    scope: 'none' | 'member' | 'owner' | 'proxy_active' | 'proxy_retained' | 'payer_readonly'
    wedding_id: number
    seat_role: string
    can_view_order: boolean
    can_pay: boolean
    can_upload_voucher: boolean
    can_edit_prep: boolean
    can_high_risk: boolean
    can_review: boolean
    can_object_refund: boolean
    can_view_funding: boolean
    can_appeal: boolean
    is_disputed: boolean
    partner_user_id: number
}

export interface WeddingSummaryDto {
    id: number
    wedding_no: string
    title: string
    event_type: 'main' | 'return' | 'other'
    event_date: string
    days_remaining: number
    venue_name: string
    lifecycle_status: WeddingLifecycleStatus
    binding_stage: WeddingBindingStage
    binding_stage_text: string
    dispute_status: number
    dispute_reason: string
    my_seat_role: string
    my_member_status: string
    order_ids: number[]
    primary_order_id: number
    order_count: number
    groom: WeddingMemberDto | null
    bride: WeddingMemberDto | null
    proxy: WeddingMemberDto | null
    members: WeddingMemberDto[]
    pending_invitation_code: string
    can_invite_partner: boolean
    can_send_claim_card: boolean
    can_unbind: boolean
}

export interface WeddingInvitationPreviewDto {
    invite_code: string
    invite_kind: WeddingInviteKind
    target_role: WeddingInviteTargetRole
    status: WeddingInviteStatus
    status_text: string
    wedding_id: number
    wedding_title: string
    event_date: string
    venue_name: string
    inviter_name: string
    inviter_role_label: string
    available_roles: ('groom' | 'bride')[]
    occupied_roles: ('groom' | 'bride')[]
    requires_mobile_verify: boolean
    expected_mobile_masked: string
    is_proxy_handover: boolean
    expire_time: number
    already_joined: boolean
    my_seat_role: string
    conflict_reason: string
}

export interface UnbindWeddingImpactDto {
    wedding_id: number
    wedding_title: string
    event_date: string
    my_seat_role: string
    my_funded_amount: MoneyValue
    pending_refund_count: number
    order_count: number
    retains_funding_access: boolean
    summary_lines: string[]
}

export interface UnbindImpactDto {
    has_partner_relationship: boolean
    partner_name: string
    weddings: UnbindWeddingImpactDto[]
}

export interface RefundDestinationItem {
    payment_id: number
    payment_sn: string
    pay_way: number
    pay_way_desc: string
    amount: MoneyValue
    payer_user_id: number
    payer_name: string
    is_self_paid: boolean
    payer_verified: boolean
    destination_desc: string
}

export interface RefundPreviewDto {
    order_id: number
    order_sn: string
    order_title: string
    refundable_amount: MoneyValue
    has_non_self_payer: boolean
    has_unverified_payer: boolean
    destinations: RefundDestinationItem[]
    notify_partner: {
        user_id: number
        display_name: string
        seat_role_label: string
    } | null
    existing_refund_id: number
    existing_refund_status: number
}

export type RefundObjectionStatus =
    | 'pending'
    | 'verifying'
    | 'escalated'
    | 'resolved_resume'
    | 'resolved_reject'
    | 'cancelled'

export interface CsShiftConfigDto {
    enabled: number
    workdays: number[]
    shift_start: string
    shift_end: string
    holidays: string[]
    first_response_hours: number
    verify_hours: number
    supervisor_admin_ids: number[]
}

export interface RefundObjectionDto {
    id: number
    objection_sn: string
    refund_id: number
    order_id: number
    wedding_id: number
    user_id: number
    applicant_name: string
    status: RefundObjectionStatus
    status_text: string
    reason: string
    evidence_images: string[]
    submitted_at: number
    first_response_deadline: number
    verify_deadline: number
    first_responded_at: number
    resolved_at: number
    escalated_at: number
    is_overdue: boolean
    resolution_note: string
    shift_snapshot: CsShiftConfigDto | null
}

export interface OrderFundingSummaryDto {
    order_id: number
    order_sn: string
    service_date: string
    order_title: string
    access_scope: string
    order_status_desc: string
    fulfillment_text: string
    collection_text: string
    my_paid_amount: MoneyValue
    my_refunded_amount: MoneyValue
    my_refundable_amount: MoneyValue
    payments: Array<{
        id: number
        payment_sn: string
        pay_type: number
        pay_type_desc: string
        pay_way: number
        pay_way_desc: string
        pay_amount: MoneyValue
        refund_amount: MoneyValue
        pay_time: string
        payer_name: string
        payer_verified: boolean
    }>
    refunds: Array<{
        id: number
        refund_sn: string
        refund_amount: MoneyValue
        refund_status: number
        refund_status_desc: string
        objection_paused: boolean
        active_objection_id: number
        can_object: boolean
        create_time: string
    }>
}

export interface MyFundingResponseDto {
    total_paid_amount: MoneyValue
    total_refunded_amount: MoneyValue
    active_refund_count: number
    orders: OrderFundingSummaryDto[]
}

export interface DualReviewInfoDto {
    is_primary: boolean
    review_role_label: '主评分' | '补充印象'
    rule_notice: string
    can_edit_resubmit: boolean
}
