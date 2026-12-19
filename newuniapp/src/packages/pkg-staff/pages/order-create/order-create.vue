<template>
    <page-shell
        :title="entryMode === 'commercial' ? '录入商单' : '录入订单'"
        bg="page"
        :show-back="true"
        :bottom-bar="guardAllowed"
    >
        <staff-guard
            v-if="!guardAllowed"
            :phase="guardPhase"
            :reason="guardReason"
            :error="guardError"
            :skeleton-rows="4"
            @retry="onGuardRetry"
            @action="onGuardAction"
        />

        <view v-else class="page-wrap oc">
            <!-- 双模式胶囊：各自保留草稿 -->
            <view class="mode">
                <view
                    v-for="item in MODE_LIST"
                    :key="item.value"
                    hover-class="is-pressed"
                    class="mode__item"
                    :class="{ 'is-on': entryMode === item.value }"
                    aria-role="tab"
                    :aria-selected="entryMode === item.value"
                    @tap="switchMode(item.value)"
                >
                    <text class="mode__text">{{ item.label }}</text>
                </view>
            </view>

            <!-- 极简状态微条 -->
            <view class="micro">
                <view class="micro__dot" />
                <text class="micro__text">本人录单 · 建单预占档期 · 暂未收款</text>
            </view>

            <template v-if="entryMode === 'normal'">
                <!-- 区块 1 · 档期与地区 -->
                <section-header title="档期与地区" />
                <base-card compact>
                    <picker
                        mode="date"
                        :value="form.service_date || today"
                        :start="today"
                        @change="onPickDate"
                    >
                        <view hover-class="is-pressed" class="hot">
                            <view class="hot__icon">
                                <tn-icon name="calendar" :size="30" class="hot__icon-glyph" />
                            </view>
                            <view class="hot__body">
                                <text class="hot__label">服务日期 *</text>
                                <text
                                    class="hot__value t-num"
                                    :class="{ 'is-empty': !form.service_date }"
                                    >{{ dateDisplay || '请选择服务日期' }}</text
                                >
                            </view>
                            <tn-icon name="right" :size="24" class="hot__arrow" />
                        </view>
                    </picker>

                    <view hover-class="is-pressed" class="hot hot--gap" @tap="openRegion">
                        <view class="hot__icon">
                            <tn-icon name="location" :size="30" class="hot__icon-glyph" />
                        </view>
                        <view class="hot__body">
                            <text class="hot__label">服务地区 *</text>
                            <text class="hot__value" :class="{ 'is-empty': !regionText }">{{
                                regionText || '请选择省 / 市 / 区县'
                            }}</text>
                        </view>
                        <tn-icon name="right" :size="24" class="hot__arrow" />
                    </view>
                </base-card>

                <!-- 区块 2 · 服务方案与报价 -->
                <section-header
                    title="服务方案"
                    :subtitle="staffName ? '主服务：' + staffName : ''"
                />
                <base-card compact>
                    <!-- 档期/地区未齐备：轻量引导 -->
                    <view
                        v-if="!schemeReady"
                        hover-class="is-pressed"
                        class="guide"
                        @tap="tapGuide"
                    >
                        <view class="guide__icon">
                            <tn-icon name="location" :size="28" class="guide__glyph" />
                        </view>
                        <text class="guide__text">请先选定服务日期与地区</text>
                        <tn-icon name="right" :size="24" class="guide__arrow" />
                    </view>

                    <view v-else-if="loadingOptions" class="loading-row">
                        <base-skeleton :rows="2" variant="card" />
                    </view>

                    <view v-else-if="!packages.length" class="empty-block">
                        <text class="empty-block__text"
                            >当前日期与地区暂无可约套餐，请调整档期或地区</text
                        >
                    </view>

                    <template v-else>
                        <view
                            v-for="pkg in packages"
                            :key="pkg.id"
                            hover-class="is-pressed"
                            class="pkg"
                            :class="{ 'is-on': form.main_package_id === pkg.id }"
                            aria-role="radio"
                            :aria-checked="form.main_package_id === pkg.id"
                            @tap="selectPackage(pkg.id)"
                        >
                            <view class="pkg__body">
                                <text class="pkg__name">{{ pkg.name }}</text>
                                <view v-if="pkgBadges(pkg).length || pkgDesc(pkg)" class="pkg__meta-row">
                                    <text
                                        v-for="badge in pkgBadges(pkg)"
                                        :key="badge"
                                        class="pkg__badge"
                                        >{{ badge }}</text
                                    >
                                    <text v-if="pkgDesc(pkg)" class="pkg__meta">{{
                                        pkgDesc(pkg)
                                    }}</text>
                                </view>
                            </view>
                            <view class="pkg__right">
                                <price size="md" :content="pkg.price" />
                                <view
                                    class="pkg__tick"
                                    :class="{ 'is-on': form.main_package_id === pkg.id }"
                                >
                                    <tn-icon
                                        v-if="form.main_package_id === pkg.id"
                                        name="check"
                                        :size="18"
                                        class="pkg__tick-glyph"
                                    />
                                </view>
                            </view>
                        </view>

                        <!-- 附加服务 -->
                        <template v-if="form.main_package_id > 0 && addons.length">
                            <view class="divider" />
                            <text class="addons__title">附加服务</text>
                            <view
                                v-for="addon in addons"
                                :key="addon.id"
                                hover-class="is-pressed"
                                class="addon"
                                :class="{ 'is-on': addonIds.includes(addon.id) }"
                                aria-role="checkbox"
                                :aria-checked="addonIds.includes(addon.id)"
                                @tap="toggleAddon(addon.id)"
                            >
                                <view class="addon__box" :class="{ 'is-on': addonIds.includes(addon.id) }">
                                    <tn-icon
                                        v-if="addonIds.includes(addon.id)"
                                        name="check"
                                        :size="16"
                                        class="addon__box-glyph"
                                    />
                                </view>
                                <text class="addon__name">{{ addon.name }}</text>
                                <price size="sm" :content="addon.price" />
                            </view>
                        </template>

                        <!-- 实时费用拆解 -->
                        <view v-if="previewing && !quote" class="quote-hint">
                            <text class="quote-hint__text">核算报价中…</text>
                        </view>
                        <template v-if="quote">
                            <view class="divider" />
                            <view class="quote">
                                <view class="quote__row">
                                    <text class="quote__label">合计</text>
                                    <price
                                        size="md"
                                        :content="quote.pay_amount"
                                        :trim-zeros="false"
                                        color="var(--c-brand-text)"
                                    />
                                </view>
                                <view v-if="depositAmount > 0" class="quote__split">
                                    <view class="quote__cell">
                                        <text class="quote__cell-label">定金</text>
                                        <text class="quote__cell-value t-num"
                                            >¥{{ money(depositAmount) }}</text
                                        >
                                    </view>
                                    <view class="quote__cell quote__cell--right">
                                        <text class="quote__cell-label">尾款</text>
                                        <text class="quote__cell-value t-num"
                                            >¥{{ money(balanceAmount) }}</text
                                        >
                                    </view>
                                </view>
                                <text v-if="previewing" class="quote__updating">核算报价中…</text>
                            </view>
                        </template>
                    </template>
                </base-card>

                <!-- 区块 3 · 客户与场地 -->
                <section-header title="客户与场地" />
                <base-card compact>
                    <view class="field field--first">
                        <text class="field__label">联系人姓名 *</text>
                        <input
                            v-model="form.contact_name"
                            class="field__input"
                            maxlength="50"
                            placeholder="请填写联系人姓名"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">联系电话 *</text>
                        <view class="phone">
                            <input
                                v-model="form.contact_mobile"
                                class="field__input phone__input t-num"
                                type="number"
                                maxlength="11"
                                placeholder="11 位手机号"
                                placeholder-class="field__ph"
                            />
                            <view
                                v-if="isMobileComplete"
                                hover-class="is-pressed"
                                class="phone__recheck"
                                :class="{ 'is-busy': lookupLoading }"
                                @tap="recheckLookup"
                            >
                                <text class="phone__recheck-text">{{
                                    lookupLoading ? '查询中' : '重查'
                                }}</text>
                            </view>
                        </view>

                        <!-- 智能账号匹配 -->
                        <view v-if="lookupLoading" class="match-state">
                            <view class="match-state__dot" />
                            <text class="match-state__text">正在匹配平台账号…</text>
                        </view>
                        <template v-else-if="matchedCustomer">
                            <view class="match-card">
                                <view class="match-card__head">
                                    <view class="match-card__avatar">
                                        <text class="match-card__avatar-text">{{
                                            avatarChar(matchedCustomer)
                                        }}</text>
                                    </view>
                                    <view class="match-card__body">
                                        <view class="match-card__name-row">
                                            <text class="match-card__name">{{
                                                matchedCustomer.nickname || '注册客户'
                                            }}</text>
                                            <status-tag label="已匹配平台账号" tone="primary" size="sm" :dot="false" />
                                        </view>
                                        <text class="match-card__mobile t-num">{{
                                            maskMobile(matchedCustomer.mobile)
                                        }}</text>
                                    </view>
                                </view>
                                <view class="seg">
                                    <view
                                        hover-class="is-pressed"
                                        class="seg__item"
                                        :class="{ 'is-on': bindChoice === 'user' }"
                                        aria-role="radio"
                                        :aria-checked="bindChoice === 'user'"
                                        @tap="chooseBind('user')"
                                    >
                                        <text class="seg__text">关联此账号</text>
                                    </view>
                                    <view
                                        hover-class="is-pressed"
                                        class="seg__item"
                                        :class="{ 'is-on': bindChoice === 'temp' }"
                                        aria-role="radio"
                                        :aria-checked="bindChoice === 'temp'"
                                        @tap="chooseBind('temp')"
                                    >
                                        <text class="seg__text">按临时客户</text>
                                    </view>
                                </view>
                            </view>
                        </template>
                        <view v-else-if="lookupDone" class="match-state">
                            <text class="match-state__text"
                                >未匹配到平台账号 · 按临时客户建单（单后可补绑）</text
                            >
                        </view>
                    </view>
                    <view class="field">
                        <text class="field__label">详细地址（选填）</text>
                        <input
                            v-model="form.service_address"
                            class="field__input"
                            maxlength="255"
                            placeholder="酒店 / 宴会厅名称（暂未确定可留空）"
                            placeholder-class="field__ph"
                        />
                    </view>
                </base-card>

                <!-- 区块 4 · 订单备注 -->
                <section-header title="订单备注" />
                <base-card compact>
                    <view class="remark">
                        <textarea
                            v-model="form.admin_remark"
                            class="remark__input"
                            maxlength="500"
                            placeholder="选填，补充流程或对接备注"
                            placeholder-class="field__ph"
                        />
                        <text class="remark__count t-num">{{ form.admin_remark.length }}/500</text>
                    </view>
                </base-card>
            </template>

            <!-- 商单模式：三区块直填，固定待收款 -->
            <template v-else>
                <section-header title="商单与档期" />
                <base-card compact>
                    <view class="field field--first">
                        <text class="field__label">商单名称 *</text>
                        <input
                            v-model="commercialForm.commercial_title"
                            class="field__input"
                            maxlength="100"
                            placeholder="品牌活动 / 主持商单名称"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <picker
                        mode="date"
                        :value="commercialForm.service_date || today"
                        :start="today"
                        @change="onPickCommercialDate"
                    >
                        <view hover-class="is-pressed" class="hot hot--gap hot--plain">
                            <view class="hot__icon">
                                <tn-icon name="calendar" :size="30" class="hot__icon-glyph" />
                            </view>
                            <view class="hot__body">
                                <text class="hot__label">服务日期 *</text>
                                <text
                                    class="hot__value t-num"
                                    :class="{ 'is-empty': !commercialForm.service_date }"
                                    >{{
                                        commercialDateDisplay || '请选择服务日期'
                                    }}</text
                                >
                            </view>
                            <tn-icon name="right" :size="24" class="hot__arrow" />
                        </view>
                    </picker>
                    <view class="field">
                        <view class="field__head">
                            <text class="field__label">服务地区（选填）</text>
                            <text
                                v-if="commercialRegionText"
                                hover-class="is-pressed"
                                class="field__clear"
                                @tap="clearCommercialRegion"
                                >清除</text
                            >
                        </view>
                        <view hover-class="is-pressed" class="hot hot--plain" @tap="openRegion">
                            <view class="hot__icon">
                                <tn-icon name="location" :size="30" class="hot__icon-glyph" />
                            </view>
                            <view class="hot__body">
                                <text
                                    class="hot__value"
                                    :class="{ 'is-empty': !commercialRegionText }"
                                    >{{ commercialRegionText || '省 / 市 / 区县' }}</text
                                >
                            </view>
                            <tn-icon name="right" :size="24" class="hot__arrow" />
                        </view>
                    </view>
                    <view class="field">
                        <text class="field__label">详细地址（选填）</text>
                        <input
                            v-model="commercialForm.service_address"
                            class="field__input"
                            maxlength="255"
                            placeholder="场地与门牌（可留空）"
                            placeholder-class="field__ph"
                        />
                    </view>
                </base-card>

                <section-header title="合作方与金额" />
                <base-card compact>
                    <view class="field field--first">
                        <text class="field__label">联系人 *</text>
                        <input
                            v-model="commercialForm.contact_name"
                            class="field__input"
                            maxlength="50"
                            placeholder="合作方联系人"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">联系电话 *</text>
                        <input
                            v-model="commercialForm.contact_mobile"
                            class="field__input t-num"
                            maxlength="20"
                            placeholder="5~20 位数字或横杠"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">商单金额 *</text>
                        <view class="money-input">
                            <text class="money-input__prefix t-num">¥</text>
                            <input
                                v-model="commercialForm.pay_amount"
                                class="money-input__field t-num"
                                type="digit"
                                maxlength="12"
                                placeholder="0.00"
                                placeholder-class="field__ph"
                            />
                        </view>
                    </view>
                </base-card>

                <section-header title="订单备注" />
                <base-card compact>
                    <view class="remark">
                        <textarea
                            v-model="commercialForm.admin_remark"
                            class="remark__input"
                            maxlength="500"
                            placeholder="选填，补充对接备注"
                            placeholder-class="field__ph"
                        />
                        <text class="remark__count t-num"
                            >{{ commercialForm.admin_remark.length }}/500</text
                        >
                    </view>
                </base-card>
            </template>
        </view>

        <app-toast />

        <template #bottom>
            <snap-sheet
                v-model="regionVisible"
                title="选择服务地区"
                :enable-full="false"
                :has-foot="true"
            >
                <region-columns v-model="pickedRegion" :show-header="false" />
                <template #foot>
                    <base-button
                        text="确定"
                        variant="ink"
                        size="md"
                        :disabled="!pickedRegion"
                        @click="confirmRegion"
                    />
                </template>
            </snap-sheet>

            <bottom-bar v-if="guardAllowed">
                <template v-if="entryMode === 'normal'">
                    <view v-if="quote" class="bar">
                        <price
                            size="lg"
                            :trim-zeros="false"
                            :content="quote.pay_amount"
                            color="var(--c-brand-text)"
                        />
                        <text class="bar__note">{{
                            depositAmount > 0
                                ? '定金 ¥' + money(depositAmount)
                                : '待付款 · 预占档期'
                        }}</text>
                    </view>
                    <view v-else class="bar">
                        <text class="bar__note">{{
                            previewing ? '核价中…' : '选定套餐后计价'
                        }}</text>
                    </view>
                </template>
                <template v-else>
                    <view class="bar">
                        <price
                            size="lg"
                            :trim-zeros="false"
                            :content="commercialAmountNum"
                            color="var(--c-brand-text)"
                        />
                        <text class="bar__note">待收款 · 预占档期</text>
                    </view>
                </template>
                <template #actions>
                    <base-button
                        v-if="entryMode === 'normal'"
                        :text="submitting ? '提交中…' : '确认录单'"
                        variant="ink"
                        size="md"
                        :block="false"
                        :loading="submitting"
                        :disabled="submitting"
                        @click="submitOrder"
                    />
                    <base-button
                        v-else
                        :text="submitting ? '提交中…' : '登记商单'"
                        variant="ink"
                        size="md"
                        :block="false"
                        :loading="submitting"
                        :disabled="submitting"
                        @click="submitCommercial"
                    />
                </template>
            </bottom-bar>
        </template>
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 服务人员：录单（婚庆订单 / 商单）。
 *
 * 单页四段直填：档期与地区 → 服务方案与报价 → 客户与场地 → 订单备注。
 * 录单阶段不选择收款方式、不随单上传凭证，建单即预占档期并固定为待收款。
 */
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { formatMoney, type MoneyLike } from '@shared/utils/format'
import {
    staffCommercialOrderCreate,
    staffManualOrderCreate,
    staffManualOrderOptions,
    staffManualOrderPreview,
    newStaffSubmitKey,
    staffOrderCustomerLookup,
    type ManualOrderAddon,
    type ManualOrderCustomer,
    type ManualOrderPackage,
    type ManualQuote
} from '@/api/staff-manual-order'
import StaffGuard from '../../components/staff-guard/staff-guard.vue'
import { useStaffGuard } from '@/composables/useStaffGuard'
import { toast } from '@/composables/useToast'
import { remindBeforeOaAction } from '@/utils/oa-reminder'
import { hasRegionContext, type RegionContext } from '@/utils/region'

