import type {
    StaffScheduleYearItem,
    StaffScheduleYearMonthGroup,
    StaffScheduleYearStaffInfo
} from '@/api/staff'
import { formatIncomeNumber, formatLunarWeek } from '../../pages/schedule/schedule-state'

/**
 * 服务人员档期分享图 Canvas 2D 绘制引擎（双模式）。
 *
 * - 对外查档版（external）：暖曜石金框 + 暖象牙信笺，仅展示日期 / 农历与「已定 / 商单」标记，
 *   隐私红线：绝不读取客户姓名、场地、套餐、备注与金额字段；
 * - 内部明细版（internal）：暖曜石精简页眉 + 三列清单，承载场地、客户、金额等内部核对信息。
 *
 * 全程使用 rgb/rgba 字面量以符合新端静态门禁。
 */

export const POSTER_W = 750

export type ScheduleShareMode = 'external' | 'internal'

export interface DrawSchedulePosterOptions {
    mode: ScheduleShareMode
    year: number
    rangeLabel: string
    generatedAt: string
    brandName: string
    staff: StaffScheduleYearStaffInfo
    months: StaffScheduleYearMonthGroup[]
    totalCount: number
    totalIncome: number
    showMobile: boolean
    showVenue: boolean
    showCustomer: boolean
    showIncome: boolean
    images: { avatar: any | null; qr: any | null }
}

const PALETTE = {
    bgTop: 'rgb(30, 25, 20)',
    bgMid: 'rgb(20, 17, 15)',
    bgBottom: 'rgb(14, 12, 10)',
    frameFill: 'rgb(24, 20, 17)',
    gold: 'rgb(198, 161, 91)',
    goldBright: 'rgb(232, 206, 150)',
    goldSoft: 'rgb(217, 190, 130)',
    goldText: 'rgb(138, 100, 36)',
    goldLine: 'rgba(217, 190, 130, 0.34)',
    goldLineSoft: 'rgba(217, 190, 130, 0.16)',
    goldLineStrong: 'rgba(217, 190, 130, 0.56)',
    goldGlow: 'rgba(217, 190, 130, 0.16)',
    goldPillBg: 'rgba(198, 161, 91, 0.16)',
    goldPillBorder: 'rgba(217, 190, 130, 0.44)',
    ivoryTop: 'rgb(252, 248, 240)',
    ivoryBottom: 'rgb(245, 238, 226)',
    ivoryBorder: 'rgba(198, 161, 91, 0.30)',
    ivoryDivider: 'rgba(138, 100, 36, 0.16)',
    ivoryCellBg: 'rgba(198, 161, 91, 0.08)',
    ivoryCellBorder: 'rgba(138, 100, 36, 0.18)',
    ivoryTagBg: 'rgba(198, 161, 91, 0.11)',
    inkDark: 'rgb(26, 23, 20)',
    inkBody: 'rgb(56, 51, 46)',
    inkMuted: 'rgb(122, 114, 103)',
    warmWhite: 'rgb(252, 248, 240)',
    white: 'rgb(255, 255, 255)',
    whiteSoft: 'rgba(252, 248, 240, 0.72)',
    whiteMuted: 'rgba(252, 248, 240, 0.50)',
    crimson: 'rgb(163, 59, 44)',
    crimsonSoft: 'rgba(163, 59, 44, 0.12)',
    champagneSoft: 'rgba(198, 161, 91, 0.22)',
    info: 'rgb(70, 95, 122)',
    emerald: 'rgb(74, 132, 92)',
    qrBorder: 'rgba(217, 190, 130, 0.56)'
}

const FONT_SANS = '"PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif'
const FONT_SERIF = 'Georgia, "Songti SC", "STSong", "Times New Roman", serif'

const EXTERNAL_MAX_ITEMS = 140
const INTERNAL_MAX_ITEMS = 80

/* ============================ 通用绘制工具 ============================ */

function drawRoundedRect(
    ctx: any,
    x: number,
    y: number,
    w: number,
    h: number,
    r: number
): void {
    const radius = Math.min(r, w / 2, h / 2)
    ctx.beginPath()
    ctx.moveTo(x + radius, y)
    ctx.arcTo(x + w, y, x + w, y + h, radius)
    ctx.arcTo(x + w, y + h, x, y + h, radius)
    ctx.arcTo(x, y + h, x, y, radius)
    ctx.arcTo(x, y, x + w, y, radius)
    ctx.closePath()
}

function drawImageAspectFill(
    ctx: any,
    img: any,
    dx: number,
    dy: number,
    dw: number,
    dh: number,
    focusY = 0.3
): void {
    const iw = Number(img?.width || 0)
    const ih = Number(img?.height || 0)
    if (iw <= 0 || ih <= 0) {
        ctx.drawImage(img, dx, dy, dw, dh)
        return
    }
    const scale = Math.max(dw / iw, dh / ih)
    const sw = dw / scale
    const sh = dh / scale
    const sx = (iw - sw) / 2
    const sy = Math.max(0, Math.min(ih - sh, (ih - sh) * focusY))
    ctx.drawImage(img, sx, sy, sw, sh, dx, dy, dw, dh)
}

