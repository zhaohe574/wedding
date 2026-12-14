import request from '@/request'
import type {
    WeddingCeremonyFlowTplDto,
    WeddingCeremonyProgramDto,
    WeddingCrewRole,
    WeddingDayPlanTplDto,
    WeddingDayTimelineNodeDto,
    WeddingLiveStateDto,
    WeddingLiveVersionsDto,
    WeddingMaterialPropDto,
    WeddingMemorialStatus,
    WeddingProgramSceneItem,
    WeddingSpeechSubmissionDto,
    WeddingStageBriefDto,
    WeddingWorkspaceDto
} from '@shared/contracts'

/**
 * 婚礼当日现场执行联动（铁三角同源作战台）。
 *
 * 服务人员登录态接口凭本人参与订单访问；
 * 8 位场控口令与声音纪念卡接口免登录（口令 / 分享令牌）。
 */

/** 现场订单摘要（作战台不输出财务字段） */
export interface WeddingLiveOrderBrief {
    id: number
    order_sn: string
    service_date: string
    service_address: string
    order_status: number
    order_status_text: string
}

/** 铁三角成员卡 */
export interface WeddingLiveCrewMember {
    staff_id: number
    name: string
    avatar: string
    mobile: string
    category_name: string
    role: WeddingCrewRole
}

export interface WeddingLiveRoleContext {
    default_role: WeddingCrewRole
    can_switch_roles: boolean
    is_lead: boolean
    crew_members: WeddingLiveCrewMember[]
}

/** 扁平化现场环节：带曲目信息，供 Cue 垫片直接起播 */
export interface WeddingLiveScene extends WeddingProgramSceneItem {
    act_code: string
    act_title: string
    track_id: number
    track_title: string
    audio_url: string
    start_sec: number
}

/** 离线音频清单项 */
export interface WeddingLiveAudioManifestItem {
    track_id: number
    track_title: string
    audio_url: string
}

export interface WeddingLiveMaterialsSummary {
    total: number
    ready_count: number
    critical_count: number
    critical_keeper_bound_count: number
    director_received_count: number
    returned_count: number
}

export interface WeddingLiveMaterialsResult {
    lists: WeddingMaterialPropDto[]
    summary: WeddingLiveMaterialsSummary
}

export interface WeddingLiveSpeechSlot extends WeddingSpeechSubmissionDto {
    fallback_content?: string
}

export interface WeddingLiveSpeechesResult {
    submissions: WeddingLiveSpeechSlot[]
    speech_samples: WeddingDayPlanTplDto[]
}

export interface WeddingLivePadConsole {
    code: string
    expire_at: number
    is_active: boolean
}

/** 作战台快照：服务人员登录态与场控口令同源 */
export interface WeddingLiveCockpit {
    workspace: WeddingWorkspaceDto
    order: WeddingLiveOrderBrief
    role_context: WeddingLiveRoleContext
    program: WeddingCeremonyProgramDto | null
    scenes_flat: WeddingLiveScene[]
    offline_audio_manifest: WeddingLiveAudioManifestItem[]
    timeline: WeddingDayTimelineNodeDto[]
    materials: WeddingLiveMaterialsResult
    speeches: WeddingLiveSpeechesResult
    pad_console: WeddingLivePadConsole
    live_versions?: WeddingLiveVersionsDto
    stage_brief?: WeddingStageBriefDto
}

/** 现场环节游标推进结果 */
export interface WeddingLiveCursorResult {
    current_live_scene_no: number
    current_scene: WeddingProgramSceneItem | null
    next_scene: WeddingProgramSceneItem | null
}

/** 道具交接更新结果 */
export interface WeddingLivePropUpdateResult {
    item: WeddingMaterialPropDto
    materials: WeddingLiveMaterialsResult
}

export interface WeddingLivePadCodeResult {
    pad_console_code: string
    pad_console_expire_at: number
    web_path: string
}

export interface WeddingLiveTimelineShiftResult {
    affected_count: number
    delta_minutes: number
    timeline: WeddingDayTimelineNodeDto[]
}

export interface WeddingLiveTimelineDoneResult {
    node: WeddingDayTimelineNodeDto
    timeline: WeddingDayTimelineNodeDto[]
}

export interface WeddingLiveMemorialCardChapterTrack {
    track_title: string
    audio_url: string
    scenes: Array<{
        scene_no: number
        title: string
        cue_sec: number
        cue_button_label: string
        mood_image_url: string
    }>
}

export interface WeddingLiveMemorialCardChapter {
    act_code: string
    act_title: string
    tracks: WeddingLiveMemorialCardChapterTrack[]
}

export interface WeddingLiveMemorialCardCrew {
    staff_id: number
    name: string
    avatar: string
    category_name: string
    role: WeddingCrewRole
    role_label: string
    profile_path: string
}

/** 脱敏声音纪念卡（不含避讳红线 / 督导指令 / 订单价格） */
export interface WeddingLiveMemorialCard {
    workspace_id: number
    status: WeddingMemorialStatus
    published_at: number
    couple_names: string
    groom_name: string
    bride_name: string
    service_date: string
    venue_name: string
    photos: string[]
    chapters: WeddingLiveMemorialCardChapter[]
    crew_cards: WeddingLiveMemorialCardCrew[]
    couple_share_token?: string
}

interface StaffAuthOptions {
    auth: true
    silent: true
}

const STAFF_AUTH: StaffAuthOptions = { auth: true, silent: true }
const PUBLIC_AUTH = { auth: false, silent: true } as const