type EntryMode = 'normal' | 'commercial'
type BindChoice = 'user' | 'temp'

const MODE_LIST: Array<{ value: EntryMode; label: string }> = [
    { value: 'normal', label: '婚庆订单' },
    { value: 'commercial', label: '商单' }
]

const WEEK_LABELS = ['周日', '周一', '周二', '周三', '周四', '周五', '周六']

const { guardPhase, guardReason, guardError, guardAllowed, verify, onGuardRetry, onGuardAction } =
    useStaffGuard(() => {
        void verify(true)
    })

const entryMode = ref<EntryMode>('normal')
const submitting = ref(false)
const loadingOptions = ref(false)
const previewing = ref(false)

const form = reactive({
    service_date: '',
    service_address: '',
    contact_name: '',
    contact_mobile: '',
    province_code: '',
    province_name: '',
    city_code: '',
    city_name: '',
    district_code: '',
    district_name: '',
    admin_remark: '',
    main_package_id: 0
})

const addonIds = ref<number[]>([])

const lookupLoading = ref(false)
const lookupDone = ref(false)
const matchedCustomer = ref<ManualOrderCustomer | null>(null)
const bindChoice = ref<BindChoice>('user')
let lookupSeq = 0
let lookupTimer: ReturnType<typeof setTimeout> | null = null
const lookupCache = new Map<string, ManualOrderCustomer[]>()

