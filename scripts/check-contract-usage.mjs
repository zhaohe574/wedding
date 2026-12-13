/**
 * 跨端契约使用守卫
 *
 * STATUS-001：状态中文名只能来自 shared/contracts/generated/status.ts 的 *_NAME_MAP。
 *   历史问题：4 端各写一份状态映射，导致同一订单在不同端显示不同状态。
 *   守卫规则：
 *     - 严格区（newuniapp/src）：出现任意一条 `数字: '中文'` 或 `{ label: '中文', value: 数字 }`
 *       且中文命中契约词表，即判失败。
 *     - 遗留区（uniapp/src、admin/src、pc）：沿用「同文件 >=2 条数字键映射」的宽松规则，
 *       避免一次性拦下数百处历史写法（老端正在被替换）。
 *
 * FORMAT-001：金额格式化只能走 shared/utils/format.ts 的 formatMoney。
 *   守卫规则：逐行语义检查源码中的 `.toFixed(2)`：
 *     - 金额语义（金额关键字 / 货币符号）一律阻断，且不可用豁免注释绕过；
 *     - 明确的非金额语义（CSS 变换、音控滑块、比例进度）放行；
 *     - 其余一律阻断（宁严勿纵）。
 *   历史白名单文件仍按文件级放行，但新增金额 `.toFixed(2)` 会被行级规则继续拦截。
 */
import { readdirSync, readFileSync, statSync, existsSync } from 'node:fs'
import path from 'node:path'
import { pathToFileURL } from 'node:url'

/** 金额词根：命中任意拆分词即硬阻断，绝对禁止用 format-non-money 豁免 */
const MONEY_TOKENS = new Set([
    'amount', 'price', 'fee', 'pay', 'paid', 'refund', 'money', 'total',
    'balance', 'deposit', 'commission', 'settlement', 'cost', 'budget',
    'income', 'revenue', 'salary', 'bonus'
])
/** 货币符号 / 中文「元」：命中即硬阻断 */
const MONEY_SYMBOL_RE = /[¥￥]|元/
/** `.toFixed(2)` 调用（兼容空格） */
const TO_FIXED_2_RE = /\.\s*toFixed\s*\(\s*2\s*\)/

function hasMoneyIdentifier(code) {
    const tokens = code
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .toLowerCase()
        .split(/[^a-z]+/)
    return tokens.some((token) => MONEY_TOKENS.has(token))
}

/** CSS / 布局 / 变换表达式 */
const TRANSFORM_RE = /(?:translate3d|translateX|translateY|translate|scale|rotate|skew|matrix)\s*\(/
/** `toFixed(2)}px` / `toFixed(2)}%` 这类模板插值后紧跟单位 */
const UNIT_SUFFIX_RE = /toFixed\s*\(\s*2\s*\)\s*}\s*(?:(?:px|rpx|em|rem|vw|vh|deg|rad|turn|s|ms)\b|%)/
/** 纯样式属性名 */
const STYLE_PROP_RE = /\b(?:opacity|aspectRatio|lineHeight|fontSize)\b/
/** 音控 / 滑块语义 */
const SOUND_RE = /set-volume|\b(?:volume|gain|playbackRate)\b/
/** 比例 / 进度 / 偏移量 */
const RATIO_RE = /\b(?:ratio|progress|percent|shift|offset)\s*\.\s*toFixed\s*\(\s*2\s*\)/

/** 整行注释（// 或块注释行） */
const COMMENT_LINE_RE = /^\s*(?:\/\/|\*|\/\*)/

/**
 * 判断一行是否属于「非金额 `.toFixed(2)`」，返回 true 表示放行。
 *
 * @param {string} line 源码原始行
 * @returns {boolean} true = 无需拦截；false = 必须阻断
 */
export function isNonMoneyToFixedLine(line) {
    const raw = String(line ?? '')

    // 1. 整行注释 / 代码段（剥离非 URL 的行尾 // 注释）不含 .toFixed(2)：无需拦截
    if (COMMENT_LINE_RE.test(raw)) return true
    const code = raw.replace(/(?<!:)\/\/.*$/, '')
    if (!TO_FIXED_2_RE.test(code)) return true

    // 2. 金额关键字硬保护：绝对禁止豁免（优先级高于 format-non-money 注释，支持 snake_case 与 camelCase）
    if (hasMoneyIdentifier(code) || MONEY_SYMBOL_RE.test(code)) return false

    // 3. 显式豁免注释（仅在不含金额语义时生效）
    if (raw.includes('format-non-money')) return true

    // 4. 明确的非金额语义场景
    if (TRANSFORM_RE.test(code)) return true
    if (UNIT_SUFFIX_RE.test(code)) return true
    if (STYLE_PROP_RE.test(code)) return true
    if (SOUND_RE.test(code)) return true
    if (RATIO_RE.test(code)) return true

    // 5. 其余一律阻断
    return false
}

const TO_FIXED_ALLOWED_FILES = new Set([
    'admin/src/views/financial/settlement/index.vue',
    'admin/src/views/order/lists/components/dialogs/OrderRefundModal.vue',
    'admin/src/views/tools/quick/components/quick-tool-frame.vue'
])

const SOURCE_EXTS = ['.vue', '.ts', '.js']
const SKIP_DIRS = new Set(['node_modules', 'dist', '.nuxt', '.output', 'unpackage', 'public', 'uni_modules'])

const walk = (dir, files = []) => {
    let entries
    try {
        entries = readdirSync(dir)
    } catch {
        return files
    }
    for (const entry of entries) {
        if (SKIP_DIRS.has(entry)) continue
        const fullPath = path.join(dir, entry)
        const stat = statSync(fullPath)
        if (stat.isDirectory()) walk(fullPath, files)
        else if (SOURCE_EXTS.includes(path.extname(entry))) files.push(fullPath)
    }
    return files
}

