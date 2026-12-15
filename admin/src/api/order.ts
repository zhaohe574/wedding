import request from '@/utils/request'
import type { OrderExecutionDetail, OrderHandover } from '@shared/contracts'

import type { OfflineReceiptRequest, OrderPaymentSummary } from '../../../shared/contracts/core'

const CONFIRM_LETTER_RENDER_TIMEOUT = 60 * 1000

// ==================== 订单管理 ====================

// 订单列表
export function orderLists(params?: any) {
    return request.get({ url: '/ops.order/lists', params })
}

// 订单详情
export function orderDetail(params: any) {
    return request.get<OrderExecutionDetail & OrderPaymentSummary & Record<string, any>>({ url: '/ops.order/detail', params })
}

// 创建订单
export function orderAdd(params: any) {
    return request.post({ url: '/ops.order/add', params })
}

// 编辑订单
export function orderEdit(params: any) {
    return request.post({ url: '/ops.order/edit', params })
}

// 取消订单
export function orderCancel(params: any) {
    return request.post({ url: '/ops.order/cancel', params })
}

// 确认订单
export function orderConfirm(params: any) {
    return request.post({ url: '/ops.order/confirm', params })
}

// 开始服务
export function orderStartService(params: any) {
    return request.post({ url: '/ops.order/startService', params })
}

// 完成订单
export function orderComplete(params: OrderHandover) {
    return request.post({ url: '/ops.order/complete', params })
}

// 直接改期
export function orderDirectReschedule(params: any) {
    return request.post({ url: '/ops.order/directReschedule', params })
}

// 删除订单
export function orderDelete(params: any) {
    return request.post({ url: '/ops.order/delete', params })
}

// 确认线下支付
export function orderConfirmOfflinePay(params: OfflineReceiptRequest) {
    return request.post({ url: '/ops.order/confirmOfflinePay', params })
}

// 审核线下支付凭证
export function orderAuditVoucher(params: any) {
    return request.post({ url: '/ops.order/auditVoucher', params })
}

// 添加备注
export function orderAddRemark(params: any) {
    return request.post({ url: '/ops.order/addRemark', params })
}

// 订单日志
export function orderLogs(params: any) {
    return request.get({ url: '/ops.order/logs', params })
}

// 订单统计
export function orderStatistics(params?: any) {
    return request.get({ url: '/ops.order/statistics', params })
}

// 后台建单支付预估
export function orderEstimatePayment(params: any) {
    return request.post({ url: '/ops.order/estimatePayment', params })
}

// 线下建单主套餐
export function orderOfflineMainPackages(params: any) {
    return request.get({ url: '/ops.order/offlineMainPackages', params })
}

// 线下建单协作角色候选
export function orderOfflineRoleCandidates(params: any) {
    return request.get({ url: '/ops.order/offlineRoleCandidates', params })
}

// 线下建单金额预估
export function orderEstimateOffline(params: any) {
    return request.post({ url: '/ops.order/estimateOffline', params })
}

// 新增线下订单
export function orderAddOffline(params: any) {
    return request.post({ url: '/ops.order/addOffline', params })
}

// 录入商单
export function orderAddCommercial(params: any) {
    return request.post({ url: '/ops.order/addCommercial', params })
}

// 临时客户订单上传线下凭证
export function orderUploadOfflineVoucher(params: { id: number; voucher: string }) {
    return request.post({ url: '/ops.order/uploadOfflineVoucher', params })
}

// 临时客户订单绑定线上用户
export function orderBindUser(params: { id: number; user_id: number; sync_contact?: 0 | 1 }) {
    return request.post({ url: '/ops.order/bindUser', params })
}

// 订单状态选项
export function orderStatusOptions() {
    return request.get({ url: '/ops.order/statusOptions' })
}

// 支付方式选项
export function orderPayWayOptions() {
    return request.get({ url: '/ops.order/payWayOptions' })
}

// 后台生成服务人员档期确认海报
export function orderConfirmLetterGenerate(params: any) {
    return request.post({ url: '/ops.order/confirmLetterGenerate', params, timeout: CONFIRM_LETTER_RENDER_TIMEOUT })
}

// 后台查看服务人员档期确认海报详情
export function orderConfirmLetterDetail(params: any) {
    return request.get({ url: '/ops.order/confirmLetterDetail', params })
}

// 后台查看服务人员档期确认海报历史
export function orderConfirmLetterHistory(params: any) {
    return request.get({ url: '/ops.order/confirmLetterHistory', params })
}

// 后台重建服务人员档期确认海报图片
export function orderConfirmLetterAssets(params: any) {
    return request.post({ url: '/ops.order/confirmLetterAssets', params, timeout: CONFIRM_LETTER_RENDER_TIMEOUT })
}

// V11 P0-05：后台查看订单档期确认函双人回执追踪
export function orderConfirmLetterReceipts(params: { id?: number; order_id?: number }) {
    return request.get<{ lists: any[] }>({ url: '/ops.order/confirmLetterReceipts', params })
}

// ==================== 退款管理 ====================

// 退款列表
export function refundLists(params?: any) {
    return request.get({ url: '/ops.refund/lists', params })
}

// 退款详情
export function refundDetail(params: any) {
    return request.get({ url: '/ops.refund/detail', params })
}

// 审核退款
export function refundAudit(params: any) {
    return request.post({ url: '/ops.refund/audit', params })
}

// 确认退款
export function refundConfirm(params: any) {
    return request.post({ url: '/ops.refund/confirmRefund', params })
}

// 管理员发起退款
export function refundApply(params: any) {
    return request.post({ url: '/ops.refund/apply', params })
}

// 退款统计
export function refundStatistics(params?: any) {
    return request.get({ url: '/ops.refund/statistics', params })
}

// 退款状态选项
export function refundStatusOptions() {
    return request.get({ url: '/ops.refund/statusOptions' })
}

// ==================== 支付记录 ====================

// 支付列表
export function paymentLists(params?: any) {
    return request.get({ url: '/ops.payment/lists', params })
}

// 支付详情
export function paymentDetail(params: any) {
    return request.get({ url: '/ops.payment/detail', params })
}

// 支付统计
export function paymentStatistics(params?: any) {
    return request.get({ url: '/ops.payment/statistics', params })
}

// 支付类型选项
export function paymentTypeOptions() {
    return request.get({ url: '/ops.payment/typeOptions' })
}

// 支付方式选项
export function paymentWayOptions() {
    return request.get({ url: '/ops.payment/wayOptions' })
}

// 支付状态选项
export function paymentStatusOptions() {
    return request.get({ url: '/ops.payment/statusOptions' })
}

// 查询并重试未完成退款
export function refundRetry(params: { id: number }) {
    return request.post({ url: '/ops.refund/retry', params })
}

// V11 退款异议列表
export function refundObjectionLists(params?: any) {
    return request.get({ url: '/ops.refund/objectionLists', params })
}

// V11 登记退款异议首次响应
export function refundObjectionRespond(params: { id: number; note?: string }) {
    return request.post({ url: '/ops.refund/objectionRespond', params })
}

// V11 退款异议核实裁决（resume / reject_refund）
export function refundObjectionResolve(params: { id: number; decision: 'resume' | 'reject_refund'; note?: string }) {
    return request.post({ url: '/ops.refund/objectionResolve', params })
}

// V11 读取客服班次 SLA 配置
export function refundSlaConfig() {
    return request.get({ url: '/ops.refund/slaConfig' })
}

// V11 保存客服班次 SLA 配置
export function refundSaveSlaConfig(params: any) {
    return request.post({ url: '/ops.refund/saveSlaConfig', params })
}
