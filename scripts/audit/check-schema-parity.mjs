#!/usr/bin/env node
/**
 * 数据库结构差异自动检查（P0-04，零数据库依赖）。
 *
 * 纯解析：
 *   - server/public/install/db/like.sql          —— 安装基线
 *   - server/database/migrations/                —— 增量迁移
 *   - server/database/migrations_manifest.php    —— 权威依赖清单
 *
 * 校验项：
 *   1. like.sql：无重复 CREATE TABLE、无未替换的 {$prefix}，提取每表列/索引集合
 *   2. migrations_manifest.php 与 migrations 目录 100% 双向一致
 *   3. 20261108~20261214 含 DDL 迁移：CREATE TABLE 表存在、ADD COLUMN 列存在
 *   4. 显式业务契约硬断言（关键表/列必含）
 *
 * 用法：
 *   node scripts/audit/check-schema-parity.mjs
 *   npm run schema:check
 */

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
const LIKE_SQL = path.join(ROOT, 'server', 'public', 'install', 'db', 'like.sql')
const MIGRATIONS_DIR = path.join(ROOT, 'server', 'database', 'migrations')
const MANIFEST = path.join(ROOT, 'server', 'database', 'migrations_manifest.php')

const problems = []
const fail = (msg) => problems.push(msg)

const read = (p) => fs.readFileSync(p, 'utf8')

// ---------------------------------------------------------------------------
// 1. 解析 like.sql 基线
// ---------------------------------------------------------------------------
function parseBaseline(sql) {
    const tables = new Map() // name -> { columns:Set, indexes:Set }
    const duplicate = new Set()

    // 未替换的 {$prefix}
    if (/\{\$prefix\}/.test(sql)) {
        fail('like.sql 存在未替换的 {$prefix} 占位符')
    }

    const createRe = /CREATE TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`(la_[a-z0-9_]+)`/g
    const matches = [...sql.matchAll(createRe)]

    for (const m of matches) {
        const name = m[1]
        if (tables.has(name)) {
            duplicate.add(name)
        }

        // 定位建表体：表名后的第一个 '(' 起做括号平衡扫描
        const openParen = sql.indexOf('(', m.index + m[0].length)
        const body = openParen === -1 ? '' : extractParenBody(sql, openParen)
        const { columns, indexes } = parseTableBody(body)

        tables.set(name, { columns, indexes })
    }

    for (const name of duplicate) {
        fail(`like.sql 存在重复 CREATE TABLE：${name}`)
    }

    return tables
}

function extractParenBody(sql, openIdx) {
    let depth = 0
    let inSingle = false
    let inDouble = false
    let inBacktick = false
    for (let i = openIdx; i < sql.length; i++) {
        const c = sql[i]
        if (inSingle) {
            if (c === '\\') { i++; continue }
            if (c === "'") inSingle = false
            continue
        }
        if (inDouble) {
            if (c === '\\') { i++; continue }
            if (c === '"') inDouble = false
            continue
        }
        if (inBacktick) {
            if (c === '`') inBacktick = false
            continue
        }
        if (c === "'") { inSingle = true; continue }
        if (c === '"') { inDouble = true; continue }
        if (c === '`') { inBacktick = true; continue }
        if (c === '(') { depth++; continue }
        if (c === ')') {
            depth--
            if (depth === 0) return sql.slice(openIdx + 1, i)
        }
    }
    return ''
}

