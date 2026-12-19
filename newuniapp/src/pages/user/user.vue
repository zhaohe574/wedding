<template>
    <page-shell
        bg="page"
        nav-background="page"
        tabbar
        current="/pages/user/user"
        title="我的"
        :show-back="false"
        :pull-refresh="true"
        @refresh="onRefresh"
    >
        <!-- ============ 未登录：整页替换为登录引导（P 态） ============ -->
        <view v-if="!isLogin" class="guest">
            <view class="guest__seal-wrap">
                <!-- 后台配了图标就显示图标，没配自动回退到名称首字印章 -->
                <brand-mark :size="120" variant="light" round />
            </view>
            <text class="guest__title">登录后看你的备婚进度</text>
            <view class="guest__actions">
                <base-button text="立即登录" size="lg" @click="goLogin" />
                <text hover-class="is-pressed" class="guest__link" @tap="goQuery">先随便看看</text>
            </view>
            <view class="guest__help">
                <text hover-class="is-pressed" class="guest__help-link" @tap="goCustomerService"
                    >客服与帮助</text
                >
                <view class="guest__help-dot" />
                <text hover-class="is-pressed" class="guest__help-link" @tap="goAbout"
                    >关于{{ brand.name }}</text
                >
            </view>
        </view>

        <template v-else>
            <!-- ============ Profile ============ -->
            <view hover-class="is-pressed" class="profile" @tap="goProfile">
                <image v-if="avatar" class="profile__avatar" :src="avatar" mode="aspectFill" />
                <view v-else class="profile__avatar profile__avatar--plain">
                    <text class="profile__avatar-text">{{ surname }}</text>
                </view>
                <view class="profile__txt">
                    <view class="profile__name-row">
                        <text class="profile__name">{{ nickname }}</text>
                        <tn-icon name="edit" :size="26" />
                    </view>
                    <text class="profile__sub">{{ profileSub }}</text>
                </view>
            </view>

            <!-- ============ 倒计时卡（无婚期数据就换成引导） ============ -->
            <view v-if="countdown.enabled === 1 && loadingMe && !activeWeddingDate && !activeWeddingSummary" class="cd cd--sk">
                <view class="sk sk--label" />
                <view class="sk sk--num" />
                <view class="sk sk--foot" />
            </view>

            <view v-else-if="activeWeddingDate || activeWeddingSummary" class="cd" @tap="openWedding">
                <view v-if="weddingList.length > 1" class="cd__top-bar">
                    <view
                        hover-class="is-pressed"
                        class="cd__switch"
                        @tap.stop="weddingSheetOpen = true"
                    >
                        <text class="cd__switch-text">切换场次 ({{ weddingList.length }})</text>
                        <tn-icon name="right" :size="20" />
                    </view>
                </view>
                <view v-if="activeWeddingSummary" class="cd__couple">
                    <couple-status
                        :summary="activeWeddingSummary"
                        :order-id="activeWeddingOrderId"
                        surface="dark"
                        compact
                        @refresh="() => load(true)"
                    />
                </view>
                <text class="cd__label">{{ cardLabel }}</text>
                <view v-if="activeDaysDiff === 0" class="cd__num-row">
                    <text class="cd__empty-title">就是今天</text>
                    <text class="cd__unit">点击查看今日流程与团队</text>
                </view>
                <view v-else-if="activeDaysDiff !== null && activeDaysDiff < 0" class="cd__num-row">
                    <text class="cd__empty-title">已完婚</text>
                    <text class="cd__unit">点击回顾婚礼与声音纪念卡</text>
                </view>
                <view
                    v-else-if="countdown.enabled === 1 && activeDaysDiff !== null && activeDaysDiff > 0"
                    class="cd__num-row"
                >
                    <view class="cd__num">
                        <rolling-number :value="activeDaysDiff" :min-chars="2" />
                    </view>
                    <text class="cd__unit">{{ countdown.unit_text }}</text>
                </view>
                <view v-else class="cd__num-row">
                    <text class="cd__empty-title">我们的婚礼</text>
                    <text class="cd__unit">{{ activeWeddingDate || '点击进入共同备婚空间' }}</text>
                </view>

                <!-- 真实备婚进度：只认 me.wedding.progress；缺失 / 开关关闭 / 无婚期 / 非当前场次时整块不渲染，绝不补 0 -->
                <view v-if="weddingProgress" class="cd__progress">
                    <view class="cd__progress-head">
                        <text class="cd__progress-title">
                            备婚进度 · {{ weddingProgress.done_count }}/{{ weddingProgress.total_count }} 项
                        </text>
                        <rolling-number
                            class="cd__progress-pct t-num"
                            :value="weddingProgress.percent"
                            suffix="%"
                            :min-chars="3"
                        />
                    </view>
                    <view class="cd__segs">
                        <view
                            v-for="step in weddingProgress.milestones"
                            :key="step.key"
                            class="cd__seg"
                            :class="{
                                'is-done': step.done,
                                'is-current': !step.done && step.key === weddingProgress.current_key
                            }"
                        />
                    </view>
                    <view class="cd__steps">
                        <view
                            v-for="step in weddingProgress.milestones"
                            :key="step.key"
                            class="cd__step"
                            :class="{
                                'is-done': step.done,
                                'is-current': !step.done && step.key === weddingProgress.current_key
                            }"
                            @tap.stop="onStepTap(step)"
                        >
                            <view class="cd__step-dot" />
                            <text class="cd__step-label">{{ step.label }}</text>
                            <text v-if="step.date_text" class="cd__step-date t-num">{{
                                formatStepDate(step.date_text)
                            }}</text>
                        </view>
                    </view>
                </view>

                <view class="cd__foot">
                    <view
                        v-if="todoCount > 0"
                        class="cd__foot-todo cd__foot-todo--tappable"
                        @tap.stop="openTodoSheet"
                    >
                        <text class="cd__foot-text">{{ todoText }}</text>
                        <tn-icon name="right" :size="20" />
                    </view>
                    <text v-else class="cd__foot-text">{{ todoText }}</text>
                    <text v-if="activeWeddingVenue" class="cd__foot-venue">{{
                        activeWeddingVenue
                    }}</text>
                </view>
            </view>

            <view v-else-if="countdown.enabled === 1" class="cd cd--empty">
                <text class="cd__label">{{ countdown.label }}</text>
                <text class="cd__empty-title">{{ countdown.empty_title }}</text>
                <text class="cd__empty-desc">{{ countdown.empty_desc }}</text>
                <view class="cd__empty-action">
                    <base-button
                        :text="countdown.empty_action_text"
                        size="sm"
                        variant="gold"
                        :block="false"
                        @click="goQuery"
                    />
                </view>
            </view>

            <!-- 取数失败：行内降级，不整屏报错 -->
            <view v-if="meError" class="inline-note" @tap="() => load(false)">
                <text class="inline-note__text">部分信息同步失败 · 点击重试</text>
            </view>

            <!-- ============ 四维资产（未读只给红点，不给数字角标） ============ -->
            <view class="metrics">
                <view
                    v-for="m in metrics"
                    :key="m.key"
                    hover-class="is-pressed"
                    class="metric"
                    @tap="m.path && navigate({ path: m.path })"
                >
                    <view class="metric__value-wrap">
                        <view class="metric__value">
                            <rolling-number v-if="m.num !== null" :value="m.num" :min-chars="1" />
                            <text v-else>—</text>
                        </view>
                        <view v-if="m.dot" class="metric__dot" />
                    </view>
                    <text class="metric__label">{{ m.label }}</text>
                </view>
            </view>

            <!-- ============ 我的订单 ============ -->
            <view class="panel">
                <view class="panel__head">
                    <text class="panel__title">我的订单</text>
                    <view hover-class="is-pressed" class="panel__more" @tap="goOrders()">
                        <text class="panel__more-text">全部订单</text>
                        <tn-icon name="right" :size="22" />
                    </view>
                </view>

                <view v-if="loadingMe && !orderStats" class="order-row order-row--sk">
                    <view v-for="n in 5" :key="n" class="order-cell order-cell--sk">
                        <view class="order-cell__sk-ic" />
                        <view class="order-cell__sk-label" />
                    </view>
                </view>

                <view v-else-if="hasOrders" class="order-row">
                    <view
                        v-for="o in orderCells"
                        :key="o.key"
                        hover-class="is-pressed"
                        class="order-cell"
                        @tap="goOrders(o.status)"
                    >
                        <view class="order-cell__ic">
                            <tn-icon :name="o.icon" :size="40" />
                            <view
                                v-if="o.count > 0"
                                class="order-cell__num"
                                :class="o.urgent ? 'order-cell__num--urgent' : 'order-cell__num--calm'"
                            >
                                <text
                                    class="order-cell__num-text"
                                    :class="{ 'order-cell__num-text--calm': !o.urgent }"
                                    >{{ o.count > 99 ? '99+' : o.count }}</text
                                >
                            </view>
                        </view>
                        <text class="order-cell__label">{{ o.label }}</text>
                    </view>
                </view>

                <view v-else hover-class="is-pressed" class="order-empty" @tap="goQuery">
                    <text class="order-empty__text">还没有订单 · 去查档期</text>
                    <tn-icon name="right" :size="22" />
                </view>

                <view
                    v-if="hasOrders && pendingReviewCount > 0"
                    hover-class="is-pressed"
                    class="order-tip"
                    @tap="goReviewList"
                >
                    <text class="order-tip__text"
                        >有 {{ pendingReviewCount }} 项已完成服务待评价 · 去评价 ›</text
                    >
                </view>
            </view>

            <!-- ============ 我的服务（quick-entry） ============ -->
            <view v-if="serviceRows.length" class="panel">
                <view class="panel__head">
                    <text class="panel__title">{{ quickEntry.title }}</text>
                </view>
                <view class="rows">
                    <template v-for="(row, i) in serviceRows" :key="row.key + '-' + i">
                        <!-- #ifdef MP-WEIXIN -->
                        <button
                            v-if="isWechatContactLink(row.link)"
                            open-type="contact"
                            class="lrow lrow--btn press-spring"
                            :class="{
                                'lrow--last': i === serviceRows.length - 1,
                                'is-pressing': rowPressKey === row.key
                            }"
                            @touchstart="onRowPressStart(row.key)"
                            @touchend="onRowPressEnd"
                            @touchcancel="onRowPressEnd"
                        >
                            <view class="lrow__ic"><tn-icon :name="row.icon" :size="34" /></view>
                            <view class="lrow__txt">
                                <view class="lrow__head">
                                    <text class="lrow__label ellipsis">{{ row.label }}</text>
                                </view>
                                <text v-if="row.sub" class="lrow__sub ellipsis">{{ row.sub }}</text>
                            </view>
                            <view class="lrow__val">
                                <text v-if="row.value" class="lrow__val-text">{{ row.value }}</text>
                                <tn-icon name="right" :size="22" />
                            </view>
                        </button>
                        <view
                            v-else
                            class="lrow press-spring"
                            :class="{
                                'lrow--last': i === serviceRows.length - 1,
                                'is-pressing': rowPressKey === row.key
                            }"
                            @touchstart="onRowPressStart(row.key)"
                            @touchend="onRowPressEnd"
                            @touchcancel="onRowPressEnd"
                            @tap="onRow(row)"
                        >
                            <view class="lrow__ic"><tn-icon :name="row.icon" :size="34" /></view>
                            <view class="lrow__txt">
                                <view class="lrow__head">
                                    <text class="lrow__label ellipsis">{{ row.label }}</text>
                                </view>
                                <text v-if="row.sub" class="lrow__sub ellipsis">{{ row.sub }}</text>
                            </view>
                            <view class="lrow__val">
                                <text v-if="row.value" class="lrow__val-text">{{ row.value }}</text>
                                <tn-icon name="right" :size="22" />
                            </view>
                        </view>
                        <!-- #endif -->
                        <!-- #ifndef MP-WEIXIN -->
                        <view
                            class="lrow press-spring"
                            :class="{
                                'lrow--last': i === serviceRows.length - 1,
                                'is-pressing': rowPressKey === row.key
                            }"
                            @touchstart="onRowPressStart(row.key)"
                            @touchend="onRowPressEnd"
                            @touchcancel="onRowPressEnd"
                            @tap="onRow(row)"
                        >
                            <view class="lrow__ic"><tn-icon :name="row.icon" :size="34" /></view>
                            <view class="lrow__txt">
                                <view class="lrow__head">
                                    <text class="lrow__label ellipsis">{{ row.label }}</text>
                                </view>
                                <text v-if="row.sub" class="lrow__sub ellipsis">{{ row.sub }}</text>
                            </view>
                            <view class="lrow__val">
                                <text v-if="row.value" class="lrow__val-text">{{ row.value }}</text>
                                <tn-icon name="right" :size="22" />
                            </view>
                        </view>
                        <!-- #endif -->
                    </template>
                </view>
            </view>

            <!-- ============ 更多 ============ -->
            <view class="panel">
                <view class="panel__head">
                    <text class="panel__title">更多</text>
                </view>
                <view class="rows">
                    <view
                        v-for="(row, i) in moreRows"
                        :key="row.key"
                        class="lrow press-spring"
                        :class="{
                            'lrow--last': i === moreRows.length - 1,
                            'is-pressing': rowPressKey === row.key
                        }"
                        @touchstart="onRowPressStart(row.key)"
                        @touchend="onRowPressEnd"
                        @touchcancel="onRowPressEnd"
                        @tap="onRow(row)"
                    >
                        <view class="lrow__ic"><tn-icon :name="row.icon" :size="34" /></view>
                        <view class="lrow__txt">
                            <view class="lrow__head">
                                <text class="lrow__label ellipsis">{{ row.label }}</text>
                                <!-- 金标身份提示：对应入口仅对已授权角色渲染 -->
                                <text v-if="row.tag" class="lrow__tag">{{ row.tag }}</text>
                            </view>
                            <text v-if="row.sub" class="lrow__sub ellipsis">{{ row.sub }}</text>
                        </view>
                        <view class="lrow__val">
                            <view v-if="row.badge && row.badge > 0" class="lrow__badge">
                                <text class="lrow__badge-text">{{
                                    row.badge > 99 ? '99+' : row.badge
                                }}</text>
                            </view>
                            <text v-else-if="row.value" class="lrow__val-text">{{ row.value }}</text>
                            <tn-icon name="right" :size="22" />
                        </view>
                    </view>
                </view>
            </view>

            <text class="ver">{{ versionText }}</text>
        </template>

        <template #bottom>
            <app-toast />

            <!-- 多场婚礼切换抽屉 -->
            <snap-sheet v-model="weddingSheetOpen" title="切换婚礼场次">
                <view class="wsel">
                    <view
                        v-for="w in weddingList"
                        :key="w.id"
                        hover-class="is-pressed"
                        class="wsel__item"
                        :class="{ 'is-on': w.id === activeWeddingSummary?.id }"
                        @tap="selectWedding(w)"
                    >
                        <view class="wsel__main">
                            <text class="wsel__title ellipsis">{{ w.title || '我们的婚礼' }}</text>
                            <text class="wsel__meta">{{ w.event_date || '婚期待定' }}</text>
                        </view>
                        <text class="wsel__stage">{{ w.binding_stage_text || '' }}</text>
                    </view>
                </view>
            </snap-sheet>

            <!-- 备婚待办清单抽屉 -->
            <snap-sheet v-model="todoSheetOpen" title="待确认事项">
                <view v-if="todoItems.length" class="tdl">
                    <view
                        v-for="item in todoItems"
                        :key="item.key"
                        hover-class="is-pressed"
                        class="tdl__item"
                        @tap="onTodoItemTap(item)"
                    >
                        <view class="tdl__ic"><tn-icon :name="item.icon" :size="34" /></view>
                        <view class="tdl__txt">
                            <text class="tdl__label">{{ item.title }}</text>
                            <text class="tdl__sub">{{ item.sub }}</text>
                        </view>
                        <tn-icon name="right" :size="22" />
                    </view>
                </view>
                <text v-else class="tdl__empty">当前暂无待确认事项</text>
            </snap-sheet>
        </template>
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 04 我的。
 *
 * 数据：`v2/me` 一次聚合（user / counts / staff_profile / staff_todo / order_stats / todo / wedding / funding / unread / roles）；
 * 失败降级 `/user/center`，此时没有订单统计与婚期 → 对应区块显示「—」或引导，不猜数。
 *
 * 口径：
 *  - 筹备进度：读取 `wedding.progress`（5 个里程碑真实完成态，不做时间插值）。
 *  - 收藏 / 活动计数：直接消费 `v2/me.counts`；仅旧版服务端未返回 `counts` 时才降级单独取数。
 *  - 多场婚礼：支持在总控卡切换当前展示场次；无日期绝不把后端 `days_remaining: 0` 误判为今日仪式。
 */
