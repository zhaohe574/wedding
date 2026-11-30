<template>
    <page-shell
        title="经营驾驶舱"
        bg="page"
        :show-back="true"
        :pull-refresh="true"
        @refresh="onRefresh"
    >
        <view class="page-wrap board">
            <view v-if="phase === 'loading' || phase === 'idle'">
                <base-skeleton :rows="4" variant="card" />
            </view>

            <base-empty
                v-else-if="phase === 'denied'"
                status="empty"
                :empty-icon="deniedView.icon"
                :empty-text="deniedView.title"
                :desc="deniedView.desc"
                :action-text="deniedView.action"
                show-action
                fixed
                @action="onDeniedAction"
            />

            <base-empty
                v-else-if="phase === 'error'"
                status="error"
                :error-kind="view?.errorKind || 'unknown'"
                :error-text="view?.title"
                :desc="view?.desc"
                :primary-action="view?.primaryAction"
                fixed
                @primary="onPrimary"
                @retry="reload"
            />

            <template v-else>
                <!-- 部分节点失败：只渲染成功块，失败块不拿 0 冒充 -->
                <view
                    v-if="partialFailed"
                    class="partial"
                    hover-class="is-pressed"
                    @tap="reload"
                >
                    <text class="partial__text">部分数据加载失败 · 点击重试</text>
                </view>

                <!-- 周期：4 档预设，切换期间保留已有视图 -->
                <view class="period-bar" :class="{ 'is-busy': switching }">
                    <view
                        v-for="p in PERIODS"
                        :key="p.key"
                        class="period-bar__item"
                        :class="{ 'is-active': p.key === activePeriod }"
                        hover-class="is-pressed"
                        @tap="onPeriod(p.key)"
                    >
                        <text class="period-bar__text">{{ p.label }}</text>
                    </view>
                </view>

                <!-- 收入：深墨主卡，一眼看到本期净收入与环比 -->
                <view v-if="overviewOk" class="income">
                    <view class="income__top">
                        <text class="income__label">本期净收入</text>
                        <text class="income__period t-num">{{ periodText }}</text>
                    </view>

                    <view class="income__value">
                        <rolling-number
                            :value="netIncome"
                            prefix="¥"
                            :decimals="2"
                            :thousands="true"
                            :min-chars="5"
                        />
                    </view>

                    <view class="income__growth" :class="growthClass(overview.income_growth)">
                        <tn-icon
                            :name="growthIcon(overview.income_growth)"
                            :size="20"
                            class="income__growth-icon"
                        />
                        <text class="income__growth-text t-num">
                            {{ growthText(overview.income_growth) }} 收款环比
                        </text>
                    </view>

                    <!-- 2×2：金额不再挤在 4 列里换行 -->
                    <view class="income__grid">
                        <view v-for="m in incomeRows" :key="m.key" class="income-stat">
                            <text class="income-stat__label">{{ m.label }}</text>
                            <text class="income-stat__num t-num">{{ m.value }}</text>
                        </view>
                    </view>

                    <view class="income__foot">
                        <view class="income-foot">
                            <text class="income-foot__label">人员结算</text>
                            <text class="income-foot__num t-num">
                                {{ money(overview.total_settlement) }}
                            </text>
                        </view>
                        <view class="income-foot">
                            <text class="income-foot__label">平台留存</text>
                            <text class="income-foot__num t-num">
                                {{ money(overview.platform_net_retained) }}
                            </text>
                        </view>
                    </view>
                </view>

                <!-- 收款趋势：纯 CSS 柱图，点柱看当日/当段金额 -->
                <template v-if="trendOk && trendBars.length">
                    <section-header title="收款趋势" :subtitle="selectedBarText" />
                    <base-card>
                        <view class="bars">
                            <view
                                v-for="(b, i) in trendBars"
                                :key="b.start + '-' + i"
                                class="bars__col"
                                hover-class="is-pressed"
                                @tap="onBarTap(i)"
                            >
                                <view class="bars__slot">
                                    <view
                                        class="bars__fill"
                                        :class="{ 'is-active': i === resolvedBarIndex }"
                                        :style="{ transform: `scaleY(${barScale(b.value)})` }"
                                    />
                                </view>
                            </view>
                        </view>
                        <view class="bars__axis">
                            <text class="bars__axis-text t-num">{{ trendAxis[0] }}</text>
                            <text class="bars__axis-text t-num">{{ trendAxis[1] }}</text>
                            <text class="bars__axis-text t-num">{{ trendAxis[2] }}</text>
                        </view>
                    </base-card>
                </template>

                <!-- 团队与档期：4 项统计 + 20 格占用槽合成一张卡 -->
                <template v-if="teamOk">
                    <section-header title="团队与档期" :bar="true" />
                    <base-card>
                        <view class="team-sum">
                            <view v-for="s in teamRows" :key="s.key" class="team-sum__item">
                                <text class="team-sum__num t-num">{{ s.value }}</text>
                                <text class="team-sum__label">{{ s.label }}</text>
                            </view>
                        </view>

                        <view class="rate">
                            <view class="rate__head">
                                <text class="rate__label">
                                    {{ capacity.month_label || '本月' }} 档期占用
                                </text>
                                <text class="rate__value t-num">{{ capacityRateText }}%</text>
                            </view>

                            <!-- 20 格刻度：填充层只做 scaleX，刻度缝永远可见 -->
                            <view class="rate__track" aria-hidden="true">
                                <view
                                    class="rate__fill"
                                    :style="{ transform: `scaleX(${capacityScale})` }"
                                />
                                <view class="rate__gaps">
                                    <view v-for="i in CAPACITY_SLOTS" :key="i" class="rate__gap" />
                                </view>
                            </view>

                            <text class="rate__hint t-num">
                                已占 {{ capacity.month_occupied_slots ?? 0 }} / 可接
                                {{ capacity.month_total_slots ?? 0 }} · 可约
                                {{ capacityAvailableSlots }}
                            </text>
                        </view>
                    </base-card>
                </template>

                <!-- 待处理：2×2 语义指标，一屏扫清 -->
                <template v-if="teamOk">
                    <section-header title="待处理" :subtitle="todoSubtitle" />
                    <base-card>
                        <view class="todo">
                            <view v-for="t in todoRows" :key="t.key" class="todo__cell">
                                <text
                                    class="todo__num t-num"
                                    :class="t.value > 0 ? `todo__num--${t.tone}` : 'todo__num--zero'"
                                >
                                    {{ t.value }}
                                </text>
                                <text class="todo__label">{{ t.label }}</text>
                            </view>
                        </view>
                    </base-card>
                </template>

                <!-- 成员负载：单张列表卡 + 分类 / 负载标签 -->
                <template v-if="teamOk && members.length">
                    <section-header title="成员负载" subtitle="未来 30 天档期与近 30 天单量" />
                    <base-card compact>
                        <view class="members" :class="{ stagger: staggerIn, 'is-in': staggerIn }">
                            <view
                                v-for="(m, index) in members"
                                :key="m.id"
                                class="member"
                                :style="{ '--i': index }"
                            >
                                <image
                                    v-if="m.avatar && !failedAvatarIds.includes(Number(m.id))"
                                    class="member__avatar"
                                    :src="m.avatar"
                                    mode="aspectFill"
                                    aria-label="头像"
                                    @error="onAvatarError(m.id)"
                                />
                                <view v-else class="member__avatar member__avatar--text">
                                    <text class="member__initial">
                                        {{ String(m.name || '员').slice(0, 1) }}
                                    </text>
                                </view>

                                <view class="member__body">
                                    <view class="member__name-row">
                                        <text class="member__name ellipsis">{{ m.name }}</text>
                                        <status-tag
                                            v-if="m.category_name"
                                            :label="m.category_name"
                                            tone="neutral"
                                            size="sm"
                                            :dot="false"
                                        />
                                        <status-tag
                                            :label="m.load_level"
                                            :tone="loadTone(m.load_level)"
                                            size="sm"
                                            :dot="false"
                                        />
                                    </view>
                                    <text class="member__meta t-num">
                                        近 30 天 {{ m.recent_order_count ?? 0 }} 单 · 待跟进
                                        {{ m.follow_up_count ?? 0 }}
                                    </text>
                                </view>

                                <view class="member__slots">
                                    <text class="member__slots-num t-num">
                                        {{ m.upcoming_booked_slots ?? 0 }}
                                    </text>
                                    <text class="member__slots-unit">档</text>
                                </view>
                            </view>
                        </view>
                    </base-card>
                </template>
            </template>
        </view>
        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 经营驾驶舱（管理员）。
 *
 * 小程序用户没有后台 token，服务端用「la_admin.user_id 绑定 + la_system_menu 节点」做鉴权桥接，
 * 所以这里先问 /dashboard/access 再决定是画数据还是画「无权限」——不发无谓的 403 请求。
 *
 * 链路纪律：
 *  - 未登录不发 401 探测请求，直接进入 unauth 拒绝态并给「去登录」；
 *  - access 下发的 permissions 决定只请求哪些节点，避免逐块 403；
 *  - 请求序号单调递增，快速切周期 / 下拉刷新时旧响应直接丢弃；
 *  - 分块成败独立记录，部分失败只渲染成功块并给行内重试，绝不用 0 冒充失败数据。
 */