function parseTableBody(body) {
    const columns = new Set()
    const indexes = new Set()
    for (const rawLine of body.split('\n')) {
        const line = rawLine.trim()
        if (!line) continue
        if (line.startsWith('`')) {
            const m = /^`([a-zA-Z0-9_]+)`/.exec(line)
            if (m) columns.add(m[1])
            continue
        }
        const idx = /^(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?KEY\s+`([a-zA-Z0-9_]+)`/.exec(line)
        if (idx) {
            indexes.add(idx[1])
            continue
        }
        if (/^PRIMARY\s+KEY/.test(line)) {
            indexes.add('PRIMARY')
        }
    }
    return { columns, indexes }
}

// like.sql 内所有反引号标识符（列/表/索引/INSERT 列名），用于全局存在性检查
function collectGlobalIdentifiers(sql) {
    const set = new Set()
    for (const m of sql.matchAll(/`([a-zA-Z0-9_]+)`/g)) {
        set.add(m[1])
    }
    return set
}

// ---------------------------------------------------------------------------
// 2. migrations_manifest.php 与 migrations 目录双向一致
// ---------------------------------------------------------------------------
function listMigrationFiles() {
    const files = []
    for (const entry of fs.readdirSync(MIGRATIONS_DIR)) {
        if (entry.endsWith('.php') || entry.endsWith('.sql')) files.push(entry)
    }
    return files.sort()
}

function parseManifestNames(text) {
    const names = []
    for (const m of text.matchAll(/['"]name['"]\s*=>\s*['"]([^'"]+)['"]/g)) {
        names.push(m[1])
    }
    return names
}

// ---------------------------------------------------------------------------
// 3. 20261108 及之后的含 DDL 迁移：CREATE TABLE / ADD COLUMN（逐表校验）
// ---------------------------------------------------------------------------
function inRange(filename) {
    const m = /^(\d{8})_/.exec(filename)
    if (!m) return false
    return m[1] >= '20261108'
}

// 从 PHP 迁移中解析 $var = $prefix . 'xxx' 的变量 -> 表后缀映射
function parsePrefixVarMap(text) {
    const map = new Map()
    for (const m of text.matchAll(/\$([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*\$prefix\s*\.\s*['"]([a-z0-9_]+)['"]/g)) {
        map.set(m[1], m[2])
    }
    return map
}

function extractCreatedTables(text, varMap) {
    const tables = new Set()
    // 直接 {$prefix}name 形式
    for (const m of text.matchAll(/CREATE TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s*`\{\$prefix\}([a-z0-9_]+)`/g)) {
        tables.add('la_' + m[1])
    }
    // {$var} 形式（用变量映射解析）
    for (const m of text.matchAll(/CREATE TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s*`\{\$([a-zA-Z_][a-zA-Z0-9_]*)\}`/g)) {
        const suffix = varMap.get(m[1])
        if (suffix) tables.add('la_' + suffix)
    }
    // 纯 la_ 形式（.sql 文件）
    for (const m of text.matchAll(/CREATE TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`(la_[a-z0-9_]+)`/g)) {
        tables.add(m[1])
    }
    return tables
}

function extractAddedColumns(text) {
    const columns = new Set()
    for (const m of text.matchAll(/ADD\s+COLUMN\s+`([a-zA-Z0-9_]+)`/gi)) {
        columns.add(m[1])
    }
    return columns
}

function extractTableColumnTargets(text, varMap) {
    const pairs = [] // { table, column }
    const seen = new Set()
    const push = (table, column) => {
        if (!table || !column) return
        const key = `${table}.${column}`
        if (seen.has(key)) return
        seen.add(key)
        pairs.push({ table, column })
    }

    // 1) ALTER TABLE `target` ... ADD COLUMN `col`
    const alterRe = /ALTER\s+TABLE\s+`?(?:\{\$prefix\}([a-z0-9_]+)|\{\$([a-zA-Z_][a-zA-Z0-9_]*)\}|\$([a-zA-Z_][a-zA-Z0-9_]*)|(la_[a-z0-9_]+))`?([\s\S]{0,800}?(?:;|(?=\n\s*["']?\s*\n)|$))/gi
    for (const m of text.matchAll(alterRe)) {
        const suffix = m[2] ? varMap.get(m[2]) : (m[3] ? varMap.get(m[3]) : null)
        const table = m[1] ? ('la_' + m[1]) : (suffix ? ('la_' + suffix) : m[4])
        if (!table) continue
        for (const cm of m[5].matchAll(/ADD\s+COLUMN\s+`([a-zA-Z0-9_]+)`/gi)) {
            push(table, cm[1])
        }
    }

    // 2) $ensureColumns($var, [ 'col' => "ADD COLUMN `col` ..." ])
    const helperRe = /\$ensureColumns\s*\(\s*\$([a-zA-Z_][a-zA-Z0-9_]*)\s*,\s*\[([\s\S]*?)\]\s*\)/g
    for (const m of text.matchAll(helperRe)) {
        const suffix = varMap.get(m[1])
        if (!suffix) continue
        const table = 'la_' + suffix
        for (const cm of m[2].matchAll(/ADD\s+COLUMN\s+`([a-zA-Z0-9_]+)`/gi)) {
            push(table, cm[1])
        }
    }

    // 3) INFORMATION_SCHEMA.COLUMNS 形式（.sql 幂等迁移）
    const infoRe = /TABLE_NAME\s*=\s*'(la_[a-z0-9_]+)'[\s\S]{0,160}?COLUMN_NAME\s*=\s*'([a-zA-Z0-9_]+)'/gi
    for (const m of text.matchAll(infoRe)) {
        push(m[1], m[2])
    }

    return pairs
}

// ---------------------------------------------------------------------------
// 4. 显式业务契约硬断言
// ---------------------------------------------------------------------------
const COLUMN_CONTRACTS = {
    la_file: ['duration_sec', 'waveform_peaks_json', 'waveform_status', 'recycle_expire_time', 'deleted_by_admin_id'],
    la_service_package: ['include_butler', 'include_director'],
    la_service_addon: ['is_recommend'],
    la_staff: ['list_intro', 'is_top', 'top_sort'],
    la_staff_team: ['short_name', 'show_badge'],
    la_order_receipt_request: ['submit_role', 'submit_admin_id'],
    la_system_menu: ['menu_key'],
    la_dynamic: ['activity_end_time'],
    la_activity_registration: ['checkin_code', 'checkin_status', 'checkin_time'],
    la_dev_crontab: ['last_run_status', 'last_success_time', 'consecutive_fail_count', 'next_retry_time', 'backlog_count'],
    la_order_wedding_workspace: ['rehearsal_cover_url', 'published_version', 'live_version'],
    la_order_day_timeline: ['day_offset', 'party_side'],
    la_order_material_prop: ['owner_side', 'bring_stage', 'timeline_node_id'],
    la_staff_music_track: ['audio_file_id', 'waveform_peaks_json', 'waveform_status'],
}

const EXISTENCE_CONTRACTS = [
    'la_staff_badge',
    'la_staff_badge_relation',
    'la_staff_ceremony_block_tpl',
    'la_staff_ceremony_flow_tpl',
    'la_staff_day_plan_tpl',
    'la_order_ceremony_program',
    'la_order_speech_submission',
    'la_schema_migrations',
    'la_system_menu_snapshot',
    'la_system_role_menu_snapshot',
]

// ---------------------------------------------------------------------------
// 主流程
// ---------------------------------------------------------------------------
const baselineSql = read(LIKE_SQL)
const tables = parseBaseline(baselineSql)
const globalIdentifiers = collectGlobalIdentifiers(baselineSql)

// 2. 清单与目录双向一致
const diskFiles = listMigrationFiles()
const manifestNames = parseManifestNames(read(MANIFEST))

const diskSet = new Set(diskFiles)
const manifestSet = new Set(manifestNames)

for (const name of diskFiles) {
    if (!manifestSet.has(name)) fail(`磁盘存在清单中缺失的迁移：${name}`)
}
for (const name of manifestNames) {
    if (!diskSet.has(name)) fail(`清单存在磁盘中不存在的迁移（幽灵项）：${name}`)
}

// 3. DDL 迁移逐表逐列核对
for (const name of diskFiles) {
    if (!inRange(name)) continue
    const text = read(path.join(MIGRATIONS_DIR, name))
    const varMap = parsePrefixVarMap(text)
    const created = extractCreatedTables(text, varMap)
    const addedCols = extractAddedColumns(text)
    const tableColPairs = extractTableColumnTargets(text, varMap)

    for (const table of created) {
        if (!tables.has(table)) {
            fail(`迁移 ${name} 创建的 ${table} 不存在于 like.sql`)
        }
    }
    for (const { table, column } of tableColPairs) {
        if (!tables.has(table)) {
            fail(`迁移 ${name} 修改的表 ${table} 不存在于 like.sql`)
        } else if (!tables.get(table).columns.has(column)) {
            fail(`迁移 ${name} 补的列 ${table}.${column} 不存在于 like.sql`)
        }
    }
    for (const col of addedCols) {
        if (!globalIdentifiers.has(col)) {
            fail(`迁移 ${name} 补的列 ${col} 不存在于 like.sql`)
        }
    }
}

// 4. 硬断言
for (const [table, cols] of Object.entries(COLUMN_CONTRACTS)) {
    if (!tables.has(table)) {
        fail(`业务契约：表 ${table} 缺失`)
        continue
    }
    const have = tables.get(table).columns
    for (const col of cols) {
        if (!have.has(col)) {
            fail(`业务契约：表 ${table} 缺少列 ${col}`)
        }
    }
}

for (const table of EXISTENCE_CONTRACTS) {
    if (!tables.has(table)) {
        fail(`业务契约：表 ${table} 缺失`)
    }
}

// ---------------------------------------------------------------------------
// 输出
// ---------------------------------------------------------------------------
if (problems.length > 0) {
    console.error(`结构差异检查失败，共 ${problems.length} 项：`)
    for (const p of problems) console.error('  - ' + p)
    process.exit(1)
}

console.log(`结构差异检查通过：基线表 ${tables.size} 张，迁移文件 ${diskFiles.length} 个，清单项 ${manifestNames.length} 个，全部对齐。`)
