import type { StaffBusinessCard } from '@/api/staff'

/**
 * 服务人员电子名片海报绘制引擎（高定黑金礼帖 · Editorial Card）。
 *
 * 设计特点：
 * - 单一精装礼帖外框，暖曜石黑金 + 暖象牙信笺一体融合，告别三段割裂盒子；
 * - 智能双态头图：有封面/作品大片时呈电影感宽幅封面，无封面时呈居中追光雕塑肖像；
 * - 动态高度自适应：根据徽章、标签、简介行数与作品数量自动收紧留白，无大片空洞；
 * - 指标智能筛选：隐藏「0 场」尴尬数据，自动规范化报价货币符号与千分位；
 * - 完整工作手机号 3-4-4 分组高亮展示 + 高清专属个人主页小程序码。
 *
 * 全程使用 rgb/rgba 字面量以符合新端静态门禁。
 */

export const CARD_W = 750
export const CARD_DPR = 2

export interface CardCanvasImages {
    avatar: any | null
    hero: any | null
    qr: any
    works: any[]
}

export interface DrawBusinessCardOptions {
    card: StaffBusinessCard
    brandName: string
    images: CardCanvasImages
}

export const PALETTE = {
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
    ivoryTagBg: 'rgba(198, 161, 91, 0.11)',
    ivoryTagBorder: 'rgba(138, 100, 36, 0.28)',
    quoteGold: 'rgba(198, 161, 91, 0.32)',
    inkDark: 'rgb(26, 23, 20)',
    inkBody: 'rgb(56, 51, 46)',
    inkMuted: 'rgb(122, 114, 103)',
    warmWhite: 'rgb(252, 248, 240)',
    white: 'rgb(255, 255, 255)',
    whiteSoft: 'rgba(252, 248, 240, 0.72)',
    whiteMuted: 'rgba(252, 248, 240, 0.50)',
    telBg: 'rgba(217, 190, 130, 0.12)',
    telBorder: 'rgba(217, 190, 130, 0.34)',
    emeraldDot: 'rgb(74, 132, 92)',
    heroShadeTop: 'rgba(20, 17, 15, 0.04)',
    heroShadeMid: 'rgba(20, 17, 15, 0.42)',
    heroShadeBottom: 'rgba(20, 17, 15, 0.92)'
}

const FONT_SANS = '"PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif'
const FONT_SERIF = 'Georgia, "Songti SC", "STSong", "Times New Roman", serif'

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
    focusY = 0.38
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

/** 格式化报价：纯数字自动补 ¥ 与千分位，增强高定礼帖质感 */
export function formatCardPrice(priceText?: string): string {
    const raw = String(priceText || '').trim()
    if (!raw) return '详询报价'
    const pureNum = raw.match(/^(\d+(?:\.\d{1,2})?)$/)
    if (pureNum) {
        const num = Number(pureNum[1])
        if (Number.isFinite(num) && num > 0) {
            return `¥${num.toLocaleString('en-US', { maximumFractionDigits: 0 })}`
        }
    }
    const yenNum = raw.match(/^([¥￥])\s*(\d+(?:\.\d{1,2})?)(.*)$/)
    if (yenNum) {
        const num = Number(yenNum[2])
        if (Number.isFinite(num) && num > 0) {
            return `¥${num.toLocaleString('en-US', { maximumFractionDigits: 0 })}${yenNum[3] || ''}`
        }
    }
    return raw
}

/** 完整手机号做 3-4-4 呼吸间距，完整无隐藏且一眼可读 */
export function formatCardMobile(mobile?: string): string {
    const clean = String(mobile || '').trim()
    if (!clean) return ''
    if (/^1\d{10}$/.test(clean)) {
        return `${clean.slice(0, 3)} ${clean.slice(3, 7)} ${clean.slice(7)}`
    }
    return clean
}

/** 二字中文姓名加轻盈字间距，更具杂志主理人质感 */
function formatDisplayName(name: string): string {
    const clean = String(name || '服务老师').trim()
    if (/^[\u4e00-\u9fa5]{2}$/.test(clean)) {
        return `${clean[0]}  ${clean[1]}`
    }
    return clean
}