const regionVisible = ref(false)
const pickedRegion = ref<RegionContext | null>(null)

const packages = ref<ManualOrderPackage[]>([])
const addons = ref<ManualOrderAddon[]>([])
const staffName = ref('')
const quote = ref<ManualQuote | null>(null)
let optionsSeq = 0
let quoteSeq = 0

const commercialForm = reactive({
    commercial_title: '',
    service_date: '',
    province_code: '',
    province_name: '',
    city_code: '',
    city_name: '',
    district_code: '',
    district_name: '',
    service_address: '',
    contact_name: '',
    contact_mobile: '',
    pay_amount: '',
    admin_remark: ''
})

function pad(n: number): string {
    return String(n).padStart(2, '0')
}

function getTodayStr(): string {
    const d = new Date()
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

const today = ref(getTodayStr())

function money(value: unknown): string {
    return formatMoney(value as MoneyLike)
}

function weekOf(date: string): string {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) return ''
    const [y, m, d] = date.split('-').map((n) => Number(n))
    const day = new Date(y, m - 1, d).getDay()
    return WEEK_LABELS[day] || ''
}

const dateDisplay = computed(() =>
    form.service_date ? `${form.service_date} · ${weekOf(form.service_date)}` : ''
)

const commercialDateDisplay = computed(() =>
    commercialForm.service_date
        ? `${commercialForm.service_date} · ${weekOf(commercialForm.service_date)}`
        : ''
)

