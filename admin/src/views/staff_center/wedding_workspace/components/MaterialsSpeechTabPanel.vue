<template>
    <div v-loading="loading" class="ms">
        <section class="ms__section">
            <div class="ms__head">
                <div class="ms__title-wrap">
                    <span class="ms__title">备婚物资与贵重道具</span>
                    <el-tag v-if="summary" size="small" effect="plain" type="success">
                        已准备 {{ summary.ready_count }}/{{ summary.total }}
                    </el-tag>
                    <el-tag v-if="summary?.critical_count" size="small" effect="plain" type="warning">
                        贵重道具 {{ summary.critical_count }}
                    </el-tag>
                    <el-checkbox v-model="onlyCritical" size="small">仅看贵重道具</el-checkbox>
                </div>
                <div class="ms__ops">
                    <el-select
                        v-model="selectedPackId"
                        class="ms__pack"
                        size="small"
                        filterable
                        clearable
                        placeholder="选择物资包母版"
                    >
                        <el-option
                            v-for="pack in materialPacks"
                            :key="pack.id"
                            :label="pack.tpl_name"
                            :value="pack.id"
                        />
                    </el-select>
                    <el-button
                        plain
                        size="small"
                        :loading="importing"
                        :disabled="!selectedPackId || loading || writeDisabled || loadedOrderId !== orderId"
                        @click="handleImportPack"
                    >
                        一键导入
                    </el-button>
                    <el-button size="small" @click="addMaterial">新增物资</el-button>
                    <el-button
                        type="primary"
                        size="small"
                        :loading="savingMaterials"
                        :disabled="loading || writeDisabled || loadedOrderId !== orderId"
                        @click="handleSaveMaterials"
                    >
                        保存物资清单
                    </el-button>
                </div>
            </div>

            <div v-if="!filteredMaterials.length" class="ms__empty">暂无匹配物资，可从物资包导入或手动新增</div>

            <div
                v-for="{ item, index } in filteredMaterials"
                :key="item.id || `new-material-${index}`"
                class="material"
                :class="{ 'is-critical': item.is_critical_prop === 1 }"
            >
                <div class="material__main">
                    <el-select
                        v-model="item.category"
                        class="material__category"
                        size="small"
                        filterable
                        allow-create
                        default-first-option
                        placeholder="分类"
                    >
                        <el-option
                            v-for="option in WEDDING_MATERIAL_CATEGORY_PRESETS"
                            :key="option"
                            :label="option"
                            :value="option"
                        />
                    </el-select>
                    <el-input
                        v-model="item.item_name"
                        class="material__name"
                        size="small"
                        placeholder="物资名称"
                    />
                    <el-input
                        v-model="item.quantity_text"
                        class="material__qty"
                        size="small"
                        placeholder="数量"
                    />
                    <el-select
                        v-model="item.source_party"
                        class="material__source"
                        size="small"
                    >
                        <el-option
                            v-for="option in SOURCE_PARTY_OPTIONS"
                            :key="option.value"
                            :label="option.label"
                            :value="option.value"
                        />
                    </el-select>
                    <span class="material__critical-label">贵重道具</span>
                    <el-switch
                        v-model="item.is_critical_prop"
                        size="small"
                        :active-value="1"
                        :inactive-value="0"
                    />
                    <el-button link type="danger" @click="materials.splice(index, 1)">删除</el-button>
                </div>
                <div class="material__meta">
                    <el-tag
                        size="small"
                        effect="plain"
                        :type="item.prepare_status === 'ready' ? 'success' : 'info'"
                    >
                        {{ item.prepare_status === 'ready' ? '新人已准备' : '新人待准备' }}
                    </el-tag>
                    <span class="material__keeper">{{ keeperText(item) }}</span>
                    <el-tag size="small" effect="plain" :type="handoverTagType(item.handover_status)">
                        {{ handoverText(item.handover_status) }}
                    </el-tag>
                    <el-select v-model="item.owner_side" class="material__owner" size="small">
                        <el-option
                            v-for="(label, value) in WEDDING_OWNER_SIDE_LABEL"
                            :key="value"
                            :label="label"
                            :value="value"
                        />
                    </el-select>
                    <el-select v-model="item.bring_stage" class="material__stage" size="small">
                        <el-option
                            v-for="(label, value) in WEDDING_BRING_STAGE_LABEL"
                            :key="value"
                            :label="label"
                            :value="value"
                        />
                    </el-select>
                    <el-select
                        v-model="item.timeline_node_id"
                        class="material__node"
                        size="small"
                        clearable
                        filterable
                        placeholder="关联时间轴节点"
                        @clear="item.timeline_node_id = 0"
                    >
                        <el-option :value="0" label="不关联节点" />
                        <el-option
                            v-for="node in timelineNodeOptions"
                            :key="node.id"
                            :label="timelineNodeLabel(node)"
                            :value="node.id"
                        />
                    </el-select>
                    <el-input
                        v-model="item.remark"
                        class="material__remark"
                        size="small"
                        placeholder="备注"
                    />
                </div>
            </div>
        </section>

        <section class="ms__section">
            <div class="ms__head">
                <span class="ms__title">新人誓言与父母致辞提报箱</span>
                <el-button
                    size="small"
                    plain
                    :disabled="!speeches.some((s) => Boolean(s.content_text))"
                    @click="copyAllSpeeches"
                >
                    一键复制全部致辞
                </el-button>
            </div>

            <div class="speech-grid">
                <article
                    v-for="slot in speeches"
                    :key="slot.speech_role"
                    class="speech"
                    :class="{ 'is-empty': !slot.submitted }"
                >
                    <div class="speech__head">
                        <span class="speech__role">{{ slot.role_label }}</span>
                        <el-tag
                            size="small"
                            effect="plain"
                            :type="slot.submitted ? 'success' : 'info'"
                        >
                            {{ slot.submitted ? '已提报' : '待提报' }}
                        </el-tag>
                        <el-tag
                            v-if="slot.submitted && slot.updated_by_role"
                            size="small"
                            effect="plain"
                        >
                            {{ updatedByLabel(slot.updated_by_role) }}
                        </el-tag>
                        <span v-if="readingDuration(slot.content_text)" class="speech__dur">
                            {{ readingDuration(slot.content_text) }}
                        </span>
                        <el-button
                            link
                            type="primary"
                            :disabled="!slot.content_text"
                            @click="copySpeech(slot)"
                        >
                            复制正文
                        </el-button>
                    </div>
                    <div v-if="slot.speaker_name" class="speech__speaker">
                        {{ slot.speaker_name }}
                    </div>
                    <div class="speech__content">{{ slot.content_text || '暂未提报' }}</div>
                    <div v-if="slot.image_urls.length" class="speech__images">
                        <el-image
                            v-for="(url, imageIndex) in slot.image_urls"
                            :key="`${slot.speech_role}-${imageIndex}`"
                            class="speech__image"
                            :src="url"
                            :preview-src-list="slot.image_urls"
                            :initial-index="imageIndex"
                            fit="cover"
                            preview-teleported
                        />
                    </div>
                </article>
            </div>
        </section>
    </div>
