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

        <view v-else class="oc">
            <!-- 双模式：正常订单（三步）/ 商单（单页直填） -->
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

            <template v-if="entryMode === 'normal'">
                <!-- 三步进度：已完成步可点回修改 -->
                <view class="steps">
                    <view
                        v-for="item in STEP_LIST"
                        :key="item.value"
                        hover-class="is-pressed"
                        class="step"
                        :class="{ 'is-on': step === item.value, 'is-done': step > item.value }"
                        aria-role="button"
                        :aria-label="`第 ${item.value} 步 ${item.label}`"
                        @tap="goStep(item.value)"
                    >
                        <text class="step__no t-num">{{ step > item.value ? '✓' : item.value }}</text>
                        <text class="step__label">{{ item.label }}</text>
                    </view>
                </view>

                <!-- 步骤 1：客户与服务 -->
                <template v-if="step === 1">
                    <section-header title="客户账号" />
                    <base-card compact>
                        <view class="search">
                            <input
                                v-model="mobileQuery"
                                class="search__input"
                                type="number"
                                maxlength="11"
                                placeholder="输入 11 位手机号查询"
                                placeholder-class="field__ph"
                                @input="onMobileInput"
                            />
                            <view class="search__btn">
                                <base-button
                                    :text="searching ? '查询中…' : '查询账号'"
                                    variant="ghost"
                                    size="sm"
                                    :block="false"
                                    :disabled="searching"
                                    @click="lookup"
                                />
                            </view>
                        </view>

                        <view
                            v-for="customer in customers"
                            :key="customer.selection_token"
                            hover-class="is-pressed"
                            class="choice"
                            :class="{ 'is-on': selection?.selection_token === customer.selection_token }"
                            aria-role="radio"
                            :aria-checked="selection?.selection_token === customer.selection_token"
                            @tap="selectCustomer(customer)"
                        >
                            <view class="choice__body">
                                <text class="choice__title">{{ customer.nickname || '注册客户' }}</text>
                                <text class="choice__meta t-num">{{ customer.mobile }}</text>
                            </view>
                            <tn-icon
                                v-if="selection?.selection_token === customer.selection_token"
                                name="check"
                                :size="24"
                                class="choice__check"
                            />
                        </view>

                        <view
                            hover-class="is-pressed"
                            class="choice"
                            :class="{ 'is-on': !selection }"
                            aria-role="radio"
                            :aria-checked="!selection"
                            @tap="selectTemp"
                        >
                            <view class="choice__body">
                                <text class="choice__title">临时联系人</text>
                                <text class="choice__meta">仅支持线下收款</text>
                            </view>
                            <tn-icon v-if="!selection" name="check" :size="24" class="choice__check" />
                        </view>

                        <text v-if="searched && !customers.length" class="hint-text"
                            >未查询到该手机号的注册账号，可使用临时联系人继续录单</text
                        >
                    </base-card>

                    <section-header title="履约信息" />
                    <base-card compact>
                        <view class="field">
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
                            <input
                                v-model="form.contact_mobile"
                                class="field__input"
                                type="number"
                                maxlength="11"
                                placeholder="11 位手机号"
                                placeholder-class="field__ph"
                            />
                        </view>
                        <view class="field">
                            <text class="field__label">服务日期 *</text>
                            <picker
                                mode="date"
                                :value="form.service_date || today"
                                :start="today"
                                @change="onPickDate"
                            >
                                <view hover-class="is-pressed" class="field__picker">
                                    <text
                                        class="field__picker-text t-num"
                                        :class="{ 'is-empty': !form.service_date }"
                                        >{{ form.service_date || '请选择服务日期' }}</text
                                    >
                                    <tn-icon name="right" :size="24" class="field__picker-icon" />
                                </view>
                            </picker>
                        </view>
                        <view class="field">
                            <text class="field__label">服务地区 *</text>
                            <view hover-class="is-pressed" class="field__picker" @tap="openRegion">
                                <text
                                    class="field__picker-text"
                                    :class="{ 'is-empty': !regionText }"
                                    >{{ regionText || '请选择省 / 市 / 区县' }}</text
                                >
                                <tn-icon name="right" :size="24" class="field__picker-icon" />
                            </view>
                        </view>
                        <view class="field">
                            <text class="field__label">详细地址 *</text>
                            <input
                                v-model="form.service_address"
                                class="field__input"
                                maxlength="255"
                                placeholder="酒店 / 场地名称与门牌"
                                placeholder-class="field__ph"
                            />
                        </view>
                    </base-card>
                </template>

                <!-- 步骤 2：套餐与费用 -->
                <template v-else-if="step === 2">
                    <section-header title="服务套餐" :subtitle="`主服务人员：${staffName || '本人'}`" />
                    <base-card compact>
                        <view v-if="loadingOptions" class="loading-row">
                            <base-skeleton :rows="2" variant="card" />
                        </view>
                        <view v-else-if="!packages.length" class="empty-block">
                            <text class="empty-block__text"
                                >当前地区暂无可用套餐，请返回修改地区或在我的套餐中配置地区价</text
                            >
                        </view>
                        <view v-else>
                            <view
                                v-for="pkg in packages"
                                :key="pkg.id"
                                hover-class="is-pressed"
                                class="choice"
                                :class="{ 'is-on': form.main_package_id === pkg.id }"
                                aria-role="radio"
                                :aria-checked="form.main_package_id === pkg.id"
                                @tap="selectPackage(pkg.id)"
                            >
                                <view class="choice__body">
                                    <text class="choice__title">{{ pkg.name }}</text>
                                    <text class="choice__meta t-num">¥{{ money(pkg.price) }}</text>
                                </view>
                                <tn-icon
                                    v-if="form.main_package_id === pkg.id"
                                    name="check"
                                    :size="24"
                                    class="choice__check"
                                />
                            </view>
                        </view>
                    </base-card>

                    <template v-if="addons.length">
                        <section-header title="附加服务" />
                        <base-card compact>
                            <view
                                v-for="addon in addons"
                                :key="addon.id"
                                hover-class="is-pressed"
                                class="choice"
                                :class="{ 'is-on': addonIds.includes(addon.id) }"
                                aria-role="checkbox"
                                :aria-checked="addonIds.includes(addon.id)"
                                @tap="toggleAddon(addon.id)"
                            >
                                <view
                                    class="choice__box"
                                    :class="{ 'is-on': addonIds.includes(addon.id) }"
                                >
                                    <tn-icon
                                        v-if="addonIds.includes(addon.id)"
                                        name="check"
                                        :size="18"
                                        class="choice__box-icon"
                                    />
                                </view>
                                <view class="choice__body">
                                    <text class="choice__title">{{ addon.name }}</text>
                                </view>
                                <text class="choice__meta t-num">¥{{ money(addon.price) }}</text>
                            </view>
                        </base-card>
                    </template>

                    <section-header title="费用摘要" :subtitle="previewing ? '计算中…' : ''" />
                    <base-card compact>
                        <view class="fee">
                            <view class="fee__row">
                                <text class="fee__label">应付总额</text>
                                <text class="fee__value fee__value--strong t-num"
                                    >¥{{ money(quote?.pay_amount) }}</text
                                >
                            </view>
                            <view v-if="depositAmount > 0" class="fee__row">
                                <text class="fee__label">定金</text>
                                <text class="fee__value t-num">¥{{ money(depositAmount) }}</text>
                            </view>
                            <view v-if="balanceAmount > 0" class="fee__row">
                                <text class="fee__label">尾款</text>
                                <text class="fee__value t-num">¥{{ money(balanceAmount) }}</text>
                            </view>
                        </view>
                    </base-card>
                </template>

                <!-- 步骤 3：付款与确认 -->
                <template v-else>
                    <section-header title="核对信息" />
                    <base-card compact>
                        <view v-for="row in reviewRows" :key="row.key" class="row">
                            <text class="row__label">{{ row.label }}</text>
                            <text class="row__value">{{ row.value || '—' }}</text>
                        </view>
                        <view class="fee">
                            <view class="fee__row">
                                <text class="fee__label">应付总额</text>
                                <text class="fee__value fee__value--strong t-num"
                                    >¥{{ money(quote?.pay_amount) }}</text
                                >
                            </view>
                            <view v-if="depositAmount > 0" class="fee__row">
                                <text class="fee__label">定金</text>
                                <text class="fee__value t-num">¥{{ money(depositAmount) }}</text>
                            </view>
                            <view v-if="balanceAmount > 0" class="fee__row">
                                <text class="fee__label">尾款</text>
                                <text class="fee__value t-num">¥{{ money(balanceAmount) }}</text>
                            </view>
                        </view>
                    </base-card>

                    <section-header title="付款方式" />
                    <base-card compact>
                        <view v-if="selection" class="pills">
                            <view
                                v-for="mode in PAYMENT_MODE_OPTIONS"
                                :key="mode.value"
                                hover-class="is-pressed"
                                class="pill"
                                :class="{ 'is-on': form.payment_entry_mode === mode.value }"
                                @tap="selectPaymentMode(mode.value)"
                            >
                                <text class="pill__text">{{ mode.label }}</text>
                            </view>
                        </view>
                        <view v-else class="rule">
                            <text class="rule__title">线下收款凭证</text>
                            <status-tag label="待传凭证" tone="warning" size="sm" />
                        </view>

                        <template v-if="form.payment_entry_mode === 'offline_voucher'">
                            <view class="switch-row">
                                <text class="switch-row__label">同时上传收款凭证</text>
                                <switch
                                    :checked="withReceipt"
                                    color="var(--c-brand-text)"
                                    :disabled="submitting"
                                    @change="onToggleReceipt"
                                />
                            </view>

                            <template v-if="withReceipt">
                                <view v-if="inlinePhases.length > 1" class="field">
                                    <text class="field__label">收款阶段</text>
                                    <view class="pills">
                                        <view
                                            v-for="phase in inlinePhases"
                                            :key="phase.value"
                                            hover-class="is-pressed"
                                            class="pill"
                                            :class="{ 'is-on': receipt.pay_type === phase.value }"
                                            @tap="receipt.pay_type = phase.value"
                                        >
                                            <text class="pill__text t-num"
                                                >{{ phase.label }} ¥{{ money(phase.amount) }}</text
                                            >
                                        </view>
                                    </view>
                                </view>
                                <view v-else class="row row--plain">
                                    <text class="row__label">全款</text>
                                    <text class="row__value t-num"
                                        >¥{{ money(quote?.pay_amount) }}</text
                                    >
                                </view>
                                <view class="field">
                                    <text class="field__label">收款归属</text>
                                    <view class="pills">
                                        <view
                                            v-for="owner in OWNER_OPTIONS"
                                            :key="owner.value"
                                            hover-class="is-pressed"
                                            class="pill"
                                            :class="{
                                                'is-on': receipt.collection_owner === owner.value
                                            }"
                                            @tap="receipt.collection_owner = owner.value"
                                        >
                                            <text class="pill__text">{{ owner.label }}</text>
                                        </view>
                                    </view>
                                </view>
                                <view class="field">
                                    <text class="field__label">收款凭证</text>
                                    <view v-if="receiptUrl" class="voucher">
                                        <image
                                            class="voucher__img"
                                            :src="receiptUrl"
                                            mode="aspectFill"
                                            @tap="previewReceipt"
                                        />
                                        <view
                                            hover-class="is-pressed"
                                            class="voucher__reset"
                                            @tap="uploadReceipt"
                                        >
                                            <text class="voucher__reset-text">{{
                                                uploading ? '上传中…' : '重新上传'
                                            }}</text>
                                        </view>
                                    </view>
                                    <view
                                        v-else
                                        hover-class="is-pressed"
                                        class="upload"
                                        :class="{ 'is-busy': uploading }"
                                        @tap="uploadReceipt"
                                    >
                                        <tn-icon name="image" :size="30" class="upload__icon" />
                                        <text class="upload__text">{{
                                            uploading ? '上传中…' : '上传转账截图'
                                        }}</text>
                                    </view>
                                </view>
                            </template>
                        </template>
                    </base-card>

                    <section-header title="订单备注" />
                    <base-card compact>
                        <textarea
                            v-model="form.admin_remark"
                            class="textarea"
                            maxlength="500"
                            placeholder="选填，需同步给门店的补充说明"
                            placeholder-class="field__ph"
                        />
                    </base-card>
                </template>
            </template>

            <!-- 商单：单页直填，固定待收款 -->
            <template v-else>
                <section-header title="基础信息" />
                <base-card compact>
                    <view class="field">
                        <text class="field__label">商单名称 *</text>
                        <input
                            v-model="commercialForm.commercial_title"
                            class="field__input"
                            maxlength="100"
                            placeholder="品牌活动 / 主持商单名称"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">服务日期 *</text>
                        <picker
                            mode="date"
                            :value="commercialForm.service_date || today"
                            :start="today"
                            @change="onPickCommercialDate"
                        >
                            <view hover-class="is-pressed" class="field__picker">
                                <text
                                    class="field__picker-text t-num"
                                    :class="{ 'is-empty': !commercialForm.service_date }"
                                    >{{ commercialForm.service_date || '请选择服务日期' }}</text
                                >
                                <tn-icon name="right" :size="24" class="field__picker-icon" />
                            </view>
                        </picker>
                    </view>
                    <view class="field">
                        <view class="field__head">
                            <text class="field__label">服务地区</text>
                            <text
                                v-if="commercialRegionText"
                                hover-class="is-pressed"
                                class="field__clear"
                                @tap="clearCommercialRegion"
                                >清除</text
                            >
                        </view>
                        <view hover-class="is-pressed" class="field__picker" @tap="openRegion">
                            <text
                                class="field__picker-text"
                                :class="{ 'is-empty': !commercialRegionText }"
                                >{{ commercialRegionText || '选填，省 / 市 / 区县' }}</text
                            >
                            <tn-icon name="right" :size="24" class="field__picker-icon" />
                        </view>
                    </view>
                    <view class="field">
                        <text class="field__label">详细地址</text>
                        <input
                            v-model="commercialForm.service_address"
                            class="field__input"
                            maxlength="255"
                            placeholder="选填，场地与门牌"
                            placeholder-class="field__ph"
                        />
                    </view>
                </base-card>

                <section-header title="合作方与金额" />
                <base-card compact>
                    <view class="field">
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
                            class="field__input"
                            maxlength="20"
                            placeholder="5~20 位数字或横杠"
                            placeholder-class="field__ph"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">商单金额 *</text>
                        <view class="field__money">
                            <text class="field__money-prefix t-num">¥</text>
                            <input
                                v-model="commercialForm.pay_amount"
                                class="field__input field__input--money"
                                type="digit"
                                maxlength="12"
                                placeholder="0.00"
                                placeholder-class="field__ph"
                            />
                        </view>
                    </view>
                    <view class="field">
                        <text class="field__label">备注</text>
                        <textarea
                            v-model="commercialForm.admin_remark"
                            class="textarea"
                            maxlength="500"
                            placeholder="选填"
                            placeholder-class="field__ph"
                        />
                    </view>
                </base-card>

                <section-header title="收款登记" />
                <base-card compact>
                    <view class="rule">
                        <text class="rule__title">收款状态</text>
                        <status-tag label="待收款" tone="warning" size="sm" />
                    </view>

                    <view class="switch-row">
                        <text class="switch-row__label">同时上传收款凭证</text>
                        <switch
                            :checked="commercialWithReceipt"
                            color="var(--c-brand-text)"
                            :disabled="submitting"
                            @change="onToggleCommercialReceipt"
                        />
                    </view>

                    <template v-if="commercialWithReceipt">
                        <view class="field">
                            <text class="field__label">收款归属</text>
                            <view class="pills">
                                <view
                                    v-for="owner in OWNER_OPTIONS"
                                    :key="owner.value"
                                    hover-class="is-pressed"
                                    class="pill"
                                    :class="{
                                        'is-on': commercialReceipt.collection_owner === owner.value
                                    }"
                                    @tap="commercialReceipt.collection_owner = owner.value"
                                >
                                    <text class="pill__text">{{ owner.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field">
                            <text class="field__label">收款凭证</text>
                            <view v-if="commercialReceiptUrl" class="voucher">
                                <image
                                    class="voucher__img"
                                    :src="commercialReceiptUrl"
                                    mode="aspectFill"
                                    @tap="previewCommercialReceipt"
                                />
                                <view
                                    hover-class="is-pressed"
                                    class="voucher__reset"
                                    @tap="uploadCommercialReceipt"
                                >
                                    <text class="voucher__reset-text">{{
                                        commercialUploading ? '上传中…' : '重新上传'
                                    }}</text>
                                </view>
                            </view>
                            <view
                                v-else
                                hover-class="is-pressed"
                                class="upload"
                                :class="{ 'is-busy': commercialUploading }"
                                @tap="uploadCommercialReceipt"
                            >
                                <tn-icon name="image" :size="30" class="upload__icon" />
                                <text class="upload__text">{{
                                    commercialUploading ? '上传中…' : '上传转账截图'
                                }}</text>
                            </view>
                        </view>
                    </template>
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

            <bottom-bar v-if="guardAllowed && entryMode === 'commercial'">
                <view class="bar__sum">
                    <text class="bar__sum-value t-num">¥{{ money(commercialAmountNum) }}</text>
                    <text class="bar__sum-note">待收款</text>
                </view>
                <template #actions>
                    <base-button
                        text="登记商单"
                        variant="ink"
                        size="md"
                        :block="false"
                        :loading="submitting"
                        :disabled="submitting || commercialUploading"
                        @click="submitCommercial"
                    />
                </template>
            </bottom-bar>

            <bottom-bar v-else-if="guardAllowed">
                <text v-if="quote" class="bar__sum-value t-num"
                    >¥{{ money(quote?.pay_amount) }}</text
                >
                <text v-else class="bar__note">{{ STEP_LIST[step - 1].label }}</text>
                <template #actions>
                    <base-button
                        v-if="step > 1"
                        text="上一步"
                        variant="ghost"
                        size="md"
                        :block="false"
                        :disabled="submitting"
                        @click="prevStep"
                    />
                    <base-button
                        :text="submitting ? '提交中…' : step === 3 ? '确认提交' : '下一步'"
                        variant="ink"
                        size="md"
                        :block="false"
                        :loading="submitting"
                        :disabled="submitting || uploading"
                        @click="nextStep"
                    />
                </template>
            </bottom-bar>
        </template>
    </page-shell>
</template>

<script setup lang="ts">
/**
 * 服务人员：录单（正常订单 / 商单）。
 *
 * 正常订单：三步式表单，生成的是一张平台正式订单，提交即预占本人当日档期；
 * 线上用户可选在线支付或线下收款凭证，临时客户固定线下收款凭证审核。
 * 商单：单页直填，固定登记为待收款并预占商单档期。
 */
import { computed, reactive, ref } from 'vue'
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
    type ManualQuote,
    type ReceiptDraft,
    type ReceiptPhase
} from '@/api/staff-manual-order'
import { uploadImage } from '@/api/app'
import StaffGuard from '../../components/staff-guard/staff-guard.vue'
import { useStaffGuard } from '@/composables/useStaffGuard'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { remindBeforeOaAction } from '@/utils/oa-reminder'
import { hasRegionContext, type RegionContext } from '@/utils/region'

type Step = 1 | 2 | 3
type EntryMode = 'normal' | 'commercial'

const STEP_LIST: Array<{ value: Step; label: string }> = [
    { value: 1, label: '客户与服务' },
    { value: 2, label: '套餐与费用' },
    { value: 3, label: '付款与确认' }
]

const MODE_LIST: Array<{ value: EntryMode; label: string }> = [
    { value: 'normal', label: '正常订单' },
    { value: 'commercial', label: '商单' }
]

const OWNER_OPTIONS: Array<{ value: 1 | 2; label: string }> = [
    { value: 2, label: '人员代收' },
    { value: 1, label: '平台收款' }
]

/** 线上客户可选付款方式；临时客户固定线下收款凭证 */
const PAYMENT_MODE_OPTIONS: Array<{
    value: 'online_pending' | 'offline_voucher'
    label: string
}> = [
    { value: 'online_pending', label: '客户在线支付' },
    { value: 'offline_voucher', label: '线下收款凭证' }
]

const { guardPhase, guardReason, guardError, guardAllowed, verify, onGuardRetry, onGuardAction } =
    useStaffGuard(() => {
        void verify(true)
    })

const entryMode = ref<EntryMode>('normal')
const step = ref<Step>(1)
const submitting = ref(false)
const loadingOptions = ref(false)
const previewing = ref(false)
const uploading = ref(false)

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
    main_package_id: 0,
    payment_entry_mode: 'offline_voucher' as 'offline_voucher' | 'online_pending'
})