import { computed, ref } from 'vue'
import { onShow, onTabItemTap } from '@dcloudio/uni-app'
import {
    normalizeQuickEntryContent,
    normalizeWeddingCountdownContent,
    parseDecoratePage,
    type DecorateLink,
    type MeResponse,
    type WeddingMilestone,
    type WeddingSummaryDto
} from '@shared/contracts'
import { getMe, getUserCenter } from '@/api/user'
import type { MeRolesAccess } from '@/api/types'
import { getOrderStatistics } from '@/api/order'
import { getDecorate } from '@/api/home'
import { getMyFavorites } from '@/api/catalog'
import { getMyActivityRegistrations } from '@/api/activity'
import { useUserStore } from '@/stores/user'
import { useBadgeStore } from '@/stores/badge'
import { useAppStore } from '@/stores/app'
import { useColorSchemeStore } from '@/stores/colorScheme'
import { isDecorateLinkConfigured, isWechatContactLink, navigate, resolveLink } from '@/utils/link'
import { useBrand } from '@/composables/useBrand'
import { useAppVersion } from '@/composables/useAppVersion'

interface MenuRow {
    key: string
    label: string
    icon: string
    sub?: string
    value?: string
    tag?: string
    path?: string
    /** 右侧角标数字（>0 才渲染，模板里统一截到 99+） */
    badge?: number
    /** quick-entry 的完整链接配置（可带 query） */
    link?: DecorateLink
    action?: 'staff-workbench' | 'admin-dashboard'
}

