// 铁三角（主持人·管家·督导）备婚交付与现场场控契约。
//
// 覆盖配乐曲库、仪式积木母版、整场组合母版、管家全天母版、
// 订单婚礼协同主舱、仪式流程版本、全天时间轴、物资道具与致辞提报。
// 字段命名以服务端返回为准（snake_case）；状态枚举只定义本领域字符串联合类型。

// ------------------------------------------------------------------
// 归属与角色
// ------------------------------------------------------------------

/** 母版归属类型：平台公共 / 服务人员私有 */
export type WeddingOwnerType = 'platform' | 'staff'

/** 铁三角执行角色 */
export type WeddingCrewRole = 'mc' | 'butler' | 'director'

export const WEDDING_CREW_ROLE_LABEL: Record<WeddingCrewRole, string> = {
    mc: '主持人',
    butler: '管家',
    director: '督导',
}

/** 亲友切片角色 */
export type WeddingKinRole = 'parents' | 'car_captain' | 'bridesmaid' | 'chief'

export const WEDDING_KIN_ROLE_LABEL: Record<WeddingKinRole, string> = {
    parents: '父母',
    car_captain: '车队队长',
    bridesmaid: '伴娘',
    chief: '亲友总协调',
}

/** 时间轴可见角色：铁三角 + 亲友切片 */
export type WeddingTimelineRole = WeddingCrewRole | WeddingKinRole

/** 时间轴节点 / 物资筹备归属方 */
export type WeddingPartySide = 'both' | 'groom' | 'bride'

/** 物资筹备归属方 */
export type WeddingMaterialOwnerSide = 'both' | 'groom' | 'bride'

/** 物资携带时机 */
export type WeddingMaterialBringStage = 'pre_hotel' | 'wedding_day'

// ------------------------------------------------------------------
// 仪式幕次与方案状态
// ------------------------------------------------------------------

/** 仪式幕次 */
export type WeddingActCode = 'act1' | 'act2' | 'act3' | 'act4'

export const WEDDING_ACT_LABEL: Record<WeddingActCode, string> = {
    act1: '第一幕',
    act2: '第二幕',
    act3: '第三幕',
    act4: '第四幕',
}

/** 仪式方案状态 */
export type WeddingCeremonyStatus = 'draft' | 'published' | 'confirmed'

export const WEDDING_CEREMONY_STATUS_LABEL: Record<WeddingCeremonyStatus, string> = {
    draft: '草稿',
    published: '已发布待确认',
    confirmed: '新人已确认',
}

/** 环节确认状态 */
export type WeddingSceneConfirmStatus = 'pending' | 'locked' | 'swapped' | 'comment'

// ------------------------------------------------------------------
// 物资与道具
// ------------------------------------------------------------------

/** 物资来源方 */
export type WeddingMaterialSourceParty = 'couple' | 'hotel' | 'team'

/** 备婚物资准备状态 */
export type WeddingMaterialPrepareStatus = 'todo' | 'ready'

/** 贵重道具交接状态 */
export type WeddingPropHandoverStatus = 'with_keeper' | 'director_received' | 'returned'

export const WEDDING_PROP_HANDOVER_LABEL: Record<WeddingPropHandoverStatus, string> = {
    with_keeper: '保管人持有',
    director_received: '督导已点收',
    returned: '已归还',
}

/** 时间轴节点关联物资简报 */
export interface WeddingLinkedMaterialBrief {
    id: number
    item_name: string
    quantity_text: string
    prepare_status: WeddingMaterialPrepareStatus
    keeper_name: string
    keeper_mobile: string
    is_critical_prop: 0 | 1
    owner_side: WeddingMaterialOwnerSide
}

/** 新人备婚就绪度摘要 */
export interface WeddingCoupleReadinessDto {
    missing_address_count: number
    unbound_critical_count: number
    pending_material_count: number
    pending_speech_count: number
    meta_ready: boolean
}

// ------------------------------------------------------------------
// 致辞与声音纪念卡
// ------------------------------------------------------------------

/** 致辞角色 */
export type WeddingSpeechRole =
    | 'groom_vow'
    | 'bride_vow'
    | 'groom_parent'
    | 'bride_parent'
    | 'witness'

export const WEDDING_SPEECH_ROLE_LABEL: Record<WeddingSpeechRole, string> = {
    groom_vow: '新郎誓言',
    bride_vow: '新娘誓言',
    groom_parent: '新郎父母致辞',
    bride_parent: '新娘父母致辞',
    witness: '证婚人致辞',
}

/** 声音纪念卡状态 */
export type WeddingMemorialStatus = 'none' | 'draft' | 'published'

export const WEDDING_MEMORIAL_STATUS_LABEL: Record<WeddingMemorialStatus, string> = {
    none: '未创建',
    draft: '编辑中',
    published: '已发布',
}

// ------------------------------------------------------------------
// 管家母版
// ------------------------------------------------------------------

/** 管家母版类型 */
export type WeddingDayPlanTplType = 'timeline_module' | 'material_pack' | 'speech_sample'