const addonIds = ref<number[]>([])
const mobileQuery = ref('')
const customers = ref<ManualOrderCustomer[]>([])
const searching = ref(false)
const searched = ref(false)
const selection = ref<ManualOrderCustomer | null>(null)

const regionVisible = ref(false)
const pickedRegion = ref<RegionContext | null>(null)

const packages = ref<ManualOrderPackage[]>([])
const addons = ref<ManualOrderAddon[]>([])
const staffName = ref('')
const quote = ref<ManualQuote | null>(null)

const withReceipt = ref(false)
const receipt = reactive<ReceiptDraft>({ pay_type: 3, voucher: '', collection_owner: 2 })
const receiptUrl = ref('')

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

const commercialWithReceipt = ref(false)
const commercialReceipt = reactive<{ voucher: string; collection_owner: 1 | 2 }>({
    voucher: '',
    collection_owner: 2
})
const commercialReceiptUrl = ref('')
const commercialUploading = ref(false)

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

const commercialAmountNum = computed(() => {
    const n = Number(commercialForm.pay_amount)
    return Number.isFinite(n) ? n : 0
})

const selectedPackageName = computed(
    () => packages.value.find((item) => item.id === form.main_package_id)?.name || ''
)

const selectedAddonNames = computed(() =>
    addons.value
        .filter((item) => addonIds.value.includes(item.id))
        .map((item) => item.name)
        .join('、')
)

