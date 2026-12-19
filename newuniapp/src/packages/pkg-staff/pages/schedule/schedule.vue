<template>
    <!-- 头部统一：走 page-shell 的 nav-bar，不再依赖系统导航 -->
    <page-shell title="我的档期" bg="page" :show-back="true">
        <staff-guard
            v-if="!guardAllowed"
            :phase="guardPhase"
            :reason="guardReason"
            :error="guardError"
            @retry="onGuardRetry"
            @action="onGuardAction"
        />

        <view v-else class="page-wrap schedule">
            <!-- 顶部视图切换分段栏 -->
            <view class="page-pad view-switch-wrap">
                <view class="view-switch">
                    <view class="view-switch__item is-active">
                        <tn-icon name="calendar" :size="26" class="view-switch__icon" />
                        <text class="view-switch__text">日历视图</text>
                    </view>
                    <view
                        class="view-switch__item"
                        hover-class="is-pressed"
                        aria-role="button"
                        aria-label="切换到全年列表"
                        @tap="goScheduleYear"
                    >
                        <tn-icon name="menu" :size="26" class="view-switch__icon" />
                        <text class="view-switch__text">全年列表</text>
                    </view>
                </view>
            </view>

            <!-- 月份切换与快速跳转栏 -->
            <view class="month">
                <view
                    hover-class="is-pressed"
                    class="month__nav hit-88"
                    aria-label="上一个月"
                    aria-role="button"
                    @tap="prevMonth"
                >
                    <tn-icon name="left" :size="32" class="month__icon" aria-hidden="true" />
                </view>
                <picker
                    class="month__picker"
                    mode="date"
                    fields="month"
                    :value="monthPickerValue"
                    start="2020-01"
                    end="2035-12"
                    @change="onPickMonth"
                >
                    <view class="month__center">
                        <text class="month__text">{{ year }} 年 {{ month }} 月</text>
                        <tn-icon name="down-arrow" :size="20" class="month__caret" />
                    </view>
                </picker>
                <view class="month__right">
                    <view
                        v-if="!isCurrentMonth"
                        class="month__today hit-88"
                        hover-class="is-pressed"
                        aria-role="button"
                        aria-label="回到本月"
                        @tap="goCurrentMonth"
                    >
                        <text class="month__today-text">本月</text>
                    </view>
                    <view
                        hover-class="is-pressed"
                        class="month__nav hit-88"
                        aria-label="下一个月"
                        aria-role="button"
                        @tap="nextMonth"
                    >
                        <tn-icon name="right" :size="32" class="month__icon" aria-hidden="true" />
                    </view>
                </view>
            </view>

            <!-- 月度汇总条 -->
            <view class="summary">
                <view class="summary__item">
                    <rolling-number
                        class="summary__num summary__num--available"
                        :value="statNum(summary.available_days)"
                    />
                    <text class="summary__label">可预约</text>
                </view>
                <view class="summary__item">
                    <rolling-number
                        class="summary__num summary__num--occupied"
                        :value="statNum(summary.occupied_days)"
                    />
                    <text class="summary__label">已占用</text>
                </view>
                <view class="summary__item">
                    <rolling-number
                        class="summary__num summary__num--unavailable"
                        :value="statNum(summary.unavailable_days)"
                    />
                    <text class="summary__label">不可约</text>
                </view>
                <view class="summary__item">
                    <rolling-number
                        class="summary__num summary__num--pending"
                        :value="statNum(summary.pending_service_count ?? pendingOrders.length)"
                    />
                    <text class="summary__label">待服务</text>
                </view>
            </view>
            <view v-if="statNum(summary.commercial_count) > 0" class="summary-biz">
                <text class="summary-biz__text">
                    本月含 {{ statNum(summary.commercial_count) }} 笔商单
                </text>
            </view>

            <!-- 候补名单快捷入口 -->
            <view
                class="waitlist-entry"
                hover-class="is-pressed"
                aria-role="button"
                aria-label="查看候补名单"
                @tap="goWaitlist"
            >
                <view class="waitlist-entry__left">
                    <tn-icon name="clock" :size="28" class="waitlist-entry__icon" />
                    <text class="waitlist-entry__title">候补名单</text>
                    <text
                        v-if="pendingWaitlistCount > 0"
                        class="waitlist-entry__badge t-num"
                    >
                        {{ pendingWaitlistCount }}
                    </text>
                    <text class="waitlist-entry__desc">
                        {{
                            pendingWaitlistCount > 0
                                ? `${pendingWaitlistCount} 条待通知候补`
                                : '查看客户候补与释放通知状态'
                        }}
                    </text>
                </view>
                <tn-icon name="right" :size="22" class="waitlist-entry__arrow" />
            </view>

            <view v-if="loading" class="page-pad">
                <base-skeleton :rows="2" variant="card" />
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

            <template v-else>
                <view class="calendar" aria-label="档期日历，按日期显示可预约、已预约、锁定、不可约状态">
                    <!-- 星期表头 -->
                    <view class="week">
                        <text v-for="w in WEEK" :key="w" class="week__item">{{ w }}</text>
                    </view>

                    <!-- 日历 -->
                    <view class="grid">
                        <view
                            v-for="(cell, i) in cells"
                            :key="cell.day ? cell.date : `empty-${i}`"
                            class="cell"
                            :class="{ 'is-empty': !cell.day }"
                        >
                            <view
                                v-if="cell.day"
                                hover-class="is-pressed"
                                class="tile"
                                :class="[
                                    `is-${cell.tone}`,
                                    {
                                        'is-today': cell.isToday,
                                        'is-selected': cell.date === selected,
                                        'is-past-occupied':
                                            cell.isPast &&
                                            ['booked', 'reserved', 'locked'].includes(
                                                cell.tone || ''
                                            )
                                    }
                                ]"
                                :aria-label="`${month} 月 ${cell.day} 日，${toneLabel(
                                    cell.tone
                                )}${cell.isToday ? '，今天' : ''}${
                                    cell.hasCommercial ? '，含商单' : ''
                                }`"
                                @tap="pickDate(cell.date || '')"
                            >
                                <text v-if="cell.hasCommercial" class="tile__biz">商</text>
                                <text v-else-if="cell.isToday" class="tile__today">今</text>
                                <text class="tile__day">{{ cell.day }}</text>
                                <text
                                    class="tile__lunar"
                                    :class="{ 'is-lunar-month': cell.isLunarMonth }"
                                >
                                    {{ cell.lunarText }}
                                </text>
                                <text v-if="cell.microLabel" class="tile__state">
                                    {{ cell.microLabel }}
                                </text>
                            </view>
                        </view>
                    </view>

                    <!-- 图例 -->
                    <view class="legend">
                        <view v-for="l in CALENDAR_LEGEND" :key="l.tone" class="legend__item">
                            <text class="legend__chip" :class="`is-${l.tone}`">{{ l.chip }}</text>
                            <text class="legend__label">{{ l.label }}</text>
                        </view>
                    </view>
                </view>

                <!-- 选中日操作与详情 -->
                <view class="page-pad detail">
                    <section-header :title="selectedDateTitle" :subtitle="selectedLunarWeek" />

                    <base-card v-if="selected" compact class="day-card">
                        <view class="day-card__top">
                            <view class="day-card__tags">
                                <status-tag
                                    :label="selectedStatusLabel"
                                    :tone="selectedStatusTone"
                                    size="sm"
                                />
                                <status-tag
                                    v-if="selectedHasCommercial"
                                    label="商单已占"
                                    tone="primary"
                                    size="sm"
                                    :dot="false"
                                />
                            </view>
                            <text v-if="selectedRecord?.remark" class="day-card__remark">{{
                                selectedRecord.remark
                            }}</text>
                        </view>
                        <view
                            v-if="
                                (isSelectedFutureOrToday &&
                                    (canToggleSchedule ||
                                        selectedIsNormalFree ||
                                        selectedIsCommercialFree)) ||
                                selectedOrders.length ||
                                selectedManualSchedules.length
                            "
                            class="day-card__actions"
                        >
                            <base-button
                                v-if="isSelectedFutureOrToday && canToggleSchedule"
                                :text="isSelectedUnavailable ? '恢复可预约' : '设为不可约'"
                                variant="ghost"
                                size="sm"
                                :disabled="acting"
                                @click="onToggleScheduleStatus"
                            />
                            <base-button
                                v-if="isSelectedFutureOrToday && selectedIsNormalFree"
                                text="录正常单"
                                variant="ink"
                                size="sm"
                                :disabled="acting"
                                @click="goCreateOrder('normal')"
                            />
                            <base-button
                                v-if="isSelectedFutureOrToday && selectedIsCommercialFree"
                                text="录商单"
                                variant="ghost"
                                size="sm"
                                :disabled="acting"
                                @click="goCreateOrder('commercial')"
                            />
                            <base-button
                                v-if="selectedOrders.length || selectedManualSchedules.length"
                                :text="startCount ? `现场开工（${startCount}）` : '现场核对'"
                                variant="gold"
                                size="sm"
                                :block="false"
                                @click="goServiceDay"
                            />
                        </view>
                        <text v-if="!isSelectedFutureOrToday" class="day-card__hint">
                            历史日期仅可查看，不可调整档期或录单
                        </text>
                    </base-card>

                    <view v-if="selectedManualSchedules.length" class="orders orders--spaced">
                        <base-card
                            v-for="m in selectedManualSchedules"
                            :key="`m-${m.manual_schedule_id || m.id}`"
                            compact
                        >
                            <view class="manual">
                                <view class="manual__head">
                                    <text class="manual__title">{{ m.service_name || '线下档期' }}</text>
                                    <status-tag
                                        :label="m.status_desc || '线下档期'"
                                        :tone="manualStatusTone(m)"
                                        size="sm"
                                    />
                                </view>
                                <text v-if="m.customer_name || m.customer_mobile" class="manual__meta">
                                    客户：{{ m.customer_name || '未填写'
                                    }}{{
                                        m.customer_mobile ? ` · ${maskMobile(m.customer_mobile)}` : ''
                                    }}
                                </text>
                                <text v-if="m.region_name || m.service_address" class="manual__meta">
                                    地点：{{ [m.region_name, m.service_address].filter(Boolean).join(' ') }}
                                </text>
                                <text v-if="m.remark" class="manual__meta"> 备注：{{ m.remark }} </text>
                                <view
                                    v-if="
                                        Number(m.can_complete) === 1 ||
                                        Number(m.can_cancel) === 1 ||
                                        Number(m.status) !== 2
                                    "
                                    class="manual__actions"
                                >
                                    <base-button
                                        v-if="Number(m.can_complete) === 1"
                                        text="标记完成"
                                        variant="ink"
                                        size="sm"
                                        :disabled="acting"
                                        @click="onCompleteManual(m)"
                                    />
                                    <base-button
                                        v-if="Number(m.status) !== 2"
                                        text="档期海报"
                                        variant="ghost"
                                        size="sm"
                                        :block="false"
                                        :disabled="acting"
                                        @click="onGenerateManualPoster(m)"
                                    />
                                    <base-button
                                        v-if="Number(m.can_cancel) === 1"
                                        text="取消档期"
                                        variant="danger"
                                        size="sm"
                                        :disabled="acting"
                                        @click="onCancelManual(m)"
                                    />
                                </view>
                            </view>
                        </base-card>
                    </view>

                    <view v-if="selectedOrders.length" class="orders orders--spaced">
                        <base-card
                            v-for="o in selectedOrders"
                            :key="o.order_id || o.id"
                            compact
                        >
                            <view hover-class="is-pressed" class="order" @tap="goOrderDetail(o)">
                                <view class="order__body">
                                    <text class="order__title">{{
                                        o.venue_text || o.package_summary || o.package_name || '服务订单'
                                    }}</text>
                                    <text
                                        v-if="
                                            o.venue_text &&
                                            o.package_summary &&
                                            o.venue_text !== o.package_summary
                                        "
                                        class="order__meta"
                                    >
                                        {{ o.package_summary }}
                                    </text>
                                    <text v-if="o.contact_name" class="order__meta">
                                        联系人：{{ o.contact_name }}
                                    </text>
                                    <text v-if="o.collection_text" class="order__meta">
                                        {{ o.collection_text }}
                                    </text>
                                </view>
                                <view class="order__tags">
                                    <status-tag
                                        v-if="isCommercialOrder(o)"
                                        label="商单"
                                        tone="primary"
                                        size="sm"
                                        :dot="false"
                                    />
                                    <status-tag
                                        v-else-if="o.is_temp_customer"
                                        label="临时客户"
                                        tone="neutral"
                                        size="sm"
                                        :dot="false"
                                    />
                                    <status-tag
                                        :label="orderStatusLabel(o)"
                                        :tone="orderStatusTone(o)"
                                        size="sm"
                                    />
                                </view>
                                <tn-icon name="right" :size="24" class="order__arrow" />
                            </view>
                        </base-card>
                    </view>

                    <base-empty
                        v-else-if="!selectedManualSchedules.length"
                        status="empty"
                        empty-text="该日暂无服务安排"
                    />
                </view>

                <!-- 本月线下档期一览 -->
                <view v-if="manualSchedules.length" class="page-pad month-manual">
                    <section-header
                        title="历史线下档期"
                        :subtitle="`共 ${manualSchedules.length} 项`"
                    />
                    <view class="orders">
                        <base-card
                            v-for="m in manualSchedules"
                            :key="`all-m-${m.manual_schedule_id || m.id}`"
                            compact
                        >
                            <view
                                hover-class="is-pressed"
                                class="order"
                                @tap="pickDate(String(m.schedule_date || ''))"
                            >
                                <view class="order__body">
                                    <text class="order__title">{{
                                        `${m.schedule_date || ''} · ${m.service_name || '线下档期'}`
                                    }}</text>
                                    <text v-if="m.customer_name || m.service_address" class="order__meta">
                                        {{
                                            [m.customer_name, m.region_name, m.service_address]
                                                .filter(Boolean)
                                                .join(' · ')
                                        }}
                                    </text>
                                </view>
                                <status-tag
                                    :label="m.status_desc || '线下档期'"
                                    :tone="manualStatusTone(m)"
                                    size="sm"
                                />
                            </view>
                        </base-card>
                    </view>
                </view>
            </template>
        </view>
        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 服务人员：我的档期（月历、档期状态开关与线下档期管理）。
 *
 * 数据来自 /staff_center/scheduleMonth，返回 { year, month, schedules{}, month_summary,
 * pending_service_orders[], month_orders[], manual_schedules[], today, server_now }。
 */
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import {
    ORDER_STATUS_TONE,
    ScheduleStatus,
    resolveTone
} from '@shared/contracts'
import {
    generateStaffConfirmLetter,
    getStaffScheduleMonth,
    staffManualScheduleCancel,
    staffManualScheduleComplete,
    staffScheduleSetStatus
} from '@/api/staff'
import StaffGuard from '../../components/staff-guard/staff-guard.vue'
import { useStaffGuard } from '@/composables/useStaffGuard'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { navigate } from '@/utils/link'
import { toast } from '@/composables/useToast'
import {
    CALENDAR_LEGEND,
    classifyCalendarCell,
    formatLunarWeek,
    isCommercialOrder,
    isCommercialRowOccupied,
    isExpiredLockRecord
} from './schedule-state'

const {
    guardPhase,
    guardReason,
    guardError,
    guardAllowed,
    verify,
    onGuardRetry,
    onGuardAction
} = useStaffGuard(() => load(true))

const WEEK = ['日', '一', '二', '三', '四', '五', '六']

const now = new Date()
const year = ref(now.getFullYear())
const month = ref(now.getMonth() + 1)
const loading = ref(true)
const error = ref(false)
const acting = ref(false)

/** O5：真实错误驱动 errorKind / 文案 / 恢复动作 */
const rawError = ref<unknown>(null)
const view = computed(() => resolveErrorView(rawError.value as any, { hasForm: false }))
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

function pad(n: number) {
    return String(n).padStart(2, '0')
}

function localTodayStr(): string {
    const d = new Date()
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

/** 服务端时钟基准：优先取接口返回，兜底本地 */
const serverToday = ref(localTodayStr())
const serverNow = ref(Math.floor(Date.now() / 1000))
const todayStr = computed(() => serverToday.value)

const monthPickerValue = computed(() => `${year.value}-${pad(month.value)}`)
const isCurrentMonth = computed(() => monthPickerValue.value === todayStr.value.slice(0, 7))

/** 档期状态中文词（读屏 + 图例一致，不只靠颜色） */
function toneLabel(tone?: string) {
    if (tone === 'available') return '可预约'
    if (tone === 'booked') return '已预约'
    if (tone === 'reserved') return '内部预留'
    if (tone === 'locked') return '已锁定'
    if (tone === 'unavailable') return '不可约'
    if (tone === 'past') return '历史日期'
    return '无安排'
}

const scheduleMap = ref<Record<string, any>>({})
const commercialMap = ref<Record<string, any>>({})
const summary = ref<Record<string, number>>({})
const pendingOrders = ref<any[]>([])
const monthOrders = ref<any[]>([])
const manualSchedules = ref<any[]>([])
const pendingWaitlistCount = ref(0)
const selected = ref('')

/** 汇总数字：rolling-number 只接受有限数，缺字段时落 0 */
function statNum(value: unknown): number {
    const n = Number(value ?? 0)
    return Number.isFinite(n) ? n : 0
}

function pickDate(date: string): void {
    if (!date || date === selected.value) return
    selected.value = date
}

function maskMobile(value?: string): string {
    return String(value || '').replace(/^(\d{3})\d{4}(\d{4})$/, '$1****$2')
}

/** 兼容服务端返回 { "YYYY-MM-DD": { "0": row } } Map 或数组形态 */
function normalizeSchedules(raw: unknown): Record<string, any> {
    const map: Record<string, any> = {}
    if (!raw || typeof raw !== 'object') return map

    if (Array.isArray(raw)) {
        for (const item of raw) {
            const d = item?.schedule_date || item?.date
            if (d) map[String(d)] = item
        }
        return map
    }

    for (const [dateKey, slotVal] of Object.entries(raw as Record<string, any>)) {
        if (!slotVal || typeof slotVal !== 'object') continue
        const row =
            'status' in slotVal
                ? slotVal
                : slotVal['0'] ?? slotVal[0] ?? Object.values(slotVal)[0]
        if (row && typeof row === 'object') {
            map[dateKey] = row
        }
    }
    return map
}

/** 兼容服务端返回 { "YYYY-MM-DD": row } 对象或数组形态，仅保留已占用的日期 */
function normalizeCommercialSchedules(raw: unknown): Record<string, any> {
    const map: Record<string, any> = {}
    if (!raw || typeof raw !== 'object') return map

    if (Array.isArray(raw)) {
        for (const item of raw) {
            const d = item?.schedule_date || item?.date
            if (d && isCommercialRowOccupied(item)) map[String(d)] = item
        }
        return map
    }

    for (const [dateKey, slotVal] of Object.entries(raw as Record<string, any>)) {
        if (!slotVal || typeof slotVal !== 'object') continue
        const row =
            'status' in slotVal
                ? slotVal
                : slotVal['0'] ?? slotVal[0] ?? Object.values(slotVal)[0]
        if (row && typeof row === 'object' && isCommercialRowOccupied(row)) {
            map[dateKey] = row
        }
    }
    return map
}

const ordersByDate = computed(() => {
    const map: Record<string, any[]> = {}
    for (const order of monthOrders.value) {
        const d = String(order?.service_date || '')
        if (!d) continue
        if (!map[d]) map[d] = []
        map[d].push(order)
    }
    return map
})

const manualsByDate = computed(() => {
    const map: Record<string, any[]> = {}
    for (const item of manualSchedules.value) {
        const d = String(item?.schedule_date || '')
        if (!d) continue
        if (!map[d]) map[d] = []
        map[d].push(item)
    }
    return map
})

const cells = computed(() => {
    const first = new Date(year.value, month.value - 1, 1)
    const startWeekday = first.getDay()
    const daysInMonth = new Date(year.value, month.value, 0).getDate()

    const result: Array<{
        day?: number
        date?: string
        tone?: string
        microLabel?: string
        statusName?: string
        isPast?: boolean
        isToday?: boolean
        hasCommercial?: boolean
        lunarText?: string
        isLunarMonth?: boolean
    }> = []
    for (let i = 0; i < startWeekday; i += 1) result.push({})
    for (let d = 1; d <= daysInMonth; d += 1) {
        const date = `${year.value}-${pad(month.value)}-${pad(d)}`
        const lunar = formatLunarWeek(date)
        const state = classifyCalendarCell({
            date,
            today: todayStr.value,
            serverNow: serverNow.value,
            record: scheduleMap.value[date] || null,
            commercialRecord: commercialMap.value[date] || null,
            orders: ordersByDate.value[date] || [],
            manualSchedules: manualsByDate.value[date] || []
        })
        result.push({
            day: d,
            date,
            tone: state.tone,
            microLabel: state.microLabel,
            statusName: state.statusName,
            isPast: state.isPast,
            isToday: state.isToday,
            hasCommercial: state.hasCommercial,
            lunarText: lunar.shortLunar || '',
            isLunarMonth: lunar.isLunarMonth
        })
    }
    return result
})

const selectedRecord = computed(() =>
    selected.value ? scheduleMap.value[selected.value] || null : null
)

const selectedCell = computed(() => {
    if (!selected.value) return null
    const hit = cells.value.find((c) => c.date === selected.value)
    if (hit) return hit
    const lunar = formatLunarWeek(selected.value)
    const state = classifyCalendarCell({
        date: selected.value,
        today: todayStr.value,
        serverNow: serverNow.value,
        record: scheduleMap.value[selected.value] || null,
        commercialRecord: commercialMap.value[selected.value] || null,
        orders: ordersByDate.value[selected.value] || [],
        manualSchedules: manualsByDate.value[selected.value] || []
    })
    return {
        date: selected.value,
        tone: state.tone,
        microLabel: state.microLabel,
        statusName: state.statusName,
        isPast: state.isPast,
        isToday: state.isToday,
        hasCommercial: state.hasCommercial,
        lunarText: lunar.shortLunar || '',
        isLunarMonth: lunar.isLunarMonth
    }
})

const selectedDateTitle = computed(() => {
    if (!selected.value) return '选择日期'
    const hit = /^\d{4}-(\d{2})-(\d{2})$/.exec(selected.value)
    if (!hit) return selected.value
    return `${Number(hit[1])}月${Number(hit[2])}日`
})

const selectedLunarWeek = computed(() =>
    selected.value ? formatLunarWeek(selected.value).lunarWeekText : ''
)

const selectedStatusLabel = computed(() => {
    const cell = selectedCell.value
    if (!cell) return '可预约'
    if (cell.tone === 'past') return '历史日期'
    return cell.statusName || toneLabel(cell.tone)
})

const selectedStatusTone = computed<'neutral' | 'info' | 'success' | 'danger' | 'warning'>(() => {
    const tone = selectedCell.value?.tone
    if (tone === 'available') return 'success'
    if (tone === 'booked') return 'danger'
    if (tone === 'reserved' || tone === 'locked') return 'info'
    return 'neutral'
})

const selectedManualSchedules = computed(() =>
    manualSchedules.value.filter((m) => String(m.schedule_date || '') === selected.value)
)

const selectedOrders = computed(() => ordersByDate.value[selected.value] || [])

const selectedNormalOrders = computed(() =>
    selectedOrders.value.filter((o) => !isCommercialOrder(o))
)

const selectedCommercialOrders = computed(() =>
    selectedOrders.value.filter((o) => isCommercialOrder(o))
)

const selectedHasCommercial = computed(
    () =>
        Boolean(selectedCell.value?.hasCommercial) ||
        (selected.value ? Boolean(commercialMap.value[selected.value]) : false) ||
        selectedCommercialOrders.value.length > 0
)

const isSelectedFutureOrToday = computed(
    () => !!selected.value && selected.value >= todayStr.value
)

const isSelectedUnavailable = computed(
    () =>
        !!selectedRecord.value &&
        Number(selectedRecord.value.status) === ScheduleStatus.UNAVAILABLE
)

const canToggleSchedule = computed(() => {
    if (!isSelectedFutureOrToday.value) return false
    const rec = selectedRecord.value
    if (!rec) return true
    const st = Number(rec.status)
    return (
        (st === ScheduleStatus.AVAILABLE || st === ScheduleStatus.UNAVAILABLE) &&
        Number(rec.order_id || 0) === 0 &&
        Number(rec.manual_schedule_id || 0) === 0
    )
})

const selectedIsNormalFree = computed(() => {
    if (!isSelectedFutureOrToday.value) return false
    if (selectedNormalOrders.value.length > 0) return false
    if (selectedManualSchedules.value.some((m) => Number(m.status) === 0)) return false
    const rec = selectedRecord.value
    if (!rec) return true
    return (
        (Number(rec.status) === ScheduleStatus.AVAILABLE ||
            isExpiredLockRecord(rec, serverNow.value)) &&
        Number(rec.order_id || 0) === 0 &&
        Number(rec.manual_schedule_id || 0) === 0
    )
})

/** 商单档期独立判定：只要商单档期空闲即可录商单，不受正常订单/档期影响 */
const selectedIsCommercialFree = computed(
    () => isSelectedFutureOrToday.value && !selectedHasCommercial.value
)

function manualStatusTone(m: any): 'info' | 'success' | 'neutral' {
    const st = Number(m?.status)
    if (st === 1) return 'success'
    if (st === 2) return 'neutral'
    return 'info'
}

const startCount = computed(
    () => selectedOrders.value.filter((o) => Number(o.can_staff_start) === 1).length
)

function orderStatusLabel(o: any) {
    return String(o?.fulfillment_text || o?.order_status_desc || o?.status_desc || '待服务')
}

function orderStatusTone(o: any) {
    return resolveTone(ORDER_STATUS_TONE as any, Number(o.order_status))
}

function goOrderDetail(o: any) {
    const id = Number(o?.order_id || o?.id || 0)
    if (!id) return
    navigate({ path: '/packages/pkg-staff/pages/order-detail/order-detail', query: { id } })
}

function goWaitlist() {
    if (!guardAllowed.value) return
    navigate({ path: '/packages/pkg-staff/pages/waitlist/waitlist' })
}

function goScheduleYear() {
    if (!guardAllowed.value) return
    uni.redirectTo({
        url: `/packages/pkg-staff/pages/schedule-year/schedule-year?year=${year.value}`
    })
}

let loadSeq = 0

async function load(forceGuard = false, targetDate = '', silent = false) {
    if (!(await verify(forceGuard))) return
    const seq = ++loadSeq
    const reqYear = year.value
    const reqMonth = month.value
    if (!silent) loading.value = true
    error.value = false
    try {
        const res: any = await getStaffScheduleMonth({ year: reqYear, month: reqMonth })
        if (seq !== loadSeq) return

        scheduleMap.value = normalizeSchedules(res?.schedules)
        commercialMap.value = normalizeCommercialSchedules(res?.commercial_schedules)
        summary.value = res?.month_summary || {}
        pendingOrders.value = Array.isArray(res?.pending_service_orders)
            ? res.pending_service_orders
            : []
        monthOrders.value = Array.isArray(res?.month_orders)
            ? res.month_orders
            : Array.isArray(res?.pending_service_orders)
              ? res.pending_service_orders
              : []
        manualSchedules.value = Array.isArray(res?.manual_schedules)
            ? res.manual_schedules
            : []
        pendingWaitlistCount.value = Number(res?.pending_waitlist_count ?? 0)

        serverToday.value =
            typeof res?.today === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(res.today)
                ? res.today
                : localTodayStr()
        const sn = Number(res?.server_now)
        serverNow.value = Number.isFinite(sn) && sn > 0 ? sn : Math.floor(Date.now() / 1000)

        const monthPrefix = `${reqYear}-${pad(reqMonth)}-`
        const curToday = serverToday.value
        if (targetDate && targetDate.startsWith(monthPrefix)) {
            selected.value = targetDate
        } else if (selected.value && selected.value.startsWith(monthPrefix)) {
            // 保留当前选中日
        } else if (curToday.startsWith(monthPrefix)) {
            selected.value = curToday
        } else {
            selected.value = `${monthPrefix}01`
        }
    } catch (e) {
        if (seq !== loadSeq) return
        rawError.value = e
        error.value = true
    } finally {
        if (seq === loadSeq) loading.value = false
    }
}

function onToggleScheduleStatus() {
    if (!guardAllowed.value || acting.value || !canToggleSchedule.value || !selected.value) return
    const nextStatus: 0 | 1 = isSelectedUnavailable.value ? 1 : 0
    const label = nextStatus === 0 ? '设为不可约' : '恢复可预约'
    const version = Number(selectedRecord.value?.version ?? 0)
    const date = selected.value

    uni.showModal({
        title: label,
        content:
            nextStatus === 0
                ? `确认将 ${date} 设为不可约？设置后客户将无法预约该日期。`
                : `确认恢复 ${date} 为可预约状态？`,
        confirmText: label,
        cancelText: '取消',
        success: async (r) => {
            if (!r.confirm) return
            acting.value = true
            try {
                await staffScheduleSetStatus({ date, status: nextStatus, version })
                toast.success(nextStatus === 0 ? '已设为不可约' : '已恢复可预约')
                await load(false, date)
            } catch (e: any) {
                toast.error(String(e?.message || '操作失败，请稍后重试'))
            } finally {
                acting.value = false
            }
        }
    })
}

function goCreateOrder(mode: 'normal' | 'commercial' = 'normal') {
    if (!guardAllowed.value || acting.value || !selected.value) return
    navigate({
        path: '/packages/pkg-staff/pages/order-create/order-create',
        query:
            mode === 'commercial'
                ? { date: selected.value, mode: 'commercial' }
                : { date: selected.value }
    })
}

function onCancelManual(item: any) {
    const manualId = Number(item?.manual_schedule_id || item?.id || 0)
    if (!guardAllowed.value || acting.value || !manualId) return
    const date = String(item?.schedule_date || selected.value || '')
    uni.showModal({
        title: '取消线下档期',
        content: `确认取消 ${date} 的「${item?.service_name || '线下档期'}」并释放该日档期？`,
        confirmText: '确认取消',
        cancelText: '返回',
        success: async (r) => {
            if (!r.confirm) return
            acting.value = true
            try {
                await staffManualScheduleCancel({
                    manual_schedule_id: manualId,
                    version: Number(item?.version ?? 1)
                })
                toast.success('已取消并释放档期')
                await load(false, date)
            } catch (e: any) {
                toast.error(String(e?.message || '操作失败，请稍后重试'))
            } finally {
                acting.value = false
            }
        }
    })
}

function onCompleteManual(item: any) {
    const manualId = Number(item?.manual_schedule_id || item?.id || 0)
    if (!guardAllowed.value || acting.value || !manualId) return
    const date = String(item?.schedule_date || selected.value || '')
    uni.showModal({
        title: '标记已完成',
        content: `确认「${item?.service_name || '线下档期'}」已完成履约？`,
        confirmText: '确认完成',
        cancelText: '取消',
        success: async (r) => {
            if (!r.confirm) return
            acting.value = true
            try {
                await staffManualScheduleComplete({
                    manual_schedule_id: manualId,
                    version: Number(item?.version ?? 1)
                })
                toast.success('已标记完成')
                await load(false, date)
            } catch (e: any) {
                toast.error(String(e?.message || '操作失败，请稍后重试'))
            } finally {
                acting.value = false
            }
        }
    })
}

function goServiceDay() {
    if (!guardAllowed.value) return
    navigate({
        path: '/packages/pkg-staff/pages/service-day/service-day',
        query: selected.value ? { date: selected.value } : undefined
    })
}

async function onGenerateManualPoster(item: any) {
    const manualId = Number(item?.manual_schedule_id || item?.id || 0)
    if (!guardAllowed.value || acting.value || !manualId) return
    acting.value = true
    try {
        const res = await generateStaffConfirmLetter({ manual_schedule_id: manualId })
        const imgUrl = String(res?.full_image_url || res?.thumb_image_url || '').trim()
        toast.success('档期海报已生成')
        // 生成后立即刷新日历与当天档期，避免重入继续使用旧缓存
        if (selected.value) {
            await load(false, selected.value)
        } else {
            await load(false)
        }
        if (imgUrl) {
            uni.previewImage({ urls: [imgUrl], current: imgUrl })
        }
    } catch (e: any) {
        toast.error(String(e?.message || '生成档期海报失败'))
    } finally {
        acting.value = false
    }
}

function prevMonth() {
    if (!guardAllowed.value) return
    if (month.value === 1) {
        month.value = 12
        year.value -= 1
    } else {
        month.value -= 1
    }
    void load()
}

function nextMonth() {
    if (!guardAllowed.value) return
    if (month.value === 12) {
        month.value = 1
        year.value += 1
    } else {
        month.value += 1
    }
    void load()
}

function onPickMonth(e: any) {
    if (!guardAllowed.value) return
    const value = String(e?.detail?.value || '')
    const hit = /^(\d{4})-(\d{2})$/.exec(value)
    if (!hit) return
    const nextYear = Number(hit[1])
    const nextMonth = Number(hit[2])
    if (!nextYear || !nextMonth) return
    year.value = nextYear
    month.value = nextMonth
    selected.value = ''
    void load()
}

function goCurrentMonth() {
    if (!guardAllowed.value) return
    const hit = /^(\d{4})-(\d{2})/.exec(todayStr.value)
    if (!hit) return
    year.value = Number(hit[1])
    month.value = Number(hit[2])
    selected.value = ''
    void load()
}

let shownOnce = false

onLoad((options: any) => {
    const dateParam = typeof options?.date === 'string' ? options.date.trim() : ''
    const hitDate = /^(\d{4})-(\d{2})-(\d{2})$/.exec(dateParam)
    if (hitDate) {
        const y = Number(hitDate[1])
        const m = Number(hitDate[2])
        if (y >= 2020 && y <= 2035 && m >= 1 && m <= 12) {
            year.value = y
            month.value = m
            selected.value = dateParam
        }
    } else {
        const y = Number(options?.year)
        const m = Number(options?.month)
        if (
            Number.isInteger(y) &&
            y >= 2020 &&
            y <= 2035 &&
            Number.isInteger(m) &&
            m >= 1 &&
            m <= 12
        ) {
            year.value = y
            month.value = m
        }
    }
    void load()
})

onShow(() => {
    if (!shownOnce) {
        shownOnce = true
        return
    }
    if (guardAllowed.value) {
        void load(false, selected.value, true)
    }
})
</script>

<style lang="scss" scoped>
.schedule {
    background: var(--c-bg);
    /* 高度由 page-shell 承担：再写 100vh 会多出一个导航条的高度 */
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

/* ---------------- 月份切换与快速跳转栏 ---------------- */
.month {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-2) var(--sp-4) 0;

    &__nav {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 88rpx;
        height: 88rpx;
        border-radius: var(--r-pill);
        flex-shrink: 0;

        &:active {
            background: var(--c-neutral-bg);
        }
    }

    &__icon {
        color: var(--c-ink-2);
    }

    &__picker {
        flex: 1;
        min-width: 0;
    }

    &__center {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6rpx;
        height: 72rpx;
        border-radius: var(--r-pill);
    }

    &__text {
        text-align: center;
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-none);
    }

    &__caret {
        color: var(--c-ink-3);
        flex-shrink: 0;
    }

    &__right {
        display: flex;
        align-items: center;
        gap: 4rpx;
        flex-shrink: 0;
    }

    &__today {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 56rpx;
        padding: 0 16rpx;
        border-radius: var(--r-pill);
        background: var(--c-brand-bg);
    }

    &__today-text {
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        color: var(--c-brand-text);
        line-height: var(--lh-none);
        white-space: nowrap;
    }
}

/* ---------------- 月度汇总条 ---------------- */
.summary {
    display: flex;
    margin: var(--sp-2) var(--sp-4) 0;
    padding: var(--sp-3) 0;
    border-radius: var(--r-lg);
    border: 1rpx solid var(--c-card-border);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: var(--sp-1);

        & + & {
            border-left: 1rpx solid var(--c-line);
        }
    }

    &__num {
        font-family: var(--font-serif);
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        font-variant-numeric: tabular-nums;

        &--available {
            color: var(--c-success);
        }

        &--occupied {
            color: var(--c-danger);
        }

        &--unavailable {
            color: var(--c-neutral);
        }

        &--pending {
            color: var(--c-brand-text);
        }
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
        line-height: var(--lh-body);
        white-space: nowrap;
    }
}

.summary-biz {
    display: flex;
    justify-content: flex-end;
    margin: var(--sp-1) var(--sp-4) 0;

    &__text {
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        background: var(--c-brand-bg);
        font-size: var(--fs-20);
        font-weight: var(--fw-medium);
        line-height: var(--lh-none);
        color: var(--c-brand-text);
    }
}

.waitlist-entry {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    margin: var(--sp-2) var(--sp-4) 0;
    padding: var(--sp-2) var(--sp-3);
    border: 1rpx solid var(--c-line);
    border-radius: var(--r-md);
    background: var(--c-surface);

    &__left {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        gap: var(--sp-2);
    }

    &__icon {
        flex-shrink: 0;
        color: var(--c-brand-text);
    }

    &__title {
        flex-shrink: 0;
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__badge {
        flex-shrink: 0;
        min-width: 32rpx;
        height: 32rpx;
        padding: 0 8rpx;
        border-radius: var(--r-pill);
        background: var(--c-danger);
        color: var(--c-on-danger);
        font-size: var(--fs-20);
        font-weight: var(--fw-semibold);
        line-height: 32rpx;
        text-align: center;
    }

    &__desc {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    &__arrow {
        flex-shrink: 0;
        color: var(--c-ink-3);
    }
}

/* ---------------- 月历 ---------------- */
.calendar {
    margin: var(--sp-3) var(--sp-4) 0;
    padding: var(--sp-2) var(--sp-2) 0;
    border: 1rpx solid var(--c-line);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);
    overflow: hidden;
}

.week {
    display: flex;
    padding: var(--sp-2) 0;

    &__item {
        width: 14.2857%;
        text-align: center;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.grid {
    display: flex;
    flex-wrap: wrap;
}

.cell {
    width: 14.2857%;
    padding: 4rpx;
    box-sizing: border-box;

    &.is-empty {
        min-height: 112rpx;
    }
}

.tile {
    position: relative;
    width: 100%;
    min-height: 112rpx;
    border-radius: var(--r-16);
    border: 1rpx solid transparent;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4rpx;
    box-sizing: border-box;

    &__biz {
        position: absolute;
        top: 4rpx;
        right: 4rpx;
        background: var(--c-brand);
        color: var(--c-on-brand);
        border-radius: var(--r-xs);
        font-size: var(--fs-15);
        padding: 2rpx 6rpx;
        line-height: var(--lh-none);
        font-weight: var(--fw-semibold);
    }

    &__today {
        position: absolute;
        top: 6rpx;
        right: 8rpx;
        font-size: var(--fs-15);
        color: var(--c-brand-text);
        line-height: var(--lh-none);
        font-weight: var(--fw-semibold);
    }

    &__day {
        font-family: var(--font-serif);
        font-size: var(--fs-27);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        color: var(--c-ink);
    }

    &__lunar {
        font-size: var(--fs-16);
        line-height: var(--lh-none);
        color: var(--c-ink-3);

        &.is-lunar-month {
            color: var(--c-brand-text);
        }
    }

    &__state {
        font-size: var(--fs-16);
        font-weight: var(--fw-medium);
        line-height: var(--lh-none);
        color: var(--c-ink-3);
    }

    /* 六态：单格浅底色块 + 边框 + 短字标，取代旧版小圆点 */
    &.is-available {
        background: var(--c-success-bg);
        border-color: var(--c-success-border);

        .tile__state {
            color: var(--c-success);
        }
    }

    &.is-booked {
        background: var(--c-danger-bg);
        border-color: var(--c-danger-border);

        .tile__day,
        .tile__state {
            color: var(--c-danger);
        }
    }

    &.is-reserved,
    &.is-locked {
        background: var(--c-info-bg);
        border-color: var(--c-info-border);

        .tile__day,
        .tile__state {
            color: var(--c-info);
        }
    }

    &.is-unavailable {
        background: var(--c-neutral-bg);
        border-style: dashed;
        border-color: var(--c-neutral-border);

        .tile__day {
            color: var(--c-ink-3);
        }

        .tile__state {
            color: var(--c-neutral);
        }
    }

    &.is-past {
        background: transparent;
        border-color: transparent;
        opacity: 0.38;
    }

    &.is-past-occupied {
        opacity: 0.72;
    }

    &.is-today:not(.is-selected) {
        box-shadow: inset 0 0 0 2rpx var(--c-brand);
    }

    /* 选中态：置于各状态规则之后，压过默认语义色 */
    &.is-selected {
        background: var(--c-active-bg);
        border-style: solid;
        border-color: var(--c-active-border);
        opacity: 1;
        animation: cal-day-pop 260ms var(--ease-spring-soft) both;

        .tile__day {
            color: var(--c-active-fg);
        }

        .tile__lunar {
            color: var(--c-active-fg);
            opacity: 0.76;
        }

        .tile__today {
            color: var(--c-brand-soft);
        }

        .tile__state {
            color: var(--c-brand-soft);
        }
    }
}

.legend {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: var(--sp-2) var(--sp-3);
    padding: var(--sp-3) var(--sp-1);

    &__item {
        display: flex;
        align-items: center;
        gap: var(--sp-1);
        min-height: 44rpx;
    }

    &__chip {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 44rpx;
        height: 36rpx;
        padding: 0 6rpx;
        border-radius: var(--r-xs);
        border: 1rpx solid transparent;
        font-size: var(--fs-15);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-none);
        box-sizing: border-box;

        &.is-available {
            background: var(--c-success-bg);
            border-color: var(--c-success-border);
            color: var(--c-success);
        }

        &.is-booked {
            background: var(--c-danger-bg);
            border-color: var(--c-danger-border);
            color: var(--c-danger);
        }

        &.is-reserved {
            background: var(--c-info-bg);
            border-color: var(--c-info-border);
            color: var(--c-info);
        }

        &.is-unavailable {
            background: var(--c-neutral-bg);
            border-style: dashed;
            border-color: var(--c-neutral-border);
            color: var(--c-neutral);
        }

        &.is-commercial {
            background: var(--c-brand);
            border-color: var(--c-brand);
            color: var(--c-on-brand);
        }
    }

    &__label {
        font-size: var(--fs-20);
        color: var(--c-ink-2);
        line-height: var(--lh-none);
    }
}

.detail {
    padding-top: var(--sp-2);
    padding-bottom: var(--sp-3);
}

.day-card {
    margin-bottom: var(--sp-2);

    &__top {
        display: flex;
        flex-direction: column;
        gap: var(--sp-1);
    }

    &__tags {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: var(--sp-1);
    }

    &__remark,
    &__hint {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__hint {
        display: block;
        margin-top: var(--sp-2);
    }

    &__actions {
        display: flex;
        flex-wrap: wrap;
        gap: var(--sp-2);
        margin-top: var(--sp-3);
    }
}

.orders {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);

    &--spaced {
        margin-top: var(--sp-2);
    }
}

.manual {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }

    &__meta {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-2);
        overflow-wrap: anywhere;
    }

    &__actions {
        display: flex;
        flex-wrap: wrap;
        gap: var(--sp-2);
        margin-top: var(--sp-2);
    }
}

.order {
    display: flex;
    align-items: center;
    gap: var(--sp-2);

    &__body {
        flex: 1;
        display: flex;
        flex-direction: column;
        gap: var(--sp-1);
        min-width: 0;
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }

    &__meta {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        overflow-wrap: anywhere;
    }

    &__arrow {
        color: var(--c-ink-3);
        flex-shrink: 0;
    }

    &__tags {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 8rpx;
        flex-shrink: 0;
    }
}

.month-manual {
    padding-top: var(--sp-2);
    padding-bottom: calc(var(--sp-5) + var(--safe-bottom));
}

/* 日历选中日弹性回弹（轻量：0.9 → 1.04 → 1，260ms） */
@keyframes cal-day-pop {
    0% {
        transform: scale(0.9);
    }
    60% {
        transform: scale(1.04);
    }
    100% {
        transform: scale(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .tile.is-selected {
        animation: none;
    }
}
</style>
