<template>
    <div v-loading="loading" class="timeline">
        <div class="timeline__toolbar">
            <div class="timeline__group">
                <el-select
                    v-model="selectedTplIds"
                    class="timeline__tpl"
                    size="small"
                    multiple
                    collapse-tags
                    filterable
                    placeholder="选择全天时间模块"
                >
                    <el-option
                        v-for="tpl in timelineTemplates"
                        :key="tpl.id"
                        :label="tpl.tpl_name"
                        :value="tpl.id"
                    />
                </el-select>
                <el-button
                    type="primary"
                    plain
                    size="small"
                    :loading="applying"
                    :disabled="!selectedTplIds.length || loading || writeDisabled || loadedOrderId !== orderId"
                    @click="handleApplyTemplates"
                >
                    套用时间模块
                </el-button>
                <el-button size="small" @click="addNode">新增节点</el-button>
                <el-button
                    type="primary"
                    size="small"
                    :loading="saving"
                    :disabled="loading || writeDisabled || loadedOrderId !== orderId"
                    @click="handleSave"
                >
                    保存时间轴
                </el-button>
            </div>

            <div class="timeline__group timeline__shift">
                <span class="timeline__shift-label">快捷顺延</span>
                <el-select v-model="shiftFromNodeId" class="timeline__from" size="small">
                    <el-option :value="0" label="全部未完成节点" />
                    <el-option
                        v-for="node in nodes"
                        :key="node.id"
                        :value="node.id"
                        :label="`${previewEffectiveTime(node)} ${node.title || '未命名节点'}`"
                        :disabled="!node.id || node.is_done === 1"
                    />
                </el-select>
                <el-button
                    v-for="delta in SHIFT_DELTAS"
                    :key="delta"
                    size="small"
                    :loading="shifting"
                    :disabled="loading || writeDisabled || loadedOrderId !== orderId"
                    @click="handleShift(delta)"
                >
                    {{ delta > 0 ? `+${delta}分` : `${delta}分` }}
                </el-button>
                <el-button
                    v-if="hasAnyDelay"
                    size="small"
                    type="warning"
                    plain
                    :loading="shifting"
                    :disabled="loading || writeDisabled || loadedOrderId !== orderId"
                    @click="handleResetDelay"
                >
                    归零顺延
                </el-button>
            </div>
        </div>

        <div class="timeline__filter">
            <span class="timeline__filter-label">视角筛选</span>
            <el-radio-group v-model="roleFilter" size="small">
                <el-radio-button label="">全部 ({{ nodes.length }})</el-radio-button>
                <el-radio-button
                    v-for="opt in TIMELINE_ROLE_OPTIONS"
                    :key="opt.value"
                    :label="opt.value"
                >
                    {{ opt.label }}
                </el-radio-button>
            </el-radio-group>
            <span class="timeline__filter-label">归属方</span>
            <el-radio-group v-model="sideFilter" size="small">
                <el-radio-button label="all">全部</el-radio-button>
                <el-radio-button label="groom">{{ WEDDING_PARTY_SIDE_LABEL.groom }}</el-radio-button>
                <el-radio-button label="bride">{{ WEDDING_PARTY_SIDE_LABEL.bride }}</el-radio-button>
            </el-radio-group>
        </div>

        <el-empty v-if="!filteredNodes.length" description="当前筛选无时间轴节点" :image-size="72" />

        <div
            v-for="{ node, index } in filteredNodes"
            :key="node.id || `new-${index}`"
            class="node"
            :class="{ 'is-done': node.is_done === 1 }"
        >
            <div class="node__head">
                <span class="node__time">{{ previewEffectiveTime(node) }}</span>
                <span v-if="node.day_offset !== 0" class="node__day">
                    {{ formatWeddingDayShort(node.day_offset) }}
                </span>
                <span v-if="node.party_side === 'groom'" class="node__side">男方</span>
                <span v-else-if="node.party_side === 'bride'" class="node__side">女方</span>
                <el-tag
                    v-if="node.delay_offset_min"
                    size="small"
                    effect="plain"
                    :type="node.delay_offset_min > 0 ? 'warning' : 'success'"
                >
                    {{ delayLabel(node.delay_offset_min) }}
                </el-tag>
                <el-input
                    v-model="node.title"
                    class="node__title"
                    size="small"
                    placeholder="节点标题"
                />
                <el-switch
                    :model-value="node.is_done === 1"
                    size="small"
                    inline-prompt
                    active-text="已打卡"
                    inactive-text="打卡"
                    :disabled="!node.id || togglingId === node.id"
                    @change="(value) => handleToggleDone(node, Boolean(value))"
                />
                <el-button link :disabled="index === 0" @click="moveNode(index, -1)">↑</el-button>
                <el-button
                    link
                    :disabled="index === nodes.length - 1"
                    @click="moveNode(index, 1)"
                >
                    ↓
                </el-button>
                <el-button link type="danger" @click="nodes.splice(index, 1)">删除</el-button>
            </div>

            <div class="node__grid">
                <div class="field">
                    <span class="field__label">日期</span>
                    <el-select
                        v-model="node.day_offset"
                        class="field__control"
                        size="small"
                        @change="sortNodes"
                    >
                        <el-option
                            v-for="option in dayOffsetOptions"
                            :key="option.value"
                            :label="option.label"
                            :value="option.value"
                        />
                    </el-select>
                </div>
                <div class="field">
                    <span class="field__label">基准时间</span>
                    <el-time-select
                        v-model="node.base_time"
                        class="field__control"
                        size="small"
                        start="00:00"
                        step="00:05"
                        end="23:55"
                        :clearable="false"
                        @change="sortNodes"
                    />
                </div>
                <div class="field">
                    <span class="field__label">归属方</span>
                    <el-select v-model="node.party_side" class="field__control" size="small">
                        <el-option
                            v-for="(label, value) in WEDDING_PARTY_SIDE_LABEL"
                            :key="value"
                            :label="label"
                            :value="value"
                        />
                    </el-select>
                </div>
                <div class="field">
                    <span class="field__label">地点</span>
                    <el-input
                        v-model="node.location_name"
                        class="field__control"
                        size="small"
                        placeholder="地点名称"
                    />
                </div>
                <div class="field">
                    <span class="field__label">地址</span>
                    <el-input
                        v-model="node.address"
                        class="field__control"
                        size="small"
                        placeholder="详细地址"
                    />
                </div>
            </div>

            <div class="node__grid node__grid--coords">
                <div class="field">
                    <span class="field__label">纬度（支持粘贴 纬,经）</span>
                    <el-input
                        v-model="node.latitude"
                        class="field__control"
                        size="small"
                        placeholder="如 31.230416 或 31.23,121.47"
                        @change="(val) => handleLatPaste(node, String(val || ''))"
                    />
                </div>
                <div class="field">
                    <span class="field__label">经度</span>
                    <el-input
                        v-model="node.longitude"
                        class="field__control"
                        size="small"
                        placeholder="如 121.473701"
                    />
                </div>
                <div class="field">
                    <span class="field__label">可见角色</span>
                    <el-select
                        v-model="node.visible_roles"
                        class="field__control"
                        size="small"
                        multiple
                        collapse-tags
                        placeholder="选择可见角色"
                        @change="syncRoleTips(node)"
                    >
                        <el-option
                            v-for="option in TIMELINE_ROLE_OPTIONS"
                            :key="option.value"
                            :label="option.label"
                            :value="option.value"
                        />
                    </el-select>
                </div>
            </div>

            <div v-if="node.visible_roles.length" class="node__tips">
                <div v-for="role in node.visible_roles" :key="role" class="node__tip">
                    <span class="node__tip-role">{{ roleLabel(role) }}</span>
                    <el-input
                        v-model="node.role_tips[role]"
                        size="small"
                        :placeholder="`${roleLabel(role)}差异化提示`"
                    />
                </div>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type {
    WeddingDayPlanTplDto,
    WeddingDayTimelineNodeDto,
    WeddingPartySide,
    WeddingTimelineRole
} from '@shared/contracts'
import {
    WEDDING_CREW_ROLE_LABEL,
    WEDDING_KIN_ROLE_LABEL
} from '@shared/contracts'
import {
    formatWeddingDayLabel,
    formatWeddingDayShort,
    matchesPartySide,
    WEDDING_DAY_PRESETS,
    WEDDING_PARTY_SIDE_LABEL
} from '@shared/utils/wedding-day'
import { ElMessage } from 'element-plus'
import { computed, nextTick, ref, watch } from 'vue'

