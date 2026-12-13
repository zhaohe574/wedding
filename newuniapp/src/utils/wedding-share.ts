import type { WeddingKinRole, WeddingSpeechRole } from '@shared/contracts'
import { resolveShareImage, sanitizeShareText } from '@/utils/share'

/**
 * 婚礼分享卡片统一出口（主包共享）。
 *
 * pkg-wedding 与 pkg-staff 都要转发同一批新人页面，但分包之间不能互相 import；
 * 路径拼装、标题口径与封面兜底集中放主包，两个分包只传上下文。
 *
 * query 规则：`token` 是新人免登录凭证，优先级最高 —— 有 token 时任何目标都必须
 * 带上它，不能退化成 `order_id`（接收方没有登录态会直接撞登录页）。
 * 只有 token 缺失、且确有 order_id 时，才给非 token 独占页回退 order_id。
 */

export type WeddingShareTarget =
    | 'couple_hub'
    | 'audio_rehearsal'
    | 'couple_timeline'
    | 'materials'
    | 'speech'
    | 'couple_meta'
    | 'kin_card'
    | 'speech_invite'
    | 'memorial_card'

export type WeddingKinSide = 'all' | 'groom' | 'bride'

export interface WeddingSharePayload {
    title: string
    path: string
    imageUrl?: string
}

export interface WeddingShareContext {
    token?: string
    orderId?: number
    groomName?: string
    brideName?: string
    coupleNames?: string
    coverUrl?: string
    imageUrls?: Array<string | null | undefined>
    kinRole?: WeddingKinRole
    kinSide?: WeddingKinSide
    speechRole?: WeddingSpeechRole
}

/** 亲友专属卡：与 couple-hub 的卡片口径保持一致 */
export const WEDDING_KIN_SHARE_OPTIONS: Array<{
    value: WeddingKinRole
    label: string
    mark: string
}> = [
    { value: 'parents', label: '父母大字卡', mark: '父' },
    { value: 'car_captain', label: '车队长导航卡', mark: '车' },
    { value: 'bridesmaid', label: '伴娘伴郎卡', mark: '伴' },
    { value: 'chief', label: '亲友总管卡', mark: '总' }
]

/** 邀请写致辞：角色与 shared 契约一一对应 */
export const WEDDING_SPEECH_SHARE_OPTIONS: Array<{
    value: WeddingSpeechRole
    label: string
}> = [
    { value: 'groom_vow', label: '新郎誓言' },
    { value: 'bride_vow', label: '新娘誓言' },
    { value: 'groom_parent', label: '男方父母致辞' },
    { value: 'bride_parent', label: '女方父母致辞' },
    { value: 'witness', label: '证婚人致辞' }
]

const KIN_ROLE_LABEL: Record<WeddingKinRole, string> = {
    parents: '父母大字卡',
    car_captain: '车队长导航卡',
    bridesmaid: '伴娘伴郎卡',
    chief: '亲友总管卡'
}

const SPEECH_ROLE_LABEL: Record<WeddingSpeechRole, string> = {
    groom_vow: '新郎誓言',
    bride_vow: '新娘誓言',
    groom_parent: '男方父母致辞',
    bride_parent: '女方父母致辞',
    witness: '证婚人致辞'
}

