/**
 * 微信 AI 开发模式构建插件
 * ---------------------------------------------------------------
 * 把 `src/ai-agent/` 下的 SKILL 源码编译成微信 AI 开发模式识别的产物：
 *   dist/build/mp-weixin/
 *     ai-agent/AGENTS.md          skill 说明书（可选）
 *     ai-agent/page-meta.json     页面元数据（可选）
 *     packages/pkg-ai-skills/<name>/index.js   自包含 CJS（零外部 require）
 *     packages/pkg-ai-skills/<name>/SKILL.md
 *     packages/pkg-ai-skills/<name>/mcp.json
 *     app.json 的 agent 字段 + independent 分包
 *
 * 关键约束：
 *   1. 独立分包不能 require 主包 —— 所以 index.js 用 esbuild bundle 成完全自包含；
 *   2. 未接入 SKILL（无 agent.config.json）时必须完全 no-op，不能影响原构建；
 *   3. app.json 只在序列化内容变化时写盘，避免 dev watch 死循环。
 *
 * 本插件不限制 apply：dev（uni -p mp-weixin）也要产出，方便真机调试 AI 技能。
 */

import { existsSync, mkdirSync, readFileSync, writeFileSync, copyFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { loadEnv, type Plugin } from 'vite'
import { build as esbuildBuild } from 'esbuild'

export interface WechatAiSkillConfig {
    name: string
    description: string
    /** 源码目录名，默认取 name（src/ai-agent/skills/<dir>） */
    dir?: string
}

export interface AgentConfigFile {
    /** 独立分包根目录，默认 packages/pkg-ai-skills */
    subPackageRoot?: string
    /** 说明书文件名，默认 AGENTS.md（输出至 outDir/ai-agent/AGENTS.md） */
    instruction?: string
    /** 页面元数据文件名，默认 page-meta.json */
    pageMetadata?: string
    skills: WechatAiSkillConfig[]
}

const DEFAULT_API_BASE_URL = 'https://www.gelinshe.com'
const DEFAULT_APP_VERSION = '1.9.4'
const DEFAULT_SUB_PACKAGE_ROOT = 'packages/pkg-ai-skills'

/** 去掉 JSON 里的 // 与 /* *\/ 注释（manifest / agent.config 都可能带） */
function stripJsonComments(text: string): string {
    let out = ''
    let inString = false
    let inLine = false
    let inBlock = false

    for (let i = 0; i < text.length; i += 1) {
        const ch = text[i]
        const next = text[i + 1]

        if (inLine) {
            if (ch === '\n') {
                inLine = false
                out += ch
            }
            continue
        }
        if (inBlock) {
            if (ch === '*' && next === '/') {
                inBlock = false
                i += 1
            }
            continue
        }
        if (inString) {
            out += ch
            if (ch === '\\') {
                out += next
                i += 1
            } else if (ch === '"') {
                inString = false
            }
            continue
        }
        if (ch === '"') {
            inString = true
            out += ch
            continue
        }
        if (ch === '/' && next === '/') {
            inLine = true
            i += 1
            continue
        }
        if (ch === '/' && next === '*') {
            inBlock = true
            i += 1
            continue
        }
        out += ch
    }
    return out
}

/** 从 src/manifest.json 读取 versionName，解析失败兜底 1.9.4 */
function readManifestVersion(rootDir: string): string {
    const manifestPath = resolve(rootDir, 'src/manifest.json')
    if (!existsSync(manifestPath)) return DEFAULT_APP_VERSION
    try {
        const raw = readFileSync(manifestPath, 'utf-8')
        const matched = raw.match(/"versionName"\s*:\s*"([^"]*)"/)
        if (matched && matched[1]) return matched[1]
    } catch (e) {
        /* 忽略，走兜底 */
    }
    return DEFAULT_APP_VERSION
}

function normalizeSubRoot(value: string | undefined): string {
    const cleaned = String(value || '')
        .replace(/^\/+/, '')
        .replace(/\/+$/, '')
    return cleaned || DEFAULT_SUB_PACKAGE_ROOT
}