interface TodoSheetItem {
    key: string
    title: string
    sub: string
    icon: string
    path?: string
    status?: string
    /** 问卷无 id 时回退到婚礼空间 */
    fallbackWedding?: boolean
}

const userStore = useUserStore()
const badgeStore = useBadgeStore()
const appStore = useAppStore()
const colorScheme = useColorSchemeStore()
/** 品牌名称取自后台配置：菜单文案、版本串、印章 aria 都跟着后台改 */
const { brand } = useBrand()

const isLogin = computed(() => userStore.isLogin)

const loadingMe = ref(true)
const meError = ref(false)
const me = ref<Partial<MeResponse>>({})
const fallbackUser = ref<any>(null)

/**
 * 个人中心装修：页面 id=2 的 `wedding-countdown` + `quick-entry`。
 * 读不到（接口失败 / 组件缺失）时用契约默认值，页面照常渲染；
 * 婚期/待办/场地仍只认 `/v2/me`。
 */
const countdown = ref(normalizeWeddingCountdownContent(null))
const quickEntry = ref(normalizeQuickEntryContent(null))
let decorateLoaded = false

/** 装修数据：force=true 时忽略缓存重拉（下拉刷新用） */
async function loadUserDecorate(force = false) {
    if (decorateLoaded && !force) return
    decorateLoaded = true
    try {
        const page = await getDecorate(2)
        const parsed = parseDecoratePage(page?.data, page?.meta)
        const wedding = parsed.widgets.find((item) => item.name === 'wedding-countdown')
        const quick = parsed.widgets.find((item) => item.name === 'quick-entry')
        countdown.value = normalizeWeddingCountdownContent(wedding?.content)
        quickEntry.value = normalizeQuickEntryContent(quick?.content)
    } catch {
        // 装修失败不影响个人中心主信息，保留默认文案
    }
}

/** 收藏 / 活动计数：优先消费 v2/me.counts；仅旧版服务端未返回时才降级单独取数 */
const favoriteCount = ref<number | null>(null)
const activityCount = ref<number | null>(null)

const nickname = computed(
    () => me.value.user?.nickname || fallbackUser.value?.nickname || '微信用户'
)
const avatar = computed(() => me.value.user?.avatar || fallbackUser.value?.avatar || '')
const surname = computed(() => (nickname.value ? nickname.value.slice(0, 1) : '新'))

/* ---- 多场婚礼切换 ---- */
const weddingList = computed<WeddingSummaryDto[]>(() => {
    const list = me.value.wedding?.list
    if (Array.isArray(list) && list.length) return list
    return me.value.wedding?.summary ? [me.value.wedding.summary] : []
})
const selectedWeddingId = ref<number>(0)
const weddingSheetOpen = ref(false)

/** 当前激活婚礼摘要：优先匹配 selectedWeddingId，匹配不到回退首场 */
const activeWeddingSummary = computed<WeddingSummaryDto | null>(() => {
    if (selectedWeddingId.value > 0) {
        const matched = weddingList.value.find((w) => Number(w.id) === selectedWeddingId.value)
        if (matched) return matched
    }
    return weddingList.value[0] ?? null
})

/** 当前激活婚礼是否就是「默认首场 / 主婚期」 */
const isPrimaryWedding = computed(() => {
    const primary = me.value.wedding?.summary
    const active = activeWeddingSummary.value
    if (!active) return true
    if (!primary) return true
    return Number(active.id) === Number(primary.id)
})

/** 当前展示场次的婚期：选中非默认首场取该场 event_date，否则优先主婚期 */
const activeWeddingDate = computed(() => {
    if (!isPrimaryWedding.value) return activeWeddingSummary.value?.event_date || ''
    return me.value.wedding?.date || activeWeddingSummary.value?.event_date || ''
})

/** 当前展示场次的场地 */
const activeWeddingVenue = computed(() => {
    if (!isPrimaryWedding.value) return activeWeddingSummary.value?.venue_name || ''
    return me.value.wedding?.venue || activeWeddingSummary.value?.venue_name || ''
})

/** 当前展示场次对应订单 id：切换至其他场次时只认该场 primary_order_id */
const activeWeddingOrderId = computed(() => {
    const active = activeWeddingSummary.value
    if (isPrimaryWedding.value) {
        return Number(active?.primary_order_id || me.value.wedding?.order_id || 0)
    }
    return Number(active?.primary_order_id || 0)
})

/** 精确日期差（天）：无日期恒为 null，绝不把后端的 days_remaining:0 误判为今日仪式 */
const activeDaysDiff = computed<number | null>(() => {
    const raw = String(activeWeddingDate.value || '').trim()
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw)
    if (!m) return null
    const targetMidnight = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])).getTime()
    const now = new Date()
    const todayMidnight = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime()
    return Math.round((targetMidnight - todayMidnight) / 86400000)
})

/** 黑金卡顶部英文小标 */
const cardLabel = computed(() => {
    const diff = activeDaysDiff.value
    if (diff === 0) return 'WEDDING DAY · 今日仪式'
    if (diff !== null && diff < 0) return 'OUR WEDDING · 婚后纪念'
    return countdown.value.label
})

function selectWedding(w: WeddingSummaryDto) {
    selectedWeddingId.value = Number(w.id) || 0
    weddingSheetOpen.value = false
}

function openWedding() {
    if (activeWeddingOrderId.value > 0) {
        navigate({
            path: '/packages/pkg-wedding/pages/couple-hub/couple-hub',
            query: { order_id: String(activeWeddingOrderId.value) }
        })
        return
    }
    if (activeWeddingSummary.value?.id) {
        navigate({
            path: '/packages/pkg-wedding/pages/claim/claim',
            query: { mode: 'manage', wedding_id: String(activeWeddingSummary.value.id) }
        })
    }
}

const weddingDate = computed(() => me.value.wedding?.date || '')
const fundingSummary = computed(() => me.value.funding || null)

/* ---- 真实备婚进度（wedding.progress） ---- */
/**
 * 三重门槛：装修开关 show_progress、有婚期、progress 且里程碑非空；
 * 且仅在当前展示场次对应主婚期订单时展示（切换至另一场婚礼时不能误用第一场的进度）。
 */
const weddingProgress = computed(() => {
    if (Number(countdown.value.show_progress) === 0) return null
    if (!weddingDate.value) return null
    if (!isPrimaryWedding.value) return null
    const progress = me.value.wedding?.progress
    if (!progress) return null
    const milestones = Array.isArray(progress.milestones) ? progress.milestones : []
    if (!milestones.length) return null
    const percent = Math.min(100, Math.max(0, Math.round(Number(progress.percent) || 0)))
    return {
        percent,
        done_count: Number(progress.done_count) || 0,
        total_count: Number(progress.total_count) || milestones.length,
        current_key: String(progress.current_key || ''),
        milestones
    }
})

/** 里程碑日期精简为 MM.DD（去掉 2026. 年份前缀，5 列在 375px 屏上不折行） */
function formatStepDate(raw: string): string {
    const text = String(raw || '').trim()
    if (!text) return ''
    const parts = text.split(/[.\-/]/).filter(Boolean)
    if (parts.length >= 3) return `${parts[1]}.${parts[2]}`
    if (parts.length === 2) return `${parts[0]}.${parts[1]}`
    return text
}

/* ---- 五态身份头部文案：有个人婚礼永远优先展示婚期 ---- */
const profileSub = computed(() => {
    const date = activeWeddingDate.value
    if (date) return `准新人 · 婚期 ${date}`
    if (activeWeddingSummary.value) return '准新人 · 共同筹备中'
    if (canEnterStaffWorkbench.value) {
        const roleName = (me.value.staff_profile?.category_name || '').trim() || '服务人员'
        const todayCount = Number(me.value.staff_todo?.today_service_count ?? 0)
        if (todayCount > 0) return `${roleName} · 今日有 ${todayCount} 场服务`
        if (staffTodoTotal.value > 0) return `${roleName} · ${staffTodoTotal.value} 项待办`
        return `${roleName} · 工作台已就绪`
    }
    if (canEnterAdminDashboard.value || canEnterActivityCheckin.value) {
        return `管理员 · ${canEnterAdminDashboard.value ? '经营驾驶舱' : '活动核销'}已授权`
    }
    if (!me.value.user?.mobile && !fallbackUser.value?.mobile) return '准新人 · 完善资料与手机号'
    return '准新人 · 还没预约档期'
})

/** 待办计数（真实字段，不编） */
const pendingReviewCount = computed(() => Math.max(0, Number(me.value.todo?.pending_review ?? 0)))
const pendingQuestionnaireCount = computed(() =>
    Math.max(0, Number(me.value.todo?.pending_questionnaire ?? 0))
)
const pendingWaitlistCount = computed(() =>
    Math.max(0, Number(me.value.todo?.pending_waitlist ?? 0))
)
const aftersaleUnfinishedCount = computed(() =>
    Math.max(0, Number(me.value.todo?.aftersale_unfinished ?? 0))
)
const pendingPayCount = computed(() =>
    Math.max(0, Number(me.value.order_stats?.pending_pay ?? 0))
)