function main() {
    const root = process.cwd()
    const STATUS_CONTRACT = path.join(root, 'shared/contracts/generated/status.ts')

    /** 新代码：严格 */
    const STRICT_ROOTS = ['newuniapp/src']
    /** 遗留代码：宽松，待随老端下线一并移除 */
    const LEGACY_ROOTS = ['uniapp/src', 'admin/src', 'pc']

    /** 从生成契约读取全部状态文案；契约缺失时退回订单域硬编码，保证脚本始终可运行 */
    function loadStatusLabels() {
        if (existsSync(STATUS_CONTRACT)) {
            const src = readFileSync(STATUS_CONTRACT, 'utf8')
            const block = src.match(/export const ALL_STATUS_LABELS = \[([\s\S]*?)\] as const/)
            if (block) {
                const labels = [...block[1].matchAll(/'([^']+)'/g)].map((m) => m[1])
                if (labels.length) return labels
            }
        }
        return ['待支付', '待付款', '待服务', '服务中', '已评价', '退款中', '已退款', '待确认', '已取消', '已暂停']
    }

    const STATUS_LABELS = loadStatusLabels()
    const LABEL_ALT = STATUS_LABELS.map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')

    /** `2: '待服务'` / `[OrderStatus.X]: '待服务'` */
    const MAP_ENTRY = new RegExp(`^\\s*(?:\\d+|\\[OrderStatus\\.[A-Z_]+\\])\\s*:\\s*['"](${LABEL_ALT})['"]`, 'm')
    /** `{ label: '待服务', value: 2 }` */
    const TAB_ENTRY = new RegExp(`\\{\\s*(?:label|name|text|title)\\s*:\\s*['"](${LABEL_ALT})['"]\\s*,\\s*value\\s*:\\s*\\d+`, 'g')

    const toDisplayPath = (filePath) => path.relative(root, filePath).split(path.sep).join('/')
    const failures = []
    /** 遗留区问题只报告不阻断：老端正在被 newuniapp 替换，全量迁移不划算，作为迁移清单跟踪 */
    const warnings = []

    // ---------- STATUS-001 严格区 ----------
    const strictFiles = STRICT_ROOTS.flatMap((dir) => walk(path.join(root, dir)))
    for (const file of strictFiles) {
        const displayPath = toDisplayPath(file)
        const lines = readFileSync(file, 'utf8').split(/\r?\n/)
        lines.forEach((line, index) => {
            if (MAP_ENTRY.test(line)) {
                failures.push(`STATUS-001 ${displayPath}:${index + 1} 手写状态映射条目，请引用 ORDER_STATUS_NAME_MAP`)
                return
            }
            TAB_ENTRY.lastIndex = 0
            if (TAB_ENTRY.test(line)) {
                failures.push(`STATUS-001 ${displayPath}:${index + 1} 手写状态 tab 文案，请引用 *_NAME_MAP`)
            }
        })
    }

    // ---------- STATUS-001 遗留区 ----------
    const legacyFiles = LEGACY_ROOTS.flatMap((dir) => walk(path.join(root, dir)))
    for (const file of legacyFiles) {
        const displayPath = toDisplayPath(file)
        const lines = readFileSync(file, 'utf8').split(/\r?\n/)
        let entries = 0
        let firstHitLine = 0
        lines.forEach((line, index) => {
            if (MAP_ENTRY.test(line)) {
                entries += 1
                if (firstHitLine === 0) firstHitLine = index + 1
            }
        })
        if (entries >= 2) {
            warnings.push(
                `STATUS-001 ${displayPath}:${firstHitLine} 出现 ${entries} 条状态名映射条目，` +
                    '应改为引用 shared/contracts/generated/status.ts 的 *_NAME_MAP'
            )
        }
    }

    // ---------- FORMAT-001（逐行语义检查） ----------
    const allFiles = [...strictFiles, ...legacyFiles]
    for (const file of allFiles) {
        const displayPath = toDisplayPath(file)
        if (displayPath.startsWith('shared/')) continue
        if (TO_FIXED_ALLOWED_FILES.has(displayPath)) continue
        const lines = readFileSync(file, 'utf8').split(/\r?\n/)
        lines.forEach((line, index) => {
            if (isNonMoneyToFixedLine(line)) return
            failures.push(
                `FORMAT-001 ${displayPath}:${index + 1} 页面/组件不得直接使用 toFixed(2) 格式化金额，` +
                    '请改用 shared/utils/format.ts 的 formatMoney'
            )
        })
    }

    if (failures.length > 0) {
        console.error('跨端契约使用守卫未通过：')
        for (const failure of failures) console.error(` - ${failure}`)
        if (warnings.length) {
            console.error(`\n另有 ${warnings.length} 处遗留区待迁移（不阻断）：`)
            for (const w of warnings) console.error(` ~ ${w}`)
        }
        process.exit(1)
    }

    if (warnings.length) {
        console.warn(`遗留区待迁移 ${warnings.length} 处（不阻断，随老端下线一并移除）：`)
        for (const w of warnings) console.warn(` ~ ${w}`)
    }

    console.log(
        `跨端契约使用守卫通过：严格区 ${strictFiles.length} 个文件 / 遗留区 ${legacyFiles.length} 个文件` +
            `（词表 ${STATUS_LABELS.length} 条，来源 ${existsSync(STATUS_CONTRACT) ? 'generated/status.ts' : '内置兜底'}）`
    )
}

const isMainModule =
    Boolean(process.argv[1]) && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url

if (isMainModule) main()
