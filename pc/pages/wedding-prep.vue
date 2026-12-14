<template>
    <div class="prep">
        <Transition name="toast">
            <div
                v-if="notice.text"
                class="prep-toast"
                :class="`is-${notice.tone}`"
                role="status"
                aria-live="polite"
            >
                <span class="prep-toast__dot" />
                <span>{{ notice.text }}</span>
            </div>
        </Transition>

        <PrepGate
            v-if="mode === 'locked'"
            v-model="gateInput"
            :unlocking="unlocking"
            :error="loadError"
            @unlock="unlockFromGate"
        />

        <div v-else-if="loading && !hub" class="prep-state">
            <span class="prep-state__dot" />
            正在接入新人备婚工作台…
        </div>

        <template v-else-if="hub">
            <header class="prep-top">
                <div class="prep-top__identity">
                    <h1>{{ coupleNames }}</h1>
                    <div class="prep-top__meta">
                        <span v-if="serviceDate">{{ serviceDate }}</span>
                        <span v-if="venue" class="prep-top__venue">{{ venue }}</span>
                    </div>
                </div>

                <nav class="prep-tabs" aria-label="备婚工作台分区">
                    <button
                        v-for="tab in tabs"
                        :key="tab.key"
                        type="button"
                        class="prep-tab"
                        :class="{ 'is-active': activeTab === tab.key }"
                        @click="selectTab(tab.key)"
                    >
                        <span>{{ tab.label }}</span>
                        <span class="prep-tab__count">{{ tab.count }}</span>
                    </button>
                </nav>

                <div class="prep-top__actions">
                    <button
                        type="button"
                        class="top-btn"
                        :disabled="loading || writing"
                        @click="refresh"
                    >
                        {{ loading ? '同步中…' : '刷新同步' }}
                    </button>
                    <button
                        type="button"
                        class="top-btn top-btn--ghost"
                        :disabled="writing"
                        @click="switchSpace"
                    >
                        {{ writing ? '正在保存…' : '切换空间' }}
                    </button>
                </div>
            </header>

            <main class="prep-main">
                <div v-if="readinessPills.length || readinessReady" class="prep-check">
                    <button
                        v-for="pill in readinessPills"
                        :key="pill.key"
                        type="button"
                        class="check-pill"
                        @click="applyReadiness(pill)"
                    >
                        {{ pill.label }}<em v-if="pill.count > 0">{{ pill.count }}</em>
                    </button>
                    <span v-if="readinessReady" class="check-pill check-pill--calm">备婚核心项已就绪</span>
                </div>

                <PrepTimelinePanel
                    v-if="activeTab === 'timeline'"
                    :key="`timeline-${timelinePanelKey}`"
                    :nodes="timelineNodes"
                    :module-options="moduleOptions"
                    :active-delay-min="timelineSummary.activeDelayMin"
                    :saving-id="savingTimelineId"
                    :service-date="serviceDate"
                    :initial-filter="timelineFilter"
                    @save="handleSaveTimelineNode"
                    @delete="handleDeleteTimelineNode"
                />

                <PrepMaterialsPanel
                    v-else-if="activeTab === 'materials'"
                    :key="`materials-${materialsPanelKey}`"
                    :items="materialItems"
                    :summary="materialSummary"
                    :busy-id="savingMaterialId"
                    :timeline-nodes="timelineNodes"
                    :initial-filter="materialsFilter"
                    @save="handleSaveMaterial"
                    @delete="handleDeleteMaterial"
                />

                <PrepSpeechPanel
                    v-show="activeTab === 'speech'"
                    ref="speechPanel"
                    :active="activeTab === 'speech'"
                    :submissions="speechSubmissions"
                    :samples="speechSamples"
                    :saving="savingSpeech"
                    :uploading="uploadingSpeechImage"
                    :upload-image="handleUploadSpeechImage"
                    :initial-role="initialRole"
                    :couple-title="coupleNames"
                    :service-date="serviceDate"
                    :share-base-url="shareBaseUrl"
                    @save="handleSaveSpeech"
                    @notify="handleSpeechNotify"
                />

                <PrepMetaPanel
                    v-if="activeTab === 'meta'"
                    :workspace="hub?.workspace || null"
                    :saving="savingMeta"
                    @save="handleSaveMeta"
                />
            </main>
        </template>
    </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import type {
    WeddingCoupleReadinessDto,
    WeddingCoupleTimelineNodeDto,
    WeddingMaterialBringStage,
    WeddingMaterialOwnerSide,
    WeddingMaterialPropDto,
    WeddingPartySide,
    WeddingSpeechRole,
    WeddingSpeechSubmissionDto,
    WeddingWorkspaceDto,
    WeddingDayPlanTplDto
} from '@shared/contracts'
import { getApiPrefix, getApiUrl } from '~/utils/env'
import PrepGate from '~/components/wedding-prep/PrepGate.vue'
import PrepTimelinePanel from '~/components/wedding-prep/PrepTimelinePanel.vue'
import PrepMaterialsPanel from '~/components/wedding-prep/PrepMaterialsPanel.vue'
import PrepSpeechPanel from '~/components/wedding-prep/PrepSpeechPanel.vue'
import PrepMetaPanel from '~/components/wedding-prep/PrepMetaPanel.vue'

