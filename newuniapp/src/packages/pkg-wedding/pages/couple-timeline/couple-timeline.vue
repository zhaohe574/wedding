<template>
    <page-shell title="全天时间轴" bg="page" :show-back="true">
        <view class="page">
            <view v-if="loading" class="state">
                <view class="sk sk--bar" />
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
                <view class="toolbar">
                    <text class="toolbar__progress t-num">{{ doneCount }}/{{ totalCount }}</text>
                    <view class="toolbar__right">
                        <pc-prep-guide-sheet
                            compact
                            :pc-url="timeline?.pc_prep_url"
                            :pc-path="timeline?.pc_prep_path"
                            tab="timeline"
                        />
                        <button class="share-btn press-spring" open-type="share">
                            <tn-icon name="share" :size="20" />
                            <text class="share-btn__t">转发</text>
                        </button>
                        <view class="add-btn press-spring" @tap="openCreate">
                            <tn-icon name="add" :size="20" />
                            <text class="add-btn__t">新增</text>
                        </view>
                    </view>
                </view>

                <view class="sides">
                    <view
                        v-for="opt in SIDE_OPTIONS"
                        :key="opt.value"
                        class="side-pill"
                        :class="{ 'is-on': sideFilter === opt.value }"
                        @tap="sideFilter = opt.value"
                    >
                        <text class="side-pill__t">{{ opt.label }}</text>
                    </view>
                </view>

                <view v-if="isMissingAddressOnly" class="filterbar">
                    <text class="filterbar__t">仅看缺地点 / 地址</text>
                    <view class="filterbar__x press-spring" @tap="clearQuickFilter">
                        <tn-icon name="close" :size="18" />
                    </view>
                </view>

                <view v-if="delayMin !== 0" class="delay">
                    <text class="delay__t">
                        现场时刻已{{ delayMin > 0 ? '顺延 +' : '提前 ' }}{{ Math.abs(delayMin) }} 分钟
                    </text>
                </view>

                <view v-if="!nodes.length" class="empty">
                    <view class="empty__ic">
                        <tn-icon name="clock" :size="44" />
                    </view>
                    <text class="empty__t">还没有全天节点</text>
                    <view class="save save--inline press-spring" @tap="openCreate">
                        <text class="save__t">+ 新增首个节点</text>
                    </view>
                </view>

                <view v-else-if="!dayGroups.length" class="empty">
                    <text class="empty__t">当前筛选无节点</text>
                </view>

                <view v-for="group in dayGroups" :key="group.offset" class="day">
                    <view v-if="showDayHeaders" class="day__head">
                        <text class="day__t">{{ group.label }}</text>
                        <text class="day__n t-num">{{ group.nodes.length }}</text>
                    </view>

                    <view
                        v-for="node in group.nodes"
                        :key="node.id"
                        class="node"
                        :class="{ 'is-done': node.is_done === 1 }"
                        @tap="onNodeTap(node)"
                    >
                        <view class="node__time">
                            <text class="node__eff t-num">{{ node.effective_time }}</text>
                            <text v-if="node.delay_offset_min !== 0" class="node__base t-num"
                                >原 {{ node.base_time }}</text
                            >
                        </view>
                        <view class="node__body">
                            <view class="node__row">
                                <text class="node__stage">{{ moduleLabel(node.module_key) }}</text>
                                <text
                                    v-if="node.party_side === 'groom'"
                                    class="node__side node__side--groom"
                                    >男方</text
                                >
                                <text
                                    v-else-if="node.party_side === 'bride'"
                                    class="node__side node__side--bride"
                                    >女方</text
                                >
                                <text v-if="node.is_done === 1" class="node__done">已完成</text>
                            </view>
                            <text class="node__title">{{ node.title }}</text>
                            <text v-if="locationLine(node)" class="node__loc">{{
                                locationLine(node)
                            }}</text>
                            <view v-if="node.contacts && node.contacts.length" class="contacts">
                                <view
                                    v-for="(contact, idx) in node.contacts"
                                    :key="`${contact.name}-${idx}`"
                                    class="contact press-spring"
                                    @tap.stop="callContact(contact.mobile)"
                                >
                                    <tn-icon name="phone" :size="16" />
                                    <text class="contact__t ellipsis">{{ contact.name }}</text>
                                </view>
                            </view>
                            <view
                                v-if="node.linked_materials && node.linked_materials.length"
                                class="links"
                            >
                                <view
                                    v-for="mat in node.linked_materials"
                                    :key="mat.id"
                                    class="link"
                                >
                                    <view
                                        class="link__dot"
                                        :class="{ 'is-ready': mat.prepare_status === 'ready' }"
                                    />
                                    <text class="link__t">{{ mat.item_name }}</text>
                                    <text v-if="mat.keeper_name" class="link__k"
                                        >· {{ mat.keeper_name }}</text
                                    >
                                </view>
                            </view>
                        </view>
                        <view
                            v-if="node.is_done === 0"
                            class="node__edit press-spring"
                            @tap.stop="openEdit(node)"
                        >
                            <tn-icon name="edit" :size="22" />
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <snap-sheet v-model="editorOpen" :title="editingId ? '编辑节点' : '新增节点'" initial-snap="half">
            <view class="sheet-box">
                <view class="date-row">
                    <scroll-view class="pills date-row__pills" scroll-x :show-scrollbar="false">
                        <view class="pills__row">
                            <view
                                v-for="preset in WEDDING_DAY_PRESETS"
                                :key="preset.value"
                                class="pill"
                                :class="{ 'is-on': form.day_offset === preset.value }"
                                @tap="form.day_offset = preset.value"
                            >
                                <text class="pill__t">{{ preset.label }}</text>
                            </view>
                        </view>
                    </scroll-view>
                    <picker mode="date" :value="formDateString" @change="onDatePick">
                        <view class="date-picker press-spring">
                            <text class="date-picker__t t-num">{{ formDateString }}</text>
                        </view>
                    </picker>
                </view>

                <view class="sides sides--editor">
                    <view
                        v-for="opt in PARTY_SIDE_OPTIONS"
                        :key="opt.value"
                        class="side-pill"
                        :class="{ 'is-on': form.party_side === opt.value }"
                        @tap="form.party_side = opt.value"
                    >
                        <text class="side-pill__t">{{ opt.label }}</text>
                    </view>
                </view>

                <picker mode="time" :value="form.base_time" @change="onTimeChange">
                    <view class="picker">
                        <text class="field__label">基准时间</text>
                        <text class="picker__value t-num">{{ form.base_time }}</text>
                    </view>
                </picker>

                <scroll-view class="pills" scroll-x :show-scrollbar="false">
                    <view class="pills__row">
                        <view
                            v-for="opt in stageOptions"
                            :key="opt.value"
                            class="pill"
                            :class="{ 'is-on': form.module_key === opt.value }"
                            @tap="form.module_key = opt.value"
                        >
                            <text class="pill__t">{{ opt.label }}</text>
                        </view>
                    </view>
                </scroll-view>

                <view class="field">
                    <text class="field__label">节点标题</text>
                    <input
                        v-model="form.title"
                        class="field__input"
                        maxlength="40"
                        placeholder="如 接亲车队出发"
                        placeholder-class="ph"
                    />
                </view>

                <view class="field">
                    <view class="field__head">
                        <text class="field__label">地点名称</text>
                        <view class="map-btn press-spring" @tap="pickLocation">
                            <tn-icon name="location" :size="20" />
                            <text class="map-btn__t">选点</text>
                        </view>
                    </view>
                    <input
                        v-model="form.location_name"
                        class="field__input"
                        maxlength="40"
                        placeholder="选填"
                        placeholder-class="ph"
                    />
                </view>

                <view class="field">
                    <text class="field__label">详细地址</text>
                    <input
                        v-model="form.address"
                        class="field__input"
                        maxlength="100"
                        placeholder="选填"
                        placeholder-class="ph"
                    />
                </view>

                <view class="field">
                    <view class="field__head">
                        <text class="field__label">现场联系人</text>
                        <view
                            v-if="form.contacts.length < 3"
                            class="field__add press-spring"
                            @tap="addContact"
                        >
                            <text class="field__add-t">+ 添加联系人</text>
                        </view>
                    </view>

                    <view v-for="(contact, idx) in form.contacts" :key="idx" class="contact-row">
                        <input
                            v-model="contact.name"
                            class="contact-row__input"
                            maxlength="20"
                            placeholder="姓名"
                            placeholder-class="ph"
                        />
                        <input
                            v-model="contact.mobile"
                            class="contact-row__input contact-row__input--num t-num"
                            type="number"
                            maxlength="11"
                            placeholder="手机号"
                            placeholder-class="ph"
                        />
                        <view class="contact-row__del press-spring" @tap="removeContact(idx)">
                            <tn-icon name="delete" :size="22" />
                        </view>
                    </view>
                </view>

                <view class="sheet-ops">
                    <view
                        v-if="editingId"
                        class="del-btn press-spring"
                        @tap="confirmDelete"
                    >
                        <text class="del-btn__t">删除</text>
                    </view>
                    <view class="save press-spring" :class="{ 'is-busy': saving }" @tap="saveNode">
                        <text class="save__t">{{ saving ? '保存中…' : '保存节点' }}</text>
                    </view>
                </view>
            </view>
        </snap-sheet>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import type { WeddingCoupleTimelineNodeDto, WeddingPartySide } from '@shared/contracts'
