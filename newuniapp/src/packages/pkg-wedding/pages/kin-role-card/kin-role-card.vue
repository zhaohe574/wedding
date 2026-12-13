<template>
    <page-shell :title="pageTitle" bg="page" :show-back="true">
        <view class="page" :class="{ 'is-large': largeActive }">
            <view v-if="loading" class="state">
                <view class="sk sk--hero" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="errorText && !card" class="state state--center">
                <text class="state__title">任务卡暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn press-spring" @tap="load()">
                    <text class="state__btn-t">重新加载</text>
                </view>
            </view>

            <template v-else-if="card">
                <!-- 婚礼头卡 -->
                <view class="hero">
                    <view class="hero__top">
                        <text class="hero__role">{{ card.role_label }}</text>
                        <view class="hero__ops">
                            <button class="op op--share press-spring" open-type="share">
                                <tn-icon name="share" :size="20" />
                                <text class="op__t">转发</text>
                            </button>
                            <view class="op press-spring" @tap="refresh">
                                <tn-icon name="clock" :size="20" />
                                <text class="op__t">{{ refreshing ? '同步中' : '刷新' }}</text>
                            </view>
                            <view
                                v-if="isParents"
                                class="op op--gold press-spring"
                                @tap="isLargeFont = !isLargeFont"
                            >
                                <text class="op__t">{{ isLargeFont ? '标准字' : '超大字' }}</text>
                            </view>
                        </view>
                    </view>

                    <view class="hero__names">
                        <text class="hero__name">{{ card.wedding_header.groom_name || '新郎' }}</text>
                        <text class="hero__amp">&</text>
                        <text class="hero__name">{{ card.wedding_header.bride_name || '新娘' }}</text>
                    </view>
                    <text class="hero__meta t-num">{{ dateText }}</text>
                    <text v-if="card.wedding_header.venue_name" class="hero__venue">{{
                        card.wedding_header.venue_name
                    }}</text>
                </view>

                <!-- 视角切换 -->
                <view class="sides">
                    <view
                        v-for="opt in SIDE_OPTIONS"
                        :key="opt.value"
                        class="side-pill"
                        :class="{ 'is-on': side === opt.value }"
                        @tap="changeSide(opt.value)"
                    >
                        <text class="side-pill__t">{{ opt.label }}</text>
                    </view>
                </view>

                <!-- 顺延实时横幅 -->
                <view v-if="activeDelayMin !== 0" class="delay-banner">
                    <tn-icon name="tips" :size="26" />
                    <text class="delay-banner__t">
                        现场时刻已{{ activeDelayMin > 0 ? '顺延 +' : '提前 ' }}{{ Math.abs(activeDelayMin) }} 分钟 ·
                        以下均为最新时刻
                    </text>
                </view>

                <!-- 聚焦卡：接下来这一步（父母/伴娘/总管） -->
                <view v-if="role !== 'car_captain' && nextNode" class="next-card">
                    <text class="next-card__eyebrow">接下来这一步</text>
                    <view class="next-card__row">
                        <text class="next-card__time t-num">{{ nextNode.effective_time }}</text>
                        <text class="next-card__title">{{ nextNode.title }}</text>
                    </view>
                    <text v-if="nodeLocation(nextNode)" class="next-card__loc">{{
                        nodeLocation(nextNode)
                    }}</text>
                    <text v-if="roleTip(nextNode)" class="next-card__tip">{{ roleTip(nextNode) }}</text>
                    <view class="next-card__ops">
                        <view
                            v-if="nodeContact(nextNode)"
                            class="next-card__btn press-spring"
                            @tap="callNodeContact(nextNode)"
                        >
                            <tn-icon name="phone" :size="24" />
                            <text class="next-card__btn-t">致电 {{ nodeContactName(nextNode) }}</text>
                        </view>
                        <view
                            v-if="nextNode.address || nextNode.latitude"
                            class="next-card__btn next-card__btn--ghost press-spring"
                            @tap="openNodeMap(nextNode)"
                        >
                            <tn-icon name="location" :size="24" />
                            <text class="next-card__btn-t next-card__btn-t--ghost">导航</text>
                        </view>
                    </view>
                </view>

                <!-- ============ 车队长：多站点一键导航 ============ -->
                <template v-if="role === 'car_captain'">
                    <view class="sec-head">
                        <text class="sec-head__t">车队路线</text>
                        <text class="sec-head__sub t-num">{{ stops.length }} 站</text>
                    </view>

                    <view v-for="group in stopGroups" :key="`stop-${group.offset}`" class="day">
                        <view v-if="showDayHeaders" class="day__head">
                            <text class="day__t">{{ group.label }}</text>
                            <text class="day__n t-num">{{ group.nodes.length }}</text>
                        </view>
                        <view v-for="(stop, idx) in group.nodes" :key="stop.id" class="stop">
                            <view class="stop__idx">
                                <text class="stop__idx-t t-num">{{ idx + 1 }}</text>
                            </view>
                            <view class="stop__body">
                                <view class="stop__row">
                                    <text class="stop__time t-num">{{ stop.effective_time }}</text>
                                    <text class="stop__title">{{ stop.title }}</text>
                                </view>
                                <text v-if="stop.location_name" class="stop__loc">{{
                                    stop.location_name
                                }}</text>
                                <text v-if="stop.address" class="stop__addr">{{ stop.address }}</text>
                            </view>
                            <view class="stop__nav press-spring" @tap="openStop(stop)">
                                <tn-icon name="location" :size="24" />
                                <text class="stop__nav-t">导航</text>
                            </view>
                        </view>
                    </view>

                    <view
                        v-if="butler?.mobile"
                        class="big-call press-spring"
                        @tap="callPhone(butler.mobile)"
                    >
                        <tn-icon name="phone" :size="30" />
                        <text class="big-call__t">直拨婚礼管家 {{ butler.name }}</text>
                    </view>
                </template>

                <!-- ============ 父母 / 伴娘 / 总管：个人时间线 ============ -->
                <template v-else>
                    <view class="sec-head">
                        <text class="sec-head__t">我的全天安排</text>
                        <text class="sec-head__sub t-num">{{ nodes.length }} 项</text>
                    </view>

                    <view v-for="group in nodeGroups" :key="`node-${group.offset}`" class="day">
                        <view v-if="showDayHeaders" class="day__head">
                            <text class="day__t">{{ group.label }}</text>
                            <text class="day__n t-num">{{ group.nodes.length }}</text>
                        </view>
                        <view
                            v-for="node in group.nodes"
                            :key="node.id"
                            class="node"
                            :class="{ 'is-done': node.is_done === 1 }"
                        >
                            <view class="node__time">
                                <text class="node__eff t-num">{{ node.effective_time }}</text>
                                <text v-if="node.delay_offset_min !== 0" class="node__base t-num"
                                    >原 {{ node.base_time }}</text
                                >
                            </view>
                            <view class="node__body">
                                <view class="node__row">
                                    <text class="node__title">{{ node.title }}</text>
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
                                    <text v-if="delayText(node)" class="node__delay">{{
                                        delayText(node)
                                    }}</text>
                                </view>
                                <text v-if="nodeLocation(node)" class="node__loc">{{
                                    nodeLocation(node)
                                }}</text>
                                <text v-if="roleTip(node)" class="node__tip">{{ roleTip(node) }}</text>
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
                                <view
                                    v-if="nodeContact(node)"
                                    class="node__call press-spring"
                                    @tap="callNodeContact(node)"
                                >
                                    <tn-icon name="phone" :size="20" />
                                    <text class="node__call-t">联系 {{ nodeContactName(node) }}</text>
                                </view>
                            </view>
                            <text v-if="node.is_done === 1" class="node__done">已过</text>
                        </view>
                    </view>
                </template>

                <!-- 铁三角应急直拨 -->
                <view v-if="card.crew_contacts.length" class="crew">
                    <view class="sec-head">
                        <text class="sec-head__t">铁三角应急直拨</text>
                    </view>
                    <view class="crew__list">
                        <view
                            v-for="member in card.crew_contacts"
                            :key="member.role + member.name"
                            class="crew__row press-spring"
                            @tap="callPhone(member.mobile)"
                        >
                            <view class="crew__info">
                                <text class="crew__role">{{ member.role_label }}</text>
                                <text class="crew__name">{{ member.name || '待定' }}</text>
                            </view>
                            <view v-if="member.mobile" class="crew__btn">
                                <tn-icon name="phone" :size="24" />
                                <text class="crew__btn-t">拨号</text>
                            </view>
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { onHide, onLoad, onShareAppMessage, onShow, onUnload } from '@dcloudio/uni-app'
import { WEDDING_KIN_ROLE_LABEL } from '@shared/contracts'
import type { WeddingKinRole } from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import { formatWeddingDayLabel } from '@shared/utils/wedding-day'
import { getWeddingKinCard } from '@/api/wedding-workspace'
import type {
    WeddingKinCard,
    WeddingKinCardNode,
    WeddingKinCrewContact,
    WeddingKinNavigationStop
} from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'
import { buildWeddingSharePayload } from '@/utils/wedding-share'