definePageMeta({ layout: 'blank' })
useHead({ title: '新人备婚工作台' })

const apiRoot = `${getApiUrl().replace(/\/$/, '')}${getApiPrefix().replace(/\/$/, '')}`
const API_BASE = `${apiRoot}/wedding_workspace`
const TOKEN_STORAGE_KEY = 'wedding_prep_couple_token_v1'
const route = useRoute()

interface ApiEnvelope<T> {
    code: number
    data: T
    msg: string
}

interface CoupleHubData {
    workspace: WeddingWorkspaceDto
    order: {
        order_sn?: string
        service_date: string
        service_address: string
    }
    readiness?: WeddingCoupleReadinessDto
    speech_progress?: {
        submitted: number
        total: number
        roles?: Record<string, boolean>
    }
}

interface CoupleTimelineData {
    wedding_header?: {
        groom_name?: string
        bride_name?: string
        service_date?: string
        venue_name?: string
    }
    summary: {
        total: number
        done_count: number
        active_delay_min: number
    }
    nodes: WeddingCoupleTimelineNodeDto[]
    module_options: Array<{ value: string; label: string }>
}

interface MaterialsSummary {
    total: number
    ready_count: number
    critical_count: number
    critical_keeper_bound_count: number
    director_received_count?: number
    returned_count?: number
}

interface MaterialsBlock {
    lists: WeddingMaterialPropDto[]
    summary: MaterialsSummary
}

type SpeechSubmissionRow = WeddingSpeechSubmissionDto & { role_label: string; submitted: boolean }

interface SpeechesBlock {
    submissions: SpeechSubmissionRow[]
    speech_samples?: WeddingDayPlanTplDto[]
}

interface MaterialsAndSpeechesData {
    materials: MaterialsBlock
    speeches?: SpeechesBlock
}

interface SpeechSavePayload {
    speech_role: WeddingSpeechRole
    speaker_name: string
    content_text: string
    image_urls: string[]
}