function drawSpacedText(
    ctx: any,
    text: string,
    x: number,
    y: number,
    letterSpacing: number,
    align: 'left' | 'right' | 'center' = 'left'
): void {
    const chars = [...text]
    const widths = chars.map((c) => Number(ctx.measureText(c)?.width || 0))
    const totalW =
        widths.reduce((sum, w) => sum + w, 0) + Math.max(0, chars.length - 1) * letterSpacing
    let cursor = x
    if (align === 'right') cursor = x - totalW
    if (align === 'center') cursor = x - totalW / 2
    ctx.textAlign = 'left'
    for (let i = 0; i < chars.length; i += 1) {
        ctx.fillText(chars[i], cursor, y)
        cursor += widths[i] + letterSpacing
    }
}

function drawFadingLine(
    ctx: any,
    x1: number,
    x2: number,
    y: number,
    midColor: string,
    lineWidth = 1
): void {
    const grad = ctx.createLinearGradient(x1, y, x2, y)
    grad.addColorStop(0, 'rgba(217, 190, 130, 0)')
    grad.addColorStop(0.18, midColor)
    grad.addColorStop(0.82, midColor)
    grad.addColorStop(1, 'rgba(217, 190, 130, 0)')
    ctx.strokeStyle = grad
    ctx.lineWidth = lineWidth
    ctx.beginPath()
    ctx.moveTo(x1, y)
    ctx.lineTo(x2, y)
    ctx.stroke()
}

function drawDiamond(ctx: any, cx: number, cy: number, r: number, color: string): void {
    ctx.save()
    ctx.fillStyle = color
    ctx.beginPath()
    ctx.moveTo(cx, cy - r)
    ctx.lineTo(cx + r, cy)
    ctx.lineTo(cx, cy + r)
    ctx.lineTo(cx - r, cy)
    ctx.closePath()
    ctx.fill()
    ctx.restore()
}

function drawCornerAccents(
    ctx: any,
    x: number,
    y: number,
    w: number,
    h: number,
    len: number,
    color: string
): void {
    ctx.save()
    ctx.strokeStyle = color
    ctx.lineWidth = 1.5
    const inset = 14
    const x1 = x + inset
    const y1 = y + inset
    const x2 = x + w - inset
    const y2 = y + h - inset

    ctx.beginPath()
    ctx.moveTo(x1, y1 + len)
    ctx.lineTo(x1, y1)
    ctx.lineTo(x1 + len, y1)
    ctx.stroke()
    ctx.beginPath()
    ctx.moveTo(x2 - len, y1)
    ctx.lineTo(x2, y1)
    ctx.lineTo(x2, y1 + len)
    ctx.stroke()
    ctx.beginPath()
    ctx.moveTo(x1, y2 - len)
    ctx.lineTo(x1, y2)
    ctx.lineTo(x1 + len, y2)
    ctx.stroke()
    ctx.beginPath()
    ctx.moveTo(x2 - len, y2)
    ctx.lineTo(x2, y2)
    ctx.lineTo(x2, y2 - len)
    ctx.stroke()
    ctx.restore()
}

function fitText(ctx: any, text: string, maxWidth: number): string {
    const clean = String(text || '').replace(/\s+/g, ' ').trim()
    if (!clean) return ''
    if (Number(ctx.measureText(clean)?.width || 0) <= maxWidth) return clean
    const chars = [...clean]
    while (chars.length > 0) {
        chars.pop()
        const next = `${chars.join('')}…`
        if (Number(ctx.measureText(next)?.width || 0) <= maxWidth) return next
    }
    return '…'
}

function formatPosterMobile(raw?: string): string {
    const clean = String(raw || '').replace(/\s+/g, '').trim()
    if (/^1\d{10}$/.test(clean)) {
        return `${clean.slice(0, 3)} ${clean.slice(3, 7)} ${clean.slice(7)}`
    }
    return String(raw || '').trim()
}

function itemDay(item: StaffScheduleYearItem): number {
    const day = Number(item?.day || 0)
    if (day > 0) return day
    const hit = /^\d{4}-\d{2}-(\d{2})$/.exec(String(item?.service_date || ''))
    return hit ? Number(hit[1]) : 0
}

/* ============================ 布局计划 ============================ */

interface ExternalRow {
    left: StaffScheduleYearItem
    right?: StaffScheduleYearItem
}

interface ExternalGroupPlan {
    month: number
    label: string
    count: number
    rows: ExternalRow[]
    top: number
    height: number
}

interface ExternalPlan {
    groups: ExternalGroupPlan[]
    overflowCount: number
    sheetX: number
    sheetW: number
    sheetInnerX: number
    sheetInnerW: number
    cellW: number
    sheetTop: number
    sheetHeight: number
    footerTop: number
    footerHeight: number
    totalHeight: number
}

interface InternalGroupPlan {
    month: number
    label: string
    count: number
    income: number
    items: StaffScheduleYearItem[]
    top: number
    height: number
}

interface InternalPlan {
    groups: InternalGroupPlan[]
    overflowCount: number
    sheetX: number
    sheetW: number
    sheetInnerX: number
    sheetInnerW: number
    sheetTop: number
    sheetHeight: number
    totalHeight: number
}

