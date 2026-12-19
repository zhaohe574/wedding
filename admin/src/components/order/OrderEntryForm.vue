<template>
    <div
        ref="formShellRef"
        class="order-entry"
        :class="[`order-entry--${layout}`, `order-entry--mode-${entryType}`]"
    >
        <div v-if="canSwitchMode" class="order-entry__mode">
            <el-segmented
                :model-value="entryType"
                :options="modeOptions"
                @change="handleSwitchEntryType"
            />
        </div>

        <div class="order-entry__layout">
            <div class="order-entry__main">
                <!-- 婚庆订单表单 -->
                <el-form
                    v-if="entryType === 'normal'"
                    ref="normalFormRef"
                    :model="normalForm"
                    :rules="normalRules"
                    label-position="top"
                    class="order-entry-form order-entry-form--normal"
                    @submit.prevent
                >
                    <!-- 区块 1 · 档期与地区 -->
                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">1</span>
                            <h3 class="entry-card__title">档期与地区</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item label="服务日期" prop="service_date" class="entry-grid__full">
                                <el-date-picker
                                    v-model="normalForm.service_date"
                                    type="date"
                                    value-format="YYYY-MM-DD"
                                    placeholder="选择服务日期"
                                    :disabled="waitlistLocked"
                                    :disabled-date="disabledPastDate"
                                    class="w-full"
                                />
                            </el-form-item>
                            <el-form-item label="服务城市" prop="city_code">
                                <el-select
                                    v-model="normalForm.city_code"
                                    filterable
                                    placeholder="请选择服务城市"
                                    class="w-full"
                                    @change="handleNormalCityChange"
                                >
                                    <el-option
                                        v-for="item in cityOptions"
                                        :key="item.value"
                                        :label="item.label"
                                        :value="item.value"
                                    />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="服务区县" prop="district_code">
                                <el-select
                                    v-model="normalForm.district_code"
                                    filterable
                                    placeholder="请选择服务区县"
                                    class="w-full"
                                    :disabled="!normalForm.city_code"
                                    @change="handleNormalDistrictChange"
                                >
                                    <el-option
                                        v-for="item in normalDistrictOptions"
                                        :key="item.value"
                                        :label="item.label"
                                        :value="item.value"
                                    />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="详细地址" class="entry-grid__full">
                                <el-input
                                    v-model="normalForm.service_address"
                                    maxlength="255"
                                    placeholder="选填，酒店或场地名称（暂未确定可留空）"
                                />
                            </el-form-item>
                        </div>
                    </section>

                    <!-- 区块 2 · 服务方案与协作 -->
                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">2</span>
                            <h3 class="entry-card__title">服务方案与协作</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item label="主服务人员" prop="main_staff_id" class="entry-grid__full">
                                <div v-if="isMainStaffLocked" class="locked-field">
                                    <span class="locked-field__name">{{ mainStaffDisplayName }}</span>
                                    <span class="locked-field__tag">已锁定</span>
                                </div>
                                <el-select
                                    v-else
                                    v-model="normalForm.main_staff_id"
                                    filterable
                                    placeholder="请选择主服务人员"
                                    class="w-full"
                                >
                                    <el-option
                                        v-for="staff in staffOptions"
                                        :key="staff.id"
                                        :label="staff.name"
                                        :value="staff.id"
                                    />
                                </el-select>
                            </el-form-item>

                            <el-form-item label="主套餐" prop="main_package_id" class="entry-grid__full">
                                <div v-if="!normalRegionReady" class="entry-hint">
                                    选好服务日期、地区与主服务人员后解锁主套餐
                                </div>
                                <div v-else class="pkg-wrap">
                                    <div v-if="packagesLoading" class="entry-hint">正在加载套餐…</div>
                                    <div v-else-if="!mainPackages.length" class="entry-hint">
                                        该日期与地区暂无可预约套餐
                                    </div>
                                    <div v-else class="pkg-list">
                                        <button
                                            v-for="pkg in mainPackages"
                                            :key="pkg.id"
                                            type="button"
                                            class="pkg-card"
                                            :class="{ 'is-active': normalForm.main_package_id === pkg.id }"
                                            @click="handleSelectPackage(pkg.id)"
                                        >
                                            <span class="pkg-card__body">
                                                <strong class="pkg-card__name">{{ pkg.name }}</strong>
                                                <small v-if="pkg.description" class="pkg-card__desc">
                                                    {{ pkg.description }}
                                                </small>
                                            </span>
                                            <span class="pkg-card__price">¥{{ formatAmount(pkg.price) }}</span>
                                            <span class="pkg-card__tick">
                                                <icon
                                                    v-if="normalForm.main_package_id === pkg.id"
                                                    name="el-icon-Check"
                                                    :size="12"
                                                />
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            </el-form-item>

                            <el-form-item label="附加服务" class="entry-grid__full">
                                <div v-if="!normalForm.main_package_id" class="entry-hint">
                                    选择主套餐后可勾选附加服务
                                </div>
                                <div v-else-if="!addonOptions.length" class="entry-hint">
                                    当前套餐暂无附加服务
                                </div>
                                <div v-else class="addon-list">
                                    <button
                                        v-for="addon in addonOptions"
                                        :key="addon.id"
                                        type="button"
                                        class="addon-card"
                                        :class="{ 'is-active': normalForm.addon_ids.includes(addon.id) }"
                                        @click="toggleAddon(addon.id)"
                                    >
                                        <span class="addon-card__box">
                                            <icon
                                                v-if="normalForm.addon_ids.includes(addon.id)"
                                                name="el-icon-Check"
                                                :size="11"
                                            />
                                        </span>
                                        <span class="addon-card__name">{{ addon.name }}</span>
                                        <span class="addon-card__price">+¥{{ formatAmount(addon.price) }}</span>
                                    </button>
                                </div>
                            </el-form-item>

                            <template v-if="!isFixedMainStaff">
                                <el-form-item label="管家协作">
                                    <el-select
                                        :model-value="butlerKey"
                                        clearable
                                        filterable
                                        class="w-full"
                                        :disabled="packageIncludesButler || !normalRegionReady"
                                        :placeholder="butlerPlaceholder"
                                        @change="handleButlerChange"
                                    >
                                        <el-option
                                            v-for="item in butlerOptions"
                                            :key="item.key"
                                            :label="item.label"
                                            :value="item.key"
                                        />
                                    </el-select>
                                </el-form-item>
                                <el-form-item label="督导协作">
                                    <el-select
                                        :model-value="directorKey"
                                        clearable
                                        filterable
                                        class="w-full"
                                        :disabled="packageIncludesDirector || !normalRegionReady"
                                        :placeholder="directorPlaceholder"
                                        @change="handleDirectorChange"
                                    >
                                        <el-option
                                            v-for="item in directorOptions"
                                            :key="item.key"
                                            :label="item.label"
                                            :value="item.key"
                                        />
                                    </el-select>
                                </el-form-item>
                            </template>
                        </div>
                    </section>

                    <!-- 区块 3 · 客户信息 -->
                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">3</span>
                            <h3 class="entry-card__title">客户信息</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item label="联系人姓名" prop="contact_name">
                                <el-input
                                    v-model="normalForm.contact_name"
                                    autocomplete="name"
                                    maxlength="50"
                                    placeholder="请输入联系人姓名"
                                />
                            </el-form-item>
                            <el-form-item label="联系电话" prop="contact_mobile">
                                <div class="mobile-row">
                                    <el-input
                                        v-model="normalForm.contact_mobile"
                                        type="tel"
                                        inputmode="numeric"
                                        autocomplete="tel"
                                        maxlength="11"
                                        placeholder="输入 11 位手机号"
                                        @input="handleNormalMobileInput"
                                    />
                                    <el-button
                                        native-type="button"
                                        :loading="lookupState === 'loading'"
                                        class="mobile-row__btn"
                                        @click="refreshLookup"
                                    >
                                        重查
                                    </el-button>
                                </div>
                            </el-form-item>

                            <div v-if="lookupState === 'loading'" class="entry-grid__full">
                                <div class="entry-hint">正在识别平台账号…</div>
                            </div>
                            <div
                                v-else-if="lookupState === 'matched' && matchedUser"
                                class="entry-grid__full"
                            >
                                <div
                                    class="recog-card"
                                    :class="{ 'is-linked': bindChoice === 'user' }"
                                >
                                    <div class="recog-card__top">
                                        <span class="recog-card__avatar">
                                            {{ (matchedUser.nickname || '客').slice(0, 1) }}
                                        </span>
                                        <div class="recog-card__info">
                                            <div class="recog-card__name">
                                                {{ matchedUser.nickname }}
                                                <span class="recog-card__badge">已匹配平台账号</span>
                                            </div>
                                            <div class="recog-card__meta">
                                                ID: {{ matchedUser.id }} · {{ maskMobile(matchedUser.mobile) }}
                                            </div>
                                        </div>
                                        <span class="recog-card__state">
                                            {{ bindChoice === 'user' ? '关联账号' : '临时客户' }}
                                        </span>
                                    </div>
                                    <div class="recog-card__actions">
                                        <button
                                            type="button"
                                            class="recog-btn"
                                            :class="{ 'is-active': bindChoice === 'user' }"
                                            @click="selectBind('user')"
                                        >
                                            {{ bindChoice === 'user' ? '✓ 已关联账号' : '关联此账号' }}
                                        </button>
                                        <button
                                            type="button"
                                            class="recog-btn"
                                            :class="{ 'is-active': bindChoice === 'temp' }"
                                            :disabled="waitlistBindLocked"
                                            @click="selectBind('temp')"
                                        >
                                            {{
                                                bindChoice === 'temp'
                                                    ? '✓ 按临时客户建单'
                                                    : '按临时客户建单'
                                            }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div v-else-if="lookupState === 'unmatched'" class="entry-grid__full">
                                <div class="recog-unmatched">
                                    未匹配到平台账号，将按临时客户建单（单后可随时绑定）
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- 区块 4 · 优惠与备注 -->
                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">4</span>
                            <h3 class="entry-card__title">优惠与备注</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item
                                v-if="!isFixedMainStaff"
                                label="优惠金额"
                                class="entry-grid__full"
                            >
                                <el-input-number
                                    v-model="normalForm.discount_amount"
                                    :min="0"
                                    :precision="2"
                                    :step="100"
                                    controls-position="right"
                                    class="w-full"
                                />
                            </el-form-item>
                            <el-form-item label="管理备注" class="entry-grid__full">
                                <el-input
                                    v-model="normalForm.admin_remark"
                                    type="textarea"
                                    :rows="3"
                                    maxlength="500"
                                    show-word-limit
                                    placeholder="选填，如场地对接说明、特殊需求"
                                />
                            </el-form-item>
                        </div>
                    </section>
                </el-form>

                <!-- 商单模式表单 -->
                <el-form
                    v-else
                    ref="commercialFormRef"
                    :model="commercialForm"
                    :rules="commercialRules"
                    label-position="top"
                    class="order-entry-form order-entry-form--commercial"
                    @submit.prevent
                >
                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">1</span>
                            <h3 class="entry-card__title">商单与档期</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item label="商单名称" prop="commercial_title" class="entry-grid__full">
                                <el-input
                                    v-model="commercialForm.commercial_title"
                                    maxlength="100"
                                    placeholder="如：品牌开业庆典主持"
                                />
                            </el-form-item>
                            <el-form-item label="服务人员" prop="staff_id">
                                <div v-if="isFixedMainStaff" class="locked-field">
                                    <span class="locked-field__name">{{ mainStaffDisplayName }}</span>
                                    <span class="locked-field__tag">已锁定</span>
                                </div>
                                <el-select
                                    v-else
                                    v-model="commercialForm.staff_id"
                                    filterable
                                    placeholder="请选择服务人员"
                                    class="w-full"
                                >
                                    <el-option
                                        v-for="staff in staffOptions"
                                        :key="staff.id"
                                        :label="staff.name"
                                        :value="staff.id"
                                    />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="服务日期" prop="service_date">
                                <el-date-picker
                                    v-model="commercialForm.service_date"
                                    type="date"
                                    value-format="YYYY-MM-DD"
                                    placeholder="选择服务日期"
                                    :disabled-date="disabledPastDate"
                                    class="w-full"
                                />
                            </el-form-item>
                            <el-form-item label="服务城市">
                                <el-select
                                    v-model="commercialForm.city_code"
                                    filterable
                                    clearable
                                    placeholder="选填，请选择服务城市"
                                    class="w-full"
                                    @change="handleCommercialCityChange"
                                >
                                    <el-option
                                        v-for="item in cityOptions"
                                        :key="item.value"
                                        :label="item.label"
                                        :value="item.value"
                                    />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="服务区县">
                                <el-select
                                    v-model="commercialForm.district_code"
                                    filterable
                                    clearable
                                    placeholder="选填，请选择服务区县"
                                    class="w-full"
                                    :disabled="!commercialForm.city_code"
                                    @change="handleCommercialDistrictChange"
                                >
                                    <el-option
                                        v-for="item in commercialDistrictOptions"
                                        :key="item.value"
                                        :label="item.label"
                                        :value="item.value"
                                    />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="服务地址" class="entry-grid__full">
                                <el-input
                                    v-model="commercialForm.service_address"
                                    maxlength="255"
                                    placeholder="选填，活动场地或地址（暂未确定可留空）"
                                />
                            </el-form-item>
                        </div>
                    </section>

                    <section class="entry-card">
                        <div class="entry-card__head">
                            <span class="entry-card__step">2</span>
                            <h3 class="entry-card__title">合作方与金额</h3>
                        </div>
                        <div class="entry-grid">
                            <el-form-item label="合作方联系人" prop="contact_name">
                                <el-input
                                    v-model="commercialForm.contact_name"
                                    maxlength="50"
                                    placeholder="请输入合作方联系人"
                                />
                            </el-form-item>
                            <el-form-item label="联系电话" prop="contact_mobile">
                                <el-input
                                    v-model="commercialForm.contact_mobile"
                                    type="tel"
                                    inputmode="numeric"
                                    autocomplete="tel"
                                    maxlength="20"
                                    placeholder="请输入联系电话（5~20 位）"
                                />
                            </el-form-item>
                            <el-form-item label="商单金额" prop="pay_amount" class="entry-grid__full">
                                <el-input-number
                                    v-model="commercialForm.pay_amount"
                                    :min="0"
                                    :precision="2"
                                    :step="100"
                                    controls-position="right"
                                    class="w-full"
                                />
                            </el-form-item>
                            <el-form-item label="管理备注" class="entry-grid__full">
                                <el-input
                                    v-model="commercialForm.admin_remark"
                                    type="textarea"
                                    :rows="3"
                                    maxlength="500"
                                    show-word-limit
                                    placeholder="选填"
                                />
                            </el-form-item>
                        </div>
                    </section>
                </el-form>
            </div>

            <!-- 实时报价与预占摘要卡 -->
            <aside class="order-entry__aside">
                <div class="summary-card">
                    <div class="summary-card__head">
                        <h3>实时报价与预占</h3>
                        <span class="summary-chip">{{ entryType === 'commercial' ? '待付款' : '未支付' }}</span>
                    </div>
                    <div class="summary-badges">
                        <span class="summary-badge">待付款</span>
                        <span class="summary-badge">预占档期</span>
                        <span class="summary-badge summary-badge--soft">不自动超时取消</span>
                    </div>

                    <dl v-if="entryType === 'normal'" class="summary-list">
                        <div class="summary-row">
                            <dt>服务日期</dt>
                            <dd>{{ normalForm.service_date || '—' }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>服务地区</dt>
                            <dd>{{ normalRegionText }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>服务人员</dt>
                            <dd>{{ mainStaffDisplayName }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>主套餐</dt>
                            <dd>{{ selectedMainPackage?.name || '—' }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>附加服务</dt>
                            <dd>{{ selectedAddonNamesText }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>客户</dt>
                            <dd>
                                <span>{{ normalCustomerText }}</span>
                                <span v-if="normalBindTag" class="summary-bind">{{ normalBindTag }}</span>
                            </dd>
                        </div>
                    </dl>

                    <dl v-else class="summary-list">
                        <div class="summary-row">
                            <dt>商单名称</dt>
                            <dd>{{ commercialForm.commercial_title || '—' }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>服务人员</dt>
                            <dd>{{ commercialStaffDisplayName }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>服务日期</dt>
                            <dd>{{ commercialForm.service_date || '—' }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>服务地区</dt>
                            <dd>{{ commercialRegionText }}</dd>
                        </div>
                        <div class="summary-row">
                            <dt>客户</dt>
                            <dd>
                                <span>{{ commercialForm.contact_name || '—' }}</span>
                                <span v-if="commercialForm.contact_name" class="summary-bind">商单客户</span>
                            </dd>
                        </div>
                    </dl>

                    <div class="summary-divider"></div>

                    <div class="summary-quote">
                        <template v-if="entryType === 'normal'">
                            <div class="summary-fee-row">
                                <span>主服务</span>
                                <span>¥{{ formatAmount(quoteSummary.mainAmount) }}</span>
                            </div>
                            <div class="summary-fee-row">
                                <span>协作</span>
                                <span>¥{{ formatAmount(quoteSummary.relatedAmount) }}</span>
                            </div>
                            <div class="summary-fee-row">
                                <span>附加项</span>
                                <span>¥{{ formatAmount(quoteSummary.addonAmount) }}</span>
                            </div>
                            <div v-if="quoteSummary.discountAmount > 0" class="summary-fee-row">
                                <span>优惠</span>
                                <span>-¥{{ formatAmount(quoteSummary.discountAmount) }}</span>
                            </div>
                            <div class="summary-total">
                                <span>应付总额</span>
                                <strong>¥{{ formatAmount(quoteSummary.payAmount) }}</strong>
                            </div>
                            <template v-if="quoteSummary.depositModeEnabled">
                                <div class="summary-fee-row">
                                    <span>定金</span>
                                    <span>¥{{ formatAmount(quoteSummary.depositAmount) }}</span>
                                </div>
                                <div class="summary-fee-row">
                                    <span>尾款</span>
                                    <span>¥{{ formatAmount(quoteSummary.balanceAmount) }}</span>
                                </div>
                            </template>
                        </template>
                        <template v-else>
                            <div class="summary-total">
                                <span>商单金额</span>
                                <strong>¥{{ formatAmount(quoteSummary.payAmount) }}</strong>
                            </div>
                            <template v-if="quoteSummary.depositModeEnabled">
                                <div class="summary-fee-row">
                                    <span>定金</span>
                                    <span>¥{{ formatAmount(quoteSummary.depositAmount) }}</span>
                                </div>
                                <div class="summary-fee-row">
                                    <span>尾款</span>
                                    <span>¥{{ formatAmount(quoteSummary.balanceAmount) }}</span>
                                </div>
                            </template>
                        </template>
                    </div>

                    <div class="summary-notice">
                        <icon name="el-icon-InfoFilled" :size="14" />
                        <span>建单即预占档期 · 待付款 · 未收款 · 不自动超时取消</span>
                    </div>
                    <p class="summary-hint">{{ paymentHintText }}</p>

                    <el-button
                        v-if="showSubmitButton"
                        type="primary"
                        class="summary-submit"
                        :loading="submitting"
                        @click="submit"
                    >
                        {{ submitLabel }}
                    </el-button>
                </div>
            </aside>
        </div>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import type { FormInstance, FormRules } from 'element-plus'

import { getOrderCustomerOptions } from '@/api/consumer'
import { regionDistrictOptions, regionEnabledCityOptions } from '@/api/service'
import feedback from '@/utils/feedback'
import { formatMoney } from '@shared/utils/format'

type EntryType = 'normal' | 'commercial'
type ApiFn = (params?: any) => Promise<any>

interface WaitlistContext {
    id: number
    user_id: number
    customer_name: string
    customer_phone: string
    staff_id: number
    package_id: number
    schedule_date: string
}

interface CreatedOrderSummary {
    order_id: number
    order_sn: string
    order_status: number
    entry_type: EntryType
    service_date: string
    pay_amount: number
    deposit_amount: number
    balance_amount: number
    contact_name: string
    contact_mobile: string
    is_bound_user: boolean
    matched_user_label?: string
    main_title: string
    staff_name: string
    region_text: string
}

interface CityOption {
    value: string
    label: string
    city_code: string
    city_name: string
    province_code: string
    province_name: string
}

interface DistrictOption {
    value: string
    label: string
    district_code: string
    district_name: string
}

interface StaffOption {
    id: number
    name: string
}

interface PackageOption {
    id: number
    name: string
    price: number
    description: string
    include_butler: number
    include_director: number
}

interface AddonOption {
    id: number
    name: string
    price: number
}

interface CandidateOption {
    staff_id: number
    staff_name: string
    package_id: number
    package_name: string
    price: number
}

interface MatchedAccount {
    id: number
    nickname: string
    mobile: string
}

const props = withDefaults(
    defineProps<{
        layout?: 'page' | 'drawer'
        active?: boolean
        waitlist?: WaitlistContext
        addOffline?: ApiFn
        estimateOffline?: ApiFn
        offlineMainPackages?: ApiFn
        offlineRoleCandidates?: ApiFn
        getAddonConfig?: ApiFn
        loadStaffOptions?: ApiFn
        fixedMainStaff?: { id: number; name: string } | null
        addCommercial?: ApiFn
        initialEntryType?: EntryType
        hideSubmitFooter?: boolean
    }>(),
    {
        layout: 'page',
        active: true,
        fixedMainStaff: null,
        initialEntryType: 'normal',
        hideSubmitFooter: false
    }
)

const emit = defineEmits<{
    (e: 'created', summary: CreatedOrderSummary): void
    (e: 'cancel'): void
    (e: 'update:entryType', type: EntryType): void
    (e: 'submitting-change', val: boolean): void
}>()

const modeOptions = [
    { label: '婚庆订单', value: 'normal' },
    { label: '商单', value: 'commercial' }
]

const entryType = ref<EntryType>(props.initialEntryType || 'normal')
const submitting = ref(false)
const formShellRef = ref<HTMLElement | null>(null)
const normalFormRef = ref<FormInstance>()
const commercialFormRef = ref<FormInstance>()

const createDefaultNormal = () => ({
    service_date: '',
    province_code: '',
    province_name: '',
    city_code: '',
    city_name: '',
    district_code: '',
    district_name: '',
    service_address: '',
    main_staff_id: 0,
    main_package_id: 0,
    addon_ids: [] as number[],
    butler_staff_id: 0,
    butler_package_id: 0,
    director_staff_id: 0,
    director_package_id: 0,
    contact_name: '',
    contact_mobile: '',
    discount_amount: 0 as number | undefined,
    admin_remark: ''
})

const createDefaultCommercial = () => ({
    commercial_title: '',
    staff_id: 0,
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
    pay_amount: 0 as number | undefined,
    admin_remark: ''
})

const normalForm = reactive(createDefaultNormal())
const commercialForm = reactive(createDefaultCommercial())

const todayStartMs = (() => {
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    return today.getTime()
})()

const disabledPastDate = (time: Date) => {
    if (props.waitlist) return false
    return time.getTime() < todayStartMs
}

const isFixedMainStaff = computed(() => Number(props.fixedMainStaff?.id || 0) > 0)
const waitlistLocked = computed(() => !!props.waitlist)
const isMainStaffLocked = computed(() => isFixedMainStaff.value || waitlistLocked.value)
const canSwitchMode = computed(() => !!props.addCommercial && !props.waitlist)

const staffOptions = ref<StaffOption[]>([])
let staffLoaded = false

const pickList = (res: any): any[] => {
    if (Array.isArray(res)) return res
    if (Array.isArray(res?.lists)) return res.lists
    if (Array.isArray(res?.list)) return res.list
    if (Array.isArray(res?.data)) return res.data
    if (Array.isArray(res?.data?.lists)) return res.data.lists
    if (Array.isArray(res?.data?.list)) return res.data.list
    return []
}

const roundAmount = (value: unknown) => {
    const num = Number(value || 0)
    return Number.isFinite(num) ? Math.round(num * 100) / 100 : 0
}

const formatAmount = (value: unknown) => formatMoney(roundAmount(value))

const maskMobile = (mobile: string) => {
    const value = String(mobile || '')
    if (/^\d{11}$/.test(value)) {
        return `${value.slice(0, 3)}****${value.slice(7)}`
    }
    return value || '—'
}

/* ---------------- 基础选项加载 ---------------- */

const cityOptions = ref<CityOption[]>([])
let cityOptionsLoaded = false

const loadCityOptions = async () => {
    if (cityOptionsLoaded) return
    cityOptionsLoaded = true
    try {
        const res = await regionEnabledCityOptions()
        cityOptions.value = pickList(res)
            .map((item: any) => {
                const code = String(item.city_code ?? item.code ?? item.value ?? '')
                const name = String(item.city_name ?? item.name ?? item.label ?? '')
                return {
                    value: code,
                    label: name || code,
                    city_code: code,
                    city_name: name,
                    province_code: String(item.province_code ?? item.provinceCode ?? ''),
                    province_name: String(item.province_name ?? item.provinceName ?? '')
                }
            })
            .filter((item) => item.value)
    } catch (error) {
        cityOptions.value = []
    }
}

const loadStaffOptions = async () => {
    if (staffLoaded || !props.loadStaffOptions) return
    staffLoaded = true
    try {
        const fn = props.loadStaffOptions
        const res = await fn({})
        staffOptions.value = pickList(res)
            .map((item: any) => ({
                id: Number(item.id ?? item.staff_id ?? 0),
                name: String(item.name ?? item.staff_name ?? item.nickname ?? '').trim()
            }))
            .filter((item) => item.id > 0)
    } catch (error) {
        staffOptions.value = []
    }
}

const normalizeDistrictOptions = (res: any): DistrictOption[] =>
    pickList(res)
        .map((item: any) => {
            const code = String(item.district_code ?? item.code ?? item.value ?? '')
            const name = String(item.district_name ?? item.name ?? item.label ?? '')
            return {
                value: code,
                label: name || code,
                district_code: code,
                district_name: name
            }
        })
        .filter((item) => item.value)

const normalDistrictOptions = ref<DistrictOption[]>([])
const commercialDistrictOptions = ref<DistrictOption[]>([])
let normalDistrictSeq = 0
let commercialDistrictSeq = 0

const loadDistrictOptions = async (mode: EntryType, cityCode: string) => {
    if (!cityCode) {
        if (mode === 'normal') normalDistrictOptions.value = []
        else commercialDistrictOptions.value = []
        return
    }
    const seq = mode === 'normal' ? ++normalDistrictSeq : ++commercialDistrictSeq
    try {
        const res = await regionDistrictOptions({ city_code: cityCode })
        if (mode === 'normal') {
            if (seq !== normalDistrictSeq) return
            normalDistrictOptions.value = normalizeDistrictOptions(res)
        } else {
            if (seq !== commercialDistrictSeq) return
            commercialDistrictOptions.value = normalizeDistrictOptions(res)
        }
    } catch (error) {
        if (mode === 'normal') {
            if (seq === normalDistrictSeq) normalDistrictOptions.value = []
        } else if (seq === commercialDistrictSeq) {
            commercialDistrictOptions.value = []
        }
    }
}

const handleNormalCityChange = (code: string) => {
    const city = cityOptions.value.find((item) => item.value === code)
    normalForm.city_code = code || ''
    normalForm.city_name = city?.city_name || city?.label || ''
    normalForm.province_code = city?.province_code || ''
    normalForm.province_name = city?.province_name || ''
    normalForm.district_code = ''
    normalForm.district_name = ''
    normalDistrictOptions.value = []
    normalDistrictSeq++
    if (code) void loadDistrictOptions('normal', code)
}

const handleNormalDistrictChange = (code: string) => {
    const district = normalDistrictOptions.value.find((item) => item.value === code)
    normalForm.district_code = code || ''
    normalForm.district_name = district?.district_name || district?.label || ''
}

const handleCommercialCityChange = (code: string) => {
    const city = cityOptions.value.find((item) => item.value === code)
    commercialForm.city_code = code || ''
    commercialForm.city_name = city?.city_name || city?.label || ''
    commercialForm.province_code = city?.province_code || ''
    commercialForm.province_name = city?.province_name || ''
    commercialForm.district_code = ''
    commercialForm.district_name = ''
    commercialDistrictOptions.value = []
    commercialDistrictSeq++
    if (code) void loadDistrictOptions('commercial', code)
}

const handleCommercialDistrictChange = (code: string) => {
    const district = commercialDistrictOptions.value.find((item) => item.value === code)
    commercialForm.district_code = code || ''
    commercialForm.district_name = district?.district_name || district?.label || ''
}

/* ---------------- 展示文案 ---------------- */

const normalRegionPayload = () => ({
    province_code: normalForm.province_code,
    province_name: normalForm.province_name,
    city_code: normalForm.city_code,
    city_name: normalForm.city_name,
    district_code: normalForm.district_code,
    district_name: normalForm.district_name
})

const commercialRegionPayload = () => ({
    province_code: commercialForm.province_code,
    province_name: commercialForm.province_name,
    city_code: commercialForm.city_code,
    city_name: commercialForm.city_name,
    district_code: commercialForm.district_code,
    district_name: commercialForm.district_name
})

const mainStaffDisplayName = computed(() => {
    if (isFixedMainStaff.value && props.fixedMainStaff?.name) {
        return props.fixedMainStaff.name
    }
    const staffId = normalForm.main_staff_id || Number(props.waitlist?.staff_id || 0)
    const matched = staffOptions.value.find((item) => item.id === staffId)
    if (matched) return matched.name
    if (props.waitlist?.staff_id && !staffOptions.value.length) {
        return props.fixedMainStaff?.name || `服务人员 #${props.waitlist.staff_id}`
    }
    return '—'
})

const commercialStaffDisplayName = computed(() => {
    if (isFixedMainStaff.value && props.fixedMainStaff?.name) {
        return props.fixedMainStaff.name
    }
    const matched = staffOptions.value.find((item) => item.id === commercialForm.staff_id)
    return matched?.name || '—'
})

const normalRegionText = computed(() => {
    const text = [normalForm.city_name, normalForm.district_name].filter(Boolean).join(' · ')
    return text || '—'
})

const commercialRegionText = computed(() => {
    const text = [commercialForm.city_name, commercialForm.district_name].filter(Boolean).join(' · ')
    if (text) return text
    return commercialForm.service_address.trim() || '—'
})

/* ---------------- 主套餐 / 加购 / 协作 ---------------- */

const normalRegionReady = computed(
    () =>
        !!normalForm.service_date &&
        !!normalForm.city_code &&
        !!normalForm.district_code &&
        Number(normalForm.main_staff_id || 0) > 0
)

const mainPackages = ref<PackageOption[]>([])
const packagesLoading = ref(false)
let packagesSeq = 0
let pendingWaitlistPackageId = 0

const selectedMainPackage = computed(
    () => mainPackages.value.find((item) => item.id === normalForm.main_package_id) || null
)

const packageIncludesButler = computed(
    () => Number(selectedMainPackage.value?.include_butler || 0) === 1
)
const packageIncludesDirector = computed(
    () => Number(selectedMainPackage.value?.include_director || 0) === 1
)

const loadMainPackages = async () => {
    const seq = ++packagesSeq
    const fn = props.offlineMainPackages
    if (!normalRegionReady.value || !fn) {
        mainPackages.value = []
        packagesLoading.value = false
        return
    }
    packagesLoading.value = true
    try {
        const res = await fn({
            ...normalRegionPayload(),
            service_date: normalForm.service_date,
            main_staff_id: normalForm.main_staff_id
        })
        if (seq !== packagesSeq) return
        mainPackages.value = pickList(res)
            .map((item: any) => {
                const id = Number(item.id ?? item.package_id ?? 0)
                return {
                    id,
                    name: String(item.name ?? item.package_name ?? '未命名套餐'),
                    price: roundAmount(item.price ?? item.region_price ?? item.base_price ?? 0),
                    description: String(item.description ?? ''),
                    include_butler: Number(item.include_butler ?? 0),
                    include_director: Number(item.include_director ?? 0)
                }
            })
            .filter((item) => item.id > 0)
        if (
            normalForm.main_package_id &&
            !mainPackages.value.some((item) => item.id === normalForm.main_package_id)
        ) {
            normalForm.main_package_id = 0
        }
        if (
            !normalForm.main_package_id &&
            pendingWaitlistPackageId > 0 &&
            mainPackages.value.some((item) => item.id === pendingWaitlistPackageId)
        ) {
            normalForm.main_package_id = pendingWaitlistPackageId
            pendingWaitlistPackageId = 0
        }
    } catch (error) {
        if (seq === packagesSeq) mainPackages.value = []
    } finally {
        if (seq === packagesSeq) packagesLoading.value = false
    }
}

const addonOptions = ref<AddonOption[]>([])
let addonSeq = 0

const loadAddons = async () => {
    const seq = ++addonSeq
    const fn = props.getAddonConfig
    if (!fn || Number(normalForm.main_staff_id || 0) <= 0) {
        addonOptions.value = []
        return
    }
    try {
        const res = await fn({
            staff_id: normalForm.main_staff_id,
            package_id: normalForm.main_package_id || 0
        })
        if (seq !== addonSeq) return
        addonOptions.value = pickList(res)
            .map((item: any) => ({
                id: Number(item.id ?? item.addon_id ?? 0),
                name: String(item.name ?? item.addon_name ?? ''),
                price: roundAmount(item.price ?? 0)
            }))
            .filter((item) => item.id > 0 && item.name)
        normalForm.addon_ids = normalForm.addon_ids.filter((id) =>
            addonOptions.value.some((item) => item.id === id)
        )
    } catch (error) {
        if (seq === addonSeq) addonOptions.value = []
    }
}

const butlerCandidates = ref<CandidateOption[]>([])
const directorCandidates = ref<CandidateOption[]>([])
let butlerSeq = 0
let directorSeq = 0

const normalizeCandidates = (res: any): CandidateOption[] =>
    pickList(res)
        .map((item: any) => ({
            staff_id: Number(item.staff_id ?? item.id ?? 0),
            staff_name: String(item.staff_name ?? item.name ?? ''),
            package_id: Number(item.package_id ?? item.package?.id ?? 0),
            package_name: String(item.package_name ?? item.package?.name ?? ''),
            price: roundAmount(item.price ?? item.package_price ?? item.package?.price ?? 0)
        }))
        .filter((item) => item.staff_id > 0 && item.package_id > 0)

const loadRoleCandidates = async (role: 'butler' | 'director') => {
    const seq = role === 'butler' ? ++butlerSeq : ++directorSeq
    const fn = props.offlineRoleCandidates
    const clear = () => {
        if (role === 'butler') butlerCandidates.value = []
        else directorCandidates.value = []
    }
    if (isFixedMainStaff.value || !fn || !normalRegionReady.value) {
        clear()
        return
    }
    try {
        const res = await fn({
            ...normalRegionPayload(),
            service_date: normalForm.service_date,
            main_staff_id: normalForm.main_staff_id,
            role_key: role
        })
        const list = normalizeCandidates(res)
        if (role === 'butler') {
            if (seq !== butlerSeq) return
            butlerCandidates.value = list
        } else {
            if (seq !== directorSeq) return
            directorCandidates.value = list
        }
    } catch (error) {
        if (role === 'butler') {
            if (seq === butlerSeq) butlerCandidates.value = []
        } else if (seq === directorSeq) {
            directorCandidates.value = []
        }
    }
}

const buildCandidateOptions = (list: CandidateOption[]) =>
    list.map((item) => ({
        key: `${item.staff_id}:${item.package_id}`,
        label: `${item.staff_name}${item.package_name ? ` · ${item.package_name}` : ''}${
            item.price > 0 ? ` · ¥${formatAmount(item.price)}` : ''
        }`,
        candidate: item
    }))

const butlerOptions = computed(() => buildCandidateOptions(butlerCandidates.value))
const directorOptions = computed(() => buildCandidateOptions(directorCandidates.value))

const butlerKey = computed(() =>
    normalForm.butler_staff_id > 0 && normalForm.butler_package_id > 0
        ? `${normalForm.butler_staff_id}:${normalForm.butler_package_id}`
        : ''
)
const directorKey = computed(() =>
    normalForm.director_staff_id > 0 && normalForm.director_package_id > 0
        ? `${normalForm.director_staff_id}:${normalForm.director_package_id}`
        : ''
)

const butlerPlaceholder = computed(() => {
    if (packageIncludesButler.value) return '主套餐已含'
    if (!normalRegionReady.value) return '选好档期与地区后可选协作人员'
    return '可选，不选则不安排协作'
})

const directorPlaceholder = computed(() => {
    if (packageIncludesDirector.value) return '主套餐已含'
    if (!normalRegionReady.value) return '选好档期与地区后可选协作人员'
    return '可选，不选则不安排协作'
})

const handleButlerChange = (key: string) => {
    if (packageIncludesButler.value) {
        normalForm.butler_staff_id = 0
        normalForm.butler_package_id = 0
        return
    }
    const matched = butlerOptions.value.find((item) => item.key === key)
    normalForm.butler_staff_id = matched ? matched.candidate.staff_id : 0
    normalForm.butler_package_id = matched ? matched.candidate.package_id : 0
}

const handleDirectorChange = (key: string) => {
    if (packageIncludesDirector.value) {
        normalForm.director_staff_id = 0
        normalForm.director_package_id = 0
        return
    }
    const matched = directorOptions.value.find((item) => item.key === key)
    normalForm.director_staff_id = matched ? matched.candidate.staff_id : 0
    normalForm.director_package_id = matched ? matched.candidate.package_id : 0
}

const handleSelectPackage = (packageId: number) => {
    if (normalForm.main_package_id === packageId) return
    normalForm.main_package_id = packageId
}

const toggleAddon = (addonId: number) => {
    const index = normalForm.addon_ids.indexOf(addonId)
    if (index === -1) normalForm.addon_ids.push(addonId)
    else normalForm.addon_ids.splice(index, 1)
}

/* ---------------- 客户账号识别 ---------------- */

const lookupState = ref<'idle' | 'loading' | 'matched' | 'unmatched'>('idle')
const matchedUser = ref<MatchedAccount | null>(null)
const bindChoice = ref<'user' | 'temp' | null>(null)
const lastLookupMobile = ref('')
let lookupSeq = 0
let lookupTimer: ReturnType<typeof setTimeout> | null = null

const linkedUser = computed(() => (bindChoice.value === 'user' ? matchedUser.value : null))

const waitlistBindLocked = computed(
    () =>
        !!props.waitlist &&
        Number(props.waitlist.user_id || 0) > 0 &&
        Number(matchedUser.value?.id || 0) === Number(props.waitlist.user_id || 0)
)

const performLookup = async (mobile: string, force = false) => {
    const value = String(mobile || '').trim()
    if (!/^1[3-9]\d{9}$/.test(value)) {
        lookupSeq++
        lookupState.value = 'idle'
        matchedUser.value = null
        bindChoice.value = null
        lastLookupMobile.value = ''
        return
    }
    if (!force && value === lastLookupMobile.value && lookupState.value !== 'idle') {
        return
    }
    lastLookupMobile.value = value
    const seq = ++lookupSeq
    lookupState.value = 'loading'
    try {
        const res = await getOrderCustomerOptions({ keyword: value })
        if (seq !== lookupSeq) return
        const list = pickList(res)
            .map((item: any) => ({
                id: Number(item.id ?? 0),
                nickname: String(
                    item.nickname || item.real_name || item.account || `用户${item.id ?? ''}`
                ),
                mobile: String(item.mobile || value)
            }))
            .filter((item) => item.id > 0)
        if (list.length) {
            let target = list[0]
            if (Number(props.waitlist?.user_id || 0) > 0) {
                const hit = list.find(
                    (item) => item.id === Number(props.waitlist?.user_id || 0)
                )
                if (hit) target = hit
            }
            matchedUser.value = target
            if (props.waitlist) {
                bindChoice.value =
                    target.id === Number(props.waitlist.user_id || 0) ? 'user' : 'temp'
            } else {
                bindChoice.value = 'user'
            }
            lookupState.value = 'matched'
            if (bindChoice.value === 'user' && !normalForm.contact_name.trim()) {
                normalForm.contact_name = target.nickname || ''
            }
        } else {
            matchedUser.value = null
            bindChoice.value = 'temp'
            lookupState.value = 'unmatched'
        }
    } catch (error) {
        if (seq !== lookupSeq) return
        lookupState.value = 'idle'
        matchedUser.value = null
        bindChoice.value = null
        lastLookupMobile.value = ''
    }
}

const handleNormalMobileInput = () => {
    const sanitized = String(normalForm.contact_mobile || '')
        .replace(/\D/g, '')
        .slice(0, 11)
    if (sanitized !== normalForm.contact_mobile) {
        normalForm.contact_mobile = sanitized
    }
}

const refreshLookup = () => {
    if (lookupTimer) {
        clearTimeout(lookupTimer)
        lookupTimer = null
    }
    const mobile = String(normalForm.contact_mobile || '').trim()
    if (!/^1[3-9]\d{9}$/.test(mobile)) {
        feedback.msgWarning('请输入完整的 11 位手机号后再查询')
        return
    }
    void performLookup(mobile, true)
}

const selectBind = (choice: 'user' | 'temp') => {
    if (!matchedUser.value) return
    if (choice === 'temp' && waitlistBindLocked.value) return
    bindChoice.value = choice
    if (
        choice === 'user' &&
        matchedUser.value &&
        !normalForm.contact_name.trim() &&
        matchedUser.value.nickname
    ) {
        normalForm.contact_name = matchedUser.value.nickname
    }
}

watch(
    () => normalForm.contact_mobile,
    (value) => {
        if (lookupTimer) {
            clearTimeout(lookupTimer)
            lookupTimer = null
        }
        const mobile = String(value || '').trim()
        if (!/^1[3-9]\d{9}$/.test(mobile)) {
            lookupSeq++
            lookupState.value = 'idle'
            matchedUser.value = null
            bindChoice.value = null
            lastLookupMobile.value = ''
            return
        }
        if (mobile === lastLookupMobile.value && lookupState.value !== 'idle') {
            return
        }
        lookupTimer = setTimeout(() => {
            lookupTimer = null
            void performLookup(mobile, false)
        }, 260)
    }
)

/* ---------------- 数据联动 ---------------- */

const normalRegionKey = computed(
    () =>
        `${normalForm.service_date}|${normalForm.city_code}|${normalForm.district_code}|${normalForm.main_staff_id}`
)

watch(normalRegionKey, () => {
    mainPackages.value = []
    normalForm.main_package_id = 0
    normalForm.addon_ids = []
    addonOptions.value = []
    normalForm.butler_staff_id = 0
    normalForm.butler_package_id = 0
    normalForm.director_staff_id = 0
    normalForm.director_package_id = 0
    butlerCandidates.value = []
    directorCandidates.value = []
    pendingWaitlistPackageId = Number(props.waitlist?.package_id || 0)
    if (normalRegionReady.value) {
        void loadMainPackages()
        void loadRoleCandidates('butler')
        void loadRoleCandidates('director')
    }
})

watch(
    () => normalForm.main_package_id,
    (value, oldValue) => {
        if (value === oldValue) return
        normalForm.addon_ids = []
        void loadAddons()
    }
)

watch(
    () => normalForm.main_staff_id,
    (value, oldValue) => {
        if (value === oldValue) return
        if (Number(value || 0) <= 0) {
            addonOptions.value = []
        } else {
            void loadAddons()
        }
    }
)

watch(packageIncludesButler, (included) => {
    if (included) {
        normalForm.butler_staff_id = 0
        normalForm.butler_package_id = 0
    }
})

watch(packageIncludesDirector, (included) => {
    if (included) {
        normalForm.director_staff_id = 0
        normalForm.director_package_id = 0
    }
})

/* ---------------- 实时报价 ---------------- */

interface QuoteSummary {
    mainAmount: number
    relatedAmount: number
    addonAmount: number
    totalAmount: number
    discountAmount: number
    payAmount: number
    depositAmount: number
    balanceAmount: number
    depositModeEnabled: boolean
}

const estimateResult = ref<any>(null)
const quoteHash = ref('')
let estimateSeq = 0
let estimateTimer: ReturnType<typeof setTimeout> | null = null

const canEstimate = computed(
    () =>
        !!normalForm.service_date &&
        !!normalForm.city_code &&
        !!normalForm.district_code &&
        Number(normalForm.main_staff_id || 0) > 0 &&
        Number(normalForm.main_package_id || 0) > 0
)

const buildEstimatePayload = () => ({
    ...normalRegionPayload(),
    service_date: normalForm.service_date,
    main_staff_id: normalForm.main_staff_id,
    main_package_id: normalForm.main_package_id,
    addon_ids: [...normalForm.addon_ids],
    butler_staff_id: normalForm.butler_staff_id,
    butler_package_id: normalForm.butler_package_id,
    director_staff_id: normalForm.director_staff_id,
    director_package_id: normalForm.director_package_id,
    discount_amount: isFixedMainStaff.value ? 0 : Number(normalForm.discount_amount || 0),
    bind_mode: linkedUser.value ? 'user' : 'temp',
    user_id: linkedUser.value ? linkedUser.value.id : 0
})

const runEstimate = async (seq: number) => {
    const fn = props.estimateOffline
    if (!fn || !canEstimate.value || entryType.value !== 'normal') return
    try {
        const res = await fn(buildEstimatePayload())
        if (seq !== estimateSeq) return
        estimateResult.value = res || null
        quoteHash.value = String(res?.quote_hash || '')
    } catch (error) {
        if (seq === estimateSeq) {
            estimateResult.value = null
            quoteHash.value = ''
        }
    }
}

const invalidateAndEstimate = () => {
    if (estimateTimer) {
        clearTimeout(estimateTimer)
        estimateTimer = null
    }
    estimateResult.value = null
    quoteHash.value = ''
    const seq = ++estimateSeq
    if (!canEstimate.value || entryType.value !== 'normal') return
    estimateTimer = setTimeout(() => {
        estimateTimer = null
        void runEstimate(seq)
    }, 160)
}

const normalEstimateKey = computed(() => {
    if (entryType.value !== 'normal') return ''
    return [
        normalForm.service_date,
        normalForm.city_code,
        normalForm.district_code,
        normalForm.main_staff_id,
        normalForm.main_package_id,
        normalForm.addon_ids.join(','),
        normalForm.butler_staff_id,
        normalForm.butler_package_id,
        normalForm.director_staff_id,
        normalForm.director_package_id,
        Number(normalForm.discount_amount || 0),
        linkedUser.value?.id || 0
    ].join('|')
})

watch(normalEstimateKey, () => {
    invalidateAndEstimate()
})

const localRelatedAmount = computed(() => {
    const butler = butlerCandidates.value.find(
        (item) =>
            item.staff_id === normalForm.butler_staff_id &&
            item.package_id === normalForm.butler_package_id
    )
    const director = directorCandidates.value.find(
        (item) =>
            item.staff_id === normalForm.director_staff_id &&
            item.package_id === normalForm.director_package_id
    )
    return roundAmount((butler?.price || 0) + (director?.price || 0))
})

const localAddonAmount = computed(() =>
    roundAmount(
        addonOptions.value
            .filter((item) => normalForm.addon_ids.includes(item.id))
            .reduce((sum, item) => sum + Number(item.price || 0), 0)
    )
)

const quoteSummary = computed<QuoteSummary>(() => {
    if (entryType.value === 'commercial') {
        const pay = roundAmount(commercialForm.pay_amount || 0)
        return {
            mainAmount: pay,
            relatedAmount: 0,
            addonAmount: 0,
            totalAmount: pay,
            discountAmount: 0,
            payAmount: pay,
            depositAmount: 0,
            balanceAmount: 0,
            depositModeEnabled: false
        }
    }
    const quote = estimateResult.value
    if (quote && quote.pay_amount !== undefined && quote.pay_amount !== null) {
        const payAmount = roundAmount(quote.pay_amount)
        const depositAmount = roundAmount(quote.deposit_amount)
        const balanceAmount = roundAmount(quote.balance_amount ?? Math.max(payAmount - depositAmount, 0))
        const depositModeEnabled =
            depositAmount > 0 &&
            (Number(quote.deposit_mode_enabled) === 1 ||
                quote.payment_mode === 'deposit' ||
                depositAmount > 0)
        return {
            mainAmount: roundAmount(quote.main_amount),
            relatedAmount: roundAmount(quote.related_amount),
            addonAmount: roundAmount(quote.addon_amount),
            totalAmount: roundAmount(quote.total_amount),
            discountAmount: roundAmount(quote.discount_amount),
            payAmount,
            depositAmount: depositModeEnabled ? depositAmount : 0,
            balanceAmount: depositModeEnabled ? balanceAmount : 0,
            depositModeEnabled
        }
    }
    const mainAmount = roundAmount(selectedMainPackage.value?.price || 0)
    const relatedAmount = isFixedMainStaff.value ? 0 : localRelatedAmount.value
    const addonAmount = localAddonAmount.value
    const discountAmount = isFixedMainStaff.value
        ? 0
        : roundAmount(normalForm.discount_amount || 0)
    const totalAmount = roundAmount(mainAmount + relatedAmount + addonAmount)
    const payAmount = roundAmount(Math.max(totalAmount - discountAmount, 0))
    return {
        mainAmount,
        relatedAmount,
        addonAmount,
        totalAmount,
        discountAmount,
        payAmount,
        depositAmount: 0,
        balanceAmount: 0,
        depositModeEnabled: false
    }
})

const selectedAddonNamesText = computed(() => {
    if (!normalForm.addon_ids.length) return '—'
    const names = addonOptions.value
        .filter((item) => normalForm.addon_ids.includes(item.id))
        .map((item) => item.name)
    if (!names.length) return '—'
    return names.join('、')
})

const normalCustomerText = computed(() => {
    const name = normalForm.contact_name.trim()
    if (name) return name
    return normalForm.contact_mobile.trim() || '—'
})

const normalBindTag = computed(() => {
    if (linkedUser.value) return `平台账号 · ${linkedUser.value.nickname}`
    if (normalForm.contact_mobile.trim()) return '临时客户'
    return ''
})

const paymentHintText = computed(() => {
    if (entryType.value === 'commercial') {
        return '登记后不随单收款，可在订单详情补录线下收款凭证。'
    }
    if (linkedUser.value) {
        return '已关联平台账号：单后支持客户微信在线支付或补传线下凭证。'
    }
    return '临时客户：单后可绑定账号或补传线下凭证。'
})

const submitLabel = computed(() =>
    entryType.value === 'commercial' ? '登记商单' : '确认创建订单'
)

const showSubmitButton = computed(
    () => props.layout === 'page' || !props.hideSubmitFooter
)

/* ---------------- 表单校验 ---------------- */

const validateMainStaff = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (Number(value || 0) > 0) callback()
    else callback(new Error('请选择主服务人员'))
}

const validateMainPackage = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (Number(value || 0) > 0) callback()
    else callback(new Error('请选择主套餐'))
}

const validateNormalMobile = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (!String(value || '').trim()) {
        callback(new Error('请输入联系电话'))
        return
    }
    if (!/^1[3-9]\d{9}$/.test(String(value || '').trim())) {
        callback(new Error('请输入 11 位手机号'))
        return
    }
    callback()
}

const validateCommercialMobile = (_rule: any, value: any, callback: (error?: Error) => void) => {
    const text = String(value || '').trim()
    if (!text) {
        callback(new Error('请输入联系电话'))
        return
    }
    if (text.length < 5 || text.length > 20) {
        callback(new Error('请输入 5~20 位联系电话'))
        return
    }
    callback()
}

const validateCommercialStaff = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (Number(value || 0) > 0) callback()
    else callback(new Error('请选择服务人员'))
}

const validateCommercialAmount = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (Number(value || 0) > 0) callback()
    else callback(new Error('请输入大于 0 的商单金额'))
}

const normalRules: FormRules = {
    service_date: [{ required: true, message: '请选择服务日期', trigger: 'change' }],
    city_code: [{ required: true, message: '请选择服务城市', trigger: 'change' }],
    district_code: [{ required: true, message: '请选择服务区县', trigger: 'change' }],
    main_staff_id: [{ validator: validateMainStaff, trigger: 'change' }],
    main_package_id: [{ validator: validateMainPackage, trigger: 'change' }],
    contact_name: [{ required: true, message: '请输入联系人姓名', trigger: 'blur' }],
    contact_mobile: [{ validator: validateNormalMobile, trigger: 'blur' }]
}

const commercialRules: FormRules = {
    commercial_title: [{ required: true, message: '请输入商单名称', trigger: 'blur' }],
    staff_id: [{ validator: validateCommercialStaff, trigger: 'change' }],
    service_date: [{ required: true, message: '请选择服务日期', trigger: 'change' }],
    contact_name: [{ required: true, message: '请输入合作方联系人', trigger: 'blur' }],
    contact_mobile: [{ validator: validateCommercialMobile, trigger: 'blur' }],
    pay_amount: [{ validator: validateCommercialAmount, trigger: 'change' }]
}

/* ---------------- 提交 ---------------- */

const buildPayload = () => {
    const linked = linkedUser.value
    return {
        bind_mode: linked ? 'user' : 'temp',
        user_id: linked ? linked.id : 0,
        contact_name: normalForm.contact_name.trim(),
        contact_mobile: normalForm.contact_mobile.trim(),
        service_date: normalForm.service_date,
        ...normalRegionPayload(),
        service_address: normalForm.service_address.trim(),
        main_staff_id: normalForm.main_staff_id,
        main_package_id: normalForm.main_package_id,
        addon_ids: [...normalForm.addon_ids],
        butler_staff_id: isFixedMainStaff.value ? 0 : normalForm.butler_staff_id,
        butler_package_id: isFixedMainStaff.value ? 0 : normalForm.butler_package_id,
        director_staff_id: isFixedMainStaff.value ? 0 : normalForm.director_staff_id,
        director_package_id: isFixedMainStaff.value ? 0 : normalForm.director_package_id,
        discount_amount: isFixedMainStaff.value ? 0 : Number(normalForm.discount_amount || 0),
        admin_remark: normalForm.admin_remark.trim(),
        ...(props.waitlist ? { waitlist_id: Number(props.waitlist.id || 0) } : {}),
        ...(quoteHash.value ? { quote_hash: quoteHash.value } : {})
    }
}

const buildCommercialPayload = () => ({
    commercial_title: commercialForm.commercial_title.trim(),
    staff_id: commercialForm.staff_id,
    main_staff_id: commercialForm.staff_id,
    service_date: commercialForm.service_date,
    ...commercialRegionPayload(),
    service_address: commercialForm.service_address.trim(),
    contact_name: commercialForm.contact_name.trim(),
    contact_mobile: commercialForm.contact_mobile.trim(),
    pay_amount: roundAmount(commercialForm.pay_amount || 0),
    commercial_pay_mode: 'pending',
    admin_remark: commercialForm.admin_remark.trim()
})

const buildNormalSummary = (res: any): CreatedOrderSummary => {
    const linked = linkedUser.value
    const payAmount =
        res?.pay_amount !== undefined ? roundAmount(res.pay_amount) : quoteSummary.value.payAmount
    const depositAmount =
        res?.deposit_amount !== undefined
            ? roundAmount(res.deposit_amount)
            : quoteSummary.value.depositAmount
    const balanceAmount =
        res?.balance_amount !== undefined
            ? roundAmount(res.balance_amount)
            : quoteSummary.value.balanceAmount
    return {
        order_id: Number(res?.order_id || 0),
        order_sn: String(res?.order_sn || ''),
        order_status: Number(res?.order_status ?? 1),
        entry_type: 'normal',
        service_date: normalForm.service_date,
        pay_amount: payAmount,
        deposit_amount: depositAmount,
        balance_amount: balanceAmount,
        contact_name: normalForm.contact_name.trim(),
        contact_mobile: normalForm.contact_mobile.trim(),
        is_bound_user: !!linked,
        matched_user_label: linked ? linked.nickname || `用户${linked.id}` : undefined,
        main_title: selectedMainPackage.value?.name || '',
        staff_name: mainStaffDisplayName.value === '—' ? '' : mainStaffDisplayName.value,
        region_text: normalRegionText.value === '—' ? '' : normalRegionText.value
    }
}

const buildCommercialSummary = (res: any): CreatedOrderSummary => {
    const payAmount = roundAmount(commercialForm.pay_amount || 0)
    return {
        order_id: Number(res?.order_id || 0),
        order_sn: String(res?.order_sn || ''),
        order_status: Number(res?.order_status ?? 1),
        entry_type: 'commercial',
        service_date: commercialForm.service_date,
        pay_amount: payAmount,
        deposit_amount: 0,
        balance_amount: 0,
        contact_name: commercialForm.contact_name.trim(),
        contact_mobile: commercialForm.contact_mobile.trim(),
        is_bound_user: false,
        main_title: commercialForm.commercial_title.trim(),
        staff_name: commercialStaffDisplayName.value === '—' ? '' : commercialStaffDisplayName.value,
        region_text: commercialRegionText.value
    }
}

const scrollToFirstError = async () => {
    await nextTick()
    const root = formShellRef.value
    if (!root) return
    const target = root.querySelector('.el-form-item.is-error')
    if (target instanceof HTMLElement) {
        target.scrollIntoView({ behavior: 'smooth', block: 'center' })
    }
}

const submit = async () => {
    if (submitting.value) return
    const activeForm = entryType.value === 'normal' ? normalFormRef.value : commercialFormRef.value
    if (!activeForm) return
    let valid = false
    try {
        valid = await activeForm.validate()
    } catch (error) {
        valid = false
    }
    if (!valid) {
        await scrollToFirstError()
        return
    }

    if (entryType.value === 'normal') {
        const fn = props.addOffline
        if (!fn) return
        if (props.waitlist) {
            if (
                Number(props.waitlist.user_id || 0) > 0 &&
                Number(linkedUser.value?.id || 0) !== Number(props.waitlist.user_id || 0)
            ) {
                feedback.msgError('请识别并关联候补客户对应的平台账号后再提交')
                return
            }
            if (!quoteHash.value) {
                invalidateAndEstimate()
                feedback.msgWarning('报价核验中，请稍候再提交')
                return
            }
        }
        submitting.value = true
        emit('submitting-change', true)
        try {
            const res = await fn(buildPayload())
            const summary = buildNormalSummary(res || {})
            emit('created', summary)
        } catch (error) {
            if (props.waitlist) invalidateAndEstimate()
            console.error(error)
        } finally {
            submitting.value = false
            emit('submitting-change', false)
        }
        return
    }

    const commercialFn = props.addCommercial
    if (!commercialFn) return
    submitting.value = true
    emit('submitting-change', true)
    try {
        const res = await commercialFn(buildCommercialPayload())
        const summary = buildCommercialSummary(res || {})
        emit('created', summary)
    } catch (error) {
        console.error(error)
    } finally {
        submitting.value = false
        emit('submitting-change', false)
    }
}

const handleSwitchEntryType = (value: string | number | boolean) => {
    const next: EntryType = String(value) === 'commercial' ? 'commercial' : 'normal'
    if (next === entryType.value) return
    entryType.value = next
    emit('update:entryType', next)
    nextTick(() => {
        normalFormRef.value?.clearValidate()
        commercialFormRef.value?.clearValidate()
    })
}

/* ---------------- 重置与预填 ---------------- */

const resetRecognition = () => {
    if (lookupTimer) {
        clearTimeout(lookupTimer)
        lookupTimer = null
    }
    lookupSeq++
    lookupState.value = 'idle'
    matchedUser.value = null
    bindChoice.value = null
    lastLookupMobile.value = ''
}

const reset = () => {
    Object.assign(normalForm, createDefaultNormal())
    Object.assign(commercialForm, createDefaultCommercial())
    normalForm.addon_ids = []
    normalForm.discount_amount = 0
    commercialForm.pay_amount = 0

    if (isFixedMainStaff.value) {
        const fixedId = Number(props.fixedMainStaff?.id || 0)
        normalForm.main_staff_id = fixedId
        commercialForm.staff_id = fixedId
    }

    mainPackages.value = []
    addonOptions.value = []
    butlerCandidates.value = []
    directorCandidates.value = []
    packagesLoading.value = false
    packagesSeq++
    addonSeq++
    butlerSeq++
    directorSeq++
    normalDistrictSeq++
    commercialDistrictSeq++
    normalDistrictOptions.value = []
    commercialDistrictOptions.value = []
    estimateResult.value = null
    quoteHash.value = ''
    estimateSeq++
    if (estimateTimer) {
        clearTimeout(estimateTimer)
        estimateTimer = null
    }
    resetRecognition()

    if (props.waitlist) {
        entryType.value = 'normal'
        normalForm.service_date = props.waitlist.schedule_date || ''
        normalForm.main_staff_id = Number(props.waitlist.staff_id || normalForm.main_staff_id || 0)
        normalForm.contact_name = props.waitlist.customer_name || ''
        normalForm.contact_mobile = props.waitlist.customer_phone || ''
        pendingWaitlistPackageId = Number(props.waitlist.package_id || 0)
    } else {
        pendingWaitlistPackageId = 0
        entryType.value = props.initialEntryType || 'normal'
    }
    emit('update:entryType', entryType.value)

    nextTick(() => {
        normalFormRef.value?.clearValidate()
        commercialFormRef.value?.clearValidate()
        if (props.waitlist) {
            const phone = String(normalForm.contact_mobile || '').trim()
            if (/^1[3-9]\d{9}$/.test(phone)) {
                void performLookup(phone, false)
            }
        }
    })
}

watch(
    () => props.active,
    (active) => {
        if (active) reset()
    },
    { immediate: true }
)

watch(
    () => props.initialEntryType,
    (value) => {
        if (!props.active || props.waitlist) return
        const next: EntryType = value === 'commercial' ? 'commercial' : 'normal'
        if (entryType.value !== next) {
            entryType.value = next
        }
    }
)

onMounted(() => {
    void loadCityOptions()
    void loadStaffOptions()
})

onBeforeUnmount(() => {
    if (lookupTimer) clearTimeout(lookupTimer)
    if (estimateTimer) clearTimeout(estimateTimer)
})

defineExpose({
    submit,
    reset,
    entryType,
    submitting
})
</script>

<style lang="scss" scoped>
.order-entry {
    color: var(--admin-color-title);
    font-size: var(--el-font-size-base, 14px);
}

.order-entry__mode {
    display: flex;
    align-items: center;
    margin-bottom: var(--admin-space-md);
}

.order-entry--page {
    max-width: 1280px;
    margin: 0 auto;
}

.order-entry__layout {
    display: flex;
    align-items: flex-start;
    gap: var(--admin-space-lg);
}

.order-entry--page .order-entry__layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 360px;
    gap: 20px;
}

.order-entry--drawer .order-entry__layout {
    display: block;
}

.order-entry__main {
    min-width: 0;
}

.order-entry--page .order-entry__aside {
    position: sticky;
    top: 16px;
    align-self: flex-start;
}

.order-entry--drawer .order-entry__aside {
    margin-top: var(--admin-space-md);
}

.entry-card {
    background: var(--admin-surface-card);
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    box-shadow: var(--admin-shadow-soft);
    padding: var(--admin-space-lg);
    margin-bottom: var(--admin-space-md);
}

.entry-card:last-child {
    margin-bottom: 0;
}

.entry-card__head {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: var(--admin-space-md);
}

.entry-card__step {
    width: 26px;
    height: 26px;
    flex: none;
    display: grid;
    place-items: center;
    border-radius: 8px;
    background: #edf3f9;
    border: 1px solid #cfe0ee;
    color: #1f4d7a;
    font-size: 13px;
    font-weight: 600;
}

.entry-card__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: var(--admin-color-title);
}

.entry-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0 16px;
}

.entry-grid__full {
    grid-column: 1 / -1;
}

.order-entry-form :deep(.el-form-item) {
    margin-bottom: 16px;
}

.order-entry-form :deep(.el-form-item__label) {
    font-weight: 500;
    color: var(--admin-color-muted);
    margin-bottom: 6px;
    line-height: 1.4;
}

.entry-hint {
    width: 100%;
    padding: 10px 12px;
    border-radius: var(--admin-radius-sm);
    background: var(--admin-surface-soft);
    border: 1px dashed var(--admin-color-border);
    color: var(--admin-color-muted);
    font-size: 12px;
    line-height: 1.5;
}

.locked-field {
    width: 100%;
    min-height: 32px;
    padding: 5px 12px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    border: 1px solid #cfe0ee;
    border-radius: 8px;
    background: #edf3f9;
    color: #1f4d7a;
}

.locked-field__name {
    font-weight: 600;
    font-size: 13px;
}

.locked-field__tag {
    font-size: 11px;
    padding: 1px 8px;
    border-radius: 999px;
    background: #ffffff;
    border: 1px solid #cfe0ee;
    color: #1f4d7a;
}

.pkg-wrap {
    width: 100%;
}

.pkg-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.pkg-card {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 12px;
    min-height: 56px;
    padding: 11px 14px;
    border: 1.5px solid var(--admin-color-border);
    border-radius: 10px;
    background: var(--admin-surface-card);
    cursor: pointer;
    text-align: left;
    transition: border-color 0.15s ease, background 0.15s ease;
}

.pkg-card:hover {
    border-color: #cfe0ee;
}

.pkg-card.is-active {
    border-color: #1f4d7a;
    background: #edf3f9;
}

.pkg-card__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.pkg-card__name {
    font-size: 13px;
    font-weight: 600;
    color: var(--admin-color-title);
    line-height: 1.35;
}

.pkg-card__desc {
    font-size: 11px;
    color: var(--admin-color-muted);
    line-height: 1.4;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pkg-card__price {
    flex: none;
    font-size: 14px;
    font-weight: 600;
    color: #1f4d7a;
    font-variant-numeric: tabular-nums;
}

.pkg-card__tick {
    flex: none;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    border: 1.5px solid #cfd8e3;
    background: #ffffff;
    display: grid;
    place-items: center;
    color: #ffffff;
}

.pkg-card.is-active .pkg-card__tick {
    background: #1f4d7a;
    border-color: #1f4d7a;
}

.addon-list {
    width: 100%;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.addon-card {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 42px;
    padding: 8px 10px;
    border: 1px solid var(--admin-color-border);
    border-radius: 8px;
    background: var(--admin-surface-card);
    cursor: pointer;
    text-align: left;
    transition: border-color 0.15s ease, background 0.15s ease;
}

.addon-card:hover {
    border-color: #cfe0ee;
}

.addon-card.is-active {
    border-color: #1f4d7a;
    background: #edf3f9;
}

.addon-card__box {
    flex: none;
    width: 18px;
    height: 18px;
    border-radius: 4px;
    border: 1.5px solid #cfd8e3;
    background: #ffffff;
    display: grid;
    place-items: center;
    color: #ffffff;
}

.addon-card.is-active .addon-card__box {
    background: #1f4d7a;
    border-color: #1f4d7a;
}

.addon-card__name {
    flex: 1;
    min-width: 0;
    font-size: 13px;
    color: var(--admin-color-title);
    line-height: 1.35;
}

.addon-card__price {
    flex: none;
    font-size: 12px;
    color: var(--admin-color-muted);
    font-variant-numeric: tabular-nums;
}

.mobile-row {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 8px;
}

.mobile-row__btn {
    flex: none;
}

.recog-card {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    border-radius: var(--admin-radius-sm);
    border: 1px solid #cfe0ee;
    background: #edf3f9;
}

.recog-card.is-linked {
    border-color: #1f4d7a;
}

.recog-card__top {
    display: flex;
    align-items: center;
    gap: 10px;
}

.recog-card__avatar {
    flex: none;
    width: 34px;
    height: 34px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    background: #1f4d7a;
    color: #ffffff;
    font-size: 14px;
    font-weight: 600;
}

.recog-card__info {
    flex: 1;
    min-width: 0;
}

.recog-card__name {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    font-size: 13px;
    font-weight: 600;
    color: var(--admin-color-title);
    line-height: 1.35;
}

.recog-card__badge {
    display: inline-flex;
    align-items: center;
    height: 18px;
    padding: 0 6px;
    border-radius: 999px;
    border: 1px solid #cfe0ee;
    background: #ffffff;
    color: #1f4d7a;
    font-size: 10px;
    font-weight: 500;
    white-space: nowrap;
}

.recog-card__meta {
    margin-top: 1px;
    font-size: 12px;
    color: var(--admin-color-muted);
    line-height: 1.4;
}

.recog-card__state {
    flex: none;
    font-size: 11px;
    font-weight: 600;
    color: #1f4d7a;
    white-space: nowrap;
}

.recog-card__actions {
    display: flex;
    gap: 8px;
}

.recog-btn {
    flex: 1;
    min-height: 34px;
    padding: 0 10px;
    border-radius: 8px;
    border: 1px solid #cfd8e3;
    background: #ffffff;
    color: var(--admin-color-title);
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
    transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
}

.recog-btn.is-active {
    background: #1f4d7a;
    border-color: #1f4d7a;
    color: #ffffff;
}

.recog-btn:disabled {
    opacity: 0.55;
    cursor: not-allowed;
}

.recog-unmatched {
    padding: 9px 12px;
    border-radius: var(--admin-radius-sm);
    background: #f2f4f7;
    border: 1px solid #e1e6ee;
    color: var(--admin-color-muted);
    font-size: 12px;
    line-height: 1.5;
}

.summary-card {
    background: var(--admin-surface-card);
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    box-shadow: var(--admin-shadow-medium);
    padding: 20px;
}

.order-entry--drawer .summary-card {
    padding: 16px;
    box-shadow: var(--admin-shadow-soft);
}

.summary-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 10px;
}

.summary-card__head h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: var(--admin-color-title);
}

.summary-chip {
    display: inline-flex;
    align-items: center;
    height: 22px;
    padding: 0 10px;
    border-radius: 999px;
    background: #fdf3e2;
    border: 1px solid #f0d7ad;
    color: #a15c07;
    font-size: 12px;
    font-weight: 500;
}

.summary-badges {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 12px;
}

.summary-badge {
    display: inline-flex;
    align-items: center;
    height: 22px;
    padding: 0 9px;
    border-radius: 999px;
    background: #edf3f9;
    border: 1px solid #cfe0ee;
    color: #1f4d7a;
    font-size: 11px;
    font-weight: 500;
}

.summary-badge--soft {
    background: #f5f8fb;
    border-color: #e3ecf5;
    color: #4b5c72;
}

.summary-list {
    margin: 0;
    padding: 0;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 14px;
    padding: 5px 0;
    font-size: 13px;
}

.summary-row dt {
    flex: none;
    color: var(--admin-color-muted);
}

.summary-row dd {
    margin: 0;
    color: var(--admin-color-title);
    font-weight: 500;
    text-align: right;
    word-break: break-all;
}

.summary-bind {
    display: inline-block;
    margin-left: 4px;
    padding: 0 6px;
    border-radius: 999px;
    background: #edf3f9;
    border: 1px solid #cfe0ee;
    color: #1f4d7a;
    font-size: 11px;
    font-weight: 500;
    line-height: 18px;
    vertical-align: 1px;
}

.summary-divider {
    border-top: 1px dashed var(--admin-color-border);
    margin: 10px 0 12px;
}

.summary-quote {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.summary-fee-row {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 3px 0;
    font-size: 13px;
    color: var(--admin-color-muted);
}

.summary-fee-row span:last-child {
    color: var(--admin-color-title);
    font-weight: 500;
    font-variant-numeric: tabular-nums;
}

.summary-total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 4px;
}

.summary-total span {
    font-size: 13px;
    color: #4b5c72;
    font-weight: 500;
}

.summary-total strong {
    font-size: 26px;
    font-weight: 600;
    color: #1f4d7a;
    letter-spacing: -0.01em;
    line-height: 1.1;
    font-variant-numeric: tabular-nums;
}

.summary-notice {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #f5f8fb;
    border: 1px solid #e3ecf5;
    color: #4b5c72;
    font-size: 12px;
    line-height: 1.5;
}

.summary-notice :deep(.el-icon) {
    flex: none;
    margin-top: 2px;
    color: #1f4d7a;
}

.summary-hint {
    margin: 10px 0 0;
    font-size: 12px;
    line-height: 1.5;
    color: var(--admin-color-muted);
}

.summary-submit {
    width: 100%;
    height: 44px;
    margin-top: 14px;
    border-radius: 10px;
    font-size: 15px;
    font-weight: 500;
    --el-button-bg-color: #1f4d7a;
    --el-button-border-color: #1f4d7a;
    --el-button-hover-bg-color: #173d61;
    --el-button-hover-border-color: #173d61;
    --el-button-active-bg-color: #173d61;
    --el-button-active-border-color: #173d61;
}

@media (max-width: 1100px) {
    .order-entry--page .order-entry__layout {
        grid-template-columns: minmax(0, 1fr);
    }

    .order-entry--page .order-entry__aside {
        position: static;
    }
}

@media (max-width: 720px) {
    .entry-grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .addon-list {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