import { computed, onUnmounted, reactive, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import {
    getDashboardAccess,
    getDashboardIncomeTrend,
    getDashboardOverview,
    getDashboardTeamOverview,
    type DashboardAccessResult
} from '@/api/staff-center'
import { FB } from '@/constants/feedback'
import { formatMoney } from '@shared/utils/format'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { isApiError } from '@/request/error'
import { toLogin } from '@/utils/login'
import { useUserStore } from '@/stores/user'
import type { LoadPhase } from '@/api/types'

type Phase = LoadPhase | 'denied'
type DeniedReason = 'unauth' | 'disabled' | 'no_permission'
type PeriodKey = 'month' | 'last_month' | '7d' | '30d'
type BlockKey = 'overview' | 'team' | 'trend'

/** 产能刻度槽格数：20 格 = 5% 一格，只用 transform 推进，不做宽度动画 */
const CAPACITY_SLOTS = 20

const PERIODS: ReadonlyArray<{ key: PeriodKey; label: string }> = [
    { key: 'month', label: '本月' },
    { key: 'last_month', label: '上月' },
    { key: '7d', label: '近 7 天' },
    { key: '30d', label: '近 30 天' }
]

const userStore = useUserStore()

const phase = ref<Phase>('idle')
const rawError = ref<unknown>(null)
const deniedReason = ref<DeniedReason>('no_permission')
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: false }))

