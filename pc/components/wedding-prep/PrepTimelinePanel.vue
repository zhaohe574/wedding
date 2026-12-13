<template>
    <section class="timeline-panel">
        <div class="panel-bar">
            <div class="panel-bar__left">
                <div class="side-switch" role="group" aria-label="归属方视角">
                    <button
                        v-for="side in sideOptions"
                        :key="side.value"
                        type="button"
                        class="side-pill"
                        :class="{ 'is-active': sideView === side.value }"
                        @click="sideView = side.value"
                    >
                        {{ side.label }}
                    </button>
                </div>

                <div class="panel-bar__filters">
                    <button
                        type="button"
                        class="chip"
                        :class="{ 'is-active': activeFilter === 'all' }"
                        @click="activeFilter = 'all'"
                    >
                        全部
                    </button>
                    <button
                        v-for="option in moduleOptions"
                        :key="option.value"
                        type="button"
                        class="chip"
                        :class="{ 'is-active': activeFilter === option.value }"
                        @click="activeFilter = option.value"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="panel-bar__right">
                <span v-if="activeDelayMin !== 0" class="delay-pill">
                    <span class="delay-pill__dot" />
                    {{ activeDelayMin > 0 ? `顺延 +${activeDelayMin} 分钟` : `提前 ${Math.abs(activeDelayMin)} 分钟` }}
                </span>
                <button type="button" class="btn btn--gold" @click="addDraft">+ 新增节点</button>
            </div>
        </div>

        <div v-if="onlyMissingAddress" class="missing-bar">
            <span class="missing-bar__dot" />
            <span>仅看缺地点 / 地址</span>
            <span class="missing-bar__count">{{ missingAddressCount }}</span>
            <button type="button" class="missing-bar__clear" aria-label="清除筛选" @click="onlyMissingAddress = false">
                ×
            </button>
        </div>

        <div v-if="!rows.length" class="empty">
            <svg class="empty__icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5" />
                <path d="M12 7.5V12l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
            </svg>
            <p class="empty__title">全天时间轴还未编排</p>
            <button type="button" class="btn btn--gold" @click="addDraft">+ 新增首个节点</button>
        </div>

        <template v-else>
            <div v-if="!visibleRows.length" class="filter-empty">当前筛选下暂无节点</div>

            <div v-else class="rows">
                <div v-for="group in groupedRows" :key="`day-${group.offset}`" class="day-group">
                    <div v-if="showGroupHeaders" class="day-head">
                        <span class="day-head__line" />
                        <span class="day-head__label">{{ formatWeddingDayLabel(serviceDate, group.offset) }}</span>
                        <span class="day-head__line" />
                    </div>

                    <article
                        v-for="row in group.rows"
                        :key="row.key"
                        class="node"
                        :class="{ 'is-done': row.is_done === 1, 'is-draft': row.id === 0 }"
                    >
                        <div v-if="row.is_done === 1" class="node__done">
                            <div class="node__time">
                                <span class="node__clock">{{ row.base_time }}</span>
                                <span v-if="row.delay_offset_min !== 0" class="node__sub">生效 {{ row.effective_time }}</span>
                            </div>
                            <div class="node__tags">
                                <span class="node__module">{{ moduleLabel(row.module_key) }}</span>
                                <span
                                    v-if="row.party_side !== 'both'"
                                    class="side-tag"
                                    :class="`side-tag--${row.party_side}`"
                                >
                                    {{ WEDDING_PARTY_SIDE_LABEL[row.party_side] }}
                                </span>
                            </div>
                            <div class="node__title">{{ row.title }}</div>
                            <div class="node__place">
                                <span>{{ row.location_name || '地点待定' }}</span>
                                <span v-if="row.address" class="node__sub">{{ row.address }}</span>
                            </div>
                            <div class="node__contacts">
                                <span v-for="(contact, idx) in row.contacts" :key="idx" class="node__contact">
                                    {{ contact.name }}<em v-if="contact.mobile"> · {{ contact.mobile }}</em>
                                </span>
                                <span v-if="!row.contacts.length" class="node__muted">无联系人</span>
                            </div>
                            <span class="done-tag">已完成</span>
                        </div>

                        <div v-else class="node__edit">
                            <div class="node__cell node__cell--time">
                                <el-time-select
                                    v-model="row.base_time"
                                    start="00:00"
                                    step="00:05"
                                    end="23:55"
                                    :clearable="false"
                                    size="small"
                                    placeholder="时间"
                                    @change="markDirty(row)"
                                />
                                <span v-if="row.delay_offset_min !== 0" class="effective-chip">
                                    生效 {{ row.effective_time }}
                                </span>
                            </div>

                            <div class="node__cell node__cell--day">
                                <el-select
                                    v-model="row.day_offset"
                                    size="small"
                                    :clearable="false"
                                    @change="onDayChange(row)"
                                >
                                    <el-option
                                        v-for="option in dayOptions(row)"
                                        :key="option.value"
                                        :label="option.label"
                                        :value="option.value"
                                    />
                                </el-select>
                                <el-date-picker
                                    v-model="row.date_value"
                                    type="date"
                                    size="small"
                                    value-format="YYYY-MM-DD"
                                    :clearable="false"
                                    :disabled="!serviceDate"
                                    @change="onDatePick(row)"
                                />
                            </div>

                            <div class="node__cell">
                                <el-select
                                    v-model="row.party_side"
                                    size="small"
                                    :clearable="false"
                                    @change="markDirty(row)"
                                >
                                    <el-option
                                        v-for="option in partySideOptions"
                                        :key="option.value"
                                        :label="option.label"
                                        :value="option.value"
                                    />
                                </el-select>
                            </div>

                            <div class="node__cell">
                                <el-select v-model="row.module_key" size="small" @change="markDirty(row)">
                                    <el-option
                                        v-for="option in moduleOptions"
                                        :key="option.value"
                                        :label="option.label"
                                        :value="option.value"
                                    />
                                </el-select>
                            </div>

                            <div class="node__cell">
                                <el-input
                                    v-model="row.title"
                                    size="small"
                                    maxlength="40"
                                    placeholder="节点标题"
                                    @input="markDirty(row)"
                                />
                            </div>

                            <div class="node__cell">
                                <el-input
                                    v-model="row.location_name"
                                    size="small"
                                    maxlength="40"
                                    placeholder="地点名称"
                                    @input="markDirty(row)"
                                />
                            </div>

                            <div class="node__cell">
                                <el-input
                                    v-model="row.address"
                                    size="small"
                                    maxlength="100"
                                    placeholder="详细地址"
                                    @input="markDirty(row)"
                                />
                            </div>

                            <div class="node__cell node__cell--contacts">
                                <div v-for="(contact, idx) in row.contacts" :key="idx" class="contact">
                                    <el-input
                                        v-model="contact.name"
                                        size="small"
                                        maxlength="20"
                                        placeholder="姓名"
                                        @input="markDirty(row)"
                                    />
                                    <el-input
                                        v-model="contact.mobile"
                                        size="small"
                                        maxlength="20"
                                        placeholder="手机号"
                                        @input="markDirty(row)"
                                    />
                                    <button
                                        type="button"
                                        class="contact__remove"
                                        aria-label="删除联系人"
                                        @click="removeContact(row, idx)"
                                    >
                                        ×
                                    </button>
                                </div>
                                <button
                                    v-if="row.contacts.length < 3"
                                    type="button"
                                    class="link-btn"
                                    @click="addContact(row)"
                                >
                                    + 联系人
                                </button>
                                <span v-else class="node__muted">最多 3 组联系人</span>
                            </div>

                            <div class="node__cell node__cell--actions">
                                <button
                                    type="button"
                                    class="btn btn--save"
                                    :class="{ 'is-dirty': row.dirty || row.id === 0 }"
                                    :disabled="!canSave(row) || isSaving(row)"
                                    @click="saveRow(row)"
                                >
                                    {{ isSaving(row) ? '保存中…' : '保存' }}
                                </button>
                                <el-popconfirm
                                    v-if="row.id > 0"
                                    title="确认删除该节点？"
                                    width="200"
                                    @confirm="deleteRow(row)"
                                >
                                    <template #reference>
                                        <button type="button" class="btn btn--danger">删除</button>
                                    </template>
                                </el-popconfirm>
                                <button v-else type="button" class="btn btn--ghost" @click="removeDraft(row)">
                                    取消
                                </button>
                            </div>
                        </div>

                        <div v-if="row.linked_materials?.length" class="node__materials">
                            <span v-for="material in row.linked_materials" :key="material.id" class="material-pill">
                                <i
                                    class="material-pill__dot"
                                    :class="{ 'is-ready': material.prepare_status === 'ready' }"
                                />
                                <span class="material-pill__name">{{ material.item_name }}</span>
                                <span v-if="material.keeper_name" class="material-pill__keeper">
                                    {{ material.keeper_name }}
                                </span>
                            </span>
                        </div>
                    </article>
                </div>
            </div>
        </template>
    </section>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type {
    WeddingCoupleTimelineNodeDto,
    WeddingLinkedMaterialBrief,
    WeddingPartySide
} from '@shared/contracts'
import {
    WEDDING_DAY_PRESETS,
    WEDDING_PARTY_SIDE_LABEL,
    dateStringToDayOffset,
    dayOffsetToDateString,
    formatWeddingDayLabel,
    formatWeddingDayShort,
    matchesPartySide
} from '@shared/utils/wedding-day'