const KIN_ROLES: WeddingKinRole[] = ['parents', 'car_captain', 'bridesmaid', 'chief']

type KinSide = 'all' | 'groom' | 'bride'

const SIDE_OPTIONS: Array<{ value: KinSide; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: '男方' },
    { value: 'bride', label: '女方' }
]

const token = ref('')
const role = ref<WeddingKinRole>('parents')
const side = ref<KinSide>('all')
const loading = ref(true)
const refreshing = ref(false)
const errorText = ref('')
const card = ref<WeddingKinCard | null>(null)
const isLargeFont = ref(false)
let autoTimer: ReturnType<typeof setInterval> | null = null

const isParents = computed(() => role.value === 'parents')
const largeActive = computed(() => isParents.value && isLargeFont.value)
const pageTitle = computed(
    () => `${card.value?.role_label || WEDDING_KIN_ROLE_LABEL[role.value] || '亲友'}任务卡`
)

const nodes = computed<WeddingKinCardNode[]>(() => card.value?.nodes || [])
const stops = computed<WeddingKinNavigationStop[]>(() => card.value?.navigation_stops || [])
const serviceDate = computed(() => String(card.value?.wedding_header?.service_date || ''))

interface DayGroup<T> {
    offset: number
    label: string
    nodes: T[]
}

