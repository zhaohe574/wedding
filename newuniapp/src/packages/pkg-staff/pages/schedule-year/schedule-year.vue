<template>
    <page-shell
        title="全年档期"
        bg="page"
        :show-back="true"
        :pull-refresh="true"
        @refresh="onRefresh"
    >
        <staff-guard
            v-if="!guardAllowed"
            :phase="guardPhase"
            :reason="guardReason"
            :error="guardError"
            @retry="onGuardRetry"
            @action="onGuardAction"
        />

        <view v-else class="page-wrap schedule-year">
            <!-- 顶部视图切换分段栏 -->
            <view class="page-pad view-switch-wrap">
                <view class="view-switch">
                    <view
                        class="view-switch__item"
                        hover-class="is-pressed"
                        aria-role="button"
                        aria-label="切换到日历视图"
                        @tap="goScheduleCalendar"
                    >
                        <tn-icon name="calendar" :size="26" class="view-switch__icon" />
                        <text class="view-switch__text">日历视图</text>
                    </view>
                    <view class="view-switch__item is-active">
                        <tn-icon name="menu" :size="26" class="view-switch__icon" />
                        <text class="view-switch__text">全年列表</text>
                    </view>
                </view>
            </view>

            <!-- 年度总览深墨主卡 -->
            <view class="hero">
                <view class="hero__top">
                    <view class="hero__year">
                        <view
                            class="hero__nav hit-88"
                            hover-class="is-pressed"
                            aria-role="button"
                            aria-label="上一年"
                            @tap="stepYear(-1)"
                        >
                            <tn-icon name="left" :size="26" class="hero__nav-icon" />
                        </view>
                        <picker
                            mode="selector"
                            :range="yearOptionsText"
                            :value="yearPickerIndex"
                            @change="onPickYear"
                        >
                            <view class="hero__year-picker">
                                <text class="hero__year-text t-num">{{ year }}年</text>
                                <text class="hero__year-caret">▾</text>
                            </view>
                        </picker>
                        <view
                            class="hero__nav hit-88"
                            hover-class="is-pressed"
                            aria-role="button"
                            aria-label="下一年"
                            @tap="stepYear(1)"
                        >
                            <tn-icon name="right" :size="26" class="hero__nav-icon" />
                        </view>
                    </view>

                    <view
                        class="hero__eye hit-88"
                        hover-class="is-pressed"
                        aria-role="button"
                        :aria-label="showIncome ? '隐藏金额' : '显示金额'"
                        @tap="toggleIncome"
                    >
                        <tn-icon
                            :name="showIncome ? 'eye' : 'eye-hide'"
                            :size="30"
                            class="hero__eye-icon"
                        />
                    </view>
                </view>

                <view class="hero__metrics">
                    <view class="hero__metric">
                        <text class="hero__metric-label">全年排单</text>
                        <text class="hero__metric-value t-num">
                            {{ filtered.totalCount }}
                            <text class="hero__metric-unit">单</text>
                        </text>
                    </view>
                    <view class="hero__metric">
                        <text class="hero__metric-label">待履约</text>
                        <text class="hero__metric-value t-num">
                            {{ filtered.upcomingCount }}
                            <text class="hero__metric-unit">单</text>
                        </text>
                    </view>
                    <view class="hero__metric">
                        <text class="hero__metric-label">预估收入</text>
                        <text class="hero__metric-value hero__metric-value--income t-num">
                            {{ showIncome ? `¥${formatIncomeNumber(filtered.totalIncome)}` : '****' }}
                        </text>
                    </view>
                </view>
            </view>

            <!-- 轻量筛选条：客户端即时过滤 -->
            <view class="filters page-pad">
                <view class="filters__row">
                    <chip-group
                        :items="SCOPE_OPTIONS"
                        :model-value="scope"
                        size="sm"
                        @change="onPickScope"
                    />
                </view>
                <view class="filters__row">
                    <chip-group
                        :items="BIZ_OPTIONS"
                        :model-value="bizScope"
                        size="sm"
                        @change="onPickBizScope"
                    />
                </view>
            </view>

            <!-- 内容区 -->
            <view v-if="loading" class="page-pad">
                <base-skeleton :rows="4" variant="card" />
            </view>

            <base-empty
                v-else-if="error"
                status="error"
                :error-kind="view?.errorKind || 'unknown'"
                :error-text="view?.title"
                :desc="view?.desc"
                :primary-action="view?.primaryAction"
                fixed
                @primary="onPrimary"
                @retry="() => load()"
            />

            <base-empty
                v-else-if="!filtered.totalCount && hasActiveFilter"
                status="empty"
                empty-text="当前筛选无结果"
                desc="试试放宽时间范围或业务类型"
                action-text="重置筛选"
                show-action
                @action="resetFilters"
            />

            <base-empty
                v-else-if="!filtered.totalCount && rawMonths.length === 0"
                status="empty"
                empty-text="该年暂无排期"
                desc="可切换到其他年份，或先录入一笔订单"
                action-text="录入订单"
                show-action
                @action="goCreateOrder"
            />

            <view v-else class="months">
                <view v-for="group in filtered.months" :key="group.month" class="month-group">
                    <!-- 月头分隔行 -->
                    <view class="month-group__head">
                        <view class="month-group__rule" />
                        <text class="month-group__title t-num">
                            {{ year }}年{{ group.month }}月
                        </text>
                        <view class="month-group__rule" />
                    </view>
                    <view class="month-group__sub">
                        <text class="month-group__stat t-num">
                            共计 {{ group.order_count }} 单
                        </text>
                        <text
                            v-if="showIncome && group.income > 0"
                            class="month-group__income t-num"
                        >
                            预估 ¥{{ formatIncomeNumber(group.income) }}
                        </text>
                    </view>

                    <!-- 月份卡片容器 -->
                    <view class="month-card">
                        <view
                            v-for="item in group.items"
                            :key="item.uid"
                            hover-class="is-pressed"
                            class="row"
                            :class="{ 'is-past': item.is_past }"
                            :aria-label="`${item.day}日 ${item.tag_label} ${
                                item.venue_text || item.service_title || '待定场地'
                            }`"
                            @tap="onOpenItem(item)"
                        >
                            <view class="row__left">
                                <view class="row__date-line">
                                    <text class="row__day t-num">{{ padDay(item.day) }}日</text>
                                    <text class="row__tag" :class="itemTagClass(item)">
                                        {{ item.tag_label }}
                                    </text>
                                </view>
                                <text class="row__lunar">{{ lunarWeekText(item.service_date) }}</text>
                            </view>

                            <view class="row__mid">
                                <text class="row__venue">
                                    {{ item.venue_text || item.service_title || '待定场地' }}
                                </text>
                                <text
                                    v-if="
                                        item.service_title && item.service_title !== item.venue_text
                                    "
                                    class="row__service"
                                >
                                    {{ item.service_title }}
                                </text>
                            </view>

                            <view class="row__right">
                                <text class="row__customer">{{ item.customer_name || '—' }}</text>
                                <text
                                    v-if="showIncome && item.has_amount"
                                    class="row__amount t-num"
                                >
                                    ¥{{ formatIncomeNumber(item.amount) }}
                                </text>
                                <text v-else class="row__status">{{ item.status_label }}</text>
                            </view>
                        </view>
                    </view>
                </view>
            </view>
        </view>

        <template #bottom>
            <view
                v-if="guardAllowed && !loading && !error && rawMonths.length > 0"
                class="share-fab"
                hover-class="is-pressed"
                aria-role="button"
                aria-label="分享档期图"
                @tap="openShareSheet"
            >
                <tn-icon name="share" :size="28" class="share-fab__icon" />
                <text class="share-fab__text">分享档期图</text>
            </view>

            <schedule-share-sheet
                v-model="shareSheetVisible"
                :year="year"
                :today="today"
                :staff="staffInfo"
                :months="rawMonths"
                :default-show-income="showIncome"
            />
        </template>

        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 服务人员：全年档期列表（独立页）。
 *
 * 数据来自 /staff_center/scheduleYearList；客户端即时过滤范围与业务类型，
 * 按月三列展示排期，支持金额隐私显隐与悬浮「分享档期图」双模式抽屉。
 */
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import type {
    StaffScheduleYearItem,
    StaffScheduleYearMonthGroup,
    StaffScheduleYearResponse,
    StaffScheduleYearStaffInfo
} from '@/api/staff'
import { getStaffScheduleYearList } from '@/api/staff'
import StaffGuard from '../../components/staff-guard/staff-guard.vue'
import ScheduleShareSheet from '../../components/schedule-share-sheet/schedule-share-sheet.vue'
import { useStaffGuard } from '@/composables/useStaffGuard'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { navigate } from '@/utils/link'
import { toast } from '@/composables/useToast'
import { filterYearMonths, formatIncomeNumber, formatLunarWeek } from '../schedule/schedule-state'

const {
    guardPhase,
    guardReason,
    guardError,
    guardAllowed,
    verify,
    onGuardRetry,
    onGuardAction
} = useStaffGuard(() => load(true))

const SCOPE_OPTIONS = [
    { label: '全部', value: 'all' },
    { label: '仅未来', value: 'upcoming' }
]

const BIZ_OPTIONS = [
    { label: '全部类型', value: 'all' },
    { label: '婚庆单', value: 'normal' },
    { label: '商单', value: 'commercial' }
]

function pad(n: number) {
    return String(n).padStart(2, '0')
}

function localTodayStr(): string {
    const d = new Date()
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

const year = ref(new Date().getFullYear())
const loading = ref(true)
const error = ref(false)
const rawError = ref<unknown>(null)
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: false }))

const rawMonths = ref<StaffScheduleYearMonthGroup[]>([])
const today = ref(localTodayStr())
const staffInfo = ref<StaffScheduleYearStaffInfo | null>(null)
const availableYears = ref<number[]>([])

const showIncome = ref(true)
const scope = ref<'all' | 'upcoming'>('all')
const bizScope = ref<'all' | 'normal' | 'commercial'>('all')
const shareSheetVisible = ref(false)

const yearOptions = computed(() => {
    const list = availableYears.value.length
        ? availableYears.value
        : [year.value - 1, year.value, year.value + 1]
    const sorted = Array.from(new Set([...list, year.value])).sort((a, b) => a - b)
    return sorted
})

const yearOptionsText = computed(() => yearOptions.value.map((y) => `${y}年`))

const yearPickerIndex = computed(() => {
    const idx = yearOptions.value.indexOf(year.value)
    return idx >= 0 ? idx : 0
})

const hasActiveFilter = computed(() => scope.value !== 'all' || bizScope.value !== 'all')

const filtered = computed(() =>
    filterYearMonths(rawMonths.value, {
        today: today.value,
        scope: scope.value,
        bizScope: bizScope.value
    })
)

function padDay(day: number): string {
    return pad(Number(day) || 0)
}

function lunarWeekText(ymd: string): string {
    return formatLunarWeek(ymd).lunarWeekText
}

function itemTagClass(item: StaffScheduleYearItem): string {
    if (item.kind === 'commercial' || item.is_commercial) return 'is-commercial'
    if (item.kind === 'manual') return 'is-manual'
    if (item.is_reserved) return 'is-reserved'
    return 'is-order'
}

function toggleIncome() {
    showIncome.value = !showIncome.value
}

function onPickScope(value: string | number) {
    scope.value = value === 'upcoming' ? 'upcoming' : 'all'
}

function onPickBizScope(value: string | number) {
    bizScope.value =
        value === 'normal' || value === 'commercial' ? (value as 'normal' | 'commercial') : 'all'
}

function resetFilters() {
    scope.value = 'all'
    bizScope.value = 'all'
}

function onPickYear(e: any) {
    if (!guardAllowed.value) return
    const idx = Number(e?.detail?.value)
    const next = yearOptions.value[idx]
    if (!next || next === year.value) return
    year.value = next
    void load()
}

function stepYear(delta: number) {
    if (!guardAllowed.value) return
    const next = year.value + delta
    if (next < 2020 || next > 2035) {
        toast.info('仅支持查看 2020–2035 年档期')
        return
    }
    year.value = next
    void load()
}

function goScheduleCalendar() {
    if (!guardAllowed.value) return
    uni.redirectTo({
        url: `/packages/pkg-staff/pages/schedule/schedule?year=${year.value}`
    })
}

function goCreateOrder() {
    if (!guardAllowed.value) return
    navigate({ path: '/packages/pkg-staff/pages/order-create/order-create' })
}

function onOpenItem(item: StaffScheduleYearItem) {
    if (!guardAllowed.value) return
    if (item.kind !== 'manual' && Number(item.order_id) > 0) {
        navigate({
            path: '/packages/pkg-staff/pages/order-detail/order-detail',
            query: { id: item.order_id }
        })
        return
    }
    uni.redirectTo({
        url: `/packages/pkg-staff/pages/schedule/schedule?date=${item.service_date}`
    })
}

function openShareSheet() {
    if (!guardAllowed.value) return
    shareSheetVisible.value = true
}

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        void load()
        return
    }
    if (kind === 'reselect' || kind === 'back') {
        uni.navigateBack()
        return
    }
    if (kind === 'login') {
        uni.navigateTo({ url: '/pages/login/login' })
    }
}

let loadSeq = 0

async function load(forceGuard = false, silent = false) {
    if (!(await verify(forceGuard))) return
    const seq = ++loadSeq
    const reqYear = year.value
    if (!silent) loading.value = true
    error.value = false
    try {
        const res: StaffScheduleYearResponse = await getStaffScheduleYearList({ year: reqYear })
        if (seq !== loadSeq) return
        rawMonths.value = Array.isArray(res?.months) ? res.months.filter(Boolean) : []
        staffInfo.value = res?.staff || null
        today.value =
            typeof res?.today === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(res.today)
                ? res.today
                : localTodayStr()
        availableYears.value = Array.isArray(res?.available_years)
            ? res.available_years.map((y) => Number(y)).filter((y) => Number.isFinite(y) && y > 0)
            : []
    } catch (e) {
        if (seq !== loadSeq) return
        rawError.value = e
        error.value = true
    } finally {
        if (seq === loadSeq) loading.value = false
    }
}

async function onRefresh(done: () => void) {
    try {
        if (await verify(true)) await load(false, true)
    } finally {
        done()
    }
}

let shownOnce = false

onLoad((options: any) => {
    const y = Number(options?.year)
    if (Number.isInteger(y) && y >= 2020 && y <= 2035) {
        year.value = y
    }
    void load()
})

onShow(() => {
    if (!shownOnce) {
        shownOnce = true
        return
    }
    if (guardAllowed.value) {
        void load(false, true)
    }
})
</script>

<style lang="scss" scoped>
.schedule-year {
    background: var(--c-bg);
    padding-bottom: calc(152rpx + var(--safe-bottom));
}

/* ---------------- 顶部视图切换分段栏 ---------------- */
.view-switch-wrap {
    padding-top: var(--sp-2);
}

.view-switch {
    display: flex;
    gap: 6rpx;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    border: 1rpx solid var(--c-line);

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: var(--sp-1);
        height: 64rpx;
        border-radius: var(--r-pill);
        color: var(--c-ink-2);
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);

        &.is-active {
            background: var(--c-active-bg);
            color: var(--c-active-fg);
            font-weight: var(--fw-semibold);
        }
    }

    &__icon {
        color: var(--c-ink-2);
    }

    &__item.is-active &__icon {
        color: var(--c-active-fg);
    }

    &__text {
        line-height: var(--lh-none);
        white-space: nowrap;
    }
}

/* ---------------- 年度总览深墨主卡 ---------------- */
.hero {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    margin: var(--sp-3) var(--sp-4) 0;
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    border: 1rpx solid var(--c-card-border);
    background: linear-gradient(145deg, var(--c-dark-1), var(--c-dark-2));
    box-shadow: var(--shadow-card);

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__year {
        display: flex;
        align-items: center;
        gap: var(--sp-1);
        min-width: 0;
    }

    &__nav {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 56rpx;
        height: 56rpx;
        border-radius: var(--r-pill);
        flex-shrink: 0;
    }

    &__nav-icon {
        color: var(--c-on-dark-2);
    }

    &__year-picker {
        display: flex;
        align-items: center;
        gap: 6rpx;
        padding: 6rpx 18rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-1);
    }

    &__year-text {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        color: var(--c-on-dark);
        white-space: nowrap;
    }

    &__year-caret {
        font-size: var(--fs-20);
        line-height: var(--lh-none);
        color: var(--c-on-dark-2);
    }

    &__eye {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 64rpx;
        height: 64rpx;
        border-radius: var(--r-pill);
        background: var(--c-on-dark-fill-1);
        flex-shrink: 0;
    }

    &__eye-icon {
        color: var(--c-on-dark);
    }

    &__metrics {
        display: flex;
        padding-top: var(--sp-3);
        border-top: 1rpx solid var(--c-on-dark-fill-3);
    }

    &__metric {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6rpx;

        & + & {
            border-left: 1rpx solid var(--c-on-dark-fill-3);
        }
    }

    &__metric-label {
        font-size: var(--fs-20);
        line-height: var(--lh-none);
        color: var(--c-on-dark-2);
        white-space: nowrap;
    }

    &__metric-value {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-on-dark);
        white-space: nowrap;
    }

    &__metric-value--income {
        color: var(--c-brand-soft);
    }

    &__metric-unit {
        font-size: var(--fs-20);
        color: var(--c-on-dark-2);
    }
}

/* ---------------- 轻量筛选条 ---------------- */
.filters {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    margin-top: var(--sp-3);

    &__row {
        display: flex;
        min-width: 0;
    }
}

/* ---------------- 按月分组三列排期清单 ---------------- */
.months {
    display: flex;
    flex-direction: column;
    gap: var(--sp-4);
    margin-top: var(--sp-4);
}

.month-group {
    &__head {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: var(--sp-2);
        padding: 0 var(--sp-4);
    }

    &__rule {
        flex: 1;
        height: 1rpx;
        background: var(--c-line);
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        white-space: nowrap;
    }

    &__sub {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        padding: var(--sp-1) var(--sp-5) var(--sp-2);
    }

    &__stat {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }

    &__income {
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--c-brand-text);
    }
}

.month-card {
    margin: 0 var(--sp-4);
    border-radius: var(--r-lg);
    border: 1rpx solid var(--c-card-border);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.row {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    padding: var(--sp-3);

    & + & {
        border-top: 1rpx solid var(--c-line);
    }

    &.is-past {
        opacity: 0.62;
    }

    &__left {
        width: 216rpx;
        flex-shrink: 0;
        display: flex;
        flex-direction: column;
        gap: 6rpx;
        min-width: 0;
        box-sizing: border-box;
    }

    &__date-line {
        display: flex;
        align-items: center;
        gap: var(--sp-1);
    }

    &__day {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-ink);
        white-space: nowrap;
    }

    &__tag {
        display: inline-flex;
        align-items: center;
        padding: 2rpx 10rpx;
        border-radius: var(--r-xs);
        font-size: var(--fs-15);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        white-space: nowrap;

        &.is-order {
            background: var(--c-danger-bg);
            color: var(--c-danger);
        }

        &.is-commercial {
            background: var(--c-brand-bg);
            color: var(--c-brand-text);
        }

        &.is-reserved {
            background: var(--c-info-bg);
            color: var(--c-info);
        }

        &.is-manual {
            background: var(--c-neutral-bg);
            color: var(--c-neutral);
        }
    }

    &__lunar {
        font-size: var(--fs-20);
        line-height: var(--lh-none);
        color: var(--c-ink-3);
        white-space: nowrap;
    }

    &__mid {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 6rpx;
    }

    &__venue {
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--c-ink);
        display: -webkit-box;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        overflow: hidden;
        overflow-wrap: anywhere;
    }

    &__service {
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    &__right {
        max-width: 152rpx;
        flex-shrink: 0;
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: 6rpx;
    }

    &__customer {
        font-size: var(--fs-md);
        line-height: var(--lh-tight);
        color: var(--c-ink-2);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        max-width: 100%;
    }

    &__amount {
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        line-height: var(--lh-none);
        color: var(--c-brand-text);
        white-space: nowrap;
    }

    &__status {
        font-size: var(--fs-20);
        line-height: var(--lh-none);
        color: var(--c-ink-3);
        white-space: nowrap;
    }
}

/* ---------------- 悬浮分享档期图胶囊 ---------------- */
.share-fab {
    position: fixed;
    left: 50%;
    transform: translateX(-50%);
    bottom: calc(var(--sp-4) + var(--safe-bottom));
    z-index: 30;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
    height: 88rpx;
    padding: 0 var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    color: var(--c-action-fg);
    border: 1rpx solid var(--c-action-border);
    box-shadow: var(--shadow-float);
    box-sizing: border-box;

    &__icon {
        color: var(--c-action-fg);
        flex-shrink: 0;
    }

    &__text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        color: var(--c-action-fg);
        white-space: nowrap;
    }
}
</style>
