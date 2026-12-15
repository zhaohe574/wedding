<template>
    <!-- 沉浸式导航只在「顶部真有图承接」时成立：
         步骤页有 .bhero 大图（配 0.56 深色 scrim），浅色返回键才看得清，滚过主图再切实底；
         loading 的 .sk__hero 是米色块、无图时是 .bhero__blank，白图标压上去会糊成一片，
         所以 navLight 额外要求 heroImage 已就位（见 script 里的 computed）。 -->
    <page-shell
        bg="page"
        :bottom-bar="true"
        :title="isConfirm ? '确认订单' : ''"
        :nav-variant="!isConfirm && !error ? 'scroll-solid' : 'solid'"
        :nav-tone="navLight ? 'light' : 'dark'"
        nav-background="page"
        :scroll-top="navScrollTop"
        :nav-solid-threshold="navSolidThreshold"
        :nav-capsule-avoid="true"
        nav-back-mode="none"
        @nav-back="onBack"
    >
        <!-- 首屏骨架：hero 米色块 + 卡片骨架 + 底栏金额占位 -->
        <view v-if="loading" class="sk">
            <view class="sk__hero">
                <base-skeleton :rows="2" />
            </view>
            <view class="sk__body">
                <base-skeleton :rows="3" />
            </view>
        </view>

        <!-- 缺参数（business，不可重试）/ 接口失败（可重试） -->
        <base-empty
            v-else-if="error"
            status="error"
            :error-kind="view?.errorKind || 'unknown'"
            :error-text="view?.title"
            :desc="view?.desc"
            :primary-action="view?.primaryAction"
            fixed
            @primary="onPrimary"
            @retry="reloadContext"
        />

        <template v-else>
            <!-- 步骤页统一头图：放大到 860rpx，只保留「日期/地区入口 + 标题 + 价格」三层信息 -->
            <view v-if="!isConfirm" class="bhero">
                <image
                    v-if="heroImage"
                    class="bhero__img"
                    :src="imageUrl(heroImage)"
                    mode="aspectFill"
                />
                <view v-else class="bhero__blank" />
                <view class="bhero__scrim" aria-hidden="true" />

                <!-- 日期 + 地区胶囊：同一点击入口，弹层里一次选完 -->
                <view
                    class="bhero__date"
                    :class="{ 'is-empty': !date || !regionReady }"
                    hover-class="is-pressed"
                    aria-role="button"
                    aria-label="选择服务日期与地区"
                    @tap="openDatePicker"
                >
                    <tn-icon name="calendar" :size="24" />
                    <text class="bhero__date-text">{{ dateCapsuleText }}</text>
                    <tn-icon name="down" :size="20" />
                </view>

                <view class="bhero__info">
                    <text class="bhero__eyebrow">{{ heroEyebrow }}</text>
                    <text class="bhero__name ellipsis">{{ heroTitle }}</text>
                    <view v-if="heroPrice != null" class="bhero__price">
                        <price size="lg" :content="heroPrice" color="var(--c-brand-soft)" />
                        <text class="bhero__unit">{{ heroUnit }}</text>
                    </view>
                    <view v-else-if="activeRoleIncluded" class="bhero__price">
                        <text class="bhero__included">套餐已包含</text>
                    </view>
                </view>
            </view>

            <!-- 所有可选项共享同一阶段，无可选项时直接确认。 -->
            <view v-if="!isConfirm" class="steps-wrap">
                <steps :steps="flowLabels" :current="stageIndex" />
                <view v-if="stageIndex === 1 && optionTabs.length > 1" class="option-tabs">
                    <view
                        v-for="(option, index) in optionTabs"
                        :key="option.key"
                        class="option-tab"
                        :class="{ 'is-active': currentStepKey === option.key }"
                        aria-role="button"
                        @tap="step = index + 2"
                    >
                        <tn-icon v-if="option.selected" name="check" :size="22" />
                        <text>{{ option.label }}</text>
                    </view>
                </view>
            </view>

            <!-- 日期/地区缺失：每一步都顶一条，点了直接开弹层，不允许带着空条件往下走 -->
            <view
                v-if="!isConfirm && (!date || !regionReady)"
                class="needbar"
                hover-class="is-pressed"
                aria-role="button"
                @tap="openDatePicker"
            >
                <tn-icon name="warning" :size="26" class="needbar__icon" />
                <text class="needbar__text">{{ needBarText }}</text>
                <text class="needbar__action">去选择</text>
            </view>

            <!-- ============ 06 选择套餐 ============ -->
            <!-- 步骤切换：每个分支带 key（同上一步不同即重建），入场做一次淡入上浮 -->
            <view v-if="currentStepKey === 'package'" :key="currentStepKey" class="panel bstep">
                <view class="stephead">
                    <text class="stephead__title">选择服务套餐</text>
                </view>

                <view v-if="packages.length" class="optlist">
                    <view
                        v-for="p in packages"
                        :key="pkgId(p)"
                        class="optcard"
                        :class="{ 'is-on': Number(packageId) === Number(pkgId(p)) }"
                        hover-class="is-pressed"
                        aria-role="radio"
                        :aria-checked="Number(packageId) === Number(pkgId(p))"
                        @tap="selectPackage(p)"
                    >
                        <view class="optcard__top">
                            <view class="optcard__namewrap">
                                <text class="optcard__name ellipsis">{{ pkgName(p) }}</text>
                                <view v-if="pkgRecommend(p)" class="optcard__rec">
                                    <tn-icon name="star-fill" :size="14" class="optcard__rec-ic" />
                                    <text class="optcard__rec-text">推荐</text>
                                </view>
                            </view>
                            <view class="optcard__tick" aria-hidden="true">
                                <tn-icon
                                    v-if="Number(packageId) === Number(pkgId(p))"
                                    name="check"
                                    :size="18"
                                />
                            </view>
                        </view>

                        <view
                            v-if="pkgAddonCount(p) || pkgIncludedRoleLabels(p).length"
                            class="optcard__tags"
                        >
                            <text v-if="pkgAddonCount(p)" class="optcard__tag optcard__tag--addon"
                                >含 {{ pkgAddonCount(p) }} 项可选加购</text
                            >
                            <text
                                v-for="tag in pkgIncludedRoleLabels(p)"
                                :key="tag"
                                class="optcard__tag optcard__tag--addon"
                                >{{ tag }}</text
                            >
                        </view>

                        <text v-if="pkgDesc(p)" class="optcard__desc ellipsis-2">{{
                            pkgDesc(p)
                        }}</text>

                        <view class="optcard__price">
                            <price size="md" :content="pkgPrice(p)" />
                            <text class="optcard__unit">/ 场</text>
                            <price
                                v-if="pkgOriginalPrice(p) > Number(pkgPrice(p))"
                                size="sm"
                                :content="pkgOriginalPrice(p)"
                                line-through
                                :trim-zeros="true"
                            />
                        </view>
                    </view>
                </view>
                <base-empty
                    v-else
                    status="empty"
                    empty-text="这档服务暂时不可选"
                    desc="换一位主持人，或过两天再来"
                    action-text="返回详情"
                    show-action
                    @action="onBack"
                />

                <view v-if="packageRuleText" class="bkline">
                    <text class="bkline__sum">{{ packageRuleText }}</text>
                </view>
            </view>

            <!-- 可选服务面板，复用后台配置顺序 -->
            <booking-addon-step
                v-else-if="activeAddon"
                :key="currentStepKey"
                class="bstep"
                :addon="activeAddon"
                :selected="selectedAddons.includes(addonId(activeAddon))"
                @toggle="toggleAddon(addonId(activeAddon))"
            />

            <!-- ============ 可选服务：婚礼管家 / 婚礼督导 ============ -->
            <booking-role-step
                v-else-if="activeRoleSlot"
                :key="currentStepKey"
                class="bstep"
                :role="activeRole"
                :needed="activeRoleNeeded"
                :picked="activeRolePicked"
                :candidates="activeRoleCandidates"
                :loading="activeRoleLoading"
                :price-text="activeRolePriceText"
                :foot-text="activeRoleFootText"
                :included="activeRoleIncluded"
                :self-pick-enabled="activeRoleSelfPick"
                :image-url="imageUrl"
                @set-needed="setActiveRoleNeeded"
                @pick="pickRoleCandidate"
                @open-detail="openRolePersonDetail"
            />

            <!-- ============ 08 订单确认 ============ -->
            <booking-confirm-step
                v-else
                :key="currentStepKey"
                class="bstep"
                ref="confirmStepRef"
                :date-day="dateDay"
                :date-year-week="dateYearWeek"
                :order-badge="orderBadge"
                :current-package-name="currentPackageName"
                :staff-name="staffName"
                :staff-avatar="staffAvatar"
                :staff-meta-text="staffMetaText"
                :city-venue-text="cityVenueText"
                :lock-state="lockState"
                :lock-summary-text="lockSummaryText"
                :order-id="orderId"
                :order-pending-confirm="orderPendingConfirm"
                :package-price-text="packagePriceText"
                :package-rules="packageRules"
                :quote-role-rows="quoteRoleRows"
                :has-available-addons="hasAddonStep"
                :addon-title="addonTitle"
                :selected-addon-list="selectedAddonList"
                :addon-sum-text="addonSumText"
                :upsell-addon="upsellAddon"
                :contact-line="contactLine"
                :contact-block-error="contactBlockError"
                :service-region-text="serviceRegionText"
                :service-address="form.service_address"
                :address-block-error="addressBlockError"
                :flash-target="flashTarget"
                :quote="quote"
                :quote-state="quoteState"
                :quote-error="quoteError"
                :addon-only-amount="addonOnlyAmount"
                :role-price-sum="rolePriceSum"
                :amount-mismatch="amountMismatch"
                :is-full-payment="isFullPayment"
                :deposit-text="depositText"
                :balance-text="balanceText"
                :balance-due-text="balanceDueText"
                :remark="form.remark"
                :validation-errors="validationErrors"
                :validation-warns="validationWarns"
                :submit-error="submitError"
                :agreed="agreed"
                :agree-error="agreeError"
                :image-url="imageUrl"
                @open-date-picker="openDatePicker"
                @go-order-detail="goOrderDetail"
                @relock="relockSchedule"
                @edit-step="editStep"
                @add-upsell="addUpsell"
                @open-contact="openSheet('contact')"
                @open-address="openSheet('address')"
                @open-remark="openSheet('remark')"
                @retry-preview="runPreview"
                @update:agreed="onAgreedChange"
            />
        </template>

        <!-- 吸底操作栏：左侧金额 + 右侧主操作，随 step 变化 -->
        <template #bottom>
            <bottom-bar v-if="!loading && !error">
                <view class="abp">
                    <text class="abp__label">{{ barLabelView }}</text>
                    <view class="abp__row">
                        <view v-if="barAmountView != null" class="abp__amount">
                            <price size="lg" :content="barAmountView" :trim-zeros="false" />
                        </view>
                        <text v-else class="abp__na">—</text>
                        <text v-if="totalHintText" class="abp__hint">{{ totalHintText }}</text>
                    </view>
                </view>
                <template #actions>
                    <view class="abtns">
                        <base-button
                            v-if="step > 1 && !isConfirm"
                            text="上一步"
                            variant="ghost"
                            size="md"
                            :block="false"
                            @click="prevStep"
                        />
                        <base-button
                            v-if="!isConfirm"
                            :text="nextButtonText"
                            variant="ink"
                            size="md"
                            :block="false"
                            @click="nextStep"
                        />
                        <base-button
                            v-else
                            :text="submitButtonText"
                            variant="ink"
                            size="md"
                            :block="false"
                            :loading="submitting"
                            @click="onPrimaryTap"
                        />
                    </view>
                </template>
            </bottom-bar>

            <booking-date-sheet
                v-model="datePickerVisible"
                :date="date"
                :region="region"
                :min-date="minSelectableDate"
                :max-date="maxSelectableDate"
                @confirm="onDatePickerConfirm"
            />

            <booking-edit-sheet
                v-model="sheetVisible"
                :mode="sheetMode"
                :form="form"
                :service-region-text="serviceRegionText"
                @switch-region="switchRegionFromSheet"
                @save="saveSheet"
            />

            <app-toast />
        </template>
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 06 选择套餐 / 07 选择附加项 / 08 订单确认（设计稿 2585–2855）。
 * 页面壳负责编排：步骤流转、头图/底栏展示、弹层调度，
 * 锁档状态机 / 角色选人 / 核价下单分别下沉到同目录 composables 与子组件。
 */
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { onLoad, onPageScroll, onShareAppMessage, onShow, onUnload } from '@dcloudio/uni-app'
import { formatDate, parseDateValue } from '@shared/utils/format'
import { getScheduleRule, getStaffDetail } from '@/api/catalog'
import { getNavBarHeight } from '@/platform/device'
import { toast } from '@/composables/useToast'
import { FB } from '@/constants/feedback'
import { report } from '@/platform/report'
import { preloadSubscribeTemplates } from '@/platform/subscribe'
import { useAppStore } from '@/stores/app'
import { useUserStore } from '@/stores/user'
import { resolveBookingContext, saveBookingContext } from '@/utils/booking-context'
import { navigate } from '@/utils/link'
import { sortStaffPackages } from '@/utils/package-sort'
import { EMPTY_REGION, hasRegionContext, regionParams, type RegionContext } from '@/utils/region'
import { resolveErrorView } from '@/utils/resolveErrorView'
import { buildShare, enableShareMenu } from '@/utils/share'
import {
    activateShareLock,
    getLockedStaffDetailUrl,
    isShareLocked,
    lockedStaffId,
    safeReturnToLockedStaff
} from '@/utils/share-lock'
import {
    addonId,
    addonImage,
    addonPrice,
    isRoleSelfPickEnabled,
    maskMobile,
    money,
    pkgId,
    pkgImage,
    pkgIncludeRole,
    pkgIncludedRoleLabels,
    pkgName,
    pkgPrice,
    validateBookingField,
    type BookingEditSheetSavePayload,
    type BookingFocusTarget,
    type BookingFormData,
    type BookingSheetMode,
    type BookingValidateField
} from './booking-helpers'
import BookingAddonStep from './components/booking-addon-step.vue'
import BookingConfirmStep from './components/booking-confirm-step.vue'
import BookingDateSheet from './components/booking-date-sheet.vue'
import BookingEditSheet from './components/booking-edit-sheet.vue'
import BookingRoleStep from './components/booking-role-step.vue'
import { useBookingLock } from './useBookingLock'
import { useBookingOrder } from './useBookingOrder'
import { useBookingRoles } from './useBookingRoles'

