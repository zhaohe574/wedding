import request from '@/utils/request'

// 婚礼档案列表
export function weddingLists(params?: any) {
    return request.get({ url: '/ops.wedding/lists', params })
}

// 婚礼档案详情（支持 id / wedding_id / order_id）
export function weddingDetail(params: { id?: number; wedding_id?: number; order_id?: number }) {
    return request.get({ url: '/ops.wedding/detail', params })
}

// 后台代发绑定 / 认领邀请
export function weddingCreateInvite(params: {
    wedding_id?: number
    order_id?: number
    invite_kind?: 'admin_invite' | 'dual_claim' | 'partner'
    target_role?: 'groom' | 'bride' | 'any'
    expected_name?: string
    expected_mobile?: string
    force_new?: boolean
}) {
    return request.post({ url: '/ops.wedding/createInvite', params })
}

// 后台可审计关系纠偏（冻结 / 解冻 / 强制解绑 / 解决冲突）
export function weddingCorrectRelation(params: {
    wedding_id: number
    action: 'freeze' | 'unfreeze' | 'force_unbind' | 'resolve_conflict' | 'grant_proxy_scope'
    reason: string
    member_id?: number
    invitation_id?: number
}) {
    return request.post({ url: '/ops.wedding/correctRelation', params })
}

// V11 第四期：统一审核中心六队列实时待办索引
export function weddingAuditSummary() {
    return request.get({ url: '/ops.wedding/auditSummary' })
}