const inlinePhases = computed<ReceiptPhase[]>(() => {
    const phases: ReceiptPhase[] = []
    if (depositAmount.value > 0) {
        phases.push({ value: 1, label: '定金', amount: depositAmount.value })
    }
    phases.push({ value: 3, label: '全款', amount: Number(quote.value?.pay_amount || 0) })
    return phases
})

const reviewRows = computed(() => [
    {
        key: 'customerType',
        label: '客户类型',
        value: selection.value
            ? `${selection.value.nickname || '线上用户'}（线上）`
            : '临时客户'
    },
    { key: 'contact', label: '联系人', value: form.contact_name },
    { key: 'mobile', label: '手机', value: form.contact_mobile },
    { key: 'date', label: '服务日期', value: form.service_date },
    { key: 'region', label: '服务地区', value: regionText.value },
    { key: 'address', label: '详细地址', value: form.service_address },
    { key: 'package', label: '套餐', value: selectedPackageName.value },
    { key: 'addons', label: '附加项', value: selectedAddonNames.value }
])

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
        payment_entry_mode: selection.value
            ? form.payment_entry_mode
            : ('offline_voucher' as const),
        bind_mode: selection.value ? ('user' as const) : ('temp' as const),
        selection_token: selection.value?.selection_token || ''
    }
}