import {
    weddingWorkspaceApplyDayPlanTemplates,
    weddingWorkspaceResetTimelineDelay,
    weddingWorkspaceSaveTimeline,
    weddingWorkspaceShiftTimeline,
    weddingWorkspaceTimelineLists,
    weddingWorkspaceToggleTimelineDone
} from '@/api/wedding-workspace'

interface TimelineNodeEditor {
    id: number
    module_key: string
    day_offset: number
    party_side: WeddingPartySide
    base_time: string
    delay_offset_min: number
    effective_time: string
    title: string
    location_name: string
    address: string
    latitude: string
    longitude: string
    visible_roles: WeddingTimelineRole[]
    role_tips: Record<string, string>
    contacts: WeddingDayTimelineNodeDto['contacts']
    is_done: 0 | 1
    sort: number
}

const props = defineProps<{
    orderId: number
    dayPlanTemplates: WeddingDayPlanTplDto[]
    serviceDate?: string
    writeDisabled?: boolean
}>()

const emit = defineEmits<{
    (event: 'change-nodes', nodes: WeddingDayTimelineNodeDto[]): void
}>()

const roleFilter = ref<WeddingTimelineRole | ''>('')
const sideFilter = ref<'all' | 'groom' | 'bride'>('all')

const SHIFT_DELTAS = [10, 15, 30, -10]

