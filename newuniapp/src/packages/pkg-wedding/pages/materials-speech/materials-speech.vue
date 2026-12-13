<template>
    <page-shell title="物资与致辞" bg="page" :show-back="true">
        <view class="page">
            <view v-if="loading" class="state">
                <view class="sk sk--hero" />
                <view class="sk sk--card" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="errorText && !loaded" class="state state--center">
                <text class="state__title">暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn press-spring" @tap="load">
                    <text class="state__btn-t">重新加载</text>
                </view>
            </view>

            <template v-else>
                <view class="topbar">
                    <pc-prep-guide-sheet
                        class="topbar__guide"
                        :pc-url="pcPrepUrl"
                        :pc-path="pcPrepPath"
                        :tab="activeTab"
                    />
                    <button
                        class="page-share press-spring"
                        open-type="share"
                        data-share-mode="page"
                    >
                        <tn-icon name="share" :size="20" />
                        <text class="page-share__t">转发</text>
                    </button>
                </view>

                <!-- 两段胶囊切换 -->
                <view class="seg">
                    <view
                        class="seg__item"
                        :class="{ 'is-on': activeTab === 'materials' }"
                        @tap="activeTab = 'materials'"
                    >
                        <text class="seg__t">备婚物资</text>
                        <text class="seg__n t-num">{{ readyCount }}/{{ totalCount }}</text>
                    </view>
                    <view
                        class="seg__item"
                        :class="{ 'is-on': activeTab === 'speech' }"
                        @tap="activeTab = 'speech'"
                    >
                        <text class="seg__t">致辞誓言</text>
                        <text class="seg__n t-num">{{ submittedCount }}/{{ speeches.length || 5 }}</text>
                    </view>
                </view>

                <!-- ============ Tab 1 备婚物资 ============ -->
                <template v-if="activeTab === 'materials'">
                    <view class="overview">
                        <view class="overview__top">
                            <view class="overview__num">
                                <rolling-number :value="readyPercent" suffix="%" />
                            </view>
                            <view class="overview__right">
                                <text class="overview__stat t-num">已备齐 {{ readyCount }}/{{ totalCount }}</text>
                                <text v-if="criticalCount > 0" class="overview__crit t-num">
                                    贵重道具绑人 {{ criticalBoundCount }}/{{ criticalCount }}
                                </text>
                            </view>
                        </view>
                        <view class="bar">
                            <view class="bar__fill" :style="{ width: readyPercent + '%' }" />
                        </view>
                    </view>

                    <view class="pills-row">
                        <scroll-view class="pills" scroll-x :show-scrollbar="false">
                            <view class="pills__row">
                                <view
                                    v-for="tab in materialFilters"
                                    :key="tab.key"
                                    class="pill"
                                    :class="{ 'is-on': filterKey === tab.key }"
                                    @tap="filterKey = tab.key"
                                >
                                    <text class="pill__t">{{ tab.label }}</text>
                                </view>
                            </view>
                        </scroll-view>
                        <view class="supply-btn press-spring" @tap="openCreateMaterial">
                            <tn-icon name="add" :size="18" />
                            <text class="supply-btn__t">补充物资</text>
                        </view>
                    </view>

                    <view v-if="!groupedMaterials.length" class="empty">
                        <text class="empty__title">当前筛选无物资</text>
                    </view>

                    <view v-for="group in groupedMaterials" :key="group.category" class="group">
                        <view class="group__head" @tap="toggleGroup(group.category)">
                            <text class="group__title">{{ group.category }}</text>
                            <view class="group__meta">
                                <text class="group__stat t-num">{{ group.readyCount }}/{{ group.items.length }}</text>
                                <tn-icon :name="collapsedGroups[group.category] ? 'down' : 'up'" :size="20" />
                            </view>
                        </view>

                        <view v-if="!collapsedGroups[group.category]" class="group__list">
                            <view
                                v-for="item in group.items"
                                :key="item.id"
                                class="mat"
                                :class="{
                                    'is-critical': item.is_critical_prop === 1,
                                    'is-ready': item.prepare_status === 'ready'
                                }"
                            >
                                <view class="mat__main" @tap="togglePrepare(item)">
                                    <view class="check" :class="{ 'is-on': item.prepare_status === 'ready' }">
                                        <tn-icon v-if="item.prepare_status === 'ready'" name="check" :size="20" />
                                    </view>
                                    <view class="mat__body">
                                        <view class="mat__row">
                                            <text class="mat__name">{{ item.item_name }}</text>
                                            <text v-if="item.is_critical_prop === 1" class="mat__tag">贵重</text>
                                            <text
                                                v-if="item.owner_side !== 'both'"
                                                class="mat__side"
                                                :class="`mat__side--${item.owner_side}`"
                                                >{{ WEDDING_OWNER_SIDE_LABEL[item.owner_side] }}</text
                                            >
                                            <text
                                                v-if="item.bring_stage === 'pre_hotel'"
                                                class="mat__stage"
                                                >{{ WEDDING_BRING_STAGE_LABEL.pre_hotel }}</text
                                            >
                                        </view>
                                        <view class="mat__sub">
                                            <text class="mat__qty">{{ item.quantity_text || '1 份' }}</text>
                                            <text v-if="item.keeper_name" class="mat__keeper">
                                                · {{ item.keeper_name
                                                }}{{ item.keeper_mobile ? ` ${item.keeper_mobile}` : '' }}
                                            </text>
                                            <text
                                                v-else-if="item.is_critical_prop === 1"
                                                class="mat__missing"
                                                >· 待绑保管人</text
                                            >
                                            <text
                                                v-if="timelineNodeLabel(item.timeline_node_id)"
                                                class="mat__node"
                                                >· {{ timelineNodeLabel(item.timeline_node_id) }}</text
                                            >
                                        </view>
                                    </view>
                                </view>
                                <view class="mat__bind press-spring" @tap.stop="openKeeper(item)">
                                    <text class="mat__bind-t">{{ item.keeper_name ? '更换' : '绑人' }}</text>
                                </view>
                                <view
                                    v-if="canEditMaterial(item)"
                                    class="mat__edit press-spring"
                                    @tap.stop="openEditMaterial(item)"
                                >
                                    <tn-icon name="edit" :size="20" />
                                </view>
                            </view>
                        </view>
                    </view>
                </template>

                <!-- ============ Tab 2 致辞誓言 ============ -->
                <template v-else>
                    <scroll-view class="roles" scroll-x :show-scrollbar="false">
                        <view class="roles__row">
                            <view
                                v-for="slot in speeches"
                                :key="slot.speech_role"
                                class="role"
                                :class="{ 'is-on': activeRole === slot.speech_role }"
                                @tap="requestSelectRole(slot)"
                            >
                                <text class="role__t">{{ slot.role_label }}</text>
                                <view v-if="slot.submitted" class="role__dot" />
                            </view>
                        </view>
                    </scroll-view>

                    <view class="editor">
                        <view class="editor__head">
                            <view class="editor__titles">
                                <text class="editor__title">{{ activeRoleLabel }}</text>
                                <text v-if="readingTimeText" class="editor__read t-num">{{
                                    readingTimeText
                                }}</text>
                            </view>
                            <view class="editor__ops">
                                <view class="editor__sample press-spring" @tap="sampleOpen = true">
                                    <text class="editor__sample-t">参考范本</text>
                                </view>
                                <button
                                    class="editor__share press-spring"
                                    open-type="share"
                                    data-share-mode="invite"
                                >
                                    转本人填
                                </button>
                            </view>
                        </view>

                        <view class="field">
                            <text class="field__label">发言人</text>
                            <input
                                v-model="form.speaker_name"
                                class="field__input"
                                placeholder="填写发言人姓名"
                                placeholder-class="ph"
                                maxlength="20"
                            />
                        </view>

                        <view class="field">
                            <view class="field__head">
                                <text class="field__label">致辞正文</text>
                                <text class="field__count t-num">{{ form.content_text.length }}/2000</text>
                            </view>
                            <textarea
                                v-model="form.content_text"
                                class="field__textarea"
                                placeholder="写下想说的话，或点右上角参考范本"
                                placeholder-class="ph"
                                :maxlength="2000"
                                auto-height
                            />
                        </view>

                        <view class="field">
                            <text class="field__label">手写稿照片 ({{ form.image_urls.length }}/6)</text>
                            <view class="photos">
                                <view
                                    v-for="(url, idx) in form.image_urls"
                                    :key="url + idx"
                                    class="photo"
                                >
                                    <image
                                        class="photo__img"
                                        :src="imgUrl(url)"
                                        mode="aspectFill"
                                        @tap="previewPhoto(idx)"
                                    />
                                    <view class="photo__del" @tap.stop="removePhoto(idx)">
                                        <tn-icon name="close" :size="16" />
                                    </view>
                                </view>
                                <view
                                    v-if="form.image_urls.length < 6"
                                    class="photo photo--add press-spring"
                                    @tap="addPhotos"
                                >
                                    <tn-icon :name="uploading ? 'clock' : 'camera'" :size="30" />
                                    <text class="photo__add-t">{{ uploading ? '上传中' : '拍照上传' }}</text>
                                </view>
                            </view>
                        </view>

                        <view
                            class="save press-spring"
                            :class="{ 'is-busy': savingSpeech }"
                            @tap="submitSpeech"
                        >
                            <text class="save__t">{{ savingSpeech ? '保存中…' : '保存提报' }}</text>
                        </view>
                    </view>
                </template>
            </template>

            <view class="foot-space" />
        </view>

        <!-- 绑定保管人抽屉（支持一键复用本场已登记保管人） -->
        <snap-sheet
            v-model="keeperOpen"
            :title="editingItem ? `保管人 · ${editingItem.item_name}` : '绑定保管人'"
            initial-snap="half"
            :enable-full="false"
        >
            <view class="sheet-box">
                <view v-if="savedKeepers.length" class="reuse">
                    <text class="reuse__label">快捷复用</text>
                    <view class="reuse__chips">
                        <view
                            v-for="kp in savedKeepers"
                            :key="`${kp.name}-${kp.mobile}`"
                            class="reuse__chip press-spring"
                            @tap="applySavedKeeper(kp)"
                        >
                            <text class="reuse__t">{{ kp.name }}</text>
                        </view>
                    </view>
                </view>

                <input
                    v-model="keeperForm.keeper_name"
                    class="sheet-input"
                    maxlength="20"
                    placeholder="保管人姓名（如 伴娘小李）"
                    placeholder-class="ph"
                />
                <input
                    v-model="keeperForm.keeper_mobile"
                    class="sheet-input t-num"
                    type="number"
                    maxlength="11"
                    placeholder="手机号（方便现场督导直拨）"
                    placeholder-class="ph"
                />
                <input
                    v-model="keeperForm.remark"
                    class="sheet-input"
                    maxlength="60"
                    placeholder="交接备注（选填）"
                    placeholder-class="ph"
                />
                <view
                    class="save press-spring"
                    :class="{ 'is-busy': keeperSaving }"
                    @tap="saveKeeper"
                >
                    <text class="save__t">{{ keeperSaving ? '保存中' : '保存保管人' }}</text>
                </view>
            </view>
        </snap-sheet>

        <!-- 补充 / 编辑新人自备物资 -->
        <snap-sheet
            v-model="materialOpen"
            :title="materialEditingId ? '编辑物资' : '补充物资'"
            initial-snap="half"
        >
            <view class="sheet-box">
                <scroll-view class="pills" scroll-x :show-scrollbar="false">
                    <view class="pills__row">
                        <view
                            v-for="cat in MATERIAL_CATEGORIES"
                            :key="cat"
                            class="pill"
                            :class="{ 'is-on': materialForm.category === cat }"
                            @tap="materialForm.category = cat"
                        >
                            <text class="pill__t">{{ cat }}</text>
                        </view>
                    </view>
                </scroll-view>

                <input
                    v-model="materialForm.category"
                    class="sheet-input"
                    maxlength="12"
                    placeholder="分类"
                    placeholder-class="ph"
                />
                <input
                    v-model="materialForm.item_name"
                    class="sheet-input"
                    maxlength="30"
                    placeholder="物资名称"
                    placeholder-class="ph"
                />
                <input
                    v-model="materialForm.quantity_text"
                    class="sheet-input"
                    maxlength="20"
                    placeholder="数量，如 1份 / 2箱"
                    placeholder-class="ph"
                />

                <view class="switch-row">
                    <text class="switch-row__t">贵重道具</text>
                    <elastic-switch v-model="materialForm.is_critical_prop" aria-label="贵重道具" />
                </view>

                <view class="field">
                    <text class="field__label">筹备方</text>
                    <view class="pill-row">
                        <view
                            v-for="opt in OWNER_SIDE_OPTIONS"
                            :key="opt.value"
                            class="pill"
                            :class="{ 'is-on': materialForm.owner_side === opt.value }"
                            @tap="materialForm.owner_side = opt.value"
                        >
                            <text class="pill__t">{{ opt.label }}</text>
                        </view>
                    </view>
                </view>

                <view class="field">
                    <text class="field__label">携带时机</text>
                    <view class="pill-row">
                        <view
                            v-for="opt in BRING_STAGE_OPTIONS"
                            :key="opt.value"
                            class="pill"
                            :class="{ 'is-on': materialForm.bring_stage === opt.value }"
                            @tap="materialForm.bring_stage = opt.value"
                        >
                            <text class="pill__t">{{ opt.label }}</text>
                        </view>
                    </view>
                </view>

                <picker
                    mode="selector"
                    :range="nodePickerRange"
                    :value="nodePickerIndex"
                    @change="onNodePick"
                >
                    <view class="picker">
                        <text class="field__label">关联节点</text>
                        <text class="picker__value ellipsis">{{ nodePickerRange[nodePickerIndex] }}</text>
                    </view>
                </picker>

                <view v-if="savedKeepers.length" class="reuse">
                    <text class="reuse__label">快捷复用</text>
                    <view class="reuse__chips">
                        <view
                            v-for="kp in savedKeepers"
                            :key="`${kp.name}-${kp.mobile}-material`"
                            class="reuse__chip press-spring"
                            @tap="applyMaterialKeeper(kp)"
                        >
                            <text class="reuse__t">{{ kp.name }}</text>
                        </view>
                    </view>
                </view>

                <input
                    v-model="materialForm.keeper_name"
                    class="sheet-input"
                    maxlength="20"
                    placeholder="保管人姓名（选填）"
                    placeholder-class="ph"
                />
                <input
                    v-model="materialForm.keeper_mobile"
                    class="sheet-input t-num"
                    type="number"
                    maxlength="11"
                    placeholder="保管人手机号（选填）"
                    placeholder-class="ph"
                />
                <input
                    v-model="materialForm.remark"
                    class="sheet-input"
                    maxlength="60"
                    placeholder="备注（选填）"
                    placeholder-class="ph"
                />

                <view class="sheet-ops">
                    <view
                        v-if="materialEditingId"
                        class="del-btn press-spring"
                        @tap="confirmDeleteMaterial"
                    >
                        <text class="del-btn__t">删除</text>
                    </view>
                    <view
                        class="save press-spring"
                        :class="{ 'is-busy': materialSaving }"
                        @tap="saveMaterial"
                    >
                        <text class="save__t">{{ materialSaving ? '保存中' : '保存物资' }}</text>
                    </view>
                </view>
            </view>
        </snap-sheet>

        <!-- 致辞范本抽屉（优先排当前角色） -->
        <snap-sheet
            v-model="sampleOpen"
            title="选用致辞范本"
            initial-snap="half"
        >
            <view class="sheet-box">
                <view v-if="!sortedSamples.length" class="empty">
                    <text class="empty__title">暂无致辞范本</text>
                </view>
                <view
                    v-for="sample in sortedSamples"
                    :key="sample.id"
                    class="sample-card press-spring"
                    @tap="applySample(sample)"
                >
                    <view class="sample-card__head">
                        <text class="sample-card__title">{{ sample.tpl_name }}</text>
                        <text v-if="sampleRoleLabel(sample)" class="sample-card__role">{{
                            sampleRoleLabel(sample)
                        }}</text>
                    </view>
                    <text class="sample-card__preview">{{ samplePreview(sample) }}</text>
                </view>
            </view>
        </snap-sheet>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import { WEDDING_SPEECH_ROLE_LABEL } from '@shared/contracts'