interface TimelineContact {
    name: string
    mobile: string
}

interface TimelineRow {
    key: string
    id: number
    module_key: string
    day_offset: number
    date_value: string
    party_side: WeddingPartySide
    base_time: string
    effective_time: string
    delay_offset_min: number
    title: string
    location_name: string
    address: string
    contacts: TimelineContact[]
    linked_materials: WeddingLinkedMaterialBrief[]
    is_done: 0 | 1
    dirty: boolean
}

const props = defineProps<{
    nodes: WeddingCoupleTimelineNodeDto[]
    moduleOptions: Array<{ value: string; label: string }>
    activeDelayMin: number
    savingId: number | string | null
    serviceDate: string
    initialFilter?: string
}>()

const emit = defineEmits<{
    (
        e: 'save',
        payload: {
            node_id?: number
            module_key: string
            day_offset: number
            party_side: WeddingPartySide
            base_time: string
            title: string
            location_name: string
            address: string
            contacts: Array<{ name: string; mobile?: string }>
        }
    ): void
    (e: 'delete', nodeId: number): void
}>()

type SideView = 'all' | 'groom' | 'bride'

const sideOptions: Array<{ value: SideView; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: '男方' },
    { value: 'bride', label: '女方' }
]

const partySideOptions: Array<{ value: WeddingPartySide; label: string }> = [
    { value: 'both', label: WEDDING_PARTY_SIDE_LABEL.both },
    { value: 'groom', label: WEDDING_PARTY_SIDE_LABEL.groom },
    { value: 'bride', label: WEDDING_PARTY_SIDE_LABEL.bride }
]