const ROLE_LABELS: Record<string, string> = {
    ...WEDDING_CREW_ROLE_LABEL,
    ...WEDDING_KIN_ROLE_LABEL
}

const TIMELINE_ROLE_OPTIONS = Object.entries(ROLE_LABELS).map(([value, label]) => ({
    value: value as WeddingTimelineRole,
    label
}))

const loading = ref(false)
const applying = ref(false)
const saving = ref(false)
const shifting = ref(false)
const togglingId = ref(0)

const nodes = ref<TimelineNodeEditor[]>([])
const selectedTplIds = ref<number[]>([])
const shiftFromNodeId = ref(0)

const loadedOrderId = ref(0)
const dirty = ref(false)
const suppressDirty = ref(false)

let requestSeq = 0

const timelineTemplates = computed(() =>
    props.dayPlanTemplates.filter(
        (tpl) => tpl.tpl_type === 'timeline_module' && tpl.status === 1
    )
)

const toEditors = (list: WeddingDayTimelineNodeDto[]): TimelineNodeEditor[] =>
    list.map((node) => ({
        id: node.id,
        module_key: node.module_key || 'custom',
        day_offset: Number(node.day_offset) || 0,
        party_side: node.party_side || 'both',
        base_time: node.base_time || '08:00',
        delay_offset_min: Number(node.delay_offset_min) || 0,
        effective_time: node.effective_time || node.base_time || '08:00',
        title: node.title || '',
        location_name: node.location_name || '',
        address: node.address || '',
        latitude: node.latitude === null || node.latitude === undefined ? '' : String(node.latitude),
        longitude:
            node.longitude === null || node.longitude === undefined
                ? ''
                : String(node.longitude),
        visible_roles: [...(node.visible_roles || [])],
        role_tips: { ...(node.role_tips || {}) },
        contacts: [...(node.contacts || [])],
        is_done: node.is_done === 1 ? 1 : 0,
        sort: Number(node.sort) || 0
    }))

const applyNodes = (list: WeddingDayTimelineNodeDto[]) => {
    nodes.value = toEditors(list)
    if (
        shiftFromNodeId.value > 0 &&
        !nodes.value.some((node) => node.id === shiftFromNodeId.value)
    ) {
        shiftFromNodeId.value = 0
    }
}