import {
    WEDDING_DAY_PRESETS,
    WEDDING_PARTY_SIDE_LABEL,
    dateStringToDayOffset,
    dayOffsetToDateString,
    formatWeddingDayLabel,
    matchesPartySide
} from '@shared/utils/wedding-day'
import {
    coupleDeleteWeddingTimelineNode,
    coupleSaveWeddingTimelineNode,
    getWeddingCoupleTimeline
} from '@/api/wedding-workspace'
import type { WeddingCoupleTimelineResult } from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload, extractWeddingTokenFromUrl } from '@/utils/wedding-share'
import PcPrepGuideSheet from '../../components/pc-prep-guide-sheet.vue'

const STAGE_OPTIONS = [
    { value: 'pickup_home', label: '接亲出发与回家' },
    { value: 'first_look', label: '初见' },
    { value: 'tea_ceremony', label: '敬茶改口' },
    { value: 'rehearsal', label: '仪式彩排' },
    { value: 'banquet', label: '婚宴开席' },
    { value: 'custom', label: '自定义' }
]

type SideFilter = 'all' | 'groom' | 'bride'

const SIDE_OPTIONS: Array<{ value: SideFilter; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: WEDDING_PARTY_SIDE_LABEL.groom },
    { value: 'bride', label: WEDDING_PARTY_SIDE_LABEL.bride }
]

