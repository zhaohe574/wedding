<template>
    <page-shell :title="pageTitle" bg="page" :show-back="true">
        <view class="page" :class="{ 'is-large': largeActive }">
            <!-- 加载 -->
            <view v-if="loading" class="state">
                <view class="state__sk state__sk--hero" />
                <view class="state__sk state__sk--block" />
                <view class="state__sk state__sk--block" />
            </view>

            <!-- 加载失败 -->
            <view v-else-if="errorText && !card" class="state state--center">
                <text class="state__title">任务卡暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn" hover-class="is-pressed" @tap="load">重新加载</view>
            </view>

            <template v-else-if="card">
                <!-- 婚礼头部 -->
                <view class="hero">
                    <text class="hero__eyebrow">WEDDING DAY</text>
                    <view class="hero__names">
                        <text class="hero__name">{{ card.wedding_header.groom_name || '新郎' }}</text>
                        <text class="hero__amp">&</text>
                        <text class="hero__name">{{ card.wedding_header.bride_name || '新娘' }}</text>
                    </view>
                    <text class="hero__date">{{ dateText }}</text>
                    <text v-if="card.wedding_header.venue_name" class="hero__venue">{{
                        card.wedding_header.venue_name
                    }}</text>

                    <view class="hero__ops">
                        <view class="op" hover-class="is-pressed" @tap="refresh">
                            <tn-icon name="clock" :size="22" class="op__ic" />
                            <text class="op__text">{{ refreshing ? '同步中…' : '刷新时间' }}</text>
                        </view>
                        <view
                            v-if="isParents"
                            class="op op--font"
                            hover-class="is-pressed"
                            @tap="isLargeFont = !isLargeFont"
                        >
                            <text class="op__text">{{ isLargeFont ? '标准字' : '超大字' }}</text>
                        </view>
                    </view>
                </view>

                <!-- ============ 车队长：多站点导航 ============ -->
                <template v-if="role === 'car_captain'">
                    <view class="section-head">
                        <text class="section-head__title">多站点导航</text>
                        <text class="section-head__extra">{{ stops.length }} 站</text>
                    </view>

                    <view v-if="!stops.length" class="empty">
                        <text class="empty__text">管家还未排定车队站点</text>
                    </view>

                    <view v-for="(stop, index) in stops" :key="stop.id" class="stop">
                        <view class="stop__index">
                            <text class="stop__index-text">{{ index + 1 }}</text>
                        </view>
                        <view class="stop__body">
                            <view class="stop__time-row">
                                <text class="stop__time">{{ stop.effective_time }}</text>
                                <text class="stop__title">{{ stop.title }}</text>
                            </view>
                            <text v-if="stop.location_name" class="stop__loc">{{
                                stop.location_name
                            }}</text>
                            <text v-if="stop.address" class="stop__addr">{{ stop.address }}</text>
                        </view>
                        <view class="stop__nav" hover-class="is-pressed" @tap="openStop(stop)">
                            <tn-icon name="location" :size="26" />
                            <text class="stop__nav-text">导航</text>
                        </view>
                    </view>

                    <view
                        v-if="butler && butler.mobile"
                        class="big-call"
                        hover-class="is-pressed"
                        @tap="callPhone(butler.mobile)"
                    >
                        <tn-icon name="phone" :size="32" />
                        <text class="big-call__text">直拨管家 {{ butler.name || '' }}</text>
                    </view>
                </template>

                <!-- ============ 父母 / 伴娘 / 总管：时间轴 ============ -->
                <template v-else>
                    <view class="section-head">
                        <text class="section-head__title">我的时间线</text>
                        <text class="section-head__extra">{{ nodes.length }} 个节点</text>
                    </view>

                    <view v-if="!nodes.length" class="empty">
                        <text class="empty__text">管家还未安排需要你参与的节点</text>
                    </view>

                    <view
                        v-for="node in nodes"
                        :key="node.id"
                        class="node"
                        :class="{
                            'is-done': node.is_done === 1,
                            'is-shifted': node.delay_offset_min !== 0
                        }"
                    >
                        <view class="node__time">
                            <text class="node__effective">{{ node.effective_time }}</text>
                            <text
                                v-if="node.delay_offset_min !== 0"
                                class="node__base"
                                >原 {{ node.base_time }}</text
                            >
                        </view>
                        <view class="node__body">
                            <view class="node__title-row">
                                <text class="node__title">{{ node.title }}</text>
                                <text
                                    v-if="delayText(node)"
                                    class="node__delay"
                                    :class="{ 'is-ahead': node.delay_offset_min < 0 }"
                                    >{{ delayText(node) }}</text
                                >
                            </view>
                            <text v-if="nodeLocation(node)" class="node__loc">{{
                                nodeLocation(node)
                            }}</text>
                            <view v-if="roleTip(node)" class="node__tip">
                                <tn-icon name="tips" :size="22" class="node__tip-ic" />
                                <text class="node__tip-text">{{ roleTip(node) }}</text>
                            </view>
                            <view
                                v-if="nodeContact(node)"
                                class="node__call"
                                hover-class="is-pressed"
                                @tap="callNodeContact(node)"
                            >
                                <tn-icon name="phone" :size="22" />
                                <text class="node__call-text"
                                    >联系 {{ nodeContactName(node) }}</text
                                >
                            </view>
                        </view>
                        <text v-if="node.is_done === 1" class="node__done">已结束</text>
                    </view>
                </template>

                <!-- ============ 铁三角应急直拨 ============ -->
                <view v-if="card.crew_contacts.length" class="crew">
                    <view class="section-head section-head--crew">
                        <text class="section-head__title">应急直拨</text>
                        <text class="section-head__extra">铁三角</text>
                    </view>
                    <view class="crew__grid">
                        <view
                            v-for="member in card.crew_contacts"
                            :key="member.role + member.name"
                            class="crew__i"
                        >
                            <text class="crew__role">{{ member.role_label }}</text>
                            <text class="crew__name">{{ member.name || '待定' }}</text>
                            <view
                                v-if="member.mobile"
                                class="crew__call"
                                hover-class="is-pressed"
                                @tap="callPhone(member.mobile)"
                            >
                                <tn-icon name="phone" :size="26" />
                                <text class="crew__call-text">拨号</text>
                            </view>
                            <text v-else class="crew__none">号码待补充</text>
                        </view>
                    </view>
                </view>

                <view class="foot">
                    <text class="foot__text">时间有变以本卡为准，随时点「刷新时间」同步</text>
                </view>
            </template>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
