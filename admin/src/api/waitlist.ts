import request from '@/utils/request'
import type { WaitlistIntent, WaitlistProgress } from '@shared/contracts'

// 候补列表
export function waitlistLists(params?: any) {
    return request.get({ url: '/ops.waitlist/lists', params })
}

// 候补详情
export function waitlistDetail(params: any) {
    return request.get({ url: '/ops.waitlist/detail', params })
}

// 批量通知
export function waitlistBatchNotify(params: any) {
    return request.post({ url: '/ops.waitlist/batchNotify', params })
}

// 通知
export function waitlistNotify(params: any) {
    return request.post({ url: '/ops.waitlist/notify', params })
}

// 确认意向或邀请客户自助预约
export function waitlistConvert(params: WaitlistIntent) {
    return request.post<WaitlistProgress>({ url: '/ops.waitlist/convert', params })
}

// 失效
export function waitlistInvalidate(params: any) {
    return request.post({ url: '/ops.waitlist/invalidate', params })
}

// 候补统计
export function waitlistStatistics(params?: any) {
    return request.get({ url: '/ops.waitlist/statistics', params })
}