const EXT_HEADER_END_Y = 344
const EXT_SHEET_TOP = 358
const EXT_SHEET_X = 48
const EXT_SHEET_W = 654
const EXT_SHEET_PAD_TOP = 28
const EXT_SHEET_PAD_BOTTOM = 28
const EXT_SHEET_PAD_X = 30
const EXT_CELL_H = 76
const EXT_CELL_GAP_X = 16
const EXT_ROW_GAP = 12
const EXT_MONTH_HEAD_H = 46
const EXT_MONTH_GAP = 16
const EXT_NOTE_H = 64
const EXT_NOTE_GAP = 12
const EXT_FOOTER_GAP = 24
const EXT_FOOTER_H = 204
const EXT_BOTTOM_PAD = 36

const INT_HEADER_END_Y = 172
const INT_SHEET_TOP = 186
const INT_SHEET_X = 40
const INT_SHEET_W = 670
const INT_SHEET_PAD_TOP = 20
const INT_SHEET_PAD_BOTTOM = 20
const INT_SHEET_PAD_X = 24
const INT_MONTH_HEAD_H = 58
const INT_ROW_H = 78
const INT_MONTH_BOTTOM = 8
const INT_NOTE_H = 64
const INT_NOTE_GAP = 12
const INT_FOOTER_GAP = 44

function buildExternalPlan(options: DrawSchedulePosterOptions): ExternalPlan {
    const months = Array.isArray(options.months) ? options.months : []
    let totalAll = 0
    for (const group of months) {
        totalAll += Array.isArray(group?.items) ? group.items.length : 0
    }

    let remaining = EXTERNAL_MAX_ITEMS
    let drawnCount = 0
    const rowsPlan: Array<{
        month: number
        label: string
        count: number
        rows: ExternalRow[]
    }> = []
    for (const group of months) {
        const items = Array.isArray(group?.items) ? group.items : []
        if (!items.length || remaining <= 0) continue
        const slice = items.slice(0, remaining)
        if (!slice.length) continue
        remaining -= slice.length
        drawnCount += slice.length
        const rows: ExternalRow[] = []
        for (let i = 0; i < slice.length; i += 2) {
            rows.push({ left: slice[i], right: slice[i + 1] })
        }
        rowsPlan.push({
            month: Number(group.month),
            label: group.label || `${Number(group.month)}月`,
            count: slice.length,
            rows
        })
    }

    const sheetInnerW = EXT_SHEET_W - EXT_SHEET_PAD_X * 2
    const cellW = (sheetInnerW - EXT_CELL_GAP_X) / 2
    let cursorY = EXT_SHEET_TOP + EXT_SHEET_PAD_TOP
    const groups: ExternalGroupPlan[] = []
    for (const entry of rowsPlan) {
        const monthH =
            EXT_MONTH_HEAD_H +
            entry.rows.length * EXT_CELL_H +
            Math.max(0, entry.rows.length - 1) * EXT_ROW_GAP
        groups.push({ ...entry, top: cursorY, height: monthH })
        cursorY += monthH + EXT_MONTH_GAP
    }
    if (groups.length > 0) cursorY -= EXT_MONTH_GAP

    const overflowCount = Math.max(0, totalAll - drawnCount)
    let contentH = 0
    if (groups.length === 0) {
        contentH = 96
    } else {
        const last = groups[groups.length - 1]
        contentH = last.top + last.height - (EXT_SHEET_TOP + EXT_SHEET_PAD_TOP)
        if (overflowCount > 0) contentH += EXT_NOTE_GAP + EXT_NOTE_H
    }
    const sheetHeight = EXT_SHEET_PAD_TOP + contentH + EXT_SHEET_PAD_BOTTOM
    const footerTop = EXT_SHEET_TOP + sheetHeight + EXT_FOOTER_GAP
    const totalHeight = footerTop + EXT_FOOTER_H + EXT_BOTTOM_PAD

    return {
        groups,
        overflowCount,
        sheetX: EXT_SHEET_X,
        sheetW: EXT_SHEET_W,
        sheetInnerX: EXT_SHEET_X + EXT_SHEET_PAD_X,
        sheetInnerW,
        cellW,
        sheetTop: EXT_SHEET_TOP,
        sheetHeight,
        footerTop,
        footerHeight: EXT_FOOTER_H,
        totalHeight
    }
}

