#!/usr/bin/env node
/**
 * 微信 AI 开发模式产物门禁
 * ---------------------------------------------------------------
 * 校验 dist/build/mp-weixin 中的 agent 配置与独立分包 SKILL 产物：
 *   1. lazyCodeLoading 必须是 requiredComponents；
 *   2. AGENTS.md <= 10000 字节；
 *   3. page-meta.json <= 8000 字节、合法 JSON、页面均已注册；
 *   4. skills 非空、<= 30，全部落在 independent 分包内；
 *   5. 每个 SKILL 的 SKILL.md / mcp.json / index.js 齐全，体积受限；
 *   6. mcp.json 的 apis 名称必须真实注册、pagePath 合法、page-link schema 完整；
 *   7. 独立分包 JS 不得 require 分包外部文件；
 *   8. 独立分包总大小 <= 2 MB。
 *
 * 未接入状态（无 src/ai-agent/agent.config.json 且 app.json 无 agent 字段）直接通过。
 *
 * 必须在 build 之后执行：
 *   node scripts/check-ai-agent.mjs
 */

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, posix, resolve, sep } from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = dirname(fileURLToPath(import.meta.url))
const ROOT = resolve(__dirname, '..')
const SRC = join(ROOT, 'src/ai-agent')
const CONFIG_PATH = join(SRC, 'agent.config.json')
const DIST = join(ROOT, 'dist/build/mp-weixin')
const APP_JSON = join(DIST, 'app.json')

const LIMIT = {
    instruction: 10000,
    pageMetadata: 8000,
    skillDoc: 16000,
    mcp: 24000,
    maxSkills: 30,
    maxSubPackageBytes: 2 * 1024 * 1024
}

const errors = []
const fail = (message) => errors.push(message)

function readJson(file) {
    return JSON.parse(readFileSync(file, 'utf-8'))
}

function byteSizeOfString(text) {
    return Buffer.byteLength(text, 'utf8')
}

function normalizePagePath(value) {
    return String(value || '')
        .split('?')[0]
        .split('#')[0]
        .replace(/\\/g, '/')
        .replace(/^\/+/, '')
        .replace(/^\.\//, '')
}

function toRel(full) {
    return full.split(sep).join('/')
}

function walkFiles(dir, acc = []) {
    if (!existsSync(dir)) return acc
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
        const full = join(dir, entry.name)
        if (entry.isDirectory()) walkFiles(full, acc)
        else acc.push(full)
    }
    return acc
}

/** 递归剥离 outputSchema 键（微信对 mcp.json 体积有硬限制） */
function stripOutputSchema(value) {
    if (Array.isArray(value)) return value.map(stripOutputSchema)
    if (!value || typeof value !== 'object') return value
    const out = {}
    for (const [key, child] of Object.entries(value)) {
        if (key === 'outputSchema') continue
        out[key] = stripOutputSchema(child)
    }
    return out
}

/**
 * 递归扫描 schema：所有 format === 'page-link' 的节点必须是 string，
 * 并声明了指向同级 properties 字段的 x-link-text-field。
 */
function checkPageLinks(node, parentProps, trail) {
    if (Array.isArray(node)) {
        node.forEach((child, index) => checkPageLinks(child, null, `${trail}[${index}]`))
        return
    }
    if (!node || typeof node !== 'object') return

    if (node.format === 'page-link') {
        const at = trail || '(root)'
        if (node.type !== 'string') {
            fail(`${at}：format=page-link 的节点 type 必须为 string`)
        }
        const linkField = node['x-link-text-field']
        if (typeof linkField !== 'string' || !linkField.trim()) {
            fail(`${at}：format=page-link 的节点必须声明非空 x-link-text-field`)
        } else if (
            !parentProps ||
            !Object.prototype.hasOwnProperty.call(parentProps, linkField)
        ) {
            fail(`${at}：x-link-text-field="${linkField}" 在父级 properties 中不存在`)
        }
    }

    if (node.properties && typeof node.properties === 'object') {
        for (const [key, child] of Object.entries(node.properties)) {
            checkPageLinks(child, node.properties, `${trail}.properties.${key}`)
        }
    }
    if (node.items && typeof node.items === 'object') {
        checkPageLinks(node.items, null, `${trail}.items`)
    }
    for (const key of ['additionalProperties', 'oneOf', 'anyOf', 'allOf', 'not']) {
        const child = node[key]
        if (child && typeof child === 'object') {
            checkPageLinks(child, null, `${trail}.${key}`)
        }
    }
}