const overview = reactive<Record<string, any>>({})
const capacity = reactive<Record<string, any>>({})
const team = reactive<Record<string, any>>({})
const todo = reactive<Record<string, any>>({})
const members = ref<any[]>([])

const overviewOk = ref(false)
const teamOk = ref(false)
const trendOk = ref(false)
const partialFailed = ref(false)

const activePeriod = ref<PeriodKey>('month')
const activeRange = ref(periodRange('month'))
const switching = ref(false)
const failedAvatarIds = ref<number[]>([])

/** 收款趋势原始日数据（{ 'YYYY-MM-DD': amount }） */
const trendData = ref<Record<string, number>>({})
const activeBarIndex = ref(-1)

/** 请求序号：只有最新一次请求允许写状态 */
let requestSeq = 0
/** 上次加载时的登录 token：onShow 用来识别登录态变化 */
let lastToken: string | null = null

/* ---------------- 周期计算（本地时区，纯日期字符串） ---------------- */

function pad2(n: number): string {
    return n < 10 ? `0${n}` : String(n)
}

function toDateStr(d: Date): string {
    return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`
}

function periodRange(key: PeriodKey): { start_date: string; end_date: string } {
    const now = new Date()
    if (key === 'last_month') {
        const start = new Date(now.getFullYear(), now.getMonth() - 1, 1)
        const end = new Date(now.getFullYear(), now.getMonth(), 0)
        return { start_date: toDateStr(start), end_date: toDateStr(end) }
    }
    if (key === '7d' || key === '30d') {
        const start = new Date(now.getFullYear(), now.getMonth(), now.getDate())
        start.setDate(start.getDate() - (key === '7d' ? 6 : 29))
        return { start_date: toDateStr(start), end_date: toDateStr(now) }
    }
    const monthStart = new Date(now.getFullYear(), now.getMonth(), 1)
    return { start_date: toDateStr(monthStart), end_date: toDateStr(now) }
}

const periodText = computed(() => {
    const p = overview.period || {}
    if (p.start_date && p.end_date) return `${p.start_date} 至 ${p.end_date}`
    return `${activeRange.value.start_date} 至 ${activeRange.value.end_date}`
})

/* ---------------- 数值 ---------------- */

/** 净收入必须落到有限数：接口可能回字符串 / null，rolling-number 收到 NaN 会渲染异常 */
const netIncome = computed(() => {
    const n = Number(overview.net_income)
    return Number.isFinite(n) ? n : 0
})

const incomeRows = computed(() => [
    { key: 'income', label: '平台收款', value: money(overview.total_income) },
    { key: 'refund', label: '订单退款', value: money(overview.total_refund) },
    { key: 'orders', label: '成交单数', value: String(overview.receipt_order_count ?? 0) },
    { key: 'avg', label: '客单价', value: money(overview.avg_order_amount) }
])

const teamRows = computed(() => [
    { key: 'total', label: '人员总数', value: team.total_staff ?? 0 },
    { key: 'active', label: '在职可接单', value: team.active_staff ?? 0 },
    { key: 'recommend', label: '推荐位', value: team.recommended_staff ?? 0 },
    { key: 'booked', label: '已订档期', value: capacity.month_booked_slots ?? 0 }
])

const todoRows = computed(() => [
    { key: 'confirm', label: '待确认订单', value: Number(todo.pending_confirm ?? 0), tone: 'danger' },
    { key: 'pay', label: '待支付订单', value: Number(todo.pending_pay ?? 0), tone: 'danger' },
    { key: 'service', label: '服务中订单', value: Number(todo.in_service ?? 0), tone: 'brand' },
    { key: 'waitlist', label: '候补待跟进', value: Number(todo.waitlist_total ?? 0), tone: 'warning' }
])

const todoSubtitle = computed(() => {
    const total = Number(todo.total)
    return Number.isFinite(total) && total > 0 ? `共 ${total} 项待跟进` : '暂无待办'
})

/** 占用率：优先 booking_rate，缺失时用 已占/总档期 兜底，全部夹在 0–100 */
const capacityRate = computed(() => {
    const rate = Number(capacity.booking_rate)
    if (Number.isFinite(rate) && rate > 0) return Math.min(100, rate)
    const occupied = Number(capacity.month_occupied_slots)
    const total = Number(capacity.month_total_slots)
    if (Number.isFinite(occupied) && Number.isFinite(total) && total > 0) {
        return Math.min(100, Math.max(0, (occupied / total) * 100))
    }
    return 0
})

const capacityScale = computed(() => capacityRate.value / 100)
/** 与后台 booking_rate 同口径：1 位小数且自动去掉 .0 */
const capacityRateText = computed(() => Number(capacityRate.value.toFixed(1)))

/** 可约余量：优先服务端 month_available_slots，缺失时用 可接 - 已占 兜底 */
const capacityAvailableSlots = computed(() => {
    const raw = Number(capacity.month_available_slots)
    if (Number.isFinite(raw)) return Math.max(0, raw)
    return Math.max(
        0,
        Number(capacity.month_total_slots ?? 0) - Number(capacity.month_occupied_slots ?? 0)
    )
})

/** 金额：支持负数与非有限数；过万折成「万」，避免驾驶舱里一排 6 位数挤爆 */
function money(v: any) {
    const n = Number(v)
    if (!Number.isFinite(n)) return '¥0.00'
    if (Math.abs(n) >= 10000) {
        return `${n < 0 ? '-' : ''}${formatMoney(Math.abs(n) / 10000, { symbol: '¥' })} 万`
    }
    return formatMoney(n, { symbol: '¥' })
}

function growthIcon(v: any) {
    const n = Number(v || 0)
    if (n > 0) return 'up'
    if (n < 0) return 'down'
    return 'right'
}

function growthClass(v: any) {
    const n = Number(v || 0)
    if (n > 0) return 'income__growth--up'
    if (n < 0) return 'income__growth--down'
    return 'income__growth--flat'
}

function growthText(v: any) {
    const n = Number(v || 0)
    const sign = n > 0 ? '+' : ''
    return `${sign}${n}%`
}

function loadTone(level: string): 'danger' | 'warning' | 'success' {
    if (level === '高负载') return 'danger'
    if (level === '平稳') return 'warning'
    return 'success'
}

/* ---------------- 趋势柱（>14 天聚合成 ≤12 桶，避免 31 根细柱点不中） ---------------- */

interface TrendBar {
    start: string
    end: string
    value: number
}

function shortDate(date: string): string {
    return date.length > 5 ? date.slice(5) : date
}

const trendBars = computed<TrendBar[]>(() => {
    const entries = Object.keys(trendData.value)
        .filter((key) => /^\d{4}-\d{2}-\d{2}$/.test(key))
        .sort()
        .map((date) => ({ date, value: Number(trendData.value[date]) || 0 }))

    if (!entries.length) return []
    if (entries.length <= 14) {
        return entries.map((item) => ({
            start: item.date,
            end: item.date,
            value: item.value
        }))
    }

    const bucketSize = Math.ceil(entries.length / 12)
    const bars: TrendBar[] = []
    for (let i = 0; i < entries.length; i += bucketSize) {
        const chunk = entries.slice(i, i + bucketSize)
        bars.push({
            start: chunk[0].date,
            end: chunk[chunk.length - 1].date,
            value: chunk.reduce((sum, item) => sum + item.value, 0)
        })
    }
    return bars
})

const trendMax = computed(() => trendBars.value.reduce((max, bar) => Math.max(max, bar.value), 0))

/** 全期为 0 时不伪造高度；非零柱给最小可见比例，避免 1 元柱完全看不见 */
function barScale(value: number): number {
    if (!Number.isFinite(value) || value <= 0) return 0
    if (trendMax.value <= 0) return 0
    return Math.max(0.06, Math.min(1, value / trendMax.value))
}

const resolvedBarIndex = computed(() => {
    const last = trendBars.value.length - 1
    if (last < 0) return -1
    return activeBarIndex.value >= 0 && activeBarIndex.value <= last
        ? activeBarIndex.value
        : last
})

const selectedBarText = computed(() => {
    const bar = trendBars.value[resolvedBarIndex.value]
    if (!bar) return ''
    const range = bar.start === bar.end ? bar.start : `${bar.start} ~ ${bar.end}`
    return `${range} · ${money(bar.value)}`
})

const trendAxis = computed<[string, string, string]>(() => {
    const bars = trendBars.value
    if (!bars.length) return ['', '', '']
    const mid = bars[Math.floor((bars.length - 1) / 2)]
    return [shortDate(bars[0].start), shortDate(mid.start), shortDate(bars[bars.length - 1].end)]
})

function onBarTap(index: number) {
    activeBarIndex.value = index
}

/* ---------------- 拒绝态文案 ---------------- */

const deniedView = computed(() => {
    if (deniedReason.value === 'unauth') {
        return {
            icon: 'empty-permission',
            title: FB.EMPTY_LOGIN,
            desc: '请先登录后再查看经营驾驶舱',
            action: FB.ACTION_LOGIN
        }
    }
    return {
        icon: 'empty-permission',
        title: FB.EMPTY_PERMISSION,
        desc:
            deniedReason.value === 'disabled'
                ? '经营驾驶舱暂未开放，请联系管理员'
                : '经营数据仅对已授权管理员开放',
        action: getCurrentPages().length > 1 ? FB.ACTION_BACK : FB.ACTION_HOME
    }
})

/* ---------------- 错峰入场（§3.3）：成员列表共用一条计时器，卸载时清理 ---------------- */
const staggerIn = ref(false)
let staggerTimer: ReturnType<typeof setTimeout> | null = null

function playStagger(): void {
    if (staggerIn.value || staggerTimer) return
    staggerTimer = setTimeout(() => {
        staggerTimer = null
        staggerIn.value = true
    }, 40)
}

onUnmounted(() => {
    if (staggerTimer) clearTimeout(staggerTimer)
})

/* ---------------- 动作 ---------------- */

function goBackHome() {
    if (getCurrentPages().length > 1) {
        uni.navigateBack()
        return
    }
    uni.switchTab({ url: '/pages/index/index' })
}

function onDeniedAction() {
    if (deniedReason.value === 'unauth') {
        toLogin()
        return
    }
    goBackHome()
}

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        reload()
        return
    }
    if (kind === 'reselect' || kind === 'back') {
        goBackHome()
        return
    }
    if (kind === 'login') {
        toLogin()
        return
    }
    if (kind === 'contact') {
        uni.navigateTo({ url: '/pages/customer-service/customer-service' })
    }
}

function reload() {
    load({ keepView: phase.value === 'ready' })
}

function onPeriod(key: PeriodKey) {
    if (switching.value || key === activePeriod.value) return
    activePeriod.value = key
    load({ keepView: phase.value === 'ready' })
}

function onAvatarError(id: number) {
    const key = Number(id)
    if (!failedAvatarIds.value.includes(key)) failedAvatarIds.value.push(key)
}

/* ---------------- 取数 ---------------- */

function assign(target: Record<string, any>, src: any) {
    Object.keys(target).forEach((k) => delete target[k])
    if (src && typeof src === 'object') Object.assign(target, src)
}

function resetData() {
    assign(overview, {})
    assign(team, {})
    assign(capacity, {})
    assign(todo, {})
    members.value = []
    trendData.value = {}
    failedAvatarIds.value = []
    overviewOk.value = false
    teamOk.value = false
    trendOk.value = false
    partialFailed.value = false
    activeBarIndex.value = -1
}

async function load(options: { keepView?: boolean } = {}) {
    const seq = ++requestSeq
    const token = userStore.token
    lastToken = token

    // 未登录：不发 401 探测请求，直接落到登录引导
    if (!userStore.isLogin || !token) {
        resetData()
        deniedReason.value = 'unauth'
        phase.value = 'denied'
        switching.value = false
        return
    }

    if (options.keepView && phase.value === 'ready') {
        switching.value = true
    } else {
        phase.value = 'loading'
    }
    rawError.value = null

    try {
        const access = ((await getDashboardAccess()) || { can_view: false }) as DashboardAccessResult
        if (seq !== requestSeq) return

        if (!access.can_view) {
            resetData()
            deniedReason.value = access.feature_enabled === false ? 'disabled' : 'no_permission'
            phase.value = 'denied'
            return
        }

        // 未下发 permissions 的旧后端：默认允许 overview / team；趋势无显式字段时跟随 overview
        const permissions = access.permissions
        const allowOverview = permissions?.overview !== false
        const allowTeam = permissions?.team_overview !== false
        const allowTrend = permissions
            ? permissions.income_trend === true ||
              (permissions.income_trend === undefined && permissions.overview !== false)
            : true

        const range = periodRange(activePeriod.value)
        activeRange.value = range

        const ok: Record<BlockKey, boolean> = { overview: false, team: false, trend: false }
        const requested: BlockKey[] = []
        let firstError: unknown = null
        const tasks: Array<Promise<void>> = []

        if (allowOverview) {
            requested.push('overview')
            tasks.push(
                getDashboardOverview(range)
                    .then((res) => {
                        if (seq !== requestSeq) return
                        assign(overview, res)
                        ok.overview = true
                    })
                    .catch((e) => {
                        if (seq !== requestSeq) return
                        firstError = firstError ?? e
                    })
            )
        }

        if (allowTeam) {
            requested.push('team')
            tasks.push(
                getDashboardTeamOverview({ end_date: range.end_date })
                    .then((res) => {
                        if (seq !== requestSeq) return
                        assign(team, res?.team)
                        assign(capacity, res?.capacity)
                        assign(todo, res?.todo)
                        members.value = Array.isArray(res?.members) ? res.members : []
                        failedAvatarIds.value = []
                        ok.team = true
                    })
                    .catch((e) => {
                        if (seq !== requestSeq) return
                        firstError = firstError ?? e
                    })
            )
        }

        if (allowTrend) {
            requested.push('trend')
            tasks.push(
                getDashboardIncomeTrend({ type: 'daily', ...range })
                    .then((res) => {
                        if (seq !== requestSeq) return
                        trendData.value =
                            res?.data && typeof res.data === 'object' ? res.data : {}
                        activeBarIndex.value = -1
                        ok.trend = true
                    })
                    .catch((e) => {
                        if (seq !== requestSeq) return
                        firstError = firstError ?? e
                    })
            )
        }

        await Promise.all(tasks)
        if (seq !== requestSeq) return

        overviewOk.value = ok.overview
        teamOk.value = ok.team
        trendOk.value = ok.trend

        const failed = requested.filter((block) => !ok[block])
        if (requested.length > 0 && failed.length === requested.length) {
            if (!userStore.isLogin || (isApiError(firstError) && firstError.retryStrategy === 'relogin')) {
                resetData()
                deniedReason.value = 'unauth'
                phase.value = 'denied'
                return
            }
            // 全部授权块都失败才算整页错误
            rawError.value = firstError || new Error('dashboard unavailable')
            phase.value = 'error'
            return
        }

        partialFailed.value = failed.length > 0
        phase.value = 'ready'
        if (ok.team) playStagger()
    } catch (e) {
        if (seq !== requestSeq) return
        if (!userStore.isLogin || (isApiError(e) && e.retryStrategy === 'relogin')) {
            resetData()
            deniedReason.value = 'unauth'
            phase.value = 'denied'
            return
        }
        rawError.value = e
        phase.value = 'error'
    } finally {
        if (seq === requestSeq) switching.value = false
    }
}

onLoad(() => load())

/**
 * 回到页面：
 *  - 此前是未登录拒绝态且现在已登录 → 重新加载；
 *  - token 变了（换账号 / 重新登录）→ 重新加载，避免拿到上一个账号的看板。
 */
onShow(() => {
    const token = userStore.token
    if (!userStore.isLogin) {
        // 登出时作废在途请求，避免旧响应把页面又写回 ready
        requestSeq += 1
        switching.value = false
        if (phase.value !== 'denied' || deniedReason.value !== 'unauth') {
            resetData()
            deniedReason.value = 'unauth'
            phase.value = 'denied'
        }
        return
    }
    if (phase.value === 'denied' && deniedReason.value === 'unauth') {
        load()
        return
    }
    if (token !== lastToken) load()
})

function onRefresh(done: () => void) {
    Promise.resolve(load({ keepView: phase.value === 'ready' })).finally(done)
}
</script>

<style lang="scss" scoped>
.board {
    padding: var(--sp-2) var(--page-gutter) calc(var(--sp-5) + var(--safe-bottom));
}

/* ---------------- 部分失败行内提示 ---------------- */
.partial {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 72rpx;
    margin-bottom: var(--sp-2);
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-warning-bg);
    border: 1rpx solid var(--c-warning-border);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-warning);
    }
}

/* ---------------- 周期切换（4 档胶囊分段） ---------------- */
.period-bar {
    display: flex;
    gap: 4rpx;
    padding: var(--sp-1);
    margin-bottom: var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);

    /* 刷新期间禁止重复连点，视图保持不动 */
    &.is-busy {
        opacity: 0.72;
        pointer-events: none;
    }

    &__item {
        flex: 1;
        min-width: 0;
        min-height: 88rpx;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: var(--r-pill);
        transition: background-color 180ms var(--ease-out);
    }

    &__item.is-active {
        background: var(--c-active-bg);
    }

    &__text {
        font-size: var(--fs-md);
        color: var(--c-ink-3);
        line-height: var(--lh-none);
    }

    &__item.is-active &__text {
        color: var(--c-active-fg);
        font-weight: var(--fw-medium);
    }
}

/* ---------------- 收入主卡（深墨层次卡） ---------------- */
.income {
    display: flex;
    flex-direction: column;
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(145deg, var(--c-dark-1), var(--c-dark-2));
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    animation: hero-in 320ms var(--ease-out) both;

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        letter-spacing: 0.04em;
    }

    &__period {
        flex: none;
        padding: 6rpx 16rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-1);
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
        white-space: nowrap;
    }

    &__value {
        display: block;
        max-width: 100%;
        margin-top: var(--sp-2);
        overflow: hidden;
        white-space: nowrap;
        font-family: var(--font-serif);
        font-size: var(--fs-number);
        font-weight: var(--fw-medium);
        line-height: var(--lh-none);
        color: var(--c-on-dark);
    }

    &__growth {
        display: inline-flex;
        align-items: center;
        align-self: flex-start;
        gap: var(--sp-1);
        margin-top: var(--sp-2);
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-2);

        &--up {
            /* 深墨底上浅色 --c-danger 对比不足，改用提亮的 on-dark 暖色 */
            color: var(--c-warning-on-dark);
        }

        &--down {
            color: var(--c-success-on-dark);
        }

        &--flat {
            color: var(--c-on-dark-2);
        }
    }

    &__growth-icon {
        color: inherit;
    }

    &__growth-text {
        font-size: var(--fs-xs);
        line-height: var(--lh-none);
    }

    &__grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: var(--sp-2);
        margin-top: var(--sp-4);
    }

    &__foot {
        display: flex;
        margin-top: var(--sp-3);
        padding-top: var(--sp-3);
        border-top: 1rpx solid var(--c-on-dark-fill-2);
    }
}

.income-stat {
    display: flex;
    flex-direction: column;
    gap: 4rpx;
    min-width: 0;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-on-dark-fill-1);

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-on-dark);
        overflow: hidden;
        white-space: nowrap;
        text-overflow: ellipsis;
    }
}

.income-foot {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;

    & + & {
        padding-left: var(--sp-3);
        border-left: 1rpx solid var(--c-on-dark-fill-2);
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        color: var(--c-on-dark);
    }
}

/* ---------------- 收款趋势柱图 ---------------- */
.bars {
    display: flex;
    align-items: flex-end;
    gap: 4rpx;

    &__col {
        flex: 1;
        min-width: 0;
        padding: 0 2rpx;
        border-radius: var(--r-xs);
    }

    &__slot {
        position: relative;
        height: 144rpx;
        display: flex;
        align-items: flex-end;

        /* 全线基准：全期为 0 时只留这条底线，不伪造高度 */
        &::after {
            content: '';
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 2rpx;
            background: var(--c-line);
        }
    }

    &__fill {
        width: 100%;
        height: 100%;
        transform-origin: bottom center;
        border-radius: var(--r-2) var(--r-2) 0 0;
        background: var(--c-line-strong);
        transition: transform 360ms var(--ease-decel), background-color 180ms var(--ease-out);
        will-change: transform;
    }

    &__fill.is-active {
        background: var(--c-brand-text);
    }

    &__axis {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        margin-top: var(--sp-2);
    }

    &__axis-text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        white-space: nowrap;
    }
}

/* ---------------- 团队与档期 ---------------- */
.team-sum {
    display: flex;

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: var(--sp-1);
        padding-bottom: var(--sp-3);

        & + & {
            border-left: 1rpx solid var(--c-line);
        }
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-brand-text);
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
        white-space: nowrap;
    }
}

/* ---------------- 档期占用（20 格刻度槽） ---------------- */
.rate {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    padding-top: var(--sp-3);
    border-top: 1rpx solid var(--c-line);

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__label {
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &__value {
        font-family: var(--font-serif);
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-brand-text);
    }

    &__track {
        position: relative;
        height: 40rpx;
        border-radius: var(--r-sm);
        background: var(--c-neutral-bg);
        overflow: hidden;
    }

    /* 填充层只动 transform，width 恒为 100%；刻度缝盖在它上面，已占/未占都清晰 */
    &__fill {
        position: absolute;
        top: 4rpx;
        bottom: 4rpx;
        left: 4rpx;
        right: 4rpx;
        z-index: 1;
        transform-origin: left center;
        border-radius: var(--r-2);
        background: var(--c-brand-text);
        transition: transform 720ms var(--ease-decel);
        will-change: transform;
    }

    &__gaps {
        position: absolute;
        top: 4rpx;
        bottom: 4rpx;
        left: 4rpx;
        right: 4rpx;
        z-index: 2;
        display: flex;
        pointer-events: none;
    }

    &__gap {
        flex: 1;
        min-width: 0;

        & + & {
            border-left: 4rpx solid var(--c-surface);
        }
    }

    &__hint {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

/* ---------------- 待处理（2×2） ---------------- */
.todo {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--sp-2);

    &__cell {
        display: flex;
        flex-direction: column;
        gap: 4rpx;
        padding: var(--sp-3);
        border-radius: var(--r-md);
        background: var(--c-surface-2);
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);

        &--zero {
            color: var(--c-ink-3);
        }

        &--danger {
            color: var(--c-danger);
        }

        &--warning {
            color: var(--c-warning);
        }

        &--brand {
            color: var(--c-brand-text);
        }
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }
}

/* ---------------- 成员负载（单卡分隔列表） ---------------- */
.members {
    display: flex;
    flex-direction: column;
}

.member {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    padding: var(--sp-3) 0;

    &:first-child {
        padding-top: 0;
    }

    &:last-child {
        padding-bottom: 0;
    }

    & + & {
        border-top: 1rpx solid var(--c-line);
    }

    &__avatar {
        width: 80rpx;
        height: 80rpx;
        flex: none;
        border-radius: var(--r-pill);
        background: var(--c-neutral-bg);

        &--text {
            display: flex;
            align-items: center;
            justify-content: center;
        }
    }

    &__initial {
        font-family: var(--font-serif);
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-brand-text);
    }

    &__body {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 6rpx;
    }

    &__name-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: var(--sp-1);
    }

    &__name {
        min-width: 0;
        max-width: 240rpx;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__meta {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__slots {
        flex: none;
        display: flex;
        align-items: baseline;
        gap: 4rpx;
    }

    &__slots-num {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        color: var(--c-brand-text);
    }

    &__slots-unit {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

@keyframes hero-in {
    from {
        opacity: 0;
        transform: translate3d(0, 12rpx, 0);
    }
    to {
        opacity: 1;
        transform: translate3d(0, 0, 0);
    }
}

/* 减弱动效：入场 / 柱图 / 刻度槽全部直接落终态 */
@media (prefers-reduced-motion: reduce) {
    .income {
        animation: none;
    }

    .rate__fill,
    .bars__fill {
        transition: none;
    }
}
</style>