const activeFilter = ref('all')
const sideView = ref<SideView>('all')
const onlyMissingAddress = ref(props.initialFilter === 'missing_address')
const rows = ref<TimelineRow[]>([])
let knownIds = new Set<number>()
let draftSeq = 0

const moduleLabelMap = computed(() => {
    const map = new Map<string, string>()
    props.moduleOptions.forEach((option) => map.set(option.value, option.label))
    return map
})

function isMissingAddress(row: TimelineRow): boolean {
    return !row.location_name.trim() && !row.address.trim()
}

const missingAddressCount = computed(() => rows.value.filter(isMissingAddress).length)

const visibleRows = computed(() =>
    rows.value.filter((row) => {
        if (activeFilter.value !== 'all' && row.module_key !== activeFilter.value && row.id !== 0) {
            return false
        }
        if (!matchesPartySide(row.party_side, sideView.value)) return false
        if (onlyMissingAddress.value && !isMissingAddress(row)) return false
        return true
    })
)

const groupedRows = computed(() => {
    const buckets = new Map<number, TimelineRow[]>()
    visibleRows.value.forEach((row) => {
        const offset = Number(row.day_offset) || 0
        const bucket = buckets.get(offset)
        if (bucket) bucket.push(row)
        else buckets.set(offset, [row])
    })
    return Array.from(buckets.entries())
        .sort(([left], [right]) => left - right)
        .map(([offset, groupRows]) => ({ offset, rows: groupRows }))
})

const showGroupHeaders = computed(() => groupedRows.value.length > 1)

watch(
    () => props.initialFilter,
    (value) => {
        if (value === 'missing_address') onlyMissingAddress.value = true
        else if (!value) onlyMissingAddress.value = false
    }
)

function moduleLabel(key: string): string {
    return moduleLabelMap.value.get(key) || (key === 'custom' ? '其他' : key)
}