/**
 * 免登录亲友切片任务卡。
 *
 * 同一路由按 role 输出四种体验：父母适老大字、车队长导航、
 * 伴娘 / 总管时间线；所有数据来自脱敏后的 kinCard 接口。
 */
import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { WEDDING_KIN_ROLE_LABEL } from '@shared/contracts'
import type { WeddingKinRole } from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import { getWeddingKinCard } from '@/api/wedding-workspace'
import type {
    WeddingKinCard,
    WeddingKinCardNode,
    WeddingKinCrewContact,
    WeddingKinNavigationStop
} from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'

const KIN_ROLES: WeddingKinRole[] = ['parents', 'car_captain', 'bridesmaid', 'chief']

const token = ref('')
const role = ref<WeddingKinRole>('parents')
const loading = ref(true)
const refreshing = ref(false)
const errorText = ref('')
const card = ref<WeddingKinCard | null>(null)
const isLargeFont = ref(false)

const isParents = computed(() => role.value === 'parents')
const largeActive = computed(() => isParents.value && isLargeFont.value)

const pageTitle = computed(() => {
    const label = card.value?.role_label || WEDDING_KIN_ROLE_LABEL[role.value] || '亲友'
    return `${label}任务卡`
})

const nodes = computed<WeddingKinCardNode[]>(() => card.value?.nodes || [])
const stops = computed<WeddingKinNavigationStop[]>(() => card.value?.navigation_stops || [])

