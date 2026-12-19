<template>
    <section class="materials-panel">
        <div class="panel-bar">
            <div class="panel-bar__progress">
                <div class="progress-item">
                    <span class="progress-item__value">
                        {{ summaryView.ready_count }}<em>/{{ summaryView.total }}</em>
                    </span>
                    <span class="progress-item__label">已备齐</span>
                </div>
                <span class="progress-divider" />
                <div class="progress-item">
                    <span class="progress-item__value">
                        {{ summaryView.critical_keeper_bound_count }}<em>/{{ summaryView.critical_count }}</em>
                    </span>
                    <span class="progress-item__label">贵重道具已绑保管人</span>
                </div>
            </div>

            <div class="panel-bar__filters">
                <button
                    v-for="filter in filters"
                    :key="filter.value"
                    type="button"
                    class="chip"
                    :class="{ 'is-active': activeFilter === filter.value }"
                    @click="activeFilter = filter.value"
                >
                    {{ filter.label }}
                </button>
            </div>

            <button type="button" class="btn btn--gold" @click="openDialog">+ 补充自备物资</button>
        </div>

        <div v-if="!items.length" class="empty">
            <svg class="empty__icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M4 9.5 12 5l8 4.5v9L12 23l-8-4.5v-9Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" />
                <path d="m4 9.5 8 4.5 8-4.5M12 14v9" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" />
            </svg>
            <p class="empty__title">本场还没有登记备婚物资</p>
            <button type="button" class="btn btn--gold" @click="openDialog">+ 补充第一件自备物资</button>
        </div>

        <template v-else>
            <div v-if="!visibleItems.length" class="filter-empty">当前筛选下暂无物资</div>

            <div v-else class="m-table">
                <div class="m-head">
                    <span />
                    <span>分类</span>
                    <span>物资名称</span>
                    <span>数量</span>
                    <span>贵重</span>
                    <span>保管人</span>
                    <span>手机号</span>
                    <span>备注</span>
                    <span>筹备方</span>
                    <span>携带</span>
                    <span>关联节点</span>
                    <span>状态</span>
                    <span>操作</span>
                </div>

                <div
                    v-for="row in visibleItems"
                    :key="row.id"
                    class="m-row"
                    :class="{ 'is-critical': row.is_critical_prop === 1, 'is-readonly': !editableMeta(row) }"
                >
                    <div class="m-cell m-cell--check">
                        <el-checkbox
                            :model-value="row.prepare_status === 'ready'"
                            :disabled="isBusy(row)"
                            @change="toggleReady(row)"
                        />
                    </div>

                    <div class="m-cell">
                        <el-select
                            v-if="editableMeta(row)"
                            v-model="row.category"
                            size="small"
                            filterable
                            allow-create
                            default-first-option
                            :disabled="isBusy(row)"
                            @change="markDirty(row)"
                        >
                            <el-option v-for="option in categoryOptions" :key="option" :label="option" :value="option" />
                        </el-select>
                        <span v-else class="m-text">{{ formatMaterialCategory(row.category) }}</span>
                    </div>

                    <div class="m-cell">
                        <el-input
                            v-if="editableMeta(row)"
                            v-model="row.item_name"
                            size="small"
                            maxlength="40"
                            :disabled="isBusy(row)"
                            @input="markDirty(row)"
                        />
                        <span v-else class="m-name">{{ row.item_name }}</span>
                    </div>

                    <div class="m-cell">
                        <el-input
                            v-if="editableMeta(row)"
                            v-model="row.quantity_text"
                            size="small"
                            maxlength="20"
                            :disabled="isBusy(row)"
                            @input="markDirty(row)"
                        />
                        <span v-else class="m-text">{{ row.quantity_text || '1份' }}</span>
                    </div>

                    <div class="m-cell m-cell--flag">
                        <el-switch
                            v-if="editableMeta(row)"
                            :model-value="row.is_critical_prop === 1"
                            size="small"
                            :disabled="isBusy(row)"
                            @change="toggleCritical(row, $event)"
                        />
                        <span v-else-if="row.is_critical_prop === 1" class="tag tag--gold">贵重</span>
                        <span v-else class="m-muted">—</span>
                    </div>

                    <div class="m-cell">
                        <el-select
                            v-model="row.keeper_name"
                            size="small"
                            filterable
                            allow-create
                            default-first-option
                            clearable
                            placeholder="保管人"
                            :disabled="isBusy(row)"
                            @change="onKeeperChange(row)"
                        >
                            <el-option v-for="keeper in savedKeepers" :key="keeper.name" :label="keeper.name" :value="keeper.name" />
                        </el-select>
                    </div>

                    <div class="m-cell">
                        <el-input
                            v-model="row.keeper_mobile"
                            size="small"
                            maxlength="20"
                            placeholder="手机号"
                            :disabled="isBusy(row)"
                            @input="markDirty(row)"
                        />
                    </div>

                    <div class="m-cell">
                        <el-input
                            v-model="row.remark"
                            size="small"
                            maxlength="100"
                            placeholder="备注"
                            :disabled="isBusy(row)"
                            @input="markDirty(row)"
                        />
                    </div>

                    <div class="m-cell">
                        <el-select
                            v-if="editableMeta(row)"
                            v-model="row.owner_side"
                            size="small"
                            :disabled="isBusy(row)"
                            @change="markDirty(row)"
                        >
                            <el-option
                                v-for="option in ownerSideOptions"
                                :key="option.value"
                                :label="option.label"
                                :value="option.value"
                            />
                        </el-select>
                        <span
                            v-else-if="row.owner_side !== 'both'"
                            class="tag tag--side"
                            :class="`tag--side-${row.owner_side}`"
                        >
                            {{ WEDDING_OWNER_SIDE_LABEL[row.owner_side] }}
                        </span>
                        <span v-else class="m-muted">—</span>
                    </div>

                    <div class="m-cell">
                        <el-select
                            v-if="editableMeta(row)"
                            v-model="row.bring_stage"
                            size="small"
                            :disabled="isBusy(row)"
                            @change="markDirty(row)"
                        >
                            <el-option
                                v-for="option in bringStageOptions"
                                :key="option.value"
                                :label="option.label"
                                :value="option.value"
                            />
                        </el-select>
                        <span v-else-if="row.bring_stage === 'pre_hotel'" class="tag">婚前送酒店</span>
                        <span v-else class="m-muted">—</span>
                    </div>

                    <div class="m-cell">
                        <el-select
                            v-if="editableMeta(row)"
                            v-model="row.timeline_node_id"
                            size="small"
                            :disabled="isBusy(row)"
                            @change="markDirty(row)"
                        >
                            <el-option label="不关联" :value="0" />
                            <el-option
                                v-for="node in timelineNodes"
                                :key="node.id"
                                :label="nodeOptionLabel(node)"
                                :value="Number(node.id)"
                            />
                        </el-select>
                        <span
                            v-else-if="nodeShort(row)"
                            class="m-node"
                            :title="nodeTitle(row)"
                        >
                            {{ nodeShort(row) }}
                        </span>
                        <span v-else class="m-muted">—</span>
                    </div>

                    <div class="m-cell m-cell--tags">
                        <span v-if="row.source_party === 'hotel'" class="tag">酒店提供</span>
                        <span v-else-if="row.source_party === 'team'" class="tag">团队提供</span>
                        <span v-if="row.handover_status === 'director_received'" class="tag tag--gold">督导已点收</span>
                        <span v-else-if="row.handover_status === 'returned'" class="tag tag--green">已归还</span>
                        <span v-if="!sourceLabel(row) && row.handover_status === 'with_keeper'" class="m-muted">—</span>
                    </div>

                    <div class="m-cell m-cell--actions">
                        <button
                            type="button"
                            class="btn btn--save"
                            :class="{ 'is-dirty': row.dirty }"
                            :disabled="!canSave(row) || isBusy(row)"
                            @click="saveRow(row)"
                        >
                            {{ isBusy(row) ? '保存中…' : '保存' }}
                        </button>
                        <el-popconfirm
                            v-if="editableMeta(row)"
                            title="确认删除该自备物资？"
                            width="220"
                            @confirm="deleteRow(row)"
                        >
                            <template #reference>
                                <button type="button" class="btn btn--danger" :disabled="isBusy(row)">删除</button>
                            </template>
                        </el-popconfirm>
                    </div>
                </div>
            </div>
        </template>

        <el-dialog
            v-model="dialogVisible"
            title="补充自备物资"
            width="520px"
            append-to-body
            :close-on-click-modal="false"
        >
            <div class="quick-form">
                <div class="quick-field">
                    <span class="quick-field__label">分类</span>
                    <el-select v-model="form.category" size="small" filterable allow-create default-first-option>
                        <el-option v-for="option in categoryOptions" :key="option" :label="option" :value="option" />
                    </el-select>
                </div>

                <div class="quick-field quick-field--wide">
                    <span class="quick-field__label">物资名称</span>
                    <el-input v-model="form.item_name" size="small" maxlength="40" placeholder="如：敬酒服、戒指盒" />
                </div>

                <div class="quick-field">
                    <span class="quick-field__label">数量</span>
                    <el-input v-model="form.quantity_text" size="small" maxlength="20" placeholder="1份" />
                </div>

                <div class="quick-field quick-field--switch">
                    <span class="quick-field__label">贵重道具</span>
                    <el-switch v-model="form.is_critical" />
                </div>

                <div class="quick-field">
                    <span class="quick-field__label">筹备方</span>
                    <el-select v-model="form.owner_side" size="small">
                        <el-option
                            v-for="option in ownerSideOptions"
                            :key="option.value"
                            :label="option.label"
                            :value="option.value"
                        />
                    </el-select>
                </div>

                <div class="quick-field">
                    <span class="quick-field__label">携带时机</span>
                    <el-select v-model="form.bring_stage" size="small">
                        <el-option
                            v-for="option in bringStageOptions"
                            :key="option.value"
                            :label="option.label"
                            :value="option.value"
                        />
                    </el-select>
                </div>

                <div class="quick-field">
                    <span class="quick-field__label">保管人</span>
                    <el-input v-model="form.keeper_name" size="small" maxlength="20" placeholder="姓名" />
                </div>

                <div class="quick-field">
                    <span class="quick-field__label">手机号</span>
                    <el-input v-model="form.keeper_mobile" size="small" maxlength="20" placeholder="选填" />
                </div>

                <div class="quick-field quick-field--wide">
                    <span class="quick-field__label">关联时间轴节点</span>
                    <el-select v-model="form.timeline_node_id" size="small" clearable placeholder="不关联">
                        <el-option label="不关联" :value="0" />
                        <el-option
                            v-for="node in timelineNodes"
                            :key="node.id"
                            :label="nodeOptionLabel(node)"
                            :value="Number(node.id)"
                        />
                    </el-select>
                </div>

                <div v-if="savedKeepers.length" class="keeper-quick">
                    <span class="keeper-quick__label">本场保管人</span>
                    <button
                        v-for="keeper in savedKeepers"
                        :key="keeper.name"
                        type="button"
                        class="keeper-chip"
                        @click="useKeeper(keeper)"
                    >
                        {{ keeper.name }}
                    </button>
                </div>

                <div class="quick-field quick-field--wide">
                    <span class="quick-field__label">备注</span>
                    <el-input v-model="form.remark" size="small" maxlength="100" placeholder="存放位置 / 交接提醒" />
                </div>
            </div>

            <template #footer>
                <div class="dialog-foot">
                    <button type="button" class="btn" @click="dialogVisible = false">取消</button>
                    <button
                        type="button"
                        class="btn btn--gold"
                        :disabled="!form.item_name.trim() || busyId === 'new'"
                        @click="submitNew"
                    >
                        {{ busyId === 'new' ? '登记中…' : '登记物资' }}
                    </button>
                </div>
            </template>
        </el-dialog>
    </section>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import type {
    WeddingCoupleTimelineNodeDto,
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingMaterialPrepareStatus,
    WeddingMaterialPropDto,
    WeddingMaterialSourceParty,
    WeddingPropHandoverStatus
} from '@shared/contracts'
import {
    WEDDING_BRING_STAGE_LABEL,
    WEDDING_MATERIAL_CATEGORY_PRESETS,
    WEDDING_OWNER_SIDE_LABEL,
    formatMaterialCategory,
    formatWeddingDayShort
} from '@shared/utils/wedding-day'