function rowFromNode(node: WeddingCoupleTimelineNodeDto): TimelineRow {
    const dayOffset = Number(node.day_offset) || 0
    return {
        key: `node-${node.id}`,
        id: Number(node.id) || 0,
        module_key: String(node.module_key || 'custom'),
        day_offset: dayOffset,
        date_value: dayOffsetToDateString(props.serviceDate, dayOffset),
        party_side: node.party_side || 'both',
        base_time: String(node.base_time || '09:00'),
        effective_time: String(node.effective_time || node.base_time || ''),
        delay_offset_min: Number(node.delay_offset_min) || 0,
        title: String(node.title || ''),
        location_name: String(node.location_name || ''),
        address: String(node.address || ''),
        contacts: (node.contacts || []).map((contact) => ({
            name: String(contact.name || ''),
            mobile: String(contact.mobile || '')
        })),
        linked_materials: Array.isArray(node.linked_materials) ? node.linked_materials : [],
        is_done: node.is_done === 1 ? 1 : 0,
        dirty: false
    }
}

function newDraft(): TimelineRow {
    draftSeq += 1
    return {
        key: `new-${Date.now()}-${draftSeq}`,
        id: 0,
        module_key: 'custom',
        day_offset: 0,
        date_value: dayOffsetToDateString(props.serviceDate, 0),
        party_side: 'both',
        base_time: '09:00',
        effective_time: '09:00',
        delay_offset_min: 0,
        title: '',
        location_name: '',
        address: '',
        contacts: [],
        linked_materials: [],
        is_done: 0,
        dirty: false
    }
}

function syncRows(nodes: WeddingCoupleTimelineNodeDto[]) {
    const previousIds = knownIds
    const byId = new Map<number, WeddingCoupleTimelineNodeDto>()
    nodes.forEach((node) => byId.set(Number(node.id), node))

    const next: TimelineRow[] = []
    const handled = new Set<number>()

    rows.value.forEach((row) => {
        if (row.id > 0) {
            const node = byId.get(row.id)
            if (!node) return
            handled.add(row.id)
            next.push(row.dirty && row.is_done === 0 ? row : rowFromNode(node))
            return
        }

        if (!row.dirty) {
            const match = nodes.find(
                (node) =>
                    !handled.has(Number(node.id)) &&
                    !previousIds.has(Number(node.id)) &&
                    node.title === row.title &&
                    node.base_time === row.base_time &&
                    node.module_key === row.module_key
            )
            if (match) {
                handled.add(Number(match.id))
                next.push(rowFromNode(match))
                return
            }
        }
        next.push(row)
    })

    nodes.forEach((node) => {
        if (!handled.has(Number(node.id))) next.push(rowFromNode(node))
    })

    rows.value = next
    knownIds = new Set(nodes.map((node) => Number(node.id)))
}

watch(() => props.nodes, (nodes) => syncRows(nodes || []), { immediate: true })

function markDirty(row: TimelineRow) {
    row.dirty = true
}

function dayOptions(row: TimelineRow): Array<{ value: number; label: string }> {
    const map = new Map<number, string>()
    WEDDING_DAY_PRESETS.forEach((preset) => map.set(preset.value, preset.label))
    if (!map.has(row.day_offset)) map.set(row.day_offset, formatWeddingDayShort(row.day_offset))
    return Array.from(map, ([value, label]) => ({ value, label })).sort((left, right) => left.value - right.value)
}

function onDayChange(row: TimelineRow) {
    row.date_value = dayOffsetToDateString(props.serviceDate, row.day_offset)
    markDirty(row)
}

function onDatePick(row: TimelineRow) {
    if (!row.date_value) return
    const offset = dateStringToDayOffset(props.serviceDate, row.date_value)
    row.day_offset = Math.max(-30, Math.min(7, offset))
    row.date_value = dayOffsetToDateString(props.serviceDate, row.day_offset)
    markDirty(row)
}

function addDraft() {
    rows.value.unshift(newDraft())
}

function removeDraft(row: TimelineRow) {
    rows.value = rows.value.filter((item) => item.key !== row.key)
}

function addContact(row: TimelineRow) {
    if (row.contacts.length >= 3) return
    row.contacts.push({ name: '', mobile: '' })
    markDirty(row)
}

function removeContact(row: TimelineRow, index: number) {
    row.contacts.splice(index, 1)
    markDirty(row)
}

function canSave(row: TimelineRow): boolean {
    return Boolean(row.title.trim()) && (row.dirty || row.id === 0)
}