interface TimelineSavePayload {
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

interface MaterialSavePayload {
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

interface MetaSavePayload {
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    vip_titles: Array<{ name: string; title: string; pinyin?: string }>
    taboo_alerts: Array<{ title: string; content: string; highlight?: boolean }>
}

interface ReadinessPill {
    key: string
    label: string
    count: number
    tab: PrepTab
    filter?: string
}

type PrepTab = 'timeline' | 'materials' | 'speech' | 'meta'

const SPEECH_ROLES: WeddingSpeechRole[] = [
    'groom_vow',
    'bride_vow',
    'groom_parent',
    'bride_parent',
    'witness'
]

const mode = ref<'locked' | 'ready'>('locked')
const loading = ref(false)
const writing = ref(false)
const speechPanel = ref<InstanceType<typeof PrepSpeechPanel> | null>(null)
let generation = 0
let readinessSeq = 0

function beginWrite() {
    if (!token.value || writing.value || loading.value) {
        showNotice('工作台正在同步，请稍后再提交', 'info')
        return false
    }
    writing.value = true
    readinessSeq++
    return true
}

function confirmLeave() {
    if (writing.value) return false
    return (
        !speechPanel.value?.hasChanges() ||
        window.confirm('有未保存的致辞，离开将丢失修改。确定离开吗？')
    )
}

function warnBeforeUnload(event: BeforeUnloadEvent) {
    if (!writing.value && !speechPanel.value?.hasChanges()) return
    event.preventDefault()
    event.returnValue = ''
}

onBeforeRouteLeave(confirmLeave)
const unlocking = ref(false)
const gateInput = ref('')
const loadError = ref('')
const token = ref('')
const hub = ref<CoupleHubData | null>(null)
const activeTab = ref<PrepTab>('timeline')
const savingMeta = ref(false)
const timelineFilter = ref('')
const materialsFilter = ref('')
const timelinePanelKey = ref(0)
const materialsPanelKey = ref(0)

const timelineNodes = ref<WeddingCoupleTimelineNodeDto[]>([])
const moduleOptions = ref<Array<{ value: string; label: string }>>([])
const timelineSummary = reactive({ total: 0, done: 0, activeDelayMin: 0 })
const timelineHeader = ref<CoupleTimelineData['wedding_header'] | null>(null)

const materialItems = ref<WeddingMaterialPropDto[]>([])
const materialSummary = ref<MaterialsSummary | null>(null)

const speechSubmissions = ref<SpeechSubmissionRow[]>([])
const speechSamples = ref<WeddingDayPlanTplDto[]>([])
const savingSpeech = ref(false)
const uploadingSpeechImage = ref(false)

const savingTimelineId = ref<number | string | null>(null)
const savingMaterialId = ref<number | string | null>(null)

const notice = reactive<{ text: string; tone: 'info' | 'success' | 'error' }>({
    text: '',
    tone: 'info'
})
let noticeTimer: number | null = null

const coupleNames = computed(() => {
    const workspace = hub.value?.workspace
    if (!workspace) return '新人备婚工作台'
    return [workspace.groom_name, workspace.bride_name].filter(Boolean).join(' & ') || '新人备婚工作台'
})

const serviceDate = computed(
    () => hub.value?.order?.service_date || timelineHeader.value?.service_date || ''
)
const venue = computed(
    () => hub.value?.order?.service_address || timelineHeader.value?.venue_name || ''
)

const initialRole = computed<WeddingSpeechRole | ''>(() => {
    const raw = Array.isArray(route.query.role) ? route.query.role[0] : route.query.role
    return typeof raw === 'string' && SPEECH_ROLES.includes(raw as WeddingSpeechRole)
        ? (raw as WeddingSpeechRole)
        : ''
})

const shareBaseUrl = computed(() => {
    if (!token.value || typeof window === 'undefined') return ''
    const url = new URL(window.location.href)
    url.search = ''
    url.hash = ''
    url.searchParams.set('token', token.value)
    return url.toString()
})

const speechSubmitted = computed(
    () => speechSubmissions.value.filter((item) => item.submitted).length
)
const speechTotal = computed(() => speechSubmissions.value.length || 5)

const tabs = computed<Array<{ key: PrepTab; label: string; count: string }>>(() => [
    {
        key: 'timeline',
        label: '全天时间轴',
        count: `${timelineSummary.done}/${timelineSummary.total}`
    },
    {
        key: 'materials',
        label: '备婚物资',
        count: `${materialSummary.value?.ready_count || 0}/${materialSummary.value?.total || 0}`
    },
    {
        key: 'speech',
        label: '致辞誓言',
        count: `${speechSubmitted.value}/${speechTotal.value}`
    },
    {
        key: 'meta',
        label: '信息与避讳',
        count: hub.value?.readiness?.meta_ready ? '已核' : '待核'
    }
])

const readinessPills = computed<ReadinessPill[]>(() => {
    const readiness = hub.value?.readiness
    if (!readiness) return []
    const pills: ReadinessPill[] = []
    if (readiness.missing_address_count > 0) {
        pills.push({
            key: 'missing-address',
            label: '缺地址',
            count: readiness.missing_address_count,
            tab: 'timeline',
            filter: 'missing_address'
        })
    }
    if (readiness.unbound_critical_count > 0) {
        pills.push({
            key: 'unbound-critical',
            label: '待绑保管人',
            count: readiness.unbound_critical_count,
            tab: 'materials',
            filter: 'unbound'
        })
    }
    if (readiness.pending_material_count > 0) {
        pills.push({
            key: 'pending-material',
            label: '待备物资',
            count: readiness.pending_material_count,
            tab: 'materials',
            filter: 'todo'
        })
    }
    if (readiness.pending_speech_count > 0) {
        pills.push({
            key: 'pending-speech',
            label: '待交致辞',
            count: readiness.pending_speech_count,
            tab: 'speech'
        })
    }
    if (!readiness.meta_ready) {
        pills.push({ key: 'meta', label: '待核避讳', count: 0, tab: 'meta' })
    }
    return pills
})

const readinessReady = computed(
    () => Boolean(hub.value?.readiness) && readinessPills.value.length === 0
)

function showNotice(text: string, tone: 'info' | 'success' | 'error' = 'info') {
    notice.text = text
    notice.tone = tone
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
    noticeTimer = window.setTimeout(() => {
        notice.text = ''
    }, 3000)
}

function selectTab(tab: PrepTab) {
    if (tab === activeTab.value) return
    if (tab === 'timeline') timelineFilter.value = ''
    if (tab === 'materials') materialsFilter.value = ''
    activeTab.value = tab
}

function applyReadiness(pill: ReadinessPill) {
    if (pill.tab === 'timeline') {
        timelineFilter.value = pill.filter || ''
        timelinePanelKey.value += 1
    } else if (pill.tab === 'materials') {
        materialsFilter.value = pill.filter || ''
        materialsPanelKey.value += 1
    }
    activeTab.value = pill.tab
}

async function syncReadiness() {
    if (!token.value || !hub.value) return
    const seq = ++readinessSeq
    try {
        const data = await prepRequest<CoupleHubData>('coupleHub', {}, 'GET')
        if (seq !== readinessSeq || !hub.value) return
        hub.value.workspace = data.workspace
        hub.value.readiness = data.readiness
    } catch {
        // 局部刷新失败时保留当前读数，不打断主流程
    }
}

function extractToken(raw: string): string {
    const text = String(raw || '').trim()
    if (!text) return ''
    const direct = text.match(/^[a-f0-9]{32}$/i)
    if (direct) return direct[0].toLowerCase()
    const fromQuery = text.match(/[?&#]token=([^&#\s]+)/i)
    if (!fromQuery) return ''
    let value = fromQuery[1]
    try {
        value = decodeURIComponent(value)
    } catch {
        // 保留原始值
    }
    const trimmed = value.trim()
    return /^[a-f0-9]{32}$/i.test(trimmed) ? trimmed.toLowerCase() : trimmed
}

function readStoredToken(): string {
    try {
        return window.localStorage.getItem(TOKEN_STORAGE_KEY) || ''
    } catch {
        return ''
    }
}

function persistToken(value: string) {
    try {
        window.localStorage.setItem(TOKEN_STORAGE_KEY, value)
    } catch {
        // 无痕模式或存储受限时静默忽略
    }
}

function clearSession() {
    token.value = ''
    try {
        window.localStorage.removeItem(TOKEN_STORAGE_KEY)
    } catch {
        // ignore
    }
}

async function prepRequest<T>(
    action: string,
    payload: Record<string, unknown> = {},
    method: 'GET' | 'POST' = 'POST'
): Promise<T> {
    const url = `${API_BASE}/${action}`
    const body: Record<string, unknown> = { ...payload, token: token.value }

    let response: Response
    if (method === 'GET') {
        const params = new URLSearchParams()
        Object.entries(body).forEach(([key, value]) => {
            if (value === undefined || value === null || value === '') return
            params.set(key, String(value))
        })
        response = await fetch(`${url}?${params.toString()}`)
    } else {
        response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        })
    }

    const result = (await response.json()) as ApiEnvelope<T>
    if (result.code !== 1) throw new Error(result.msg || '请求失败')
    return result.data
}

function applyTimeline(data: CoupleTimelineData | null | undefined) {
    if (!data) return
    timelineNodes.value = Array.isArray(data.nodes) ? data.nodes : []
    moduleOptions.value = Array.isArray(data.module_options) ? data.module_options : []
    timelineHeader.value = data.wedding_header || null
    timelineSummary.total = Number(data.summary?.total) || timelineNodes.value.length
    timelineSummary.done = Number(data.summary?.done_count) || 0
    timelineSummary.activeDelayMin = Number(data.summary?.active_delay_min) || 0
}

function applyMaterials(block: MaterialsBlock | null | undefined) {
    if (!block) return
    materialItems.value = Array.isArray(block.lists) ? block.lists : []
    materialSummary.value = block.summary || null
}

function applySpeeches(block: SpeechesBlock | null | undefined) {
    if (!block) return
    speechSubmissions.value = Array.isArray(block.submissions) ? block.submissions : []
    speechSamples.value = Array.isArray(block.speech_samples) ? block.speech_samples : []
}

async function loadWorkspace(rawToken: string, auto = false) {
    const clean = extractToken(rawToken)
    if (!clean) {
        loadError.value = '未识别到有效令牌，请粘贴小程序复制的完整电脑链接'
        return
    }

    if (writing.value) return
    const current = ++generation
    readinessSeq++
    token.value = clean
    unlocking.value = true
    loading.value = true
    loadError.value = ''

    try {
        const [hubData, timelineData, materialsData] = await Promise.all([
            prepRequest<CoupleHubData>('coupleHub', {}, 'GET'),
            prepRequest<CoupleTimelineData>('coupleTimeline', {}, 'GET'),
            prepRequest<MaterialsAndSpeechesData>('materialsAndSpeeches', {}, 'GET')
        ])

        if (current !== generation) return
        hub.value = hubData
        applyTimeline(timelineData)
        applyMaterials(materialsData.materials)
        applySpeeches(materialsData.speeches)
        mode.value = 'ready'
        persistToken(clean)
        showNotice(auto ? '已自动恢复备婚工作台' : '备婚工作台已同步', 'success')
    } catch (error) {
        if (current !== generation) return
        const message = error instanceof Error ? error.message : '链接无效或已过期'
        if (mode.value === 'ready') {
            showNotice(message, 'error')
        } else {
            loadError.value = auto ? '上次的电脑链接已失效，请重新从手机复制' : message
            clearSession()
            gateInput.value = ''
            hub.value = null
            mode.value = 'locked'
        }
    } finally {
        if (current === generation) {
            unlocking.value = false
            loading.value = false
        }
    }
}

function unlockFromGate() {
    if (unlocking.value) return
    const clean = extractToken(gateInput.value)
    if (!clean) {
        loadError.value = '未识别到有效令牌，请粘贴小程序复制的完整电脑链接'
        return
    }
    gateInput.value = clean
    void loadWorkspace(clean)
}

function refresh() {
    if (!token.value || loading.value) return
    void loadWorkspace(token.value)
}

function switchSpace() {
    if (!confirmLeave()) return
    generation++
    readinessSeq++
    unlocking.value = false
    loading.value = false
    notice.text = ''
    materialsFilter.value = ''
    timelineFilter.value = ''
    clearSession()
    if (route.query.token) {
        const query = { ...route.query }
        delete query.token
        void navigateTo({ query }, { replace: true })
    }
    hub.value = null
    timelineNodes.value = []
    moduleOptions.value = []
    materialItems.value = []
    materialSummary.value = null
    speechSubmissions.value = []
    speechSamples.value = []
    timelineSummary.total = 0
    timelineSummary.done = 0
    timelineSummary.activeDelayMin = 0
    timelineHeader.value = null
    gateInput.value = ''
    loadError.value = ''
    mode.value = 'locked'
}

async function handleSaveTimelineNode(payload: TimelineSavePayload) {
    if (!beginWrite()) return
    savingTimelineId.value = payload.node_id ?? 'new'
    try {
        const result = await prepRequest<{ timeline: CoupleTimelineData }>(
            'coupleSaveTimelineNode',
            payload as unknown as Record<string, unknown>,
            'POST'
        )
        applyTimeline(result?.timeline)
        showNotice(payload.node_id ? '时间轴节点已更新' : '时间轴节点已新增', 'success')
        void syncReadiness()
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '时间轴保存失败', 'error')
    } finally {
        writing.value = false
        savingTimelineId.value = null
    }
}

async function handleDeleteTimelineNode(nodeId: number) {
    if (!beginWrite()) return
    try {
        const result = await prepRequest<{ timeline: CoupleTimelineData }>(
            'coupleDeleteTimelineNode',
            { node_id: nodeId },
            'POST'
        )
        applyTimeline(result?.timeline)
        showNotice('时间轴节点已删除', 'success')
        void syncReadiness()
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '时间轴删除失败', 'error')
    } finally {
        writing.value = false
    }
}