interface MaterialRow {
    id: number
    category: string
    item_name: string
    quantity_text: string
    source_party: WeddingMaterialSourceParty
    owner_side: WeddingMaterialOwnerSide
    bring_stage: WeddingMaterialBringStage
    timeline_node_id: number
    is_critical_prop: number
    prepare_status: WeddingMaterialPrepareStatus
    keeper_name: string
    keeper_mobile: string
    handover_status: WeddingPropHandoverStatus
    remark: string
    dirty: boolean
}

type MaterialFilter =
    | 'all'
    | 'todo'
    | 'critical'
    | 'missing_keeper'
    | 'groom'
    | 'bride'
    | 'pre_hotel'
    | 'couple'

const props = defineProps<{
    items: WeddingMaterialPropDto[]
    summary: {
        total: number
        ready_count: number
        critical_count: number
        critical_keeper_bound_count: number
        director_received_count?: number
        returned_count?: number
    } | null
    busyId: number | string | null
    timelineNodes: WeddingCoupleTimelineNodeDto[]
    initialFilter?: string
}>()

const emit = defineEmits<{
    (
        e: 'save',
        payload: {
            item_id?: number
            category?: string
            item_name?: string
            quantity_text?: string
            is_critical_prop?: 0 | 1
            prepare_status?: 'todo' | 'ready'
            keeper_name?: string
            keeper_mobile?: string
            remark?: string
            owner_side?: WeddingMaterialOwnerSide
            bring_stage?: WeddingMaterialBringStage
            timeline_node_id?: number
        }
    ): void
    (e: 'delete', itemId: number): void
}>()