</template>

<script setup lang="ts">
import type {
    WeddingDayPlanTplDto,
    WeddingDayTimelineNodeDto,
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingMaterialPropDto,
    WeddingMaterialSourceParty,
    WeddingPropHandoverStatus,
    WeddingSpeechRole
} from '@shared/contracts'
import {
    WEDDING_PROP_HANDOVER_LABEL,
    WEDDING_SPEECH_ROLE_LABEL
} from '@shared/contracts'
import {
    formatMaterialCategory,
    formatWeddingDayShort,
    WEDDING_BRING_STAGE_LABEL,
    WEDDING_MATERIAL_CATEGORY_PRESETS,
    WEDDING_OWNER_SIDE_LABEL
} from '@shared/utils/wedding-day'
import { ElMessage } from 'element-plus'
import { computed, nextTick, ref, watch } from 'vue'
import useClipboard from 'vue-clipboard3'

import type { WeddingMaterialSummary, WeddingSpeechSubmissionSlot } from '@/api/wedding-workspace'
import {
    weddingWorkspaceApplyDayPlanTemplates,
    weddingWorkspaceMaterialLists,
    weddingWorkspaceSaveMaterials,
    weddingWorkspaceSpeechLists
} from '@/api/wedding-workspace'

interface MaterialEditor {
    id: number
    category: string
    item_name: string
    quantity_text: string
    source_party: WeddingMaterialSourceParty
    owner_side: WeddingMaterialOwnerSide
    bring_stage: WeddingMaterialBringStage
    timeline_node_id: number
    is_critical_prop: 0 | 1
    prepare_status: 'todo' | 'ready'
    keeper_name: string
    keeper_mobile: string
    handover_status: WeddingPropHandoverStatus
    remark: string
}