const appStore = useAppStore()
const userStore = useUserStore()

const step = ref(1)
const loading = ref(true)
const error = ref(false)
const confirmStepRef = ref<InstanceType<typeof BookingConfirmStep> | null>(null)

const rawError = ref<unknown>(null)
const view = computed(() =>
    resolveErrorView(staffId.value ? (rawError.value as any) : new Error(FB.ERR_PARAM_MISSING), {
        hasForm: true,
        reason: staffId.value ? undefined : 'param-missing'
    })
)

const staffId = ref(0)
const date = ref('')
const region = ref<RegionContext>({ ...EMPTY_REGION })
const packages = ref<any[]>([])
const addons = ref<any[]>([])
const roleConfigs = ref<any[]>([])

const packageId = ref(0)
const waitlistId = ref(0)
const selectedAddons = ref<number[]>([])

const staffName = ref('')
const staffAvatar = ref('')
const staffCover = ref('')
const staffRole = ref('')
const staffRating = ref(0)
const staffOrderCount = ref(0)
const city = ref('')

const agreed = ref(false)
const agreeError = ref('')
const orderId = ref(0)

const form = reactive<BookingFormData>({
    contact_name: '',
    contact_mobile: '',
    booking_role: '',
    service_address: '',
    remark: ''
})
const errors = reactive<Record<BookingValidateField, string>>({
    contact_name: '',
    contact_mobile: '',
    service_address: ''
})
const formErrorVisible = ref(false)
const flashTarget = ref<'' | BookingFocusTarget>('')
let flashTimer: ReturnType<typeof setTimeout> | null = null