function switchMode(mode: EntryMode): void {
    if (submitting.value || entryMode.value === mode) return
    entryMode.value = mode
}

function onMobileInput(event: any): void {
    const value = String(event?.detail?.value || '').replace(/\D/g, '').slice(0, 11)
    mobileQuery.value = value
}

async function lookup(): Promise<void> {
    if (searching.value) return
    const mobile = mobileQuery.value.trim()
    if (!/^1\d{10}$/.test(mobile)) {
        toast.warning('请输入完整的 11 位手机号')
        return
    }
    searching.value = true
    try {
        const res = await staffOrderCustomerLookup({ mobile })
        customers.value = Array.isArray(res) ? res : []
        searched.value = true
    } catch (e: any) {
        customers.value = []
        searched.value = true
        toast.error(String(e?.message || '查询失败，请稍后重试'))
    } finally {
        searching.value = false
    }
}

function selectCustomer(customer: ManualOrderCustomer): void {
    selection.value = customer
    form.payment_entry_mode = 'online_pending'
    withReceipt.value = false
    receipt.voucher = ''
    receiptUrl.value = ''
    quote.value = null
    if (!form.contact_mobile) form.contact_mobile = mobileQuery.value.trim()
}

function selectTemp(): void {
    selection.value = null
    form.payment_entry_mode = 'offline_voucher'
    quote.value = null
}

