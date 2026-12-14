import request from '@/request'
import type {
    WeddingRehearsalRevision,
    WeddingCeremonyProgramDto,
    WeddingCeremonyStatus,
    WeddingCoupleMemorialSummary,
    WeddingCoupleReadinessDto,
    WeddingCoupleTimelineNodeDto,
    WeddingCrewRole,
    WeddingDayPlanTplDto,
    WeddingKinRole,
    WeddingLinkedMaterialBrief,
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingMaterialPropDto,
    WeddingPartySide,
    WeddingSpeechRole,
    WeddingSpeechSubmissionDto,
    WeddingWorkspaceDto
} from '@shared/contracts'

/**
 * 订单婚礼协同主舱（新人协同侧）。
 *
 * 免登录支持：调用参数带非空 token 时按分享令牌访问（auth: false，不发登录拦截）；
 * 已登录用户按本人名下订单 order_id 访问（auth: true）。
 */

export interface WeddingCoupleHubOrder {
    id: number
    order_sn: string
    user_id: number
    customer_name: string
    contact_name: string
    contact_mobile: string
    service_date: string
    service_address: string
    order_status: number
    order_status_text: string
    order_type: number
    order_type_text: string
}

export interface WeddingCoupleHubRehearsal {
    ceremony_status: WeddingCeremonyStatus
    ceremony_status_text: string
    confirmed_version: number
    confirmed_at: number
    confirmed_by_name: string
    latest_version_no: number
    is_locked: 0 | 1
    share_path: string
}

export interface WeddingCoupleHubMaterialProgress {
    total: number
    ready: number
    critical_total: number
    critical_received: number
    percent: number
}

export interface WeddingCoupleHubSpeechProgress {
    submitted: number
    total: number
    roles: Record<WeddingSpeechRole, boolean>
}

export interface WeddingKinSharePath {
    role: WeddingKinRole
    label: string
    path: string
}

export interface WeddingCoupleHubTeamCard {
    staff_id: number
    name: string
    avatar: string
    mobile: string
    category_name: string
    role: WeddingCrewRole
    role_label: string
    source: string
}

export interface WeddingCoupleHubMaterialsSummary {
    total: number
    ready_count: number
    critical_count: number
    critical_keeper_bound_count: number
}

export interface WeddingCoupleHubSpeechesSummary {
    submitted_count: number
    total_roles: number
}

export interface WeddingCoupleHubTimelineSummary {
    total: number
    done_count: number
}

export interface WeddingCoupleHub {
    workspace: WeddingWorkspaceDto
    order: WeddingCoupleHubOrder
    rehearsal: WeddingCoupleHubRehearsal
    material_progress: WeddingCoupleHubMaterialProgress
    speech_progress: WeddingCoupleHubSpeechProgress
    materials_summary: WeddingCoupleHubMaterialsSummary
    speeches_summary: WeddingCoupleHubSpeechesSummary
    timeline_summary: WeddingCoupleHubTimelineSummary
    memorial_summary?: WeddingCoupleMemorialSummary
    readiness?: WeddingCoupleReadinessDto
    share_paths: Partial<Record<WeddingKinRole, WeddingKinSharePath>>
    team_cards: WeddingCoupleHubTeamCard[]
    pc_prep_path?: string
    pc_prep_url?: string
}

export interface WeddingCoupleTimelineResult {
    wedding_header: {
        groom_name: string
        bride_name: string
        service_date: string
        venue_name: string
    }
    summary: {
        total: number
        done_count: number
        active_delay_min: number
    }
    nodes: WeddingCoupleTimelineNodeDto[]
    crew_contacts: Array<{
        name: string
        role: WeddingCrewRole
        role_label: string
        mobile: string
    }>
    pc_prep_path?: string
    pc_prep_url?: string
    couple_share_token?: string
    module_options?: Array<{ value: string; label: string }>
}

/** 物资清单与汇总 */
export interface WeddingMaterialsSummary {
    total: number
    ready_count: number
    critical_count: number
    critical_keeper_bound_count: number
    director_received_count: number
    returned_count: number
}

export interface WeddingMaterialsResult {
    lists: WeddingMaterialPropDto[]
    summary: WeddingMaterialsSummary
}

/** 致辞提报角色槽位 */
export interface WeddingSpeechSubmissionSlot extends WeddingSpeechSubmissionDto {
    role_label: string
    submitted: boolean
}

export interface WeddingSpeechesResult {
    submissions: WeddingSpeechSubmissionSlot[]
    speech_samples: WeddingDayPlanTplDto[]
}

/** 致辞单人定向免登提报页数据 */
export interface WeddingSpeechInviteSlotResult {
    wedding_header: {
        groom_name: string
        bride_name: string
        service_date: string
        venue_name: string
    }
    slot: WeddingSpeechSubmissionSlot
    speech_samples: WeddingDayPlanTplDto[]
}

export interface WeddingMaterialsAndSpeechesResult {
    materials: WeddingMaterialsResult
    speeches: WeddingSpeechesResult
    pc_prep_path?: string
    pc_prep_url?: string
}