const filters: Array<{ value: MaterialFilter; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'todo', label: '待准备' },
    { value: 'critical', label: '贵重道具' },
    { value: 'missing_keeper', label: '缺保管人' },
    { value: 'groom', label: '男方备' },
    { value: 'bride', label: '女方备' },
    { value: 'pre_hotel', label: '婚前送酒店' },
    { value: 'couple', label: '我的自备' }
]

const ownerSideOptions: Array<{ value: WeddingMaterialOwnerSide; label: string }> = [
    { value: 'both', label: WEDDING_OWNER_SIDE_LABEL.both },
    { value: 'groom', label: WEDDING_OWNER_SIDE_LABEL.groom },
    { value: 'bride', label: WEDDING_OWNER_SIDE_LABEL.bride }
]

const bringStageOptions: Array<{ value: WeddingMaterialBringStage; label: string }> = [
    { value: 'wedding_day', label: WEDDING_BRING_STAGE_LABEL.wedding_day },
    { value: 'pre_hotel', label: WEDDING_BRING_STAGE_LABEL.pre_hotel }
]

const defaultCategories = [...WEDDING_MATERIAL_CATEGORY_PRESETS]

function resolveInitialFilter(value?: string): MaterialFilter {
    if (value === 'todo') return 'todo'
    if (value === 'unbound') return 'missing_keeper'
    if (value === 'pre_hotel') return 'pre_hotel'
    return 'all'
}