/** 线上客户切换付款方式：同步刷新报价指纹，转在线支付时收起收款凭证 */
async function selectPaymentMode(mode: 'online_pending' | 'offline_voucher'): Promise<void> {
    if (submitting.value || previewing.value) return
    if (form.payment_entry_mode === mode) return
    form.payment_entry_mode = mode
    if (mode === 'online_pending') {
        withReceipt.value = false
        receipt.voucher = ''
        receiptUrl.value = ''
    }
    await refreshQuote()
}

function resetQuote(): void {
    form.main_package_id = 0
    addonIds.value = []
    addons.value = []
    packages.value = []
    quote.value = null
    withReceipt.value = false
    receipt.voucher = ''
    receiptUrl.value = ''
}

function onPickDate(event: any): void {
    const picked = String(event?.detail?.value || '').trim().slice(0, 10)
    if (!picked || picked === form.service_date) return
    form.service_date = picked
    resetQuote()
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
    if (entryMode.value === 'normal') resetQuote()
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

/** 第 1 步校验：联系人、电话、未来日期、地区到区县、详细地址 */
function validateStep1(): boolean {
    if (!form.contact_name.trim()) {
        toast.warning('请填写联系人姓名')
        return false
    }
    if (!/^1\d{10}$/.test(form.contact_mobile.trim())) {
        toast.warning('请填写有效的 11 位联系电话')
        return false
    }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(form.service_date) || form.service_date < today.value) {
        toast.warning('请选择今天或未来的服务日期')
        return false
    }
    if (!hasRegionContext(form)) {
        toast.warning('请选择服务地区')
        return false
    }
    if (!form.service_address.trim()) {
        toast.warning('请填写详细地址')
        return false
    }
    return true
}

