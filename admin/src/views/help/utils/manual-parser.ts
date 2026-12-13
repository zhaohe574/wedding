/**
 * 服务人员手册 Markdown 解析器
 *
 * 零外部依赖，只覆盖 docs/manuals/staff/ 两份手册实际用到的语法：
 * frontmatter、h1~h4、引用块、表格、有序/无序嵌套列表、分割线、段落，
 * 以及行内图片 / 链接 / 加粗 / 行内代码。所有输出均先转义再渲染。
 */

export type ManualPlatform = 'backend' | 'frontend'
export type FaqTopic = 'account' | 'profile' | 'package' | 'schedule' | 'wedding'

export interface ManualMeta {
    id: string
    title: string
    audience: string
    platform: ManualPlatform
    updatedAt: string
}

export interface TocItem {
    id: string
    level: 2 | 3
    text: string
}

export interface ManualImage {
    src: string
    alt: string
    index: number
}

export interface ManualSection {
    id: string
    level: 2 | 3
    title: string
    html: string
    plainText: string
}

export interface ParsedManual {
    key: ManualPlatform
    meta: ManualMeta
    introHtml: string
    toc: TocItem[]
    sections: ManualSection[]
    images: ManualImage[]
    fullPlainText: string
}

export interface FaqItem {
    id: string
    code: string
    platform: ManualPlatform
    topic: FaqTopic
    topicLabel: string
    question: string
    answerHtml: string
    plainText: string
    relatedAnchor: string
    relatedTitle: string
}

export interface ImpactMappingRow {
    id: string
    module: string
    field: string
    effectMode: string
    effectType: 'instant' | 'review' | 'conditional'
    frontendImpact: string
    plainText: string
}

export interface ImpactMappingResult {
    rows: ImpactMappingRow[]
    adminManagedNoteHtml: string
}

interface InlineContext {
    images: ManualImage[]
    baseUrl: string
}

interface ListLine {
    indent: number
    ordered: boolean
    text: string
}

const TOPIC_GROUPS: Array<{ topic: FaqTopic; topicLabel: string; keywords: string[] }> = [
    {
        topic: 'wedding',
        topicLabel: '备婚与场控',
        keywords: [
            '军火库',
            '母版',
            '装配',
            '彩排',
            '作战舱',
            '音控',
            '场控',
            '顺延',
            '亲友卡',
            '纪念卡',
            '备婚',
            '贵重道具',
            'Cue',
            '督导',
            '顶岗',
            '时间轴'
        ]
    },
    {
        topic: 'account',
        topicLabel: '账号与权限',
        keywords: ['账号', '工作台', '微信通知', '团队管理', '队长', '服务分类']
    },
    {
        topic: 'package',
        topicLabel: '套餐与定价',
        keywords: ['套餐', '起价', '地区价']
    },
    {
        topic: 'schedule',
        topicLabel: '档期与订单',
        keywords: ['档期', '线下', '收款', '凭证', '问卷']
    },
    {
        topic: 'profile',
        topicLabel: '资料与展示',
        keywords: ['作品', '证书', '动态', '长图', '详细介绍', '主页']
    }
]

/** 每道 FAQ 精确指向的章节标题（最终锚点由 slugifyHeading 计算，并校验存在） */
const FAQ_ANCHOR_PRESETS: Record<string, string> = {
    'backend:Q1': '3.5 我的套餐与预约附加项（含地区价）',
    'backend:Q2': '3.5 我的套餐与预约附加项（含地区价）',
    'backend:Q3': '3.3 我的作品',
    'backend:Q4': '3.4 我的证书',
    'backend:Q5': '3.2 服务展示（文案、长图详情、风格标签、轮播图）',
    'backend:Q6': '4.2 履约订单与线下建单',
    'backend:Q7': '4.4 新人问卷（配置题目与自动推送）',
    'backend:Q8': '5. 团队管理（仅团队队长可见）',
    'backend:Q9': '4.8 婚礼军火库（配乐打 Cue、仪式积木与组合母版）',
    'backend:Q10': '4.9 婚礼方案装配台（60 秒装配、听觉彩排发布与全天时间轴）',
    'backend:Q11': '4.10 PC 端独立免登现场音控台（8 位场控口令与防爆破保护）',
    'backend:Q12': '4.10 PC 端独立免登现场音控台（8 位场控口令与防爆破保护）',
    'backend:Q13': '4.9 婚礼方案装配台（60 秒装配、听觉彩排发布与全天时间轴）',
    'frontend:Q1': '1.1 从「我的」进入服务人员工作台',
    'frontend:Q2': '1.2 绑定微信服务号（强烈建议首日开启）',
    'frontend:Q3': '3.3 我的档期与线下录单（建单即预占档期）',
    'frontend:Q4': '5.2 我的套餐与地区定价',
    'frontend:Q5': '5.1 我的资料与编辑资料',
    'frontend:Q6': '3.2 我的订单与服务订单详情',
    'frontend:Q7': '5.1 我的资料与编辑资料',
    'frontend:Q8': '4.3 团队成员（队长/队员分权视图）',
    'frontend:Q9': '3.6 督导离线音控台（断网零缓冲播音与 PC 端联动）',
    'frontend:Q10': '3.5 婚礼当日现场作战舱（主持暗场 / 管家调度 / 督导场控）',
    'frontend:Q11': '3.5 婚礼当日现场作战舱（主持暗场 / 管家调度 / 督导场控）',
    'frontend:Q12': '3.7 听觉彩排、新人备婚空间、4 类亲友卡与声音纪念卡',
    'frontend:Q13': '3.7 听觉彩排、新人备婚空间、4 类亲友卡与声音纪念卡'
}

