/**
 * 农历换算（1900–2100）。
 *
 * 零依赖纯 TS，只做「公历 ⇄ 农历」换算，不掺节气、节假日与吉日判断。
 * 数据是标准的 201 项位掩码表（1900–2100），基准日 1900-01-31 = 1900 年正月初一；
 * 天差一律走 Date.UTC 整数天，避免本地时区与夏令时把日期推前/推后一天。
 *
 * 位掩码含义（每年一个数）：
 *   bit 4..15  1..12 月大小（0 = 29 天，1 = 30 天），month 对应 0x10000 >> month
 *   bit 0..3   闰月月份（0 = 无闰月）
 *   bit 16     闰月大小（0 = 29 天，1 = 30 天）
 */

export interface LunarDate {
    year: number
    /** 1..12 */
    month: number
    /** 1..30 */
    day: number
    isLeap: boolean
    /** 干支年，如 '丙午'（1900 为 庚子） */
    gzYear: string
    /** '正月'..'十月' | '冬月' | '腊月'，闰月加 '闰' 前缀如 '闰六月' */
    monthName: string
    /** '初一'..'初十' | '十一'..'二十' | '廿一'..'廿九' | '三十' */
    dayName: string
    /** 纯农历短标：day === 1 返回 monthName，否则返回 dayName */
    shortLabel: string
    /** `${monthName}${dayName}`，如 '冬月十八' / '闰六月初一' */
    fullLabel: string
}

export interface LunarMonthOption {
    /** 1..12 */
    month: number
    isLeap: boolean
    /** 如 '六月' | '闰六月' */
    label: string
    /** 29 或 30 */
    days: number
}

export interface SolarDateResult {
    year: number
    month: number
    day: number
    /** YYYY-MM-DD */
    date: string
}

/* eslint-disable */
const LUNAR_INFO: number[] = [
    0x04bd8, 0x04ae0, 0x0a570, 0x054d5, 0x0d260, 0x0d950, 0x16554, 0x056a0, 0x09ad0, 0x055d2, // 1900-1909
    0x04ae0, 0x0a5b6, 0x0a4d0, 0x0d250, 0x1d255, 0x0b540, 0x0d6a0, 0x0ada2, 0x095b0, 0x14977, // 1910-1919
    0x04970, 0x0a4b0, 0x0b4b5, 0x06a50, 0x06d40, 0x1ab54, 0x02b60, 0x09570, 0x052f2, 0x04970, // 1920-1929
    0x06566, 0x0d4a0, 0x0ea50, 0x06e95, 0x05ad0, 0x02b60, 0x186e3, 0x092e0, 0x1c8d7, 0x0c950, // 1930-1939
    0x0d4a0, 0x1d8a6, 0x0b550, 0x056a0, 0x1a5b4, 0x025d0, 0x092d0, 0x0d2b2, 0x0a950, 0x0b557, // 1940-1949
    0x06ca0, 0x0b550, 0x15355, 0x04da0, 0x0a5b0, 0x14573, 0x052b0, 0x0a9a8, 0x0e950, 0x06aa0, // 1950-1959
    0x0aea6, 0x0ab50, 0x04b60, 0x0aae4, 0x0a570, 0x05260, 0x0f263, 0x0d950, 0x05b57, 0x056a0, // 1960-1969
    0x096d0, 0x04dd5, 0x04ad0, 0x0a4d0, 0x0d4d4, 0x0d250, 0x0d558, 0x0b540, 0x0b6a0, 0x195a6, // 1970-1979
    0x095b0, 0x049b0, 0x0a974, 0x0a4b0, 0x0b27a, 0x06a50, 0x06d40, 0x0af46, 0x0ab60, 0x09570, // 1980-1989
    0x04af5, 0x04970, 0x064b0, 0x074a3, 0x0ea50, 0x06b58, 0x055c0, 0x0ab60, 0x096d5, 0x092e0, // 1990-1999
    0x0c960, 0x0d954, 0x0d4a0, 0x0da50, 0x07552, 0x056a0, 0x0abb7, 0x025d0, 0x092d0, 0x0cab5, // 2000-2009
    0x0a950, 0x0b4a0, 0x0baa4, 0x0ad50, 0x055d9, 0x04ba0, 0x0a5b0, 0x15176, 0x052b0, 0x0a930, // 2010-2019
    0x07954, 0x06aa0, 0x0ad50, 0x05b52, 0x04b60, 0x0a6e6, 0x0a4e0, 0x0d260, 0x0ea65, 0x0d530, // 2020-2029
    0x05aa0, 0x076a3, 0x096d0, 0x04afb, 0x04ad0, 0x0a4d0, 0x1d0b6, 0x0d250, 0x0d520, 0x0dd45, // 2030-2039
    0x0b5a0, 0x056d0, 0x055b2, 0x049b0, 0x0a577, 0x0a4b0, 0x0aa50, 0x1b255, 0x06d20, 0x0ada0, // 2040-2049
    0x14b63, 0x09370, 0x049f8, 0x04970, 0x064b0, 0x168a6, 0x0ea50, 0x06b20, 0x1a6c4, 0x0aae0, // 2050-2059
    0x0a2e0, 0x0d2e3, 0x0c960, 0x0d557, 0x0d4a0, 0x0da50, 0x05d55, 0x056a0, 0x0a6d0, 0x055d4, // 2060-2069
    0x052d0, 0x0a9b8, 0x0a950, 0x0b4a0, 0x0b6a6, 0x0ad50, 0x055a0, 0x0aba4, 0x0a5b0, 0x052b0, // 2070-2079
    0x0b273, 0x06930, 0x07337, 0x06aa0, 0x0ad50, 0x14b55, 0x04b60, 0x0a570, 0x054e4, 0x0d160, // 2080-2089
    0x0e968, 0x0d520, 0x0daa0, 0x16aa6, 0x056d0, 0x04ae0, 0x0a9d4, 0x0a2d0, 0x0d150, 0x0f252, // 2090-2099
    0x0d520 // 2100
]
/* eslint-enable */