const butler = computed<WeddingKinCrewContact | null>(
    () => card.value?.crew_contacts.find((member) => member.role === 'butler') || null
)

const dateText = computed(() => {
    const date = parseDateValue(card.value?.wedding_header.service_date)
    if (!date) return '婚期待定'
    const week = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][date.getDay()]
    return `${formatDate(date, 'YYYY.MM.DD')} ${week}`
})

function delayText(node: WeddingKinCardNode) {
    const offset = Number(node.delay_offset_min || 0)
    if (offset === 0) return ''
    if (offset > 0) return `顺延 +${offset}分`
    return `提前 ${Math.abs(offset)}分`
}

function roleTip(node: WeddingKinCardNode) {
    return String(node.role_tip || '').trim()
}

function nodeLocation(node: WeddingKinCardNode) {
    return [node.location_name, node.address].filter(Boolean).join(' · ')
}

function nodeContact(node: WeddingKinCardNode) {
    return (node.contacts || []).find((contact) => String(contact.mobile || '').trim()) || null
}

function nodeContactName(node: WeddingKinCardNode) {
    return nodeContact(node)?.name || '现场联系人'
}

function callNodeContact(node: WeddingKinCardNode) {
    callPhone(nodeContact(node)?.mobile || '')
}

function callPhone(mobile: string) {
    const number = String(mobile || '').trim()
    if (!number) {
        toast.info('暂无联系电话')
        return
    }
    uni.makePhoneCall({ phoneNumber: number })
}

function openStop(stop: WeddingKinNavigationStop) {
    const latitude = Number(stop.latitude)
    const longitude = Number(stop.longitude)
    if (Number.isFinite(latitude) && Number.isFinite(longitude) && latitude !== 0 && longitude !== 0) {
        uni.openLocation({
            latitude,
            longitude,
            name: stop.location_name || stop.title,
            address: stop.address || '',
            scale: 16
        })
        return
    }
    const address = String(stop.address || stop.location_name || '').trim()
    if (!address) {
        toast.info('该站点暂无地址信息')
        return
    }
    uni.setClipboardData({
        data: address,
        success: () => toast.info('地址已复制，可粘贴到地图 App 导航')
    })
}

async function load(showLoading = true) {
    if (!token.value) {
        errorText.value = '缺少访问凭证，请从家人分享的卡片进入'
        loading.value = false
        return
    }
    if (showLoading) loading.value = true
    try {
        card.value = await getWeddingKinCard({ token: token.value, role: role.value })
        if (card.value?.large_font_mode && isParents.value) isLargeFont.value = true
        errorText.value = ''
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

async function refresh() {
    if (refreshing.value) return
    refreshing.value = true
    try {
        await load(false)
        if (card.value) toast.success('时间已更新')
    } finally {
        refreshing.value = false
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    const raw = String(options?.role || '').trim() as WeddingKinRole
    role.value = KIN_ROLES.includes(raw) ? raw : 'parents'
    isLargeFont.value = role.value === 'parents'
    load()
})
</script>

<style lang="scss" scoped>
.page {
    padding: var(--sp-3) var(--page-gutter) var(--sp-7);
}

/* ========== 状态 ========== */
.state {
    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 180rpx;
    }

    &__sk {
        border-radius: var(--r-md);
        background: var(--c-surface-2);

        &--hero {
            height: 300rpx;
        }

        &--block {
            height: 220rpx;
            margin-top: var(--sp-3);
        }
    }

    &__title {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 56rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        color: var(--c-ink-inverse);
        font-size: var(--fs-xs);
    }
}

/* ========== 头部 ========== */
.hero {
    padding: var(--sp-5) var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(150deg, var(--c-dark-1) 0%, var(--c-dark-2) 70%, var(--c-dark-3) 100%);
    box-shadow: var(--shadow-card);

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.24em;
        color: var(--c-brand-soft);
    }

    &__names {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 12rpx;
        margin-top: var(--sp-3);
    }

    &__name {
        font-family: var(--font-serif);
        font-size: var(--fs-40);
        color: var(--c-on-dark);
    }

    &__amp {
        font-family: var(--font-serif);
        font-size: var(--fs-26);
        color: var(--c-brand-soft);
    }

    &__date {
        display: block;
        margin-top: var(--sp-2);
        font-size: var(--fs-xs);
        letter-spacing: 0.04em;
        color: var(--c-on-dark-2);
    }

    &__venue {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-on-dark-2);
    }

    &__ops {
        display: flex;
        gap: var(--sp-2);
        margin-top: var(--sp-4);
        padding-top: var(--sp-3);
        border-top: 1rpx solid var(--c-on-dark-fill-3);
    }
}

