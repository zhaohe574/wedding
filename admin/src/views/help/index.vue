<template>
    <admin-page-shell title="帮助中心">
        <template #extra>
            <span class="help-updated">更新于 {{ latestUpdatedAt }}</span>
        </template>

        <section class="help-toolbar admin-page-card">
            <el-input
                v-model="keyword"
                class="help-search"
                size="large"
                clearable
                placeholder="搜索常见问题、后台配置项或功能关键词（如：地区价、军火库、场控码、作战舱、纪念卡）"
            >
                <template #prefix>
                    <icon name="el-icon-Search" :size="16" />
                </template>
            </el-input>

            <nav class="help-tabs">
                <button
                    v-for="tab in tabItems"
                    :key="tab.key"
                    type="button"
                    class="help-tab"
                    :class="{ 'is-active': activeTab === tab.key }"
                    @click="handleTabClick(tab.key)"
                >
                    <span>{{ tab.label }}</span>
                    <span class="help-tab__badge">{{ tab.count }}</span>
                </button>
            </nav>
        </section>

        <FaqTab
            v-if="activeTab === 'faq'"
            :keyword="keyword"
            @jump-section="handleJumpSection"
        />
        <MappingTab v-else-if="activeTab === 'mapping'" :keyword="keyword" />
        <ManualReader
            v-else
            :manual="activeManual"
            :keyword="keyword"
            :target-anchor="targetAnchor"
            :jump-nonce="jumpNonce"
            @switch-manual="handleSwitchManual"
        />
    </admin-page-shell>
</template>

<script setup lang="ts">
import { allFaqs, backendManual, frontendManual, impactMappings, latestUpdatedAt } from './data/manuals'
import type { ManualPlatform, ParsedManual } from './utils/manual-parser'

import FaqTab from './components/FaqTab.vue'
import ManualReader from './components/ManualReader.vue'
import MappingTab from './components/MappingTab.vue'

const TAB_KEYS = ['faq', 'mapping', 'backend', 'frontend'] as const
type HelpTab = (typeof TAB_KEYS)[number]

const tabLabels: Record<HelpTab, string> = {
    faq: '常见问题',
    mapping: '配置影响速查',
    backend: '电脑后台手册',
    frontend: '小程序端手册'
}

const route = useRoute()

const readQueryString = (value: unknown): string => {
    if (Array.isArray(value)) {
        const first = value[0]
        return typeof first === 'string' ? first : ''
    }
    return typeof value === 'string' ? value : ''
}

const isHelpTab = (value: string): value is HelpTab =>
    (TAB_KEYS as readonly string[]).includes(value)

const resolveTab = (value: unknown): HelpTab => {
    const text = readQueryString(value)
    return isHelpTab(text) ? text : 'faq'
}

const activeTab = ref<HelpTab>(resolveTab(route.query.tab))
const keyword = ref(readQueryString(route.query.q))
const targetAnchor = ref(readQueryString(route.query.anchor))
const jumpNonce = ref(0)

const activeManual = computed<ParsedManual>(() =>
    activeTab.value === 'backend' ? backendManual : frontendManual
)

const normalizedKeyword = computed(() => keyword.value.trim().toLowerCase())

const countManualSections = (manual: ParsedManual): number => {
    if (!normalizedKeyword.value) {
        return manual.sections.length
    }
    return manual.sections.filter((section) =>
        section.plainText.toLowerCase().includes(normalizedKeyword.value)
    ).length
}

const faqCount = computed(() => {
    if (!normalizedKeyword.value) {
        return allFaqs.length
    }
    return allFaqs.filter((faq) =>
        `${faq.question} ${faq.plainText} ${faq.topicLabel}`
            .toLowerCase()
            .includes(normalizedKeyword.value)
    ).length
})

const mappingCount = computed(() => {
    if (!normalizedKeyword.value) {
        return impactMappings.length
    }
    return impactMappings.filter((row) =>
        row.plainText.toLowerCase().includes(normalizedKeyword.value)
    ).length
})

const tabItems = computed<Array<{ key: HelpTab; label: string; count: number }>>(() => [
    { key: 'faq', label: tabLabels.faq, count: faqCount.value },
    { key: 'mapping', label: tabLabels.mapping, count: mappingCount.value },
    { key: 'backend', label: tabLabels.backend, count: countManualSections(backendManual) },
    { key: 'frontend', label: tabLabels.frontend, count: countManualSections(frontendManual) }
])

// 仅监听外部带 query 进入帮助中心（不再反向 router.replace，避免 main.vue 按 route.fullPath 重建组件和顶部多标签重复追加）
watch(
    () => route.query,
    () => {
        if (route.query.tab !== undefined) {
            const nextTab = resolveTab(route.query.tab)
            if (nextTab !== activeTab.value) {
                activeTab.value = nextTab
            }
        }
        if (route.query.q !== undefined) {
            const nextKeyword = readQueryString(route.query.q)
            if (nextKeyword !== keyword.value) {
                keyword.value = nextKeyword
            }
        }
        if (route.query.anchor !== undefined) {
            const nextAnchor = readQueryString(route.query.anchor)
            if (nextAnchor) {
                targetAnchor.value = nextAnchor
                jumpNonce.value += 1
            }
        }
    }
)

const handleTabClick = (tab: HelpTab) => {
    if (activeTab.value === tab) {
        return
    }
    activeTab.value = tab
    targetAnchor.value = ''
}

const handleJumpSection = (payload: { platform: ManualPlatform; anchor: string }) => {
    activeTab.value = payload.platform
    targetAnchor.value = payload.anchor
    jumpNonce.value += 1
}

const handleSwitchManual = (platform: ManualPlatform) => {
    activeTab.value = platform
    targetAnchor.value = ''
}
</script>

<style lang="scss" scoped>
.help-updated {
    font-size: 12px;
    color: var(--admin-color-muted);
}

.help-toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 14px 16px;
}

.help-search {
    max-width: 720px;

    :deep(.el-input__wrapper) {
        border-radius: var(--admin-radius-sm);
        box-shadow: 0 0 0 1px var(--admin-color-border) inset;

        &.is-focus {
            box-shadow: 0 0 0 1px var(--el-color-primary) inset;
        }
    }
}

.help-tabs {
    display: flex;
    align-items: center;
    gap: 6px;
    overflow-x: auto;
}

.help-tab {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    height: 32px;
    padding: 0 12px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
    font-size: 13px;
    color: var(--admin-color-muted);
    white-space: nowrap;
    cursor: pointer;
    transition: all 0.15s ease;

    &:hover {
        background: var(--admin-surface-soft);
        color: var(--admin-color-title);
    }

    &.is-active {
        border-color: color-mix(in srgb, var(--el-color-primary) 30%, transparent);
        background: color-mix(in srgb, var(--el-color-primary) 9%, transparent);
        color: var(--el-color-primary);
        font-weight: 600;
    }
}

.help-tab__badge {
    min-width: 20px;
    height: 18px;
    padding: 0 5px;
    border-radius: 999px;
    background: var(--admin-surface-soft);
    font-size: 11px;
    line-height: 18px;
    text-align: center;
    color: var(--admin-color-muted);
}

.help-tab.is-active .help-tab__badge {
    background: color-mix(in srgb, var(--el-color-primary) 16%, transparent);
    color: var(--el-color-primary);
}
</style>