const loadTimeline = async () => {
    const orderId = Number(props.orderId) || 0
    if (!orderId) {
        nodes.value = []
        shiftFromNodeId.value = 0
        loadedOrderId.value = 0
        dirty.value = false
        return
    }
    const seq = ++requestSeq
    loadedOrderId.value = 0
    loading.value = true
    try {
        const result = await weddingWorkspaceTimelineLists({ order_id: orderId })
        if (seq === requestSeq) {
            suppressDirty.value = true
            applyNodes(result.timeline || [])
            loadedOrderId.value = orderId
            void nextTick(() => {
                dirty.value = false
                suppressDirty.value = false
            })
        }
    } catch {
        if (seq === requestSeq) {
            loadedOrderId.value = 0
            nodes.value = []
            shiftFromNodeId.value = 0
            dirty.value = false
        }
    } finally {
        if (seq === requestSeq) {
            loading.value = false
        }
    }
}

watch(
    () => props.orderId,
    () => {
        selectedTplIds.value = []
        shiftFromNodeId.value = 0
        void loadTimeline()
    },
    { immediate: true }
)

const roleLabel = (role: string) => ROLE_LABELS[role] || role

const delayLabel = (offset: number) => (offset > 0 ? `+${offset} 分` : `${offset} 分`)

const parseTimeToMinutes = (text: string): number | null => {
    const matched = /^(\d{1,2}):(\d{2})$/.exec((text || '').trim())
    if (!matched) return null
    const hour = Number(matched[1])
    const minute = Number(matched[2])
    if (hour > 23 || minute > 59) return null
    return hour * 60 + minute
}

