/**
 * 后台婚礼装配工作台的订单切换守卫（纯 TypeScript，零 Vue / Element 依赖）。
 *
 * 目标：根治「切换失败 / 慢请求乱序 / 清空下拉 / 未保存切换」四类跨订单串写。
 * 语法约束：不使用 enum 与参数属性，保证可被 `node --experimental-strip-types` 直接执行。
 */

export interface WorkspaceOrderGuardState {
    pickerOrderId: number | undefined
    loadedOrderId: number | undefined
    loading: boolean
    loadSeq: number
}

export type WriteGuardResult =
    | { ok: true; orderId: number }
    | { ok: false; reason: string }

export function createWorkspaceOrderGuard() {
    const state: WorkspaceOrderGuardState = {
        pickerOrderId: undefined,
        loadedOrderId: undefined,
        loading: false,
        loadSeq: 0
    }

    const getState = (): Readonly<WorkspaceOrderGuardState> => Object.freeze({ ...state })

    const beginLoad = (targetOrderId: number): { seq: number; targetOrderId: number } => {
        if (!(Number(targetOrderId) > 0)) {
            throw new Error('beginLoad 需要大于 0 的目标订单 ID')
        }
        const target = Number(targetOrderId)
        state.loadSeq += 1
        state.pickerOrderId = target
        state.loading = true
        return { seq: state.loadSeq, targetOrderId: target }
    }

    const commitLoad = (seq: number, loadedId: number): boolean => {
        const id = Number(loadedId) || 0
        if (seq !== state.loadSeq) return false
        if (!(id > 0)) return false
        if (state.pickerOrderId !== id) return false
        state.loadedOrderId = id
        state.pickerOrderId = id
        state.loading = false
        return true
    }

    const failLoad = (seq: number): { stale: boolean; restoredOrderId: number | undefined } => {
        if (seq !== state.loadSeq) {
            return { stale: true, restoredOrderId: state.loadedOrderId }
        }
        state.loading = false
        state.pickerOrderId = state.loadedOrderId
        return { stale: false, restoredOrderId: state.loadedOrderId }
    }

    const clear = (): void => {
        state.loadSeq += 1
        state.pickerOrderId = undefined
        state.loadedOrderId = undefined
        state.loading = false
    }

    const canWrite = (detailOrderId?: number | null): WriteGuardResult => {
        if (state.loading) {
            return { ok: false, reason: '订单数据正在加载中，请稍后再操作' }
        }
        if (!state.loadedOrderId) {
            return { ok: false, reason: '请先选择并成功加载订单' }
        }
        if (state.pickerOrderId !== state.loadedOrderId) {
            return { ok: false, reason: '订单切换尚未完成，已拦截跨单写入' }
        }
        if (Number(detailOrderId || 0) !== state.loadedOrderId) {
            return { ok: false, reason: '当前详情归属订单与提交订单不一致，已拦截防串单' }
        }
        return { ok: true, orderId: state.loadedOrderId }
    }

    return {
        getState,
        beginLoad,
        commitLoad,
        failLoad,
        clear,
        canWrite
    }
}