export function buildWechatAiMode(): Plugin {
    let rootDir = process.cwd()
    let mode = 'production'
    let isBuild = false
    let apiBaseUrl = DEFAULT_API_BASE_URL
    let appVersion = DEFAULT_APP_VERSION

    return {
        name: 'build-wechat-ai-mode',
        configResolved(resolved: any) {
            rootDir = resolved.root
            mode = resolved.mode
            isBuild = resolved.command === 'build'
            try {
                const env = loadEnv(mode, rootDir, '')
                apiBaseUrl =
                    String(env.VITE_APP_BASE_URL || '')
                        .replace(/\/+$/, '') || DEFAULT_API_BASE_URL
            } catch (e) {
                apiBaseUrl = DEFAULT_API_BASE_URL
            }
            appVersion = readManifestVersion(rootDir)
        },
        async writeBundle(options: any) {
            if (process.env.UNI_PLATFORM !== 'mp-weixin') return

            const outDir: string = options?.dir || resolve(rootDir, 'dist/build/mp-weixin')
            const appJsonPath = resolve(outDir, 'app.json')
            const configPath = resolve(rootDir, 'src/ai-agent/agent.config.json')

            // 未接入 AI 技能：原构建完全不受影响
            if (!existsSync(appJsonPath) || !existsSync(configPath)) return

            let config: AgentConfigFile
            try {
                config = JSON.parse(
                    stripJsonComments(readFileSync(configPath, 'utf-8'))
                ) as AgentConfigFile
            } catch (e) {
                console.warn(`[build-wechat-ai-mode] agent.config.json 解析失败，跳过 AI 产物：${e}`)
                return
            }

            const skills = Array.isArray(config.skills)
                ? config.skills.filter((item) => item && item.name)
                : []
            const subRoot = normalizeSubRoot(config.subPackageRoot)
            const instructionName = String(config.instruction || 'AGENTS.md')
            const pageMetaName = String(config.pageMetadata || 'page-meta.json')

            const aiOutDir = resolve(outDir, 'ai-agent')
            mkdirSync(aiOutDir, { recursive: true })

            let hasInstruction = false
            const instructionSrc = resolve(rootDir, 'src/ai-agent', instructionName)
            if (existsSync(instructionSrc)) {
                copyFileSync(instructionSrc, resolve(aiOutDir, instructionName))
                hasInstruction = true
            }

            let hasPageMeta = false
            const pageMetaSrc = resolve(rootDir, 'src/ai-agent', pageMetaName)
            if (existsSync(pageMetaSrc)) {
                copyFileSync(pageMetaSrc, resolve(aiOutDir, pageMetaName))
                hasPageMeta = true
            }

            for (const skill of skills) {
                const skillSrcDir = resolve(rootDir, 'src/ai-agent/skills', skill.dir || skill.name)
                const outSkillDir = resolve(outDir, subRoot, skill.name)
                mkdirSync(outSkillDir, { recursive: true })

                const entryTs = resolve(skillSrcDir, 'index.ts')
                const entryJs = resolve(skillSrcDir, 'index.js')
                const entryPath = existsSync(entryTs) ? entryTs : existsSync(entryJs) ? entryJs : ''

                if (entryPath) {
                    await esbuildBuild({
                        entryPoints: [entryPath],
                        bundle: true,
                        format: 'cjs',
                        platform: 'neutral',
                        mainFields: ['module', 'main'],
                        target: ['es2020'],
                        outfile: resolve(outSkillDir, 'index.js'),
                        minify: isBuild,
                        sourcemap: false,
                        logLevel: 'silent',
                        define: {
                            __AI_API_BASE_URL__: JSON.stringify(apiBaseUrl),
                            __AI_APP_VERSION__: JSON.stringify(appVersion)
                        }
                    })
                } else {
                    console.warn(
                        `[build-wechat-ai-mode] 找不到 SKILL 入口：${skillSrcDir}/index.ts|index.js`
                    )
                }

                for (const fileName of ['SKILL.md', 'mcp.json']) {
                    const src = resolve(skillSrcDir, fileName)
                    if (existsSync(src)) {
                        copyFileSync(src, resolve(outSkillDir, fileName))
                    }
                }
            }

            // 幂等更新 app.json：只在序列化内容变化时写盘
            const currentText = readFileSync(appJsonPath, 'utf-8')
            const app = JSON.parse(stripJsonComments(currentText))
            const before = JSON.stringify(app)

            const subPackages: any[] = Array.isArray(app.subPackages)
                ? app.subPackages
                : Array.isArray(app.subpackages)
                  ? app.subpackages
                  : []
            const existingIdx = subPackages.findIndex(
                (item) => normalizeSubRoot(item?.root) === subRoot
            )
            const independentEntry = {
                root: subRoot,
                independent: true,
                pages:
                    existingIdx >= 0 && Array.isArray(subPackages[existingIdx].pages)
                        ? subPackages[existingIdx].pages
                        : []
            }
            if (existingIdx >= 0) {
                subPackages[existingIdx] = { ...subPackages[existingIdx], ...independentEntry }
            } else {
                subPackages.push(independentEntry)
            }
            app.subPackages = subPackages
            if ('subpackages' in app) delete app.subpackages

            const agent: any = {
                skills: skills.map((skill) => ({
                    name: skill.name,
                    description: skill.description,
                    path: `${subRoot}/${skill.name}`
                }))
            }
            if (hasInstruction) agent.instruction = `ai-agent/${instructionName}`
            if (hasPageMeta) agent.pageMetadata = `ai-agent/${pageMetaName}`
            app.agent = agent

            if (JSON.stringify(app) !== before) {
                writeFileSync(appJsonPath, JSON.stringify(app, null, 2))
            }
        }
    }
}