async function handleSaveMaterial(payload: MaterialSavePayload) {
    if (!beginWrite()) return
    savingMaterialId.value = payload.item_id ?? 'new'
    try {
        const result = await prepRequest<{ item?: WeddingMaterialPropDto; materials: MaterialsBlock }>(
            'coupleSaveMaterial',
            payload as unknown as Record<string, unknown>,
            'POST'
        )
        applyMaterials(result?.materials)
        showNotice(payload.item_id ? '物资信息已更新' : '自备物资已登记', 'success')
        void syncReadiness()
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '物资保存失败', 'error')
    } finally {
        writing.value = false
        savingMaterialId.value = null
    }
}

async function handleDeleteMaterial(itemId: number) {
    if (!beginWrite()) return
    try {
        const result = await prepRequest<{ materials: MaterialsBlock }>(
            'coupleDeleteMaterial',
            { item_id: itemId },
            'POST'
        )
        applyMaterials(result?.materials)
        showNotice('自备物资已删除', 'success')
        void syncReadiness()
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '物资删除失败', 'error')
    } finally {
        writing.value = false
    }
}

function handleSpeechNotify(payload: { text: string; tone?: 'info' | 'success' | 'error' }) {
    showNotice(payload.text, payload.tone || 'info')
}

async function handleUploadSpeechImage(file: File): Promise<string> {
    if (!beginWrite()) throw new Error('请等待同步完成后再上传')
    uploadingSpeechImage.value = true
    try {
        const form = new FormData()
        form.append('file', file)
        form.append('token', token.value)
        const response = await fetch(`${API_BASE}/coupleUploadImage`, {
            method: 'POST',
            body: form
        })
        const result = (await response.json()) as ApiEnvelope<{ url?: string; uri?: string }>
        if (result.code !== 1) throw new Error(result.msg || '图片上传失败')
        const url = String(result.data?.url || result.data?.uri || '')
        if (!url) throw new Error('图片上传失败')
        return url
    } finally {
        writing.value = false
        uploadingSpeechImage.value = false
    }
}

