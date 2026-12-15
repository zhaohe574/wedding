import request from '@/request'
import type { DualReceiptSummaryDto, WeddingProfileDto, WeddingTaskDto } from '@shared/contracts'

/** @endpoint wedding.profile */
export function getWeddingProfile(params: { wedding_id?: number; order_id?: number }) {
    return request.get<WeddingProfileDto>('/wedding/profile', params, { auth: true, silent: true })
}

/** @endpoint wedding.profile */
export function saveWeddingProfile(data: Record<string, any>) {
    return request.post<WeddingProfileDto>('/wedding/profile', data, { auth: true, loading: true })
}

/** @endpoint wedding.tasks */
export function getWeddingTasks(params: { wedding_id?: number; order_id?: number; task_group?: string }) {
    return request.get<{ lists: WeddingTaskDto[] }>('/wedding/tasks', params, { auth: true, silent: true })
}

/** @endpoint wedding.createTask */
export function createWeddingTask(data: {
    wedding_id?: number
    order_id?: number
    task_group: 'prep' | 'staff_check' | 'material'
    title: string
    assignee_role?: 'both' | 'groom' | 'bride' | 'staff'
    due_date?: string
}) {
    return request.post<WeddingTaskDto>('/wedding/createTask', data, { auth: true, loading: true })
}

/** @endpoint wedding.toggleTask */
export function toggleWeddingTask(data: { id: number; status: 'todo' | 'done'; as_staff?: 0 | 1 }) {
    return request.post<WeddingTaskDto>('/wedding/toggleTask', data, { auth: true, silent: true })
}

/** @endpoint wedding.confirmLetters */
export function getCoupleConfirmLetters(orderId: number) {
    return request.get<{
        lists: Array<{
            id: number
            version: number
            is_outdated: number
            confirm_date: string
            full_image_url: string
            dual_receipt: DualReceiptSummaryDto
        }>
    }>('/wedding/confirmLetters', { order_id: orderId }, { auth: true, silent: true })
}

/** @endpoint wedding.confirmLetterSign */
export function signCoupleConfirmLetter(data: { letter_id: number; signer_name?: string }) {
    return request.post<{ letter_id: number; version: number; dual_receipt: DualReceiptSummaryDto }>(
        '/wedding/confirmLetterSign',
        data,
        { auth: true, loading: true }
    )
}

/** @endpoint wedding.requestMerge */
export function requestWeddingMerge(data: { target_wedding_id: number; source_order_id: number }) {
    return request.post<any>('/wedding/requestMerge', data, { auth: true, loading: true })
}
