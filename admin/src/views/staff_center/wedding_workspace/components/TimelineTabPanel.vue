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
                    :disabled="!selectedTplIds.length"
                    @click="handleApplyTemplates"
                >
                    套用时间模块
                </el-button>
                <el-button size="small" @click="addNode">新增节点</el-button>
                <el-button type="primary" size="small" :loading="saving" @click="handleSave">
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
                    @click="handleShift(delta)"
                >
                    {{ delta > 0 ? `+${delta}分` : `${delta}分` }}
                </el-button>
            </div>
        </div>

        <el-empty v-if="!nodes.length" description="暂无时间轴节点" :image-size="72" />

        <div
            v-for="(node, index) in nodes"
            :key="node.id || `new-${index}`"
            class="node"
            :class="{ 'is-done': node.is_done === 1 }"
        >
            <div class="node__head">
                <span class="node__time">{{ previewEffectiveTime(node) }}</span>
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
                    <span class="field__label">基准时间</span>
                    <el-time-select
                        v-model="node.base_time"
                        class="field__control"
                        size="small"
                        start="00:00"
                        step="00:05"
                        end="23:55"
                        :clearable="false"
                    />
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
                    <span class="field__label">纬度</span>
                    <el-input
                        v-model="node.latitude"
                        class="field__control"
                        size="small"
                        placeholder="如 31.230416"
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
import {
    WEDDING_CREW_ROLE_LABEL,
    WEDDING_KIN_ROLE_LABEL
} from '@shared/contracts'
import type {
    WeddingDayPlanTplDto,
    WeddingDayTimelineNodeDto,
    WeddingTimelineRole
} from '@shared/contracts'
import { ElMessage } from 'element-plus'
import { computed, ref, watch } from 'vue'

import {
    weddingWorkspaceApplyDayPlanTemplates,
    weddingWorkspaceSaveTimeline,
    weddingWorkspaceShiftTimeline,
    weddingWorkspaceTimelineLists,
    weddingWorkspaceToggleTimelineDone
} from '@/api/wedding-workspace'

interface TimelineNodeEditor {
    id: number
    module_key: string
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
}>()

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
        return
    }
    const seq = ++requestSeq
    loading.value = true
    try {
        const result = await weddingWorkspaceTimelineLists({ order_id: orderId })
        if (seq === requestSeq) {
            applyNodes(result.timeline || [])
        }
    } catch {
        if (seq === requestSeq) {
            nodes.value = []
            shiftFromNodeId.value = 0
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

const buildPayload = () =>
    nodes.value.map((node, index) => ({
        id: node.id,
        module_key: node.module_key,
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

const handleApplyTemplates = async () => {
    if (!props.orderId || !selectedTplIds.value.length) return
    applying.value = true
    try {
        const result = await weddingWorkspaceApplyDayPlanTemplates({
            order_id: props.orderId,
            tpl_ids: [...selectedTplIds.value]
        })
        applyNodes(result.timeline || [])
        selectedTplIds.value = []
        ElMessage.success('时间模块已套用')
    } catch {
        // 请求层已提示错误
    } finally {
        applying.value = false
    }
}

const handleSave = async () => {
    if (!props.orderId) return
    if (nodes.value.some((node) => !node.title.trim())) {
        ElMessage.warning('请先填写节点标题')
        return
    }
    saving.value = true
    try {
        const result = await weddingWorkspaceSaveTimeline({
            order_id: props.orderId,
            nodes: buildPayload()
        })
        applyNodes(result.timeline || [])
        ElMessage.success('时间轴已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        saving.value = false
    }
}

const handleShift = async (delta: number) => {
    if (!props.orderId || !nodes.value.length) return
    shifting.value = true
    try {
        const result = await weddingWorkspaceShiftTimeline({
            order_id: props.orderId,
            from_node_id: shiftFromNodeId.value,
            delta_minutes: delta
        })
        applyNodes(result.timeline || [])
        ElMessage.success(`已顺延 ${result.affected_count} 个节点`)
    } catch {
        // 请求层已提示错误
    } finally {
        shifting.value = false
    }
}

const handleToggleDone = async (node: TimelineNodeEditor, done: boolean) => {
    if (!props.orderId || !node.id) return
    togglingId.value = node.id
    try {
        const result = await weddingWorkspaceToggleTimelineDone({
            order_id: props.orderId,
            node_id: node.id,
            is_done: done ? 1 : 0
        })
        applyNodes(result.timeline || [])
    } catch {
        // 请求层已提示错误
    } finally {
        togglingId.value = 0
    }
}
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

.node__title {
    flex: 1;
}

.node__grid {
    display: grid;
    grid-template-columns: 120px 1fr 1.4fr;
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
</style>