.op {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 12rpx 24rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid rgba(214, 178, 110, 0.4);
    background: var(--c-on-dark-fill-1);

    &__ic {
        color: var(--c-brand-soft);
    }

    &__text {
        font-size: var(--fs-19);
        color: var(--c-brand-soft);
    }

    &--font {
        border-color: var(--c-on-dark-fill-3);
    }
}

/* ========== 分组标题 ========== */
.section-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin-top: var(--sp-4);
    padding: 0 var(--sp-1);

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__extra {
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }

    &--crew {
        margin-top: 0;
    }
}

/* ========== 车队长站点 ========== */
.stop {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    margin-top: var(--sp-2);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__index {
        flex: none;
        width: 56rpx;
        height: 56rpx;
        border-radius: var(--r-pill);
        background: var(--c-brand-bg);
        border: 1rpx solid var(--c-primary-border);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__index-text {
        font-family: var(--font-serif);
        font-size: var(--fs-25);
        color: var(--c-brand-text);
    }

    &__body {
        flex: 1;
        min-width: 0;
    }

    &__time-row {
        display: flex;
        align-items: baseline;
        gap: 12rpx;
    }

    &__time {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        color: var(--c-ink);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        color: var(--c-ink);
    }

    &__loc {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-20);
        color: var(--c-ink-2);
    }

    &__addr {
        display: block;
        margin-top: 2rpx;
        font-size: var(--fs-18);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__nav {
        flex: none;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 4rpx;
        padding: 12rpx 18rpx;
        border-radius: var(--r-sm);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__nav-text {
        font-size: var(--fs-18);
    }
}

.big-call {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12rpx;
    margin-top: var(--sp-3);
    height: 100rpx;
    border-radius: var(--r-pill);
    background: var(--c-ink);
    color: var(--c-ink-inverse);

    &__text {
        font-size: var(--fs-xs);
        letter-spacing: 0.04em;
    }
}

/* ========== 时间轴节点 ========== */
.node {
    display: flex;
    gap: var(--sp-3);
    margin-top: var(--sp-2);
    padding: var(--sp-4);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &.is-shifted {
        border-color: var(--c-warning-border);
    }

    &.is-done {
        opacity: 0.68;
    }

    &__time {
        flex: none;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        min-width: 118rpx;
    }

    &__effective {
        font-family: var(--font-serif);
        font-size: var(--fs-35);
        color: var(--c-ink);
    }

    &__base {
        margin-top: 4rpx;
        font-size: var(--fs-17);
        color: var(--c-ink-3);
        text-decoration: line-through;
    }

    &__body {
        flex: 1;
        min-width: 0;
    }

    &__title-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10rpx;
    }

    &__title {
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &__delay {
        padding: 4rpx 12rpx;
        border-radius: var(--r-xs);
        background: var(--c-warning-bg);
        border: 1rpx solid var(--c-warning-border);
        font-size: var(--fs-17);
        color: var(--c-warning);

        &.is-ahead {
            background: var(--c-success-bg);
            border-color: var(--c-success-border);
            color: var(--c-success);
        }
    }

    &__loc {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-2);
    }

    &__tip {
        display: flex;
        align-items: flex-start;
        gap: 8rpx;
        margin-top: 10rpx;
        padding: var(--sp-2);
        border-radius: var(--r-sm);
        background: var(--c-brand-bg);
    }

    &__tip-ic {
        flex: none;
        color: var(--c-brand-text);
    }

    &__tip-text {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-19);
        line-height: var(--lh-body);
        color: var(--c-brand-text);
    }

    &__call {
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        margin-top: 12rpx;
        padding: 10rpx 20rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__call-text {
        font-size: var(--fs-19);
    }

    &__done {
        flex: none;
        align-self: flex-start;
        padding: 4rpx 12rpx;
        border-radius: var(--r-xs);
        background: var(--c-success-bg);
        font-size: var(--fs-17);
        color: var(--c-success);
    }
}

/* ========== 铁三角直拨 ========== */
.crew {
    margin-top: var(--sp-4);
    padding: var(--sp-4) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-brand-bg);
    border: 1rpx solid var(--c-primary-border);

    &__grid {
        display: flex;
        gap: var(--sp-2);
        margin-top: var(--sp-3);
    }

    &__i {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        padding: var(--sp-3) 8rpx;
        border-radius: var(--r-sm);
        background: var(--c-surface);
    }

    &__role {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }

    &__name {
        max-width: 100%;
        margin-top: 6rpx;
        font-size: var(--fs-xs);
        color: var(--c-ink);
        text-align: center;
    }

    &__call {
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        margin-top: 12rpx;
        padding: 10rpx 20rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        color: var(--c-ink-inverse);
    }

    &__call-text {
        font-size: var(--fs-18);
    }

    &__none {
        margin-top: 12rpx;
        font-size: var(--fs-17);
        color: var(--c-ink-3);
    }
}