interface SpeechSlot {
    speech_role: WeddingSpeechRole
    role_label: string
    speaker_name: string
    content_text: string
    image_urls: string[]
    updated_by_role: string
    submitted: boolean
}

const props = defineProps<{
    orderId: number
    dayPlanTemplates: WeddingDayPlanTplDto[]
    timelineNodes?: WeddingDayTimelineNodeDto[]
    serviceDate?: string
    writeDisabled?: boolean
}>()

const emit = defineEmits<{
    (event: 'change-materials', items: WeddingMaterialPropDto[]): void
    (event: 'change-speeches', slots: SpeechSlot[]): void
}>()

const onlyCritical = ref(false)

const SOURCE_PARTY_OPTIONS: Array<{ value: WeddingMaterialSourceParty; label: string }> = [
    { value: 'couple', label: '新人准备' },
    { value: 'hotel', label: '酒店提供' },
    { value: 'team', label: '团队自带' }
]

const SPEECH_ROLE_ORDER: WeddingSpeechRole[] = [
    'groom_vow',
    'bride_vow',
    'groom_parent',
    'bride_parent',
    'witness'
]

const { toClipboard } = useClipboard()

const loading = ref(false)
const importing = ref(false)
const savingMaterials = ref(false)

const materials = ref<MaterialEditor[]>([])
const summary = ref<WeddingMaterialSummary | null>(null)
const selectedPackId = ref<number | undefined>(undefined)
const speeches = ref<SpeechSlot[]>(buildSpeechSlots([]))

const loadedOrderId = ref(0)
const dirty = ref(false)
const suppressDirty = ref(false)

let requestSeq = 0

const materialPacks = computed(() =>
    props.dayPlanTemplates.filter(
        (tpl) => tpl.tpl_type === 'material_pack' && tpl.status === 1
    )
)

const timelineNodeOptions = computed(() =>
    (props.timelineNodes || []).filter((node) => Number(node.id) > 0)
)

const timelineNodeLabel = (node: WeddingDayTimelineNodeDto) =>
    `${formatWeddingDayShort(node.day_offset)} ${node.effective_time || node.base_time} ${node.title}`

function buildSpeechSlots(list: WeddingSpeechSubmissionSlot[]): SpeechSlot[] {
    return SPEECH_ROLE_ORDER.map((role) => {
        const matched = list.find((item) => item.speech_role === role)
        return {
            speech_role: role,
            role_label: WEDDING_SPEECH_ROLE_LABEL[role],
            speaker_name: matched?.speaker_name || '',
            content_text: matched?.content_text || '',
            image_urls: [...(matched?.image_urls || [])],
            updated_by_role: matched?.updated_by_role || '',
            submitted: Boolean(matched?.submitted)
        }
    })
}

const toMaterialEditors = (list: WeddingMaterialPropDto[]): MaterialEditor[] =>
    list.map((item) => ({
        id: item.id,
        category: formatMaterialCategory(item.category, '仪式道具'),
        item_name: item.item_name || '',
        quantity_text: item.quantity_text || '',
        source_party: item.source_party || 'couple',
        owner_side: item.owner_side || 'both',
        bring_stage: item.bring_stage || 'wedding_day',
        timeline_node_id: Number(item.timeline_node_id) || 0,
        is_critical_prop: item.is_critical_prop === 1 ? 1 : 0,
        prepare_status: item.prepare_status === 'ready' ? 'ready' : 'todo',
        keeper_name: item.keeper_name || '',
        keeper_mobile: item.keeper_mobile || '',
        handover_status: item.handover_status || 'with_keeper',
        remark: item.remark || ''
    }))

