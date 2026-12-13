<template>
    <section class="faq-tab">
        <div class="faq-filter admin-page-card">
            <div class="faq-segment">
                <button
                    v-for="item in platformOptions"
                    :key="item.value"
                    type="button"
                    class="faq-segment__item"
                    :class="{ 'is-active': platform === item.value }"
                    @click="platform = item.value"
                >
                    {{ item.label }}
                </button>
            </div>

            <div class="faq-chips">
                <button
                    v-for="item in topicOptions"
                    :key="item.value"
                    type="button"
                    class="faq-chip"
                    :class="{ 'is-active': topic === item.value }"
                    @click="topic = item.value"
                >
                    {{ item.label }}
                </button>
            </div>

            <span class="faq-total">{{ filteredFaqs.length }} 条</span>
        </div>

        <el-collapse v-if="filteredFaqs.length" v-model="activeNames" class="faq-collapse">
            <el-collapse-item v-for="faq in filteredFaqs" :key="faq.id" :name="faq.id">
                <template #title>
                    <div class="faq-title">
                        <span class="faq-platform" :class="`is-${faq.platform}`">
                            {{ faq.platform === 'backend' ? '后台' : '小程序' }}
                        </span>
                        <span
                            class="faq-question"
                            v-html="highlightHtml(escapeHtml(faq.question), keyword)"
                        />
                        <span class="faq-topic">{{ faq.topicLabel }}</span>
                    </div>
                </template>

                <div
                    class="faq-answer md-body"
                    v-html="highlightHtml(faq.answerHtml, keyword)"
                />

                <div class="faq-actions">
                    <el-button
                        type="primary"
                        link
                        @click="emit('jump-section', { platform: faq.platform, anchor: faq.relatedAnchor })"
                    >
                        查看对应章节 →
                    </el-button>
                </div>
            </el-collapse-item>
        </el-collapse>

        <el-empty v-else description="未找到匹配问题，可切换手册全文查看" />
    </section>
</template>

<script setup lang="ts">
import { allFaqs } from '../data/manuals'
import { escapeHtml, highlightHtml } from '../utils/manual-parser'
import type { FaqTopic, ManualPlatform } from '../utils/manual-parser'

type PlatformFilter = 'all' | ManualPlatform
type TopicFilter = 'all' | FaqTopic

const props = withDefaults(defineProps<{ keyword?: string }>(), { keyword: '' })

const emit = defineEmits<{
    (event: 'jump-section', payload: { platform: ManualPlatform; anchor: string }): void
}>()

const platformOptions: Array<{ value: PlatformFilter; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'backend', label: '电脑后台' },
    { value: 'frontend', label: '小程序端' }
]

const topicOptions: Array<{ value: TopicFilter; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'account', label: '账号与权限' },
    { value: 'profile', label: '资料与展示' },
    { value: 'package', label: '套餐与定价' },
    { value: 'schedule', label: '档期与订单' },
    { value: 'wedding', label: '备婚与场控' }
]

const platform = ref<PlatformFilter>('all')
const topic = ref<TopicFilter>('all')
const activeNames = ref<string[]>([])

const matchesKeyword = (haystack: string): boolean => {
    const keyword = props.keyword.trim().toLowerCase()
    if (!keyword) {
        return true
    }
    return haystack.toLowerCase().includes(keyword)
}

const filteredFaqs = computed(() =>
    allFaqs
        .filter((faq) => platform.value === 'all' || faq.platform === platform.value)
        .filter((faq) => topic.value === 'all' || faq.topic === topic.value)
        .filter((faq) => matchesKeyword(`${faq.question} ${faq.plainText} ${faq.topicLabel}`))
)

const syncExpanded = () => {
    activeNames.value = props.keyword.trim()
        ? filteredFaqs.value.map((faq) => faq.id)
        : filteredFaqs.value.slice(0, 2).map((faq) => faq.id)
}

watch([platform, topic, () => props.keyword], syncExpanded, { immediate: true })
</script>

