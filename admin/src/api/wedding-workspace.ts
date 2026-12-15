import type {
    WeddingCeremonyFlowTplDto,
    WeddingCeremonyProgramDto,
    WeddingCeremonyStatus,
    WeddingCollaboratorItem,
    WeddingCrewRole,
    WeddingDayPlanTplDto,
    WeddingDayTimelineNodeDto,
    WeddingMaterialPropDto,
    WeddingMemorialStatus,
    WeddingSpeechSubmissionDto,
    WeddingTabooAlertItem,
    WeddingVipTitleItem,
    WeddingWorkspaceDto
} from '@shared/contracts'

import request from '@/utils/request'

/** 可访问订单行（服务人员铁三角订单 / 平台管理员全量） */
export interface WeddingWorkspaceOrderRow {
    order_id: number
    order_sn: string
    service_date: string
    service_address: string
    customer_name: string
    contact_mobile: string
    order_status: number
    order_status_text: string
    workspace_id: number
    has_workspace: 0 | 1
    ceremony_status: WeddingCeremonyStatus
    confirmed_version: number
    memorial_status: WeddingMemorialStatus
}

/** 装配台订单摘要 */
export interface WeddingWorkspaceOrderBasic {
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

/** 同场铁三角成员 */
export interface WeddingWorkspaceCrewMember {
    staff_id: number
    name: string
    avatar: string
    mobile: string
    category_name: string
    role: WeddingCrewRole
    source: 'order' | 'extra'
}

/** 当前操作人在订单中的角色上下文 */
export interface WeddingWorkspaceRoleContext {
    allowed: boolean
    default_role: WeddingCrewRole
    can_switch_roles: boolean
    is_lead: boolean
    crew_members: WeddingWorkspaceCrewMember[]
}

/** 问卷原始问答 */
export interface WeddingWorkspaceQuestionnaireAnswer {
    category: string
    title: string
    answer: string
}

/** 问卷吸取结果 */
export interface WeddingWorkspaceQuestionnaireSignals {
    task_id: number
    groom_name: string
    bride_name: string
    groom_parents: string
    bride_parents: string
    taboo_alerts: WeddingTabooAlertItem[]
    raw_answers: WeddingWorkspaceQuestionnaireAnswer[]
}

/** 团队增派候选 */
export interface WeddingTeamCandidate {
    team_id: number
    team_name: string
    staff_id: number
    name: string
    avatar: string
    mobile: string
    category_name: string
    role: WeddingCrewRole
}

/** 流程版本摘要 */
export interface WeddingProgramVersionSummary {
    id: number
    version_no: number
    title: string
    is_locked_snapshot: number
    create_time: number
    update_time: number
}

/** 主舱详情 */
export interface WeddingWorkspaceDetailResult {
    workspace: WeddingWorkspaceDto
    order: WeddingWorkspaceOrderBasic
    role_context: WeddingWorkspaceRoleContext
    program: WeddingCeremonyProgramDto | null
    program_versions: WeddingProgramVersionSummary[]
    questionnaire: WeddingWorkspaceQuestionnaireSignals
    team_candidates: WeddingTeamCandidate[]
}

/** 问卷重新吸取结果 */
export interface WeddingWorkspaceSyncResult {
    workspace: WeddingWorkspaceDto
    questionnaire: WeddingWorkspaceQuestionnaireSignals
    updated_fields: string[]
}

/** 主舱信息保存结果 */
export interface WeddingWorkspaceMetaResult {
    workspace: WeddingWorkspaceDto
}

/** 母版套用 / 草稿保存结果 */
export interface WeddingWorkspaceProgramResult {
    workspace: WeddingWorkspaceDto
    program: WeddingCeremonyProgramDto
    program_versions: WeddingProgramVersionSummary[]
}

/** 发布听觉彩排结果 */
export interface WeddingWorkspacePublishResult {
    workspace: WeddingWorkspaceDto
    program: WeddingCeremonyProgramDto
    share_path: string
}

/** 主舱保存负载 */
export interface WeddingWorkspaceMetaPayload {
    order_id: number
    groom_name?: string
    groom_pinyin?: string
    bride_name?: string
    bride_pinyin?: string
    groom_parents?: string
    bride_parents?: string
    rehearsal_cover_url?: string
    vip_titles?: WeddingVipTitleItem[]
    taboo_alerts?: WeddingTabooAlertItem[]
    extra_collaborators?: WeddingCollaboratorItem[]
}

/** 仪式编排草稿负载 */
export interface WeddingWorkspaceProgramPayload {
    order_id: number
    title: string
    acts: unknown
}

/** 物资清单汇总 */
export interface WeddingMaterialSummary {
    total: number
    ready_count: number
    critical_count: number
    critical_keeper_bound_count: number
    director_received_count: number
    returned_count: number
}

/** 物资清单结果 */
export interface WeddingMaterialListsResult {
    lists: WeddingMaterialPropDto[]
    summary: WeddingMaterialSummary
}

/** 全天时间轴结果 */
export interface WeddingTimelineResult {
    timeline: WeddingDayTimelineNodeDto[]
}

/** 一键装配管家全天母版结果 */
export interface WeddingDayPlanApplyResult extends WeddingTimelineResult {
    materials: WeddingMaterialListsResult
}

/** 级联顺延结果 */
export interface WeddingTimelineShiftResult extends WeddingTimelineResult {
    affected_count: number
    delta_minutes: number
}

/** 单节点打卡结果 */
export interface WeddingTimelineToggleResult extends WeddingTimelineResult {
    node: WeddingDayTimelineNodeDto
}

/** 致辞提报角色槽位 */
export interface WeddingSpeechSubmissionSlot extends WeddingSpeechSubmissionDto {
    role_label: string
    submitted: boolean
}

/** 致辞提报箱结果 */
export interface WeddingSpeechListsResult {
    submissions: WeddingSpeechSubmissionSlot[]
    speech_samples: WeddingDayPlanTplDto[]
}

// 可访问订单列表
export function weddingWorkspaceOrderLists(params?: { keyword?: string; page?: number; limit?: number }) {
    return request.get<{ lists: WeddingWorkspaceOrderRow[]; count: number }>({
        url: '/ops.weddingWorkspace/orderLists',
        params
    })
}

// 主舱详情
export function weddingWorkspaceDetail(params: { order_id: number }) {
    return request.get<WeddingWorkspaceDetailResult>({
        url: '/ops.weddingWorkspace/detail',
        params
    })
}

// 从问卷重新吸取
export function weddingWorkspaceSyncQuestionnaire(params: { order_id: number }) {
    return request.post<WeddingWorkspaceSyncResult>({
        url: '/ops.weddingWorkspace/syncQuestionnaire',
        params
    })
}

// 保存主舱新人信息 / 头衔 / 避讳 / 增派队员
export function weddingWorkspaceSaveMeta(params: WeddingWorkspaceMetaPayload) {
    return request.post<WeddingWorkspaceMetaResult>({
        url: '/ops.weddingWorkspace/saveMeta',
        params
    })
}

// 60 秒套用整场仪式母版
export function weddingWorkspaceApplyFlowTemplate(params: { order_id: number; flow_tpl_id: number }) {
    return request.post<WeddingWorkspaceProgramResult>({
        url: '/ops.weddingWorkspace/applyFlowTemplate',
        params
    })
}

// 保存仪式编排草稿
export function weddingWorkspaceSaveProgram(params: WeddingWorkspaceProgramPayload) {
    return request.post<WeddingWorkspaceProgramResult>({
        url: '/ops.weddingWorkspace/saveProgram',
        params
    })
}

// 发布给新人（听觉彩排）
export function weddingWorkspacePublishProgram(params: { order_id: number }) {
    return request.post<WeddingWorkspacePublishResult>({
        url: '/ops.weddingWorkspace/publishProgram',
        params
    })
}

// 主舱全天时间轴
export function weddingWorkspaceTimelineLists(params: { order_id: number }) {
    return request.get<WeddingTimelineResult>({
        url: '/ops.weddingWorkspace/timelineLists',
        params
    })
}

// 一键装配管家全天母版（时间模块 / 物资包）
export function weddingWorkspaceApplyDayPlanTemplates(params: { order_id: number; tpl_ids: number[] }) {
    return request.post<WeddingDayPlanApplyResult>({
        url: '/ops.weddingWorkspace/applyDayPlanTemplates',
        params
    })
}

// 保存时间轴节点
export function weddingWorkspaceSaveTimeline(params: { order_id: number; nodes: any[] }) {
    return request.post<WeddingTimelineResult>({
        url: '/ops.weddingWorkspace/saveTimeline',
        params
    })
}

// 一键级联顺延
export function weddingWorkspaceShiftTimeline(params: {
    order_id: number
    from_node_id: number
    delta_minutes: number
}) {
    return request.post<WeddingTimelineShiftResult>({
        url: '/ops.weddingWorkspace/shiftTimeline',
        params
    })
}

// 一键归零时间轴顺延偏移
export function weddingWorkspaceResetTimelineDelay(params: {
    order_id: number
    from_node_id?: number
}) {
    return request.post<{ affected_count: number; timeline: WeddingDayTimelineNodeDto[] }>({
        url: '/ops.weddingWorkspace/resetTimelineDelay',
        params
    })
}

// 单节点打卡 / 取消打卡
export function weddingWorkspaceToggleTimelineDone(params: {
    order_id: number
    node_id: number
    is_done: 0 | 1
}) {
    return request.post<WeddingTimelineToggleResult>({
        url: '/ops.weddingWorkspace/toggleTimelineDone',
        params
    })
}

// 物资与道具清单
export function weddingWorkspaceMaterialLists(params: { order_id: number }) {
    return request.get<WeddingMaterialListsResult>({
        url: '/ops.weddingWorkspace/materialLists',
        params
    })
}

// 保存物资清单
export function weddingWorkspaceSaveMaterials(params: { order_id: number; items: any[] }) {
    return request.post<WeddingMaterialListsResult>({
        url: '/ops.weddingWorkspace/saveMaterials',
        params
    })
}

// 致辞提报箱
export function weddingWorkspaceSpeechLists(params: { order_id: number }) {
    return request.get<WeddingSpeechListsResult>({
        url: '/ops.weddingWorkspace/speechLists',
        params
    })
}

/** 生成 6 位场控口令结果 */
export interface WeddingPadCodeResult {
    pad_console_code: string
    pad_console_expire_at: number
    web_path: string
}

/** 保存纪念卡美照结果 */
export interface WeddingMemorialPhotosResult {
    workspace: WeddingWorkspaceDto
}

/** 点亮发布纪念卡结果 */
export interface WeddingMemorialPublishResult {
    workspace: WeddingWorkspaceDto
    share_path: string
}

/** 反存个人母版结果 */
export interface WeddingSaveAsTemplateResult {
    template: WeddingCeremonyFlowTplDto
}

// 生成 / 刷新 6 位场控口令
export function weddingWorkspaceGeneratePadCode(params: {
    order_id: number
    ttl_hours?: number
}) {
    return request.post<WeddingPadCodeResult>({
        url: '/ops.weddingWorkspace/generatePadCode',
        params
    })
}

// 保存声音纪念卡现场美照
export function weddingWorkspaceSaveMemorialPhotos(params: {
    order_id: number
    photos: string[]
}) {
    return request.post<WeddingMemorialPhotosResult>({
        url: '/ops.weddingWorkspace/saveMemorialPhotos',
        params
    })
}

// 点亮发布声音纪念卡
export function weddingWorkspacePublishMemorial(params: { order_id: number }) {
    return request.post<WeddingMemorialPublishResult>({
        url: '/ops.weddingWorkspace/publishMemorial',
        params
    })
}

// 高光流程反存个人母版
export function weddingWorkspaceSaveAsTemplate(params: {
    order_id: number
    tpl_name: string
    style_tag?: string
}) {
    return request.post<WeddingSaveAsTemplateResult>({
        url: '/ops.weddingWorkspace/saveAsTemplate',
        params
    })
}

// V11 第三期：查看方案双人回执与合并冲突
export function weddingWorkspaceDualReceipts(params: { order_id: number }) {
    return request.get<{ dual_receipt: any; merge_conflicts: any[] }>({
        url: '/ops.weddingWorkspace/dualReceipts',
        params
    })
}

// V11 8.4：如实登记双人口头确认
export function weddingWorkspaceRecordVerbalConfirm(params: {
    order_id: number
    version_no: number
    remark: string
}) {
    return request.post({
        url: '/ops.weddingWorkspace/recordVerbalConfirm',
        params
    })
}

// V11 8.4：登记应急执行·待补确认
export function weddingWorkspaceRecordEmergencyExecute(params: {
    order_id: number
    version_no: number
    remark: string
}) {
    return request.post({
        url: '/ops.weddingWorkspace/recordEmergencyExecute',
        params
    })
}

// V11 8.2：解决多单合并双锁版冲突
export function weddingWorkspaceResolveMergeConflict(params: {
    merge_id: number
    primary_workspace_id: number
    note?: string
}) {
    return request.post({
        url: '/ops.weddingWorkspace/resolveMergeConflict',
        params
    })
}