const datePickerVisible = ref(false)
const sheetVisible = ref(false)
const sheetMode = ref<BookingSheetMode>('contact')
const minSelectableDate = ref('')
const maxSelectableDate = ref('')

const {
    lockState,
    orderBadge,
    lockSummaryText,
    syncLockClock,
    doLock,
    relockSchedule,
    releaseActiveLock,
    markOrderCreated
} = useBookingLock({ staffId, date, orderId })

/* ---------------- 流程步骤：语义 key 驱动，步数随可选项伸缩 ---------------- */

/**
 * 角色步的 key 与 useBookingRoles 内部 filter（butler / director）同口径。
 * 该 composable 不在本次改动范围，这里独立声明一份，避免流程定义反向依赖它造成循环。
 */
const ROLE_STEP_KEYS = ['butler', 'director']

type FlowStepKey = 'package' | `addon:${number}` | `role:${string}` | 'confirm'
type FlowStepItem = { key: FlowStepKey; label: string; addonId?: number; roleKey?: string }

const roleSlots = computed(() =>
    roleConfigs.value
        .filter((r) => ROLE_STEP_KEYS.includes(String(r?.role_key || '')))
        .map((r) => ({
            key: String(r.role_key || ''),
            label: String(r.role_label || '关联服务')
        }))
)

const currentPackage = computed(() =>
    packages.value.find((p) => pkgId(p) === Number(packageId.value))
)

/**
 * 当前套餐绑定的附加项：只认套餐自己的 addon_ids。
 * 没绑定就是空 —— 不 fallback 到全场 addons，否则会选出后端必然拒绝的组合。
 */
const availableAddons = computed(() => {
    const pkg = currentPackage.value
    if (!pkg) return []
    const rawIds = pkg?.addon_ids ?? pkg?.package?.addon_ids
    if (!Array.isArray(rawIds) || !rawIds.length) return []
    const bound = new Set(rawIds.map(Number))
    return addons.value.filter((a) => bound.has(addonId(a)))
})

const hasAddonStep = computed(() => availableAddons.value.length > 0)

const flowSteps = computed<FlowStepItem[]>(() => {
    const items: FlowStepItem[] = [{ key: 'package', label: '套餐' }]
    for (const a of availableAddons.value) {
        const id = addonId(a)
        items.push({
            key: `addon:${id}` as FlowStepKey,
            label: String(a?.name || '附加项'),
            addonId: id
        })
    }
    for (const slot of roleSlots.value) {
        items.push({ key: `role:${slot.key}` as FlowStepKey, label: slot.label, roleKey: slot.key })
    }
    items.push({ key: 'confirm', label: '确认' })
    return items
})

const flowLabels = computed(() =>
    flowSteps.value.length > 2 ? ['套餐', '可选服务', '确认'] : ['套餐', '确认']
)
const stageIndex = computed(() =>
    step.value === 1 ? 0 : isConfirm.value ? flowLabels.value.length - 1 : 1
)
const confirmStep = computed(() => flowSteps.value.length)
const isConfirm = computed(() => step.value === confirmStep.value)
const currentStepItem = computed<FlowStepItem | null>(() => flowSteps.value[step.value - 1] || null)
const currentStepKey = computed<FlowStepKey | ''>(() => currentStepItem.value?.key || '')

const activeAddon = computed(() => {
    const id = currentStepItem.value?.addonId
    if (id === undefined) return null
    return availableAddons.value.find((a) => addonId(a) === Number(id)) || null
})
const activeAddonIndex = computed(() =>
    activeAddon.value ? availableAddons.value.indexOf(activeAddon.value) : -1
)
const activeRoleKey = computed(() => currentStepItem.value?.roleKey || '')

/** 语义步整体伸缩（换套餐增减附加项）时，跟随当前步骤的 key 保持不跳变 */
watch(flowSteps, (next, prev) => {
    if (step.value <= 1) return
    const prevKey = prev?.[step.value - 1]?.key
    if (prevKey) {
        const index = next.findIndex((s) => s.key === prevKey)
        if (index >= 0) {
            step.value = index + 1
            return
        }
    }
    if (step.value > next.length) step.value = next.length
})

/** 角色配置变化等导致总步数收缩时，把越界的 step 收回最后一个合法步 */
watch(confirmStep, (max) => {
    if (step.value > max) step.value = max
})

let invalidateQuoteRef: () => void = () => undefined

const {
    rolePicked,
    roleWanted,
    flowRoles,
    activeRole,
    activeRoleNeeded,
    activeRoleIncluded,
    activeRoleSelfPick,
    activeRolePicked,
    activeRoleCandidates,
    activeRoleLoading,
    activeRolePriceText,
    activeRoleFootText,
    roleEstimateSum,
    setActiveRoleNeeded,
    pickRoleCandidate,
    openRolePersonDetail,
    consumePickedFromDetail,
    resetAllRoles,
    pruneUnavailableRoles,
    pruneIncludedRoles
} = useBookingRoles({
    staffId,
    date,
    region,
    roleConfigs,
    currentPackage,
    activeRoleKey,
    isConfirm,
    onInvalidateQuote: () => invalidateQuoteRef()
})

/** 当前步骤如果落在角色步，返回对应的步骤槽（key / label），否则 null */
const activeRoleSlot = computed(
    () => roleSlots.value.find((s) => s.key === currentStepItem.value?.roleKey) || null
)