/** 预设标题失配时按主题兜底，保证 relatedAnchor 一定命中真实章节 */
const TOPIC_FALLBACK_HEADINGS: Record<ManualPlatform, Record<FaqTopic, string[]>> = {
    backend: {
        account: ['1. 账号登录、改密与小程序关联', '5. 团队管理（仅团队队长可见）'],
        package: ['3.5 我的套餐与预约附加项（含地区价）'],
        schedule: [
            '4.1 我的档期与候补需求',
            '4.2 履约订单与线下建单',
            '4.4 新人问卷（配置题目与自动推送）'
        ],
        profile: [
            '3.2 服务展示（文案、长图详情、风格标签、轮播图）',
            '3.3 我的作品',
            '3.4 我的证书'
        ],
        wedding: [
            '4.8 婚礼军火库（配乐打 Cue、仪式积木与组合母版）',
            '4.9 婚礼方案装配台（60 秒装配、听觉彩排发布与全天时间轴）',
            '4.10 PC 端独立免登现场音控台（8 位场控口令与防爆破保护）'
        ]
    },
    frontend: {
        account: [
            '1.1 从「我的」进入服务人员工作台',
            '1.2 绑定微信服务号（强烈建议首日开启）',
            '4.3 团队成员（队长/队员分权视图）'
        ],
        package: ['5.2 我的套餐与地区定价'],
        schedule: ['3.2 我的订单与服务订单详情', '3.3 我的档期与线下录单（建单即预占档期）'],
        profile: ['5.1 我的资料与编辑资料', '5.4 我的作品与我的证书', '5.5 我的动态与发布动态'],
        wedding: [
            '3.5 婚礼当日现场作战舱（主持暗场 / 管家调度 / 督导场控）',
            '3.6 督导离线音控台（断网零缓冲播音与 PC 端联动）',
            '3.7 听觉彩排、新人备婚空间、4 类亲友卡与声音纪念卡'
        ]
    }
}

export function escapeHtml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
}

export function slugifyHeading(text: string): string {
    return text
        .trim()
        .toLowerCase()
        .replace(/[^\w\u4e00-\u9fff\s-]/g, '')
        .replace(/ /g, '-')
}

