/**
 * V11 第三期：婚礼多单聚合、结构化档案 SSOT、双人分体问卷、双人回执（确认函/仪式终版）与三合一统一任务契约。
 */

export interface WeddingProfileDto {
    wedding_id: number
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    venue_name: string
    venue_hall: string
    venue_address: string
    taboo_alerts: string[]
    ceremony_notes: string
    profile_version: number
    last_updated_by_type: string
    last_updated_by_id: number
    update_time: number
}

export type QuestionnaireSectionKey = 'public' | 'groom_private' | 'bride_private'

export interface SplitQuestionnaireEntryDto {
    id: number
    task_id: number
    section_key: QuestionnaireSectionKey
    author_user_id: number
    seat_role: string
    is_draft: boolean
    secret_from_partner: boolean
    authorized_staff_ids: number[]
    answers: Record<string, any>
    field_versions: Record<string, number>
    entry_version: number
    submitted_time: number
    update_time: number
    can_view_content: boolean
    requires_reauth_for_staff?: boolean
}

export interface QuestionnaireConflictFieldDto {
    field_key: string
    client_version: number
    server_version: number
    client_value: any
    server_value: any
}

export type DocumentReceiptType = 'confirm_letter' | 'ceremony_program'
export type DocumentReceiptStatus =
    | 'not_sent'
    | 'sent'
    | 'external_sent'
    | 'viewed'
    | 'confirmed'
    | 'verbal_confirmed'
    | 'emergency_execute'
    | 'superseded'
export type DocumentSignMode = 'online' | 'verbal_staff_log' | 'emergency_staff_log'

export interface DocumentReceiptItemDto {
    id: number
    wedding_id: number
    order_id: number
    doc_type: DocumentReceiptType
    doc_id: number
    version_no: number
    snapshot_hash: string
    seat_role: string
    user_id: number
    signer_name: string
    receipt_status: DocumentReceiptStatus
    receipt_status_text: string
    sign_mode: DocumentSignMode
    operator_staff_id: number
    remark: string
    viewed_time: number
    confirmed_time: number
    is_historical?: boolean
}

export interface DualReceiptSummaryDto {
    doc_type: DocumentReceiptType
    doc_id: number
    version_no: number
    snapshot_hash: string
    is_dual_wedding: boolean
    requires_dual_sign: boolean
    is_locked: boolean
    sign_mode: DocumentSignMode
    emergency_execute: boolean
    emergency_remark: string
    supplemental_confirm_required: boolean
    my_seat_role: string
    my_receipt_status: DocumentReceiptStatus
    can_confirm_now: boolean
    groom_receipt: DocumentReceiptItemDto | null
    bride_receipt: DocumentReceiptItemDto | null
    solo_receipt: DocumentReceiptItemDto | null
    history_receipts: DocumentReceiptItemDto[]
}

export type WeddingTaskGroup = 'prep' | 'staff_check' | 'material'

export interface WeddingTaskDto {
    id: number
    wedding_id: number
    order_id: number
    workspace_id: number
    task_group: WeddingTaskGroup
    source_type: 'manual' | 'material_item' | 'timeline_node' | 'questionnaire'
    source_id: number
    title: string
    assignee_role: 'both' | 'groom' | 'bride' | 'staff'
    assignee_user_id: number
    due_date: string
    status: 'todo' | 'done'
    completed_by_type: string
    completed_by_id: number
    completed_time: number
    sort_order: number
}

export type WeddingMergeConflictType = 'none' | 'dual_locked_program' | 'date_mismatch' | 'profile_diff'

export interface WeddingMergeRequestDto {
    id: number
    target_wedding_id: number
    source_wedding_id: number
    source_order_id: number
    initiator_user_id: number
    status: 'pending_confirm' | 'conflict_deferred' | 'merged' | 'cancelled'
    conflict_type: WeddingMergeConflictType
    diff: Record<string, any>
    resolved_primary_workspace_id: number
    confirmed_by_users: number[]
    create_time: number
    update_time: number
}