import type {
    WeddingCoupleTimelineNodeDto,
    WeddingDayPlanTplDto,
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingMaterialPrepareStatus,
    WeddingMaterialPropDto,
    WeddingSpeechRole
} from '@shared/contracts'
import {
    WEDDING_BRING_STAGE_LABEL,
    WEDDING_MATERIAL_CATEGORY_PRESETS,
    WEDDING_OWNER_SIDE_LABEL,
    formatMaterialCategory,
    formatWeddingDayShort,
    matchesPartySide
} from '@shared/utils/wedding-day'
import {
    coupleDeleteWeddingMaterial,
    coupleSaveWeddingMaterial,
    coupleUpdateWeddingMaterial,
    getWeddingCoupleHub,
    getWeddingCoupleTimeline,
    getWeddingMaterialsAndSpeeches,
    saveWeddingSpeech,
    uploadCoupleWeddingImage
} from '@/api/wedding-workspace'
import type { WeddingMaterialsResult, WeddingSpeechSubmissionSlot } from '@/api/wedding-workspace'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload } from '@/utils/wedding-share'
import PcPrepGuideSheet from '../../components/pc-prep-guide-sheet.vue'

const MATERIAL_CATEGORIES = [...WEDDING_MATERIAL_CATEGORY_PRESETS]