/** 待办总数：订单待支付 + todo 四项（真实字段，不编） */
const todoCount = computed(
    () =>
        pendingPayCount.value +
        pendingReviewCount.value +
        pendingQuestionnaireCount.value +
        pendingWaitlistCount.value +
        aftersaleUnfinishedCount.value
)

const todoText = computed(() => {
    if (!me.value.todo && !me.value.order_stats) return '筹备节奏待同步'
    return todoCount.value > 0 ? `还有 ${todoCount.value} 项待确认` : '暂无待确认事项'
})

const todoSheetOpen = ref(false)

/** 备婚待办清单：只放真实非零项，按优先级排列 */
const todoItems = computed<TodoSheetItem[]>(() => {
    const items: TodoSheetItem[] = []
    if (pendingPayCount.value > 0) {
        items.push({
            key: 'pay',
            title: '待支付订单',
            sub: `共 ${pendingPayCount.value} 笔订单待完成支付`,
            icon: 'pay',
            status: '1'
        })
    }
    if (pendingQuestionnaireCount.value > 0) {
        const qid = Number(me.value.todo?.pending_questionnaire_id ?? 0)
        items.push({
            key: 'questionnaire',
            title: '待填写新人问卷',
            sub: `${pendingQuestionnaireCount.value} 份新人问卷待完善`,
            icon: 'write',
            path:
                qid > 0
                    ? `/packages/pkg-service/pages/questionnaire/detail?id=${qid}`
                    : undefined,
            fallbackWedding: qid <= 0
        })
    }
    if (pendingReviewCount.value > 0) {
        items.push({
            key: 'review',
            title: '待评价服务',
            sub: `${pendingReviewCount.value} 项已完成服务待评价`,
            icon: 'star',
            path: '/packages/pkg-order/pages/review/list'
        })
    }
    if (pendingWaitlistCount.value > 0) {
        items.push({
            key: 'waitlist',
            title: '档期候补跟进',
            sub: `${pendingWaitlistCount.value} 条候补排队中`,
            icon: 'clock',
            path: '/packages/pkg-order/pages/waitlist/waitlist'
        })
    }
    if (aftersaleUnfinishedCount.value > 0) {
        items.push({
            key: 'aftersale',
            title: '售后服务处理中',
            sub: `${aftersaleUnfinishedCount.value} 条工单/售后待跟进`,
            icon: 'safe',
            path: '/packages/pkg-service/pages/aftersale/index'
        })
    }
    return items
})

function openTodoSheet() {
    if (todoCount.value <= 0) return
    todoSheetOpen.value = true
}

function onTodoItemTap(item: TodoSheetItem) {
    todoSheetOpen.value = false
    if (item.status !== undefined) {
        goOrders(item.status)
        return
    }
    if (item.fallbackWedding) {
        openWedding()
        return
    }
    if (item.path) navigate({ path: item.path })
}

/** 里程碑点击入口：未完成节点按语义直达，已完成节点随整卡进入婚礼空间 */
function onStepTap(step: WeddingMilestone) {
    if (step.done) {
        openWedding()
        return
    }
    onMilestoneTap(step)
}

/** 里程碑点击：按节点语义直达对应页面 */
function onMilestoneTap(step: WeddingMilestone) {
    switch (step.key) {
        case 'deposit':
        case 'balance':
            goOrders('1')
            return
        case 'questionnaire':
            if (pendingQuestionnaireCount.value > 0) {
                openTodoSheet()
            } else {
                openWedding()
            }
            return
        case 'wedding_day':
            openWedding()
            return
        case 'completed':
            if (pendingReviewCount.value > 0) {
                goReviewList()
            } else {
                openWedding()
            }
            return
        default:
            openWedding()
    }
}

const orderStats = computed<any>(() => me.value.order_stats || null)
const hasOrders = computed(() => {
    const s = orderStats.value
    if (!s) return false
    if (Number(s.all ?? 0) > 0) return true
    return [
        'pending_confirm',
        'pending_pay',
        'pending_service',
        'in_service',
        'completed',
        'refunding',
        'refunded'
    ].some((k) => Number(s[k] ?? 0) > 0)
})

/**
 * 五格状态与后台状态机一一对应，客服话术可复用。
 * urgent=true 用红色（需立即处理，同时计入「我的」Tab）；其余进行中状态用暖金二级角标，
 * 终态（已退款/已完成/已评价/已取消）不出现在这五格里。
 */
const orderCells = computed(() => {
    const s = orderStats.value
    const val = (k: string) => (s ? Number(s[k] ?? 0) : 0)
    return [
        {
            key: 'confirm',
            label: '待确认',
            icon: 'clock',
            count: val('pending_confirm'),
            status: '0',
            urgent: false
        },
        {
            key: 'pay',
            label: '待支付',
            icon: 'pay',
            count: val('pending_pay'),
            status: '1',
            urgent: true
        },
        {
            key: 'service',
            label: '待服务',
            icon: 'calendar',
            count: val('pending_service'),
            status: '2',
            urgent: false
        },
        {
            key: 'doing',
            label: '服务中',
            icon: 'success',
            count: val('in_service'),
            status: '3',
            urgent: false
        },
        {
            key: 'refund',
            label: '售后',
            icon: 'headset',
            count: val('refunding'),
            status: '8,10',
            urgent: false
        }
    ]
})

/** 四维资产：未读用红点，数字只在有真实计数时出现；null → 「—」，不补 0 */
const metrics = computed(() => {
    const unreadTotal = Number((me.value.unread as any)?.total ?? 0)
    const waitlistCount = me.value.todo
        ? Number(me.value.todo.pending_waitlist ?? 0)
        : null
    return [
        {
            key: 'favorite',
            label: '收藏',
            value: favoriteCount.value === null ? '—' : String(favoriteCount.value),
            num: favoriteCount.value,
            dot: false,
            path: '/packages/pkg-user/pages/favorite/favorite'
        },
        {
            key: 'waitlist',
            label: '候补',
            value: waitlistCount === null ? '—' : String(waitlistCount),
            num: waitlistCount,
            dot: false,
            path: '/packages/pkg-order/pages/waitlist/waitlist'
        },
        {
            key: 'activity',
            label: '活动',
            value: activityCount.value === null ? '—' : String(activityCount.value),
            num: activityCount.value,
            dot: false,
            path: '/packages/pkg-user/pages/activity/activity'
        },
        {
            key: 'message',
            label: '消息',
            value: me.value.unread ? String(unreadTotal) : '—',
            num: me.value.unread ? unreadTotal : null,
            dot: unreadTotal > 0,
            path: '/pages/message/message'
        }
    ]
})

/** 「我的服务」来自 quick-entry；实时数量只给认识的 key，其余不编数 */
const SERVICE_ICONS: Record<string, string> = {
    schedule: 'calendar',
    favorite: 'my-love',
    activity: 'ticket',
    consult: 'chat',
    waitlist: 'clock',
    review: 'star',
    reviews: 'star',
    comment: 'star',
    aftersale: 'safe',
    after_sale: 'safe',
    service: 'headset',
    settings: 'set',
    setting: 'set',
    order: 'order',
    orders: 'order',
    wallet: 'funds',
    notice: 'notice',
    message: 'notice',
    profile: 'my',
    questionnaire: 'write',
    change: 'edit',
    about: 'shop',
    agreement: 'book',
    search: 'search',
    feed: 'discover',
    dynamic: 'discover',
    case: 'image',
    workbench: 'server',
    dashboard: 'charts-column',
    admin_dashboard: 'charts-column',
    activity_checkin: 'scan',
    wedding_interact: 'medal'
}

/** 经营驾驶舱分包路径（装修快捷入口与「更多」菜单共用同一判定） */
const DASHBOARD_PATH = '/packages/pkg-staff/pages/dashboard/dashboard'

/** 活动核销页面路径：只对已授权管理员开放，与服务人员身份解耦 */
const ACTIVITY_CHECKIN_PATH = '/packages/pkg-staff/pages/activity-checkin/activity-checkin'

/** 婚礼现场互动入口路径（装修快捷入口与「更多」菜单共用同一判定） */
const INTERACT_ENTRY_PATH = '/packages/pkg-wedding/pages/interact-shake/index'

/** 按路由前缀推导快捷入口图标：后台不填 key 也能命中语义图标，不再全部退成铃铛 */
const SERVICE_PATH_ICON_RULES: Array<[string, string]> = [
    [DASHBOARD_PATH, 'charts-column'],
    [ACTIVITY_CHECKIN_PATH, 'scan'],
    [INTERACT_ENTRY_PATH, 'medal'],
    ['/packages/pkg-staff/', 'server'],
    ['/packages/pkg-order/pages/review/', 'star'],
    ['/packages/pkg-order/pages/waitlist/', 'clock'],
    ['/packages/pkg-order/', 'order'],
    ['/pages/order/', 'order'],
    ['/packages/pkg-service/pages/aftersale/', 'safe'],
    ['/packages/pkg-service/pages/change/', 'edit'],
    ['/packages/pkg-service/pages/questionnaire/', 'write'],
    ['/packages/pkg-user/pages/settings/', 'set'],
    ['/packages/pkg-user/pages/profile/', 'my'],
    ['/packages/pkg-user/pages/favorite/', 'my-love'],
    ['/packages/pkg-user/pages/activity/', 'ticket'],
    ['/packages/pkg-user/pages/wallet/', 'funds'],
    ['/packages/pkg-user/pages/funding/', 'safe'],
    ['/packages/pkg-wedding/pages/claim/', 'link'],
    ['/packages/pkg-catalog/pages/case-list/', 'image'],
    ['/packages/pkg-catalog/pages/article-detail/', 'book'],
    ['/packages/pkg-catalog/pages/feed-detail/', 'discover'],
    ['/packages/pkg-catalog/', 'calendar'],
    ['/pages/query/', 'calendar'],
    ['/pages/feed/', 'discover'],
    ['/pages/message/', 'notice'],
    ['/pages/customer-service/', 'headset'],
    ['/pages/about/', 'shop'],
    ['/pages/agreement/', 'book'],
    ['/pages/search/', 'search']
]