const depositAmount = computed(() => Number(quote.value?.deposit_amount || 0))
const balanceAmount = computed(() => Number(quote.value?.balance_amount || 0))

const regionText = computed(() =>
    [form.province_name, form.city_name, form.district_name].filter(Boolean).join(' ')
)

const commercialRegionText = computed(() =>
    [commercialForm.province_name, commercialForm.city_name, commercialForm.district_name]
        .filter(Boolean)
        .join(' ')
)

const schemeReady = computed(() => Boolean(form.service_date && hasRegionContext(form)))

const commercialAmountNum = computed(() => {
    const n = Number(commercialForm.pay_amount)
    return Number.isFinite(n) ? n : 0
})

const isMobileComplete = computed(() => /^1[3-9]\d{9}$/.test(form.contact_mobile.trim()))

function maskMobile(value: unknown): string {
    const mobile = String(value || '')
    return mobile.replace(/^(\d{3})\d{4}(\d{4})$/, '$1****$2')
}

function avatarChar(customer: ManualOrderCustomer): string {
    const name = String(customer.nickname || '').trim()
    return name ? name.slice(0, 1) : '客'
}

function pkgDesc(pkg: ManualOrderPackage): string {
    return String(pkg.description || pkg.desc || pkg.summary || pkg.remark || '').trim()
}

function pkgBadges(pkg: ManualOrderPackage): string[] {
    const list: string[] = []
    if (Number(pkg.include_butler || 0) === 1) list.push('含管家')
    if (Number(pkg.include_director || 0) === 1) list.push('含督导')
    return list
}