type MaterialFilter = 'all' | 'critical' | 'unbound' | 'todo' | 'groom' | 'bride' | 'pre_hotel'

const OWNER_SIDE_OPTIONS: Array<{ value: WeddingMaterialOwnerSide; label: string }> = [
    { value: 'both', label: WEDDING_OWNER_SIDE_LABEL.both },
    { value: 'groom', label: WEDDING_OWNER_SIDE_LABEL.groom },
    { value: 'bride', label: WEDDING_OWNER_SIDE_LABEL.bride }
]

const BRING_STAGE_OPTIONS: Array<{ value: WeddingMaterialBringStage; label: string }> = [
    { value: 'wedding_day', label: WEDDING_BRING_STAGE_LABEL.wedding_day },
    { value: 'pre_hotel', label: WEDDING_BRING_STAGE_LABEL.pre_hotel }
]

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const loaded = ref(false)
const errorText = ref('')
const shareToken = ref('')
const groomName = ref('')
const brideName = ref('')

const activeTab = ref<'materials' | 'speech'>('materials')
const pcPrepUrl = ref('')
const pcPrepPath = ref('')
const filterKey = ref<MaterialFilter>('all')
const materials = ref<WeddingMaterialPropDto[]>([])
const timelineNodes = ref<WeddingCoupleTimelineNodeDto[]>([])
const togglingId = ref(0)
const collapsedGroups = reactive<Record<string, boolean>>({})

