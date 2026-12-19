<script lang="ts" setup>
import { ID_INJECTION_KEY, ElConfigProvider } from 'element-plus'
import zhCn from 'element-plus/es/locale/lang/zh-cn'
import { useAppStore } from './stores/app'

provide(ID_INJECTION_KEY, {
    prefix: 100,
    current: 0
})
const config = {
    locale: zhCn,
    size: 'small' as const
}
const appStore = useAppStore()
const websiteConfig = computed(() => appStore.getWebsiteConfig || {})
const statisticsConfig = computed(() => appStore.getSiteStatistics || {})

const resolveIconType = (href: string): string | undefined => {
    const cleanPath = href.split(/[?#]/)[0].toLowerCase()
    if (cleanPath.endsWith('.ico')) return 'image/x-icon'
    if (cleanPath.endsWith('.png')) return 'image/png'
    if (cleanPath.endsWith('.webp')) return 'image/webp'
    if (cleanPath.endsWith('.svg')) return 'image/svg+xml'
    if (cleanPath.endsWith('.jpg') || cleanPath.endsWith('.jpeg')) {
        return 'image/jpeg'
    }
    if (cleanPath.endsWith('.gif')) return 'image/gif'
    return undefined
}

// 全局默认 head：使用响应式 getter，确保站点配置异步就绪后及时更新，并通过固定 id 原地替换 favicon。
useHead(() => {
    const meta: Array<{ name: string; content: string }> = []
    const faviconHref =
        String(websiteConfig.value.pc_ico || '').trim() || '/pc/favicon.ico'
    const faviconType = resolveIconType(faviconHref)
    const link: Array<{
        id: string
        rel: string
        href: string
        type?: string
    }> = [
        {
            id: 'pc-favicon',
            rel: 'icon',
            href: faviconHref,
            ...(faviconType ? { type: faviconType } : {})
        }
    ]
    const script: Array<{ type: string; innerHTML: string }> = []

    if (websiteConfig.value.pc_desc) {
        meta.push({
            name: 'description',
            content: websiteConfig.value.pc_desc
        })
    }
    if (websiteConfig.value.pc_keywords) {
        meta.push({
            name: 'keywords',
            content: websiteConfig.value.pc_keywords
        })
    }

    const clarityCode = statisticsConfig.value.clarity_code
    if (clarityCode) {
        script.push({
            type: 'text/javascript',
            innerHTML: `
        (function(c,l,a,r,i,t,y){
          c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
          t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
          y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
        })(window, document, "clarity", "script", "${clarityCode}");
      `
        })
    }

    return { meta, link, script }
})
</script>
<template>
    <ElConfigProvider v-bind="config">
        <NuxtLayout>
            <NuxtLoadingIndicator color="#d8b16a" :height="2" />
            <NuxtPage />
        </NuxtLayout>
    </ElConfigProvider>
</template>

<style lang="scss">
html,
body {
    margin: 0;
    padding: 0;
    background-color: var(--pc-bg, #151210);
}
</style>