const selection = computed<ManualOrderCustomer | null>(() =>
    matchedCustomer.value && bindChoice.value === 'user' ? matchedCustomer.value : null
)

function payload() {
    return {
        service_date: form.service_date,
        service_address: form.service_address.trim(),
        province_code: form.province_code,
        province_name: form.province_name,
        city_code: form.city_code,
        city_name: form.city_name,
        district_code: form.district_code,
        district_name: form.district_name,
        contact_name: form.contact_name.trim(),
        contact_mobile: form.contact_mobile.trim(),
        admin_remark: form.admin_remark.trim(),
        main_package_id: form.main_package_id,
        addon_ids: [...addonIds.value],
        bind_mode: selection.value ? ('user' as const) : ('temp' as const),
        selection_token: selection.value?.selection_token || ''
    }
}

function switchMode(mode: EntryMode): void {
    if (submitting.value || entryMode.value === mode) return
    entryMode.value = mode
}

/* ---------- 客户账号自动匹配 ---------- */

function clearMatchState(): void {
    lookupLoading.value = false
    lookupDone.value = false
    matchedCustomer.value = null
    bindChoice.value = 'user'
}

function applyLookupResult(mobile: string, list: ManualOrderCustomer[]): void {
    lookupLoading.value = false
    lookupDone.value = true
    const first = list[0] || null
    matchedCustomer.value = first
    bindChoice.value = 'user'
    if (first && !form.contact_name.trim()) {
        form.contact_name = String(first.nickname || first.mobile || '')
    }
    void mobile
}

async function runLookup(mobile: string, force = false): Promise<void> {
    const seq = ++lookupSeq
    if (!force && lookupCache.has(mobile)) {
        applyLookupResult(mobile, lookupCache.get(mobile) || [])
        return
    }
    lookupLoading.value = true
    lookupDone.value = false
    matchedCustomer.value = null
    try {
        const res = await staffOrderCustomerLookup({ mobile })
        if (seq !== lookupSeq) return
        const list = Array.isArray(res) ? res : []
        lookupCache.set(mobile, list)
        applyLookupResult(mobile, list)
    } catch {
        if (seq !== lookupSeq) return
        lookupLoading.value = false
        lookupDone.value = true
        matchedCustomer.value = null
    }
}

function recheckLookup(): void {
    if (lookupTimer) {
        clearTimeout(lookupTimer)
        lookupTimer = null
    }
    const mobile = form.contact_mobile.trim()
    if (!/^1[3-9]\d{9}$/.test(mobile)) return
    lookupCache.delete(mobile)
    void runLookup(mobile, true)
}

function chooseBind(choice: BindChoice): void {
    if (submitting.value) return
    bindChoice.value = choice
}

watch(
    () => form.contact_mobile,
    (raw) => {
        if (lookupTimer) {
            clearTimeout(lookupTimer)
            lookupTimer = null
        }
        const mobile = String(raw || '').replace(/\D/g, '').slice(0, 11)
        if (!/^1[3-9]\d{9}$/.test(mobile)) {
            lookupSeq++
            clearMatchState()
            return
        }
        if (lookupCache.has(mobile)) {
            lookupSeq++
            applyLookupResult(mobile, lookupCache.get(mobile) || [])
            return
        }
        lookupLoading.value = true
        lookupDone.value = false
        matchedCustomer.value = null
        lookupTimer = setTimeout(() => {
            lookupTimer = null
            void runLookup(mobile)
        }, 280)
    }
)

/* ---------- 档期与地区 ---------- */

function resetQuote(): void {
    form.main_package_id = 0
    addonIds.value = []
    addons.value = []
    packages.value = []
    quote.value = null
}

function onPickDate(event: any): void {
    const picked = String(event?.detail?.value || '').trim().slice(0, 10)
    if (!picked || picked === form.service_date) return
    form.service_date = picked
    resetQuote()
    if (schemeReady.value) void loadOptions()
}

function onPickCommercialDate(event: any): void {
    const picked = String(event?.detail?.value || '').trim().slice(0, 10)
    if (!picked) return
    commercialForm.service_date = picked
}

function openRegion(): void {
    if (submitting.value) return
    const source = entryMode.value === 'commercial' ? commercialForm : form
    pickedRegion.value = hasRegionContext(source)
        ? {
              province_code: source.province_code,
              province_name: source.province_name,
              city_code: source.city_code,
              city_name: source.city_name,
              district_code: source.district_code,
              district_name: source.district_name
          }
        : null
    regionVisible.value = true
}

function confirmRegion(): void {
    const value = pickedRegion.value
    if (!value || !hasRegionContext(value)) {
        toast.warning('请选择到区县')
        return
    }
    const target = entryMode.value === 'commercial' ? commercialForm : form
    target.province_code = value.province_code
    target.province_name = value.province_name
    target.city_code = value.city_code
    target.city_name = value.city_name
    target.district_code = value.district_code
    target.district_name = value.district_name
    regionVisible.value = false
    if (entryMode.value === 'normal') {
        resetQuote()
        if (schemeReady.value) void loadOptions()
    }
}

function clearCommercialRegion(): void {
    if (submitting.value) return
    commercialForm.province_code = ''
    commercialForm.province_name = ''
    commercialForm.city_code = ''
    commercialForm.city_name = ''
    commercialForm.district_code = ''
    commercialForm.district_name = ''
}