function main() {
    const configExists = existsSync(CONFIG_PATH)
    let app = null
    if (existsSync(APP_JSON)) {
        try {
            app = readJson(APP_JSON)
        } catch (e) {
            console.error(`app.json 不是合法 JSON：${e}`)
            process.exit(1)
        }
    }

    if (!configExists) {
        if (!app || !app.agent) {
            console.log('跳过 AI 产物校验：未接入 agent.config.json，且 app.json 无 agent 字段')
            process.exit(0)
        }
        console.error('AI 产物校验未通过：app.json 已声明 agent，但缺少 src/ai-agent/agent.config.json')
        process.exit(1)
    }

    if (!existsSync(DIST)) {
        console.error(`找不到构建产物：${DIST}\n请先执行 npm run build:mp-weixin`)
        process.exit(1)
    }
    if (!app) {
        console.error('找不到构建产物 app.json')
        process.exit(1)
    }

    let config
    try {
        const raw = readFileSync(CONFIG_PATH, 'utf-8')
        config = JSON.parse(raw.replace(/^\uFEFF/, ''))
    } catch (e) {
        console.error(`agent.config.json 不是合法 JSON：${e}`)
        process.exit(1)
    }

    const subRoot = String(config.subPackageRoot || 'packages/pkg-ai-skills')
        .replace(/^\/+/, '')
        .replace(/\/+$/, '')

    const registeredPages = new Set()
    for (const page of app.pages || []) registeredPages.add(normalizePagePath(page))
    for (const sub of app.subPackages || []) {
        for (const page of sub.pages || []) {
            registeredPages.add(normalizePagePath(`${sub.root}/${page}`))
        }
    }

    // 1. 懒加载
    if (app.lazyCodeLoading !== 'requiredComponents') {
        fail(`app.lazyCodeLoading 必须为 requiredComponents（当前：${app.lazyCodeLoading || '未设置'}）`)
    }

    const agent = app.agent
    if (!agent || typeof agent !== 'object') {
        fail('app.json 缺少合法的 agent 字段')
    } else {
        // 2. instruction
        if (agent.instruction) {
            const file = join(DIST, normalizePagePath(agent.instruction))
            if (!existsSync(file)) {
                fail(`agent.instruction 指向的文件不存在：${agent.instruction}`)
            } else {
                const size = statSync(file).size
                if (size > LIMIT.instruction) {
                    fail(
                        `agent.instruction 体积 ${size} 字节，超过 ${LIMIT.instruction} 字节上限：${agent.instruction}`
                    )
                }
            }
        } else {
            fail('app.agent.instruction 未声明')
        }

        // 3. pageMetadata
        if (agent.pageMetadata) {
            const file = join(DIST, normalizePagePath(agent.pageMetadata))
            if (!existsSync(file)) {
                fail(`agent.pageMetadata 指向的文件不存在：${agent.pageMetadata}`)
            } else {
                const size = statSync(file).size
                if (size > LIMIT.pageMetadata) {
                    fail(
                        `agent.pageMetadata 体积 ${size} 字节，超过 ${LIMIT.pageMetadata} 字节上限：${agent.pageMetadata}`
                    )
                }
                let meta = null
                try {
                    meta = readJson(file)
                } catch (e) {
                    fail(`agent.pageMetadata 不是合法 JSON：${e}`)
                }
                if (meta) {
                    for (const item of meta.pages || []) {
                        const pagePath = normalizePagePath(item && item.path)
                        if (!pagePath) {
                            fail('page-meta.json 存在没有 path 的页面条目')
                        } else if (!registeredPages.has(pagePath)) {
                            fail(`page-meta.json 引用了未注册页面：${item.path}`)
                        }
                    }
                }
            }
        } else {
            fail('app.agent.pageMetadata 未声明')
        }

        // 4. skills 数量与归属
        const skills = Array.isArray(agent.skills) ? agent.skills : []
        if (!skills.length) {
            fail('app.agent.skills 为空')
        }
        if (skills.length > LIMIT.maxSkills) {
            fail(`app.agent.skills 数量 ${skills.length}，超过 ${LIMIT.maxSkills} 个上限`)
        }

        const independentRoots = (app.subPackages || [])
            .filter((sub) => sub && sub.independent === true)
            .map((sub) =>
                String(sub.root || '')
                    .replace(/^\/+/, '')
                    .replace(/\/+$/, '')
            )
        const inIndependentRoot = (rel) =>
            independentRoots.some((root) => rel === root || rel.startsWith(root + '/'))

        // 5 & 6. 每个 SKILL 的产物
        let totalApis = 0
        for (const skill of skills) {
            const name = String((skill && skill.name) || '')
            if (!name) {
                fail('agent.skills 存在没有 name 的条目')
                continue
            }
            const skillPath = normalizePagePath(skill.path)
            if (!skillPath) {
                fail(`SKILL ${name} 缺少 path`)
                continue
            }
            if (!inIndependentRoot(skillPath)) {
                fail(`SKILL ${name} 的 path 不属于 independent 分包：${skill.path}`)
                continue
            }
            const skillDir = join(DIST, skillPath.split('/').join(sep))
            if (!existsSync(skillDir)) {
                fail(`SKILL ${name} 目录不存在：${skill.path}`)
                continue
            }

            const skillMd = join(skillDir, 'SKILL.md')
            if (!existsSync(skillMd)) {
                fail(`SKILL ${name} 缺少 SKILL.md`)
            } else {
                const size = statSync(skillMd).size
                if (size > LIMIT.skillDoc) {
                    fail(`SKILL ${name} 的 SKILL.md 体积 ${size} 字节，超过 ${LIMIT.skillDoc} 字节上限`)
                }
            }

            const indexJs = join(skillDir, 'index.js')
            let indexContent = ''
            if (!existsSync(indexJs)) {
                fail(`SKILL ${name} 缺少 index.js`)
            } else {
                indexContent = readFileSync(indexJs, 'utf-8')
            }

            const mcpFile = join(skillDir, 'mcp.json')
            if (!existsSync(mcpFile)) {
                fail(`SKILL ${name} 缺少 mcp.json`)
                continue
            }

            let mcp = null
            try {
                mcp = readJson(mcpFile)
            } catch (e) {
                fail(`SKILL ${name} 的 mcp.json 不是合法 JSON：${e}`)
                continue
            }
            if (!Array.isArray(mcp.apis)) {
                fail(`SKILL ${name} 的 mcp.json 缺少 apis 数组`)
                continue
            }
            totalApis += mcp.apis.length

            const compressed = byteSizeOfString(JSON.stringify(stripOutputSchema(mcp)))
            if (compressed > LIMIT.mcp) {
                fail(`SKILL ${name} 的 mcp.json（剥离 outputSchema 后）${compressed} 字节，超过 ${LIMIT.mcp} 字节上限`)
            }

            for (const api of mcp.apis) {
                if (!api || typeof api !== 'object') {
                    fail(`SKILL ${name} 的 apis 存在非法条目`)
                    continue
                }
                const apiName = String(api.name || '')
                if (!apiName) {
                    fail(`SKILL ${name} 的 apis 存在没有 name 的条目`)
                    continue
                }
                if (indexContent && !indexContent.includes(apiName)) {
                    fail(`SKILL ${name} 的接口 ${apiName} 未在 index.js 中出现（疑似改名漏注册）`)
                }

                const pagePath = api && api._meta && api._meta.ui && api._meta.ui.pagePath
                if (pagePath) {
                    const normalized = normalizePagePath(pagePath)
                    if (!normalized || !registeredPages.has(normalized)) {
                        fail(`SKILL ${name} 的接口 ${apiName} 引用了未注册页面：${pagePath}`)
                    }
                }

                checkPageLinks(api.outputSchema, null, `${skillPath}/${apiName}.outputSchema`)
            }
        }

        // 7. 独立分包隔离红线
        const subRootDir = join(DIST, subRoot.split('/').join(sep))
        if (existsSync(subRootDir)) {
            const REQUIRE_RE = /\brequire\(\s*(['"])([^'"]+)\1\s*\)/g
            for (const file of walkFiles(subRootDir)) {
                if (!file.endsWith('.js')) continue
                const rel = toRel(file).replace(toRel(DIST) + '/', '')
                const src = readFileSync(file, 'utf-8')
                for (const match of src.matchAll(REQUIRE_RE)) {
                    const raw = match[2]
                    if (!raw.startsWith('.')) continue
                    const target = posix.normalize(posix.join(posix.dirname(rel), raw))
                    if (target !== subRoot && !target.startsWith(subRoot + '/')) {
                        fail(`独立分包存在跨包 require：${rel} -> ${raw}`)
                    }
                }
            }
        }

        // 8. 独立分包体积
        let subPackageBytes = 0
        if (existsSync(subRootDir)) {
            for (const file of walkFiles(subRootDir)) {
                subPackageBytes += statSync(file).size
            }
        }
        if (subPackageBytes > LIMIT.maxSubPackageBytes) {
            fail(
                `独立分包 ${subRoot} 体积 ${(subPackageBytes / 1024).toFixed(1)} KB，超过 ${
                    LIMIT.maxSubPackageBytes / 1024
                } KB 上限`
            )
        }

        if (errors.length) {
            console.error('AI 开发模式产物校验未通过：')
            for (const error of errors) console.error(' - ' + error)
            process.exit(1)
        }

        const instructionBytes = agent.instruction
            ? statSync(join(DIST, normalizePagePath(agent.instruction))).size
            : 0
        const pageMetaBytes = agent.pageMetadata
            ? statSync(join(DIST, normalizePagePath(agent.pageMetadata))).size
            : 0

        console.log(
            `AI 开发模式产物校验通过：SKILL ${skills.length} 个 / 原子接口 ${totalApis} 个 / ` +
                `独立分包 ${(subPackageBytes / 1024).toFixed(1)} KB | ` +
                `AGENTS.md ${instructionBytes} 字节 / page-meta.json ${pageMetaBytes} 字节`
        )
    }

    if (errors.length) {
        console.error('AI 开发模式产物校验未通过：')
        for (const error of errors) console.error(' - ' + error)
        process.exit(1)
    }
}

main()