/** 管家全天模块键 */
export type WeddingDayModuleKey =
    | 'pickup_home'
    | 'first_look'
    | 'tea_ceremony'
    | 'rehearsal'
    | 'banquet'
    | 'custom'

// ------------------------------------------------------------------
// 音乐与仪式母版 DTO
// ------------------------------------------------------------------

/** 预切 Cue 点 */
export interface WeddingMusicCue {
    sec: number
    label: string
    action_tip?: string
}

/** 配乐曲目 */
export interface WeddingMusicTrackDto {
    id: number
    owner_type: WeddingOwnerType
    staff_id: number
    title: string
    subtitle: string
    audio_url: string
    audio_file_id?: number
    duration_sec: number
    waveform_peaks?: number[]
    waveform_status?: '' | 'ready' | 'fallback'
    mood_image_url: string
    default_cues: WeddingMusicCue[]
    scene_tags: string[]
    sort: number
    status: 0 | 1
}

/** 督导现场指令 */
export interface WeddingDirectorCue {
    standby_tip?: string
    light_tip?: string
    mic_tip?: string
    prop_tags?: string[]
}

/** 仪式环节积木母版 */
export interface WeddingCeremonyBlockTplDto {
    id: number
    owner_type: WeddingOwnerType
    staff_id: number
    act_code: WeddingActCode
    block_title: string
    action_prompt: string
    mc_design_tpl: string
    mood_image_url: string
    default_track_id: number
    candidate_track_ids: number[]
    director_cue: WeddingDirectorCue
    linked_material_keys: string[]
    sort: number
    status: 0 | 1
}

/** 整场仪式组合母版 */
export interface WeddingCeremonyFlowTplDto {
    id: number
    owner_type: WeddingOwnerType
    staff_id: number
    tpl_name: string
    style_tag: string
    /** 幕次结构与积木组合；具体结构由服务端定义，客户端透传渲染 */
    acts_schema: unknown
    is_default: 0 | 1
    sort: number
    status: 0 | 1
}

/** 管家全天模块 / 婚品致辞母版 */
export interface WeddingDayPlanTplDto {
    id: number
    owner_type: WeddingOwnerType
    staff_id: number
    tpl_type: WeddingDayPlanTplType
    module_key: WeddingDayModuleKey | string
    tpl_name: string
    /** 母版内容；按 tpl_type 由服务端定义结构 */
    content: unknown
    sort: number
    status: 0 | 1
}

// ------------------------------------------------------------------
// 订单婚礼协同主舱
// ------------------------------------------------------------------

/** 额外增派的铁三角成员 */
export interface WeddingCollaboratorItem {
    role: WeddingCrewRole
    staff_id: number
    name: string
    avatar?: string
}

/** 证婚人 / 领导头衔与注音 */
export interface WeddingVipTitleItem {
    name: string
    title: string
    pinyin?: string
    note?: string
}

/** 避讳红线警示 */
export interface WeddingTabooAlertItem {
    title: string
    content: string
    highlight?: boolean
}

/** 订单婚礼协同主舱 */
export interface WeddingWorkspaceDto {
    id: number
    order_id: number
    lead_staff_id: number
    extra_collaborators: WeddingCollaboratorItem[]
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    rehearsal_cover_url?: string
    vip_titles: WeddingVipTitleItem[]
    taboo_alerts: WeddingTabooAlertItem[]
    couple_share_token: string
    pad_console_code: string
    pad_console_expire_at: number
    ceremony_status: WeddingCeremonyStatus
    published_version?: number
    confirmed_version: number
    live_version?: number
    /** 现场单调递增修订号（Batch 8A） */
    program_rev?: number
    timeline_rev?: number
    props_rev?: number
    confirmed_at: number
    confirmed_by_name: string
    memorial_status: WeddingMemorialStatus
    memorial_photos: string[]
    memorial_published_at: number
    create_time: number
    update_time: number
}

// ------------------------------------------------------------------
// 仪式流程与听觉彩排
// ------------------------------------------------------------------

/** 仪式场景（环节） */
export interface WeddingProgramSceneItem {
    scene_no: number
    title: string
    action_prompt: string
    cue_sec: number
    cue_button_label: string
    mood_image_url: string
    mc_design: string
    director_cue: WeddingDirectorCue
    confirm_status: WeddingSceneConfirmStatus
    couple_comment?: string
}

/** 听觉彩排音频块：一曲贯通时单曲绑定多个场景 */
export interface WeddingProgramAudioBlock {
    block_title?: string
    track_id: number
    track_title: string
    audio_url: string
    start_sec: number
    scenes: WeddingProgramSceneItem[]
    candidate_tracks: WeddingMusicTrackDto[]
}

/** 仪式幕次 */
export interface WeddingProgramActItem {
    act_code: WeddingActCode
    act_title: string
    audio_blocks: WeddingProgramAudioBlock[]
}