/** 按标题关键词兜底：自定义外链/小程序等无法按路由判断时使用 */
const SERVICE_TITLE_ICON_RULES: Array<[RegExp, string]> = [
    [/评价|点评|晒单/, 'star'],
    [/售后|维权|投诉|工单|退款|保障/, 'safe'],
    [/设置|偏好|账号/, 'set'],
    [/订单/, 'order'],
    [/收藏|喜欢/, 'my-love'],
    [/活动|报名|门票/, 'ticket'],
    [/候补|排队/, 'clock'],
    [/档期|预约|日程/, 'calendar'],
    [/钱包|余额|资金|账单/, 'funds'],
    [/客服|咨询|联系|帮助/, 'headset'],
    [/消息|通知|提醒/, 'notice'],
    [/问卷|表单|资料/, 'write'],
    [/变更|改期|暂停/, 'edit'],
    [/驾驶舱|数据|统计|报表/, 'charts-column'],
    [/工作台|员工/, 'server'],
    [/电话|热线/, 'tel'],
    [/协议|隐私/, 'book'],
    [/关于/, 'shop']
]

function resolveServiceIcon(key: string, path: string, title: string, link?: DecorateLink): string {
    const normalizedKey = key.trim().toLowerCase()
    if (normalizedKey && SERVICE_ICONS[normalizedKey]) {
        return SERVICE_ICONS[normalizedKey]
    }
    const rawPath = String(link?.path || '').trim()
    if (rawPath === 'action://make_phone_call') return 'tel'
    if (rawPath === 'action://wechat_contact') return 'headset'
    if (rawPath === 'action://copy_text') return 'copy'

    for (const [prefix, icon] of SERVICE_PATH_ICON_RULES) {
        if (path === prefix || path.startsWith(prefix)) return icon
    }
    for (const [pattern, icon] of SERVICE_TITLE_ICON_RULES) {
        if (pattern.test(title)) return icon
    }
    return 'menu'
}

/** 日期 → MM.DD（婚期在快捷入口右侧展示） */
function formatMonthDay(raw: string): string {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(raw || '').trim())
    return m ? `${m[2]}.${m[3]}` : ''
}

/**
 * 快捷入口业务语义归一：优先按归一化路由识别，兼容正式机拼音 key（pingjia / shouhou / shezhi 等）。
 * 路由识别不到再回退 key.trim().toLowerCase()。
 */
function resolveEntryKey(key: string, path: string): string {
    const p = String(path || '').split('?')[0].trim()
    if (p === '/packages/pkg-order/pages/review/list') return 'review'
    if (p === '/packages/pkg-service/pages/aftersale/index') return 'aftersale'
    if (p === '/packages/pkg-user/pages/favorite/favorite') return 'favorite'
    if (p === '/packages/pkg-user/pages/activity/activity') return 'activity'
    if (p === '/packages/pkg-order/pages/waitlist/waitlist') return 'waitlist'
    if (p === '/pages/order/order') return 'schedule'
    if (p === '/packages/pkg-service/pages/questionnaire/detail') return 'questionnaire'
    if (p === '/packages/pkg-user/pages/settings/settings') return 'settings'
    if (p === '/packages/pkg-user/pages/wallet/wallet') return 'wallet'
    if (p === '/pages/message/message') return 'message'
    return String(key || '')
        .trim()
        .toLowerCase()
}

function serviceValue(key: string, path: string): string {
    const semantic = resolveEntryKey(key, path)
    if (semantic === 'favorite') {
        return favoriteCount.value === null ? '' : String(favoriteCount.value)
    }
    if (semantic === 'activity') {
        return activityCount.value === null ? '' : `${activityCount.value} 场待参加`
    }
    if (semantic === 'waitlist') {
        return me.value.todo ? String(Number(me.value.todo.pending_waitlist ?? 0)) : ''
    }
    if (semantic === 'review') {
        return pendingReviewCount.value > 0 ? `${pendingReviewCount.value} 项待评` : ''
    }
    if (semantic === 'aftersale') {
        return aftersaleUnfinishedCount.value > 0
            ? `${aftersaleUnfinishedCount.value} 条处理中`
            : ''
    }
    if (semantic === 'questionnaire') {
        return pendingQuestionnaireCount.value > 0
            ? `${pendingQuestionnaireCount.value} 份待填`
            : ''
    }
    if (semantic === 'schedule') {
        if (!activeWeddingDate.value) return ''
        const md = formatMonthDay(activeWeddingDate.value)
        if (!md) return ''
        return `${md} ${me.value.wedding?.schedule_locked ? '已锁档' : '待确认'}`
    }
    if (semantic === 'settings') {
        return colorScheme.preference !== 'system' ? colorScheme.label : ''
    }
    if (semantic === 'wallet') {
        return Number(fundingSummary.value?.active_refund_count || 0) > 0 ? '退款中' : ''
    }
    if (semantic === 'message') {
        return unreadTotal.value > 0 ? `${unreadTotal.value} 条未读` : ''
    }
    return ''
}

/**
 * 入口权限判定与 /v2/me、降级 /user/center 双口径对齐：
 * 未登录 / 加载中严格为 false，绝不向无权限用户闪现入口。
 */
const canEnterStaffWorkbench = computed(
    () =>
        Number(me.value.roles?.is_staff ?? fallbackUser.value?.is_staff ?? 0) === 1 &&
        Number(
            me.value.feature_switch?.staff_center ??
                (appStore.config as any)?.feature_switch?.staff_center ??
                1
        ) === 1
)

const canEnterAdminDashboard = computed(
    () =>
        Number(
            me.value.roles?.admin_dashboard_access ??
                fallbackUser.value?.admin_dashboard_access ??
                0
        ) === 1 &&
        Number(
            me.value.feature_switch?.admin_dashboard ??
                (appStore.config as any)?.feature_switch?.admin_dashboard ??
                1
        ) === 1
)

/** 活动核销：只认管理员授权位，与服务人员身份无关（纯管理员也可进入） */
const canEnterActivityCheckin = computed(
    () =>
        !!userStore.isLogin &&
        Number(
            (me.value.roles as MeRolesAccess | undefined)?.activity_checkin_access ??
                fallbackUser.value?.activity_checkin_access ??
                0
        ) === 1
)

/** 装修链接解析后的纯路径（去 query），用于按分包路径做权限过滤 */
function resolvedPathOf(link?: DecorateLink, fallbackPath?: string): string {
    const resolved = resolveLink(link) || fallbackPath || ''
    return resolved.split('?')[0]
}

const serviceRows = computed<MenuRow[]>(() => {
    if (quickEntry.value.enabled !== 1) return []

    return quickEntry.value.data
        .filter((item) => {
            if (
                item.is_show !== '1' ||
                !item.title.trim() ||
                !isDecorateLinkConfigured(item.link)
            ) {
                return false
            }
            const path = resolvedPathOf(item.link, item.link?.path)
            if (path === DASHBOARD_PATH) return canEnterAdminDashboard.value
            if (path === ACTIVITY_CHECKIN_PATH) return canEnterActivityCheckin.value
            if (path.startsWith('/packages/pkg-staff/')) return canEnterStaffWorkbench.value
            return true
        })
        .map((item) => {
            const path = resolvedPathOf(item.link, item.link?.path)
            return {
                key: item.key || item.title,
                label: item.title,
                icon: resolveServiceIcon(item.key, path, item.title, item.link),
                sub: item.subtitle,
                value: serviceValue(item.key, path),
                path: item.link?.path || '',
                link: item.link
            }
        })
})

/** 装修里已配了经营驾驶舱快捷入口时，「更多」不再重复塞一条 */
const hasDashboardInQuickEntry = computed(() =>
    serviceRows.value.some((r) => resolvedPathOf(r.link, r.path) === DASHBOARD_PATH)
)

/** 装修里已配了活动核销快捷入口时，「更多」不再重复塞一条 */
const hasCheckinInServices = computed(() =>
    serviceRows.value.some((r) => resolvedPathOf(r.link, r.path) === ACTIVITY_CHECKIN_PATH)
)

/** 钱包 / 设置路径常量（装修快捷入口去重、「更多」兜底共用） */
const WALLET_PATH = '/packages/pkg-user/pages/wallet/wallet'
const SETTINGS_PATH = '/packages/pkg-user/pages/settings/settings'