const optionTabs = computed(() =>
    flowSteps.value.slice(1, -1).map((item) => ({
        ...item,
        selected:
            item.addonId !== undefined
                ? selectedAddons.value.includes(item.addonId)
                : !!item.roleKey &&
                  (pkgIncludeRole(currentPackage.value, item.roleKey) || !!roleWanted[item.roleKey])
    }))
)

function buildParams() {
    const params: Record<string, any> = {
        staff_id: staffId.value,
        package_id: packageId.value,
        ...regionParams(region.value)
    }
    if (date.value) params.date = date.value
    if (waitlistId.value > 0) params.waitlist_id = waitlistId.value
    if (selectedAddons.value.length) params.addon_ids = [...selectedAddons.value]
    for (const r of flowRoles.value) {
        const key = r.role_key
        if (pkgIncludeRole(currentPackage.value, key)) continue
        if (isRoleSelfPickEnabled(r)) {
            const picked = rolePicked[key]
            if (!picked?.staff_id || !picked?.package_id) continue
            params[`${key}_staff_id`] = picked.staff_id
            params[`${key}_package_id`] = picked.package_id
        } else if (roleWanted[key]) {
            params[`${key}_needed`] = 1
        }
    }
    return params
}

const {
    quote,
    quoteRoleItems,
    validationErrors,
    validationWarns,
    quoteState,
    quoteError,
    submitError,
    orderPendingConfirm,
    submitting,
    balanceCents,
    amountMismatch,
    depositText,
    balanceText,
    isFullPayment,
    balanceDueText,
    invalidateQuote,
    runPreview,
    handleSubmit,
    goOrderDetail
} = useBookingOrder({
    staffId,
    date,
    form,
    orderId,
    lockState,
    agreed,
    agreeError,
    formErrorVisible,
    getBarAmount: () => barAmount.value,
    buildParams,
    validate,
    focusFirstError,
    relockSchedule,
    markOrderCreated
})
invalidateQuoteRef = invalidateQuote

/* ---------------- 展示与金额派生 ---------------- */

const nextButtonText = computed(() => {
    if (isConfirm.value) return '提交申请'
    return step.value === 1 && confirmStep.value > 2 ? '选择服务' : '确认订单'
})

function imageUrl(url?: string) {
    if (!url) return ''
    const raw = String(url).trim()
    if (!raw) return ''
    if (/^https?:\/\//i.test(raw)) return raw
    if (raw.startsWith('//')) return `https:${raw}`
    const domain = String((appStore.config && appStore.config.domain) || '').replace(/\/+$/, '')
    if (!domain) return raw
    return `${domain}/${raw.replace(/^\/+/, '')}`
}

/* ---- 套餐 / 附加项字段归一：顶层与 .package 两种来源都收 ---- */

function pkgAddonIds(p: any): number[] {
    const raw = p?.addon_ids ?? p?.package?.addon_ids
    return Array.isArray(raw) ? raw.map(Number).filter((n) => n > 0) : []
}

function pkgAddonCount(p: any) {
    return pkgAddonIds(p).length
}

function pkgRecommend(p: any) {
    return Number(p?.is_recommend ?? p?.package?.is_recommend ?? 0) === 1
}

function pkgDesc(p: any) {
    const text = p?.description ?? p?.package?.description
    return text ? String(text) : ''
}

function pkgOriginalPrice(p: any) {
    const n = Number(p?.original_price ?? p?.package?.original_price ?? 0)
    return Number.isFinite(n) ? n : 0
}

const currentPackageName = computed(() => (currentPackage.value ? pkgName(currentPackage.value) : ''))
const regionReady = computed(() => hasRegionContext(region.value))
const dateLabel = computed(() => {
    const d = parseDateValue(date.value)
    if (!d) return '选择日期'
    const w = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][d.getDay()]
    return `${formatDate(d, 'MM.DD')} ${w}${city.value ? ` · ${city.value}` : ''}`
})
const dateCapsuleText = computed(() => {
    if (!date.value && !regionReady.value) return '选择日期与地区'
    if (!date.value) return `选择日期 · ${city.value || '已选地区'}`
    if (!regionReady.value) return `${dateLabel.value} · 选择地区`
    return dateLabel.value
})
const needBarText = computed(() => {
    if (!date.value && !regionReady.value) return '请先选择服务日期与地区，价格按地区计算'
    if (!date.value) return '请先选择服务日期，未选日期无法算价'
    return '请先选择服务地区，未选地区无法算价'
})
const dateDay = computed(() => (date.value ? formatDate(date.value, 'MM.DD', '待定') : '待定'))
const dateYearWeek = computed(() => {
    const d = parseDateValue(date.value)
    if (!d) return '日期待定'
    const w = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][d.getDay()]
    return `${d.getFullYear()} ${w}`
})

const heroImage = computed(() => {
    if (activeRole.value) return activeRole.value.image || ''
    if (activeAddon.value) {
        return (
            addonImage(activeAddon.value) || pkgImage(currentPackage.value) || staffCover.value
        )
    }
    return pkgImage(currentPackage.value) || staffCover.value
})
const navLight = computed(
    () => !isConfirm.value && !error.value && !loading.value && !!heroImage.value
)

/**
 * 头图（.bhero 860rpx）一过顶就切实底导航：
 * 阈值 = 主图像素高 - 导航总高（状态栏 + 胶囊行），下限 40px 兜底。
 * scrollTop 只写 0 / 阈值+1 两档 —— 连续值会让 mp-weixin 每帧 setData，
 * 长列表滚动肉眼可见地掉帧。
 */
const navSolidThreshold = Math.max(40, Math.round(uni.upx2px(860) - getNavBarHeight()))
const navScrollTop = ref(0)
onPageScroll((e: any) => {
    const top = Number(e?.scrollTop || 0)
    const next = top > navSolidThreshold ? navSolidThreshold + 1 : 0
    if (navScrollTop.value !== next) navScrollTop.value = next
})

const heroEyebrow = computed(() => {
    const prefix = `STEP ${stageIndex.value + 1} / ${flowLabels.value.length}`
    if (activeRole.value) {
        return activeRoleIncluded.value ? `${prefix} · 套餐已包含` : `${prefix} · 可选服务`
    }
    if (activeAddon.value) {
        const count = availableAddons.value.length
        return count > 1
            ? `${prefix} · 附加项 ${activeAddonIndex.value + 1}/${count}`
            : `${prefix} · 附加项`
    }
    return `${prefix} · 服务套餐`
})
const heroTitle = computed(() => {
    if (isConfirm.value || currentStepKey.value === 'package') {
        return currentPackageName.value || '服务套餐'
    }
    if (activeRole.value) return activeRole.value.role_label || '可选服务'
    if (activeAddon.value) return String(activeAddon.value.name || '附加项')
    return currentPackageName.value || '服务套餐'
})
const selectedAddonList = computed(() =>
    availableAddons.value.filter((a) => selectedAddons.value.includes(addonId(a)))
)
const upsellAddon = computed(
    () =>
        availableAddons.value.find((a) => !selectedAddons.value.includes(addonId(a))) || null
)
const addonSumText = computed(() => {
    const sum = selectedAddonList.value.reduce((acc, a) => acc + Number(addonPrice(a) || 0), 0)
    return sum > 0 ? `+¥${money(sum)}` : '+¥0'
})
const heroPrice = computed(() => {
    if (isConfirm.value || currentStepKey.value === 'package') {
        return currentPackage.value ? pkgPrice(currentPackage.value) : null
    }
    if (activeRole.value) {
        if (activeRoleIncluded.value) return null
        const price = Number(activeRole.value.default_price || 0)
        return price > 0 ? price : null
    }
    if (activeAddon.value) return addonPrice(activeAddon.value)
    return currentPackage.value ? pkgPrice(currentPackage.value) : null
})
const heroUnit = computed(() => {
    if (isConfirm.value || currentStepKey.value === 'package') return '/ 场'
    if (activeRole.value) return '/ 位'
    return '/ 项'
})