function tapGuide(): void {
    if (!form.service_date) {
        toast.warning('请先选择服务日期')
        return
    }
    if (!hasRegionContext(form)) {
        openRegion()
    }
}

/* ---------- 套餐与报价 ---------- */

async function loadOptions(): Promise<void> {
    if (!schemeReady.value) return
    const seq = ++optionsSeq
    loadingOptions.value = true
    try {
        const res = await staffManualOrderOptions(payload())
        if (seq !== optionsSeq) return
        packages.value = Array.isArray(res?.packages) ? res.packages : []
        staffName.value = String(res?.staff_name || '')
        addons.value = Array.isArray(res?.addons) ? res.addons : []
    } catch (e: any) {
        if (seq !== optionsSeq) return
        packages.value = []
        toast.error(String(e?.message || '套餐加载失败，请稍后重试'))
    } finally {
        if (seq === optionsSeq) loadingOptions.value = false
    }
}

async function refreshQuote(): Promise<void> {
    if (!form.main_package_id) return
    const seq = ++quoteSeq
    previewing.value = true
    try {
        const res = await staffManualOrderPreview(payload())
        if (seq !== quoteSeq) return
        quote.value = res
    } catch (e: any) {
        if (seq !== quoteSeq) return
        quote.value = null
        toast.error(String(e?.message || '费用计算失败，请稍后重试'))
    } finally {
        if (seq === quoteSeq) previewing.value = false
    }
}

async function selectPackage(id: number): Promise<void> {
    if (submitting.value) return
    if (form.main_package_id === id) return
    form.main_package_id = id
    addonIds.value = []
    quote.value = null
    await loadOptions()
    await refreshQuote()
}

async function toggleAddon(id: number): Promise<void> {
    if (submitting.value) return
    addonIds.value = addonIds.value.includes(id)
        ? addonIds.value.filter((value) => value !== id)
        : [...addonIds.value, id]
    await refreshQuote()
}

/* ---------- 校验与提交 ---------- */

function validateOrder(): boolean {
    if (
        !/^\d{4}-\d{2}-\d{2}$/.test(form.service_date) ||
        form.service_date < today.value
    ) {
        toast.warning('请选择今天或未来的服务日期')
        return false
    }
    if (!hasRegionContext(form)) {
        toast.warning('请选择服务地区')
        return false
    }
    if (!form.main_package_id) {
        toast.warning('请选择本人服务套餐')
        return false
    }
    if (!form.contact_name.trim()) {
        toast.warning('请填写联系人姓名')
        return false
    }
    if (!/^1[3-9]\d{9}$/.test(form.contact_mobile.trim())) {
        toast.warning('请填写有效的 11 位联系电话')
        return false
    }
    return true
}

function validateCommercial(): boolean {
    const title = commercialForm.commercial_title.trim()
    if (!title || title.length > 100) {
        toast.warning('请填写 1~100 字的商单名称')
        return false
    }
    if (
        !/^\d{4}-\d{2}-\d{2}$/.test(commercialForm.service_date) ||
        commercialForm.service_date < today.value
    ) {
        toast.warning('请选择今天或未来的服务日期')
        return false
    }
    const name = commercialForm.contact_name.trim()
    if (!name || name.length > 50) {
        toast.warning('请填写 1~50 字的联系人')
        return false
    }
    if (!/^[\d-]{5,20}$/.test(commercialForm.contact_mobile.trim())) {
        toast.warning('请填写 5~20 位联系电话')
        return false
    }
    const amountText = commercialForm.pay_amount.trim()
    const amount = Number(amountText)
    if (!/^\d+(\.\d{1,2})?$/.test(amountText) || !Number.isFinite(amount) || amount <= 0) {
        toast.warning('请填写有效的商单金额')
        return false
    }
    return true
}

let submitKey = newStaffSubmitKey('smo')
let commercialSubmitKey = newStaffSubmitKey('smc')

async function submitOrder(): Promise<void> {
    if (submitting.value) return
    if (!validateOrder()) return

    submitting.value = true
    try {
        const latest = await staffManualOrderPreview(payload())
        if (latest.quote_hash !== quote.value?.quote_hash) {
            quote.value = latest
            submitKey = newStaffSubmitKey('smo')
            toast.info('费用已更新，请核对后再次提交')
            return
        }

        const proceed = await remindBeforeOaAction()
        if (!proceed) return

        const res = await staffManualOrderCreate({
            ...payload(),
            submit_key: submitKey,
            quote_hash: latest.quote_hash
        })

        if (res?.quote_changed) {
            quote.value = res.quote || latest
            submitKey = newStaffSubmitKey('smo')
            toast.info('费用已更新，请核对后再次提交')
            return
        }

        const orderId = Number(res?.order_id || 0)
        toast.success('录单成功，档期已预占')
        if (!orderId) {
            uni.navigateBack()
            return
        }
        uni.redirectTo({
            url: `/packages/pkg-staff/pages/order-detail/order-detail?id=${orderId}`
        })
    } catch (e: any) {
        const message = String(e?.message || '提交失败，请稍后重试')
        if (message.includes('提交标识')) submitKey = newStaffSubmitKey('smo')
        toast.error(message)
    } finally {
        submitting.value = false
    }
}

