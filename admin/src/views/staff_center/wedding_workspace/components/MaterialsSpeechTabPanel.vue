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
                        :disabled="!selectedPackId"
                        @click="handleImportPack"
                    >
                        一键导入
                    </el-button>
                    <el-button size="small" @click="addMaterial">新增物资</el-button>
                    <el-button
                        type="primary"
                        size="small"
                        :loading="savingMaterials"
                        @click="handleSaveMaterials"
                    >
                        保存物资清单
                    </el-button>
                </div>
            </div>

            <div v-if="!materials.length" class="ms__empty">暂无物资，可从物资包导入或手动新增</div>

            <div
                v-for="(item, index) in materials"
                :key="item.id || `new-material-${index}`"
                class="material"
                :class="{ 'is-critical': item.is_critical_prop === 1 }"
            >
                <div class="material__main">
                    <el-input
                        v-model="item.category"
                        class="material__category"
                        size="small"
                        placeholder="分类"
                    />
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
import {
    WEDDING_PROP_HANDOVER_LABEL,
    WEDDING_SPEECH_ROLE_LABEL
} from '@shared/contracts'
import type {
    WeddingDayPlanTplDto,
    WeddingMaterialPropDto,
    WeddingMaterialSourceParty,
    WeddingPropHandoverStatus,
    WeddingSpeechRole
} from '@shared/contracts'
import { ElMessage } from 'element-plus'
import { computed, ref, watch } from 'vue'
import useClipboard from 'vue-clipboard3'

import {
    weddingWorkspaceApplyDayPlanTemplates,
    weddingWorkspaceMaterialLists,
    weddingWorkspaceSaveMaterials,
    weddingWorkspaceSpeechLists
} from '@/api/wedding-workspace'
import type { WeddingMaterialSummary, WeddingSpeechSubmissionSlot } from '@/api/wedding-workspace'

interface MaterialEditor {
    id: number
    category: string
    item_name: string
    quantity_text: string
    source_party: WeddingMaterialSourceParty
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
}>()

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

let requestSeq = 0

const materialPacks = computed(() =>
    props.dayPlanTemplates.filter(
        (tpl) => tpl.tpl_type === 'material_pack' && tpl.status === 1
    )
)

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
        category: item.category || 'ceremony',
        item_name: item.item_name || '',
        quantity_text: item.quantity_text || '',
        source_party: item.source_party || 'couple',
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
        return
    }
    const seq = ++requestSeq
    loading.value = true
    try {
        const [materialResult, speechResult] = await Promise.all([
            weddingWorkspaceMaterialLists({ order_id: orderId }),
            weddingWorkspaceSpeechLists({ order_id: orderId })
        ])
        if (seq !== requestSeq) return
        materials.value = toMaterialEditors(materialResult.lists || [])
        summary.value = materialResult.summary || null
        speeches.value = buildSpeechSlots(speechResult.submissions || [])
    } catch {
        if (seq === requestSeq) {
            materials.value = []
            summary.value = null
            speeches.value = buildSpeechSlots([])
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
        category: 'ceremony',
        item_name: '',
        quantity_text: '1份',
        source_party: 'couple',
        is_critical_prop: 0,
        prepare_status: 'todo',
        keeper_name: '',
        keeper_mobile: '',
        handover_status: 'with_keeper',
        remark: ''
    })
}

const handleImportPack = async () => {
    if (!props.orderId || !selectedPackId.value) return
    importing.value = true
    try {
        const result = await weddingWorkspaceApplyDayPlanTemplates({
            order_id: props.orderId,
            tpl_ids: [selectedPackId.value]
        })
        materials.value = toMaterialEditors(result.materials?.lists || [])
        summary.value = result.materials?.summary || null
        selectedPackId.value = undefined
        ElMessage.success('物资包已导入')
    } catch {
        // 请求层已提示错误
    } finally {
        importing.value = false
    }
}

const handleSaveMaterials = async () => {
    if (!props.orderId) return
    if (materials.value.some((item) => !item.item_name.trim())) {
        ElMessage.warning('请先填写物资名称')
        return
    }
    savingMaterials.value = true
    try {
        const result = await weddingWorkspaceSaveMaterials({
            order_id: props.orderId,
            items: materials.value.map((item, index) => ({
                id: item.id,
                category: item.category,
                item_name: item.item_name,
                quantity_text: item.quantity_text,
                source_party: item.source_party,
                is_critical_prop: item.is_critical_prop,
                prepare_status: item.prepare_status,
                keeper_name: item.keeper_name,
                keeper_mobile: item.keeper_mobile,
                remark: item.remark,
                sort: (index + 1) * 10
            }))
        })
        materials.value = toMaterialEditors(result.lists || [])
        summary.value = result.summary || null
        ElMessage.success('物资清单已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        savingMaterials.value = false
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
</style>