const PARTY_SIDE_OPTIONS: Array<{ value: WeddingPartySide; label: string }> = [
    { value: 'both', label: WEDDING_PARTY_SIDE_LABEL.both },
    { value: 'groom', label: WEDDING_PARTY_SIDE_LABEL.groom },
    { value: 'bride', label: WEDDING_PARTY_SIDE_LABEL.bride }
]

const DAY_OFFSET_MIN = -30
const DAY_OFFSET_MAX = 7

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const loaded = ref(false)
const errorText = ref('')
const timeline = ref<WeddingCoupleTimelineResult | null>(null)
const moduleOptions = ref<Array<{ value: string; label: string }>>([])
const sideFilter = ref<SideFilter>('all')
const quickFilter = ref('')

const editorOpen = ref(false)
const saving = ref(false)
const editingId = ref(0)
const form = reactive({
    day_offset: 0,
    party_side: 'both' as WeddingPartySide,
    base_time: '09:00',
    module_key: 'custom',
    title: '',
    location_name: '',
    address: '',
    latitude: null as number | null,
    longitude: null as number | null,
    contacts: [] as Array<{ name: string; mobile: string }>
})

const stageOptions = STAGE_OPTIONS
const nodes = computed<WeddingCoupleTimelineNodeDto[]>(() => timeline.value?.nodes || [])
const doneCount = computed(() => Number(timeline.value?.summary?.done_count || 0))
const totalCount = computed(() => Number(timeline.value?.summary?.total || 0))
const delayMin = computed(() => Number(timeline.value?.summary?.active_delay_min || 0))
const serviceDate = computed(() => String(timeline.value?.wedding_header?.service_date || ''))
const formDateString = computed(() => dayOffsetToDateString(serviceDate.value, form.day_offset))
const isMissingAddressOnly = computed(() => quickFilter.value === 'missing_address')
const showDayHeaders = computed(() => nodes.value.some((node) => Number(node.day_offset || 0) !== 0))
const shareToken = computed(
    () =>
        token.value ||
        String(timeline.value?.couple_share_token || '').trim() ||
        extractWeddingTokenFromUrl(timeline.value?.pc_prep_url)
)