/** 从分享链接 / 页面路径里提取 token；decode 失败保留原值 */
export function extractWeddingTokenFromUrl(url?: string): string {
    const raw = String(url || '')
    if (!raw) return ''
    const matched = /[?&]token=([^&#]*)/.exec(raw)
    if (!matched) return ''
    const value = matched[1] || ''
    try {
        return decodeURIComponent(value).trim()
    } catch {
        return value.trim()
    }
}

/** 新人称谓：双方都有 → `groom & bride`；仅一方 → 该方；都空回退 fallback */
export function formatWeddingCoupleNames(
    groom?: string,
    bride?: string,
    fallback?: string
): string {
    const g = String(groom || '').trim()
    const b = String(bride || '').trim()
    if (g && b) return `${g} & ${b}`
    if (g) return g
    if (b) return b
    return String(fallback || '').trim()
}

/** 亲友卡标题：父母 / 伴娘伴郎按男女方分化，其余用默认角色名 */
export function kinRoleShareTitle(role: WeddingKinRole, side: WeddingKinSide = 'all'): string {
    if (role === 'parents') {
        if (side === 'groom') return '男方父母卡'
        if (side === 'bride') return '女方父母卡'
    }
    if (role === 'bridesmaid') {
        if (side === 'groom') return '伴郎团卡'
        if (side === 'bride') return '伴娘团卡'
    }
    return KIN_ROLE_LABEL[role] || '专属任务卡'
}

/**
 * 婚礼分享载荷。
 *
 * token 优先：`tk` 非空时所有目标都只带 token；仅当 tk 为空且 orderId > 0 时，
 * 才对非 token 独占页（亲友卡 / 致辞邀请）回退 order_id —— 这两页只认 token，
 * 缺 token 直接回首页，避免接收方打开空白页。
 */
export function buildWeddingSharePayload(
    target: WeddingShareTarget,
    ctx: WeddingShareContext
): WeddingSharePayload {
    const tk = String(ctx.token || '').trim()
    const orderId = Number(ctx.orderId || 0)
    const role: WeddingKinRole = ctx.kinRole || 'parents'
    const side: WeddingKinSide = ctx.kinSide || 'all'
    const speechRole: WeddingSpeechRole = ctx.speechRole || 'groom_vow'

    const names = formatWeddingCoupleNames(ctx.groomName, ctx.brideName, ctx.coupleNames)
    const prefix = names ? `${names}的` : ''
    const query = tk ? `token=${encodeURIComponent(tk)}` : orderId > 0 ? `order_id=${orderId}` : ''

    const withQuery = (base: string, qs: string): string => (qs ? `${base}?${qs}` : base)

    let title = ''
    let path = ''

    switch (target) {
        case 'couple_hub':
            title = `${prefix}专属备婚空间`
            path = withQuery('/packages/pkg-wedding/pages/couple-hub/couple-hub', query)
            break
        case 'audio_rehearsal':
            title = `${prefix}听觉彩排`
            path = withQuery(
                '/packages/pkg-wedding/pages/audio-rehearsal/audio-rehearsal',
                query
            )
            break
        case 'couple_timeline':
            title = `${prefix}婚礼时间轴`
            path = withQuery('/packages/pkg-wedding/pages/couple-timeline/couple-timeline', query)
            break
        case 'materials':
            title = `${prefix}备婚物资清单`
            path = withQuery(
                '/packages/pkg-wedding/pages/materials-speech/materials-speech',
                `tab=materials${query ? `&${query}` : ''}`
            )
            break
        case 'speech':
            title = `${prefix}致辞与誓言`
            path = withQuery(
                '/packages/pkg-wedding/pages/materials-speech/materials-speech',
                `tab=speech${query ? `&${query}` : ''}`
            )
            break
        case 'couple_meta':
            title = `${prefix}称呼与避讳`
            path = withQuery('/packages/pkg-wedding/pages/couple-meta/couple-meta', query)
            break
        case 'kin_card': {
            const kinTitle = kinRoleShareTitle(role, side)
            title = `${prefix}婚礼 · ${kinTitle}`
            path = tk
                ? `/packages/pkg-wedding/pages/kin-role-card/kin-role-card?token=${encodeURIComponent(
                      tk
                  )}&role=${role}${side !== 'all' ? `&side=${side}` : ''}`
                : '/pages/index/index'
            break
        }
        case 'speech_invite': {
            title = `${prefix}婚礼 · 邀请你写${SPEECH_ROLE_LABEL[speechRole] || '致辞'}`
            path = tk
                ? `/packages/pkg-wedding/pages/speech-invite/speech-invite?token=${encodeURIComponent(
                      tk
                  )}&role=${speechRole}`
                : '/pages/index/index'
            break
        }
        case 'memorial_card':
            title = `${prefix}声音纪念卡`
            path = withQuery('/packages/pkg-wedding/pages/memorial-card/memorial-card', query)
            break
        default:
            title = `${prefix}专属备婚空间`
            path = withQuery('/packages/pkg-wedding/pages/couple-hub/couple-hub', query)
            break
    }

    const imageUrl = resolveShareImage(
        [ctx.coverUrl, ...(ctx.imageUrls || [])],
        'appMessage'
    )

    return {
        title: sanitizeShareText(title, 34),
        path,
        imageUrl
    }
}

/** 订单详情 / 待支付催付卡片 */
export function buildOrderPaymentSharePayload(
    orderId: number,
    opts?: { customerName?: string; isUnpaid?: boolean; coverUrl?: string }
): WeddingSharePayload {
    const name = String(opts?.customerName || '').trim()
    const prefix = name ? `${name} · ` : ''
    const title = opts?.isUnpaid ? `${prefix}订单待支付，点击确认并付款` : `${prefix}婚礼服务订单详情`
    const imageUrl = resolveShareImage(opts?.coverUrl, 'appMessage')
    return {
        title: sanitizeShareText(title, 34),
        path: `/packages/pkg-order/pages/detail/detail?id=${Number(orderId || 0)}`,
        imageUrl
    }
}

/** 问卷填写卡片 */
export function buildQuestionnaireSharePayload(
    taskId: number,
    opts?: { customerName?: string; coverUrl?: string }
): WeddingSharePayload {
    const name = String(opts?.customerName || '').trim()
    const prefix = name ? `${name} · ` : ''
    const imageUrl = resolveShareImage(opts?.coverUrl, 'appMessage')
    return {
        title: sanitizeShareText(`${prefix}婚礼专属问卷，点击填写`, 34),
        path: `/packages/pkg-service/pages/questionnaire/detail?id=${Number(taskId || 0)}`,
        imageUrl
    }
}