const previewEffectiveTime = (node: TimelineNodeEditor): string => {
    const minutes = parseTimeToMinutes(node.base_time)
    if (minutes === null) return node.effective_time || '08:00'
    let total = (minutes + (Number(node.delay_offset_min) || 0)) % 1440
    if (total < 0) total += 1440
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`
}

const toCoordinate = (text: string): number | null => {
    if (!String(text || '').trim()) return null
    const value = Number(text)
    return Number.isFinite(value) ? value : null
}

const BASE_DAY_OFFSETS = [-3, -2, -1, 0, 1]

const dayOffsetOptions = computed(() => {
    const base = BASE_DAY_OFFSETS.map((offset) => {
        const preset = WEDDING_DAY_PRESETS.find((item) => item.value === offset)
        return {
            value: offset,
            label: `${preset ? preset.label : formatWeddingDayShort(offset)}(${offset})`
        }
    })
    const extras = new Set<number>()
    nodes.value.forEach((node) => {
        const offset = Number(node.day_offset) || 0
        if (!BASE_DAY_OFFSETS.includes(offset)) extras.add(offset)
    })
    const extraOptions = Array.from(extras)
        .sort((a, b) => a - b)
        .map((offset) => ({
            value: offset,
            label: props.serviceDate
                ? `${formatWeddingDayLabel(props.serviceDate, offset)}(${offset})`
                : `${formatWeddingDayShort(offset)}(${offset})`
        }))
    return [...base, ...extraOptions]
})

const sortNodes = () => {
    nodes.value = [...nodes.value].sort((a, b) => {
        if (a.day_offset !== b.day_offset) return a.day_offset - b.day_offset
        return previewEffectiveTime(a).localeCompare(previewEffectiveTime(b))
    })
}

const buildPayload = () =>
    nodes.value.map((node, index) => ({
        id: node.id,
        module_key: node.module_key,
        day_offset: node.day_offset,
        party_side: node.party_side,
        base_time: node.base_time,
        delay_offset_min: node.delay_offset_min,
        title: node.title,
        location_name: node.location_name,
        address: node.address,
        latitude: toCoordinate(node.latitude),
        longitude: toCoordinate(node.longitude),
        visible_roles: [...node.visible_roles],
        role_tips: { ...node.role_tips },
        contacts: node.contacts,
        sort: (index + 1) * 10
    }))

const addNode = () => {
    nodes.value.push({
        id: 0,
        module_key: 'custom',
        day_offset: 0,
        party_side: 'both',
        base_time: '08:00',
        delay_offset_min: 0,
        effective_time: '08:00',
        title: '',
        location_name: '',
        address: '',
        latitude: '',
        longitude: '',
        visible_roles: ['mc', 'butler', 'director'],
        role_tips: {},
        contacts: [],
        is_done: 0,
        sort: nodes.value.length * 10
    })
    sortNodes()
}

const moveNode = (index: number, delta: number) => {
    const target = index + delta
    if (target < 0 || target >= nodes.value.length) return
    const next = [...nodes.value]
    const [moved] = next.splice(index, 1)
    next.splice(target, 0, moved)
    nodes.value = next
}

const syncRoleTips = (node: TimelineNodeEditor) => {
    Object.keys(node.role_tips).forEach((role) => {
        if (!node.visible_roles.includes(role as WeddingTimelineRole)) {
            delete node.role_tips[role]
        }
    })
    node.visible_roles.forEach((role) => {
        if (node.role_tips[role] === undefined) {
            node.role_tips[role] = ''
        }
    })
}

const canWriteTimeline = () =>
    !loading.value &&
    !props.writeDisabled &&
    loadedOrderId.value > 0 &&
    loadedOrderId.value === Number(props.orderId)

const warnNotReady = () => {
    ElMessage.warning('时间轴未就绪或正在切换订单，请稍后重试')
}

const commitNodes = (list: WeddingDayTimelineNodeDto[]) => {
    suppressDirty.value = true
    applyNodes(list)
    dirty.value = false
    void nextTick(() => {
        suppressDirty.value = false
    })
}

const handleApplyTemplates = async () => {
    if (!canWriteTimeline()) {
        warnNotReady()
        return
    }
    if (!selectedTplIds.value.length) return
    const targetOrderId = Number(props.orderId)
    applying.value = true
    try {
        const result = await weddingWorkspaceApplyDayPlanTemplates({
            order_id: targetOrderId,
            tpl_ids: [...selectedTplIds.value]
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitNodes(result.timeline || [])
        selectedTplIds.value = []
        ElMessage.success('时间模块已套用')
    } catch {
        // 请求层已提示错误
    } finally {
        applying.value = false
    }
}

const handleSave = async () => {
    if (!canWriteTimeline()) {
        warnNotReady()
        return
    }
    if (nodes.value.some((node) => !node.title.trim())) {
        ElMessage.warning('请先填写节点标题')
        return
    }
    const targetOrderId = Number(props.orderId)
    saving.value = true
    try {
        const result = await weddingWorkspaceSaveTimeline({
            order_id: targetOrderId,
            nodes: buildPayload()
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitNodes(result.timeline || [])
        ElMessage.success('时间轴已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

const handleShift = async (delta: number) => {
    if (!canWriteTimeline()) {
        warnNotReady()
        return
    }
    if (!nodes.value.length) return
    const targetOrderId = Number(props.orderId)
    shifting.value = true
    try {
        const result = await weddingWorkspaceShiftTimeline({
            order_id: targetOrderId,
            from_node_id: shiftFromNodeId.value,
            delta_minutes: delta
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitNodes(result.timeline || [])
        ElMessage.success(`已顺延 ${result.affected_count} 个节点`)
    } catch {
        // 请求层已提示错误
    } finally {
        shifting.value = false
    }
}

const hasAnyDelay = computed(() =>
    nodes.value.some((n) => n.is_done !== 1 && Number(n.delay_offset_min || 0) !== 0)
)

const filteredNodes = computed(() =>
    nodes.value
        .map((node, index) => ({ node, index }))
        .filter(({ node }) =>
            roleFilter.value ? (node.visible_roles || []).includes(roleFilter.value) : true
        )
        .filter(({ node }) => matchesPartySide(node.party_side, sideFilter.value))
)

const emitPreviewNodes = () => {
    const sorted = [...nodes.value].sort((a, b) => {
        if (a.day_offset !== b.day_offset) return a.day_offset - b.day_offset
        return previewEffectiveTime(a).localeCompare(previewEffectiveTime(b))
    })
    emit(
        'change-nodes',
        sorted.map((node, idx) => ({
            id: node.id,
            workspace_id: 0,
            module_key: node.module_key,
            day_offset: node.day_offset,
            party_side: node.party_side,
            base_time: node.base_time,
            delay_offset_min: node.delay_offset_min,
            effective_time: previewEffectiveTime(node),
            title: node.title,
            location_name: node.location_name,
            address: node.address,
            latitude: toCoordinate(node.latitude),
            longitude: toCoordinate(node.longitude),
            visible_roles: [...node.visible_roles],
            role_tips: { ...node.role_tips },
            contacts: node.contacts,
            is_done: node.is_done,
            done_time: 0,
            sort: (idx + 1) * 10
        }))
    )
}

watch(nodes, () => emitPreviewNodes(), { deep: true })

watch(
    nodes,
    () => {
        if (!suppressDirty.value && loadedOrderId.value > 0) {
            dirty.value = true
        }
    },
    { deep: true }
)

const handleLatPaste = (node: TimelineNodeEditor, raw: string) => {
    const parts = raw
        .split(/[,，\s]+/)
        .map((p) => p.trim())
        .filter(Boolean)
    if (parts.length === 2 && !Number.isNaN(Number(parts[0])) && !Number.isNaN(Number(parts[1]))) {
        node.latitude = parts[0]
        node.longitude = parts[1]
    }
}

const handleResetDelay = async () => {
    if (!canWriteTimeline()) {
        warnNotReady()
        return
    }
    if (!nodes.value.length) return
    const targetOrderId = Number(props.orderId)
    shifting.value = true
    try {
        const result = await weddingWorkspaceResetTimelineDelay({
            order_id: targetOrderId,
            from_node_id: shiftFromNodeId.value
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitNodes(result.timeline || [])
        ElMessage.success(`已归零 ${result.affected_count} 个节点顺延`)
    } catch {
        // 请求层已提示错误
    } finally {
        shifting.value = false
    }
}

const handleToggleDone = async (node: TimelineNodeEditor, done: boolean) => {
    if (!canWriteTimeline()) {
        warnNotReady()
        return
    }
    if (!node.id) return
    const targetOrderId = Number(props.orderId)
    togglingId.value = node.id
    try {
        const result = await weddingWorkspaceToggleTimelineDone({
            order_id: targetOrderId,
            node_id: node.id,
            is_done: done ? 1 : 0
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitNodes(result.timeline || [])
    } catch {
        // 请求层已提示错误
    } finally {
        togglingId.value = 0
    }
}

defineExpose({
    isDirty: () => dirty.value
})
</script>

<style scoped lang="scss">
.timeline {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.timeline__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
}

.timeline__group {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.timeline__tpl {
    width: 200px;
}

.timeline__shift {
    padding: 4px 8px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;
}

.timeline__shift-label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.timeline__from {
    width: 190px;
}

.node {
    padding: 10px;
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
}

.node.is-done {
    background: var(--el-fill-color-lighter);
    opacity: 0.75;
}

.node__head {
    display: flex;
    gap: 8px;
    align-items: center;
    margin-bottom: 8px;
}

.node__time {
    flex: none;
    min-width: 48px;
    font-size: 15px;
    font-weight: 600;
    color: var(--el-color-primary);
    font-variant-numeric: tabular-nums;
}

.node__day {
    flex: none;
    padding: 1px 7px;
    font-size: 11px;
    color: #8a6424;
    background: #faf3e4;
    border-radius: 999px;
}

.node__side {
    flex: none;
    padding: 1px 7px;
    font-size: 11px;
    color: #48644b;
    background: #eef4ee;
    border-radius: 999px;
}

.node__title {
    flex: 1;
}

.node__grid {
    display: grid;
    grid-template-columns: 150px 120px 100px 1fr 1.4fr;
    gap: 8px;
    margin-bottom: 6px;
}

.node__grid--coords {
    grid-template-columns: 140px 140px 1fr;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.field__label {
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.field__control {
    width: 100%;
}

.node__tips {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
    padding-top: 6px;
    margin-top: 2px;
    border-top: 1px dashed var(--el-border-color-lighter);
}

.node__tip {
    display: flex;
    gap: 6px;
    align-items: center;
}

.node__tip-role {
    flex: none;
    min-width: 60px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
}
.timeline__filter {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.timeline__filter-label {
    font-size: 12px;
    color: #667085;
}
</style>