function buildInternalPlan(options: DrawSchedulePosterOptions): InternalPlan {
    const months = Array.isArray(options.months) ? options.months : []
    let totalAll = 0
    for (const group of months) {
        totalAll += Array.isArray(group?.items) ? group.items.length : 0
    }

    let remaining = INTERNAL_MAX_ITEMS
    let drawnCount = 0
    const sheetInnerW = INT_SHEET_W - INT_SHEET_PAD_X * 2
    let cursorY = INT_SHEET_TOP + INT_SHEET_PAD_TOP
    const groups: InternalGroupPlan[] = []

    for (const group of months) {
        const items = Array.isArray(group?.items) ? group.items : []
        if (!items.length || remaining <= 0) continue
        const slice = items.slice(0, remaining)
        if (!slice.length) continue
        remaining -= slice.length
        drawnCount += slice.length
        const income = Number(group.income || 0)
        const height = INT_MONTH_HEAD_H + slice.length * INT_ROW_H + INT_MONTH_BOTTOM
        groups.push({
            month: Number(group.month),
            label: group.label || `${Number(group.month)}月`,
            count: slice.length,
            income,
            items: slice,
            top: cursorY,
            height
        })
        cursorY += height
    }

    const overflowCount = Math.max(0, totalAll - drawnCount)
    let contentH = 0
    if (groups.length === 0) {
        contentH = 96
    } else {
        const last = groups[groups.length - 1]
        contentH = last.top + last.height - (INT_SHEET_TOP + INT_SHEET_PAD_TOP)
        if (overflowCount > 0) contentH += INT_NOTE_GAP + INT_NOTE_H
    }
    const sheetHeight = INT_SHEET_PAD_TOP + contentH + INT_SHEET_PAD_BOTTOM
    const totalHeight =
        INT_SHEET_TOP + sheetHeight + INT_FOOTER_GAP + 14 + 28

    return {
        groups,
        overflowCount,
        sheetX: INT_SHEET_X,
        sheetW: INT_SHEET_W,
        sheetInnerX: INT_SHEET_X + INT_SHEET_PAD_X,
        sheetInnerW,
        sheetTop: INT_SHEET_TOP,
        sheetHeight,
        totalHeight
    }
}

/** 留出档期条目上限保护所需的余量计算（纯高度，与内容折行无关） */
export function measureSchedulePosterHeight(ctx: any, options: DrawSchedulePosterOptions): number {
    void ctx
    if (options.mode === 'internal') {
        return buildInternalPlan(options).totalHeight
    }
    return buildExternalPlan(options).totalHeight
}

export function resolveAdaptiveDpr(logicalHeight: number): number {
    if (logicalHeight <= 2200) return 2
    if (logicalHeight <= 3400) return 1.5
    return 1
}

/* ============================ 对外查档版 ============================ */