<style lang="scss" scoped>
.faq-tab {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.faq-filter {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
    padding: 10px 14px;
}

.faq-segment {
    display: inline-flex;
    padding: 2px;
    border-radius: 8px;
    background: var(--admin-surface-soft);
}

.faq-segment__item {
    height: 26px;
    padding: 0 12px;
    border: none;
    border-radius: 6px;
    background: transparent;
    font-size: 13px;
    color: var(--admin-color-muted);
    cursor: pointer;
    transition: all 0.15s ease;

    &.is-active {
        background: var(--admin-surface-card);
        color: var(--el-color-primary);
        font-weight: 600;
        box-shadow: 0 1px 3px rgba(16, 24, 40, 0.08);
    }
}

.faq-chips {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.faq-chip {
    height: 26px;
    padding: 0 10px;
    border: 1px solid var(--admin-color-border);
    border-radius: 999px;
    background: transparent;
    font-size: 12px;
    color: var(--admin-color-muted);
    cursor: pointer;
    transition: all 0.15s ease;

    &:hover {
        color: var(--el-color-primary);
        border-color: var(--el-color-primary);
    }

    &.is-active {
        border-color: var(--el-color-primary);
        background: color-mix(in srgb, var(--el-color-primary) 10%, transparent);
        color: var(--el-color-primary);
        font-weight: 600;
    }
}

.faq-total {
    margin-left: auto;
    font-size: 12px;
    color: var(--admin-color-muted);
}

.faq-collapse {
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    background: var(--admin-surface-card);
    box-shadow: var(--admin-shadow-soft);
    overflow: hidden;

    :deep(.el-collapse-item__header) {
        height: auto;
        min-height: 54px;
        padding: 10px 16px;
        border-color: var(--admin-color-border);
        line-height: 1.5;
    }

    :deep(.el-collapse-item__wrap) {
        border-color: var(--admin-color-border);
    }

    :deep(.el-collapse-item__content) {
        padding: 12px 16px 14px;
        font-size: 13px;
        line-height: 1.75;
        color: var(--admin-color-title);
    }
}

.faq-title {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    padding-right: 12px;
    text-align: left;
}

.faq-platform {
    flex: none;
    height: 20px;
    padding: 0 7px;
    border-radius: 5px;
    font-size: 11px;
    line-height: 20px;
    font-weight: 600;

    &.is-backend {
        background: color-mix(in srgb, var(--el-color-primary) 12%, transparent);
        color: var(--el-color-primary);
    }

    &.is-frontend {
        background: color-mix(in srgb, #12b76a 14%, transparent);
        color: #0e9f5c;
    }
}

.faq-question {
    font-size: 14px;
    font-weight: 600;
    color: var(--admin-color-title);

    :deep(.help-highlight) {
        padding: 0 1px;
        border-radius: 2px;
        background: #fff1b8;
        color: inherit;
    }
}

.faq-topic {
    margin-left: auto;
    font-size: 12px;
    font-weight: 400;
    color: var(--admin-color-muted);
}

.faq-actions {
    display: flex;
    justify-content: flex-end;
    margin-top: 6px;
}

.md-body {
    :deep(.md-quote) {
        margin: 8px 0;
        padding: 8px 12px;
        border-left: 3px solid var(--el-color-primary);
        border-radius: 0 6px 6px 0;
        background: var(--admin-surface-soft);
        color: var(--admin-color-muted);
    }

    :deep(.md-quote-line) {
        margin: 0;
    }

    :deep(.md-quote .md-list) {
        margin: 4px 0 0;
    }

    :deep(.md-list) {
        margin: 6px 0;
        padding-left: 20px;
    }

    :deep(.md-list li) {
        margin: 3px 0;
    }

    :deep(.md-inline-code) {
        padding: 1px 5px;
        border-radius: 4px;
        background: var(--admin-surface-soft);
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12px;
        color: #b54708;
    }

    :deep(.md-link) {
        color: var(--el-color-primary);
        text-decoration: none;

        &:hover {
            text-decoration: underline;
        }
    }

    :deep(.help-highlight) {
        padding: 0 1px;
        border-radius: 2px;
        background: #fff1b8;
        color: inherit;
    }
}
</style>