const dayGroups = computed(() => {
    const map = new Map<number, WeddingCoupleTimelineNodeDto[]>()
    for (const node of nodes.value) {
        if (!matchesPartySide(node.party_side, sideFilter.value)) continue
        if (isMissingAddressOnly.value && hasLocation(node)) continue
        const offset = Number(node.day_offset || 0)
        if (!map.has(offset)) map.set(offset, [])
        map.get(offset)!.push(node)
    }
    return Array.from(map.entries())
        .sort((a, b) => a[0] - b[0])
        .map(([offset, groupNodes]) => ({
            offset,
            label: formatWeddingDayLabel(serviceDate.value, offset),
            nodes: groupNodes
        }))
})

function authParams() {
    const p: { token?: string; order_id?: number } = {}
    if (token.value) p.token = token.value
    if (orderId.value) p.order_id = orderId.value
    return p
}

function moduleLabel(key: string) {
    const options = moduleOptions.value.length ? moduleOptions.value : STAGE_OPTIONS
    return options.find((opt) => opt.value === key)?.label || '自定义'
}

function locationLine(node: WeddingCoupleTimelineNodeDto) {
    return [node.location_name, node.address].filter(Boolean).join(' · ')
}

function hasLocation(node: WeddingCoupleTimelineNodeDto) {
    return Boolean(String(node.location_name || '').trim() || String(node.address || '').trim())
}

function clearQuickFilter() {
    quickFilter.value = ''
}

function onDatePick(e: any) {
    const picked = String(e?.detail?.value || '').trim()
    if (!picked) return
    const offset = dateStringToDayOffset(serviceDate.value, picked)
    form.day_offset = Math.max(DAY_OFFSET_MIN, Math.min(DAY_OFFSET_MAX, offset))
}

function pickLocation() {
    uni.chooseLocation({
        success: (res: any) => {
            const name = String(res?.name || '').trim()
            const address = String(res?.address || '').trim()
            if (name) form.location_name = name
            if (address) form.address = address
            form.latitude = typeof res?.latitude === 'number' ? res.latitude : null
            form.longitude = typeof res?.longitude === 'number' ? res.longitude : null
            toast.success('已填入地图位置')
        },
        fail: (err: any) => {
            const message = String(err?.errMsg || '')
            if (!/cancel/i.test(message)) toast.info('可手动填写地点')
        }
    })
}

function callContact(mobile?: string) {
    const phone = String(mobile || '').trim()
    if (!phone) return
    uni.makePhoneCall({ phoneNumber: phone })
}