function groupByDay<T extends { day_offset?: number }>(list: T[]): DayGroup<T>[] {
    const map = new Map<number, T[]>()
    for (const item of list) {
        const offset = Number(item.day_offset || 0)
        if (!map.has(offset)) map.set(offset, [])
        map.get(offset)!.push(item)
    }
    return Array.from(map.entries())
        .sort((a, b) => a[0] - b[0])
        .map(([offset, groupNodes]) => ({
            offset,
            label: formatWeddingDayLabel(serviceDate.value, offset),
            nodes: groupNodes
        }))
}

const nodeGroups = computed(() => groupByDay(nodes.value))
const stopGroups = computed(() => groupByDay(stops.value))
const showDayHeaders = computed(
    () =>
        nodes.value.some((node) => Number(node.day_offset || 0) !== 0) ||
        stops.value.some((stop) => Number(stop.day_offset || 0) !== 0)
)

const nextNode = computed(() => nodes.value.find((n) => n.is_done !== 1) || null)
const activeDelayMin = computed(() => {
    const target = nodes.value.find((n) => n.is_done !== 1 && Number(n.delay_offset_min || 0) !== 0)
    return target ? Number(target.delay_offset_min || 0) : 0
})

const butler = computed<WeddingKinCrewContact | null>(
    () => card.value?.crew_contacts.find((m) => m.role === 'butler') || null
)

const dateText = computed(() => {
    const d = parseDateValue(card.value?.wedding_header.service_date)
    if (!d) return '婚期待定'
    const week = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][d.getDay()]
    return `${formatDate(d, 'YYYY.MM.DD')} ${week}`
})

function delayText(node: WeddingKinCardNode) {
    const off = Number(node.delay_offset_min || 0)
    if (off === 0) return ''
    return off > 0 ? `+${off}分` : `${off}分`
}

function roleTip(node: WeddingKinCardNode) {
    return String(node.role_tip || '').trim()
}

function nodeLocation(node: WeddingKinCardNode) {
    return [node.location_name, node.address].filter(Boolean).join(' · ')
}

function nodeContact(node: WeddingKinCardNode) {
    return (node.contacts || []).find((c) => String(c.mobile || '').trim()) || null
}

function nodeContactName(node: WeddingKinCardNode) {
    return nodeContact(node)?.name || '现场联系人'
}

function callNodeContact(node: WeddingKinCardNode) {
    callPhone(nodeContact(node)?.mobile || '')
}