function isSaving(row: TimelineRow): boolean {
    return row.id > 0 ? props.savingId === row.id : props.savingId === 'new'
}

function saveRow(row: TimelineRow) {
    if (!canSave(row) || isSaving(row)) return
    const contacts = row.contacts
        .map((contact) => ({ name: contact.name.trim(), mobile: contact.mobile.trim() }))
        .filter((contact) => contact.name || contact.mobile)
        .map((contact) => (contact.mobile ? contact : { name: contact.name }))

    emit('save', {
        node_id: row.id > 0 ? row.id : undefined,
        module_key: row.module_key || 'custom',
        day_offset: row.day_offset,
        party_side: row.party_side,
        base_time: row.base_time,
        title: row.title.trim(),
        location_name: row.location_name.trim(),
        address: row.address.trim(),
        contacts
    })
    row.dirty = false
}

function deleteRow(row: TimelineRow) {
    if (row.id > 0) emit('delete', row.id)
}
</script>

<style scoped>
.timeline-panel {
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

.panel-bar__left {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
    min-width: 0;
}

.side-switch {
    display: inline-flex;
    align-items: center;
    padding: 2px;
    border-radius: 999px;
    border: 1px solid var(--c-line);
    background: var(--c-surface-2);
}

.side-pill {
    height: 26px;
    padding: 0 12px;
    border: none;
    border-radius: 999px;
    background: transparent;
    color: var(--c-ink-3);
    font-size: 11px;
    cursor: pointer;
    transition: background 0.16s ease, color 0.16s ease;
}

.side-pill.is-active {
    background: var(--c-surface);
    color: var(--c-brand-text);
    font-weight: 600;
    box-shadow: 0 1px 4px rgba(80, 62, 34, 0.12);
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

.panel-bar__right {
    display: flex;
    align-items: center;
    gap: 10px;
}

.delay-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 30px;
    padding: 0 12px;
    border-radius: 999px;
    background: #fbf1e0;
    border: 1px solid #ecd9b4;
    color: #8a5a18;
    font-size: 12px;
    font-variant-numeric: tabular-nums;
}

.delay-pill__dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--c-brand);
}

.missing-bar {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    align-self: flex-start;
    height: 30px;
    padding: 0 6px 0 12px;
    border-radius: 999px;
    border: 1px solid var(--c-brand);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    font-size: 12px;
}

.missing-bar__dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--c-brand);
}

.missing-bar__count {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    opacity: 0.8;
}

.missing-bar__clear {
    width: 20px;
    height: 20px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 50%;
    background: transparent;
    color: var(--c-brand-text);
    font-size: 14px;
    line-height: 1;
    cursor: pointer;
}