async function load() {
    loading.value = true
    errorText.value = ''
    try {
        const res = await getWeddingCoupleTimeline(authParams())
        timeline.value = res
        moduleOptions.value = res.module_options || []
        loaded.value = true
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败')
    } finally {
        loading.value = false
    }
}

function resetForm() {
    form.day_offset = 0
    form.party_side = 'both'
    form.base_time = '09:00'
    form.module_key = 'custom'
    form.title = ''
    form.location_name = ''
    form.address = ''
    form.latitude = null
    form.longitude = null
    form.contacts = []
}

function openCreate() {
    resetForm()
    editingId.value = 0
    editorOpen.value = true
}

function openEdit(node: WeddingCoupleTimelineNodeDto) {
    if (node.is_done === 1) return
    editingId.value = node.id
    form.day_offset = Number(node.day_offset || 0)
    form.party_side = (node.party_side || 'both') as WeddingPartySide
    form.base_time = node.base_time || '09:00'
    form.module_key = String(node.module_key || 'custom')
    form.title = node.title || ''
    form.location_name = node.location_name || ''
    form.address = node.address || ''
    form.latitude = typeof node.latitude === 'number' ? node.latitude : null
    form.longitude = typeof node.longitude === 'number' ? node.longitude : null
    form.contacts = (node.contacts || []).map((c) => ({
        name: String(c.name || ''),
        mobile: String(c.mobile || '')
    }))
    editorOpen.value = true
}

function onNodeTap(node: WeddingCoupleTimelineNodeDto) {
    if (node.is_done === 1) return
    openEdit(node)
}

function onTimeChange(e: any) {
    form.base_time = String(e?.detail?.value || form.base_time)
}

function addContact() {
    if (form.contacts.length >= 3) return
    form.contacts.push({ name: '', mobile: '' })
}

function removeContact(idx: number) {
    form.contacts.splice(idx, 1)
}

async function saveNode() {
    if (saving.value) return
    const title = form.title.trim()
    if (!title) {
        toast.info('请填写节点标题')
        return
    }
    const contacts = form.contacts
        .map((c) => ({ name: c.name.trim(), mobile: c.mobile.trim() }))
        .filter((c) => c.name)
    saving.value = true
    try {
        const res = await coupleSaveWeddingTimelineNode({
            ...authParams(),
            node_id: editingId.value || undefined,
            module_key: form.module_key,
            day_offset: form.day_offset,
            party_side: form.party_side,
            base_time: form.base_time,
            title,
            location_name: form.location_name.trim(),
            address: form.address.trim(),
            latitude: form.latitude,
            longitude: form.longitude,
            contacts
        })
        timeline.value = res.timeline
        moduleOptions.value = res.timeline?.module_options || moduleOptions.value
        editorOpen.value = false
        haptic('medium')
        toast.success('节点已保存')
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

function confirmDelete() {
    if (!editingId.value) return
    uni.showModal({
        title: '删除节点',
        content: `确认删除「${form.title || '该节点'}」？`,
        confirmText: '删除',
        success: (res) => {
            if (res.confirm) void deleteNode()
        }
    })
}

async function deleteNode() {
    if (!editingId.value || saving.value) return
    saving.value = true
    try {
        const res = await coupleDeleteWeddingTimelineNode({
            ...authParams(),
            node_id: editingId.value
        })
        timeline.value = res.timeline
        editorOpen.value = false
        haptic('medium')
        toast.success('节点已删除')
    } catch (err: any) {
        toast.error(err?.message || '删除失败')
    } finally {
        saving.value = false
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    quickFilter.value = String(options?.filter || '').trim()
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    void load()
})

onShareAppMessage(() =>
    buildWeddingSharePayload('couple_timeline', {
        token: shareToken.value,
        orderId: orderId.value,
        groomName: timeline.value?.wedding_header?.groom_name,
        brideName: timeline.value?.wedding_header?.bride_name
    })
)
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

.sk--bar {
    height: 88rpx;
}

.sk--card {
    height: var(--size-timeline-preview);
}

.toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.toolbar__progress {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.toolbar__right {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.add-btn {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
}

.share-btn {
    margin: 0;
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

.share-btn__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.add-btn__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-action-fg);
}

.delay {
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-warning-bg);
    border: 1rpx solid var(--c-warning-border);
}

.delay__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-warning);
}

