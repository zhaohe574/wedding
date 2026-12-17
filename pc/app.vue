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

// 全局默认 head：使用响应式 getter，确保站点配置异步就绪后及时更新，并始终提供 favicon 兜底。
useHead(() => {
    const meta: Array<{ name: string; content: string }> = []
    const link: Array<{ rel: string; href: string }> = [
        { rel: 'icon', href: websiteConfig.value.pc_ico || '/pc/favicon.ico' }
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
