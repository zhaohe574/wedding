/**
 * 婚礼多日时间轴纯函数工具（三端唯一事实源）。
 *
 * 设计约束：
 * 1. 不引入任何第三方依赖（uniapp 主包余量紧张，禁止 dayjs）。
 * 2. 日期字符串统一按 YYYY-MM-DD 手工解析，避免不同机型对 Date 构造函数解析差异。
 * 3. 全部函数为纯函数，不读写全局状态，便于后台 / 小程序 / PC 复用。
 */

import type {
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingPartySide,
} from '../contracts/wedding-execution'

/** 常用婚期天数预设 */
export const WEDDING_DAY_PRESETS: Array<{ value: number; label: string }> = [
    { value: -1, label: '婚前一天' },
    { value: 0, label: '婚礼当天' },
    { value: 1, label: '婚后次日' },
]

/** 归属方文案 */
export const WEDDING_PARTY_SIDE_LABEL: Record<WeddingPartySide, string> = {
    both: '双方共同',
    groom: '男方',
    bride: '女方',
}

/** 物资筹备归属方文案 */
export const WEDDING_OWNER_SIDE_LABEL: Record<WeddingMaterialOwnerSide, string> = {
    both: '共同备',
    groom: '男方备',
    bride: '女方备',
}

/** 物资携带时机文案 */
export const WEDDING_BRING_STAGE_LABEL: Record<WeddingMaterialBringStage, string> = {
    pre_hotel: '婚前送酒店',
    wedding_day: '当天随身带',
}

const MS_PER_DAY = 86400000

const pad2 = (value: number): string => (value < 10 ? `0${value}` : String(value))

/** 解析 YYYY-MM-DD；非法返回 null */
const parseDateString = (value: string): Date | null => {
    const matched = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value ?? '').trim())
    if (!matched) {
        return null
    }
    const date = new Date(Date.UTC(Number(matched[1]), Number(matched[2]) - 1, Number(matched[3])))
    return Number.isNaN(date.getTime()) ? null : date
}

/** 婚期 + 偏移天数 => YYYY-MM-DD */
export const dayOffsetToDateString = (serviceDate: string, dayOffset: number): string => {
    const base = parseDateString(serviceDate)
    if (!base) {
        return ''
    }
    const target = new Date(base.getTime() + Math.trunc(dayOffset) * MS_PER_DAY)
    return `${target.getUTCFullYear()}-${pad2(target.getUTCMonth() + 1)}-${pad2(target.getUTCDate())}`
}

/** 目标日期相对婚期的天数偏移 */
export const dateStringToDayOffset = (serviceDate: string, targetDate: string): number => {
    const base = parseDateString(serviceDate)
    const target = parseDateString(targetDate)
    if (!base || !target) {
        return 0
    }
    return Math.round((target.getTime() - base.getTime()) / MS_PER_DAY)
}

/** 天数偏移短标签：婚礼当天 / 婚前一天 / 婚后次日 / 婚前3天 / 婚后2天 */
export const formatWeddingDayShort = (dayOffset: number): string => {
    const offset = Math.trunc(dayOffset)
    if (offset === 0) {
        return '婚礼当天'
    }
    if (offset === -1) {
        return '婚前一天'
    }
    if (offset === 1) {
        return '婚后次日'
    }
    if (offset < -1) {
        return `婚前${Math.abs(offset)}天`
    }
    return `婚后${offset}天`
}

/** 天数偏移长标签：婚前一天 · 12月23日 */
export const formatWeddingDayLabel = (serviceDate: string, dayOffset: number): string => {
    const short = formatWeddingDayShort(dayOffset)
    const dateString = dayOffsetToDateString(serviceDate, dayOffset)
    if (dateString === '') {
        return short
    }
    const date = parseDateString(dateString)
    if (!date) {
        return short
    }
    return `${short} · ${date.getUTCMonth() + 1}月${date.getUTCDate()}日`
}

/** 备婚物资分类预设（中文） */
export const WEDDING_MATERIAL_CATEGORY_PRESETS = [
    '仪式道具',
    '婚宴用品',
    '敬茶用品',
    '接亲用品',
    '首饰珠宝',
    '礼服鞋包',
    '证件红包',
    '新人自备',
    '其他',
] as const

/** 历史英文分类键 => 中文分类 */
export const WEDDING_MATERIAL_CATEGORY_ALIAS: Record<string, string> = {
    ceremony: '仪式道具',
    banquet: '婚宴用品',
    tea_ceremony: '敬茶用品',
    pickup_home: '接亲用品',
    first_look: '初见用品',
    rehearsal: '彩排用品',
    reception: '迎宾签到',
    bride_prep: '新娘筹备',
    custom: '新人自备',
    other: '其他',
}

/** 物资分类统一中文化：英文历史键映射为中文，未知值原样返回 */
export const formatMaterialCategory = (raw: string | undefined, fallback = '未分类'): string => {
    const key = String(raw ?? '').trim()
    if (key === '') {
        return fallback
    }
    return WEDDING_MATERIAL_CATEGORY_ALIAS[key.toLowerCase()] || key
}

/** 归属方过滤：both 节点对任意侧可见；all / 空表示全量 */
export const matchesPartySide = (
    itemSide: string | undefined,
    filterSide: 'all' | 'groom' | 'bride'
): boolean => {
    if (!filterSide || filterSide === 'all') {
        return true
    }
    const side = itemSide || 'both'
    return side === 'both' || side === filterSide
}