const MIN_LUNAR_YEAR = 1900
const MAX_LUNAR_YEAR = 2100
/** 1900-01-31 UTC = 1900 年正月初一 */
const BASE_UTC = Date.UTC(1900, 0, 31)
const DAY_MS = 86400000
const MONTH_NAMES = [
    '正月',
    '二月',
    '三月',
    '四月',
    '五月',
    '六月',
    '七月',
    '八月',
    '九月',
    '十月',
    '冬月',
    '腊月'
]
const DAY_NAMES = [
    '初一',
    '初二',
    '初三',
    '初四',
    '初五',
    '初六',
    '初七',
    '初八',
    '初九',
    '初十',
    '十一',
    '十二',
    '十三',
    '十四',
    '十五',
    '十六',
    '十七',
    '十八',
    '十九',
    '二十',
    '廿一',
    '廿二',
    '廿三',
    '廿四',
    '廿五',
    '廿六',
    '廿七',
    '廿八',
    '廿九',
    '三十'
]
const GAN = '甲乙丙丁戊己庚辛壬癸'
const ZHI = '子丑寅卯辰巳午未申酉戌亥'

function isValidLunarYear(year: number): boolean {
    return Number.isInteger(year) && year >= MIN_LUNAR_YEAR && year <= MAX_LUNAR_YEAR
}

function infoOf(year: number): number {
    return LUNAR_INFO[year - MIN_LUNAR_YEAR] || 0
}

/** 该农历年闰几月；0 = 无闰月（越界同样返回 0） */
export function getLunarLeapMonth(lunarYear: number): number {
    if (!isValidLunarYear(lunarYear)) return 0
    return infoOf(lunarYear) & 0xf
}

function leapDaysOf(year: number): number {
    if (!getLunarLeapMonth(year)) return 0
    return infoOf(year) & 0x10000 ? 30 : 29
}

function monthDaysOf(year: number, month: number): number {
    return infoOf(year) & (0x10000 >> month) ? 30 : 29
}

/** 某农历月天数；非法年/月/闰月返回 0 */
export function getLunarMonthDays(lunarYear: number, lunarMonth: number, isLeap = false): number {
    if (!isValidLunarYear(lunarYear)) return 0
    if (!Number.isInteger(lunarMonth) || lunarMonth < 1 || lunarMonth > 12) return 0
    if (isLeap) {
        return getLunarLeapMonth(lunarYear) === lunarMonth ? leapDaysOf(lunarYear) : 0
    }
    return monthDaysOf(lunarYear, lunarMonth)
}

function yearDaysOf(year: number): number {
    let days = 0
    for (let m = 1; m <= 12; m++) days += monthDaysOf(year, m)
    return days + leapDaysOf(year)
}

/** 某农历年的全部月份（含闰月，按历法顺序）；越界返回空数组 */
export function getLunarMonthsOfYear(lunarYear: number): LunarMonthOption[] {
    if (!isValidLunarYear(lunarYear)) return []
    const leap = getLunarLeapMonth(lunarYear)
    const list: LunarMonthOption[] = []
    for (let m = 1; m <= 12; m++) {
        list.push({
            month: m,
            isLeap: false,
            label: MONTH_NAMES[m - 1],
            days: monthDaysOf(lunarYear, m)
        })
        if (leap === m) {
            list.push({
                month: m,
                isLeap: true,
                label: `闰${MONTH_NAMES[m - 1]}`,
                days: leapDaysOf(lunarYear)
            })
        }
    }
    return list
}