async function submitCommercial(): Promise<void> {
    if (submitting.value) return
    if (!validateCommercial()) return

    submitting.value = true
    try {
        const proceed = await remindBeforeOaAction()
        if (!proceed) return

        const res = await staffCommercialOrderCreate({
            commercial_title: commercialForm.commercial_title.trim(),
            service_date: commercialForm.service_date,
            province_code: commercialForm.province_code,
            province_name: commercialForm.province_name,
            city_code: commercialForm.city_code,
            city_name: commercialForm.city_name,
            district_code: commercialForm.district_code,
            district_name: commercialForm.district_name,
            service_address: commercialForm.service_address.trim(),
            contact_name: commercialForm.contact_name.trim(),
            contact_mobile: commercialForm.contact_mobile.trim(),
            pay_amount: Number(formatMoney(commercialForm.pay_amount)),
            commercial_pay_mode: 'pending',
            admin_remark: commercialForm.admin_remark.trim(),
            submit_key: commercialSubmitKey
        })

        const orderId = Number(res?.order_id || 0)
        toast.success('商单已登记，待收款')
        if (!orderId) {
            uni.navigateBack()
            return
        }
        uni.redirectTo({
            url: `/packages/pkg-staff/pages/order-detail/order-detail?id=${orderId}`
        })
    } catch (e: any) {
        const message = String(e?.message || '提交失败，请稍后重试')
        if (message.includes('提交标识')) commercialSubmitKey = newStaffSubmitKey('smc')
        toast.error(message)
    } finally {
        submitting.value = false
    }
}

onLoad((options: Record<string, any> = {}) => {
    today.value = getTodayStr()
    const date = String(options?.date || '').slice(0, 10)
    if (/^\d{4}-\d{2}-\d{2}$/.test(date) && date >= today.value) {
        form.service_date = date
        commercialForm.service_date = date
    }
    if (String(options?.mode || '') === 'commercial') {
        entryMode.value = 'commercial'
    }
    void verify(true)
})
onUnmounted(() => {
    if (lookupTimer) {
        clearTimeout(lookupTimer)
        lookupTimer = null
    }
})
</script>

<style lang="scss" scoped>
.oc {
    box-sizing: border-box;
    padding: var(--sp-2) var(--page-gutter) var(--sp-5);
}

.mode {
    display: flex;
    align-items: center;
    gap: 4rpx;
    margin: var(--sp-2) 0 0;
    padding: 4rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 72rpx;
        border-radius: var(--r-pill);
        transition: background var(--dur-fast) var(--ease-out);

        &.is-on {
            background: var(--c-surface);

            .mode__text {
                color: var(--c-brand-text);
                font-weight: var(--fw-semibold);
            }
        }
    }

    &__text {
        font-size: var(--fs-md);
        color: var(--c-ink-3);
        font-weight: var(--fw-medium);
    }
}