/* ========== 空态 / 底部 ========== */
.empty {
    margin-top: var(--sp-2);
    padding: var(--sp-6) var(--sp-4);
    border-radius: var(--r-md);
    background: var(--c-surface);
    text-align: center;

    &__text {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }
}

.foot {
    margin-top: var(--sp-4);
    text-align: center;

    &__text {
        font-size: var(--fs-18);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

/* ========== 父母适老大字 ========== */
.is-large {
    .hero__name {
        font-size: var(--fs-52);
    }

    .hero__date {
        font-size: var(--fs-lg);
    }

    .hero__venue {
        font-size: var(--fs-30);
    }

    .section-head__title {
        font-size: var(--fs-xl);
    }

    .node {
        padding: var(--sp-5) var(--sp-4);
    }

    .node__effective {
        font-size: var(--fs-58);
    }

    .node__base {
        font-size: var(--fs-25);
    }

    .node__title {
        font-size: var(--fs-xl);
    }

    .node__loc {
        font-size: var(--fs-md);
    }

    .node__tip {
        padding: var(--sp-3);
    }

    .node__tip-ic {
        color: var(--c-warning);
    }

    .node__tip-text {
        font-size: var(--fs-xs);
        color: var(--c-warning);
    }

    .node__call {
        padding: 16rpx 30rpx;
    }

    .node__call-text {
        font-size: var(--fs-xs);
    }

    .crew__role {
        font-size: var(--fs-20);
    }

    .crew__name {
        font-size: var(--fs-md);
    }

    .crew__call {
        padding: 14rpx 30rpx;
    }

    .crew__call-text {
        font-size: var(--fs-20);
    }

    .big-call {
        height: 128rpx;
    }

    .big-call__text {
        font-size: var(--fs-lg);
    }
}
</style>