const keeperOpen = ref(false)
const keeperSaving = ref(false)
const editingItem = ref<WeddingMaterialPropDto | null>(null)
const keeperForm = reactive({ keeper_name: '', keeper_mobile: '', remark: '' })

const materialOpen = ref(false)
const materialSaving = ref(false)
const materialEditingId = ref(0)
const materialForm = reactive({
    category: '新人自备',
    item_name: '',
    quantity_text: '',
    owner_side: 'both' as WeddingMaterialOwnerSide,
    bring_stage: 'wedding_day' as WeddingMaterialBringStage,
    timeline_node_id: 0,
    is_critical_prop: false,
    keeper_name: '',
    keeper_mobile: '',
    remark: ''
})

const speeches = ref<WeddingSpeechSubmissionSlot[]>([])
const speechSamples = ref<WeddingDayPlanTplDto[]>([])
const activeRole = ref<WeddingSpeechRole>('groom_vow')
const form = reactive<{ speaker_name: string; content_text: string; image_urls: string[] }>({
    speaker_name: '',
    content_text: '',
    image_urls: []
})
const lastSavedSnapshot = ref('')
const sampleOpen = ref(false)
const uploading = ref(false)
const savingSpeech = ref(false)

const totalCount = computed(() => materials.value.length)
const readyCount = computed(() => materials.value.filter((i) => i.prepare_status === 'ready').length)
const readyPercent = computed(() =>
    totalCount.value > 0 ? Math.round((readyCount.value / totalCount.value) * 100) : 0
)
const criticalCount = computed(() => materials.value.filter((i) => i.is_critical_prop === 1).length)
const criticalBoundCount = computed(
    () => materials.value.filter((i) => i.is_critical_prop === 1 && Boolean(i.keeper_name)).length
)
const unboundCount = computed(() => Math.max(0, criticalCount.value - criticalBoundCount.value))

const materialFilters = computed<Array<{ key: MaterialFilter; label: string }>>(() => [
    { key: 'all', label: `全部 ${totalCount.value}` },
    { key: 'todo', label: `待准备 ${totalCount.value - readyCount.value}` },
    { key: 'critical', label: `贵重 ${criticalCount.value}` },
    { key: 'unbound', label: `缺保管人 ${unboundCount.value}` },
    { key: 'groom', label: WEDDING_OWNER_SIDE_LABEL.groom },
    { key: 'bride', label: WEDDING_OWNER_SIDE_LABEL.bride },
    { key: 'pre_hotel', label: WEDDING_BRING_STAGE_LABEL.pre_hotel }
])