.sides {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
}

.sides--editor {
    background: transparent;
    border: none;
    box-shadow: none;
    padding: 0;
}

.side-pill {
    flex: 1;
    height: 60rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}

.side-pill.is-on {
    background: var(--c-active-bg);
}

.side-pill__t {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    font-weight: var(--fw-medium);
}

.side-pill.is-on .side-pill__t {
    color: var(--c-active-fg);
    font-weight: var(--fw-semibold);
}

.filterbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-brand-bg);
    border: 1rpx solid var(--c-primary-border);
}

.filterbar__t {
    font-size: var(--fs-xs);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.filterbar__x {
    width: 48rpx;
    height: 48rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--c-brand-text);
}

.day {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.day__head {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
    padding: 0 4rpx;
}

.day__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-ink-2);
}

.day__n {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.date-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.date-row__pills {
    flex: 1;
    min-width: 0;
}

.date-picker {
    padding: 10rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    border: 1rpx solid var(--c-line);
}

.date-picker__t {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.map-btn {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
}

.map-btn__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    color: var(--c-brand-text);
}

.empty {
    padding: var(--sp-6) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
}

.empty__ic {
    width: 88rpx;
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    display: flex;
    align-items: center;
    justify-content: center;
}

.empty__t {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.node {
    display: flex;
    align-items: flex-start;
    gap: var(--sp-3);
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
}

.node.is-done {
    opacity: 0.62;
}

.node__time {
    width: 112rpx;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.node__eff {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.node__base {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
    text-decoration: line-through;
}

.node__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.node__row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.node__stage {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
}

.node__done {
    font-size: var(--fs-20);
    color: var(--c-success);
}

.node__side {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
}

.node__side--groom {
    color: var(--c-info);
    background: var(--c-info-bg);
}

.node__side--bride {
    color: var(--c-danger);
    background: var(--c-danger-bg);
}

.links {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
    margin-top: 4rpx;
}

.link {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    max-width: 100%;
    padding: 4rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
}

.link__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-warning);
    flex-shrink: 0;
}

.link__dot.is-ready {
    background: var(--c-success);
}

.link__t {
    font-size: var(--fs-20);
    color: var(--c-ink-2);
}

.link__k {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.node__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink);
}

.node__loc {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.contacts {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
    margin-top: 2rpx;
}

.contact {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    max-width: 240rpx;
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    color: var(--c-ink-2);
}

.contact__t {
    font-size: var(--fs-20);
    color: var(--c-ink-2);
}

.node__edit {
    width: 64rpx;
    height: 64rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    color: var(--c-ink-2);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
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

.picker {
    display: flex;
    align-items: center;
    justify-content: space-between;
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
}

.picker__value {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.pills {
    white-space: nowrap;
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

.field {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.field__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.field__label {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    font-weight: var(--fw-medium);
}

.field__add {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
}

.field__add-t {
    font-size: var(--fs-20);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.field__input {
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.contact-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.contact-row__input {
    flex: 1;
    min-width: 0;
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.contact-row__input--num {
    flex: 1.2;
}

.contact-row__del {
    width: 64rpx;
    height: 64rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    color: var(--c-ink-3);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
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

.save {
    flex: 1;
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.save--inline {
    flex: none;
    padding: 0 var(--sp-5);
}

.save.is-busy {
    opacity: 0.5;
}

.save__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-action-fg);
}
</style>