/** 亲友切片卡脱敏节点 */
export interface WeddingKinCardNode {
    id: number
    day_offset: number
    party_side: WeddingPartySide
    base_time: string
    delay_offset_min: number
    effective_time: string
    title: string
    location_name: string
    address: string
    latitude: number | null
    longitude: number | null
    role_tip: string
    contacts: Array<{ name: string; mobile?: string; role?: string }>
    is_done: 0 | 1
    linked_materials?: WeddingLinkedMaterialBrief[]
}

export interface WeddingKinNavigationStop {
    id: number
    day_offset?: number
    party_side?: WeddingPartySide
    effective_time: string
    title: string
    location_name: string
    address: string
    latitude: number | null
    longitude: number | null
}

export interface WeddingKinCrewContact {
    name: string
    role: WeddingCrewRole | string
    role_label: string
    mobile: string
}

/** 亲友切片任务卡（严格脱敏） */
export interface WeddingKinCard {
    role: WeddingKinRole
    role_label: string
    side?: 'all' | 'groom' | 'bride'
    large_font_mode: boolean
    wedding_header: {
        groom_name: string
        bride_name: string
        service_date: string
        venue_name: string
    }
    crew_contacts: WeddingKinCrewContact[]
    nodes: WeddingKinCardNode[]
    navigation_stops: WeddingKinNavigationStop[]
}

export interface WeddingProgramVersionItem {
    id: number
    version_no: number
    title: string
    is_locked_snapshot: 0 | 1
    create_time: number
    update_time: number
}

export interface WeddingProgramDetailResult {
    workspace: WeddingWorkspaceDto
    order: WeddingCoupleHubOrder
    program: WeddingCeremonyProgramDto | null
    program_versions: WeddingProgramVersionItem[]
}

export interface WeddingSceneFeedbackResult {
    workspace: WeddingWorkspaceDto
    program: WeddingCeremonyProgramDto
}

interface AuthPayload {
    token?: string
}

/** 带 token 走免登录；否则按登录态访问 */
function authOf(payload?: AuthPayload) {
    const token = String(payload?.token ?? '').trim()
    return token ? { auth: false, silent: true } : { auth: true, silent: true }
}

/** @endpoint wedding_workspace.coupleHub */
export function getWeddingCoupleHub(params: { token?: string; order_id?: number }) {
    return request.get<WeddingCoupleHub>('/wedding_workspace/coupleHub', params, authOf(params))
}

/** @endpoint wedding_workspace.coupleTimeline */
export function getWeddingCoupleTimeline(params: { token?: string; order_id?: number }) {
    return request.get<WeddingCoupleTimelineResult>(
        '/wedding_workspace/coupleTimeline',
        params,
        authOf(params)
    )
}

/** @endpoint wedding_workspace.coupleSaveMeta */
export function coupleSaveWeddingMeta(data: {
    token?: string
    order_id?: number
    groom_name?: string
    groom_pinyin?: string
    bride_name?: string
    bride_pinyin?: string
    groom_parents?: string
    bride_parents?: string
    rehearsal_cover_url?: string
    vip_titles?: Array<{ name: string; title: string; pinyin?: string }>
    taboo_alerts?: Array<{ title: string; content: string; highlight?: boolean }>
}) {
    return request.post<{ workspace: WeddingWorkspaceDto; readiness: WeddingCoupleReadinessDto }>(
        '/wedding_workspace/coupleSaveMeta',
        data,
        { ...authOf(data), dedupe: false }
    )
}

/** @endpoint wedding_workspace.programDetail */
export function getWeddingProgramDetail(params: { token?: string; order_id?: number }) {
    return request.get<WeddingProgramDetailResult>(
        '/wedding_workspace/programDetail',
        params,
        authOf(params)
    )
}

/** @endpoint wedding_workspace.swapTrack */
export function swapWeddingTrack(
    data: WeddingRehearsalRevision & {
    token?: string
    order_id?: number
    act_index: number
    audio_block_index: number
    candidate_track_id: number
}) {
    return request.post<WeddingSceneFeedbackResult>('/wedding_workspace/swapTrack', data, {
        ...authOf(data),
        dedupe: false
    })
}

/** @endpoint wedding_workspace.sceneFeedback */
export function submitWeddingSceneFeedback(
    data: WeddingRehearsalRevision & {
    token?: string
    order_id?: number
    scene_no: number
    confirm_status: 'pending' | 'locked' | 'comment'
    comment?: string
}) {
    return request.post<WeddingSceneFeedbackResult>('/wedding_workspace/sceneFeedback', data, {
        ...authOf(data),
        dedupe: false
    })
}

/** @endpoint wedding_workspace.batchConfirmScenes */
export function batchConfirmWeddingScenes(
    data: WeddingRehearsalRevision & { token?: string; order_id?: number }
) {
    return request.post<WeddingSceneFeedbackResult & { updated_count: number }>(
        '/wedding_workspace/batchConfirmScenes',
        data,
        {
            ...authOf(data),
            dedupe: false
        }
    )
}