function callPhone(mobile: string) {
    const num = String(mobile || '').trim()
    if (!num) {
        toast.info('暂无联系电话')
        return
    }
    uni.makePhoneCall({ phoneNumber: num })
}

function openMap(latVal: any, lngVal: any, name: string, address: string) {
    const lat = Number(latVal)
    const lng = Number(lngVal)
    if (Number.isFinite(lat) && Number.isFinite(lng) && lat !== 0 && lng !== 0) {
        uni.openLocation({ latitude: lat, longitude: lng, name, address, scale: 16 })
        return
    }
    const text = String(address || name || '').trim()
    if (!text) {
        toast.info('暂无地址')
        return
    }
    uni.setClipboardData({ data: text, success: () => toast.success('地址已复制') })
}

function openStop(stop: WeddingKinNavigationStop) {
    openMap(stop.latitude, stop.longitude, stop.location_name || stop.title, stop.address || '')
}

function openNodeMap(node: WeddingKinCardNode) {
    openMap(node.latitude, node.longitude, node.location_name || node.title, node.address || '')
}

async function load(showLoading = true) {
    if (!token.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    if (showLoading) loading.value = true
    try {
        card.value = await getWeddingKinCard({ token: token.value, role: role.value, side: side.value })
        if (card.value?.large_font_mode && isParents.value && showLoading) isLargeFont.value = true
        errorText.value = ''
    } catch (err: any) {
        if (showLoading) errorText.value = String(err?.message || '加载失败')
    } finally {
        loading.value = false
    }
}

function changeSide(next: KinSide) {
    if (side.value === next) return
    side.value = next
    void load(false)
}

async function refresh() {
    if (refreshing.value) return
    refreshing.value = true
    try {
        await load(false)
        if (card.value) toast.success('已同步最新时刻')
    } finally {
        refreshing.value = false
    }
}

function startAutoSync() {
    stopAutoSync()
    autoTimer = setInterval(() => {
        if (!refreshing.value) void load(false)
    }, 15000)
}

function stopAutoSync() {
    if (autoTimer) {
        clearInterval(autoTimer)
        autoTimer = null
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    const raw = String(options?.role || '').trim() as WeddingKinRole
    role.value = KIN_ROLES.includes(raw) ? raw : 'parents'
    const rawSide = String(options?.side || '').trim()
    side.value = rawSide === 'groom' || rawSide === 'bride' ? rawSide : 'all'
    isLargeFont.value = role.value === 'parents'
    void load()
})

onShow(() => {
    if (token.value) startAutoSync()
})

onHide(() => stopAutoSync())
onUnload(() => stopAutoSync())

onShareAppMessage(() =>
    buildWeddingSharePayload('kin_card', {
        token: token.value,
        groomName: card.value?.wedding_header?.groom_name,
        brideName: card.value?.wedding_header?.bride_name,
        kinRole: role.value,
        kinSide: side.value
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

.sk--hero {
    height: 240rpx;
}

.sk--card {
    height: 280rpx;
}

.hero {
    padding: var(--sp-4);
    border-radius: var(--r-xl);
    background: linear-gradient(180deg, var(--c-hero-bg) 0%, var(--c-surface) 100%);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.hero__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.hero__role {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
}

.hero__ops {
    display: flex;
    gap: var(--sp-1);
}

.op {
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    color: var(--c-ink-2);
}

.op--gold {
    background: var(--c-action-bg);
    color: var(--c-action-fg);
}

.op--share {
    margin: 0;
    line-height: var(--lh-none);

    &::after {
        border: none;
    }
}

.op__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
}

.hero__names {
    margin-top: var(--sp-1);
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
}

.hero__name {
    font-size: var(--fs-42);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.hero__amp {
    font-family: var(--font-serif);
    font-size: var(--fs-xl);
    color: var(--c-brand-text);
}

.hero__meta {
    font-size: var(--fs-md);
    color: var(--c-ink-2);
}

.hero__venue {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.sides {
    display: flex;
    gap: var(--sp-1);
}

.side-pill {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    border: 1rpx solid var(--c-line);
}

.side-pill.is-on {
    background: var(--c-brand-bg);
    border-color: var(--c-brand-bg);
}

.side-pill__t {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.side-pill.is-on .side-pill__t {
    color: var(--c-brand-text);
    font-weight: var(--fw-semibold);
}

.day {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.day__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    padding: var(--sp-1) 4rpx 0;
}

.day__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
}

.day__n {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.delay-banner {
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-warning-bg);
    border: 1rpx solid var(--c-warning-border);
    color: var(--c-warning);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.delay-banner__t {
    flex: 1;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    line-height: var(--lh-tight);
}

.next-card {
    padding: var(--sp-4);
    border-radius: var(--r-xl);
    background: linear-gradient(135deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.next-card__eyebrow {
    font-size: var(--fs-xs);
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.next-card__row {
    display: flex;
    align-items: baseline;
    gap: var(--sp-3);
}

.next-card__time {
    font-size: var(--fs-52);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    line-height: var(--lh-none);
}

.next-card__title {
    flex: 1;
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.next-card__loc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.next-card__tip {
    font-size: var(--fs-md);
    color: var(--c-stage-gold-soft);
    line-height: var(--lh-body);
}

.next-card__ops {
    margin-top: var(--sp-1);
    display: flex;
    gap: var(--sp-2);
}

.next-card__btn {
    flex: 1;
    height: 84rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
}

.next-card__btn--ghost {
    flex: 0.6;
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
}

.next-card__btn-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
}

.next-card__btn-t--ghost {
    color: var(--c-stage-ink);
}

.sec-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    padding-top: var(--sp-1);
}

.sec-head__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.sec-head__sub {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.stop,
.node {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    align-items: flex-start;
    gap: var(--sp-3);
}

.node.is-done {
    opacity: 0.52;
}

.stop__idx {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.stop__idx-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
}

.stop__body,
.node__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.stop__row,
.node__row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.stop__time,
.node__eff {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.stop__title,
.node__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.stop__loc,
.stop__addr,
.node__loc {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
}

.stop__nav {
    flex-shrink: 0;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
    display: flex;
    align-items: center;
    gap: 6rpx;
}

.stop__nav-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
}

.big-call {
    height: 96rpx;
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
}

.big-call__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
}

.node__time {
    width: 112rpx;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
}

.node__base {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
    text-decoration: line-through;
}

.node__delay {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-warning);
    background: var(--c-warning-bg);
}

.node__tip {
    font-size: var(--fs-md);
    color: var(--c-brand-text);
    line-height: var(--lh-body);
}

.node__call {
    align-self: flex-start;
    margin-top: 4rpx;
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
}

.node__call-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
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
    color: var(--c-brand-text);
    background: var(--c-brand-bg);
}

.node__side--bride {
    color: var(--c-danger);
    background: var(--c-danger-bg);
}

.links {
    margin-top: 2rpx;
    display: flex;
    flex-wrap: wrap;
    gap: 6rpx;
}

.link {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    max-width: 100%;
}

.link__dot {
    width: 10rpx;
    height: 10rpx;
    flex-shrink: 0;
    border-radius: var(--r-pill);
    background: var(--c-ink-3);
}

.link__dot.is-ready {
    background: var(--c-success);
}

.link__t {
    font-size: var(--fs-20);
    color: var(--c-ink-2);
}

.link__k {
    font-size: var(--fs-18);
    color: var(--c-ink-3);
}

.crew {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.crew__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.crew__row {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.crew__info {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
}

.crew__role {
    font-size: var(--fs-xs);
    color: var(--c-brand-text);
    font-weight: var(--fw-semibold);
}

.crew__name {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.crew__btn {
    padding: 12rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
}

.crew__btn-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}

/* 父母 1.5x 适老高对比大字模式 */
.page.is-large {
    .next-card__time {
        font-size: var(--fs-number);
    }

    .next-card__title,
    .node__title,
    .node__eff,
    .crew__name {
        font-size: var(--fs-42);
    }

    .next-card__loc,
    .next-card__tip,
    .node__loc,
    .node__tip,
    .delay-banner__t,
    .sec-head__t {
        font-size: var(--fs-lg);
    }

    .node__time {
        width: 140rpx;
    }

    .crew__btn {
        padding: var(--sp-2) var(--sp-4);
    }

    .crew__btn-t,
    .node__call-t {
        font-size: var(--fs-md);
    }

    .link__t {
        font-size: var(--fs-md);
    }

    .link__k,
    .node__side {
        font-size: var(--fs-22);
    }

    .side-pill__t,
    .day__t {
        font-size: var(--fs-md);
    }
}
</style>