/** 装修里已配了「我的钱包」快捷入口时，不再重复塞一条同样的行 */
const hasWalletInQuickEntry = computed(() =>
    serviceRows.value.some((r) => resolvedPathOf(r.link, r.path) === WALLET_PATH)
)

/** 装修里已配了「设置」快捷入口时，不再重复塞一条（正式机已配，无配置环境由「更多」兜底） */
const hasSettingsInQuickEntry = computed(() =>
    serviceRows.value.some((r) => resolvedPathOf(r.link, r.path) === SETTINGS_PATH)
)

/** 装修里已配了「婚礼现场互动」快捷入口时，「更多」不再重复塞一条 */
const hasInteractInQuickEntry = computed(() =>
    serviceRows.value.some((r) => resolvedPathOf(r.link, r.path) === INTERACT_ENTRY_PATH)
)

/**
 * 菜单右侧角标：与 tabbar 的 badgeStore 同源（都来自 v2/me），
 * 保证「我的」Tab 上的数字和这里的入口数字永远一致。
 * 入口不可见时（非 staff / 开关关闭）工作台角标必须为 0，否则会出现点不进去却有红点。
 */
const staffTodoTotal = computed(() =>
    canEnterStaffWorkbench.value ? Math.max(0, Number(me.value.staff_todo?.total ?? 0)) : 0
)
const unreadTotal = computed(() => Math.max(0, Number((me.value.unread as any)?.total ?? 0)))

const moreRows = computed<MenuRow[]>(() => {
    const rows: MenuRow[] = []

    // 服务人员工作台只对 staff 且功能开关开启时展示；普通访客连入口都不渲染，不做「点击再拦」
    if (canEnterStaffWorkbench.value) {
        rows.push({
            key: 'workbench',
            label: '服务人员工作台',
            icon: 'server',
            tag: '工作人员',
            badge: staffTodoTotal.value,
            action: 'staff-workbench'
        })
    }

    // 经营驾驶舱只对已授权管理员展示；无权限连入口都不渲染
    if (canEnterAdminDashboard.value && !hasDashboardInQuickEntry.value) {
        rows.push({
            key: 'dashboard',
            label: '经营驾驶舱',
            icon: 'charts-column',
            tag: '管理员',
            action: 'admin-dashboard'
        })
    }

    // 活动核销只对已授权管理员展示，与服务人员入口分开展示
    if (canEnterActivityCheckin.value && !hasCheckinInServices.value) {
        rows.push({
            key: 'activity-checkin',
            label: '活动核销',
            icon: 'scan',
            tag: '管理员',
            path: ACTIVITY_CHECKIN_PATH
        })
    }

    if (Number(fundingSummary.value?.order_count || 0) > 0) {
        rows.push({
            key: 'my-funding',
            label: '我的出资',
            icon: 'safe',
            sub: `累计本人支付 ¥${fundingSummary.value?.total_paid_amount || 0}`,
            badge: Number(fundingSummary.value?.active_refund_count || 0),
            path: '/packages/pkg-user/pages/funding/funding'
        })
    }

    // 认领 / 加入婚礼：有婚礼摘要时直接带 mode=manage + wedding_id，进入成员管理
    const claimRow: MenuRow = {
        key: 'wedding-claim',
        label: '认领 / 加入婚礼',
        icon: 'link',
        sub:
            activeWeddingSummary.value?.binding_stage === 'bound'
                ? '已绑定共同婚礼 · 查看成员'
                : activeWeddingSummary.value
                  ? `${activeWeddingSummary.value.binding_stage_text} · 管理或邀请`
                  : '输入伴侣或代办邀请口令',
        path: '/packages/pkg-wedding/pages/claim/claim'
    }
    if (activeWeddingSummary.value) {
        claimRow.link = {
            path: '/packages/pkg-wedding/pages/claim/claim',
            query: {
                mode: 'manage',
                wedding_id: String(activeWeddingSummary.value.id),
                ...(activeWeddingOrderId.value
                    ? { order_id: String(activeWeddingOrderId.value) }
                    : {})
            }
        }
    }
    rows.push(claimRow)

    if (!hasInteractInQuickEntry.value) {
        rows.push({
            key: 'wedding-interact',
            label: '婚礼现场互动',
            icon: 'medal',
            sub: '扫码入场 · 查看中奖领奖码',
            path: `${INTERACT_ENTRY_PATH}?from=user`
        })
    }

    if (!hasWalletInQuickEntry.value) {
        rows.push({
            key: 'wallet',
            label: '我的钱包',
            icon: 'funds',
            path: WALLET_PATH
        })
    }

    rows.push({
        key: 'notice',
        label: '通知与提醒',
        icon: 'notice',
        path: '/pages/message/message',
        badge: unreadTotal.value
    })

    // 设置兜底：正式机 quick-entry 已配「设置」时不重复；无配置环境也能找到退出登录入口
    if (!hasSettingsInQuickEntry.value) {
        rows.push({
            key: 'settings',
            label: '设置',
            icon: 'set',
            path: SETTINGS_PATH
        })
    }

    rows.push(
        {
            key: 'service',
            label: '客服与帮助',
            icon: 'headset',
            path: '/pages/customer-service/customer-service'
        },
        { key: 'about', label: `关于${brand.value.name}`, icon: 'shop', path: '/pages/about/about' }
    )

    return rows
})

/** 版本号唯一来源（useAppVersion）：与关于页、设置页保持同一口径 */
const { versionLabel } = useAppVersion()
const versionText = computed(() =>
    versionLabel.value ? `${brand.value.name} · ${versionLabel.value}` : brand.value.name
)

async function load(silent = false) {
    if (!isLogin.value) {
        me.value = {}
        fallbackUser.value = null
        loadingMe.value = false
        badgeStore.clear()
        try {
            uni.removeStorageSync('v11_wedding_date')
        } catch {}
        return
    }
    loadUserDecorate()
    if (!silent) loadingMe.value = true
    meError.value = false
    try {
        me.value = (await getMe()) || {}
        try {
            uni.setStorageSync('v11_wedding_date', activeWeddingDate.value || '')
        } catch {}
        // 旧版 /v2/me 不带 order_stats.refunded：退款中可能残留已完成全额退款的脏数据，
        // 此时静默拉一次 /order/statistics 校正售后格，失败则保留原值
        if (
            me.value.order_stats &&
            (me.value.order_stats as any).refunded === undefined &&
            Number((me.value.order_stats as any).refunding ?? 0) > 0
        ) {
            const stats: any = await getOrderStatistics().catch(() => null)
            if (stats && typeof stats === 'object') {
                me.value.order_stats = {
                    ...me.value.order_stats,
                    refunding: Number(stats.refunding ?? 0),
                    refunded: Number(stats.refund ?? 0),
                    all: Number(stats.all ?? 0)
                }
            }
        }
        // 角标与页面共用同一次 /v2/me 结果，避免进「我的」页再单独请求一遍
        badgeStore.syncFromMe(me.value)
    } catch {
        me.value = {}
        meError.value = true
        try {
            fallbackUser.value = await getUserCenter()
        } catch {
            fallbackUser.value = null
        }
    } finally {
        loadingMe.value = false
    }

    // 四维资产：v2/me 已返回 counts（favorite_count / activity_count）时直接消费，不再发全量列表请求；
    // 仅旧版服务端未返回 counts 时才降级单独取数。
    const counts = me.value.counts
    if (counts !== undefined) {
        favoriteCount.value = typeof counts.favorite_count === 'number' ? counts.favorite_count : null
        activityCount.value = typeof counts.activity_count === 'number' ? counts.activity_count : null
    } else {
        loadCounts()
    }
}

/** 下拉刷新：已登录时并行重拉装修配置与主聚合数据；未登录直接收尾 */
function onRefresh(done: () => void) {
    if (!isLogin.value) {
        done()
        return
    }
    Promise.all([loadUserDecorate(true), load(true)]).finally(done)
}

/** 计数单独取，任一失败只降级该格为「—」，不影响主信息 */
async function loadCounts() {
    const [fav, act] = await Promise.all([
        getMyFavorites()
            .then((list) => (Array.isArray(list) ? list.length : null))
            .catch(() => null),
        getMyActivityRegistrations({ status_group: 'upcoming', page: 1, page_size: 1 })
            .then((res: any) => {
                const upcoming = Number(res?.counts?.upcoming)
                if (Number.isFinite(upcoming)) return upcoming
                const total = Number(res?.total)
                if (Number.isFinite(total)) return total
                return Array.isArray(res?.list) ? res.list.length : null
            })
            .catch(() => null)
    ])
    favoriteCount.value = fav
    activityCount.value = act
}

// ---------------------------------------------------------------- 跳转

function goLogin() {
    navigate({ path: '/pages/login/login' })
}

function goProfile() {
    navigate({ path: '/packages/pkg-user/pages/profile/profile' })
}

function goQuery() {
    navigate({ path: '/pages/query/query' })
}

function goCustomerService() {
    navigate({ path: '/pages/customer-service/customer-service' })
}

function goAbout() {
    navigate({ path: '/pages/about/about' })
}