const activeFilter = ref<MaterialFilter>(resolveInitialFilter(props.initialFilter))
const rows = ref<MaterialRow[]>([])
const dialogVisible = ref(false)

const form = reactive({
    category: '新人自备',
    item_name: '',
    quantity_text: '1份',
    is_critical: false,
    owner_side: 'both' as WeddingMaterialOwnerSide,
    bring_stage: 'wedding_day' as WeddingMaterialBringStage,
    timeline_node_id: 0,
    keeper_name: '',
    keeper_mobile: '',
    remark: ''
})

watch(
    () => props.initialFilter,
    (value) => {
        activeFilter.value = resolveInitialFilter(value)
    }
)

const summaryView = computed(() => {
    if (props.summary) {
        return {
            total: Number(props.summary.total) || 0,
            ready_count: Number(props.summary.ready_count) || 0,
            critical_count: Number(props.summary.critical_count) || 0,
            critical_keeper_bound_count: Number(props.summary.critical_keeper_bound_count) || 0
        }
    }
    let ready = 0
    let critical = 0
    let bound = 0
    props.items.forEach((item) => {
        if (item.prepare_status === 'ready') ready += 1
        if (item.is_critical_prop === 1) {
            critical += 1
            if (item.handover_status === 'with_keeper' && item.keeper_name) bound += 1
        }
    })
    return {
        total: props.items.length,
        ready_count: ready,
        critical_count: critical,
        critical_keeper_bound_count: bound
    }
})

