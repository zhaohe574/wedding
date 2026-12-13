import { ref } from 'vue'
import type { WeddingSharePayload } from '@/utils/wedding-share'

/**
 * 服务人员端「转发给客户」抽屉的共享状态。
 *
 * 抽屉里的每一张可转发卡片都是原生 `<button open-type="share">`，微信会在点击时
 * 直接把卡片上声明的 `data-share-*` 抛给页面 `onShareAppMessage(res)`。
 * 这条同步链路最稳（不依赖任何异步状态先写入），所以 `resolveOrderShareMessage`
 * 优先读 `res.target.dataset`；只有读不到时才回退到 `prepareOrderShare` 暂存的
 * 载荷，最后才用调用方给的兜底。
 */

export interface StaffOrderShareQuestionnaire {
    task_id?: number
    status?: number
    status_desc?: string
    send_status?: number
}

export interface StaffOrderShareTarget {
    orderId: number
    customerName?: string
    isCommercial?: boolean
    isUnpaid?: boolean
    questionnaire?: StaffOrderShareQuestionnaire | null
    canSendQuestionnaire?: boolean
}

/** 兜底首页：分享卡片必须有一个能打开的落地页 */
const FALLBACK_PATH = '/pages/index/index'

export function useStaffOrderShare() {
    const shareSheetVisible = ref(false)
    const shareTarget = ref<StaffOrderShareTarget | null>(null)
    const pendingSharePayload = ref<WeddingSharePayload | null>(null)

    function openOrderShareSheet(target: StaffOrderShareTarget): void {
        shareTarget.value = target
        shareSheetVisible.value = true
    }

    function prepareOrderShare(payload: WeddingSharePayload): void {
        pendingSharePayload.value = payload
    }

    function resolveOrderShareMessage(
        res?: any,
        fallback?: () => WeddingSharePayload
    ): WeddingSharePayload {
        const dataset = res?.target?.dataset || {}
        const path = String(dataset.sharePath || '').trim()
        const title = String(dataset.shareTitle || '').trim()
        const image = String(dataset.shareImage || '').trim()

        // 原生 button 的 dataset 是点击瞬间同步可读的，优先用它
        if (path) {
            pendingSharePayload.value = null
            return { title, path, ...(image ? { imageUrl: image } : {}) }
        }

        const pending = pendingSharePayload.value
        pendingSharePayload.value = null
        if (pending) return pending

        if (fallback) return fallback()
        return { title: '', path: FALLBACK_PATH }
    }

    return {
        shareSheetVisible,
        shareTarget,
        pendingSharePayload,
        openOrderShareSheet,
        prepareOrderShare,
        resolveOrderShareMessage
    }
}