.missing-bar__clear:hover {
    background: rgba(198, 161, 91, 0.18);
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

.btn--ghost {
    border-color: transparent;
    background: transparent;
    color: var(--c-ink-3);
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

.rows {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.day-group {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.day-head {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 2px;
}

.day-head__line {
    flex: 1;
    height: 1px;
    background: var(--c-line);
}

.day-head__label {
    font-size: 11px;
    color: var(--c-brand-text);
    letter-spacing: 0.06em;
    white-space: nowrap;
}

.node {
    border-radius: 14px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
    padding: 14px 16px;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.node:hover {
    border-color: var(--c-line-strong);
}

.node.is-done {
    background: var(--c-surface-2);
}

.node.is-draft {
    border-style: dashed;
    border-color: var(--c-brand);
    background: #fffbf2;
}

.node__done {
    display: grid;
    grid-template-columns: 128px 116px minmax(150px, 1fr) minmax(190px, 1.15fr) minmax(190px, 1fr) auto;
    align-items: center;
    gap: 12px 16px;
}

.node__edit {
    display: grid;
    grid-template-columns:
        92px 112px 90px 104px minmax(140px, 0.95fr) minmax(130px, 0.85fr)
        minmax(150px, 1fr) minmax(190px, 1.15fr) 104px;
    align-items: start;
    gap: 10px;
}

.node__cell {
    min-width: 0;
}

.node__cell :deep(.el-select),
.node__cell :deep(.el-date-editor) {
    width: 100%;
}

.node__cell--time {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.node__cell--day {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.node__cell--contacts {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.node__cell--actions {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.node__tags {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.node__time {
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.node__clock {
    font-family: var(--font-serif);
    font-size: 18px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    color: var(--c-ink);
    letter-spacing: 0.02em;
}

.node__sub {
    font-size: 11px;
    color: var(--c-ink-3);
    line-height: 1.4;
}

.node__module {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    height: 24px;
    padding: 0 10px;
    border-radius: 999px;
    background: var(--c-brand-bg);
    border: 1px solid #ecd9b4;
    color: var(--c-brand-text);
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
    justify-self: start;
}

.side-tag {
    display: inline-flex;
    align-items: center;
    height: 20px;
    padding: 0 7px;
    border-radius: 5px;
    font-size: 10px;
    white-space: nowrap;
}

.side-tag--groom {
    background: #edf1f5;
    border: 1px solid #d4dde6;
    color: #526677;
}

.side-tag--bride {
    background: #f8edee;
    border: 1px solid #ecd5d7;
    color: #8a5a60;
}

.node__title {
    font-size: 14px;
    font-weight: 600;
    color: var(--c-ink);
    line-height: 1.45;
    word-break: break-all;
}

.node__place {
    display: flex;
    flex-direction: column;
    gap: 2px;
    font-size: 13px;
    color: var(--c-ink-2);
    line-height: 1.5;
    word-break: break-all;
}

.node__contacts {
    display: flex;
    flex-direction: column;
    gap: 2px;
    font-size: 12px;
    color: var(--c-ink-3);
    line-height: 1.5;
}

.node__contact em {
    font-style: normal;
    font-variant-numeric: tabular-nums;
}

.node__muted {
    font-size: 11px;
    color: var(--c-ink-3);
    opacity: 0.72;
}

.node__materials {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: 10px;
    padding-top: 9px;
    border-top: 1px dashed var(--c-line);
}

.material-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 22px;
    padding: 0 9px;
    border-radius: 999px;
    border: 1px solid var(--c-line);
    background: var(--c-surface);
    font-size: 10px;
    color: var(--c-ink-2);
    white-space: nowrap;
}

.material-pill__dot {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: var(--c-line-strong);
}

.material-pill__dot.is-ready {
    background: #6f9b62;
}

.material-pill__keeper {
    color: var(--c-ink-3);
}

.done-tag {
    justify-self: end;
    display: inline-flex;
    align-items: center;
    height: 24px;
    padding: 0 10px;
    border-radius: 999px;
    background: #e9f0e5;
    border: 1px solid #cdddc4;
    color: #4e6b43;
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
}

.effective-chip {
    align-self: flex-start;
    font-size: 11px;
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
    border-radius: 6px;
    padding: 1px 7px;
    font-variant-numeric: tabular-nums;
}

.contact {
    display: grid;
    grid-template-columns: minmax(56px, 0.85fr) minmax(88px, 1.15fr) 18px;
    gap: 5px;
    align-items: center;
}

.contact__remove {
    width: 18px;
    height: 18px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 50%;
    background: transparent;
    color: var(--c-ink-3);
    font-size: 14px;
    line-height: 1;
    cursor: pointer;
    transition: background 0.16s ease, color 0.16s ease;
}

.contact__remove:hover {
    background: #fbeee9;
    color: #a4432f;
}

.link-btn {
    align-self: flex-start;
    padding: 0;
    border: none;
    background: transparent;
    color: var(--c-brand-text);
    font-size: 11px;
    cursor: pointer;
}

.link-btn:hover {
    color: var(--c-ink);
}

@media (max-width: 1280px) {
    .node__edit {
        grid-template-columns: 88px 108px 86px 100px minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.1fr);
    }

    .node__cell--contacts {
        grid-column: span 2;
    }

    .node__cell--actions {
        grid-column: span 1;
        flex-direction: row;
    }

    .node__done {
        grid-template-columns: 116px 108px minmax(0, 1fr) minmax(0, 1.1fr) minmax(0, 1fr);
    }

    .node__contacts,
    .done-tag {
        grid-column: span 2;
    }

    .done-tag {
        justify-self: start;
    }
}

@media (max-width: 900px) {
    .node__done {
        grid-template-columns: 110px minmax(0, 1fr) minmax(0, 1.1fr);
    }

    .node__contacts,
    .done-tag {
        grid-column: span 3;
    }
}

@media (max-width: 720px) {
    .node__edit,
    .node__done {
        grid-template-columns: 1fr;
    }

    .node__cell--contacts,
    .node__cell--actions {
        grid-column: auto;
    }

    .node__contacts,
    .done-tag {
        grid-column: auto;
    }
}
</style>