const savedKeepers = computed(() => {
    const map = new Map<string, string>()
    props.items.forEach((item) => {
        const name = String(item.keeper_name || '').trim()
        if (!name) return
        if (!map.has(name)) map.set(name, String(item.keeper_mobile || '').trim())
    })
    return Array.from(map, ([name, mobile]) => ({ name, mobile }))
})

const categoryOptions = computed(() => {
    const set = new Set<string>(defaultCategories)
    props.items.forEach((item) => {
        const category = formatMaterialCategory(item.category, '')
        if (category) set.add(category)
    })
    return Array.from(set)
})

const visibleItems = computed(() =>
    rows.value.filter((row) => {
        switch (activeFilter.value) {
            case 'todo':
                return row.prepare_status === 'todo'
            case 'critical':
                return row.is_critical_prop === 1
            case 'missing_keeper':
                return row.is_critical_prop === 1 && !row.keeper_name.trim()
            case 'groom':
                return row.owner_side === 'groom'
            case 'bride':
                return row.owner_side === 'bride'
            case 'pre_hotel':
                return row.bring_stage === 'pre_hotel'
            case 'couple':
                return row.source_party === 'couple'
            default:
                return true
        }
    })
)

function rowFromItem(item: WeddingMaterialPropDto): MaterialRow {
    return {
        id: Number(item.id) || 0,
        category: formatMaterialCategory(item.category, '新人自备'),
        item_name: String(item.item_name || ''),
        quantity_text: String(item.quantity_text || ''),
        source_party: item.source_party,
        owner_side: item.owner_side || 'both',
        bring_stage: item.bring_stage || 'wedding_day',
        timeline_node_id: Number(item.timeline_node_id) || 0,
        is_critical_prop: item.is_critical_prop === 1 ? 1 : 0,
        prepare_status: item.prepare_status === 'ready' ? 'ready' : 'todo',
        keeper_name: String(item.keeper_name || ''),
        keeper_mobile: String(item.keeper_mobile || ''),
        handover_status: item.handover_status,
        remark: String(item.remark || ''),
        dirty: false
    }
}

function syncRows(items: WeddingMaterialPropDto[]) {
    const byId = new Map<number, WeddingMaterialPropDto>()
    items.forEach((item) => byId.set(Number(item.id), item))

    const next: MaterialRow[] = []
    rows.value.forEach((row) => {
        const item = byId.get(row.id)
        if (!item) return
        next.push(row.dirty ? row : rowFromItem(item))
    })

    const existingIds = new Set(next.map((row) => row.id))
    items.forEach((item) => {
        if (!existingIds.has(Number(item.id))) next.push(rowFromItem(item))
    })

    rows.value = next
}