/** 商单校验：名称、未来日期、联系人、电话、正数金额（两位小数）、凭证 */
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
    if (commercialWithReceipt.value && !commercialReceipt.voucher) {
        toast.warning('请上传收款凭证')
        return false
    }
    return true
}

async function loadOptions(): Promise<void> {
    loadingOptions.value = true
    try {
        const res = await staffManualOrderOptions(payload())
        packages.value = Array.isArray(res?.packages) ? res.packages : []
        staffName.value = String(res?.staff_name || '')
        addons.value = Array.isArray(res?.addons) ? res.addons : []
    } catch (e: any) {
        packages.value = []
        toast.error(String(e?.message || '套餐加载失败，请稍后重试'))
    } finally {
        loadingOptions.value = false
    }
}

async function refreshQuote(): Promise<void> {
    previewing.value = true
    try {
        quote.value = await staffManualOrderPreview(payload())
    } catch (e: any) {
        quote.value = null
        toast.error(String(e?.message || '费用计算失败，请稍后重试'))
    } finally {
        previewing.value = false
    }
}

async function selectPackage(id: number): Promise<void> {
    if (submitting.value || previewing.value) return
    if (form.main_package_id === id) return
    form.main_package_id = id
    addonIds.value = []
    quote.value = null
    await loadOptions()
    await refreshQuote()
}

async function toggleAddon(id: number): Promise<void> {
    if (submitting.value || previewing.value) return
    addonIds.value = addonIds.value.includes(id)
        ? addonIds.value.filter((value) => value !== id)
        : [...addonIds.value, id]
    await refreshQuote()
}

