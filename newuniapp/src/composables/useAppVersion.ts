import { computed } from 'vue'
import appConfig from '@/config'

function normalizeVersion(raw: unknown): string {
    return String(raw || '')
        .trim()
        .replace(/^v/i, '')
}

let cachedMpVersion: string | null = null

function readMiniProgramVersion(): string {
    if (cachedMpVersion !== null) return cachedMpVersion
    try {
        const info = uni.getAccountInfoSync?.()
        cachedMpVersion = normalizeVersion((info as any)?.miniProgram?.version)
    } catch {
        cachedMpVersion = ''
    }
    return cachedMpVersion
}

/**
 * 小程序版本号唯一读取入口（个人中心 / 关于我们 / 设置页共用）。
 *
 * 口径：
 *   1. 优先读取微信正式版运行期版本号 `uni.getAccountInfoSync().miniProgram.version`（不读取服务端配置版本号）；
 *   2. 开发版 / 体验版 / 非微信端 `miniProgram.version` 为空时，统一回退本地构建配置 `src/config/index.ts` 的 `version`。
 */
export function useAppVersion() {
    const version = computed(() => readMiniProgramVersion() || normalizeVersion(appConfig.version))
    const versionLabel = computed(() => (version.value ? `V${version.value}` : ''))

    return { version, versionLabel }
}