function escapeRegExp(text: string): string {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/** 只在标签之外的文本节点中高亮，不会破坏 HTML 属性或标签名 */
export function highlightHtml(html: string, keyword: string): string {
    const term = keyword.trim()
    if (!term || !html) {
        return html
    }
    const pattern = new RegExp(`(${escapeRegExp(term)})`, 'gi')
    return html
        .split(/(<[^>]+>)/g)
        .map((part) => {
            if (!part || part.startsWith('<')) {
                return part
            }
            return part.replace(pattern, '<mark class="help-highlight">$1</mark>')
        })
        .join('')
}

function normalizeBaseUrl(baseUrl: string): string {
    if (!baseUrl) {
        return '/'
    }
    return baseUrl.endsWith('/') ? baseUrl : `${baseUrl}/`
}

function resolveAssetUrl(src: string, baseUrl: string): string {
    if (/^https?:\/\//i.test(src)) {
        return src
    }
    const clean = src.replace(/^\.\//, '')
    const relative = clean.startsWith('assets/') ? clean : `assets/${clean}`
    return `${normalizeBaseUrl(baseUrl)}manuals/staff/${relative}`
}

function stripInlineMarkdown(text: string): string {
    return text
        .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')
        .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
        .replace(/`([^`]+)`/g, '$1')
        .replace(/\*\*([^*]+)\*\*/g, '$1')
        .trim()
}

function htmlToPlainText(html: string): string {
    return html
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<\/(p|div|li|tr|h[1-6]|blockquote|table|figure)>/gi, '\n')
        .replace(/<[^>]+>/g, '')
        .replace(/&nbsp;/g, ' ')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#39;/g, "'")
        .replace(/&amp;/g, '&')
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .replace(/[ \t]{2,}/g, ' ')
        .trim()
}

function renderLink(label: string, href: string): string {
    if (href.startsWith('#')) {
        return `<a href="javascript:void(0)" class="md-link" data-help-anchor="${href.slice(1)}">${label}</a>`
    }
    if (href.includes('前台使用说明.md')) {
        return `<a href="javascript:void(0)" class="md-link" data-help-manual="frontend">${label}</a>`
    }
    if (href.includes('后台使用说明.md')) {
        return `<a href="javascript:void(0)" class="md-link" data-help-manual="backend">${label}</a>`
    }
    if (/^https?:\/\//i.test(href)) {
        return `<a href="${href}" target="_blank" rel="noopener noreferrer" class="md-link">${label}</a>`
    }
    return label
}

function processInline(text: string, ctx: InlineContext): string {
    let output = escapeHtml(text)
    const codeSnippets: string[] = []

    output = output.replace(/`([^`]+)`/g, (_match, code: string) => {
        const token = `\u0000CODE${codeSnippets.length}\u0000`
        codeSnippets.push(`<code class="md-inline-code">${code}</code>`)
        return token
    })

    output = output.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, (_match, alt: string, src: string) => {
        const index = ctx.images.length
        const resolved = resolveAssetUrl(src, ctx.baseUrl)
        ctx.images.push({ src: resolved, alt, index })
        return `<figure class="md-figure"><img class="md-img" src="${resolved}" alt="${alt}" loading="lazy" data-preview-index="${index}" /><figcaption class="md-figcaption">${alt}</figcaption></figure>`
    })

    output = output.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_match, label: string, href: string) =>
        renderLink(label, href)
    )

    output = output.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')

    for (let i = 0; i < codeSnippets.length; i++) {
        output = output.split(`\u0000CODE${i}\u0000`).join(codeSnippets[i])
    }

    return output
}

function splitTableRow(line: string): string[] {
    let trimmed = line.trim()
    if (trimmed.startsWith('|')) {
        trimmed = trimmed.slice(1)
    }
    if (trimmed.endsWith('|')) {
        trimmed = trimmed.slice(0, -1)
    }
    return trimmed.split('|').map((cell) => cell.trim())
}

function isTableSeparator(line: string): boolean {
    if (!line || !line.includes('-')) {
        return false
    }
    const cells = splitTableRow(line)
    return cells.length > 0 && cells.every((cell) => /^:?-{3,}:?$/.test(cell.trim()))
}

function renderListBlock(items: ListLine[], ctx: InlineContext): string {
    const cursor = { value: 0 }
    let html = ''
    while (cursor.value < items.length) {
        const before = cursor.value
        html += renderListItems(items, cursor, items[cursor.value].indent, ctx)
        if (cursor.value === before) {
            break
        }
    }
    return html
}

function renderListItems(
    items: ListLine[],
    cursor: { value: number },
    indent: number,
    ctx: InlineContext
): string {
    const first = items[cursor.value]
    if (!first) {
        return ''
    }
    const ordered = first.ordered
    const tag = ordered ? 'ol' : 'ul'
    let html = `<${tag} class="md-list">`

    while (cursor.value < items.length) {
        const item = items[cursor.value]
        if (item.indent < indent) {
            break
        }
        if (item.indent > indent) {
            // 更深缩进只会出现在上一个 <li> 内部，由下方 lookahead 处理；
            // 若首项就比基准深，说明基准已失效，直接按新基准重排。
            break
        }
        if (item.ordered !== ordered) {
            break
        }
        cursor.value += 1
        let nestedHtml = ''
        while (cursor.value < items.length && items[cursor.value].indent > indent) {
            nestedHtml += renderListItems(items, cursor, items[cursor.value].indent, ctx)
        }
        html += `<li>${processInline(item.text, ctx)}${nestedHtml}</li>`
    }

    html += `</${tag}>`
    return html
}