const loadAll = async () => {
    const orderId = Number(props.orderId) || 0
    if (!orderId) {
        materials.value = []
        summary.value = null
        speeches.value = buildSpeechSlots([])
        loadedOrderId.value = 0
        dirty.value = false
        return
    }
    const seq = ++requestSeq
    loadedOrderId.value = 0
    loading.value = true
    try {
        const [materialResult, speechResult] = await Promise.all([
            weddingWorkspaceMaterialLists({ order_id: orderId }),
            weddingWorkspaceSpeechLists({ order_id: orderId })
        ])
        if (seq !== requestSeq) return
        suppressDirty.value = true
        materials.value = toMaterialEditors(materialResult.lists || [])
        summary.value = materialResult.summary || null
        speeches.value = buildSpeechSlots(speechResult.submissions || [])
        loadedOrderId.value = orderId
        void nextTick(() => {
            dirty.value = false
            suppressDirty.value = false
        })
    } catch {
        if (seq === requestSeq) {
            loadedOrderId.value = 0
            materials.value = []
            summary.value = null
            speeches.value = buildSpeechSlots([])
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
        selectedPackId.value = undefined
        void loadAll()
    },
    { immediate: true }
)

const keeperText = (item: MaterialEditor) => {
    const name = item.keeper_name.trim()
    const mobile = item.keeper_mobile.trim()
    if (!name && !mobile) return '未绑定保管人'
    return [name || '保管人', mobile].filter(Boolean).join(' · ')
}

const handoverText = (status: WeddingPropHandoverStatus) =>
    WEDDING_PROP_HANDOVER_LABEL[status] || '保管人持有'

const handoverTagType = (status: WeddingPropHandoverStatus) => {
    if (status === 'director_received') return 'success'
    if (status === 'returned') return 'warning'
    return 'info'
}

const updatedByLabel = (role: string) => (role === 'staff' ? '服务人员录入' : '新人提报')

const addMaterial = () => {
    materials.value.push({
        id: 0,
        category: '仪式道具',
        item_name: '',
        quantity_text: '1份',
        source_party: 'couple',
        owner_side: 'both',
        bring_stage: 'wedding_day',
        timeline_node_id: 0,
        is_critical_prop: 0,
        prepare_status: 'todo',
        keeper_name: '',
        keeper_mobile: '',
        handover_status: 'with_keeper',
        remark: ''
    })
}

const canWriteMaterials = () =>
    !loading.value &&
    !props.writeDisabled &&
    loadedOrderId.value > 0 &&
    loadedOrderId.value === Number(props.orderId)

const warnNotReady = () => {
    ElMessage.warning('物资清单未就绪或正在切换订单，请稍后重试')
}

const commitMaterials = (
    list: WeddingMaterialPropDto[],
    nextSummary: WeddingMaterialSummary | null
) => {
    suppressDirty.value = true
    materials.value = toMaterialEditors(list)
    summary.value = nextSummary
    dirty.value = false
    void nextTick(() => {
        suppressDirty.value = false
    })
}

const handleImportPack = async () => {
    if (!canWriteMaterials()) {
        warnNotReady()
        return
    }
    if (!selectedPackId.value) return
    const targetOrderId = Number(props.orderId)
    importing.value = true
    try {
        const result = await weddingWorkspaceApplyDayPlanTemplates({
            order_id: targetOrderId,
            tpl_ids: [selectedPackId.value]
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitMaterials(result.materials?.lists || [], result.materials?.summary || null)
        selectedPackId.value = undefined
        ElMessage.success('物资包已导入')
    } catch {
        // 请求层已提示错误
    } finally {
        importing.value = false
    }
}

const handleSaveMaterials = async () => {
    if (!canWriteMaterials()) {
        warnNotReady()
        return
    }
    if (materials.value.some((item) => !item.item_name.trim())) {
        ElMessage.warning('请先填写物资名称')
        return
    }
    const targetOrderId = Number(props.orderId)
    savingMaterials.value = true
    try {
        const result = await weddingWorkspaceSaveMaterials({
            order_id: targetOrderId,
            items: materials.value.map((item, index) => ({
                id: item.id,
                category: item.category,
                item_name: item.item_name,
                quantity_text: item.quantity_text,
                source_party: item.source_party,
                owner_side: item.owner_side,
                bring_stage: item.bring_stage,
                timeline_node_id: item.timeline_node_id,
                is_critical_prop: item.is_critical_prop,
                prepare_status: item.prepare_status,
                keeper_name: item.keeper_name,
                keeper_mobile: item.keeper_mobile,
                remark: item.remark,
                sort: (index + 1) * 10
            }))
        })
        if (loadedOrderId.value !== targetOrderId) return
        commitMaterials(result.lists || [], result.summary || null)
        ElMessage.success('物资清单已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        savingMaterials.value = false
    }
}

const filteredMaterials = computed(() =>
    materials.value
        .map((item, index) => ({ item, index }))
        .filter(({ item }) => (!onlyCritical.value ? true : Number(item.is_critical_prop) === 1))
)

const emitSnapshots = () => {
    emit(
        'change-materials',
        materials.value.map((m, idx) => ({
            id: m.id,
            workspace_id: 0,
            category: m.category,
            item_name: m.item_name,
            quantity_text: m.quantity_text,
            source_party: m.source_party,
            owner_side: m.owner_side,
            bring_stage: m.bring_stage,
            timeline_node_id: m.timeline_node_id,
            is_critical_prop: m.is_critical_prop,
            prepare_status: m.prepare_status,
            keeper_name: m.keeper_name,
            keeper_mobile: m.keeper_mobile,
            handover_status: m.handover_status,
            received_by_staff_id: 0,
            received_at: 0,
            returned_to_name: '',
            returned_at: 0,
            remark: m.remark,
            sort: (idx + 1) * 10
        }))
    )
    emit('change-speeches', speeches.value.map((s) => ({ ...s })))
}

watch([materials, speeches], () => emitSnapshots(), { deep: true })

watch(
    materials,
    () => {
        if (!suppressDirty.value && loadedOrderId.value > 0) {
            dirty.value = true
        }
    },
    { deep: true }
)

const readingDuration = (text: string) => {
    const len = String(text || '').replace(/\s+/g, '').length
    if (len < 15) return ''
    const totalSec = Math.max(10, Math.round((len / 180) * 60))
    const m = Math.floor(totalSec / 60)
    const s = totalSec % 60
    return m > 0 ? `约 ${m}分${s}秒` : `约 ${s}秒`
}

const copyAllSpeeches = async () => {
    const blocks = speeches.value
        .filter((s) => s.content_text.trim())
        .map(
            (s) =>
                `【${s.role_label}${s.speaker_name ? ` · ${s.speaker_name}` : ''}】\n${s.content_text.trim()}`
        )
    if (!blocks.length) return
    try {
        await toClipboard(blocks.join('\n\n'))
        ElMessage.success(`已复制 ${blocks.length} 份致辞`)
    } catch {
        ElMessage.warning('复制失败，请手动选择')
    }
}

const copySpeech = async (slot: SpeechSlot) => {
    if (!slot.content_text) return
    try {
        await toClipboard(slot.content_text)
        ElMessage.success('致辞正文已复制')
    } catch {
        ElMessage.warning('复制失败，请手动选择')
    }
}

defineExpose({
    isDirty: () => dirty.value
})
</script>

<style scoped lang="scss">
.ms {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.ms__head {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
}

.ms__title-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
}

.ms__title {
    font-size: 13px;
    font-weight: 600;
}

.ms__ops {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.ms__pack {
    width: 190px;
}

.ms__empty {
    padding: 10px;
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    text-align: center;
    background: var(--el-fill-color-lighter);
    border: 1px dashed var(--el-border-color);
    border-radius: 6px;
}

.material {
    padding: 8px;
    margin-bottom: 8px;
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
}

.material.is-critical {
    border-color: #e8cf9b;
    background: #fdf9ef;
}

.material__main {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
    margin-bottom: 6px;
}

.material__category {
    width: 90px;
}

.material__name {
    flex: 1;
    min-width: 140px;
}

.material__qty {
    width: 80px;
}

.material__source {
    width: 110px;
}

.material__owner {
    width: 96px;
}

.material__stage {
    width: 118px;
}

.material__node {
    width: 200px;
}

.material__critical-label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.material__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.material__keeper {
    font-size: 12px;
    color: var(--el-text-color-regular);
}

.material__remark {
    flex: 1;
    min-width: 140px;
}

.speech-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.speech {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 10px;
    background: var(--el-bg-color);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
}

.speech.is-empty {
    background: var(--el-fill-color-lighter);
}

.speech__head {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
}

.speech__role {
    margin-right: auto;
    font-size: 13px;
    font-weight: 600;
}

.speech__speaker {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.speech__content {
    max-height: 150px;
    overflow-y: auto;
    font-size: 12px;
    line-height: 1.7;
    color: var(--el-text-color-regular);
    white-space: pre-wrap;
}

.speech.is-empty .speech__content {
    color: var(--el-text-color-placeholder);
}

.speech__images {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.speech__image {
    width: 64px;
    height: 64px;
    border-radius: 6px;
}

@media (max-width: 1280px) {
    .speech-grid {
        grid-template-columns: 1fr;
    }
}
.speech__dur {
    font-size: 11px;
    color: #8a6424;
    background: #faf6ee;
    padding: 1px 7px;
    border-radius: 999px;
}
</style>
