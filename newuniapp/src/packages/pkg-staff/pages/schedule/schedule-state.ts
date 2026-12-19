import { ScheduleStatus } from '@shared/contracts'
import { solarStrToLunar } from '@/utils/lunar'
import type { StaffScheduleYearMonthGroup } from '@/api/staff'

/**
 * 档期月历 / 全年列表纯逻辑基础层。
 *
 * 日期状态分类与后端 ScheduleStatsService::classifySlot 保持同一口径：
 * 稀疏未设可约日默认空闲、过期临时锁回落可约、历史已约单仍按占档展示。
 */

export type CellTone = 'available' | 'booked' | 'reserved' | 'locked' | 'unavailable' | 'past'

export const CALENDAR_LEGEND = [
    { tone: 'available', chip: '可约', label: '可预约' },
    { tone: 'booked', chip: '已约', label: '已预约' },
    { tone: 'reserved', chip: '预留', label: '锁定·预留' },
    { tone: 'unavailable', chip: '不可约', label: '不可约' },
    { tone: 'commercial', chip: '商', label: '商单' }
] as const

export function isCommercialOrder(order: any): boolean {
    return Boolean(order?.is_commercial) || Number(order?.order_type) === 4
}

/** 仅已占用（BOOKED / RESERVED / LOCKED 或带 order_id）的商单行才算占档 */
export function isCommercialRowOccupied(row: any): boolean {
    if (!row || typeof row !== 'object') return false
    const status = Number(row.status)
    if (
        status === ScheduleStatus.BOOKED ||
        status === ScheduleStatus.RESERVED ||
        status === ScheduleStatus.LOCKED
    ) {
        return true
    }
    return Number(row.order_id || 0) > 0
}

export function isExpiredLockRecord(record: any, serverNow: number): boolean {
    return (
        Number(record?.status) === ScheduleStatus.LOCKED &&
        Number(record?.lock_expire_time || 0) > 0 &&
        Number(record?.lock_expire_time || 0) < serverNow
    )
}

export interface ClassifyCellInput {
    date: string
    today: string
    serverNow: number
    record: any | null
    commercialRecord: any | null
    orders: any[]
    manualSchedules: any[]
}

export interface ClassifiedCellState {
    tone: CellTone
    microLabel: string
    statusName: string
    isPast: boolean
    isToday: boolean
    hasCommercial: boolean
}

export function classifyCalendarCell(input: ClassifyCellInput): ClassifiedCellState {
    const date = String(input?.date || '')
    const today = String(input?.today || '')
    const isPast = date < today
    const isToday = date === today
    const orders = Array.isArray(input?.orders) ? input.orders : []
    const manualSchedules = Array.isArray(input?.manualSchedules) ? input.manualSchedules : []
    const normalOrders = orders.filter((o) => !isCommercialOrder(o))
    const hasCommercial =
        isCommercialRowOccupied(input?.commercialRecord) || orders.some((o) => isCommercialOrder(o))
    const hasPaidOrConfirmedNormalOrder = normalOrders.some(
        (o) =>
            [2, 3, 4, 5, 7, 10].includes(Number(o?.order_status)) ||
            Number(o?.paid_amount || 0) > 0 ||
            Number(o?.deposit_paid || 0) === 1 ||
            Number(o?.pay_status || 0) === 1
    )
    const hasReservedNormalOrder = normalOrders.some((o) => Number(o?.order_status) === 1)
    const hasActiveManual = manualSchedules.some((m) => Number(m?.status) !== 2)
    const rawStatus = input?.record ? Number(input.record.status) : undefined
    const expiredLock = input?.record ? isExpiredLockRecord(input.record, input.serverNow) : false

    const base = { isPast, isToday, hasCommercial }

    if (rawStatus === ScheduleStatus.BOOKED || hasPaidOrConfirmedNormalOrder) {
        return { ...base, tone: 'booked', microLabel: '已约', statusName: '已预约' }
    }
    if (rawStatus === ScheduleStatus.RESERVED || hasActiveManual || hasReservedNormalOrder) {
        return { ...base, tone: 'reserved', microLabel: '预留', statusName: '内部预留' }
    }
    if (rawStatus === ScheduleStatus.LOCKED && !expiredLock) {
        return { ...base, tone: 'locked', microLabel: '锁定', statusName: '已锁定' }
    }
    if (rawStatus === ScheduleStatus.UNAVAILABLE) {
        return { ...base, tone: 'unavailable', microLabel: '不可约', statusName: '不可约' }
    }
    if (!isPast) {
        return { ...base, tone: 'available', microLabel: '可约', statusName: '可预约' }
    }
    return { ...base, tone: 'past', microLabel: '', statusName: '已过' }
}