function drawExternalPoster(
    ctx: any,
    options: DrawSchedulePosterOptions,
    plan: ExternalPlan
): void {
    const { staff, images, year } = options
    const { totalHeight, sheetX, sheetW, sheetInnerX, sheetInnerW, cellW, sheetTop, sheetHeight } =
        plan

    // 1. 整体暗墨底 + 顶部追光
    const bgGrad = ctx.createLinearGradient(0, 0, 0, totalHeight)
    bgGrad.addColorStop(0, PALETTE.bgTop)
    bgGrad.addColorStop(0.5, PALETTE.bgMid)
    bgGrad.addColorStop(1, PALETTE.bgBottom)
    ctx.fillStyle = bgGrad
    ctx.fillRect(0, 0, POSTER_W, totalHeight)

    const glow = ctx.createRadialGradient(POSTER_W / 2, 210, 20, POSTER_W / 2, 210, 360)
    glow.addColorStop(0, PALETTE.goldGlow)
    glow.addColorStop(1, 'rgba(217, 190, 130, 0)')
    ctx.fillStyle = glow
    ctx.fillRect(0, 0, POSTER_W, 540)

    // 2. 精装外框 + 四角折角
    const frameX = 24
    const frameY = 24
    const frameW = POSTER_W - 48
    const frameH = totalHeight - 48
    ctx.fillStyle = PALETTE.frameFill
    drawRoundedRect(ctx, frameX, frameY, frameW, frameH, 24)
    ctx.fill()
    ctx.strokeStyle = PALETTE.goldLine
    ctx.lineWidth = 1.5
    ctx.stroke()
    drawCornerAccents(ctx, frameX, frameY, frameW, frameH, 16, PALETTE.goldLineStrong)

    // 3. 顶部品牌眉题
    const safeBrand = String(options.brandName || '婚礼服务工作台').trim()
    ctx.fillStyle = PALETTE.goldSoft
    ctx.font = `500 20px ${FONT_SANS}`
    ctx.textAlign = 'left'
    ctx.fillText(safeBrand, 58, 72)

    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 15px ${FONT_SERIF}`
    drawSpacedText(ctx, 'SCHEDULE CARD', POSTER_W - 58, 71, 2.5, 'right')
    drawFadingLine(ctx, 56, POSTER_W - 56, 92, PALETTE.goldLine, 1)

    // 4. 头像 + 姓名 + 职业 + 档期标题 + 范围 + 迷你图例
    const avSize = 112
    const avX = 58
    const avY = 120
    ctx.save()
    ctx.beginPath()
    ctx.arc(avX + avSize / 2, avY + avSize / 2, avSize / 2 + 5, 0, Math.PI * 2)
    ctx.strokeStyle = PALETTE.goldSoft
    ctx.lineWidth = 1.5
    ctx.stroke()
    ctx.restore()

    ctx.save()
    ctx.beginPath()
    ctx.arc(avX + avSize / 2, avY + avSize / 2, avSize / 2, 0, Math.PI * 2)
    ctx.clip()
    if (images.avatar) {
        drawImageAspectFill(ctx, images.avatar, avX, avY, avSize, avSize, 0.26)
    } else {
        const fbGrad = ctx.createLinearGradient(avX, avY, avX + avSize, avY + avSize)
        fbGrad.addColorStop(0, PALETTE.goldBright)
        fbGrad.addColorStop(1, PALETTE.goldText)
        ctx.fillStyle = fbGrad
        ctx.fillRect(avX, avY, avSize, avSize)
        ctx.fillStyle = PALETTE.inkDark
        ctx.font = `600 42px ${FONT_SERIF}`
        ctx.textAlign = 'center'
        ctx.fillText((staff?.name || '师').slice(0, 1), avX + avSize / 2, avY + avSize / 2 + 15)
    }
    ctx.restore()

    const infoX = avX + avSize + 26
    ctx.textAlign = 'left'
    ctx.fillStyle = PALETTE.warmWhite
    ctx.font = `600 36px ${FONT_SANS}`
    ctx.fillText(fitText(ctx, staff?.name || '服务老师', 420), infoX, 166)

    ctx.fillStyle = PALETTE.goldBright
    ctx.font = `500 22px ${FONT_SANS}`
    ctx.fillText(fitText(ctx, staff?.category_name || '认证婚礼人', 420), infoX, 200)

    ctx.fillStyle = PALETTE.warmWhite
    ctx.font = `600 32px ${FONT_SANS}`
    ctx.fillText(`${Number(year) || 0}年 已定档期表`, infoX, 246)

    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 19px ${FONT_SANS}`
    ctx.fillText(fitText(ctx, options.rangeLabel || '全年档期', 420), infoX, 280)

    // 迷你图例
    const legendY = 314
    ctx.fillStyle = PALETTE.crimson
    ctx.beginPath()
    ctx.arc(infoX + 5, legendY, 5, 0, Math.PI * 2)
    ctx.fill()
    ctx.fillStyle = PALETTE.whiteSoft
    ctx.font = `400 17px ${FONT_SANS}`
    ctx.fillText('已定', infoX + 18, legendY + 6)

    const secondDotX = infoX + 82
    ctx.fillStyle = PALETTE.gold
    ctx.beginPath()
    ctx.arc(secondDotX + 5, legendY, 5, 0, Math.PI * 2)
    ctx.fill()
    ctx.fillStyle = PALETTE.whiteSoft
    ctx.font = `400 17px ${FONT_SANS}`
    ctx.fillText('商单', secondDotX + 18, legendY + 6)

    // 5. 中部暖象牙信笺卡
    const sheetGrad = ctx.createLinearGradient(0, sheetTop, 0, sheetTop + sheetHeight)
    sheetGrad.addColorStop(0, PALETTE.ivoryTop)
    sheetGrad.addColorStop(1, PALETTE.ivoryBottom)
    ctx.fillStyle = sheetGrad
    drawRoundedRect(ctx, sheetX, sheetTop, sheetW, sheetHeight, 16)
    ctx.fill()
    ctx.strokeStyle = PALETTE.ivoryBorder
    ctx.lineWidth = 1.2
    ctx.stroke()

    if (plan.groups.length === 0) {
        ctx.fillStyle = PALETTE.inkMuted
        ctx.font = `400 21px ${FONT_SANS}`
        ctx.textAlign = 'center'
        ctx.fillText('本年度暂无已定档期', POSTER_W / 2, sheetTop + EXT_SHEET_PAD_TOP + 56)
    } else {
        for (const group of plan.groups) {
            const title = `── ${group.month}月 · 已定 ${group.count} 场 ──`
            ctx.fillStyle = PALETTE.goldText
            ctx.font = `500 20px ${FONT_SANS}`
            ctx.textAlign = 'center'
            ctx.fillText(title, sheetInnerX + sheetInnerW / 2, group.top + 30)

            let rowTop = group.top + EXT_MONTH_HEAD_H
            for (const row of group.rows) {
                const cells: Array<{ item: StaffScheduleYearItem; col: number }> = [
                    { item: row.left, col: 0 }
                ]
                if (row.right) cells.push({ item: row.right, col: 1 })
                for (const cell of cells) {
                    const cellX = sheetInnerX + cell.col * (cellW + EXT_CELL_GAP_X)
                    const cellY = rowTop
                    ctx.fillStyle = PALETTE.ivoryCellBg
                    drawRoundedRect(ctx, cellX, cellY, cellW, EXT_CELL_H, 12)
                    ctx.fill()
                    ctx.strokeStyle = PALETTE.ivoryCellBorder
                    ctx.lineWidth = 1
                    ctx.stroke()

                    const day = itemDay(cell.item)
                    const lunar = formatLunarWeek(String(cell.item.service_date || ''))
                    ctx.textAlign = 'left'
                    ctx.fillStyle = PALETTE.inkDark
                    ctx.font = `600 24px ${FONT_SANS}`
                    ctx.fillText(`${day}日`, cellX + 14, cellY + 32)
                    ctx.fillStyle = PALETTE.inkMuted
                    ctx.font = `400 15px ${FONT_SANS}`
                    ctx.fillText(fitText(ctx, lunar.lunarWeekText, cellW - 88), cellX + 14, cellY + 57)

                    const isCommercial =
                        cell.item.kind === 'commercial' || Boolean(cell.item.is_commercial)
                    const pillW = 54
                    const pillH = 26
                    const pillX = cellX + cellW - 14 - pillW
                    const pillY = cellY + (EXT_CELL_H - pillH) / 2
                    ctx.fillStyle = isCommercial ? PALETTE.champagneSoft : PALETTE.crimsonSoft
                    drawRoundedRect(ctx, pillX, pillY, pillW, pillH, 13)
                    ctx.fill()
                    ctx.fillStyle = isCommercial ? PALETTE.goldText : PALETTE.crimson
                    ctx.font = `600 15px ${FONT_SANS}`
                    ctx.textAlign = 'center'
                    ctx.fillText(isCommercial ? '商单' : '已定', pillX + pillW / 2, pillY + 18)
                }
                rowTop += EXT_CELL_H + EXT_ROW_GAP
            }
        }

        if (plan.overflowCount > 0) {
            const lastGroup = plan.groups[plan.groups.length - 1]
            const noteTop = lastGroup.top + lastGroup.height + EXT_NOTE_GAP
            ctx.fillStyle = PALETTE.ivoryTagBg
            drawRoundedRect(
                ctx,
                sheetInnerX,
                noteTop,
                sheetInnerW,
                EXT_NOTE_H,
                12
            )
            ctx.fill()
            ctx.fillStyle = PALETTE.goldText
            ctx.font = `500 18px ${FONT_SANS}`
            ctx.textAlign = 'center'
            ctx.fillText(
                `其余 ${plan.overflowCount} 条档期请按月分批导出`,
                sheetInnerX + sheetInnerW / 2,
                noteTop + 38
            )
        }
    }

    // 6. 底部转化带
    const { footerTop, footerHeight } = plan
    drawFadingLine(ctx, 56, POSTER_W - 56, footerTop - 6, PALETTE.goldLine, 1)
    drawDiamond(ctx, POSTER_W / 2, footerTop - 6, 4.5, PALETTE.goldSoft)

    const hasQr = Boolean(images.qr)
    const qrBoxSize = 162
    const qrX = POSTER_W - 56 - qrBoxSize
    const qrY = footerTop + 21
    if (hasQr) {
        ctx.fillStyle = PALETTE.white
        drawRoundedRect(ctx, qrX, qrY, qrBoxSize, qrBoxSize, 16)
        ctx.fill()
        ctx.strokeStyle = PALETTE.qrBorder
        ctx.lineWidth = 1.5
        ctx.stroke()
        ctx.drawImage(images.qr, qrX + 10, qrY + 10, qrBoxSize - 20, qrBoxSize - 20)
    }

    const mobile = formatPosterMobile(staff?.mobile)
    const showMobileText = Boolean(options.showMobile && mobile)
    const subText = showMobileText ? mobile : '查看实时可约档期与精选作品'
    const centerY = footerTop + footerHeight / 2

    if (hasQr) {
        const leftX = 58
        const leftMaxW = qrX - leftX - 24
        ctx.textAlign = 'left'
        ctx.fillStyle = PALETTE.warmWhite
        ctx.font = `600 28px ${FONT_SANS}`
        ctx.fillText(fitText(ctx, '长按或微信扫码查档直约', leftMaxW), leftX, centerY - 12)
        ctx.fillStyle = showMobileText ? PALETTE.goldBright : PALETTE.whiteMuted
        ctx.font = showMobileText ? `600 24px ${FONT_SERIF}` : `400 19px ${FONT_SANS}`
        ctx.fillText(fitText(ctx, subText, leftMaxW), leftX, centerY + 26)
    } else {
        ctx.textAlign = 'center'
        ctx.fillStyle = PALETTE.warmWhite
        ctx.font = `600 30px ${FONT_SANS}`
        ctx.fillText(fitText(ctx, '欢迎随时联系咨询实时档期', 600), POSTER_W / 2, centerY - 14)
        ctx.fillStyle = showMobileText ? PALETTE.goldBright : PALETTE.whiteMuted
        ctx.font = showMobileText ? `600 26px ${FONT_SERIF}` : `400 20px ${FONT_SANS}`
        ctx.fillText(fitText(ctx, subText, 600), POSTER_W / 2, centerY + 28)
    }
    ctx.textAlign = 'left'
}