watch(() => props.items, (items) => syncRows(items || []), { immediate: true })

function editableMeta(row: MaterialRow): boolean {
    return row.source_party === 'couple' && row.handover_status === 'with_keeper'
}

function isBusy(row: MaterialRow): boolean {
    return props.busyId === row.id
}

function canSave(row: MaterialRow): boolean {
    if (!row.dirty) return false
    if (editableMeta(row) && !row.item_name.trim()) return false
    return true
}

function sourceLabel(row: MaterialRow): string {
    if (row.source_party === 'hotel') return '酒店提供'
    if (row.source_party === 'team') return '团队提供'
    return ''
}

function nodeOptionLabel(node: WeddingCoupleTimelineNodeDto): string {
    return `${formatWeddingDayShort(Number(node.day_offset) || 0)} ${node.base_time} · ${node.title}`
}

function linkedNode(row: MaterialRow): WeddingCoupleTimelineNodeDto | null {
    if (!row.timeline_node_id) return null
    return props.timelineNodes.find((node) => Number(node.id) === row.timeline_node_id) || null
}

function nodeShort(row: MaterialRow): string {
    const node = linkedNode(row)
    if (!node) return ''
    return `${formatWeddingDayShort(Number(node.day_offset) || 0)} · ${node.base_time}`
}

function nodeTitle(row: MaterialRow): string {
    return linkedNode(row)?.title || ''
}

function markDirty(row: MaterialRow) {
    row.dirty = true
}

function toggleReady(row: MaterialRow) {
    if (isBusy(row)) return
    const next: WeddingMaterialPrepareStatus = row.prepare_status === 'ready' ? 'todo' : 'ready'
    row.prepare_status = next
    emit('save', { item_id: row.id, prepare_status: next })
}

function toggleCritical(row: MaterialRow, value: string | number | boolean) {
    if (!editableMeta(row) || isBusy(row)) return
    row.is_critical_prop = value ? 1 : 0
    markDirty(row)
}

function onKeeperChange(row: MaterialRow) {
    const keeper = savedKeepers.value.find((item) => item.name === row.keeper_name.trim())
    if (keeper?.mobile && !row.keeper_mobile.trim()) row.keeper_mobile = keeper.mobile
    markDirty(row)
}

function saveRow(row: MaterialRow) {
    if (!canSave(row) || isBusy(row)) return
    const payload: {
        item_id: number
        category?: string
        item_name?: string
        quantity_text?: string
        is_critical_prop?: 0 | 1
        keeper_name: string
        keeper_mobile: string
        remark: string
        owner_side?: WeddingMaterialOwnerSide
        bring_stage?: WeddingMaterialBringStage
        timeline_node_id?: number
    } = {
        item_id: row.id,
        keeper_name: row.keeper_name.trim(),
        keeper_mobile: row.keeper_mobile.trim(),
        remark: row.remark.trim()
    }
    if (editableMeta(row)) {
        payload.category = row.category.trim()
        payload.item_name = row.item_name.trim()
        payload.quantity_text = row.quantity_text.trim()
        payload.is_critical_prop = row.is_critical_prop === 1 ? 1 : 0
        payload.owner_side = row.owner_side
        payload.bring_stage = row.bring_stage
        payload.timeline_node_id = row.timeline_node_id
    }
    emit('save', payload)
    row.dirty = false
}

function deleteRow(row: MaterialRow) {
    if (row.id > 0) emit('delete', row.id)
}

function openDialog() {
    form.category = '新人自备'
    form.item_name = ''
    form.quantity_text = '1份'
    form.is_critical = false
    form.owner_side = 'both'
    form.bring_stage = 'wedding_day'
    form.timeline_node_id = 0
    form.keeper_name = ''
    form.keeper_mobile = ''
    form.remark = ''
    dialogVisible.value = true
}

function useKeeper(keeper: { name: string; mobile: string }) {
    form.keeper_name = keeper.name
    if (keeper.mobile) form.keeper_mobile = keeper.mobile
}