function onToggleReceipt(event: any): void {
    withReceipt.value = !!event?.detail?.value
    if (withReceipt.value) {
        receipt.pay_type = depositAmount.value > 0 ? 1 : 3
    }
}

async function uploadReceipt(): Promise<void> {
    if (uploading.value || submitting.value) return
    const paths = await chooseImages({ count: 1 })
    const path = paths[0]
    if (!path) return
    uploading.value = true
    try {
        const res = await uploadImage(path)
        receipt.voucher = String(res?.uri || res?.url || '')
        receiptUrl.value = String(res?.url || res?.uri || path)
    } catch (e: any) {
        toast.error(String(e?.message || '凭证上传失败，请重试'))
    } finally {
        uploading.value = false
    }
}

function previewReceipt(): void {
    if (!receiptUrl.value) return
    uni.previewImage({ urls: [receiptUrl.value], current: receiptUrl.value })
}

function onToggleCommercialReceipt(event: any): void {
    commercialWithReceipt.value = !!event?.detail?.value
}

async function uploadCommercialReceipt(): Promise<void> {
    if (commercialUploading.value || submitting.value) return
    const paths = await chooseImages({ count: 1 })
    const path = paths[0]
    if (!path) return
    commercialUploading.value = true
    try {
        const res = await uploadImage(path)
        commercialReceipt.voucher = String(res?.uri || res?.url || '')
        commercialReceiptUrl.value = String(res?.url || res?.uri || path)
    } catch (e: any) {
        toast.error(String(e?.message || '凭证上传失败，请重试'))
    } finally {
        commercialUploading.value = false
    }
}

function previewCommercialReceipt(): void {
    if (!commercialReceiptUrl.value) return
    uni.previewImage({ urls: [commercialReceiptUrl.value], current: commercialReceiptUrl.value })
}

function goStep(target: Step): void {
    if (submitting.value) return
    if (target < step.value) step.value = target
}

function prevStep(): void {
    if (submitting.value || step.value === 1) return
    step.value = (step.value - 1) as Step
}

async function nextStep(): Promise<void> {
    if (submitting.value) return
    if (step.value === 1) {
        if (!validateStep1()) return
        await loadOptions()
        step.value = 2
        if (form.main_package_id > 0 && !quote.value) {
            await refreshQuote()
        }
        return
    }
    if (step.value === 2) {
        if (!form.main_package_id) {
            toast.warning('请选择本人服务套餐')
            return
        }
        await refreshQuote()
        if (!quote.value) return
        receipt.pay_type = depositAmount.value > 0 ? 1 : 3
        step.value = 3
        return
    }
    await submitOrder()
}

let submitKey = newStaffSubmitKey('smo')
let commercialSubmitKey = newStaffSubmitKey('smc')

async function submitOrder(): Promise<void> {
    if (submitting.value) return
    if (form.payment_entry_mode === 'offline_voucher' && withReceipt.value && !receipt.voucher) {
        toast.warning('请上传收款凭证')
        return
    }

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
            quote_hash: latest.quote_hash,
            receipt:
                form.payment_entry_mode === 'offline_voucher' && withReceipt.value
                    ? { ...receipt, pay_type: receipt.pay_type || 3 }
                    : undefined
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
        toast.error(String(e?.message || '提交失败，请稍后重试'))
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
            submit_key: commercialSubmitKey,
            receipt: commercialWithReceipt.value
                ? {
                      voucher: commercialReceipt.voucher,
                      collection_owner: commercialReceipt.collection_owner
                  }
                : undefined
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
</script>

<style lang="scss" scoped>
.oc {
    padding-bottom: var(--sp-4);
}

.mode {
    display: flex;
    align-items: center;
    gap: 4rpx;
    margin: var(--sp-2) var(--sp-4) 0;
    padding: 4rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);

    &__item {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 64rpx;
        border-radius: var(--r-pill);
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__item.is-on {
        background: var(--c-surface);

        .mode__text {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }
}

.steps {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-4) var(--sp-3);
}

.step {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-1) var(--sp-2);
    border-radius: var(--r-sm);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);

    &__no {
        flex-shrink: 0;
        width: 36rpx;
        height: 36rpx;
        line-height: 36rpx;
        text-align: center;
        border-radius: var(--r-pill);
        background: var(--c-surface-2);
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__label {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
        overflow: hidden;
        white-space: nowrap;
        text-overflow: ellipsis;
    }

    &.is-on {
        border-color: var(--c-brand);
        background: var(--c-brand-bg);

        .step__no {
            background: var(--c-brand);
            color: var(--c-on-brand);
        }

        .step__label {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }

    &.is-done .step__no {
        background: var(--c-surface-2);
        color: var(--c-brand-text);
    }
}

.search {
    display: flex;
    align-items: center;
    gap: var(--sp-2);

    &__input {
        flex: 1;
        min-width: 0;
        height: 88rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-sm);
        border: 1rpx solid var(--c-control-border);
        background: var(--c-surface);
        font-size: var(--fs-md);
        color: var(--c-ink);
        box-sizing: border-box;
    }

    &__btn {
        flex-shrink: 0;
    }
}