async function handleSaveSpeech(payload: SpeechSavePayload) {
    if (!token.value) return
    if (!payload.content_text.trim() && !payload.image_urls.length) {
        showNotice('正文或手写稿照片至少填写一项', 'error')
        return
    }
    if (!beginWrite()) return
    savingSpeech.value = true
    try {
        const result = await prepRequest<{ speeches: SpeechesBlock }>(
            'saveSpeech',
            payload as unknown as Record<string, unknown>,
            'POST'
        )
        applySpeeches(result?.speeches)
        showNotice('致辞已保存', 'success')
        void syncReadiness()
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '致辞保存失败', 'error')
    } finally {
        writing.value = false
        savingSpeech.value = false
    }
}

async function handleSaveMeta(payload: MetaSavePayload) {
    if (!beginWrite()) return
    savingMeta.value = true
    try {
        const result = await prepRequest<{
            workspace: WeddingWorkspaceDto
            readiness: WeddingCoupleReadinessDto
        }>('coupleSaveMeta', payload as unknown as Record<string, unknown>, 'POST')
        if (hub.value) {
            hub.value.workspace = result.workspace
            hub.value.readiness = result.readiness
        }
        showNotice('已同步给主持与现场团队', 'success')
    } catch (error) {
        showNotice(error instanceof Error ? error.message : '信息保存失败', 'error')
    } finally {
        writing.value = false
        savingMeta.value = false
    }
}