/* ============================ 内部明细版 ============================ */

function tagColor(tagLabel: string): string {
    if (tagLabel === '商单') return PALETTE.goldText
    if (tagLabel === '预占') return PALETTE.info
    if (tagLabel === '线下') return PALETTE.emerald
    return PALETTE.crimson
}

function drawInternalPoster(
    ctx: any,
    options: DrawSchedulePosterOptions,
    plan: InternalPlan
): void {
    const { staff, months, totalCount, totalIncome } = options
    const { totalHeight, sheetX, sheetW, sheetInnerX, sheetInnerW, sheetTop, sheetHeight } = plan
    const showIncome = Boolean(options.showIncome)
    const showVenue = Boolean(options.showVenue)
    const showCustomer = Boolean(options.showCustomer)

    // 1. 暖曜石底
    const bgGrad = ctx.createLinearGradient(0, 0, 0, totalHeight)
    bgGrad.addColorStop(0, PALETTE.bgTop)
    bgGrad.addColorStop(0.5, PALETTE.bgMid)
    bgGrad.addColorStop(1, PALETTE.bgBottom)
    ctx.fillStyle = bgGrad
    ctx.fillRect(0, 0, POSTER_W, totalHeight)

    // 2. 精简页眉
    const staffName = String(staff?.name || '服务老师').trim()
    ctx.textAlign = 'left'
    ctx.fillStyle = PALETTE.warmWhite
    ctx.font = `600 32px ${FONT_SANS}`
    ctx.fillText(
        fitText(ctx, `${staffName} · ${Number(options.year) || 0}年 档期明细表`, 470),
        48,
        80
    )

    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 19px ${FONT_SANS}`
    ctx.fillText(fitText(ctx, options.rangeLabel || '全年档期', 470), 48, 118)

    // 总览徽章
    const badgeLine1 = `共计 ${Number(totalCount) || 0} 单`
    const hasBadgeMoney = showIncome && Number(totalIncome) > 0
    const badgeLine2 = hasBadgeMoney ? `预估 ¥${formatIncomeNumber(Number(totalIncome))}` : ''
    ctx.font = `600 20px ${FONT_SANS}`
    const badgeW1 = Number(ctx.measureText(badgeLine1)?.width || 0)
    ctx.font = `500 17px ${FONT_SANS}`
    const badgeW2 = badgeLine2 ? Number(ctx.measureText(badgeLine2)?.width || 0) : 0
    const badgeW = Math.max(168, Math.max(badgeW1, badgeW2) + 40)
    const badgeH = hasBadgeMoney ? 66 : 44
    const badgeX = POSTER_W - 48 - badgeW
    const badgeY = 46
    ctx.fillStyle = PALETTE.goldPillBg
    drawRoundedRect(ctx, badgeX, badgeY, badgeW, badgeH, 12)
    ctx.fill()
    ctx.strokeStyle = PALETTE.goldPillBorder
    ctx.lineWidth = 1
    ctx.stroke()
    ctx.textAlign = 'center'
    ctx.fillStyle = PALETTE.goldBright
    ctx.font = `600 20px ${FONT_SANS}`
    ctx.fillText(badgeLine1, badgeX + badgeW / 2, badgeY + 28)
    if (hasBadgeMoney) {
        ctx.fillStyle = PALETTE.goldSoft
        ctx.font = `500 17px ${FONT_SANS}`
        ctx.fillText(badgeLine2, badgeX + badgeW / 2, badgeY + 54)
    }

    // 3. 暖象牙三列清单卡
    const sheetGrad = ctx.createLinearGradient(0, sheetTop, 0, sheetTop + sheetHeight)
    sheetGrad.addColorStop(0, PALETTE.ivoryTop)
    sheetGrad.addColorStop(1, PALETTE.ivoryBottom)
    ctx.fillStyle = sheetGrad
    drawRoundedRect(ctx, sheetX, sheetTop, sheetW, sheetHeight, 18)
    ctx.fill()
    ctx.strokeStyle = PALETTE.ivoryBorder
    ctx.lineWidth = 1.2
    ctx.stroke()

    if (plan.groups.length === 0) {
        ctx.fillStyle = PALETTE.inkMuted
        ctx.font = `400 21px ${FONT_SANS}`
        ctx.textAlign = 'center'
        ctx.fillText('所选范围内暂无档期', POSTER_W / 2, sheetTop + INT_SHEET_PAD_TOP + 56)
    } else {
        const leftW = 190
        const rightW = 156
        const colGap = 12
        const midX = sheetInnerX + leftW + colGap
        const midW = sheetInnerW - leftW - rightW - colGap * 2
        const rightX = sheetInnerX + sheetInnerW

        for (const group of plan.groups) {
            // 月头分隔带
            ctx.textAlign = 'left'
            ctx.fillStyle = PALETTE.goldText
            ctx.font = `600 20px ${FONT_SANS}`
            ctx.fillText(`—— ${group.month}月 ——`, sheetInnerX, group.top + 36)

            let rightText = `共计 ${group.count} 单`
            if (showIncome && Number(group.income) > 0) {
                rightText += ` · 预估 ¥${formatIncomeNumber(Number(group.income))}`
            }
            ctx.textAlign = 'right'
            ctx.fillStyle = PALETTE.inkMuted
            ctx.font = `500 17px ${FONT_SANS}`
            ctx.fillText(rightText, rightX, group.top + 35)

            ctx.strokeStyle = PALETTE.ivoryDivider
            ctx.lineWidth = 1
            ctx.beginPath()
            ctx.moveTo(sheetInnerX, group.top + INT_MONTH_HEAD_H - 10)
            ctx.lineTo(rightX, group.top + INT_MONTH_HEAD_H - 10)
            ctx.stroke()

            let rowTop = group.top + INT_MONTH_HEAD_H
            group.items.forEach((item, idx) => {
                const isLast = idx === group.items.length - 1
                const lunar = formatLunarWeek(String(item.service_date || ''))

                // 左列：日期 + 标签，第二行农历周几
                const dayText = `${itemDay(item)}日`
                ctx.textAlign = 'left'
                ctx.fillStyle = PALETTE.inkDark
                ctx.font = `600 24px ${FONT_SANS}`
                ctx.fillText(dayText, sheetInnerX, rowTop + 34)
                const dayW = Number(ctx.measureText(dayText)?.width || 0)
                const tagText = item.tag_label ? `(${item.tag_label})` : ''
                if (tagText) {
                    ctx.fillStyle = tagColor(String(item.tag_label))
                    ctx.font = `500 16px ${FONT_SANS}`
                    ctx.fillText(tagText, sheetInnerX + dayW + 6, rowTop + 33)
                }
                ctx.fillStyle = PALETTE.inkMuted
                ctx.font = `400 16px ${FONT_SANS}`
                ctx.fillText(fitText(ctx, lunar.lunarWeekText, leftW), sheetInnerX, rowTop + 60)

                // 中列：场地 / 套餐
                const midText = showVenue
                    ? String(item.venue_text || item.region_text || '—')
                    : String(item.service_title || '已排期')
                ctx.textAlign = 'left'
                ctx.fillStyle = PALETTE.inkBody
                ctx.font = `400 20px ${FONT_SANS}`
                ctx.fillText(fitText(ctx, midText, midW), midX, rowTop + 46)

                // 右列：客户 / 金额 / 状态
                ctx.textAlign = 'right'
                if (showCustomer) {
                    ctx.fillStyle = PALETTE.inkDark
                    ctx.font = `500 20px ${FONT_SANS}`
                    ctx.fillText(
                        fitText(ctx, String(item.customer_name || '—'), rightW),
                        rightX,
                        rowTop + 32
                    )
                    const second =
                        showIncome && item.has_amount
                            ? `¥${formatIncomeNumber(Number(item.amount))}`
                            : String(item.status_label || '')
                    ctx.fillStyle =
                        showIncome && item.has_amount ? PALETTE.goldText : PALETTE.inkMuted
                    ctx.font = `400 17px ${FONT_SANS}`
                    ctx.fillText(fitText(ctx, second, rightW), rightX, rowTop + 58)
                } else {
                    const single =
                        showIncome && item.has_amount
                            ? `¥${formatIncomeNumber(Number(item.amount))}`
                            : String(item.status_label || '')
                    ctx.fillStyle =
                        showIncome && item.has_amount ? PALETTE.goldText : PALETTE.inkDark
                    ctx.font = `500 19px ${FONT_SANS}`
                    ctx.fillText(fitText(ctx, single, rightW), rightX, rowTop + 46)
                }

                if (!isLast) {
                    ctx.strokeStyle = PALETTE.ivoryDivider
                    ctx.lineWidth = 1
                    ctx.beginPath()
                    ctx.moveTo(sheetInnerX, rowTop + INT_ROW_H)
                    ctx.lineTo(rightX, rowTop + INT_ROW_H)
                    ctx.stroke()
                }
                rowTop += INT_ROW_H
            })
        }

        if (plan.overflowCount > 0) {
            const lastGroup = plan.groups[plan.groups.length - 1]
            const noteTop = lastGroup.top + lastGroup.height + INT_NOTE_GAP
            ctx.fillStyle = PALETTE.ivoryTagBg
            drawRoundedRect(ctx, sheetInnerX, noteTop, sheetInnerW, INT_NOTE_H, 12)
            ctx.fill()
            ctx.fillStyle = PALETTE.goldText
            ctx.font = `500 18px ${FONT_SANS}`
            ctx.textAlign = 'center'
            ctx.fillText(
                `其余 ${plan.overflowCount} 条档期请按月分批导出`,
                sheetInnerX + sheetInnerW / 2,
                noteTop + 38
            )
        }
    }

    // 4. 轻量页脚
    ctx.textAlign = 'center'
    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 17px ${FONT_SANS}`
    ctx.fillText(
        `生成于 ${options.generatedAt || ''} · 仅供内部核对使用`,
        POSTER_W / 2,
        sheetTop + sheetHeight + INT_FOOTER_GAP
    )
    ctx.textAlign = 'left'

    // 使用 months 变量以保持入参结构一致（内部字段由 options 传入）
    void months
}

export function drawSchedulePoster(ctx: any, options: DrawSchedulePosterOptions): number {
    ctx.textBaseline = 'alphabetic'
    if (options.mode === 'internal') {
        const plan = buildInternalPlan(options)
        drawInternalPoster(ctx, options, plan)
        return plan.totalHeight
    }
    const plan = buildExternalPlan(options)
    drawExternalPoster(ctx, options, plan)
    return plan.totalHeight
}

/** 仅用于让类型检查器保留内部条目字段引用（不会被执行） */
export type SchedulePosterMonthGroup = StaffScheduleYearMonthGroup
