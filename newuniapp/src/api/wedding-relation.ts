import request from '@/request'
import type {
    MyFundingResponseDto,
    RefundObjectionDto,
    RefundPreviewDto,
    UnbindImpactDto,
    WeddingInvitationPreviewDto,
    WeddingSummaryDto
} from '@shared/contracts'

export interface WeddingSummaryResponse {
    active_wedding: WeddingSummaryDto | null
    weddings: WeddingSummaryDto[]
    funding_summary: {
        order_count: number
        total_paid_amount: number | string
        total_refunded_amount: number | string
        active_refund_count: number
    }
}

export interface CreateInvitePayload {
    wedding_id?: number
    order_id?: number
    invite_kind?: 'partner' | 'dual_claim' | 'admin_invite'
    my_role?: 'groom' | 'bride' | ''
    target_role?: 'groom' | 'bride' | 'any'
    expected_mobile?: string
    expected_name?: string
    force_new?: boolean
}

export interface CreateInviteResult {
    invite_code: string
    invite_kind: string
    target_role: string
    status: string
    expire_time: number
    wedding_id: number
    reused?: boolean
}

/** 婚礼总览与出资摘要 @endpoint wedding.summary */
export function getWeddingSummary() {
    return request.get<WeddingSummaryResponse>('/wedding/summary', {}, { auth: true, silent: true })
}

/** 发起伴侣邀请 / 代办转交认领卡 @endpoint wedding.invite */
export function createWeddingInvite(data: CreateInvitePayload) {
    return request.post<CreateInviteResult>('/wedding/invite', data, {
        auth: true,
        dedupe: false,
        loading: true
    })
}

/** 邀请卡脱敏预览（允许游客查看） @endpoint wedding.invitePreview */
export function previewWeddingInvite(code: string) {
    return request.get<WeddingInvitationPreviewDto>(
        '/wedding/invitePreview',
        { code },
        { auth: false, silent: true }
    )
}

/** 本人确认加入婚礼 / 认领席位 @endpoint wedding.acceptInvite */
export function acceptWeddingInvite(data: {
    code: string
    seat_role: 'groom' | 'bride'
    display_name?: string
    contact_mobile?: string
}) {
    return request.post<{ wedding: WeddingSummaryDto; handover_done?: boolean }>(
        '/wedding/acceptInvite',
        data,
        { auth: true, dedupe: false, loading: true }
    )
}

/** 拒绝婚礼邀请 @endpoint wedding.rejectInvite */
export function rejectWeddingInvite(code: string) {
    return request.post<null>('/wedding/rejectInvite', { code }, { auth: true, loading: true })
}

/** 撤销待确认邀请 @endpoint wedding.revokeInvite */
export function revokeWeddingInvite(code: string) {
    return request.post<null>('/wedding/revokeInvite', { code }, { auth: true, loading: true })
}

/** 解除关系影响预览（8.3 逐场出资保护告知） @endpoint wedding.unbindPreview */
export function getUnbindPreview(weddingId?: number) {
    return request.get<UnbindImpactDto>(
        '/wedding/unbindPreview',
        weddingId ? { wedding_id: weddingId } : {},
        { auth: true, silent: true }
    )
}

/** 解除伴侣关系或退出单场婚礼 @endpoint wedding.unbind */
export function unbindWedding(data: {
    mode: 'relationship' | 'wedding_member'
    wedding_id?: number
    reason?: string
}) {
    return request.post<null>('/wedding/unbind', data, { auth: true, dedupe: false, loading: true })
}

/** 切换主联系人 @endpoint wedding.setPrimaryContact */
export function setWeddingPrimaryContact(data: { wedding_id: number; member_id: number }) {
    return request.post<WeddingSummaryDto>('/wedding/setPrimaryContact', data, {
        auth: true,
        loading: true
    })
}

/** 更新本人婚礼显示名与业务联系方式 @endpoint wedding.updateContact */
export function updateWeddingContact(data: {
    wedding_id: number
    display_name?: string
    contact_mobile?: string
}) {
    return request.post<WeddingSummaryDto>('/wedding/updateContact', data, {
        auth: true,
        loading: true
    })
}

/** 我的出资列表（8.3 独立出资保护视图） @endpoint wedding.myFunding */
export function getMyFunding() {
    return request.get<MyFundingResponseDto>('/wedding/myFunding', {}, { auth: true, silent: true })
}

/** 5A 退款去向预览 @endpoint wedding.refundPreview */
export function getRefundPreview(orderId: number) {
    return request.get<RefundPreviewDto>(
        '/wedding/refundPreview',
        { order_id: orderId },
        { auth: true, silent: true }
    )
}

/** 5A 一键提出退款异议（立即单笔暂停） @endpoint wedding.refundObjection */
export function submitRefundObjection(data: {
    refund_id: number
    reason: string
    evidence_images?: string[]
}) {
    return request.post<RefundObjectionDto>('/wedding/refundObjection', data, {
        auth: true,
        dedupe: false,
        loading: true
    })
}

/** 查询退款异议详情 @endpoint wedding.refundObjectionDetail */
export function getRefundObjectionDetail(params: { refund_id?: number; id?: number }) {
    return request.get<RefundObjectionDto>('/wedding/refundObjectionDetail', params, {
        auth: true,
        silent: true
    })
}

/** 调整私密投诉的伴侣可见性 @endpoint wedding.shareComplaint */
export function shareComplaintWithPartner(data: { id: number; share_with_partner: 0 | 1 }) {
    return request.post<{ id: number; share_with_partner: number }>('/wedding/shareComplaint', data, {
        auth: true,
        loading: true
    })
}

/** 服务人员签发双人认领卡 @endpoint wedding.staffClaimCard */
export function issueStaffClaimCard(data: {
    order_id: number
    target_role?: 'groom' | 'bride' | 'any'
    expected_mobile?: string
    expected_name?: string
}) {
    return request.post<CreateInviteResult>('/wedding/staffClaimCard', data, {
        auth: true,
        dedupe: false,
        loading: true
    })
}