function wrapLines(ctx: any, text: string, maxWidth: number, maxLines: number): string[] {
    const clean = String(text || '').replace(/\s+/g, ' ').trim()
    if (!clean) return []
    const chars = [...clean]
    const lines: string[] = []
    let current = ''

    for (let i = 0; i < chars.length; i += 1) {
        const next = current + chars[i]
        const w = Number(ctx.measureText(next)?.width || 0)
        if (w > maxWidth && current) {
            if (lines.length + 1 >= maxLines) {
                lines.push(current.slice(0, Math.max(1, current.length - 1)) + '…')
                return lines
            }
            lines.push(current.trimEnd())
            current = chars[i] === ' ' ? '' : chars[i]
        } else {
            current = next
        }
    }
    if (current && lines.length < maxLines) {
        lines.push(current)
    }
    return lines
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

    // 左上
    ctx.beginPath()
    ctx.moveTo(x1, y1 + len)
    ctx.lineTo(x1, y1)
    ctx.lineTo(x1 + len, y1)
    ctx.stroke()
    // 右上
    ctx.beginPath()
    ctx.moveTo(x2 - len, y1)
    ctx.lineTo(x2, y1)
    ctx.lineTo(x2, y1 + len)
    ctx.stroke()
    // 左下
    ctx.beginPath()
    ctx.moveTo(x1, y2 - len)
    ctx.lineTo(x1, y2)
    ctx.lineTo(x1 + len, y2)
    ctx.stroke()
    // 右下
    ctx.beginPath()
    ctx.moveTo(x2 - len, y2)
    ctx.lineTo(x2, y2)
    ctx.lineTo(x2, y2 - len)
    ctx.stroke()
    ctx.restore()
}

interface MetricCell {
    label: string
    value: string
    unit?: string
    accent?: 'gold' | 'emerald' | 'ink'
    serif?: boolean
}

function buildMetrics(data: StaffBusinessCard): MetricCell[] {
    const s = data.staff
    const metrics: MetricCell[] = [
        {
            label: '参考报价',
            value: formatCardPrice(s.price_text),
            accent: 'gold',
            serif: true
        }
    ]

    const orderCount = Number(s.order_count || 0)
    const ratingNum = Number(s.rating || 5)

    // 姓名下方已展示从业年限，这里有完单时展服务场次，未完单时展综合口碑，避免「0 场」与资历重复
    if (orderCount > 0) {
        metrics.push({
            label: '累计服务',
            value: `${orderCount}`,
            unit: '场',
            accent: 'ink',
            serif: true
        })
    } else {
        metrics.push({
            label: '综合口碑',
            value: ratingNum.toFixed(1),
            unit: '分',
            accent: 'ink',
            serif: true
        })
    }

    const availDays = Number(data.available_days_14d || 0)
    if (availDays > 0) {
        metrics.push({
            label: '近14日档期',
            value: `${availDays}`,
            unit: '天可约',
            accent: 'emerald',
            serif: true
        })
    } else if (orderCount > 0) {
        metrics.push({
            label: '综合口碑',
            value: ratingNum.toFixed(1),
            unit: '分',
            accent: 'ink',
            serif: true
        })
    } else {
        metrics.push({
            label: '预约响应',
            value: '直约',
            accent: 'emerald',
            serif: false
        })
    }

    return metrics
}

function buildBadges(data: StaffBusinessCard): Array<{ label: string; team: boolean }> {
    const adminBadges = Array.isArray(data.staff.admin_badges)
        ? data.staff.admin_badges.slice(0, 3)
        : []
    return [
        ...adminBadges.map((b) => ({
            label: String(b?.name || '').trim().slice(0, 8),
            team: false
        })),
        ...(data.staff.team_badge?.label
            ? [{ label: String(data.staff.team_badge.label).trim().slice(0, 8), team: true }]
            : [])
    ].filter((b) => Boolean(b.label))
}