onMounted(() => {
    window.addEventListener('beforeunload', warnBeforeUnload)
    const queryToken = Array.isArray(route.query.token) ? route.query.token[0] : route.query.token
    const queryTab = Array.isArray(route.query.tab) ? route.query.tab[0] : route.query.tab
    if (queryTab === 'timeline' || queryTab === 'materials' || queryTab === 'speech' || queryTab === 'meta') {
        activeTab.value = queryTab
    } else if (initialRole.value) {
        activeTab.value = 'speech'
    }

    const candidate = extractToken(String(queryToken || '')) || extractToken(readStoredToken())
    if (candidate) {
        gateInput.value = candidate
        void loadWorkspace(candidate, true)
    }
})

onBeforeUnmount(() => {
    generation++
    readinessSeq++
    window.removeEventListener('beforeunload', warnBeforeUnload)
    if (noticeTimer !== null) window.clearTimeout(noticeTimer)
})
</script>

<style scoped>
.prep {
    min-height: 100vh;
    background:
        radial-gradient(circle at 8% 0%, rgba(198, 161, 91, 0.1), transparent 38%),
        var(--c-bg, #faf6ee);
    color: var(--c-ink, #181614);
    font-family: var(--font-sans);
}

.prep-toast {
    position: fixed;
    top: 16px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 120;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 18px;
    border-radius: 999px;
    background: var(--c-surface, #fffdf8);
    border: 1px solid var(--c-line-strong, #d8c9ad);
    box-shadow: 0 14px 34px rgba(80, 62, 34, 0.14);
    font-size: 13px;
    color: var(--c-ink-2, #5a554e);
}

.toast-enter-active,
.toast-leave-active {
    transition: opacity 0.22s ease, transform 0.22s ease;
}

.toast-enter-from,
.toast-leave-to {
    opacity: 0;
    transform: translate(-50%, -8px);
}

.prep-toast__dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--c-brand, #c6a15b);
}

.prep-toast.is-success .prep-toast__dot {
    background: #6f9b62;
}

.prep-toast.is-error {
    border-color: #e0b8ae;
}

.prep-toast.is-error .prep-toast__dot {
    background: #b04632;
}

.prep-state {
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    color: var(--c-ink-3, #6b655c);
    font-size: 14px;
}

.prep-state__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--c-brand, #c6a15b);
    animation: pulse 1.2s ease-in-out infinite;
}

@keyframes pulse {
    0%,
    100% {
        opacity: 0.35;
        transform: scale(0.86);
    }
    50% {
        opacity: 1;
        transform: scale(1);
    }
}

.prep-top {
    position: sticky;
    top: 0;
    z-index: 40;
    display: grid;
    grid-template-columns: minmax(0, auto) minmax(0, 1fr) auto;
    align-items: center;
    gap: 18px;
    padding: 13px 28px;
    background: rgba(250, 246, 238, 0.94);
    border-bottom: 1px solid var(--c-line, #e7e0d3);
    backdrop-filter: blur(14px);
}

.prep-top__identity {
    min-width: 0;
}

.prep-top__identity h1 {
    margin: 0;
    font-family: var(--font-serif, Georgia, 'Songti SC', serif);
    font-size: 20px;
    font-weight: 600;
    letter-spacing: 0.02em;
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.prep-top__meta {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-top: 2px;
    font-size: 12px;
    color: var(--c-ink-3, #6b655c);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

.prep-top__venue {
    max-width: 260px;
    overflow: hidden;
    text-overflow: ellipsis;
}

.prep-tabs {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-width: 0;
}

.prep-tab {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    height: 34px;
    padding: 0 14px;
    border-radius: 999px;
    border: 1px solid var(--c-line, #e7e0d3);
    background: var(--c-surface, #fffdf8);
    color: var(--c-ink-2, #5a554e);
    font-size: 13px;
    cursor: pointer;
    white-space: nowrap;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
}

.prep-tab:hover {
    border-color: var(--c-line-strong, #d8c9ad);
}

.prep-tab.is-active {
    background: var(--c-brand-bg, #f5eddd);
    border-color: var(--c-brand, #c6a15b);
    color: var(--c-brand-text, #8a6424);
    font-weight: 600;
}

.prep-tab__count {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
    opacity: 0.78;
}

.prep-top__actions {
    display: flex;
    align-items: center;
    gap: 8px;
}

.top-btn {
    height: 32px;
    padding: 0 14px;
    border-radius: 999px;
    border: 1px solid var(--c-line-strong, #d8c9ad);
    background: var(--c-surface, #fffdf8);
    color: var(--c-ink-2, #5a554e);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, color 0.16s ease, opacity 0.16s ease;
    white-space: nowrap;
}

.top-btn:hover:not(:disabled) {
    border-color: var(--c-brand, #c6a15b);
    color: var(--c-brand-text, #8a6424);
}

.top-btn:disabled {
    opacity: 0.5;
    cursor: wait;
}

.top-btn--ghost {
    border-color: transparent;
    background: transparent;
    color: var(--c-ink-3, #6b655c);
}

.prep-main {
    max-width: 1360px;
    margin: 0 auto;
    padding: 22px 28px 56px;
}

.prep-check {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}

.check-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 28px;
    padding: 0 13px;
    border-radius: 999px;
    border: 1px solid var(--c-line-strong, #d8c9ad);
    background: var(--c-surface, #fffdf8);
    color: var(--c-ink-2, #5a554e);
    font-size: 12px;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
}

.check-pill:hover {
    border-color: var(--c-brand, #c6a15b);
    background: var(--c-brand-bg, #f5eddd);
    color: var(--c-brand-text, #8a6424);
}

.check-pill em {
    font-style: normal;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    color: var(--c-brand-text, #8a6424);
    font-variant-numeric: tabular-nums;
}

.check-pill--calm {
    cursor: default;
    border-color: #cdddc4;
    background: #eef4ea;
    color: #4e6b43;
}

.check-pill--calm:hover {
    border-color: #cdddc4;
    background: #eef4ea;
    color: #4e6b43;
}

@media (max-width: 1180px) {
    .prep-top {
        grid-template-columns: minmax(0, 1fr) auto;
        row-gap: 10px;
        padding: 12px 20px;
    }

    .prep-tabs {
        grid-column: 1 / -1;
        grid-row: 2;
        justify-content: flex-start;
        overflow-x: auto;
        padding-bottom: 2px;
    }

    .prep-main {
        padding: 18px 20px 48px;
    }
}

@media (max-width: 640px) {
    .prep-top {
        grid-template-columns: minmax(0, 1fr);
    }

    .prep-top__actions {
        grid-row: 3;
    }

    .prep-tabs {
        grid-row: 2;
    }
}
</style>