/** 流程摘要 */
export interface WeddingProgramSummary {
    act_count: number
    scene_count: number
    track_count: number
    est_minutes: number
}

/** 修改彩排时携带用户实际看到的版本及内容指纹。 */
export interface WeddingRehearsalRevision {
    expected_version_no: number
    expected_content_hash: string
}

/** 仪式流程版本 */
export interface WeddingCeremonyProgramDto {
    id: number
    workspace_id: number
    version_no: number
    title: string
    summary: WeddingProgramSummary
    acts: WeddingProgramActItem[]
    current_live_scene_no: number
    is_locked_snapshot: 0 | 1
    content_hash?: string
    create_time: number
    update_time: number
}

// ------------------------------------------------------------------
// 全天时间轴 / 物资道具 / 致辞提报 / 纪念卡
// ------------------------------------------------------------------

/** 管家全天时间轴节点 */
export interface WeddingDayTimelineNodeDto {
    id: number
    workspace_id: number
    module_key: WeddingDayModuleKey | string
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
    visible_roles: WeddingTimelineRole[]
    role_tips: Partial<Record<WeddingTimelineRole, string>>
    contacts: Array<{ name: string; mobile?: string; role?: WeddingTimelineRole }>
    is_done: 0 | 1
    done_time: number
    sort: number
    linked_materials?: WeddingLinkedMaterialBrief[]
}

/** 备婚物资与现场道具 */
export interface WeddingMaterialPropDto {
    id: number
    workspace_id: number
    category: string
    item_name: string
    quantity_text: string
    source_party: WeddingMaterialSourceParty
    owner_side: WeddingMaterialOwnerSide
    bring_stage: WeddingMaterialBringStage
    timeline_node_id: number
    is_critical_prop: 0 | 1
    prepare_status: WeddingMaterialPrepareStatus
    keeper_name: string
    keeper_mobile: string
    handover_status: WeddingPropHandoverStatus
    received_by_staff_id: number
    received_at: number
    returned_to_name: string
    returned_at: number
    remark: string
    sort: number
}

/** 父母致辞 / 新人誓言提报 */
export interface WeddingSpeechSubmissionDto {
    id: number
    workspace_id: number
    speech_role: WeddingSpeechRole
    speaker_name: string
    content_text: string
    image_urls: string[]
    updated_by_role: 'couple' | 'staff'
    create_time: number
    update_time: number
}

/** 声音纪念卡 */
export interface WeddingMemorialCardDto {
    workspace_id: number
    status: WeddingMemorialStatus
    photos: string[]
    published_at: number
}

/** 现场同源版本指纹 */
export interface WeddingLiveVersionsDto {
    program_updated_at: number
    timeline_updated_at: number
    props_updated_at: number
    server_time: number
    /** 现场单调递增修订号（Batch 8A） */
    program_rev?: number
    timeline_rev?: number
    props_rev?: number
}

/** 现场演播舞台简报（用于 PC 音控台监视器） */
export interface WeddingStageBriefDto {
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    taboo_alerts: WeddingTabooAlertItem[]
    vip_titles: WeddingVipTitleItem[]
}

/** 现场轻量心跳同步响应 */
export interface WeddingLiveStateDto {
    current_live_scene_no: number
    program_updated_at: number
    timeline_updated_at: number
    props_updated_at: number
    timeline_delay_min: number
    props_summary: {
        critical_count: number
        received_count: number
        returned_count: number
    }
    server_time: number
    /** 现场单调递增修订号（Batch 8A） */
    program_rev?: number
    timeline_rev?: number
    props_rev?: number
    program_changed?: boolean
    /** 执行版本号。游标推进只改变修订号，不代表换版。 */
    execution_version?: number
    timeline?: WeddingDayTimelineNodeDto[]
    materials?: {
        lists: WeddingMaterialPropDto[]
        summary: {
            total: number
            ready_count: number
            critical_count: number
            critical_received_count: number
            critical_returned_count: number
        }
    }
}

/** 新人端声音纪念卡摘要 */
export interface WeddingCoupleMemorialSummary {
    status: WeddingMemorialStatus
    status_label: string
    photo_count: number
    published_at: number
    share_path: string
}

/** 新人只读时间轴节点（脱敏） */
export interface WeddingCoupleTimelineNodeDto {
    id: number
    module_key: WeddingDayModuleKey | string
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
    contacts: Array<{ name: string; mobile?: string; role?: WeddingTimelineRole | string }>
    is_done: 0 | 1
    done_time: number
    linked_materials?: WeddingLinkedMaterialBrief[]
}

// ------------------------------------------------------------------
// 主持人文案变量
// ------------------------------------------------------------------

/** 主持人设计文案支持的变量清单 */
export const WEDDING_TEMPLATE_VARIABLES = [
    '{groom_name}',
    '{bride_name}',
    '{groom_parents}',
    '{bride_parents}',
    '{service_date}',
    '{venue_name}',
] as const

export type WeddingTemplateVariable = (typeof WEDDING_TEMPLATE_VARIABLES)[number]
