import * as fs from 'node:fs'
import * as path from 'node:path'
import { fileURLToPath } from 'node:url'

import type { Plugin, ResolvedConfig } from 'vite'

const MIME_MAP: Record<string, string> = {
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.gif': 'image/gif',
    '.svg': 'image/svg+xml'
}

/**
 * 将仓库根目录 docs/manuals/staff/assets/ 零重复映射到后台静态路径：
 * - Dev: 拦截 `${base}manuals/staff/assets/*` 直接流式返回源文件；
 * - Build: 自动复制到 `dist/manuals/staff/assets/`，随 release.mjs 一并发布。
 */
export function staffManualAssetsPlugin(): Plugin {
    const pluginDir = path.dirname(fileURLToPath(import.meta.url))
    const assetsSourceDir = path.resolve(pluginDir, '../../docs/manuals/staff/assets')
    const urlSubPath = 'manuals/staff/assets/'
    let resolvedConfig: ResolvedConfig

    return {
        name: 'staff-manual-assets',
        configResolved(config) {
            resolvedConfig = config
        },
        configureServer(server) {
            const base = resolvedConfig.base.endsWith('/')
                ? resolvedConfig.base
                : `${resolvedConfig.base}/`
            const routePrefix = `${base}${urlSubPath}`

            server.middlewares.use((req, res, next) => {
                const rawUrl = (req.url || '').split('?')[0]
                if (!rawUrl.startsWith(routePrefix)) {
                    next()
                    return
                }

                let relativePath = ''
                try {
                    relativePath = decodeURIComponent(rawUrl.slice(routePrefix.length))
                } catch {
                    res.statusCode = 400
                    res.end('Bad Request')
                    return
                }

                const resolvedFile = path.resolve(assetsSourceDir, relativePath)
                const relativeToRoot = path.relative(assetsSourceDir, resolvedFile)
                if (
                    relativeToRoot.startsWith('..') ||
                    path.isAbsolute(relativeToRoot) ||
                    !fs.existsSync(resolvedFile) ||
                    !fs.statSync(resolvedFile).isFile()
                ) {
                    res.statusCode = 404
                    res.end('Not Found')
                    return
                }

                const ext = path.extname(resolvedFile).toLowerCase()
                res.setHeader('Content-Type', MIME_MAP[ext] || 'application/octet-stream')
                res.setHeader('Cache-Control', 'no-cache')
                fs.createReadStream(resolvedFile).pipe(res)
            })
        },
        writeBundle(outputOptions) {
            if (!fs.existsSync(assetsSourceDir)) {
                return
            }
            const outDir = outputOptions.dir
                ? path.resolve(outputOptions.dir)
                : path.resolve(resolvedConfig.root, resolvedConfig.build.outDir)
            const targetDir = path.join(outDir, 'manuals', 'staff', 'assets')
            fs.rmSync(targetDir, { recursive: true, force: true })
            fs.mkdirSync(targetDir, { recursive: true })
            fs.cpSync(assetsSourceDir, targetDir, { recursive: true })
        }
    }
}
