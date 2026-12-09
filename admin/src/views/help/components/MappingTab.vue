<template>
    <section class="mapping-tab">
        <div class="mapping-filter admin-page-card">
            <el-select v-model="activeModule" class="mapping-module" size="default">
                <el-option label="全部模块" value="all" />
                <el-option v-for="module in modules" :key="module" :label="module" :value="module" />
            </el-select>

            <div class="mapping-chips">
                <button
                    v-for="item in effectOptions"
                    :key="item.value"
                    type="button"
                    class="mapping-chip"
                    :class="{ 'is-active': effect === item.value }"
                    @click="effect = item.value"
                >
                    {{ item.label }}
                </button>
            </div>

            <span class="mapping-total">{{ filteredRows.length }} 项</span>
        </div>

        <div class="mapping-table admin-page-card">
            <el-table :data="filteredRows" stripe size="large" class="mapping-table__inner">
                <el-table-column label="后台配置模块" width="120">
                    <template #default="{ row }">
                        <span class="mapping-module-name" v-html="highlight(row.module)" />
                    </template>
                </el-table-column>
                <el-table-column label="具体配置项" min-width="200">
                    <template #default="{ row }">
                        <span v-html="highlight(row.field)" />
                    </template>
                </el-table-column>
                <el-table-column label="生效方式" width="150">
                    <template #default="{ row }">
                        <el-tag
                            :type="effectTagOf(row)"
                            size="small"
                            effect="light"
                            class="mapping-effect-tag"
                        >
                            {{ row.effectMode }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="影响客户小程序前台的显示位置" min-width="320">
                    <template #default="{ row }">
                        <span class="mapping-impact" v-html="highlight(row.frontendImpact)" />
                    </template>
                </el-table-column>
            </el-table>
        </div>

        <el-alert type="info" :closable="false" class="mapping-note">
            <template #title>
                <span class="mapping-note__content" v-html="adminManagedNoteHtml" />
            </template>
        </el-alert>
    </section>
</template>

<script setup lang="ts">
import { adminManagedNoteHtml, impactMappings } from '../data/manuals'
import { escapeHtml, highlightHtml } from '../utils/manual-parser'
import type { ImpactMappingRow } from '../utils/manual-parser'

type EffectFilter = 'all' | ImpactMappingRow['effectType']

const props = withDefaults(defineProps<{ keyword?: string }>(), { keyword: '' })

const effectOptions: Array<{ value: EffectFilter; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'instant', label: '立即生效' },
    { value: 'review', label: '需审核' },
    { value: 'conditional', label: '其他条件' }
]

const effectMeta: Record<
    ImpactMappingRow['effectType'],
    'success' | 'warning' | 'info'
> = {
    instant: 'success',
    review: 'warning',
    conditional: 'info'
}

const activeModule = ref('all')
const effect = ref<EffectFilter>('all')

const effectTagOf = (row: ImpactMappingRow) => effectMeta[row.effectType] ?? 'info'

const modules = computed(() => Array.from(new Set(impactMappings.map((row) => row.module))))

const filteredRows = computed(() => {
    const keyword = props.keyword.trim().toLowerCase()
    return impactMappings
        .filter((row) => activeModule.value === 'all' || row.module === activeModule.value)
        .filter((row) => effect.value === 'all' || row.effectType === effect.value)
        .filter((row) => !keyword || row.plainText.toLowerCase().includes(keyword))
})

const highlight = (text: string): string => highlightHtml(escapeHtml(text), props.keyword)
</script>

<style lang="scss" scoped>
.mapping-tab {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.mapping-filter {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
    padding: 10px 14px;
}

.mapping-module {
    width: 170px;
}

.mapping-chips {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}

.mapping-chip {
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

.mapping-total {
    margin-left: auto;
    font-size: 12px;
    color: var(--admin-color-muted);
}

.mapping-table {
    padding: 4px;
    overflow: hidden;

    :deep(.el-table) {
        --el-table-header-bg-color: var(--table-header-bg-color);
        --el-table-border-color: var(--admin-color-border);
        border-radius: calc(var(--admin-radius-md) - 4px);
    }

    :deep(.el-table th.el-table__cell) {
        font-weight: 600;
        color: var(--admin-color-title);
    }

    :deep(.el-table .cell) {
        line-height: 1.65;
        color: var(--admin-color-title);
    }
}

.mapping-module-name {
    font-weight: 600;
}

.mapping-effect-tag {
    height: auto;
    padding: 2px 8px;
    line-height: 1.45;
    white-space: normal;
    text-align: left;
}

.mapping-impact {
    font-size: 13px;
}

.mapping-note {
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    background: var(--admin-surface-card);

    :deep(.el-alert__title) {
        color: var(--admin-color-muted);
        line-height: 1.7;
    }

    :deep(.el-alert__icon) {
        align-self: flex-start;
        margin-top: 2px;
    }
}

.mapping-note__content {
    :deep(strong) {
        color: var(--admin-color-title);
    }

    :deep(.md-inline-code) {
        padding: 1px 5px;
        border-radius: 4px;
        background: var(--admin-surface-soft);
        font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        font-size: 12px;
        color: #b54708;
    }
}

:deep(.help-highlight) {
    padding: 0 1px;
    border-radius: 2px;
    background: #fff1b8;
    color: inherit;
}
</style>