/* ------------------------------------------------------------------ */
/* 服务人员登录态                                                       */
/* ------------------------------------------------------------------ */

/** @endpoint wedding_live.cockpit */
export function getWeddingLiveCockpit(params: { order_id: number }) {
    return request.get<WeddingLiveCockpit>('/wedding_live/cockpit', params, STAFF_AUTH)
}

/** @endpoint wedding_live.liveState */
export function getWeddingLiveState(params: {
    order_id: number
    since_program_rev?: number
    since_timeline_rev?: number
    since_props_rev?: number
    since_timeline_at?: number
    since_props_at?: number
}) {
    return request.get<WeddingLiveStateDto>('/wedding_live/liveState', params, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.advanceScene */
export function advanceWeddingLiveScene(data: {
    order_id: number
    scene_no: number
    expected_version_no: number
}) {
    return request.post<WeddingLiveCursorResult>('/wedding_live/advanceScene', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.updatePropHandover */
export function updateWeddingPropHandover(data: {
    order_id: number
    prop_id: number
    action: 'receive' | 'return' | 'reset'
    returned_to_name?: string
}) {
    return request.post<WeddingLivePropUpdateResult>('/wedding_live/updatePropHandover', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.shiftTimeline */
export function shiftWeddingLiveTimeline(data: {
    order_id: number
    from_node_id: number
    delta_minutes: number
}) {
    return request.post<WeddingLiveTimelineShiftResult>('/wedding_live/shiftTimeline', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.resetTimelineDelay */
export function resetWeddingLiveTimelineDelay(data: { order_id: number; from_node_id?: number }) {
    return request.post<{ affected_count: number; timeline: WeddingDayTimelineNodeDto[] }>(
        '/wedding_live/resetTimelineDelay',
        data,
        {
            ...STAFF_AUTH,
            dedupe: false
        }
    )
}

/** @endpoint wedding_live.toggleTimelineDone */
export function toggleWeddingLiveTimelineDone(data: {
    order_id: number
    node_id: number
    is_done: 0 | 1
}) {
    return request.post<WeddingLiveTimelineDoneResult>('/wedding_live/toggleTimelineDone', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.generatePadCode */
export function generateWeddingPadCode(data: { order_id: number; ttl_hours?: number }) {
    return request.post<WeddingLivePadCodeResult>('/wedding_live/generatePadCode', data, {
        ...STAFF_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.saveMemorialPhotos */
export function saveWeddingMemorialPhotos(data: { order_id: number; photos: string[] }) {
    return request.post<{ workspace: WeddingWorkspaceDto }>(
        '/wedding_live/saveMemorialPhotos',
        data,
        { ...STAFF_AUTH, dedupe: false }
    )
}

/** @endpoint wedding_live.publishMemorial */
export function publishWeddingMemorial(data: { order_id: number }) {
    return request.post<{ workspace: WeddingWorkspaceDto; share_path: string }>(
        '/wedding_live/publishMemorial',
        data,
        { ...STAFF_AUTH, dedupe: false }
    )
}

/** @endpoint wedding_live.saveAsTemplate */
export function saveWeddingAsTemplate(data: {
    order_id: number
    tpl_name: string
    style_tag?: string
}) {
    return request.post<{ template: WeddingCeremonyFlowTplDto }>(
        '/wedding_live/saveAsTemplate',
        data,
        { ...STAFF_AUTH, dedupe: false }
    )
}

/* ------------------------------------------------------------------ */
/* 8 位场控口令 / 公开声音纪念卡                                        */
/* ------------------------------------------------------------------ */

/** @endpoint wedding_live.padSnapshot */
export function getWeddingPadSnapshot(params: { pad_code: string }) {
    return request.get<WeddingLiveCockpit>('/wedding_live/padSnapshot', params, PUBLIC_AUTH)
}

/** @endpoint wedding_live.padLiveState */
export function getWeddingPadLiveState(params: {
    pad_code: string
    since_program_rev?: number
    since_timeline_rev?: number
    since_props_rev?: number
    since_timeline_at?: number
    since_props_at?: number
}) {
    return request.get<WeddingLiveStateDto>('/wedding_live/padLiveState', params, {
        ...PUBLIC_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.padAdvanceScene */
export function advanceWeddingPadScene(data: {
    pad_code: string
    scene_no: number
    expected_version_no: number
}) {
    return request.post<WeddingLiveCursorResult>('/wedding_live/padAdvanceScene', data, {
        ...PUBLIC_AUTH,
        dedupe: false
    })
}

/** @endpoint wedding_live.padUpdateProp */
export function updateWeddingPadProp(data: {
    pad_code: string
    prop_id: number
    action: 'receive' | 'return' | 'reset'
    returned_to_name?: string
}) {
    return request.post<WeddingLivePropUpdateResult>('/wedding_live/padUpdateProp', data, {
        ...PUBLIC_AUTH,
        dedupe: false
    })
}

/**
 * @endpoint wedding_live.memorialCard
 *
 * 带分享令牌时免登录；已登录用户按本人订单预览（内部预览未发布草稿）。
 */
export function getWeddingMemorialCard(params: { token?: string; order_id?: number }) {
    const token = String(params?.token ?? '').trim()
    return request.get<WeddingLiveMemorialCard>(
        '/wedding_live/memorialCard',
        params,
        token ? { ...PUBLIC_AUTH } : { ...STAFF_AUTH }
    )
}