function renderQuote(lines: string[], ctx: InlineContext): string {
    const segments: string[] = []
    let cursor = 0

    while (cursor < lines.length) {
        if (/^\s*[-*+]\s+/.test(lines[cursor])) {
            const items: string[] = []
            while (cursor < lines.length && /^\s*[-*+]\s+/.test(lines[cursor])) {
                items.push(lines[cursor].replace(/^\s*[-*+]\s+/, ''))
                cursor += 1
            }
            segments.push(
                `<ul class="md-list">${items
                    .map((item) => `<li>${processInline(item, ctx)}</li>`)
                    .join('')}</ul>`
            )
            continue
        }

        const paragraph: string[] = []
        while (cursor < lines.length && !/^\s*[-*+]\s+/.test(lines[cursor])) {
            paragraph.push(lines[cursor].replace(/\s+$/, ''))
            cursor += 1
        }
        if (paragraph.length) {
            segments.push(
                `<p class="md-quote-line">${paragraph
                    .map((quoteLine) => processInline(quoteLine, ctx))
                    .join('<br />')}</p>`
            )
        }
    }

    return `<blockquote class="md-quote">${segments.join('')}</blockquote>`
}

function parseFrontmatter(lines: string[]): { meta: Record<string, string>; body: string[] } {
    if (lines[0]?.trim() !== '---') {
        return { meta: {}, body: lines }
    }
    let end = -1
    for (let i = 1; i < lines.length; i++) {
        if (lines[i].trim() === '---') {
            end = i
            break
        }
    }
    if (end === -1) {
        return { meta: {}, body: lines }
    }
    const meta: Record<string, string> = {}
    for (let i = 1; i < end; i++) {
        const line = lines[i]
        const separator = line.indexOf(':')
        if (separator === -1) {
            continue
        }
        const key = line.slice(0, separator).trim()
        const value = line
            .slice(separator + 1)
            .trim()
            .replace(/^["']|["']$/g, '')
        if (key) {
            meta[key] = value
        }
    }
    return { meta, body: lines.slice(end + 1) }
}

export function parseManual(raw: string, key: ManualPlatform, baseUrl = '/'): ParsedManual {
    const lines = raw.replace(/\r\n?/g, '\n').split('\n')
    const { meta: frontmatter, body } = parseFrontmatter(lines)

    const ctx: InlineContext = { images: [], baseUrl }
    const toc: TocItem[] = []
    const sections: ManualSection[] = []
    const introParts: string[] = []
    const usedIds = new Set<string>()

    let current: ManualSection | null = null
    let skipDirectory = false
    let cursor = 0

    const pushBlock = (html: string) => {
        if (!html) {
            return
        }
        if (current) {
            current.html += html
        } else {
            introParts.push(html)
        }
    }

    while (cursor < body.length) {
        const line = body[cursor]
        const trimmed = line.trim()

        if (skipDirectory) {
            if (/^-{3,}\s*$/.test(trimmed)) {
                skipDirectory = false
                cursor += 1
                continue
            }
            if (/^#{1,2}\s+/.test(line)) {
                skipDirectory = false
            } else {
                cursor += 1
                continue
            }
        }

        if (!trimmed) {
            cursor += 1
            continue
        }

        if (/^-{3,}\s*$/.test(trimmed)) {
            if (current) {
                pushBlock('<hr class="md-divider" />')
            }
            cursor += 1
            continue
        }

        const heading = line.match(/^(#{1,4})\s+(.*)$/)
        if (heading) {
            const level = heading[1].length
            const rawText = heading[2].trim()

            if (level === 1) {
                cursor += 1
                continue
            }

            if (level === 2 && stripInlineMarkdown(rawText) === '目录') {
                current = null
                skipDirectory = true
                cursor += 1
                continue
            }

            if (level === 2 || level === 3) {
                const title = stripInlineMarkdown(rawText)
                const baseId = slugifyHeading(title)
                let id = baseId
                let duplicate = 2
                while (usedIds.has(id)) {
                    id = `${baseId}-${duplicate}`
                    duplicate += 1
                }
                usedIds.add(id)

                toc.push({ id, level: level as 2 | 3, text: title })
                current = { id, level: level as 2 | 3, title, html: '', plainText: '' }
                sections.push(current)
                cursor += 1
                continue
            }

            pushBlock(`<h4 class="md-h4">${processInline(rawText, ctx)}</h4>`)
            cursor += 1
            continue
        }

        if (/^>/.test(line)) {
            const quoteLines: string[] = []
            while (cursor < body.length && /^>/.test(body[cursor])) {
                quoteLines.push(body[cursor].replace(/^>\s?/, ''))
                cursor += 1
            }
            pushBlock(renderQuote(quoteLines, ctx))
            continue
        }

        if (trimmed.startsWith('|') && isTableSeparator(body[cursor + 1] ?? '')) {
            const headerCells = splitTableRow(trimmed)
            cursor += 2
            const rows: string[][] = []
            while (cursor < body.length && body[cursor].trim().startsWith('|')) {
                rows.push(splitTableRow(body[cursor].trim()))
                cursor += 1
            }
            const thead = `<thead><tr>${headerCells
                .map((cell) => `<th>${processInline(cell, ctx)}</th>`)
                .join('')}</tr></thead>`
            const tbody = `<tbody>${rows
                .map(
                    (row) =>
                        `<tr>${headerCells
                            .map((_, index) => `<td>${processInline(row[index] ?? '', ctx)}</td>`)
                            .join('')}</tr>`
                )
                .join('')}</tbody>`
            pushBlock(
                `<div class="md-table-wrap"><table class="md-table">${thead}${tbody}</table></div>`
            )
            continue
        }

        if (/^(\s*)(?:(\d+)\.|[-*+])\s+/.test(line)) {
            const items: ListLine[] = []
            while (cursor < body.length) {
                const match = body[cursor].match(/^(\s*)(?:(\d+)\.|[-*+])\s+(.*)$/)
                if (!match) {
                    break
                }
                items.push({
                    indent: match[1].length,
                    ordered: match[2] !== undefined,
                    text: match[3]
                })
                cursor += 1
            }
            pushBlock(renderListBlock(items, ctx))
            continue
        }

        const paragraphLines: string[] = []
        while (cursor < body.length) {
            const paragraphLine = body[cursor]
            const paragraphTrimmed = paragraphLine.trim()
            if (!paragraphTrimmed) {
                break
            }
            if (
                /^#{1,4}\s+/.test(paragraphLine) ||
                /^>/.test(paragraphLine) ||
                /^-{3,}\s*$/.test(paragraphTrimmed) ||
                paragraphTrimmed.startsWith('|') ||
                /^(\s*)(?:(\d+)\.|[-*+])\s+/.test(paragraphLine)
            ) {
                break
            }
            paragraphLines.push(paragraphTrimmed)
            cursor += 1
        }

        if (!paragraphLines.length) {
            cursor += 1
            continue
        }
        pushBlock(`<p>${processInline(paragraphLines.join(' '), ctx)}</p>`)
    }

    for (const section of sections) {
        const bodyPlain = htmlToPlainText(section.html)
        section.plainText = bodyPlain ? `${section.title}\n${bodyPlain}` : section.title
    }

    const introHtml = introParts.join('\n')
    const fullPlainText = [
        htmlToPlainText(introHtml),
        ...sections.map((section) => section.plainText)
    ]
        .filter(Boolean)
        .join('\n\n')

    const metaPlatform: ManualPlatform =
        frontmatter.platform === 'admin'
            ? 'backend'
            : frontmatter.platform === 'miniapp'
              ? 'frontend'
              : key

    const meta: ManualMeta = {
        id: frontmatter.id || `${key}-manual`,
        title: frontmatter.title || '',
        audience: frontmatter.audience || '',
        platform: metaPlatform,
        updatedAt: frontmatter.updated_at || ''
    }

    return {
        key,
        meta,
        introHtml,
        toc,
        sections,
        images: ctx.images,
        fullPlainText
    }
}

function classifyTopic(question: string): { topic: FaqTopic; topicLabel: string } {
    const haystack = question.toLowerCase()
    for (const group of TOPIC_GROUPS) {
        if (group.keywords.some((keyword) => haystack.includes(keyword.toLowerCase()))) {
            return { topic: group.topic, topicLabel: group.topicLabel }
        }
    }
    return { topic: 'account', topicLabel: '账号与权限' }
}

function resolveRelated(
    doc: ParsedManual,
    presetHeading: string | undefined,
    topic: FaqTopic
): { anchor: string; title: string } {
    if (presetHeading) {
        const presetId = slugifyHeading(presetHeading)
        const hit = doc.toc.find((item) => item.id === presetId)
        if (hit) {
            return { anchor: hit.id, title: hit.text }
        }
    }

    const fallbackHeadings = TOPIC_FALLBACK_HEADINGS[doc.key][topic] || []
    for (const heading of fallbackHeadings) {
        const id = slugifyHeading(heading)
        const hit = doc.toc.find((item) => item.id === id)
        if (hit) {
            return { anchor: hit.id, title: hit.text }
        }
    }

    const first = doc.toc[0]
    return first ? { anchor: first.id, title: first.text } : { anchor: '', title: '' }
}

export function extractFaqs(doc: ParsedManual): FaqItem[] {
    const faqHeadingIndex = doc.sections.findIndex(
        (section) => section.level === 2 && section.title.includes('常见问题排查')
    )
    if (faqHeadingIndex === -1) {
        return []
    }

    const items: FaqItem[] = []
    for (let i = faqHeadingIndex + 1; i < doc.sections.length; i++) {
        const section = doc.sections[i]
        if (section.level === 2) {
            break
        }
        const match = section.title.match(/^(Q\d+)\s*[：:]\s*(.+)$/)
        if (!match) {
            continue
        }
        const code = match[1]
        const question = match[2].trim()
        const { topic, topicLabel } = classifyTopic(question)
        const related = resolveRelated(doc, FAQ_ANCHOR_PRESETS[`${doc.key}:${code}`], topic)
        items.push({
            id: `${doc.key}-${code.toLowerCase()}`,
            code,
            platform: doc.key,
            topic,
            topicLabel,
            question,
            answerHtml: section.html,
            plainText: section.plainText,
            relatedAnchor: related.anchor,
            relatedTitle: related.title
        })
    }
    return items
}

function resolveEffectType(mode: string): 'instant' | 'review' | 'conditional' {
    if (mode.includes('需审核') || mode.includes('视全局审核开关')) {
        return 'review'
    }
    if (mode.includes('发布新版') || mode.includes('发布给新人') || mode.includes('点亮')) {
        return 'conditional'
    }
    return 'instant'
}

export function extractImpactMappings(backendRaw: string): ImpactMappingResult {
    const lines = backendRaw.replace(/\r\n?/g, '\n').split('\n')
    const ctx: InlineContext = { images: [], baseUrl: '/' }

    let sectionStart = -1
    for (let i = 0; i < lines.length; i++) {
        if (/^##\s+2[.、\s]/.test(lines[i])) {
            sectionStart = i
            break
        }
    }
    if (sectionStart === -1) {
        return { rows: [], adminManagedNoteHtml: '' }
    }

    let tableStart = -1
    for (let i = sectionStart + 1; i < lines.length; i++) {
        if (lines[i].trim().startsWith('|')) {
            tableStart = i
            break
        }
        if (/^#{1,2}\s+/.test(lines[i])) {
            break
        }
    }
    if (tableStart === -1) {
        return { rows: [], adminManagedNoteHtml: '' }
    }

    const rows: ImpactMappingRow[] = []
    let cursor = tableStart + 2
    let index = 1
    while (cursor < lines.length && lines[cursor].trim().startsWith('|')) {
        const cells = splitTableRow(lines[cursor].trim())
        if (cells.length >= 4) {
            const moduleName = stripInlineMarkdown(cells[0])
            const field = stripInlineMarkdown(cells[1])
            const effectMode = stripInlineMarkdown(cells[2])
            const frontendImpact = stripInlineMarkdown(cells[3])
            rows.push({
                id: `impact-${index}`,
                module: moduleName,
                field,
                effectMode,
                effectType: resolveEffectType(effectMode),
                frontendImpact,
                plainText: `${moduleName} ${field} ${effectMode} ${frontendImpact}`
            })
            index += 1
        }
        cursor += 1
    }

    let adminManagedNoteHtml = ''
    for (let i = cursor; i < lines.length; i++) {
        const line = lines[i]
        if (/^#{1,2}\s+/.test(line)) {
            break
        }
        if (/^>\s*💡/.test(line)) {
            adminManagedNoteHtml = processInline(line.replace(/^>\s?/, '').trim(), ctx)
            break
        }
    }

    return { rows, adminManagedNoteHtml }
}