function goReviewList() {
    navigate({ path: '/packages/pkg-order/pages/review/list' })
}

/** 订单五格 → 22 屏带筛选状态（22 用 storage 消费，避免 query 与 tab 页冲突） */
function goOrders(status?: string) {
    uni.setStorageSync('order_tab_status', status ?? 'all')
    navigate({ path: '/pages/order/order' })
}

/* ---- 行按压（§3.1）：只压行本身，外层卡片保持静止 ---- */
const rowPressKey = ref('')

function onRowPressStart(key: string) {
    rowPressKey.value = key
}

function onRowPressEnd() {
    rowPressKey.value = ''
}

function onRow(row: MenuRow) {
    if (row.action === 'staff-workbench') {
        onWorkbench()
        return
    }
    if (row.action === 'admin-dashboard') {
        onDashboard()
        return
    }
    if (row.link) {
        navigate(row.link)
        return
    }
    if (row.path) navigate({ path: row.path })
}

/** 工作人员入口：非服务人员点了给说明 + 人工出口，不做死链 */
function onWorkbench() {
    // 入口本身只对 staff 渲染；这里再兜一层，避免角色变化后残留点击
    if (!canEnterStaffWorkbench.value) return
    navigate({ path: '/packages/pkg-staff/pages/center/center' })
}

/** 经营驾驶舱：入口只对已授权管理员渲染，这里再兜一层防角色变化残留 */
function onDashboard() {
    if (!canEnterAdminDashboard.value) return
    navigate({ path: DASHBOARD_PATH })
}

onShow(() => load(Boolean(me.value.user?.id)))

/** tab 再点：滚回顶部 + 静默刷新（跨天后倒计时必须变） */
onTabItemTap(() => {
    uni.pageScrollTo({ scrollTop: 0, duration: 0 })
    load(true)
})
</script>

<style lang="scss" scoped>
.cd__couple {
    margin-bottom: var(--sp-2);
}

/* ---------------- 未登录 ---------------- */
.guest {
    padding: 120rpx 30rpx var(--sp-7);
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;

    &__seal-wrap {
        margin-bottom: var(--sp-5);
    }

    &__title {
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        letter-spacing: 0.02em;
    }

    &__desc {
        margin-top: var(--sp-2);
        font-size: var(--fs-md);
        color: var(--c-ink-3);
    }

    &__actions {
        width: 100%;
        margin-top: var(--sp-6);
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: var(--sp-4);
    }

    &__link {
        font-size: var(--fs-md);
        color: var(--c-ink-3);
        text-decoration: underline;
    }

    &__help {
        margin-top: var(--sp-7);
        display: flex;
        align-items: center;
        justify-content: center;
        gap: var(--sp-2);
    }

    &__help-link {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        letter-spacing: 0.02em;
    }

    &__help-dot {
        width: 6rpx;
        height: 6rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink-3);
        opacity: 0.5;
    }
}

/* ---------------- Profile ---------------- */
.profile {
    display: flex;
    align-items: center;
    gap: 27rpx; /* 设计稿 14px */
    padding: 15rpx 30rpx 0;

    &__avatar {
        width: 112rpx; /* 设计稿 58px */
        height: 112rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-line-strong);
        background: var(--c-brand-bg);
        flex: none;

        &--plain {
            display: flex;
            align-items: center;
            justify-content: center;
        }
    }

    &__avatar-text {
        font-family: var(--font-serif);
        font-size: var(--fs-42);
        color: var(--c-brand-text);
    }

    &__txt {
        flex: 1;
        min-width: 0;
    }

    &__name-row {
        display: flex;
        align-items: center;
        gap: 13rpx; /* 设计稿 7px */
        /* 昵称旁的编辑图标；.profile__name 自己声明了 --c-ink */
        color: var(--c-ink-3);
    }

    &__name {
        font-size: var(--fs-37); /* 设计稿 19px */
        font-weight: var(--fw-semibold);
        letter-spacing: 0.04em;
        color: var(--c-ink);
        max-width: 70%;
        overflow: hidden;
        white-space: nowrap;
        text-overflow: ellipsis;
    }

    &__sub {
        display: block;
        margin-top: 12rpx; /* 设计稿 6px */
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        letter-spacing: 0.03em;
    }
}

/* ---------------- 倒计时卡 ---------------- */
.cd {
    margin: 35rpx 30rpx 0;
    border-radius: var(--r-md);
    background: linear-gradient(145deg, var(--c-dark-1), var(--c-dark-2));
    border: 1rpx solid var(--c-on-dark-fill-2);
    padding: 35rpx 35rpx 31rpx; /* 设计稿 18px 18px 16px */

    &__label {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-xs);
        letter-spacing: 0.2em;
        color: var(--c-on-dark-2);
    }

    &__num-row {
        display: flex;
        align-items: baseline;
        gap: 12rpx;
        margin-top: 17rpx;
    }

    &__num {
        display: inline-flex;
        align-items: baseline;
        min-width: 2ch;
        font-family: var(--font-serif);
        font-size: var(--fs-69); /* 设计稿 36px */
        font-weight: var(--fw-medium);
        color: var(--c-on-dark);
        line-height: var(--lh-none);
    }

    &__unit {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        letter-spacing: 0.06em;
    }

    /* ---- 真实备婚进度：5 段独立分段轨 + 里程碑节点（只渲染后端返回的 milestones） ---- */
    &__top-bar {
        display: flex;
        justify-content: flex-end;
        margin-bottom: var(--sp-2);
    }

    &__switch {
        display: inline-flex;
        align-items: center;
        gap: 4rpx;
        min-height: 52rpx;
        padding: 0 var(--sp-2);
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-2);
        border: 1rpx solid var(--c-on-dark-fill-3);
        color: var(--c-brand-soft);
    }

    &__switch-text {
        font-size: var(--fs-xs);
        color: var(--c-brand-soft);
        letter-spacing: 0.03em;
    }

    &__progress {
        margin-top: 24rpx;
    }

    &__progress-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__progress-title {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        letter-spacing: 0.04em;
    }

    &__progress-pct {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        color: var(--c-brand-soft);
    }

    &__segs {
        display: flex;
        align-items: center;
        gap: var(--sp-1);
        margin-top: 12rpx;
    }

    &__seg {
        flex: 1;
        height: 6rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-2);
        transition: background 280ms var(--ease-out);

        &.is-done {
            background: var(--c-brand);
        }

        &.is-current {
            background: linear-gradient(90deg, var(--c-brand-soft) 0%, var(--c-on-dark-fill-3) 100%);
            animation: seg-breathe 2.4s ease-in-out infinite;
        }
    }

    &__steps {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 4rpx;
        margin-top: 16rpx;
    }

    &__step {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 8rpx;
    }

    &__step-dot {
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-3);
        border: 1rpx solid var(--c-on-dark-fill-3);
    }

    /* 已完成：金色实心；当前节点：金色描边空心 */
    &__step.is-done &__step-dot {
        background: var(--c-brand);
        border-color: var(--c-brand);
    }

    &__step.is-current &__step-dot {
        background: transparent;
        border-color: var(--c-brand);
    }

    &__step-label {
        font-size: var(--fs-18);
        color: var(--c-on-dark-2);
        text-align: center;
        line-height: var(--lh-tight);
    }

    &__step-date {
        font-family: var(--font-serif);
        font-size: var(--fs-16);
        color: var(--c-on-dark-2);
        letter-spacing: 0.02em;
        line-height: var(--lh-none);
        white-space: nowrap;
        opacity: 0.7;
    }

    &__step.is-done &__step-label,
    &__step.is-current &__step-label,
    &__step.is-done &__step-date,
    &__step.is-current &__step-date {
        color: var(--c-brand-soft);
    }

    &__foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-top: 23rpx;
        gap: var(--sp-2);
    }

    &__foot-todo {
        display: inline-flex;
        align-items: center;
        gap: 4rpx;
        min-width: 0;
        color: var(--c-on-dark-2);

        &--tappable {
            min-height: 56rpx;
        }
    }

    &__foot-text {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        letter-spacing: 0.03em;
    }

    &__foot-venue {
        font-size: var(--fs-xs);
        color: var(--c-brand-soft);
        flex: none;
    }

    /* 无婚期：同一张深色卡换成引导，不换版式 */
    &--empty {
        display: flex;
        flex-direction: column;
        gap: var(--sp-2);
    }

    &__empty-title {
        margin-top: 8rpx;
        font-size: var(--fs-lg);
        font-weight: var(--fw-medium);
        color: var(--c-on-dark);
    }

    &__empty-desc {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        line-height: var(--lh-body);
    }

    &__empty-action {
        margin-top: var(--sp-2);
        display: flex;
        justify-content: flex-start;
    }

    &--sk {
        display: flex;
        flex-direction: column;
        gap: var(--sp-3);
    }
}

/* 深色卡内骨架用白色低透明度，不用灰块（灰块在墨黑上会脏） */
.sk {
    border-radius: var(--r-xs);
    background: var(--c-on-dark-fill-3);

    &--label {
        width: 45%;
        height: 20rpx;
    }

    &--num {
        width: 38%;
        height: 60rpx;
    }

    &--foot {
        width: 65%;
        height: 20rpx;
    }
}

