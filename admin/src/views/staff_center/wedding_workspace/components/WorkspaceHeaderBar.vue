<template>
    <header class="ws-bar">
        <div class="ws-bar__left">
            <el-select
                :model-value="selectedOrderId"
                class="ws-bar__order"
                filterable
                remote
                clearable
                :disabled="false"
                :remote-method="onOrderSearch"
                :loading="orderSearching"
                placeholder="搜索订单号 / 新人 / 场地"
                @change="(v) => emit('update:selectedOrderId', v)"
            >
                <el-option
                    v-for="row in orderOptions"
                    :key="row.order_id"
                    :label="orderOptionLabel(row)"
                    :value="row.order_id"
                />
            </el-select>

            <div v-if="hasDetail" class="ws-bar__badges">
                <el-tag size="small" effect="plain">{{ orderStatusText }}</el-tag>
                <el-tag size="small" effect="plain">V{{ versionNo }}</el-tag>
                <el-tag
                    v-if="liveVersion > 0 && liveVersion !== versionNo"
                    size="small"
                    type="success"
                    effect="plain"
                >
                    现场执行 V{{ liveVersion }}
                </el-tag>
                <el-tag size="small" :type="ceremonyTagType">{{ ceremonyStatusText }}</el-tag>
                <span v-if="dirty" class="ws-bar__dirty">● 未保存</span>
            </div>
        </div>

        <div v-if="hasDetail" class="ws-bar__right">
            <el-button
                size="small"
                plain
                @click="emit('toggle-meta')"
            >
                {{ metaCollapsed ? '展开新人信息' : '收起左栏' }}
            </el-button>

            <div class="ws-bar__apply">
                <el-select
                    :model-value="selectedFlowId"
                    class="ws-bar__flow"
                    size="small"
                    filterable
                    clearable
                    :disabled="writeDisabled"
                    placeholder="选整场母版"
                    @update:model-value="(v) => emit('update:selectedFlowId', v)"
                >
                    <el-option
                        v-for="flow in flows"
                        :key="flow.id"
                        :label="flow.style_tag ? `${flow.tpl_name} · ${flow.style_tag}` : flow.tpl_name"
                        :value="flow.id"
                    />
                </el-select>
                <el-button
                    type="primary"
                    plain
                    size="small"
                    :loading="applying"
                    :disabled="!selectedFlowId || writeDisabled"
                    @click="emit('apply-flow')"
                >
                    60 秒套用
                </el-button>
            </div>

            <el-button
                size="small"
                :type="dirty ? 'warning' : 'default'"
                :loading="savingProgram"
                :disabled="writeDisabled"
                @click="emit('save-program')"
            >
                保存草稿
            </el-button>

            <el-button
                type="primary"
                size="small"
                :loading="publishing"
                :disabled="writeDisabled"
                @click="emit('publish')"
            >
                发布给新人
            </el-button>

            <el-dropdown trigger="click" :disabled="writeDisabled" @command="onMoreCommand">
                <el-button size="small" plain :disabled="writeDisabled">
                    交付与工具 ▾
                </el-button>
                <template #dropdown>
                    <el-dropdown-menu>
                        <el-dropdown-item command="pad">场控 8 位音控码</el-dropdown-item>
                        <el-dropdown-item command="print">导出 A4 铁三角全套手卡</el-dropdown-item>
                        <el-dropdown-item command="memorial">声音纪念卡补照与点亮</el-dropdown-item>
                        <el-dropdown-item command="template" divided>高光流程反存母版</el-dropdown-item>
                    </el-dropdown-menu>
                </template>
            </el-dropdown>
        </div>
    </header>
</template>

<script setup lang="ts">
import type { WeddingCeremonyFlowTplDto } from '@shared/contracts'

import type { WeddingWorkspaceOrderRow } from '@/api/wedding-workspace'

defineProps<{
    selectedOrderId?: number
    orderOptions: WeddingWorkspaceOrderRow[]
    orderSearching: boolean
    orderOptionLabel: (row: WeddingWorkspaceOrderRow) => string
    onOrderSearch: (query: string) => void
    hasDetail: boolean
    orderStatusText: string
    versionNo: number
    liveVersion: number
    ceremonyStatusText: string
    ceremonyTagType: 'success' | 'warning' | 'info'
    dirty: boolean
    metaCollapsed: boolean
    selectedFlowId?: number
    flows: WeddingCeremonyFlowTplDto[]
    applying: boolean
    savingProgram: boolean
    publishing: boolean
    writeDisabled?: boolean
}>()

const emit = defineEmits<{
    (e: 'update:selectedOrderId', value: number | undefined): void
    (e: 'update:selectedFlowId', value: number | undefined): void
    (e: 'toggle-meta'): void
    (e: 'apply-flow'): void
    (e: 'save-program'): void
    (e: 'publish'): void
    (e: 'open-pad'): void
    (e: 'open-print'): void
    (e: 'open-memorial'): void
    (e: 'open-template'): void
}>()

function onMoreCommand(cmd: string) {
    if (cmd === 'pad') emit('open-pad')
    else if (cmd === 'print') emit('open-print')
    else if (cmd === 'memorial') emit('open-memorial')
    else if (cmd === 'template') emit('open-template')
}
</script>

<style scoped lang="scss">
.ws-bar {
    position: sticky;
    top: 0;
    z-index: 25;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 16px;
    border-radius: 14px;
    background: var(--admin-surface-card, #ffffff);
    border: 1px solid var(--admin-color-border, #e6ebf2);
    box-shadow: 0 6px 18px rgba(16, 24, 40, 0.05);
    flex-wrap: wrap;
}

.ws-bar__left,
.ws-bar__right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.ws-bar__order {
    width: 280px;
}

.ws-bar__badges {
    display: flex;
    align-items: center;
    gap: 6px;
}

.ws-bar__dirty {
    font-size: 12px;
    font-weight: 600;
    color: #d97706;
}

.ws-bar__apply {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding-right: 8px;
    border-right: 1px solid var(--admin-color-border, #e6ebf2);
}

.ws-bar__flow {
    width: 180px;
}
</style>