function submitNew() {
    const name = form.item_name.trim()
    if (!name || props.busyId === 'new') return
    emit('save', {
        category: form.category.trim(),
        item_name: name,
        quantity_text: form.quantity_text.trim(),
        is_critical_prop: form.is_critical ? 1 : 0,
        keeper_name: form.keeper_name.trim(),
        keeper_mobile: form.keeper_mobile.trim(),
        remark: form.remark.trim(),
        owner_side: form.owner_side,
        bring_stage: form.bring_stage,
        timeline_node_id: form.timeline_node_id
    })
    dialogVisible.value = false
}
</script>

<style scoped>
.materials-panel {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.panel-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}

.panel-bar__progress {
    display: flex;
    align-items: center;
    gap: 14px;
}

.progress-item {
    display: flex;
    align-items: baseline;
    gap: 6px;
}

.progress-item__value {
    font-family: var(--font-serif);
    font-size: 20px;
    font-weight: 600;
    color: var(--c-ink);
    font-variant-numeric: tabular-nums;
    letter-spacing: 0.01em;
}

.progress-item__value em {
    font-style: normal;
    font-size: 12px;
    color: var(--c-ink-3);
    margin-left: 1px;
}

.progress-item__label {
    font-size: 11px;
    color: var(--c-ink-3);
}

.progress-divider {
    width: 1px;
    height: 22px;
    background: var(--c-line);
}

.panel-bar__filters {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.chip {
    height: 30px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid var(--c-line);
    background: transparent;
    color: var(--c-ink-3);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
}

.chip:hover {
    border-color: var(--c-line-strong);
    color: var(--c-ink);
}

.chip.is-active {
    background: var(--c-brand-bg);
    border-color: var(--c-brand);
    color: var(--c-brand-text);
    font-weight: 600;
}

.btn {
    height: 30px;
    padding: 0 14px;
    border-radius: 9px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
    color: var(--c-ink-2);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease, opacity 0.16s ease;
    white-space: nowrap;
}

.btn:hover:not(:disabled) {
    border-color: var(--c-line-strong);
    color: var(--c-ink);
}

.btn:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}

.btn--gold {
    height: 34px;
    padding: 0 18px;
    border-color: var(--c-brand);
    background: var(--c-brand);
    color: var(--c-ink);
    font-weight: 600;
}

.btn--gold:hover:not(:disabled) {
    background: var(--c-brand-soft);
    border-color: var(--c-brand-soft);
    color: var(--c-ink);
}

.btn--save.is-dirty {
    border-color: var(--c-brand);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    font-weight: 600;
}

.btn--danger {
    color: #a4432f;
}

.btn--danger:hover:not(:disabled) {
    border-color: #e0b8ae;
    background: #fbeee9;
    color: #a4432f;
}

.empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12px;
    padding: 54px 24px;
    border-radius: 16px;
    border: 1px dashed var(--c-line-strong);
    background: var(--c-surface-2);
}

.empty__icon {
    width: 34px;
    height: 34px;
    color: var(--c-brand);
}

.empty__title {
    margin: 0;
    font-size: 14px;
    color: var(--c-ink-2);
}

.filter-empty {
    padding: 40px 20px;
    text-align: center;
    font-size: 13px;
    color: var(--c-ink-3);
    border-radius: 14px;
    border: 1px dashed var(--c-line);
    background: var(--c-surface);
}

.m-table {
    overflow-x: auto;
    border-radius: 14px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
}

.m-head,
.m-row {
    display: grid;
    grid-template-columns:
        28px 92px minmax(116px, 1.15fr) 64px 48px 98px 104px minmax(128px, 1.2fr)
        86px 106px 102px 88px 116px;
    align-items: center;
    gap: 8px;
    width: 100%;
    min-width: 1296px;
    box-sizing: border-box;
    padding: 0 12px;
}