const filteredMaterials = computed(() => {
    const list = materials.value
    if (filterKey.value === 'critical') return list.filter((i) => i.is_critical_prop === 1)
    if (filterKey.value === 'unbound') return list.filter((i) => i.is_critical_prop === 1 && !i.keeper_name)
    if (filterKey.value === 'todo') return list.filter((i) => i.prepare_status !== 'ready')
    if (filterKey.value === 'groom') return list.filter((i) => matchesPartySide(i.owner_side, 'groom'))
    if (filterKey.value === 'bride') return list.filter((i) => matchesPartySide(i.owner_side, 'bride'))
    if (filterKey.value === 'pre_hotel') return list.filter((i) => i.bring_stage === 'pre_hotel')
    return list
})

const nodePickerRange = computed(() => [
    '不关联',
    ...timelineNodes.value.map(
        (node) =>
            `${formatWeddingDayShort(node.day_offset)} ${node.effective_time} ${node.title}`
    )
])

const nodePickerIndex = computed(() => {
    const index = timelineNodes.value.findIndex((node) => node.id === materialForm.timeline_node_id)
    return index >= 0 ? index + 1 : 0
})

function onNodePick(e: any) {
    const index = Number(e?.detail?.value || 0)
    materialForm.timeline_node_id = index > 0 ? timelineNodes.value[index - 1]?.id || 0 : 0
}

function timelineNodeLabel(nodeId: number) {
    if (!nodeId) return ''
    const node = timelineNodes.value.find((item) => item.id === nodeId)
    return node ? `${formatWeddingDayShort(node.day_offset)} · ${node.title}` : ''
}

const groupedMaterials = computed(() => {
    const map = new Map<string, WeddingMaterialPropDto[]>()
    for (const item of filteredMaterials.value) {
        const cat = formatMaterialCategory(item.category, '常规婚品')
        if (!map.has(cat)) map.set(cat, [])
        map.get(cat)!.push(item)
    }
    return Array.from(map.entries()).map(([category, items]) => ({
        category,
        items,
        readyCount: items.filter((i) => i.prepare_status === 'ready').length
    }))
})

const savedKeepers = computed(() => {
    const map = new Map<string, { name: string; mobile: string }>()
    for (const item of materials.value) {
        const name = String(item.keeper_name || '').trim()
        if (!name) continue
        const mobile = String(item.keeper_mobile || '').trim()
        const key = `${name}|${mobile}`
        if (!map.has(key)) map.set(key, { name, mobile })
    }
    return Array.from(map.values())
})

const submittedCount = computed(() => speeches.value.filter((s) => s.submitted).length)
const activeSlot = computed(
    () => speeches.value.find((s) => s.speech_role === activeRole.value) || null
)
const activeRoleLabel = computed(
    () => activeSlot.value?.role_label || WEDDING_SPEECH_ROLE_LABEL[activeRole.value] || '致辞'
)

const readingTimeText = computed(() => {
    const len = form.content_text.replace(/\s+/g, '').length
    if (len < 15) return ''
    const totalSec = Math.max(10, Math.round((len / 180) * 60))
    const m = Math.floor(totalSec / 60)
    const s = totalSec % 60
    return m > 0 ? `约 ${m} 分 ${s} 秒` : `约 ${s} 秒`
})

const sortedSamples = computed(() => {
    const cur = activeRole.value
    return [...speechSamples.value].sort((a, b) => {
        const aMatch = sampleRole(a) === cur ? 0 : 1
        const bMatch = sampleRole(b) === cur ? 0 : 1
        return aMatch - bMatch
    })
})

function formFingerprint() {
    return JSON.stringify([form.speaker_name.trim(), form.content_text.trim(), form.image_urls])
}