.choice {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    margin-top: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);

    &__body {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__title {
        font-size: var(--fs-md);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }

    &__meta {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__check {
        flex-shrink: 0;
        color: var(--c-brand-text);
    }

    &__box {
        flex-shrink: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 36rpx;
        height: 36rpx;
        border-radius: var(--r-xs);
        border: 1rpx solid var(--c-control-border);

        &.is-on {
            border-color: var(--c-brand);
            background: var(--c-brand);
        }
    }

    &__box-icon {
        color: var(--c-on-brand);
    }

    &.is-on {
        border-color: var(--c-brand);
        background: var(--c-brand-bg);

        .choice__title {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }
}

.field {
    margin-top: var(--sp-3);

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

    &__money {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
    }

    &__money-prefix {
        flex-shrink: 0;
        font-size: var(--fs-md);
        color: var(--c-ink-2);
    }

    &__input--money {
        flex: 1;
        min-width: 0;
        width: auto;
    }

    &__picker {
        display: flex;
        align-items: center;
        justify-content: space-between;
        min-height: 88rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-sm);
        border: 1rpx solid var(--c-control-border);
        background: var(--c-surface);
        box-sizing: border-box;
        transition: transform var(--dur-press) var(--ease-out);

        &.is-pressed {
            transform: scale(0.99);
        }
    }

    &__picker-text {
        font-size: var(--fs-md);
        color: var(--c-ink);

        &.is-empty {
            color: var(--c-ink-3);
        }
    }

    &__picker-icon {
        color: var(--c-ink-3);
    }
}

.hint-text {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    line-height: var(--lh-body);
    color: var(--c-ink-3);
}

.loading-row {
    padding: var(--sp-2) 0;
}

.empty-block {
    padding: var(--sp-4) 0;

    &__text {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.fee {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    margin-top: var(--sp-2);

    &__row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__label {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }

    &__value {
        font-size: var(--fs-md);
        color: var(--c-ink);

        &--strong {
            font-size: var(--fs-lg);
            font-weight: var(--fw-semibold);
            color: var(--c-brand-text);
        }
    }
}

.row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: var(--sp-1) 0;

    &--plain {
        margin-top: var(--sp-3);
    }

    &__label {
        flex-shrink: 0;
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }

    &__value {
        flex: 1;
        min-width: 0;
        text-align: right;
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink);
        overflow-wrap: anywhere;
    }
}

.rule {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-md);
        color: var(--c-ink);
    }
}

.switch-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    margin-top: var(--sp-3);
    padding-top: var(--sp-3);
    border-top: 1rpx solid var(--c-line);

    &__label {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }
}

.pills {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.pill {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 64rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface-2);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }

    &.is-on {
        border-color: var(--c-brand);
        background: var(--c-brand-bg);

        .pill__text {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }
}

.upload {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
    height: var(--size-voucher-preview);
    border: 1rpx dashed var(--c-line);
    border-radius: var(--r-md);
    background: var(--c-surface-2);

    &__icon {
        color: var(--c-ink-3);
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &.is-busy {
        opacity: 0.6;
    }
}

.voucher {
    position: relative;
    width: 100%;
    height: 320rpx;
    border-radius: var(--r-md);
    overflow: hidden;
    background: var(--c-surface-2);

    &__img {
        width: 100%;
        height: 100%;
    }

    &__reset {
        position: absolute;
        right: var(--sp-2);
        bottom: var(--sp-2);
        padding: var(--sp-1) var(--sp-3);
        border-radius: var(--r-pill);
        background: var(--c-surface-float);
    }

    &__reset-text {
        font-size: var(--fs-xs);
        color: var(--c-ink);
    }
}

.textarea {
    width: 100%;
    height: var(--size-compact-preview);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    border: 1rpx solid var(--c-control-border);
    background: var(--c-surface);
    font-size: var(--fs-md);
    color: var(--c-ink);
    box-sizing: border-box;
}

.bar__note {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.bar__sum {
    display: flex;
    align-items: baseline;
    gap: var(--sp-1);
}

.bar__sum-value {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
}

.bar__sum-note {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

@media (prefers-reduced-motion: reduce) {
    .field__picker {
        transition: none;

        &.is-pressed {
            transform: none;
        }
    }
}
</style>