/**
 * 预先测算动态画布总高度，保证任何内容组合下留白黄金均衡，绝不留死白或裁剪溢出。
 */
export function measureBusinessCardHeight(
    ctx: any,
    options: DrawBusinessCardOptions
): {
    totalHeight: number
    hasHeroPhoto: boolean
    badges: Array<{ label: string; team: boolean }>
    tags: string[]
    introLines: string[]
    workImgs: any[]
    headerEndY: number
    sheetTop: number
    sheetHeight: number
    footerTop: number
} {
    const { card, images } = options
    const hasHeroPhoto = Boolean(images.hero)
    const badges = buildBadges(card)
    const tags = Array.isArray(card.staff.tags)
        ? card.staff.tags
              .map((t) => String(t || '').trim().slice(0, 8))
              .filter(Boolean)
              .slice(0, 4)
        : []
    const workImgs = (images.works || []).filter(Boolean).slice(0, 3)

    // 顶部品牌栏 + 人物区高度
    let headerEndY: number
    if (hasHeroPhoto) {
        // 品牌眉题(100) + 大片画幅(360) + 底部微留白(20)
        headerEndY = 480
    } else {
        // 品牌眉题(106) + 居中大圆头像(168+间距) + 姓名 + 角色行 + 可选徽章行
        headerEndY = badges.length > 0 ? 464 : 422
    }

    // 中部暖象牙信笺内容高度测算
    const sheetTop = headerEndY + 14
    const sheetInnerPadTop = 28
    const metricStripH = 92
    const tagsBlockH = tags.length > 0 ? 52 : 0

    const introText =
        card.staff.intro || card.staff.service_desc || '专注每一场婚礼的现场呈现与细节把控。'
    ctx.font = `400 23px ${FONT_SANS}`
    const introMaxW = CARD_W - 180
    const introLines = wrapLines(ctx, introText, introMaxW, 4)
    const introLineH = 38
    const introBlockH = Math.max(1, introLines.length) * introLineH + 6

    const worksBlockH = workImgs.length >= 2 ? 152 : 0
    const sheetInnerPadBottom = 32

    const sheetHeight =
        sheetInnerPadTop +
        metricStripH +
        24 +
        tagsBlockH +
        introBlockH +
        (worksBlockH > 0 ? 22 + worksBlockH : 0) +
        sheetInnerPadBottom

    const footerTop = sheetTop + sheetHeight + 24
    const footerHeight = 204
    const bottomOuterPad = 36
    const totalHeight = footerTop + footerHeight + bottomOuterPad

    return {
        totalHeight,
        hasHeroPhoto,
        badges,
        tags,
        introLines,
        workImgs,
        headerEndY,
        sheetTop,
        sheetHeight,
        footerTop
    }
}

/**
 * 渲染完整高定黑金电子名片到 Canvas 2D 上下文（逻辑坐标 750 × totalHeight）。
 * 返回最终逻辑高度。
 */