function gzYearOf(year: number): string {
    return GAN[(year - 4) % 10] + ZHI[(year - 4) % 12]
}

function isValidSolar(year: number, month: number, day: number): boolean {
    if (!Number.isInteger(year) || !Number.isInteger(month) || !Number.isInteger(day)) return false
    if (year < 1900 || year > MAX_LUNAR_YEAR) return false
    if (month < 1 || month > 12) return false
    if (day < 1 || day > 31) return false
    const utc = new Date(Date.UTC(year, month - 1, day))
    return (
        utc.getUTCFullYear() === year &&
        utc.getUTCMonth() === month - 1 &&
        utc.getUTCDate() === day
    )
}

function pad(n: number): string {
    return String(n).padStart(2, '0')
}

/** 公历 → 农历；超出 1900–2100 或非法日期返回 null */
export function solarToLunar(year: number, month: number, day: number): LunarDate | null {
    if (!isValidSolar(year, month, day)) return null

    let offset = Math.floor((Date.UTC(year, month - 1, day) - BASE_UTC) / DAY_MS)
    if (offset < 0) return null

    let lunarYear = MIN_LUNAR_YEAR
    while (lunarYear <= MAX_LUNAR_YEAR) {
        const days = yearDaysOf(lunarYear)
        if (offset < days) break
        offset -= days
        lunarYear += 1
    }
    if (lunarYear > MAX_LUNAR_YEAR) return null

    const leap = getLunarLeapMonth(lunarYear)
    let lunarMonth = 0
    let isLeap = false

    for (let m = 1; m <= 12; m++) {
        const days = monthDaysOf(lunarYear, m)
        if (offset < days) {
            lunarMonth = m
            isLeap = false
            break
        }
        offset -= days
        if (leap === m) {
            const extra = leapDaysOf(lunarYear)
            if (offset < extra) {
                lunarMonth = m
                isLeap = true
                break
            }
            offset -= extra
        }
    }
    if (!lunarMonth) return null

    const lunarDay = offset + 1
    const monthName = `${isLeap ? '闰' : ''}${MONTH_NAMES[lunarMonth - 1]}`
    const dayName = DAY_NAMES[lunarDay - 1]

    return {
        year: lunarYear,
        month: lunarMonth,
        day: lunarDay,
        isLeap,
        gzYear: gzYearOf(lunarYear),
        monthName,
        dayName,
        shortLabel: lunarDay === 1 ? monthName : dayName,
        fullLabel: `${monthName}${dayName}`
    }
}

/** 'YYYY-MM-DD' → 农历；格式非法或越界返回 null */
export function solarStrToLunar(ymd: string): LunarDate | null {
    const hit = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''))
    if (!hit) return null
    return solarToLunar(Number(hit[1]), Number(hit[2]), Number(hit[3]))
}

/** 农历 → 公历；非法年/月/日/闰月返回 null */
export function lunarToSolar(
    lunarYear: number,
    lunarMonth: number,
    lunarDay: number,
    isLeap = false
): SolarDateResult | null {
    if (!isValidLunarYear(lunarYear)) return null
    if (!Number.isInteger(lunarMonth) || lunarMonth < 1 || lunarMonth > 12) return null
    if (!Number.isInteger(lunarDay) || lunarDay < 1) return null

    const leap = getLunarLeapMonth(lunarYear)
    if (isLeap && leap !== lunarMonth) return null
    const days = isLeap ? leapDaysOf(lunarYear) : monthDaysOf(lunarYear, lunarMonth)
    if (lunarDay > days) return null

    let offset = 0
    for (let y = MIN_LUNAR_YEAR; y < lunarYear; y++) offset += yearDaysOf(y)
    for (let m = 1; m < lunarMonth; m++) {
        offset += monthDaysOf(lunarYear, m)
        if (leap === m) offset += leapDaysOf(lunarYear)
    }
    if (isLeap) offset += monthDaysOf(lunarYear, lunarMonth)
    offset += lunarDay - 1

    const utc = new Date(BASE_UTC + offset * DAY_MS)
    const year = utc.getUTCFullYear()
    const month = utc.getUTCMonth() + 1
    const day = utc.getUTCDate()

    return {
        year,
        month,
        day,
        date: `${year}-${pad(month)}-${pad(day)}`
    }
}