.inline-note {
    margin: 20rpx 30rpx 0;
    min-height: 80rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: var(--r-sm);
    border: 1rpx dashed var(--c-control-border);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

/* ---------------- 四维资产 ---------------- */
.metrics {
    margin: 23rpx 30rpx 0;
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
    border-radius: var(--r-lg);
    display: flex;
    padding: 27rpx 0; /* 设计稿 14px */
}

.metric {
    flex: 1;
    text-align: center;
    position: relative;
    min-height: 88rpx;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;

    & + &::before {
        content: '';
        position: absolute;
        left: 0;
        top: 8rpx;
        bottom: 8rpx;
        width: 1rpx;
        background: var(--c-line);
    }

    &__value-wrap {
        position: relative;
        display: inline-flex;
        align-items: flex-start;
    }

    &__value {
        display: inline-flex;
        align-items: baseline;
        min-width: 2ch;
        font-family: var(--font-serif);
        font-size: var(--fs-33); /* 设计稿 17px */
        font-weight: var(--fw-medium);
        color: var(--c-ink);
        line-height: var(--lh-tight);
    }

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: var(--c-danger);
        margin-left: 6rpx;
        margin-top: 2rpx;
    }

    &__label {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        letter-spacing: 0.05em;
    }
}

/* ---------------- 面板 ---------------- */
.panel {
    margin: 23rpx 30rpx 0;
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    border-radius: var(--r-20); /* 同心圆角：面板 20 → 图标底块 --r-16 */
    box-shadow: var(--shadow-card);
    overflow: hidden;

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 27rpx 29rpx 0; /* 设计稿 14px 15px 0 */
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        letter-spacing: 0.03em;
        color: var(--c-ink);
    }

    &__more {
        display: flex;
        align-items: center;
        gap: 4rpx;
        min-height: 60rpx;
        /* 箭头与「全部订单」同色；.panel__more-text 自己声明了 --c-ink-3 */
        color: var(--c-ink-3);
    }

    &__more-text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

/* 订单五格：轻量入口条 —— 不做逐格底色，只保留图标 + 红点/金色小数字 */
.order-row {
    display: flex;
    margin: 18rpx 24rpx 0;
    padding: 16rpx 0 20rpx;
    border-top: 1rpx solid var(--c-line);

    &--sk {
        pointer-events: none;
    }
}

.order-cell {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 12rpx;
    min-height: 88rpx;
    padding: 4rpx 0;

    &__sk-ic {
        width: 40rpx;
        height: 40rpx;
        border-radius: var(--r-xs);
        background: var(--c-surface-2);
    }

    &__sk-label {
        width: 44rpx;
        height: 20rpx;
        border-radius: var(--r-xs);
        background: var(--c-surface-2);
    }

    &__ic {
        position: relative;
        height: 40rpx; /* 设计稿 21px */
        display: flex;
        align-items: center;
        justify-content: center;
        /* 订单状态图标；角标文字 .order-cell__num-text 自己声明了 --c-ink-inverse */
        color: var(--c-ink-2);
    }

    &__num {
        position: absolute;
        top: -12rpx;
        right: -18rpx;
        min-width: 27rpx;
        height: 27rpx;
        padding: 0 7rpx;
        border-radius: var(--r-pill);
        background: var(--c-danger);
        display: flex;
        align-items: center;
        justify-content: center;
        border: 2rpx solid var(--c-surface);

        &--urgent {
            background: var(--c-danger);
        }

        /* 非紧急状态只留金色小数字，不加底色（减重，避免五个角标堆成噪声） */
        &--calm {
            top: -6rpx;
            right: -12rpx;
            min-width: 0;
            height: auto;
            padding: 0;
            border: 0;
            background: transparent;
        }
    }

    &__num-text {
        font-size: var(--fs-xs);
        /* 深底角标：浅色模式白字，深色模式墨字（--c-on-danger 两套均已核过对比度） */
        color: var(--c-on-danger);
        line-height: var(--lh-none);

        &--calm {
            color: var(--c-brand-text);
        }
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
        letter-spacing: 0.03em;
    }
}

.order-empty {
    /* 空态文字与箭头同为 --c-ink-3；.order-empty__text 自己声明了颜色 */
    color: var(--c-ink-3);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
    min-height: 108rpx;
    padding: 0 29rpx 23rpx;

    &__text {
        font-size: var(--fs-md);
        color: var(--c-ink-3);
    }
}

/* 待评价轻量引导条：贴在订单五格下方 */
.order-tip {
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 24rpx 22rpx;
    padding: 16rpx var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-brand-bg);
    border: 1rpx solid var(--c-primary-border);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
        letter-spacing: 0.02em;
    }
}

/* ---------------- 纵向列表 ---------------- */
.rows {
    padding: 0 29rpx; /* 设计稿 15px */
}

.lrow {
    display: flex;
    align-items: center;
    gap: 21rpx; /* 设计稿 11px */
    /* 左侧行图标；.lrow__label / __sub / __tag 都自带颜色 */
    color: var(--c-ink-2);
    min-height: 96rpx; /* 设计稿 14px padding + 内容 */
    padding: 27rpx 0;
    border-bottom: 1rpx solid var(--c-line);
    transform-origin: center center;

    &--last {
        border-bottom: 0;
    }

    &--btn {
        width: 100%;
        box-sizing: border-box;
        margin: 0;
        padding: 27rpx 0;
        background: transparent;
        border: none;
        border-bottom: 1rpx solid var(--c-line);
        border-radius: 0;
        text-align: left;
        line-height: var(--lh-tight);
        font-size: inherit;
        &::after {
            border: none;
        }
        &.lrow--last {
            border-bottom: 0;
        }
    }

    /* 图标盒：60rpx 圆角方底，同心圆角 20 − 4 = --r-16；颜色固定 --c-brand-text */
    &__ic {
        width: 60rpx;
        height: 60rpx;
        flex: none;
        border-radius: var(--r-16);
        background: var(--c-surface-2);
        color: var(--c-brand-text);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__txt {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__head {
        display: flex;
        align-items: center;
        gap: 12rpx;
        min-width: 0;
    }

    &__label {
        font-size: var(--fs-md);
        color: var(--c-ink);
        letter-spacing: 0.02em;
    }

    &__sub {
        display: block;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        line-height: var(--lh-tight);
    }

    /* 工作人员金标：身份提示，不是状态 */
    &__tag {
        height: 29rpx;
        padding: 0 10rpx;
        border-radius: var(--r-xs);
        background: var(--c-brand-bg);
        border: 1rpx solid var(--c-primary-border);
        color: var(--c-brand-text);
        font-size: var(--fs-xs);
        line-height: 27rpx;
        letter-spacing: 0.05em;
        flex: none;
    }

    &__val {
        display: flex;
        align-items: center;
        gap: 8rpx;
        flex: none;
        /* 右侧箭头单独一色，覆盖 .lrow 继承下来的 --c-ink-2 */
        color: var(--c-ink-3);
    }

    &__val-text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    /* 入口角标：比 tabbar 的大 4rpx，行高 96rpx 有空间，不必像图标角标那样裁到最小 */
    &__badge {
        min-width: 34rpx;
        height: 34rpx;
        padding: 0 10rpx;
        box-sizing: border-box;
        border-radius: var(--r-pill);
        background: var(--c-danger);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__badge-text {
        font-size: var(--fs-20);
        font-weight: var(--fw-semibold);
        color: var(--c-on-danger);
        line-height: var(--lh-none);
    }
}

.ver {
    display: block;
    text-align: center;
    padding: 35rpx 0 8rpx; /* 设计稿 18px 0 4px */
    font-family: var(--font-serif);
    font-size: var(--fs-xs);
    letter-spacing: 0.2em;
    color: var(--c-ink-3);
}

@keyframes seg-breathe {
    0%,
    100% {
        opacity: 1;
    }
    50% {
        opacity: 0.55;
    }
}

/* ---------------- 切换场次抽屉 ---------------- */
.wsel {
    display: flex;
    flex-direction: column;
    padding-top: var(--sp-1);

    &__item {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        padding: var(--sp-3) var(--sp-2);
        border-radius: var(--r-16);
        border: 1rpx solid transparent;

        & + & {
            margin-top: var(--sp-1);
        }

        &.is-on {
            background: var(--c-brand-bg);
            border-color: var(--c-primary-border);
        }
    }

    &__main {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__meta {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        font-family: var(--font-serif);
    }

    &__stage {
        flex: none;
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
    }
}

/* ---------------- 待确认事项抽屉 ---------------- */
.tdl {
    display: flex;
    flex-direction: column;
    padding-top: var(--sp-1);

    &__item {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        padding: var(--sp-3) 0;
        border-bottom: 1rpx solid var(--c-line);
        color: var(--c-ink-3);

        &:last-child {
            border-bottom: 0;
        }
    }

    &__ic {
        width: 60rpx;
        height: 60rpx;
        flex: none;
        border-radius: var(--r-16);
        background: var(--c-surface-2);
        color: var(--c-brand-text);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__txt {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__label {
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }

    &__sub {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__empty {
        display: block;
        padding: var(--sp-6) 0;
        text-align: center;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}
</style>