export function drawBusinessCard(ctx: any, options: DrawBusinessCardOptions): number {
    const layout = measureBusinessCardHeight(ctx, options)
    const {
        totalHeight,
        hasHeroPhoto,
        badges,
        tags,
        introLines,
        workImgs,
        sheetTop,
        sheetHeight,
        footerTop
    } = layout
    const { card, brandName, images } = options
    const staff = card.staff

    ctx.textBaseline = 'alphabetic'

    // =========================================================================
    // 1. 整体暗墨底 + 顶部香槟暖光晕 + 单一精装双层礼帖外框
    // =========================================================================
    const bgGrad = ctx.createLinearGradient(0, 0, 0, totalHeight)
    bgGrad.addColorStop(0, PALETTE.bgTop)
    bgGrad.addColorStop(0.5, PALETTE.bgMid)
    bgGrad.addColorStop(1, PALETTE.bgBottom)
    ctx.fillStyle = bgGrad
    ctx.fillRect(0, 0, CARD_W, totalHeight)

    // 柔和顶部追光光晕
    const glow = ctx.createRadialGradient(CARD_W / 2, 220, 20, CARD_W / 2, 220, 360)
    glow.addColorStop(0, PALETTE.goldGlow)
    glow.addColorStop(1, 'rgba(217, 190, 130, 0)')
    ctx.fillStyle = glow
    ctx.fillRect(0, 0, CARD_W, 560)

    // 整张精装卡片外框（统一承载头/中/尾，绝不割裂）
    const frameX = 24
    const frameY = 24
    const frameW = CARD_W - 48
    const frameH = totalHeight - 48
    ctx.fillStyle = PALETTE.frameFill
    drawRoundedRect(ctx, frameX, frameY, frameW, frameH, 24)
    ctx.fill()
    ctx.strokeStyle = PALETTE.goldLine
    ctx.lineWidth = 1.5
    ctx.stroke()

    // 四角细金折角装饰
    drawCornerAccents(ctx, frameX, frameY, frameW, frameH, 16, PALETTE.goldLineStrong)

    // =========================================================================
    // 2. 顶部品牌眉题栏（极简克制）
    // =========================================================================
    const safeBrand = String(brandName || '婚礼服务工作台').trim()
    ctx.fillStyle = PALETTE.goldSoft
    ctx.font = `500 20px ${FONT_SANS}`
    ctx.textAlign = 'left'
    ctx.fillText(safeBrand, 58, 72)

    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 15px ${FONT_SERIF}`
    drawSpacedText(ctx, 'STAFF CARD', CARD_W - 58, 71, 2.5, 'right')

    drawFadingLine(ctx, 56, CARD_W - 56, 92, PALETTE.goldLine, 1)

    // =========================================================================
    // 3. 主角人物视觉区（双态自适应：电影感大片 / 居中追光肖像）
    // =========================================================================
    const metaParts = [
        staff.category_name || '认证婚礼人',
        staff.experience_years > 0 ? `${staff.experience_years}年经验` : '',
        staff.city ? String(staff.city).trim() : ''
    ].filter(Boolean)
    const roleLineText = metaParts.join('  ·  ')
    const displayName = formatDisplayName(staff.name || '服务老师')

    if (hasHeroPhoto && images.hero) {
        // 模式 A：电影感宽幅封面 + 左下角融合肖像与姓名
        const heroX = 52
        const heroY = 112
        const heroW = CARD_W - 104
        const heroH = 348

        ctx.save()
        drawRoundedRect(ctx, heroX, heroY, heroW, heroH, 18)
        ctx.clip()
        drawImageAspectFill(ctx, images.hero, heroX, heroY, heroW, heroH, 0.32)

        const shade = ctx.createLinearGradient(0, heroY + 60, 0, heroY + heroH)
        shade.addColorStop(0, PALETTE.heroShadeTop)
        shade.addColorStop(0.52, PALETTE.heroShadeMid)
        shade.addColorStop(1, PALETTE.heroShadeBottom)
        ctx.fillStyle = shade
        ctx.fillRect(heroX, heroY, heroW, heroH)
        ctx.restore()

        // 细金画框描边
        ctx.strokeStyle = PALETTE.goldLine
        ctx.lineWidth = 1
        drawRoundedRect(ctx, heroX, heroY, heroW, heroH, 18)
        ctx.stroke()

        // 左下角圆头像 + 姓名 + 资历 + 徽章
        const avSize = 92
        const avX = heroX + 26
        const avY = heroY + heroH - avSize - 24

        // 头像外金环
        ctx.beginPath()
        ctx.arc(avX + avSize / 2, avY + avSize / 2, avSize / 2 + 4, 0, Math.PI * 2)
        ctx.strokeStyle = PALETTE.goldSoft
        ctx.lineWidth = 1.5
        ctx.stroke()

        ctx.save()
        ctx.beginPath()
        ctx.arc(avX + avSize / 2, avY + avSize / 2, avSize / 2, 0, Math.PI * 2)
        ctx.clip()
        if (images.avatar) {
            drawImageAspectFill(ctx, images.avatar, avX, avY, avSize, avSize, 0.28)
        } else {
            ctx.fillStyle = PALETTE.gold
            ctx.fillRect(avX, avY, avSize, avSize)
            ctx.fillStyle = PALETTE.inkDark
            ctx.font = `600 38px ${FONT_SERIF}`
            ctx.textAlign = 'center'
            ctx.fillText(
                (staff.name || '师').slice(0, 1),
                avX + avSize / 2,
                avY + avSize / 2 + 14
            )
        }
        ctx.restore()

        const infoX = avX + avSize + 24
        const nameY = badges.length > 0 ? avY + 34 : avY + 46
        ctx.fillStyle = PALETTE.warmWhite
        ctx.font = `600 40px ${FONT_SANS}`
        ctx.textAlign = 'left'
        ctx.fillText(displayName, infoX, nameY)

        ctx.fillStyle = PALETTE.goldBright
        ctx.font = `500 22px ${FONT_SANS}`
        ctx.fillText(roleLineText, infoX, nameY + 32)

        if (badges.length > 0) {
            let bx = infoX
            const by = nameY + 44
            const bh = 28
            const maxRight = heroX + heroW - 22
            ctx.font = `500 17px ${FONT_SANS}`
            for (const b of badges) {
                const tw = Math.ceil(Number(ctx.measureText(b.label)?.width || b.label.length * 17))
                const pw = Math.min(180, tw + 24)
                if (bx + pw > maxRight) break
                ctx.fillStyle = b.team ? PALETTE.goldPillBg : 'rgba(252, 248, 240, 0.14)'
                drawRoundedRect(ctx, bx, by, pw, bh, 6)
                ctx.fill()
                ctx.strokeStyle = PALETTE.goldPillBorder
                ctx.lineWidth = 1
                ctx.stroke()
                ctx.fillStyle = PALETTE.goldBright
                ctx.fillText(b.label, bx + 12, by + 20)
                bx += pw + 8
            }
        }
    } else {
        // 模式 B：居中追光雕塑感主理人肖像（无独立封面图时极度高级）
        const cx = CARD_W / 2
        const avRadius = 80
        const avCy = 204

        // 同心香槟金细圆环（舞台追光感）
        ctx.save()
        ctx.strokeStyle = PALETTE.goldLineSoft
        ctx.lineWidth = 1
        ctx.beginPath()
        ctx.arc(cx, avCy, avRadius + 24, 0, Math.PI * 2)
        ctx.stroke()

        ctx.strokeStyle = PALETTE.goldLine
        ctx.lineWidth = 1.5
        ctx.beginPath()
        ctx.arc(cx, avCy, avRadius + 9, 0, Math.PI * 2)
        ctx.stroke()

        // 外环左右对称微小菱形装饰点
        drawDiamond(ctx, cx - avRadius - 24, avCy, 3.5, PALETTE.goldSoft)
        drawDiamond(ctx, cx + avRadius + 24, avCy, 3.5, PALETTE.goldSoft)
        ctx.restore()

        // 圆形肖像裁切绘制
        ctx.save()
        ctx.beginPath()
        ctx.arc(cx, avCy, avRadius, 0, Math.PI * 2)
        ctx.clip()
        if (images.avatar) {
            drawImageAspectFill(
                ctx,
                images.avatar,
                cx - avRadius,
                avCy - avRadius,
                avRadius * 2,
                avRadius * 2,
                0.28
            )
        } else {
            const fbGrad = ctx.createLinearGradient(
                cx - avRadius,
                avCy - avRadius,
                cx + avRadius,
                avCy + avRadius
            )
            fbGrad.addColorStop(0, PALETTE.goldBright)
            fbGrad.addColorStop(1, PALETTE.goldText)
            ctx.fillStyle = fbGrad
            ctx.fillRect(cx - avRadius, avCy - avRadius, avRadius * 2, avRadius * 2)
            ctx.fillStyle = PALETTE.inkDark
            ctx.font = `600 58px ${FONT_SERIF}`
            ctx.textAlign = 'center'
            ctx.fillText((staff.name || '师').slice(0, 1), cx, avCy + 20)
        }
        ctx.restore()

        // 居中大号姓名
        ctx.fillStyle = PALETTE.warmWhite
        ctx.font = `600 44px ${FONT_SANS}`
        ctx.textAlign = 'center'
        ctx.fillText(displayName, cx, 344)

        // 居中角色与资历
        ctx.fillStyle = PALETTE.goldSoft
        ctx.font = `500 22px ${FONT_SANS}`
        ctx.textAlign = 'center'
        ctx.fillText(roleLineText, cx, 384)

        // 可选官方头衔 + 团队徽章（居中排列）
        if (badges.length > 0) {
            ctx.font = `500 18px ${FONT_SANS}`
            const pillHeights = 30
            const gap = 10
            const measured = badges.map((b) => {
                const tw = Math.ceil(Number(ctx.measureText(b.label)?.width || b.label.length * 18))
                return { ...b, w: Math.min(190, tw + 28) }
            })
            const visible: typeof measured = []
            let totalW = 0
            for (const item of measured) {
                const nextW = totalW + (visible.length > 0 ? gap : 0) + item.w
                if (nextW > CARD_W - 140) break
                visible.push(item)
                totalW = nextW
            }
            let bx = cx - totalW / 2
            const by = 406
            for (const item of visible) {
                ctx.fillStyle = item.team ? PALETTE.goldPillBg : 'rgba(252, 248, 240, 0.08)'
                drawRoundedRect(ctx, bx, by, item.w, pillHeights, 6)
                ctx.fill()
                ctx.strokeStyle = PALETTE.goldPillBorder
                ctx.lineWidth = 1
                ctx.stroke()
                ctx.fillStyle = PALETTE.goldBright
                ctx.textAlign = 'center'
                ctx.fillText(item.label, bx + item.w / 2, by + 21)
                bx += item.w + gap
            }
        }
        ctx.textAlign = 'left'
    }

    // =========================================================================
    // 4. 中部暖象牙特种纸信笺（嵌入精装外框内，一体感强）
    // =========================================================================
    const sheetX = 48
    const sheetW = CARD_W - 96

    const sheetGrad = ctx.createLinearGradient(0, sheetTop, 0, sheetTop + sheetHeight)
    sheetGrad.addColorStop(0, PALETTE.ivoryTop)
    sheetGrad.addColorStop(1, PALETTE.ivoryBottom)
    ctx.fillStyle = sheetGrad
    drawRoundedRect(ctx, sheetX, sheetTop, sheetW, sheetHeight, 16)
    ctx.fill()
    ctx.strokeStyle = PALETTE.ivoryBorder
    ctx.lineWidth = 1.2
    ctx.stroke()

    // 4.1 杂志排印式黄金指标带（3列精排，主大数字+轻量中文单位，绝无「0场」与表单盒子感）
    const metrics = buildMetrics(card)
    const metricTop = sheetTop + 26
    const metricH = 92
    const metricInnerX = sheetX + 26
    const metricInnerW = sheetW - 52
    const colW = metricInnerW / metrics.length

    // 仅保留底部发丝分隔线，顶部开放留白更显杂志呼吸感
    ctx.strokeStyle = PALETTE.ivoryDivider
    ctx.lineWidth = 1
    ctx.beginPath()
    ctx.moveTo(metricInnerX, metricTop + metricH)
    ctx.lineTo(metricInnerX + metricInnerW, metricTop + metricH)
    ctx.stroke()

    metrics.forEach((m, idx) => {
        const cellCx = metricInnerX + colW * idx + colW / 2
        if (idx > 0) {
            const sepX = metricInnerX + colW * idx
            ctx.strokeStyle = PALETTE.ivoryDivider
            ctx.lineWidth = 1
            ctx.beginPath()
            ctx.moveTo(sepX, metricTop + 14)
            ctx.lineTo(sepX, metricTop + metricH - 22)
            ctx.stroke()
        }

        const valY = metricTop + 42
        const labelY = metricTop + 72

        const valFont = m.serif ? `600 32px ${FONT_SERIF}` : `600 26px ${FONT_SANS}`
        const unitFont = `500 18px ${FONT_SANS}`
        const hasDot = m.accent === 'emerald'
        const dotR = 4.5
        const dotGap = 8
        const unitGap = 4

        ctx.font = valFont
        const valW = Number(ctx.measureText(m.value)?.width || 0)
        let unitW = 0
        if (m.unit) {
            ctx.font = unitFont
            unitW = Number(ctx.measureText(m.unit)?.width || 0)
        }
        const totalRowW =
            (hasDot ? dotR * 2 + dotGap : 0) + valW + (m.unit ? unitGap + unitW : 0)
        let rx = cellCx - totalRowW / 2

        if (hasDot) {
            ctx.fillStyle = PALETTE.emeraldDot
            ctx.beginPath()
            ctx.arc(rx + dotR, valY - 10, dotR, 0, Math.PI * 2)
            ctx.fill()
            rx += dotR * 2 + dotGap
        }

        ctx.fillStyle = m.accent === 'gold' ? PALETTE.goldText : PALETTE.inkDark
        ctx.font = valFont
        ctx.textAlign = 'left'
        ctx.fillText(m.value, rx, valY)
        rx += valW

        if (m.unit) {
            ctx.fillStyle = PALETTE.inkBody
            ctx.font = unitFont
            ctx.fillText(m.unit, rx + unitGap, valY - 2)
        }

        ctx.fillStyle = PALETTE.inkMuted
        ctx.font = `400 17px ${FONT_SANS}`
        ctx.textAlign = 'center'
        ctx.fillText(m.label, cellCx, labelY)
    })
    ctx.textAlign = 'left'

    // 4.2 风格标签（精致微圆角印章标签）
    let cursorY = metricTop + metricH + 24
    if (tags.length > 0) {
        let tx = sheetX + 34
        const tagH = 34
        ctx.font = `500 18px ${FONT_SANS}`
        for (const tag of tags) {
            const tw = Math.ceil(Number(ctx.measureText(tag)?.width || tag.length * 18))
            const pw = Math.min(180, tw + 28)
            if (tx + pw > sheetX + sheetW - 34) break
            ctx.fillStyle = PALETTE.ivoryTagBg
            drawRoundedRect(ctx, tx, cursorY, pw, tagH, 6)
            ctx.fill()
            ctx.strokeStyle = PALETTE.ivoryTagBorder
            ctx.lineWidth = 1
            ctx.stroke()
            ctx.fillStyle = PALETTE.goldText
            ctx.textAlign = 'center'
            ctx.fillText(tag, tx + pw / 2, cursorY + 23)
            tx += pw + 10
        }
        ctx.textAlign = 'left'
        cursorY += 52
    }

    // 4.3 主理人简介（Editorial Quote：细香槟金引线，无遮挡水印、断行舒展）
    const introX = sheetX + 52
    const introLineH = 38
    const introHeight = Math.max(1, introLines.length) * introLineH

    // 左侧精致细香槟金引线
    ctx.fillStyle = PALETTE.gold
    drawRoundedRect(ctx, sheetX + 34, cursorY + 4, 3.5, Math.max(32, introHeight - 12), 2)
    ctx.fill()

    ctx.fillStyle = PALETTE.inkBody
    ctx.font = `400 23px ${FONT_SANS}`
    introLines.forEach((line, idx) => {
        ctx.fillText(line, introX, cursorY + 26 + idx * introLineH)
    })
    cursorY += introHeight + 6

    // 4.4 可选精选现场作品缩略画廊（2~3 张时呈现，无作品自动不占空间）
    if (workImgs.length >= 2) {
        const galleryY = cursorY + 20
        const gap = 12
        const innerW = sheetW - 68
        const count = workImgs.length
        const thumbW = (innerW - gap * (count - 1)) / count
        const thumbH = 132

        workImgs.forEach((img, idx) => {
            const wx = sheetX + 34 + idx * (thumbW + gap)
            ctx.save()
            drawRoundedRect(ctx, wx, galleryY, thumbW, thumbH, 10)
            ctx.clip()
            drawImageAspectFill(ctx, img, wx, galleryY, thumbW, thumbH, 0.38)
            ctx.restore()
            ctx.strokeStyle = PALETTE.ivoryBorder
            ctx.lineWidth = 1
            drawRoundedRect(ctx, wx, galleryY, thumbW, thumbH, 10)
            ctx.stroke()
        })
    }

    // =========================================================================
    // 5. 底部黑金转化底栏（与精装外框浑然一体，高亮完整联系电话 + 高清个人主页码）
    // =========================================================================
    const sepY = footerTop - 6
    drawFadingLine(ctx, 56, CARD_W - 56, sepY, PALETTE.goldLine, 1)
    drawDiamond(ctx, CARD_W / 2, sepY, 4.5, PALETTE.goldSoft)

    // 右侧高清小程序码（暖白净白静区托底 + 细金描边）
    const qrBoxSize = 162
    const qrX = CARD_W - 56 - qrBoxSize
    const qrY = footerTop + 20

    ctx.fillStyle = PALETTE.white
    drawRoundedRect(ctx, qrX, qrY, qrBoxSize, qrBoxSize, 16)
    ctx.fill()
    ctx.strokeStyle = PALETTE.goldLineStrong
    ctx.lineWidth = 1.5
    ctx.stroke()
    ctx.drawImage(images.qr, qrX + 10, qrY + 10, qrBoxSize - 20, qrBoxSize - 20)

    // 左侧信息（垂直居中于二维码区域）
    const leftX = 58
    const leftMaxW = qrX - leftX - 24
    const formattedMobile = formatCardMobile(staff.mobile || staff.mobile_masked)

    ctx.fillStyle = PALETTE.goldSoft
    ctx.font = `400 15px ${FONT_SERIF}`
    drawSpacedText(ctx, 'PERSONAL PROFILE', leftX, qrY + 26, 2, 'left')

    ctx.fillStyle = PALETTE.warmWhite
    ctx.font = `600 28px ${FONT_SANS}`
    ctx.fillText('微信长按识别 · 预约档期', leftX, qrY + 66)

    ctx.fillStyle = PALETTE.whiteMuted
    ctx.font = `400 19px ${FONT_SANS}`
    ctx.fillText('查看作品集 · 套餐报价 · 实时档期', leftX, qrY + 100)

    if (formattedMobile) {
        const pillY = qrY + 118
        const pillH = 44
        ctx.font = `600 25px ${FONT_SERIF}`
        let fontSize = 25
        let telTextW = Number(ctx.measureText(formattedMobile)?.width || 0)
        if (telTextW + 84 > leftMaxW) {
            fontSize = 21
            ctx.font = `600 21px ${FONT_SERIF}`
            telTextW = Number(ctx.measureText(formattedMobile)?.width || 0)
        }
        const pillW = Math.min(leftMaxW, Math.max(246, telTextW + 84))

        ctx.fillStyle = PALETTE.telBg
        drawRoundedRect(ctx, leftX, pillY, pillW, pillH, 10)
        ctx.fill()
        ctx.strokeStyle = PALETTE.telBorder
        ctx.lineWidth = 1
        ctx.stroke()

        // TEL 小金标
        ctx.fillStyle = PALETTE.gold
        ctx.font = `600 14px ${FONT_SERIF}`
        ctx.fillText('TEL', leftX + 16, pillY + 27)

        // 细竖线
        ctx.strokeStyle = PALETTE.goldLine
        ctx.lineWidth = 1
        ctx.beginPath()
        ctx.moveTo(leftX + 54, pillY + 13)
        ctx.lineTo(leftX + 54, pillY + pillH - 13)
        ctx.stroke()

        // 完整手机号（亮香槟金，清晰锐利）
        ctx.fillStyle = PALETTE.goldBright
        ctx.font = `600 ${fontSize}px ${FONT_SERIF}`
        ctx.fillText(formattedMobile, leftX + 66, pillY + (fontSize >= 24 ? 30 : 29))
    }

    return totalHeight
}