/** @endpoint wedding_workspace.confirmFinal */
export function confirmWeddingProgramFinal(data: {
    token?: string
    order_id?: number
    confirmed_by_name?: string
    expected_version_no: number
    expected_content_hash?: string
}) {
    return request.post<WeddingSceneFeedbackResult>('/wedding_workspace/confirmFinal', data, {
        ...authOf(data),
        dedupe: false
    })
}

/** @endpoint wedding_workspace.kinCard */
export function getWeddingKinCard(params: {
    token: string
    role: WeddingKinRole
    side?: 'all' | 'groom' | 'bride'
}) {
    return request.get<WeddingKinCard>('/wedding_workspace/kinCard', params, {
        auth: false,
        silent: true
    })
}

/** @endpoint wedding_workspace.materialsAndSpeeches */
export function getWeddingMaterialsAndSpeeches(params: { token?: string; order_id?: number }) {
    return request.get<WeddingMaterialsAndSpeechesResult>(
        '/wedding_workspace/materialsAndSpeeches',
        params,
        authOf(params)
    )
}

/** @endpoint wedding_workspace.speechSlot */
export function getWeddingSpeechSlot(params: { token: string; speech_role: WeddingSpeechRole }) {
    return request.get<WeddingSpeechInviteSlotResult>('/wedding_workspace/speechSlot', params, {
        auth: false,
        silent: true
    })
}

/** @endpoint wedding_workspace.coupleUpdateMaterial */
export function coupleUpdateWeddingMaterial(data: {
    token?: string
    order_id?: number
    item_id: number
    prepare_status?: 'todo' | 'ready'
    keeper_name?: string
    keeper_mobile?: string
    remark?: string
}) {
    return request.post<{
        item: WeddingMaterialPropDto
        materials: WeddingMaterialsResult
    }>('/wedding_workspace/coupleUpdateMaterial', data, {
        ...authOf(data),
        dedupe: false
    })
}

/** @endpoint wedding_workspace.saveSpeech */
export function saveWeddingSpeech(data: {
    token?: string
    order_id?: number
    speech_role: WeddingSpeechRole
    speaker_name?: string
    content_text?: string
    image_urls?: string[]
}) {
    return request.post<{
        submission: WeddingSpeechSubmissionDto
        speeches: WeddingSpeechesResult
    }>('/wedding_workspace/saveSpeech', data, {
        ...authOf(data),
        dedupe: false
    })
}

/** @endpoint wedding_workspace.coupleSaveTimelineNode */
export function coupleSaveWeddingTimelineNode(data: {
    token?: string
    order_id?: number
    node_id?: number
    module_key?: string
    day_offset?: number
    party_side?: WeddingPartySide
    base_time: string
    title: string
    location_name?: string
    address?: string
    latitude?: number | null
    longitude?: number | null
    contacts?: Array<{ name: string; mobile?: string; role?: string }>
}) {
    return request.post<{ node: WeddingCoupleTimelineNodeDto; timeline: WeddingCoupleTimelineResult }>(
        '/wedding_workspace/coupleSaveTimelineNode',
        data,
        { ...authOf(data), dedupe: false }
    )
}

/** @endpoint wedding_workspace.coupleDeleteTimelineNode */
export function coupleDeleteWeddingTimelineNode(data: {
    token?: string
    order_id?: number
    node_id: number
}) {
    return request.post<{ timeline: WeddingCoupleTimelineResult }>(
        '/wedding_workspace/coupleDeleteTimelineNode',
        data,
        { ...authOf(data), dedupe: false }
    )
}

/** @endpoint wedding_workspace.coupleSaveMaterial */
export function coupleSaveWeddingMaterial(data: {
    token?: string
    order_id?: number
    item_id?: number
    category?: string
    item_name?: string
    quantity_text?: string
    owner_side?: WeddingMaterialOwnerSide
    bring_stage?: WeddingMaterialBringStage
    timeline_node_id?: number
    is_critical_prop?: 0 | 1
    prepare_status?: 'todo' | 'ready'
    keeper_name?: string
    keeper_mobile?: string
    remark?: string
}) {
    return request.post<{ item: WeddingMaterialPropDto; materials: WeddingMaterialsResult }>(
        '/wedding_workspace/coupleSaveMaterial',
        data,
        { ...authOf(data), dedupe: false }
    )
}

/** @endpoint wedding_workspace.coupleDeleteMaterial */
export function coupleDeleteWeddingMaterial(data: {
    token?: string
    order_id?: number
    item_id: number
}) {
    return request.post<{ materials: WeddingMaterialsResult }>(
        '/wedding_workspace/coupleDeleteMaterial',
        data,
        { ...authOf(data), dedupe: false }
    )
}

/** @endpoint wedding_workspace.coupleUploadImage */
export function uploadCoupleWeddingImage(
    filePath: string,
    params: { token?: string; order_id?: number }
) {
    const formData: Record<string, any> = {}
    const token = String(params?.token ?? '').trim()
    if (token) formData.token = token
    if (params?.order_id) formData.order_id = params.order_id
    return request.upload<{ uri: string; url?: string }>({
        url: '/wedding_workspace/coupleUploadImage',
        filePath,
        name: 'file',
        formData,
        ...authOf(params)
    })
}