const rolePriceSum = computed(() => {
    const quoted = quoteRoleItems.value.reduce(
        (acc: number, i: any) => acc + Number(i?.price || 0),
        0
    )
    return quoted > 0 ? quoted : roleEstimateSum.value
})
const ROLE_QUOTE_LABELS: Record<string, string> = {
    butler: '婚礼管家',
    director: '婚礼督导'
}
const quoteRoleRows = computed(() => {
    const rows: Array<{ role_key: string; role_label: string; text: string }> = []
    for (const key of ROLE_STEP_KEYS) {
        const label = ROLE_QUOTE_LABELS[key] || '关联服务'
        if (pkgIncludeRole(currentPackage.value, key)) {
            rows.push({ role_key: key, role_label: label, text: '套餐已包含' })
            continue
        }
        const role = flowRoles.value.find((r) => r.role_key === key)
        if (!role) continue
        const quoted = quoteRoleItems.value.find(
            (i: any) => String(i?.item_meta?.role_key || '') === key
        )
        if (isRoleSelfPickEnabled(role) && rolePicked[key]) {
            const picked = rolePicked[key]
            rows.push({
                role_key: key,
                role_label: String(role.role_label || label),
                text: `${quoted?.staff?.name || picked.name} · ¥${money(
                    quoted?.price ?? picked.price
                )}`
            })
            continue
        }
        if (!isRoleSelfPickEnabled(role) && roleWanted[key]) {
            const price = Number(quoted?.price ?? role.default_price ?? 0)
            rows.push({
                role_key: key,
                role_label: String(role.role_label || label),
                text: price > 0 ? `¥${money(price)}` : '免费加选'
            })
        }
    }
    return rows
})
const addonOnlyAmount = computed(() =>
    Math.max(0, Number(quote.value?.addon_amount || 0) - rolePriceSum.value)
)

/** 套餐规则：只认规则字段，不再兜底时长文案 */
const packageRuleText = computed(() => {
    const p = currentPackage.value
    const rules = p?.rules || p?.package?.rules || ''
    return rules ? String(rules) : ''
})
/** 确认页说明：没有规则时退回套餐说明 */
const packageRules = computed(() => {
    const p = currentPackage.value
    const text = packageRuleText.value || p?.description || p?.package?.description || ''
    return text ? String(text) : ''
})
const packagePriceText = computed(() => {
    const quoted = Number(quote.value?.service_amount || 0)
    const price =
        quoted > 0 ? quoted : Number(currentPackage.value ? pkgPrice(currentPackage.value) : 0)
    return price > 0 ? `¥${money(price)}` : ''
})
const staffMetaText = computed(() => {
    const parts: string[] = []
    if (staffRole.value) parts.push(staffRole.value)
    if (staffRating.value > 0) parts.push(`${staffRating.value} 分`)
    if (staffOrderCount.value > 0) parts.push(`${staffOrderCount.value} 单`)
    return parts.join(' · ')
})
const addonTitle = computed(() =>
    selectedAddonList.value.length ? `附加项 · ${selectedAddonList.value.length} 项` : '附加项'
)
const contactLine = computed(() => {
    const name = String(form.contact_name || '').trim()
    const mobile = String(form.contact_mobile || '').trim()
    if (!name || !mobile) return ''
    return `${name} · ${maskMobile(mobile)}`
})
const contactBlockError = computed(() => {
    if (!formErrorVisible.value) return ''
    const nameErr = errors.contact_name
    const mobileErr = errors.contact_mobile
    if (nameErr && mobileErr) return '请完善联系人姓名和手机号'
    return nameErr || mobileErr || ''
})
const addressBlockError = computed(() =>
    formErrorVisible.value && errors.service_address ? '请填写详细地址' : ''
)
const serviceRegionText = computed(() => {
    const r = region.value
    const text = [r.province_name, r.city_name, r.district_name].filter(Boolean).join(' · ')
    return text || city.value
})
const cityVenueText = computed(() => {
    const addr = String(form.service_address || '').trim()
    const area = serviceRegionText.value
    if (area && addr) return `${area} · ${addr}`
    return addr || area || '场地待确认'
})

const barAmount = computed<number | string | null>(() => {
    if (currentStepKey.value === 'package') {
        return currentPackage.value ? pkgPrice(currentPackage.value) : null
    }
    if (!isConfirm.value) {
        const base = Number(currentPackage.value ? pkgPrice(currentPackage.value) : 0)
        const add = selectedAddonList.value.reduce((acc, a) => acc + Number(addonPrice(a) || 0), 0)
        return base + add + roleEstimateSum.value
    }
    const dep = quote.value?.deposit_amount
    if (dep !== undefined && dep !== null && Number(dep) > 0) return dep
    const t = quote.value?.total_amount
    return t === undefined || t === null || t === '' ? null : t
})
const barLabel = computed(() => {
    if (currentStepKey.value === 'package') return '当前套餐'
    if (!isConfirm.value) return '当前合计'
    if (!(balanceCents.value && balanceCents.value > 0)) return '订单总额'
    return quote.value?.deposit_amount && Number(quote.value.deposit_amount) > 0
        ? '确认后定金'
        : '订单总额'
})
const barAmountView = computed(() =>
    isConfirm.value && (lockState.value === 'failed' || orderPendingConfirm.value)
        ? null
        : barAmount.value
)
const barLabelView = computed(() => {
    if (!isConfirm.value) return barLabel.value
    if (orderPendingConfirm.value) return '待确认'
    if (lockState.value === 'failed') return '档期已被占用'
    if (lockState.value === 'expired') return '档期已释放'
    return barLabel.value
})
const totalHintText = computed(() => {
    if (!isConfirm.value || quoteState.value !== 'ready' || orderPendingConfirm.value) return ''
    const total = Number(quote.value?.total_amount || 0)
    const pay = Number(barAmount.value || 0)
    if (!(total > 0) || Math.abs(total - pay) < 0.01) return ''
    return `合计 ¥${money(total)}`
})
const submitButtonText = computed(() => {
    if (submitting.value) return '提交中…'
    if (!isConfirm.value) return '下一步'
    if (orderPendingConfirm.value || orderId.value) return '查看订单'
    if (lockState.value === 'failed') return '重新选择日期'
    if (lockState.value === 'expired') return '重新锁档'
    if (lockState.value === 'locking') return '正在锁档…'
    if (quoteState.value === 'failed') return '重新获取报价'
    if (quoteState.value === 'loading' || quoteState.value === 'idle') return '正在核价…'
    if (barAmount.value === null) return '金额待确认'
    return '提交申请'
})