.micro {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-2) var(--sp-1) 0;

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: var(--c-brand);
        flex-shrink: 0;
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.hot {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    min-height: 96rpx;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;
    transition: transform var(--dur-press) var(--ease-out);

    &--gap {
        margin-top: var(--sp-2);
    }

    &--plain {
        border-color: var(--c-control-border);
        border-radius: var(--r-sm);
    }

    &.is-pressed {
        transform: scale(0.99);
    }

    &__icon {
        flex-shrink: 0;
        width: 68rpx;
        height: 68rpx;
        border-radius: var(--r-16);
        background: var(--c-brand-bg);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__icon-glyph {
        color: var(--c-brand-text);
    }

    &__body {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        font-weight: var(--fw-medium);
    }

    &__value {
        font-size: var(--fs-lg);
        color: var(--c-ink);
        font-weight: var(--fw-medium);
        overflow-wrap: anywhere;

        &.is-empty {
            font-size: var(--fs-md);
            color: var(--c-ink-3);
            font-weight: var(--fw-regular);
        }
    }

    &__arrow {
        flex-shrink: 0;
        color: var(--c-ink-3);
    }
}

.guide {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    min-height: 96rpx;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx dashed var(--c-line-strong);
    background: var(--c-surface-2);
    transition: transform var(--dur-press) var(--ease-out);

    &.is-pressed {
        transform: scale(0.99);
    }

    &__icon {
        flex-shrink: 0;
        width: 56rpx;
        height: 56rpx;
        border-radius: var(--r-16);
        background: var(--c-surface);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__glyph {
        color: var(--c-ink-3);
    }

    &__text {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-md);
        color: var(--c-ink-2);
    }

    &__arrow {
        flex-shrink: 0;
        color: var(--c-ink-3);
    }
}

.loading-row {
    padding: var(--sp-2) 0;
}

.empty-block {
    padding: var(--sp-4) 0;

    &__text {
        font-size: var(--fs-md);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.pkg {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    min-height: 104rpx;
    margin-top: var(--sp-2);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;
    transition:
        transform var(--dur-press) var(--ease-out),
        border-color var(--dur-fast) var(--ease-out),
        background var(--dur-fast) var(--ease-out);

    &:first-child {
        margin-top: 0;
    }

    &.is-pressed {
        transform: scale(0.99);
    }

    &.is-on {
        border-color: var(--c-active-border);
        background: var(--c-brand-bg);

        .pkg__name {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }

    &__body {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: var(--sp-1);
    }

    &__name {
        font-size: var(--fs-md);
        color: var(--c-ink);
        font-weight: var(--fw-medium);
        overflow-wrap: anywhere;
    }

    &__meta-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: var(--sp-1);
    }

    &__badge {
        padding: 2rpx var(--sp-2);
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
    }

    &__meta {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        overflow-wrap: anywhere;
    }

    &__right {
        flex-shrink: 0;
        display: flex;
        align-items: center;
        gap: var(--sp-2);
    }

    &__tick {
        flex-shrink: 0;
        width: 40rpx;
        height: 40rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-control-border);
        display: flex;
        align-items: center;
        justify-content: center;
        box-sizing: border-box;
        transition: background var(--dur-fast) var(--ease-out);

        &.is-on {
            border-color: var(--c-brand);
            background: var(--c-brand);
        }
    }

    &__tick-glyph {
        color: var(--c-on-brand);
    }
}

.divider {
    margin: var(--sp-3) 0;
    border-top: 1rpx dashed var(--c-line-strong);
}

.addons__title {
    display: block;
    margin-bottom: var(--sp-2);
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.addon {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    min-height: 88rpx;
    margin-top: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;
    transition: transform var(--dur-press) var(--ease-out);

    &.is-pressed {
        transform: scale(0.99);
    }

    &.is-on {
        border-color: var(--c-active-border);
        background: var(--c-brand-bg);

        .addon__name {
            color: var(--c-brand-text);
        }
    }

    &__box {
        flex-shrink: 0;
        width: 36rpx;
        height: 36rpx;
        border-radius: var(--r-xs);
        border: 1rpx solid var(--c-control-border);
        display: flex;
        align-items: center;
        justify-content: center;
        box-sizing: border-box;
        transition: background var(--dur-fast) var(--ease-out);

        &.is-on {
            border-color: var(--c-brand);
            background: var(--c-brand);
        }
    }

    &__box-glyph {
        color: var(--c-on-brand);
    }

    &__name {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-md);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }
}

.quote-hint {
    margin-top: var(--sp-3);
    padding-top: var(--sp-3);
    border-top: 1rpx dashed var(--c-line-strong);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.quote {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);

    &__row {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__label {
        font-size: var(--fs-md);
        color: var(--c-ink-2);
    }

    &__split {
        display: flex;
        align-items: stretch;
        gap: var(--sp-2);
    }

    &__cell {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
        padding: var(--sp-2) var(--sp-3);
        border-radius: var(--r-sm);
        background: var(--c-surface-2);

        &--right {
            align-items: flex-end;
        }
    }

    &__cell-label {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__cell-value {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__updating {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.field {
    margin-top: var(--sp-3);

    &--first {
        margin-top: 0;
    }

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        margin-bottom: var(--sp-1);

        .field__label {
            margin-bottom: 0;
        }
    }

    &__label {
        display: block;
        margin-bottom: var(--sp-1);
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink-2);
    }

    &__clear {
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
    }

    &__input {
        width: 100%;
        height: 88rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-sm);
        border: 1rpx solid var(--c-control-border);
        background: var(--c-surface);
        font-size: var(--fs-md);
        color: var(--c-ink);
        box-sizing: border-box;
    }

    &__ph {
        color: var(--c-ink-3);
    }
}

.phone {
    display: flex;
    align-items: center;
    gap: var(--sp-2);

    &__input {
        flex: 1;
        min-width: 0;
    }

    &__recheck {
        flex-shrink: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 64rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
        transition: transform var(--dur-press) var(--ease-out);

        &.is-pressed {
            transform: scale(0.97);
        }

        &.is-busy {
            opacity: 0.6;
        }
    }

    &__recheck-text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-brand-text);
    }
}

.match-state {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    margin-top: var(--sp-2);

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: var(--c-warning);
        flex-shrink: 0;
    }

    &__text {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.match-card {
    margin-top: var(--sp-2);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-primary-border);
    background: var(--c-brand-bg);

    &__head {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
    }

    &__avatar {
        flex-shrink: 0;
        width: 72rpx;
        height: 72rpx;
        border-radius: var(--r-pill);
        background: var(--c-brand);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &__avatar-text {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-on-brand);
    }

    &__body {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__name-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: var(--sp-1);
    }

    &__name {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }

    &__mobile {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }
}

.seg {
    display: flex;
    align-items: center;
    gap: 4rpx;
    margin-top: var(--sp-3);
    padding: 4rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 64rpx;
        border-radius: var(--r-pill);
        transition: background var(--dur-fast) var(--ease-out);

        &.is-on {
            background: var(--c-active-bg);

            .seg__text {
                color: var(--c-active-fg);
                font-weight: var(--fw-semibold);
            }
        }
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }
}

.remark {
    position: relative;

    &__input {
        width: 100%;
        height: var(--size-compact-preview);
        padding: var(--sp-2) var(--sp-3) 48rpx;
        border-radius: var(--r-sm);
        border: 1rpx solid var(--c-control-border);
        background: var(--c-surface);
        font-size: var(--fs-md);
        color: var(--c-ink);
        box-sizing: border-box;
    }

    &__count {
        position: absolute;
        right: var(--sp-3);
        bottom: var(--sp-2);
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.money-input {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    height: 104rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    border: 1rpx solid var(--c-control-border);
    background: var(--c-surface);
    box-sizing: border-box;

    &__prefix {
        flex-shrink: 0;
        font-size: var(--fs-xl);
        font-weight: var(--fw-medium);
        color: var(--c-brand-text);
    }

    &__field {
        flex: 1;
        min-width: 0;
        height: 100%;
        font-size: var(--fs-xl);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }
}

.bar {
    display: flex;
    flex-direction: column;
    gap: 4rpx;

    &__note {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

@media (prefers-reduced-motion: reduce) {
    .mode__item,
    .hot,
    .guide,
    .pkg,
    .addon,
    .phone__recheck,
    .seg__item {
        transition: none;

        &.is-pressed {
            transform: none;
        }
    }
}
</style>