.m-head {
    height: 40px;
    background: var(--c-surface-2);
    border-bottom: 1px solid var(--c-line);
    font-size: 11px;
    color: var(--c-ink-3);
    letter-spacing: 0.04em;
}

.m-head > span {
    white-space: nowrap;
}

.m-head > span:last-child {
    text-align: right;
}

.m-row {
    min-height: 52px;
    padding-top: 7px;
    padding-bottom: 7px;
    border-bottom: 1px solid var(--c-line);
    transition: background 0.16s ease;
}

.m-row:last-child {
    border-bottom: none;
}

.m-row:hover {
    background: #fffbf2;
}

.m-row.is-critical {
    box-shadow: inset 3px 0 0 var(--c-brand);
}

.m-row.is-readonly {
    background: #fdfaf3;
}

.m-row.is-readonly:hover {
    background: #fbf6ec;
}

.m-cell {
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 5px;
    flex-wrap: wrap;
}

.m-cell :deep(.el-select),
.m-cell :deep(.el-input) {
    width: 100%;
    min-width: 0;
}

.m-cell :deep(.el-select__wrapper) {
    min-width: 0;
    box-sizing: border-box;
}

.m-cell--check {
    justify-content: center;
}

.m-cell--check :deep(.el-checkbox) {
    margin-right: 0;
    height: 24px;
}

.m-cell--flag {
    justify-content: flex-start;
}

.m-cell--actions {
    justify-content: flex-end;
    flex-wrap: nowrap;
    gap: 6px;
}

.m-cell--actions .btn {
    height: 26px;
    padding: 0 8px;
}

.m-text {
    font-size: 12px;
    color: var(--c-ink-2);
    line-height: 1.4;
    word-break: break-all;
}

.m-name {
    font-size: 13px;
    font-weight: 600;
    color: var(--c-ink);
    line-height: 1.4;
    word-break: break-all;
}

.m-muted {
    font-size: 12px;
    color: var(--c-ink-3);
    opacity: 0.6;
}

.m-node {
    font-size: 11px;
    color: var(--c-ink-2);
    line-height: 1.4;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.tag {
    display: inline-flex;
    align-items: center;
    height: 20px;
    padding: 0 7px;
    border-radius: 5px;
    background: var(--c-surface-2);
    border: 1px solid var(--c-line);
    color: var(--c-ink-2);
    font-size: 10px;
    white-space: nowrap;
}

.tag--gold {
    background: var(--c-brand-bg);
    border-color: #ecd9b4;
    color: var(--c-brand-text);
    font-weight: 600;
}

.tag--green {
    background: #e9f0e5;
    border-color: #cdddc4;
    color: #4e6b43;
    font-weight: 600;
}

.tag--side {
    border: none;
    background: transparent;
    padding: 0;
    font-size: 11px;
}

.tag--side-groom {
    color: #526677;
}

.tag--side-bride {
    color: #8a5a60;
}

.quick-form {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px 16px;
}

.quick-field {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
}

.quick-field--wide {
    grid-column: span 2;
}

.quick-field--switch {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
    padding: 0 2px;
}

.quick-field__label {
    font-size: 11px;
    color: var(--c-ink-3);
}

.keeper-quick {
    grid-column: span 2;
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: -4px;
}

.keeper-quick__label {
    font-size: 11px;
    color: var(--c-ink-3);
}

.keeper-chip {
    height: 24px;
    padding: 0 10px;
    border-radius: 999px;
    border: 1px solid var(--c-line);
    background: var(--c-surface-2);
    color: var(--c-ink-2);
    font-size: 11px;
    cursor: pointer;
    transition: border-color 0.16s ease, color 0.16s ease;
}

.keeper-chip:hover {
    border-color: var(--c-brand);
    color: var(--c-brand-text);
}

.dialog-foot {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
}

@media (max-width: 720px) {
    .quick-form {
        grid-template-columns: 1fr;
    }

    .quick-field--wide,
    .keeper-quick {
        grid-column: auto;
    }
}
</style>