const WEEKDAY_LABELS = ['日', '一', '二', '三', '四', '五', '六']

export function formatLunarWeek(ymd: string) {
    const lunar = solarStrToLunar(String(ymd || ''))
    const shortLunar = lunar?.shortLabel || ''
    const fullLunar = lunar?.fullLabel || ''
    const isLunarMonth = Boolean(lunar && lunar.day === 1)
    const hit = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''))
    let weekdayLabel = ''
    if (hit) {
        const date = new Date(Date.UTC(Number(hit[1]), Number(hit[2]) - 1, Number(hit[3])))
        if (!Number.isNaN(date.getTime())) {
            weekdayLabel = `周${WEEKDAY_LABELS[date.getUTCDay()]}`
        }
    }
    const lunarWeekText = [fullLunar || shortLunar, weekdayLabel].filter(Boolean).join(' ')
    return {
        shortLunar,
        fullLunar,
        isLunarMonth,
        weekdayLabel,
        lunarWeekText: lunarWeekText || weekdayLabel
    }
}

function roundMoney(value: number): number {
    return Math.round((Number(value) || 0) * 100) / 100
}

export function filterYearMonths(
    months: StaffScheduleYearMonthGroup[],
    options: {
        today: string
        scope: 'all' | 'upcoming'
        bizScope: 'all' | 'normal' | 'commercial'
        selectedMonths?: number[]
    }
): {
    months: StaffScheduleYearMonthGroup[]
    totalCount: number
    upcomingCount: number
    totalIncome: number
    activeMonths: number
} {
    const today = String(options?.today || '')
    const scope = options?.scope === 'upcoming' ? 'upcoming' : 'all'
    const bizScope = options?.bizScope || 'all'
    const selected = Array.isArray(options?.selectedMonths)
        ? new Set(options.selectedMonths.map((m) => Number(m)))
        : null
    const list = Array.isArray(months) ? months : []

    const filtered: StaffScheduleYearMonthGroup[] = []
    let totalCount = 0
    let upcomingCount = 0
    let totalIncome = 0

    for (const group of list) {
        if (!group) continue
        const month = Number(group.month)
        if (selected && !selected.has(month)) continue
        const rawItems = Array.isArray(group.items) ? group.items : []
        const items = rawItems.filter((item) => {
            if (!item) return false
            if (bizScope === 'commercial' && item.kind !== 'commercial') return false
            if (bizScope === 'normal' && item.kind === 'commercial') return false
            if (scope === 'upcoming' && String(item.service_date || '') < today) return false
            return true
        })
        if (!items.length) continue

        let normalCount = 0
        let commercialCount = 0
        let manualCount = 0
        let income = 0
        for (const item of items) {
            if (item.kind === 'manual') manualCount += 1
            else if (item.kind === 'commercial') commercialCount += 1
            else normalCount += 1
            if (item.has_amount) income += Number(item.amount || 0)
        }
        const monthIncome = roundMoney(income)
        const nextGroup: StaffScheduleYearMonthGroup = {
            ...group,
            month,
            label: group.label || `${month}月`,
            order_count: items.length,
            normal_count: normalCount,
            commercial_count: commercialCount,
            manual_count: manualCount,
            income: monthIncome,
            items
        }
        filtered.push(nextGroup)
        totalCount += items.length
        totalIncome += monthIncome
        for (const item of items) {
            if (String(item.service_date || '') >= today) upcomingCount += 1
        }
    }

    return {
        months: filtered,
        totalCount,
        upcomingCount,
        totalIncome: roundMoney(totalIncome),
        activeMonths: filtered.length
    }
}

export function formatIncomeNumber(amount: number): string {
    const num = Number(amount)
    if (!Number.isFinite(num)) return '0'
    const fixed = (Math.round(num * 100) / 100).toFixed(2)
    const [intPart, decPart] = fixed.split('.')
    const withComma = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
    const trimmedDec = (decPart || '').replace(/0+$/, '')
    return trimmedDec ? `${withComma}.${trimmedDec}` : withComma
}