function authParams() {
    const p: { token?: string; order_id?: number } = {}
    if (token.value) p.token = token.value
    if (orderId.value) p.order_id = orderId.value
    return p
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function applyMaterials(result: WeddingMaterialsResult) {
    materials.value = result?.lists || []
}

function toggleGroup(cat: string) {
    collapsedGroups[cat] = !collapsedGroups[cat]
}

function selectRole(slot: WeddingSpeechSubmissionSlot) {
    activeRole.value = slot.speech_role
    form.speaker_name = slot.speaker_name || ''
    form.content_text = slot.content_text || ''
    form.image_urls = [...(slot.image_urls || [])]
    lastSavedSnapshot.value = formFingerprint()
}

function requestSelectRole(slot: WeddingSpeechSubmissionSlot) {
    if (slot.speech_role === activeRole.value) return
    if (lastSavedSnapshot.value && formFingerprint() !== lastSavedSnapshot.value) {
        uni.showModal({
            title: '当前致辞未保存',
            content: '切换角色会放弃未保存的改动，是否先保存？',
            cancelText: '放弃切换',
            confirmText: '保存后切',
            success: async (res) => {
                if (res.confirm) {
                    const ok = await submitSpeech()
                    if (ok) selectRole(slot)
                } else {
                    selectRole(slot)
                }
            }
        })
        return
    }
    selectRole(slot)
}

async function ensureShareToken() {
    if (!shareToken.value) {
        if (token.value) {
            shareToken.value = token.value
        } else {
            const matched = /[?&]token=([^&]+)/.exec(pcPrepPath.value)
            if (matched) shareToken.value = decodeURIComponent(matched[1])
        }
    }
    if (shareToken.value && groomName.value && brideName.value) return
    try {
        const hub = await getWeddingCoupleHub(authParams())
        if (!shareToken.value) {
            shareToken.value = String(hub?.workspace?.couple_share_token || '').trim()
        }
        groomName.value = String(hub?.workspace?.groom_name || '').trim()
        brideName.value = String(hub?.workspace?.bride_name || '').trim()
    } catch {
        // 静默：拿不到分享令牌时不影响本人编辑
    }
}

async function load() {
    loading.value = true
    errorText.value = ''
    try {
        const [res, timelineRes] = await Promise.all([
            getWeddingMaterialsAndSpeeches(authParams()),
            getWeddingCoupleTimeline(authParams()).catch(() => null)
        ])
        timelineNodes.value = timelineRes?.nodes || []
        applyMaterials(res.materials)
        pcPrepUrl.value = String(res.pc_prep_url || '')
        pcPrepPath.value = String(res.pc_prep_path || '')
        speeches.value = res.speeches?.submissions || []
        speechSamples.value = res.speeches?.speech_samples || []
        const first = activeSlot.value || speeches.value[0]
        if (first) selectRole(first)
        loaded.value = true
        void ensureShareToken()
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败')
    } finally {
        loading.value = false
    }
}

async function togglePrepare(item: WeddingMaterialPropDto) {
    if (togglingId.value) return
    togglingId.value = item.id
    const next: WeddingMaterialPrepareStatus = item.prepare_status === 'ready' ? 'todo' : 'ready'
    try {
        const res = await coupleUpdateWeddingMaterial({
            ...authParams(),
            item_id: item.id,
            prepare_status: next
        })
        applyMaterials(res.materials)
        haptic('light', 'material-toggle')
    } catch (err: any) {
        toast.error(err?.message || '更新失败')
    } finally {
        togglingId.value = 0
    }
}

function openKeeper(item: WeddingMaterialPropDto) {
    editingItem.value = item
    keeperForm.keeper_name = item.keeper_name || ''
    keeperForm.keeper_mobile = item.keeper_mobile || ''
    keeperForm.remark = item.remark || ''
    keeperOpen.value = true
}

function applySavedKeeper(kp: { name: string; mobile: string }) {
    keeperForm.keeper_name = kp.name
    keeperForm.keeper_mobile = kp.mobile
}

async function saveKeeper() {
    if (!editingItem.value || keeperSaving.value) return
    const name = keeperForm.keeper_name.trim()
    const mobile = keeperForm.keeper_mobile.trim()
    if (!name) {
        toast.info('请填写保管人姓名')
        return
    }
    if (mobile && !/^1\d{10}$/.test(mobile)) {
        toast.info('手机号格式不正确')
        return
    }
    keeperSaving.value = true
    try {
        const res = await coupleUpdateWeddingMaterial({
            ...authParams(),
            item_id: editingItem.value.id,
            keeper_name: name,
            keeper_mobile: mobile,
            remark: keeperForm.remark.trim()
        })
        applyMaterials(res.materials)
        keeperOpen.value = false
        haptic('medium')
        toast.success('保管人已保存')
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
    } finally {
        keeperSaving.value = false
    }
}

function canEditMaterial(item: WeddingMaterialPropDto) {
    return item.source_party === 'couple' && item.handover_status === 'with_keeper'
}

function resetMaterialForm() {
    materialForm.category = '新人自备'
    materialForm.item_name = ''
    materialForm.quantity_text = ''
    materialForm.owner_side = 'both'
    materialForm.bring_stage = 'wedding_day'
    materialForm.timeline_node_id = 0
    materialForm.is_critical_prop = false
    materialForm.keeper_name = ''
    materialForm.keeper_mobile = ''
    materialForm.remark = ''
}

function openCreateMaterial() {
    resetMaterialForm()
    materialEditingId.value = 0
    materialOpen.value = true
}

function openEditMaterial(item: WeddingMaterialPropDto) {
    materialEditingId.value = item.id
    materialForm.category = formatMaterialCategory(item.category, '新人自备')
    materialForm.item_name = item.item_name || ''
    materialForm.quantity_text = item.quantity_text || ''
    materialForm.owner_side = item.owner_side || 'both'
    materialForm.bring_stage = item.bring_stage || 'wedding_day'
    materialForm.timeline_node_id = Number(item.timeline_node_id || 0)
    materialForm.is_critical_prop = item.is_critical_prop === 1
    materialForm.keeper_name = item.keeper_name || ''
    materialForm.keeper_mobile = item.keeper_mobile || ''
    materialForm.remark = item.remark || ''
    materialOpen.value = true
}

function applyMaterialKeeper(kp: { name: string; mobile: string }) {
    materialForm.keeper_name = kp.name
    materialForm.keeper_mobile = kp.mobile
}

async function saveMaterial() {
    if (materialSaving.value) return
    const itemName = materialForm.item_name.trim()
    if (!itemName) {
        toast.info('请填写物资名称')
        return
    }
    const mobile = materialForm.keeper_mobile.trim()
    if (mobile && !/^1\d{10}$/.test(mobile)) {
        toast.info('手机号格式不正确')
        return
    }
    materialSaving.value = true
    try {
        const res = await coupleSaveWeddingMaterial({
            ...authParams(),
            item_id: materialEditingId.value || undefined,
            category: materialForm.category.trim(),
            item_name: itemName,
            quantity_text: materialForm.quantity_text.trim(),
            owner_side: materialForm.owner_side,
            bring_stage: materialForm.bring_stage,
            timeline_node_id: materialForm.timeline_node_id,
            is_critical_prop: materialForm.is_critical_prop ? 1 : 0,
            keeper_name: materialForm.keeper_name.trim(),
            keeper_mobile: mobile,
            remark: materialForm.remark.trim()
        })
        applyMaterials(res.materials)
        materialOpen.value = false
        haptic('medium')
        toast.success('物资已保存')
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
    } finally {
        materialSaving.value = false
    }
}

function confirmDeleteMaterial() {
    if (!materialEditingId.value) return
    uni.showModal({
        title: '删除物资',
        content: `确认删除「${materialForm.item_name || '该物资'}」？`,
        confirmText: '删除',
        success: (res) => {
            if (res.confirm) void deleteMaterial()
        }
    })
}

async function deleteMaterial() {
    if (!materialEditingId.value || materialSaving.value) return
    materialSaving.value = true
    try {
        const res = await coupleDeleteWeddingMaterial({
            ...authParams(),
            item_id: materialEditingId.value
        })
        applyMaterials(res.materials)
        materialOpen.value = false
        haptic('medium')
        toast.success('物资已删除')
    } catch (err: any) {
        toast.error(err?.message || '删除失败')
    } finally {
        materialSaving.value = false
    }
}

function sampleContent(sample: WeddingDayPlanTplDto) {
    return (sample.content || {}) as { content_text?: string; speech_role?: WeddingSpeechRole }
}

function sampleRole(sample: WeddingDayPlanTplDto): WeddingSpeechRole | '' {
    return sampleContent(sample).speech_role || ''
}

function sampleRoleLabel(sample: WeddingDayPlanTplDto) {
    const r = sampleRole(sample)
    return r ? WEDDING_SPEECH_ROLE_LABEL[r] || '' : ''
}

function samplePreview(sample: WeddingDayPlanTplDto) {
    const t = String(sampleContent(sample).content_text || '').trim()
    return t.length > 68 ? `${t.slice(0, 68)}…` : t || '点击填入范本'
}

function applySample(sample: WeddingDayPlanTplDto) {
    form.content_text = String(sampleContent(sample).content_text || '')
    sampleOpen.value = false
    toast.success('已填入范本')
}

async function addPhotos() {
    if (uploading.value) return
    const remain = 6 - form.image_urls.length
    if (remain <= 0) return
    const paths = await chooseImages({ count: remain })
    if (!paths.length) return
    uploading.value = true
    try {
        for (const p of paths) {
            const up: any = await uploadCoupleWeddingImage(p, authParams())
            const url = String(up?.url || up?.uri || up?.path || '').trim()
            if (url) form.image_urls.push(url)
        }
        if (form.image_urls.length > 6) form.image_urls = form.image_urls.slice(0, 6)
    } catch (err: any) {
        toast.error(err?.message || '图片上传失败')
    } finally {
        uploading.value = false
    }
}

function removePhoto(idx: number) {
    form.image_urls.splice(idx, 1)
}

function previewPhoto(idx: number) {
    const urls = form.image_urls.map((u) => imgUrl(u))
    uni.previewImage({ urls, current: urls[idx] })
}

async function submitSpeech(): Promise<boolean> {
    if (savingSpeech.value) return false
    const content = form.content_text.trim()
    if (!content && !form.image_urls.length) {
        toast.info('请写下致辞或上传手写稿')
        return false
    }
    savingSpeech.value = true
    try {
        const res = await saveWeddingSpeech({
            ...authParams(),
            speech_role: activeRole.value,
            speaker_name: form.speaker_name.trim(),
            content_text: content,
            image_urls: [...form.image_urls]
        })
        speeches.value = res.speeches?.submissions || speeches.value
        lastSavedSnapshot.value = formFingerprint()
        haptic('medium')
        toast.success('提报已保存')
        return true
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
        return false
    } finally {
        savingSpeech.value = false
    }
}

const SPEECH_ROLES: WeddingSpeechRole[] = [
    'groom_vow',
    'bride_vow',
    'groom_parent',
    'bride_parent',
    'witness'
]

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (String(options?.tab || '') === 'speech') activeTab.value = 'speech'
    const filterParam = String(options?.filter || '').trim()
    if (filterParam === 'unbound' || filterParam === 'todo' || filterParam === 'pre_hotel') {
        filterKey.value = filterParam
    }
    const roleParam = String(options?.role || '').trim() as WeddingSpeechRole
    if (SPEECH_ROLES.includes(roleParam)) {
        activeRole.value = roleParam
        activeTab.value = 'speech'
    }
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    void load()
})

