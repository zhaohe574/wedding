import { defineStore } from 'pinia'
import { getConfig } from '~~/api/app'

interface AppSate {
    config: Record<string, any>
}
export const useAppStore = defineStore({
    id: 'appStore',
    state: (): AppSate => ({
        config: {}
    }),
    getters: {
        // 统一图片地址拼接：无域名配置时降级为同源绝对路径，避免 `undefined/...`；
        // 配置域名去掉尾部斜杠，避免与图片前导斜杠拼出 `//`（与 admin 侧实现一致）。
        getImageUrl: (state) => (url: string) => {
            const rawUrl = String(url || '').trim()
            if (!rawUrl) {
                return ''
            }
            if (
                /^(https?:)?\/\//i.test(rawUrl) ||
                /^(data|blob):/i.test(rawUrl)
            ) {
                return rawUrl
            }
            const domain = String(state.config.domain || '')
                .trim()
                .replace(/\/+$/, '')
            const path = rawUrl.replace(/^\/+/, '')
            return domain ? `${domain}/${path}` : `/${path}`
        },
        getWebsiteConfig: (state) => state.config.website || {},
        getLoginConfig: (state) => state.config.login || {},
        getCopyrightConfig: (state) => state.config.copyright || [],
        getQrcodeConfig: (state) => state.config.qrcode || {},
        getAdminUrl: (state) => state.config.admin_url,
        getSiteStatistics: (state) => state.config.siteStatistics || {}
    },
    actions: {
        async getConfig() {
            const config = await getConfig()
            this.config = config
        }
    }
})
