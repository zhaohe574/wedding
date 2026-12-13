import type {
    WeddingCeremonyBlockTplDto,
    WeddingCeremonyFlowTplDto,
    WeddingDayModuleKey,
    WeddingDayPlanTplDto,
    WeddingDayPlanTplType,
    WeddingDirectorCue,
    WeddingMusicCue,
    WeddingMusicTrackDto
} from '@shared/contracts'

import request from '@/utils/request'

export interface WeddingArsenalCount {
    platform: number
    staff: number
    total: number
}

export interface WeddingArsenalOverview {
    tracks: WeddingArsenalCount
    blocks: WeddingArsenalCount
    flows: WeddingArsenalCount
    day_plans: WeddingArsenalCount
    variables: Array<{ key: string; label: string }>
    act_options: Array<{ value: string; label: string }>
    day_plan_type_options: Array<{ value: string; label: string }>
    module_key_options: Array<{ value: string; label: string }>
}

export interface WeddingArsenalListResult<T> {
    lists: T[]
    count: number
}

export interface WeddingArsenalListParams {
    page?: number
    limit?: number
    all?: 0 | 1
    scope?: 'all' | 'platform' | 'staff'
    status?: 0 | 1 | ''
    keyword?: string
    tpl_type?: WeddingDayPlanTplType | ''
    module_key?: WeddingDayModuleKey | string
    act_code?: string
}

export interface WeddingTrackPayload {
    id?: number
    title: string
    subtitle?: string
    audio_url: string
    audio_file_id?: number
    duration_sec?: number
    waveform_peaks?: number[]
    waveform_status?: '' | 'ready' | 'fallback'
    mood_image_url?: string
    default_cues?: WeddingMusicCue[]
    scene_tags?: string[]
    sort?: number
    status?: 0 | 1
}

export interface WeddingBlockPayload {
    id?: number
    act_code: string
    block_title: string
    action_prompt?: string
    mc_design_tpl?: string
    mood_image_url?: string
    default_track_id?: number
    candidate_track_ids?: number[]
    director_cue?: WeddingDirectorCue
    linked_material_keys?: string[]
    sort?: number
    status?: 0 | 1
}

export interface WeddingFlowPayload {
    id?: number
    tpl_name: string
    style_tag?: string
    acts_schema?: unknown
    is_default?: 0 | 1
    sort?: number
    status?: 0 | 1
}

export interface WeddingDayPlanPayload {
    id?: number
    tpl_type: WeddingDayPlanTplType
    module_key?: WeddingDayModuleKey | string
    tpl_name: string
    content?: unknown
    sort?: number
    status?: 0 | 1
}

// 军火库总览
export function weddingArsenalOverview() {
    return request.get<WeddingArsenalOverview>({ url: '/ops.weddingArsenal/overview' })
}

// 配乐曲库
export function weddingTrackLists(params?: WeddingArsenalListParams) {
    return request.get<WeddingArsenalListResult<WeddingMusicTrackDto & { can_edit?: boolean }>>({
        url: '/ops.weddingArsenal/trackLists',
        params
    })
}

export function weddingTrackSave(params: WeddingTrackPayload) {
    return request.post<WeddingMusicTrackDto>({ url: '/ops.weddingArsenal/trackSave', params })
}

export function weddingTrackDelete(params: { id: number }) {
    return request.post({ url: '/ops.weddingArsenal/trackDelete', params })
}

// 仪式环节积木
export function weddingBlockLists(params?: WeddingArsenalListParams) {
    return request.get<WeddingArsenalListResult<WeddingCeremonyBlockTplDto & { can_edit?: boolean }>>({
        url: '/ops.weddingArsenal/blockLists',
        params
    })
}

export function weddingBlockSave(params: WeddingBlockPayload) {
    return request.post<WeddingCeremonyBlockTplDto>({ url: '/ops.weddingArsenal/blockSave', params })
}

export function weddingBlockDelete(params: { id: number }) {
    return request.post({ url: '/ops.weddingArsenal/blockDelete', params })
}

// 整场仪式组合母版
export function weddingFlowLists(params?: WeddingArsenalListParams) {
    return request.get<WeddingArsenalListResult<WeddingCeremonyFlowTplDto>>({
        url: '/ops.weddingArsenal/flowLists',
        params
    })
}

export function weddingFlowSave(params: WeddingFlowPayload) {
    return request.post<WeddingCeremonyFlowTplDto>({ url: '/ops.weddingArsenal/flowSave', params })
}

export function weddingFlowDelete(params: { id: number }) {
    return request.post({ url: '/ops.weddingArsenal/flowDelete', params })
}

// 管家全天 / 婚品 / 致辞母版
export function weddingDayPlanLists(params?: WeddingArsenalListParams) {
    return request.get<WeddingArsenalListResult<WeddingDayPlanTplDto>>({
        url: '/ops.weddingArsenal/dayPlanLists',
        params
    })
}

export function weddingDayPlanSave(params: WeddingDayPlanPayload) {
    return request.post<WeddingDayPlanTplDto>({ url: '/ops.weddingArsenal/dayPlanSave', params })
}

export function weddingDayPlanDelete(params: { id: number }) {
    return request.post({ url: '/ops.weddingArsenal/dayPlanDelete', params })
}

// 复制平台母版到我的库（仅服务人员）
export function weddingArsenalCloneToStaff(params: {
    kind: 'track' | 'block' | 'flow' | 'day_plan'
    source_id: number
}) {
    return request.post({ url: '/ops.weddingArsenal/cloneToStaff', params })
}

// 导入内置公共母版（仅平台管理员）
export function weddingArsenalImportDefaults() {
    return request.post<{ blocks_added: number; flows_added: number; day_plans_added: number }>({
        url: '/ops.weddingArsenal/importDefaults'
    })
}