/* ---------------- 交互与流程控制 ---------------- */

/** 只保留新套餐仍绑定的附加项，避免把后端必然拒绝的组合带进核价 */
function pruneSelectedAddons() {
    const allowed = new Set(availableAddons.value.map((a) => addonId(a)))
    const next = selectedAddons.value.filter((id) => allowed.has(id))
    if (next.length !== selectedAddons.value.length) selectedAddons.value = next
}

function selectPackage(p: any) {
    const next = pkgId(p)
    if (Number(next) === Number(packageId.value)) return
    packageId.value = next
    pruneSelectedAddons()
    pruneIncludedRoles()
    invalidateQuote()
}

function toggleAddon(id: number) {
    const i = selectedAddons.value.indexOf(id)
    if (i >= 0) selectedAddons.value.splice(i, 1)
    else selectedAddons.value.push(id)
    invalidateQuote()
}

/**
 * 确认页加购：invalidateQuote 会把核价打回 idle，
 * 不立即重算就会卡在「正在核价…」；条件不满足（已建单 / 缺日期）时交给既有流程。
 */
function addUpsell() {
    if (submitting.value || orderId.value) return
    const a = upsellAddon.value
    if (!a) return
    const id = addonId(a)
    if (!selectedAddons.value.includes(id)) selectedAddons.value.push(id)
    invalidateQuote()
    if (!isConfirm.value || orderId.value || orderPendingConfirm.value) return
    if (!packageId.value || !date.value || !regionReady.value) return
    void runPreview()
}

function validateField(key: BookingValidateField) {
    errors[key] = validateBookingField(key, form[key])
}

function validate() {
    validateField('contact_name')
    validateField('contact_mobile')
    validateField('service_address')
    return !errors.contact_name && !errors.contact_mobile && !errors.service_address
}

function focusFirstError(explicitTarget?: BookingFocusTarget) {
    const target: BookingFocusTarget =
        explicitTarget ?? (errors.contact_name || errors.contact_mobile ? 'contact' : 'address')
    if (target !== 'agree') formErrorVisible.value = true
    // 连续点击命中同一区块时也要重新触发闪烁：先清空，再在下一帧挂回目标
    flashTarget.value = ''
    if (flashTimer) clearTimeout(flashTimer)
    nextTick(() => {
        flashTarget.value = target
        flashTimer = setTimeout(() => {
            flashTarget.value = ''
        }, 1500)
    })
    confirmStepRef.value?.scrollToBlock?.(target)
    toast.info(
        target === 'contact'
            ? '请完善联系人信息'
            : target === 'address'
              ? '请填写服务地址'
              : '请先阅读并勾选协议'
    )
}

function onAgreedChange(val: boolean) {
    agreed.value = val
    if (val) agreeError.value = ''
}

function openSheet(mode: BookingSheetMode) {
    sheetMode.value = mode
    sheetVisible.value = true
}

function switchRegionFromSheet() {
    sheetVisible.value = false
    setTimeout(() => openDatePicker(), 260)
}

function saveSheet(payload: BookingEditSheetSavePayload) {
    if (payload.mode === 'contact') {
        form.contact_name = payload.contact_name
        form.contact_mobile = payload.contact_mobile
        form.booking_role = payload.booking_role || ''
        errors.contact_name = ''
        errors.contact_mobile = ''
    } else if (payload.mode === 'address') {
        form.service_address = payload.service_address
        errors.service_address = ''
    } else {
        form.remark = payload.remark
    }
    sheetVisible.value = false
}

function onBack() {
    if (submitting.value) return
    if (step.value > 1) {
        prevStep()
        return
    }
    const pages = getCurrentPages()
    if (pages.length > 1) uni.navigateBack()
    else if (isShareLocked.value) safeReturnToLockedStaff()
    else uni.switchTab({ url: '/pages/index/index' })
}

function onPrimary() {
    const kind = view.value?.primaryAction?.kind
    if (kind === 'retry' || kind === 'refresh') {
        void reloadContext()
        return
    }
    if (kind === 'reselect' || kind === 'back') {
        onBack()
        return
    }
    if (kind === 'login') navigate({ path: '/pages/login/login' })
}

function resetScrollAfterStepChange() {
    // 归零同步复位导航实底态：pageScrollTo 的回调/onPageScroll 不一定在切步后立即触发，
    // 不复位会带着上一屏的 threshold+1 进新步骤，导航停在实底态（该透明却实底）
    navScrollTop.value = 0
    nextTick(() => uni.pageScrollTo({ scrollTop: 0, duration: 0 }))
}

function ensureDateTime(): boolean {
    if (date.value && regionReady.value) return true
    toast.info(!date.value ? '请先选择服务日期' : '请先选择服务地区')
    openDatePicker()
    return false
}

function nextStep() {
    if (!ensureDateTime()) return
    if (isConfirm.value) return
    if (currentStepKey.value === 'package' && !packageId.value) {
        toast.info('请选择套餐')
        return
    }
    if (step.value === 1 && confirmStep.value > 2) {
        step.value = 2
        resetScrollAfterStepChange()
        return
    }
    // 所有选项可自由切换，确认前统一校验，定位尚未选完的角色。
    for (const role of flowRoles.value) {
        const key = role.role_key
        if (
            !roleWanted[key] ||
            pkgIncludeRole(currentPackage.value, key) ||
            !isRoleSelfPickEnabled(role)
        )
            continue
        const picked = rolePicked[key]
        if (!picked?.staff_id || !picked.package_id) {
            const index = flowSteps.value.findIndex((item) => item.roleKey === key)
            if (index >= 0) step.value = index + 1
            toast.info(`请选择${role.role_label}人员`)
            return
        }
    }
    step.value = confirmStep.value
    resetScrollAfterStepChange()
    if (isConfirm.value) {
        if (quoteState.value !== 'ready') runPreview()
        doLock()
    }
}

function prevStep() {
    if (step.value > 1) {
        step.value = isConfirm.value && confirmStep.value > 2 ? 2 : 1
        resetScrollAfterStepChange()
    }
}

/** 语义 key（'package' / 'addon:*' / 'role:*'）与数字步序都收，统一换算成 flowSteps 下标 */
function editStep(target: number | FlowStepKey | 'addon') {
    if (!isConfirm.value || submitting.value || orderId.value) return
    const index =
        typeof target === 'number'
            ? Math.round(target) - 1
            : target === 'addon'
              ? flowSteps.value.findIndex((s) => s.key.startsWith('addon:'))
              : flowSteps.value.findIndex((s) => s.key === target)
    if (index < 0) return
    step.value = Math.min(Math.max(1, index + 1), confirmStep.value)
    resetScrollAfterStepChange()
}

function onPrimaryTap() {
    syncLockClock()
    if (submitting.value || loading.value || error.value) return
    if (orderPendingConfirm.value || orderId.value) {
        goOrderDetail()
        return
    }
    if (lockState.value === 'locking') return toast.info('正在锁档，请稍候')
    if (lockState.value === 'failed') {
        openDatePicker()
        return
    }
    if (lockState.value === 'expired') {
        relockSchedule()
        return
    }
    if (quoteState.value === 'failed') {
        runPreview()
        return
    }
    if (quoteState.value === 'loading' || quoteState.value === 'idle') {
        toast.info('正在核价，请稍候')
        return
    }
    if (barAmount.value === null) {
        runPreview()
        return
    }
    handleSubmit()
}