onShareAppMessage((res: any) => {
    const tk = shareToken.value || token.value
    if (res?.from === 'button' && res?.target?.dataset?.shareMode === 'invite') {
        return buildWeddingSharePayload('speech_invite', {
            token: tk,
            groomName: groomName.value,
            brideName: brideName.value,
            speechRole: activeRole.value
        })
    }
    return buildWeddingSharePayload(activeTab.value === 'speech' ? 'speech' : 'materials', {
        token: tk,
        orderId: orderId.value,
        groomName: groomName.value,
        brideName: brideName.value
    })
})
</script>

<style lang="scss" scoped>
.page {
    padding: var(--sp-3) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state--center {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.state__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.state__btn {
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
}

.state__btn-t {
    font-size: var(--fs-md);
    color: var(--c-action-fg);
    font-weight: var(--fw-semibold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-surface);
}

.sk--hero {
    height: 150rpx;
}

.sk--card {
    height: 240rpx;
}

.seg {
    display: flex;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
}

.topbar {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.topbar__guide {
    flex: 1;
    min-width: 0;
}

.page-share {
    margin: 0;
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line-strong);
    color: var(--c-ink-2);
    line-height: var(--lh-none);

    &::after {
        border: none;
    }
}

.page-share__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.seg__item {
    flex: 1;
    height: 72rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
}

.seg__item.is-on {
    background: var(--c-active-bg);
}

.seg__t {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.seg__n {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.seg__item.is-on .seg__t,
.seg__item.is-on .seg__n {
    color: var(--c-active-fg);
    font-weight: var(--fw-semibold);
}

.overview {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.overview__top {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
}

.overview__num {
    font-size: var(--fs-52);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
    line-height: var(--lh-none);
}

.overview__right {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 4rpx;
}

.overview__stat {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.overview__crit {
    font-size: var(--fs-22);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.bar {
    height: 8rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    overflow: hidden;
}

.bar__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-brand);
}

.pills {
    white-space: nowrap;
}

.pills-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.pills-row .pills {
    flex: 1;
    min-width: 0;
}

.supply-btn {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
    flex-shrink: 0;
}

.supply-btn__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-action-fg);
}

.pills__row {
    display: inline-flex;
    gap: var(--sp-2);
}

.pill {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
}

.pill.is-on {
    background: var(--c-active-bg);
    border-color: var(--c-active-border);
}

.pill__t {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.pill.is-on .pill__t {
    color: var(--c-active-fg);
    font-weight: var(--fw-semibold);
}

.pill-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.picker {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
}

.picker__value {
    flex: 1;
    min-width: 0;
    text-align: right;
    font-size: var(--fs-md);
    color: var(--c-ink);
}

.group {
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    padding: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.group__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.group__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.group__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    color: var(--c-ink-3);
}

.group__stat {
    font-size: var(--fs-xs);
}

.group__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.mat {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
    border: 1rpx solid transparent;
}

.mat.is-critical {
    border-color: var(--c-primary-border);
}

.mat.is-ready {
    opacity: 0.62;
}

.mat__main {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.check {
    width: 40rpx;
    height: 40rpx;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-control-border);
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--c-ink-inverse);
}

.check.is-on {
    background: var(--c-success);
    border-color: var(--c-success);
}

.mat__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.mat__row {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.mat__name {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink);
}

.mat__tag {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
}

.mat__side {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
}

.mat__side--groom {
    color: var(--c-info);
    background: var(--c-info-bg);
}

.mat__side--bride {
    color: var(--c-danger);
    background: var(--c-danger-bg);
}

.mat__stage {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    color: var(--c-warning);
    background: var(--c-warning-bg);
}

.mat__sub {
    display: flex;
    flex-wrap: wrap;
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.mat__keeper {
    color: var(--c-ink-2);
}

.mat__missing {
    color: var(--c-danger);
    font-weight: var(--fw-medium);
}

.mat__node {
    color: var(--c-info);
}

.mat__bind {
    flex-shrink: 0;
    padding: 10rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line-strong);
}

.mat__bind-t {
    font-size: var(--fs-22);
    color: var(--c-ink-2);
}

.mat__edit {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
    color: var(--c-ink-3);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.roles {
    white-space: nowrap;
}

.roles__row {
    display: inline-flex;
    gap: var(--sp-2);
}

.role {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 12rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
}

.role.is-on {
    background: var(--c-active-bg);
    border-color: var(--c-active-border);
}

.role__t {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.role.is-on .role__t {
    color: var(--c-active-fg);
    font-weight: var(--fw-semibold);
}

.role__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-success);
}

.editor {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.editor__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.editor__titles {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
}

.editor__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.editor__read {
    font-size: var(--fs-22);
    color: var(--c-brand-text);
}

.editor__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.editor__sample {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
}

.editor__sample-t {
    font-size: var(--fs-xs);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.editor__share {
    margin: 0;
    padding: 0 var(--sp-3);
    height: 56rpx;
    line-height: 56rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    color: var(--c-ink-2);
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.editor__share::after {
    border: none;
}

.field {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.field__head {
    display: flex;
    justify-content: space-between;
}

.field__label {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    font-weight: var(--fw-medium);
}

.field__count {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.field__input {
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.field__textarea {
    width: 100%;
    min-height: 240rpx;
    box-sizing: border-box;
    padding: var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
    line-height: var(--lh-body);
}

.photos {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--sp-2);
}

.photo {
    position: relative;
    height: 150rpx;
    border-radius: var(--r-sm);
    overflow: hidden;
    background: var(--c-surface-2);
}

.photo__img {
    width: 100%;
    height: 100%;
}

.photo__del {
    position: absolute;
    top: 8rpx;
    right: 8rpx;
    width: 36rpx;
    height: 36rpx;
    border-radius: var(--r-pill);
    background: var(--c-mask);
    color: var(--c-on-dark);
    display: flex;
    align-items: center;
    justify-content: center;
}

.photo--add {
    border: 1rpx dashed var(--c-control-border);
    color: var(--c-ink-3);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6rpx;
}

.photo__add-t {
    font-size: var(--fs-20);
}

.save {
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.save.is-busy {
    opacity: 0.5;
}

.save__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-action-fg);
}

.empty {
    padding: var(--sp-6) 0;
    text-align: center;
}

.empty__title {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}

.sheet-box {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-5);
}

.reuse {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.reuse__label {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.reuse__chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.reuse__chip {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
}

.reuse__t {
    font-size: var(--fs-xs);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.sheet-input {
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.switch-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 var(--sp-1);
}

.switch-row__t {
    font-size: var(--fs-md);
    color: var(--c-ink);
}

.sheet-ops {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.del-btn {
    height: 88rpx;
    padding: 0 var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-danger-bg);
    border: 1rpx solid var(--c-danger-border);
    display: flex;
    align-items: center;
    justify-content: center;
}

.del-btn__t {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-danger);
}

.sample-card {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.sample-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.sample-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.sample-card__role {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
}

.sample-card__preview {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    line-height: var(--lh-body);
}
</style>