async function loadScheduleRule() {
    try {
        const rule: any = await getScheduleRule()
        minSelectableDate.value = String(rule?.min_selectable_date || '')
        maxSelectableDate.value = String(rule?.max_selectable_date || '')
    } catch {
        // 规则接口失败不阻断
    }
}

function openDatePicker() {
    if (submitting.value || orderId.value) return
    datePickerVisible.value = true
    if (!minSelectableDate.value) loadScheduleRule()
}

/**
 * 上下文重载序号：日期 / 地区变更后要先静默重载可售套餐与附加项，再核价。
 * 连续快切时，过期加载返回后不得再触发核价（否则会用裁剪前的旧 packageId / selectedAddons 算价）。
 */
let contextLoadSeq = 0

async function onDatePickerConfirm(payload: { date: string; region: RegionContext }) {
    if (submitting.value || orderId.value) return
    const nextRegion = payload.region
    const nextDate = payload.date
    const prevDate = date.value

    const changed =
        nextDate !== date.value ||
        nextRegion.district_code !== region.value.district_code ||
        nextRegion.city_code !== region.value.city_code

    date.value = nextDate
    region.value = { ...nextRegion }
    city.value = nextRegion.city_name || city.value
    saveBookingContext({ date: nextDate, region: nextRegion })

    if (!changed) return

    invalidateQuote()
    resetAllRoles()

    if (prevDate !== nextDate) {
        releaseActiveLock()
    }

    await reloadContext()
}

async function reloadContext() {
    const result = await load({ silent: true })
    if (!result || result !== contextLoadSeq) return
    if (!packageId.value) {
        step.value = 1
        releaseActiveLock()
        toast.info('当前日期或地区暂无可选套餐，请重新选择')
        return
    }
    if (!isConfirm.value || orderId.value || orderPendingConfirm.value) return
    void runPreview()
    void doLock()
}

async function load(options: { silent?: boolean } = {}) {
    if (!staffId.value) {
        error.value = true
        loading.value = false
        return
    }
    const seq = ++contextLoadSeq
    loading.value = true
    error.value = false
    try {
        const detail: any = await getStaffDetail({
            id: staffId.value,
            date: date.value || undefined,
            ...regionParams(region.value)
        })
        if (seq !== contextLoadSeq) return
        if (!detail || Number(detail.id) !== staffId.value) throw new Error('empty')

        staffName.value = detail.name || ''
        staffAvatar.value = detail.avatar || ''
        staffCover.value = detail.cover || detail.banners?.[0]?.image || detail.avatar || ''
        staffRating.value = Number(detail.rating || 0)
        staffOrderCount.value = Number(detail.order_count || 0)
        staffRole.value = String(detail.category_name || detail.role_name || '主持人')
        city.value = region.value.city_name || detail.city || detail.city_name || ''
        packages.value = Array.isArray(detail.packages) ? sortStaffPackages(detail.packages) : []
        addons.value = Array.isArray(detail.addons) ? detail.addons : []
        roleConfigs.value = Array.isArray(detail.related_role_configs)
            ? detail.related_role_configs
            : []

        // 入口带来的 package_id 若仍在本地区可售列表里就保留，不被默认首项覆盖
        if (packages.value.length) {
            const preferred = packages.value.find((p) => pkgId(p) === Number(packageId.value))
            packageId.value = preferred ? pkgId(preferred) : pkgId(packages.value[0])
        } else {
            packageId.value = 0
        }

        if (options.silent) {
            pruneUnavailableRoles()
        } else {
            selectedAddons.value = []
        }
        // 附加项只认当前套餐绑定的范围，换地区/换套餐后一律裁剪
        pruneSelectedAddons()
        return seq
    } catch (e) {
        if (seq !== contextLoadSeq) return
        rawError.value = e
        error.value = true
        invalidateQuote()
        report('api_error', { endpoint: 'staff.detail', message: '预约配置加载失败' })
    } finally {
        if (seq === contextLoadSeq) loading.value = false
    }
}

let wasLogin = userStore.isLogin
onShow(() => {
    syncLockClock()
    consumePickedFromDetail()
    const now = userStore.isLogin
    if (!wasLogin && now && isConfirm.value && !loading.value && !error.value) {
        if (quoteState.value !== 'ready') runPreview()
        if (lockState.value === 'idle' || lockState.value === 'error') doLock()
    }
    wasLogin = now
})

onUnload(() => {
    contextLoadSeq++
    releaseActiveLock()
})

onLoad((options: any) => {
    enableShareMenu()
    if (!appStore.configLoaded) appStore.getConfig().catch(() => undefined)
    // 提前预热订单进度订阅模板缓存，确保用户点击提交预约时 requestSubscribe 留在手势同步栈内
    preloadSubscribeTemplates(['order_update']).catch(() => undefined)
    staffId.value = Number(options?.staff_id || options?.staffId || 0)
    packageId.value = Number(options?.package_id || options?.packageId || 0)
    waitlistId.value = Number(options?.waitlist_id || options?.waitlistId || 0)
    // 分享 / 扫码进入：只锁到这位服务人员，防止顺着返回与站内链接溜进别人的主页
    if (
        staffId.value > 0 &&
        (String(options?.share || '') === '1' ||
            String(options?.from || '').toLowerCase() === 'share')
    ) {
        activateShareLock(staffId.value)
    }
    if (!staffId.value) {
        error.value = true
        loading.value = false
        return
    }
    if (isShareLocked.value && staffId.value > 0 && staffId.value !== lockedStaffId.value) {
        uni.redirectTo({ url: getLockedStaffDetailUrl() })
        return
    }
    const initial = contextLoadSeq
    resolveBookingContext(options || {}).then((ctx) => {
        if (initial !== contextLoadSeq) return
        date.value = ctx.date
        region.value = ctx.region
        loadScheduleRule()
        load().then((seq) => {
            if (!seq || seq !== contextLoadSeq) return
            if (!date.value || !regionReady.value) nextTick(() => openDatePicker())
        })
    })
})

onShareAppMessage(() => {
    const name = String(staffName.value || '').trim()
    const pkg = String(currentPackageName.value || '').trim()
    return buildShare({
        title: [name, pkg].filter(Boolean).join(' · '),
        suffix: ' · 在线预约',
        path: '/packages/pkg-catalog/pages/booking/booking',
        query: {
            staff_id: staffId.value || undefined,
            package_id: packageId.value || undefined,
            share: staffId.value > 0 ? '1' : undefined
        }
    })
})
</script>

<style lang="scss" scoped>
/* ========== 骨架 ========== */
.sk {
    &__hero {
        height: 720rpx;
        padding: var(--sp-4);
        background: var(--c-hero-bg);
        display: flex;
        flex-direction: column;
        justify-content: flex-end;
    }

    &__body {
        padding: var(--sp-4);
    }
}

/* ========== Bk Hero ========== */
.bhero {
    position: relative;
    height: 860rpx;
    overflow: hidden;
    background: var(--c-dark-2);

    &__img {
        width: 100%;
        height: 100%;
    }

    &__blank {
        width: 100%;
        height: 100%;
        background: var(--c-hero-bg);
    }

    &__scrim {
        position: absolute;
        left: 0;
        right: 0;
        top: 0;
        bottom: 0;
        background: linear-gradient(
            180deg,
            rgba(14, 12, 10, 0.56) 0%,
            rgba(14, 12, 10, 0.04) 30%,
            rgba(14, 12, 10, 0.34) 60%,
            rgba(14, 12, 10, 0.94) 100%
        );
    }

    &__date {
        position: absolute;
        left: 42rpx;
        top: 23%;
        z-index: 3;
        display: inline-flex;
        align-items: center;
        gap: 12rpx;
        height: 58rpx;
        padding: 0 21rpx;
        border-radius: var(--r-pill);
        background: rgba(255, 255, 255, 0.16);
        border: 1rpx solid rgba(255, 255, 255, 0.26);
        color: var(--c-on-dark);

        &.is-empty {
            border-color: var(--c-brand-soft);
            background: rgba(198, 161, 91, 0.24);
        }
    }

    &__date-text {
        font-size: var(--fs-20);
        letter-spacing: 1rpx;
    }

    &__info {
        position: absolute;
        left: 42rpx;
        right: 42rpx;
        bottom: 42rpx;
        z-index: 2;
        color: var(--c-on-dark);
    }

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 2rpx;
        text-transform: uppercase;
        color: var(--c-brand-soft);
    }

    &__name {
        display: block;
        margin-top: 17rpx;
        font-size: var(--fs-44);
        font-weight: var(--fw-semibold);
        letter-spacing: 2rpx;
        line-height: var(--lh-tight);
    }

    &__price {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
        margin-top: 21rpx;
    }

    &__unit {
        font-size: var(--fs-18);
        color: var(--c-on-dark-2);
    }

    &__included {
        font-size: var(--fs-28);
        font-weight: var(--fw-semibold);
        color: var(--c-brand-soft);
    }
}

.option-tabs {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
    padding: var(--sp-2) var(--sp-4) 0;
}

.option-tab {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-2);
    color: var(--c-ink);
    font-size: var(--fs-xs);
    border: 1rpx solid var(--c-control-border);
    border-radius: var(--r-pill);

    &.is-active {
        background: var(--c-active-bg);
        color: var(--c-active-fg);
        border-color: var(--c-active-border);
    }
}

.steps-wrap {
    margin-top: var(--sp-2);
}

.panel {
    padding: 24rpx 42rpx 0;
}

/* 步骤入场：新一步挂载时淡入 + 12rpx 上浮，只播一次，不改变步骤内部布局 */
.bstep {
    animation: stepIn var(--dur-base) var(--ease-out) both;
}

@keyframes stepIn {
    from {
        opacity: 0;
        transform: translate3d(0, 12rpx, 0);
    }
    to {
        opacity: 1;
        transform: translate3d(0, 0, 0);
    }
}

@media (prefers-reduced-motion: reduce) {
    .bstep {
        animation: none;
    }
}

.stephead {
    margin-bottom: 20rpx;

    &__title {
        display: block;
        font-size: var(--fs-30);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-tight);
    }
}

.needbar {
    display: flex;
    align-items: center;
    gap: 12rpx;
    margin: 20rpx 42rpx 0;
    padding: 18rpx 20rpx;
    border: 1rpx solid var(--c-warning-border);
    border-radius: var(--r-sm);
    background: var(--c-warning-bg);
}

.needbar__icon {
    flex: none;
    color: var(--c-warning);
}

.needbar__text {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-20);
    line-height: var(--lh-body);
    color: var(--c-warning);
}

.needbar__action {
    flex: none;
    font-size: var(--fs-20);
    color: var(--c-brand-text);
    text-decoration: underline;
}

.optlist {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

/*
    选购卡：整宽竖排，一张卡回答「叫什么 / 多长 / 有什么 / 多少钱」。
    选中态只动描边 + 角标，不做位移，避免列表内点击时整行跳动。
*/
.optcard {
    position: relative;
    min-width: 0;
    padding: 24rpx;
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-card-border);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);
    transition:
        border-color var(--dur-fast) var(--ease-out),
        box-shadow var(--dur-base) var(--ease-out);

    &.is-on {
        border-color: var(--c-active-border);
        box-shadow: var(--shadow-card-hover);

        .optcard__tick {
            background: var(--c-active-bg);
            border-color: var(--c-active-border);
            color: var(--c-active-fg);
        }
    }

    &__top {
        display: flex;
        align-items: flex-start;
        gap: var(--sp-2);
    }

    &__namewrap {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        gap: 10rpx;
    }

    &__name {
        min-width: 0;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
        line-height: var(--lh-tight);
    }

    &__rec {
        flex: none;
        display: inline-flex;
        align-items: center;
        gap: 4rpx;
        height: 34rpx;
        padding: 0 10rpx;
        border-radius: var(--r-xs);
        background: var(--c-brand);
        color: var(--c-on-brand);
    }

    &__rec-ic,
    &__rec-text {
        color: var(--c-on-brand);
        font-size: var(--fs-18);
        line-height: var(--lh-none);
    }

    &__tick {
        flex: none;
        width: 36rpx;
        height: 36rpx;
        margin-top: 2rpx;
        border-radius: var(--r-pill);
        background: transparent;
        border: 2rpx solid var(--c-control-border);
        box-sizing: border-box;
        display: flex;
        align-items: center;
        justify-content: center;
        opacity: 1;
        transition:
            background-color var(--dur-fast) var(--ease-out),
            border-color var(--dur-fast) var(--ease-out);
    }

    &__tags {
        display: flex;
        flex-wrap: wrap;
        gap: 8rpx;
        margin-top: 12rpx;
    }

    &__tag {
        display: inline-flex;
        align-items: center;
        height: 36rpx;
        padding: 0 12rpx;
        border-radius: var(--r-xs);
        background: var(--c-surface-2);
        font-size: var(--fs-18);
        line-height: var(--lh-none);
        color: var(--c-ink-2);
    }

    &__tag--addon {
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__desc {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__price {
        display: flex;
        align-items: baseline;
        gap: 10rpx;
        margin-top: 14rpx;
    }

    &__unit {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }
}

.bkline {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    margin-top: 20rpx;
    font-size: var(--fs-20);
    color: var(--c-ink-3);

    &__sum {
        flex: 1;
        min-width: 0;
    }

    &__strong {
        color: var(--c-ink-2);
    }
}

.abp {
    display: flex;
    flex-direction: column;
    gap: 4rpx;
    min-width: 0;

    &__label {
        font-size: var(--fs-xs);
        letter-spacing: 1rpx;
        color: var(--c-ink-3);
    }

    &__row {
        display: flex;
        align-items: baseline;
        gap: 12rpx;
        min-width: 0;
    }

    &__na {
        font-size: var(--fs-md);
        color: var(--c-ink-3);
    }

    &__hint {
        overflow: hidden;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        white-space: nowrap;
        text-overflow: ellipsis;
    }
}

.abtns {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}
</style>
