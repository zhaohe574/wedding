<template>
    <el-drawer v-model="drawerVisible" :title="drawerTitle" size="780px" destroy-on-close class="offline-order-drawer">
        <template #header>
            <div class="offline-order-drawer__header">
                <div class="text-lg font-semibold">{{ drawerTitle }}</div>
                <el-tag :type="statusMeta.tagType" size="small">{{ statusMeta.tagText }}</el-tag>
            </div>
        </template>
        <div class="offline-order-drawer__body">
            <el-radio-group v-if="canUseCommercial" v-model="entryType" class="offline-entry-switch">
                <el-radio-button value="normal">正常订单</el-radio-button>
                <el-radio-button value="commercial">商单</el-radio-button>
            </el-radio-group>

            <el-form
                v-if="entryType === 'normal'"
                ref="formRef"
                :model="offlineForm"
                :rules="offlineRules"
                label-width="110px"
                class="offline-order-form"
            >
                <el-steps :active="offlineStep" simple finish-status="success" class="mb-5">
                    <el-step title="客户信息" />
                    <el-step title="档期与地区" />
                    <el-step title="主服务" />
                    <el-step title="附加与结算" />
                </el-steps>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">客户信息</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item label="客户类型" prop="bind_mode">
                            <el-radio-group :disabled="!!waitlist" v-model="offlineForm.bind_mode">
                                <el-radio-button value="user">线上用户</el-radio-button>
                                <el-radio-button value="temp">临时客户</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <el-form-item v-if="offlineForm.bind_mode === 'user'" label="平台用户" prop="user_id">
                            <el-select
                                v-model="offlineForm.user_id"
                                filterable
                                remote
                                reserve-keyword
                                :remote-method="remoteUserSearch"
                                :loading="userLoading"
                                placeholder="输入客户完整的 11 位手机号"
                                class="w-full"
                                clearable
                                @change="handleUserChange"
                            >
                                <el-option v-for="item in userOptions" :key="item.id" :label="item.label" :value="item.id" />
                            </el-select>
                        </el-form-item>
                        <el-form-item v-if="offlineForm.bind_mode === 'user'" label="收款方式" prop="payment_entry_mode">
                            <el-radio-group v-model="offlineForm.payment_entry_mode">
                                <el-radio-button value="online_pending">待线上支付</el-radio-button>
                                <el-radio-button value="offline_voucher">线下收款</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <el-form-item label="联系人" prop="contact_name">
                            <el-input v-model="offlineForm.contact_name" placeholder="请输入联系人" />
                        </el-form-item>
                        <el-form-item label="联系电话" prop="contact_mobile">
                            <el-input v-model="offlineForm.contact_mobile" placeholder="请输入联系电话" />
                        </el-form-item>
                    </div>
                </div>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">档期与地区</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item label="服务日期" prop="service_date">
                            <el-date-picker
                                v-model="offlineForm.service_date"
                                :disabled="!!waitlist"
                                type="date"
                                value-format="YYYY-MM-DD"
                                placeholder="选择服务日期"
                                class="w-full"
                            />
                        </el-form-item>
                        <el-form-item label="服务城市" prop="city_code">
                            <el-select
                                v-model="offlineForm.city_code"
                                filterable
                                placeholder="请选择服务城市"
                                class="w-full"
                                @change="handleCityChange"
                            >
                                <el-option
                                    v-for="item in cityOptions"
                                    :key="item.city_code"
                                    :label="item.city_name"
                                    :value="item.city_code"
                                />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="服务区县" prop="district_code">
                            <el-select
                                v-model="offlineForm.district_code"
                                filterable
                                placeholder="请选择服务区县"
                                class="w-full"
                                :disabled="!offlineForm.city_code"
                                @change="handleDistrictChange"
                            >
                                <el-option
                                    v-for="item in districtOptions"
                                    :key="item.district_code"
                                    :label="item.district_name"
                                    :value="item.district_code"
                                />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="服务地址">
                            <el-input v-model="offlineForm.service_address" placeholder="请输入服务地址" />
                        </el-form-item>
                    </div>
                </div>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">主服务</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item label="主服务人员" prop="main_staff_id">
                            <el-input v-if="isFixedMainStaff" :model-value="fixedMainStaffName" disabled />
                            <el-select
                                v-else
                                v-model="offlineForm.main_staff_id"
                                :disabled="!!waitlist"
                                filterable
                                placeholder="请选择主服务人员"
                                class="w-full"
                                @change="handleMainStaffChange"
                            >
                                <el-option v-for="item in staffOptions" :key="item.id" :label="item.name" :value="item.id" />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="主套餐" prop="main_package_id">
                            <el-select
                                v-model="offlineForm.main_package_id"
                                filterable
                                placeholder="请选择主套餐"
                                class="w-full"
                                :disabled="!packageOptions.length || !!waitlist?.package_id"
                            >
                                <el-option
                                    v-for="item in packageOptions"
                                    :key="item.id"
                                    :label="`${item.name}｜¥${formatAmount(item.price)}`"
                                    :value="item.id"
                                />
                            </el-select>
                        </el-form-item>
                    </div>
                    <div v-if="selectedMainPackage" class="offline-entry-summary">
                        <span>主套餐：{{ selectedMainPackage.name }}</span>
                        <span>价格：¥{{ formatAmount(selectedMainPackage.price) }}</span>
                    </div>
                </div>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">附加与协作</div>
                    <el-form-item label="附加项">
                        <el-checkbox-group v-model="offlineForm.addon_ids" class="offline-addon-grid">
                            <el-checkbox
                                v-for="item in addonOptions"
                                :key="item.id"
                                :label="Number(item.id)"
                                border
                            >
                                {{ item.name }}｜¥{{ formatAmount(item.price) }}
                            </el-checkbox>
                        </el-checkbox-group>
                        <span v-if="!addonOptions.length" class="text-gray-400">选择主套餐后展示可用附加项</span>
                    </el-form-item>
                    <div v-if="!isFixedMainStaff" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div class="offline-role-card">
                            <div class="offline-role-card__title">管家协作</div>
                            <el-select
                                v-model="offlineForm.butler_staff_id"
                                filterable
                                clearable
                                :disabled="packageIncludesButler"
                                :placeholder="packageIncludesButler ? '当前主套餐已含管家' : '不需要可留空'"
                                class="w-full"
                                @change="(value: number | undefined) => handleRoleCandidateChange('butler', value)"
                            >
                                <el-option
                                    v-for="candidate in roleCandidateMap.butler"
                                    :key="candidate.staff_id"
                                    :label="`${candidate.name}｜${candidate.package_name}｜¥${formatAmount(candidate.price)}`"
                                    :value="candidate.staff_id"
                                />
                            </el-select>
                            <div class="offline-role-card__desc text-gray-400">
                                {{ selectedRoleCandidateMap.butler?.package_description || '系统会按地区、档期和角色关系筛选可协作人员。' }}
                            </div>
                        </div>
                        <div class="offline-role-card">
                            <div class="offline-role-card__title">督导协作</div>
                            <el-select
                                v-model="offlineForm.director_staff_id"
                                filterable
                                clearable
                                :disabled="packageIncludesDirector"
                                :placeholder="packageIncludesDirector ? '当前主套餐已含督导' : '不需要可留空'"
                                class="w-full"
                                @change="(value: number | undefined) => handleRoleCandidateChange('director', value)"
                            >
                                <el-option
                                    v-for="candidate in roleCandidateMap.director"
                                    :key="candidate.staff_id"
                                    :label="`${candidate.name}｜${candidate.package_name}｜¥${formatAmount(candidate.price)}`"
                                    :value="candidate.staff_id"
                                />
                            </el-select>
                            <div class="offline-role-card__desc text-gray-400">
                                {{ selectedRoleCandidateMap.director?.package_description || '系统会按地区、档期和角色关系筛选可协作人员。' }}
                            </div>
                        </div>
                    </div>
                </div>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">结算预估</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item v-if="!isFixedMainStaff" label="优惠金额">
                            <el-input-number v-model="offlineForm.discount_amount" :min="0" :precision="2" class="w-full" />
                        </el-form-item>
                        <el-form-item label="管理备注">
                            <el-input v-model="offlineForm.admin_remark" type="textarea" :rows="3" placeholder="请输入备注" />
                        </el-form-item>
                    </div>
                    <template v-if="offlineForm.payment_entry_mode === 'offline_voucher'">
                        <el-form-item label="同时提交收款凭证">
                            <el-switch v-model="inlineReceipt.enabled" />
                        </el-form-item>
                        <div v-if="inlineReceipt.enabled" class="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <el-form-item v-if="Number(estimate.deposit_amount || 0) > 0" label="收款阶段">
                                <el-radio-group v-model="inlineReceipt.pay_type">
                                    <el-radio-button :value="1">定金（¥{{ formatAmount(estimate.deposit_amount) }}）</el-radio-button>
                                    <el-radio-button :value="3">全款（¥{{ formatAmount(estimate.pay_amount) }}）</el-radio-button>
                                </el-radio-group>
                            </el-form-item>
                            <el-form-item label="收款归属">
                                <el-radio-group v-model="inlineReceipt.collection_owner">
                                    <el-radio-button :value="2">服务人员代收</el-radio-button>
                                    <el-radio-button :value="1">平台收款</el-radio-button>
                                </el-radio-group>
                            </el-form-item>
                        </div>
                        <el-form-item v-if="inlineReceipt.enabled" label="收款凭证" required>
                            <material-picker v-model="inlineReceipt.voucher" :limit="1" />
                        </el-form-item>
                    </template>
                    <div class="offline-summary-panel">
                        <div class="offline-amount-grid">
                            <div class="offline-amount-card">
                                <span>主服务</span>
                                <strong>¥{{ formatAmount(estimate.main_amount) }}</strong>
                            </div>
                            <div class="offline-amount-card">
                                <span>协作服务</span>
                                <strong>¥{{ formatAmount(estimate.related_amount) }}</strong>
                            </div>
                            <div class="offline-amount-card">
                                <span>附加项</span>
                                <strong>¥{{ formatAmount(estimate.addon_amount) }}</strong>
                            </div>
                            <div class="offline-amount-card offline-amount-card--primary">
                                <span>{{ primaryAmountLabel }}</span>
                                <strong>¥{{ formatAmount(estimate.pay_amount) }}</strong>
                            </div>
                        </div>
                        <div class="offline-entry-summary">
                            <span>合计：¥{{ formatAmount(estimate.total_amount) }}</span>
                            <span>优惠：¥{{ formatAmount(estimate.discount_amount) }}</span>
                            <span v-if="Number(estimate.deposit_amount || 0) > 0">定金：¥{{ formatAmount(estimate.deposit_amount) }}</span>
                            <span v-if="Number(estimate.deposit_amount || 0) > 0">尾款：¥{{ formatAmount(estimate.balance_amount) }}</span>
                            <span>支付模式：{{ estimate.payment_mode_desc || entryMeta.tagText }}</span>
                            <span v-if="estimate.deposit_remark">{{ estimate.deposit_remark }}</span>
                        </div>
                    </div>
                </div>
            </el-form>

            <el-form
                v-else
                ref="commercialFormRef"
                :model="commercialForm"
                :rules="commercialRules"
                label-width="110px"
                class="offline-order-form"
            >
                <div class="offline-section-card">
                    <div class="offline-section-card__title">商单信息</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item label="商单名称" prop="commercial_title" class="md:col-span-2">
                            <el-input v-model="commercialForm.commercial_title" placeholder="如：某品牌开业庆典主持" />
                        </el-form-item>
                        <el-form-item label="服务人员" prop="staff_id">
                            <el-input v-if="isFixedMainStaff" :model-value="fixedMainStaffName" disabled />
                            <el-select v-else v-model="commercialForm.staff_id" filterable placeholder="请选择服务人员" class="w-full">
                                <el-option v-for="item in staffOptions" :key="item.id" :label="item.name" :value="item.id" />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="服务日期" prop="service_date">
                            <el-date-picker
                                v-model="commercialForm.service_date"
                                type="date"
                                value-format="YYYY-MM-DD"
                                placeholder="选择服务日期"
                                class="w-full"
                            />
                        </el-form-item>
                        <el-form-item label="服务城市">
                            <el-select
                                v-model="commercialForm.city_code"
                                filterable
                                clearable
                                placeholder="选填"
                                class="w-full"
                                @change="handleCommercialCityChange"
                            >
                                <el-option
                                    v-for="item in cityOptions"
                                    :key="item.city_code"
                                    :label="item.city_name"
                                    :value="item.city_code"
                                />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="服务区县">
                            <el-select
                                v-model="commercialForm.district_code"
                                filterable
                                clearable
                                placeholder="选填"
                                class="w-full"
                                :disabled="!commercialForm.city_code"
                            >
                                <el-option
                                    v-for="item in commercialDistrictOptions"
                                    :key="item.district_code"
                                    :label="item.district_name"
                                    :value="item.district_code"
                                />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="服务地址" class="md:col-span-2">
                            <el-input v-model="commercialForm.service_address" placeholder="选填" />
                        </el-form-item>
                        <el-form-item label="合作方联系人" prop="contact_name">
                            <el-input v-model="commercialForm.contact_name" placeholder="请输入合作方联系人" />
                        </el-form-item>
                        <el-form-item label="联系电话" prop="contact_mobile">
                            <el-input v-model="commercialForm.contact_mobile" placeholder="请输入联系电话" />
                        </el-form-item>
                    </div>
                </div>

                <div class="offline-section-card">
                    <div class="offline-section-card__title">款项与收款</div>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <el-form-item label="商单金额" prop="pay_amount" required>
                            <el-input-number
                                v-model="commercialForm.pay_amount"
                                :min="0.01"
                                :precision="2"
                                class="w-full"
                            />
                        </el-form-item>
                        <el-form-item label="管理备注" class="md:col-span-2">
                            <el-input
                                v-model="commercialForm.admin_remark"
                                type="textarea"
                                :rows="3"
                                placeholder="选填"
                            />
                        </el-form-item>
                        <el-form-item label="同时提交收款凭证" class="md:col-span-2">
                            <el-switch v-model="commercialReceipt.enabled" />
                        </el-form-item>
                        <el-form-item v-if="commercialReceipt.enabled" label="收款归属">
                            <el-radio-group v-model="commercialReceipt.collection_owner">
                                <el-radio-button :value="2">服务人员代收</el-radio-button>
                                <el-radio-button :value="1">平台收款</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <el-form-item v-if="commercialReceipt.enabled" label="收款凭证" required>
                            <material-picker v-model="commercialReceipt.voucher" :limit="1" />
                        </el-form-item>
                    </div>
                </div>
            </el-form>
        </div>
        <template #footer>
            <div class="offline-order-drawer__footer">
                <el-button @click="drawerVisible = false">取消</el-button>
                <el-button type="primary" :loading="submitting" @click="submit">{{ submitText }}</el-button>
            </div>
        </template>
    </el-drawer>
</template>

<script lang="ts" setup>
import { formatMoney } from '@shared/utils/format'
import type { FormInstance, FormRules } from 'element-plus'
import { computed, reactive, ref, watch } from 'vue'

import { getOrderCustomerOptions } from '@/api/consumer'
import { regionDistrictOptions, regionEnabledCityOptions } from '@/api/service'
import feedback from '@/utils/feedback'

type RoleKey = 'butler' | 'director'
type PaymentEntryMode = 'online_pending' | 'offline_voucher'
type EntryType = 'normal' | 'commercial'
type ApiFn = (params?: any) => Promise<any>

const props = withDefaults(defineProps<{
    modelValue: boolean
    waitlist?: { id: number; user_id: number; customer_name: string; customer_phone: string;
        staff_id: number; package_id: number; schedule_date: string }
    addOffline: ApiFn
    estimateOffline: ApiFn
    offlineMainPackages: ApiFn
    offlineRoleCandidates: ApiFn
    getAddonConfig: ApiFn
    loadStaffOptions?: ApiFn
    fixedMainStaff?: { id: number; name: string } | null
    addCommercial?: ApiFn
    initialEntryType?: EntryType
}>(), {
    fixedMainStaff: null,
    initialEntryType: 'normal'
})

const emit = defineEmits<{
    (event: 'update:modelValue', value: boolean): void
    (event: 'created'): void
}>()

const paymentEntryMetaMap: Record<
    PaymentEntryMode,
    {
        tagText: string
        tagType: 'primary' | 'warning' | 'success'
        submitText: string
        amountLabel: string
        successText: string
        channelText: string
    }
> = {
    online_pending: {
        tagText: '待线上支付',
        tagType: 'primary',
        submitText: '创建待线上支付订单',
        amountLabel: '待线上支付',
        successText: '后台订单已创建，待用户线上支付',
        channelText: '线上支付'
    },
    offline_voucher: {
        tagText: '待上传线下凭证',
        tagType: 'warning',
        submitText: '创建待凭证订单',
        amountLabel: '待线下支付',
        successText: '后台订单已创建，待上传线下凭证',
        channelText: '线下支付'
    }
}

const drawerVisible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})
const isFixedMainStaff = computed(() => Number(props.fixedMainStaff?.id || 0) > 0)
const fixedMainStaffName = computed(() => props.fixedMainStaff?.name || '当前服务人员')
const canUseCommercial = computed(() => !!props.addCommercial)
const entryType = ref<EntryType>('normal')
const entryMeta = computed(() => paymentEntryMetaMap[offlineForm.payment_entry_mode])
const drawerTitle = computed(() => {
    if (entryType.value === 'commercial') return '录入商单'
    return isFixedMainStaff.value ? '线下建单' : '后台建单'
})
const statusMeta = computed<{ tagText: string; tagType: 'primary' | 'warning' | 'success' }>(() => {
    if (entryType.value === 'commercial') {
        return { tagText: '商单 · 待线下收款', tagType: 'warning' }
    }
    return offlineForm.payment_entry_mode === 'online_pending'
        ? { tagText: '待线上支付', tagType: 'primary' }
        : { tagText: '待上传线下凭证', tagType: 'warning' }
})
const submitText = computed(() => (entryType.value === 'commercial' ? '录入商单' : entryMeta.value.submitText))
const primaryAmountLabel = computed(() => entryMeta.value.amountLabel)

const userLoading = ref(false)
const userOptions = ref<any[]>([])
const staffOptions = ref<any[]>([])
const cityOptions = ref<any[]>([])
const districtOptions = ref<any[]>([])
const commercialDistrictOptions = ref<any[]>([])
const packageOptions = ref<any[]>([])
const addonOptions = ref<any[]>([])
const roleCandidateMap = reactive<Record<RoleKey, any[]>>({
    butler: [],
    director: []
})
const submitting = ref(false)
const formRef = ref<FormInstance>()
const commercialFormRef = ref<FormInstance>()
const estimate = reactive({
    quote_hash: '',
    main_amount: 0,
    related_amount: 0,
    addon_amount: 0,
    total_amount: 0,
    discount_amount: 0,
    pay_amount: 0,
    payment_mode_desc: '待线上支付',
    payment_entry_mode: 'online_pending',
    payment_entry_mode_desc: '待线上支付',
    payment_channel: 1,
    payment_channel_desc: '线上支付',
    deposit_amount: 0,
    balance_amount: 0,
    deposit_remark: ''
})
const offlineForm = reactive({
    payment_entry_mode: 'online_pending' as PaymentEntryMode,
    bind_mode: 'user',
    user_id: undefined as number | undefined,
    contact_name: '',
    contact_mobile: '',
    service_date: '',
    province_code: '',
    province_name: '',
    city_code: '',
    city_name: '',
    district_code: '',
    district_name: '',
    service_address: '',
    main_staff_id: undefined as number | undefined,
    main_package_id: undefined as number | undefined,
    addon_ids: [] as number[],
    butler_staff_id: undefined as number | undefined,
    butler_package_id: undefined as number | undefined,
    director_staff_id: undefined as number | undefined,
    director_package_id: undefined as number | undefined,
    discount_amount: 0,
    admin_remark: ''
})
const commercialForm = reactive({
    commercial_title: '',
    staff_id: undefined as number | undefined,
    service_date: '',
    city_code: '',
    district_code: '',
    service_address: '',
    contact_name: '',
    contact_mobile: '',
    pay_amount: 0,
    admin_remark: ''
})
const inlineReceipt = reactive({
    enabled: false,
    pay_type: 3,
    collection_owner: 1 as 1 | 2,
    voucher: ''
})
const commercialReceipt = reactive({
    enabled: false,
    collection_owner: 1 as 1 | 2,
    voucher: ''
})

const offlineRules = reactive<FormRules>({
    bind_mode: [{ required: true, message: '请选择客户类型', trigger: 'change' }],
    user_id: [{
        validator: (_rule, value, callback) => {
            if (offlineForm.bind_mode === 'user' && !value) {
                callback(new Error('请选择平台用户'))
                return
            }
            callback()
        },
        trigger: 'change'
    }],
    contact_name: [{ required: true, message: '请输入联系人', trigger: 'blur' }],
    contact_mobile: [{ required: true, message: '请输入联系电话', trigger: 'blur' }],
    service_date: [{ required: true, message: '请选择服务日期', trigger: 'change' }],
    city_code: [{ required: true, message: '请选择服务城市', trigger: 'change' }],
    district_code: [{ required: true, message: '请选择服务区县', trigger: 'change' }],
    main_staff_id: [{ required: true, message: '请选择主服务人员', trigger: 'change' }],
    main_package_id: [{ required: true, message: '请选择主套餐', trigger: 'change' }]
})
const commercialRules = reactive<FormRules>({
    commercial_title: [{ required: true, message: '请输入商单名称', trigger: 'blur' }],
    staff_id: [{ required: true, message: '请选择服务人员', trigger: 'change' }],
    service_date: [{ required: true, message: '请选择服务日期', trigger: 'change' }],
    contact_name: [{ required: true, message: '请输入合作方联系人', trigger: 'blur' }],
    contact_mobile: [{ required: true, message: '请输入联系电话', trigger: 'blur' }],
    pay_amount: [{
        validator: (_rule, value, callback) => {
            if (!(Number(value) > 0)) {
                callback(new Error('请输入商单金额'))
                return
            }
            callback()
        },
        trigger: 'change'
    }]
})

const offlineStep = computed(() => {
    if (!offlineForm.contact_name || !offlineForm.contact_mobile || (offlineForm.bind_mode === 'user' && !offlineForm.user_id)) {
        return 0
    }
    if (!offlineForm.service_date || !offlineForm.city_code || !offlineForm.district_code) {
        return 1
    }
    if (!offlineForm.main_staff_id || !offlineForm.main_package_id) {
        return 2
    }
    return 3
})
const selectedMainPackage = computed(() =>
    packageOptions.value.find((item) => Number(item.id) === Number(offlineForm.main_package_id || 0)) || null
)
const selectedRoleCandidateMap = computed<Record<RoleKey, any | null>>(() => ({
    butler: roleCandidateMap.butler.find((item) => Number(item.staff_id) === Number(offlineForm.butler_staff_id || 0)) || null,
    director: roleCandidateMap.director.find((item) => Number(item.staff_id) === Number(offlineForm.director_staff_id || 0)) || null
}))
const packageIncludesButler = computed(() => Number(selectedMainPackage.value?.include_butler || 0) === 1)
const packageIncludesDirector = computed(() => Number(selectedMainPackage.value?.include_director || 0) === 1)

const formatAmount = (value: number | string | undefined) => formatMoney(value)

const resetEstimate = () => {
    Object.assign(estimate, {
        quote_hash: '',
        main_amount: 0,
        related_amount: 0,
        addon_amount: 0,
        total_amount: 0,
        discount_amount: isFixedMainStaff.value ? 0 : Number(offlineForm.discount_amount || 0),
        pay_amount: 0,
        payment_mode_desc: entryMeta.value.tagText,
        payment_entry_mode: offlineForm.payment_entry_mode,
        payment_entry_mode_desc: entryMeta.value.tagText,
        payment_channel: offlineForm.payment_entry_mode === 'online_pending' ? 1 : 2,
        payment_channel_desc: entryMeta.value.channelText,
        deposit_amount: 0,
        balance_amount: 0,
        deposit_remark: ''
    })
}

const resetForm = () => {
    offlineForm.payment_entry_mode = 'online_pending'
    offlineForm.bind_mode = 'user'
    offlineForm.user_id = undefined
    offlineForm.contact_name = ''
    offlineForm.contact_mobile = ''
    offlineForm.service_date = ''
    offlineForm.province_code = ''
    offlineForm.province_name = ''
    offlineForm.city_code = ''
    offlineForm.city_name = ''
    offlineForm.district_code = ''
    offlineForm.district_name = ''
    offlineForm.service_address = ''
    offlineForm.main_staff_id = isFixedMainStaff.value ? Number(props.fixedMainStaff?.id || 0) : undefined
    offlineForm.main_package_id = undefined
    offlineForm.addon_ids = []
    offlineForm.butler_staff_id = undefined
    offlineForm.butler_package_id = undefined
    offlineForm.director_staff_id = undefined
    offlineForm.director_package_id = undefined
    offlineForm.discount_amount = 0
    offlineForm.admin_remark = ''
    inlineReceipt.enabled = false
    inlineReceipt.pay_type = 3
    inlineReceipt.collection_owner = isFixedMainStaff.value ? 2 : 1
    inlineReceipt.voucher = ''
    userOptions.value = []
    packageOptions.value = []
    addonOptions.value = []
    districtOptions.value = []
    roleCandidateMap.butler = []
    roleCandidateMap.director = []
    resetEstimate()
    formRef.value?.clearValidate()
}

const resetCommercialForm = () => {
    commercialForm.commercial_title = ''
    commercialForm.staff_id = isFixedMainStaff.value ? Number(props.fixedMainStaff?.id || 0) || undefined : undefined
    commercialForm.service_date = ''
    commercialForm.city_code = ''
    commercialForm.district_code = ''
    commercialForm.service_address = ''
    commercialForm.contact_name = ''
    commercialForm.contact_mobile = ''
    commercialForm.pay_amount = 0
    commercialForm.admin_remark = ''
    commercialReceipt.enabled = false
    commercialReceipt.collection_owner = isFixedMainStaff.value ? 2 : 1
    commercialReceipt.voucher = ''
    commercialDistrictOptions.value = []
    commercialFormRef.value?.clearValidate()
}

const loadStaffList = async () => {
    if (isFixedMainStaff.value) {
        staffOptions.value = props.fixedMainStaff ? [{ id: props.fixedMainStaff.id, name: props.fixedMainStaff.name }] : []
        offlineForm.main_staff_id = Number(props.fixedMainStaff?.id || 0) || undefined
        return
    }
    if (!props.loadStaffOptions) {
        staffOptions.value = []
        return
    }
    const list = await props.loadStaffOptions({})
    staffOptions.value = Array.isArray(list) ? list : []
}

const loadCityOptions = async () => {
    const list = await regionEnabledCityOptions()
    cityOptions.value = Array.isArray(list) ? list : []
}

const loadDistrictOptions = async (cityCode: string) => {
    if (!cityCode) {
        districtOptions.value = []
        return
    }
    const list = await regionDistrictOptions({ city_code: cityCode })
    districtOptions.value = Array.isArray(list) ? list : []
}

const buildUserOptionLabel = (user: any) => {
    const name = user.nickname || user.real_name || user.account || `用户${user.id}`
    const mobile = user.mobile || user.account || '-'
    return `${name}（${mobile} / ID:${user.id}）`
}

const toUserOptions = (list: any[]) =>
    list
        .filter((item) => item && item.id)
        .map((item) => ({
            id: Number(item.id),
            nickname: item.nickname || item.real_name || item.account || '',
            mobile: item.mobile || '',
            label: buildUserOptionLabel(item),
            raw: item
        }))

const remoteUserSearch = async (keyword: string) => {
    const value = keyword.trim()
    if (!/^1[3-9]\d{9}$/.test(value)) {
        userOptions.value = []
        return
    }
    userLoading.value = true
    try {
        const res = await getOrderCustomerOptions({ keyword: value })
        const lists = res?.lists ?? res?.data?.lists ?? res?.data ?? res ?? []
        userOptions.value = Array.isArray(lists) ? toUserOptions(lists) : []
    } catch (error) {
        userOptions.value = []
    } finally {
        userLoading.value = false
    }
}

const handleUserChange = (value: number) => {
    const selected = userOptions.value.find((item) => Number(item.id) === Number(value || 0))
    if (!selected) return
    const selectedUser = selected.raw || selected
    offlineForm.contact_name = selectedUser.nickname || selectedUser.real_name || selectedUser.account || offlineForm.contact_name
    offlineForm.contact_mobile = selectedUser.mobile || offlineForm.contact_mobile
}

const clearRoleSelection = (roleKey: RoleKey) => {
    if (roleKey === 'butler') {
        offlineForm.butler_staff_id = undefined
        offlineForm.butler_package_id = undefined
        return
    }
    offlineForm.director_staff_id = undefined
    offlineForm.director_package_id = undefined
}

const buildPayload = () => {
    const payload: Record<string, any> = {
        payment_entry_mode: offlineForm.payment_entry_mode,
        bind_mode: offlineForm.bind_mode,
        user_id: Number(offlineForm.user_id || 0),
        contact_name: offlineForm.contact_name,
        contact_mobile: offlineForm.contact_mobile,
        service_date: offlineForm.service_date,
        province_code: offlineForm.province_code,
        province_name: offlineForm.province_name,
        city_code: offlineForm.city_code,
        city_name: offlineForm.city_name,
        district_code: offlineForm.district_code,
        district_name: offlineForm.district_name,
        service_address: offlineForm.service_address,
        main_staff_id: Number(offlineForm.main_staff_id || 0),
        main_package_id: Number(offlineForm.main_package_id || 0),
        addon_ids: offlineForm.addon_ids.map((id) => Number(id)),
        butler_staff_id: isFixedMainStaff.value ? 0 : Number(offlineForm.butler_staff_id || 0),
        butler_package_id: isFixedMainStaff.value ? 0 : Number(offlineForm.butler_package_id || 0),
        director_staff_id: isFixedMainStaff.value ? 0 : Number(offlineForm.director_staff_id || 0),
        director_package_id: isFixedMainStaff.value ? 0 : Number(offlineForm.director_package_id || 0),
        discount_amount: isFixedMainStaff.value ? 0 : Number(offlineForm.discount_amount || 0),
        admin_remark: offlineForm.admin_remark
    }
    if (props.waitlist) {
        payload.waitlist_id = props.waitlist.id
        if (estimate.quote_hash) payload.quote_hash = estimate.quote_hash
    }
    if (offlineForm.payment_entry_mode === 'offline_voucher' && inlineReceipt.enabled) {
        payload.receipt = {
            pay_type: Number(inlineReceipt.pay_type || 3),
            collection_owner: Number(inlineReceipt.collection_owner || 1),
            voucher: inlineReceipt.voucher
        }
    }
    return payload
}

const buildCommercialPayload = () => {
    const selectedCity = cityOptions.value.find((item) => item.city_code === commercialForm.city_code)
    const selectedDistrict = commercialDistrictOptions.value.find(
        (item) => item.district_code === commercialForm.district_code
    )
    const payload: Record<string, any> = {
        commercial_title: commercialForm.commercial_title.trim(),
        staff_id: Number(commercialForm.staff_id || 0),
        service_date: commercialForm.service_date,
        province_code: selectedCity?.province_code || '',
        province_name: selectedCity?.province_name || '',
        city_code: commercialForm.city_code,
        city_name: selectedCity?.city_name || '',
        district_code: commercialForm.district_code,
        district_name: selectedDistrict?.district_name || '',
        service_address: commercialForm.service_address,
        contact_name: commercialForm.contact_name,
        contact_mobile: commercialForm.contact_mobile,
        pay_amount: Number(commercialForm.pay_amount || 0),
        commercial_pay_mode: 'pending',
        admin_remark: commercialForm.admin_remark
    }
    if (commercialReceipt.enabled) {
        payload.receipt = {
            collection_owner: Number(commercialReceipt.collection_owner || 1),
            voucher: commercialReceipt.voucher
        }
    }
    return payload
}

const canLoadPackages = () =>
    !!offlineForm.main_staff_id && !!offlineForm.service_date && !!offlineForm.city_code && !!offlineForm.district_code

const loadPackageOptions = async () => {
    if (!canLoadPackages()) {
        packageOptions.value = []
        offlineForm.main_package_id = undefined
        return
    }
    const list = await props.offlineMainPackages(buildPayload())
    packageOptions.value = Array.isArray(list) ? list : []
    if (props.waitlist?.package_id) {
        offlineForm.main_package_id = Number(props.waitlist.package_id)
    }
    if (!packageOptions.value.some((item) => Number(item.id) === Number(offlineForm.main_package_id || 0))) {
        offlineForm.main_package_id = undefined
        if (props.waitlist?.package_id) feedback.msgError('所选区域的候补套餐已不可用，请核对报价和档期')
    }
}

const loadAddonOptions = async () => {
    if (!offlineForm.main_staff_id || !offlineForm.main_package_id) {
        addonOptions.value = []
        offlineForm.addon_ids = []
        return
    }
    const list = await props.getAddonConfig({
        staff_id: Number(offlineForm.main_staff_id || 0),
        package_id: Number(offlineForm.main_package_id || 0)
    })
    addonOptions.value = Array.isArray(list) ? list : []
    const validIds = new Set(addonOptions.value.map((item: any) => Number(item.id)))
    offlineForm.addon_ids = offlineForm.addon_ids.filter((id) => validIds.has(Number(id)))
}

const loadRoleCandidates = async (roleKey: RoleKey) => {
    if (isFixedMainStaff.value) {
        roleCandidateMap[roleKey] = []
        clearRoleSelection(roleKey)
        return
    }
    if (!canLoadPackages()) {
        roleCandidateMap[roleKey] = []
        clearRoleSelection(roleKey)
        return
    }
    const list = await props.offlineRoleCandidates({ ...buildPayload(), role_key: roleKey })
    roleCandidateMap[roleKey] = Array.isArray(list) ? list : []
    const selectedStaffId = roleKey === 'butler' ? offlineForm.butler_staff_id : offlineForm.director_staff_id
    const selected = roleCandidateMap[roleKey].find((item) => Number(item.staff_id) === Number(selectedStaffId || 0))
    if (!selected) {
        clearRoleSelection(roleKey)
    }
}

let quoteVersion = 0
const refreshEstimate = async () => {
    if (!drawerVisible.value) return
    const version = ++quoteVersion
    estimate.quote_hash = ''
    if (!offlineForm.main_package_id || !canLoadPackages()) {
        resetEstimate()
        return
    }
    const data = await props.estimateOffline(buildPayload())
    if (version !== quoteVersion) return
    Object.assign(estimate, data || {})
}

const refreshContextOptions = async () => {
    await Promise.all([loadPackageOptions(), loadRoleCandidates('butler'), loadRoleCandidates('director')])
}

const handleCityChange = async (cityCode: string) => {
    const selectedCity = cityOptions.value.find((item) => item.city_code === cityCode)
    offlineForm.city_name = selectedCity?.city_name || ''
    offlineForm.province_code = selectedCity?.province_code || ''
    offlineForm.province_name = selectedCity?.province_name || ''
    offlineForm.district_code = ''
    offlineForm.district_name = ''
    offlineForm.main_package_id = undefined
    clearRoleSelection('butler')
    clearRoleSelection('director')
    await loadDistrictOptions(cityCode)
}

const handleDistrictChange = () => {
    const selectedDistrict = districtOptions.value.find((item) => item.district_code === offlineForm.district_code)
    offlineForm.district_name = selectedDistrict?.district_name || ''
    offlineForm.main_package_id = undefined
    clearRoleSelection('butler')
    clearRoleSelection('director')
}

const handleCommercialCityChange = async (cityCode: string) => {
    commercialForm.district_code = ''
    commercialDistrictOptions.value = []
    if (!cityCode) return
    const list = await regionDistrictOptions({ city_code: cityCode })
    commercialDistrictOptions.value = Array.isArray(list) ? list : []
}

const handleMainStaffChange = async () => {
    if (isFixedMainStaff.value) {
        offlineForm.main_staff_id = Number(props.fixedMainStaff?.id || 0) || undefined
    }
    offlineForm.main_package_id = undefined
    offlineForm.addon_ids = []
    clearRoleSelection('butler')
    clearRoleSelection('director')
    await Promise.all([loadAddonOptions(), refreshContextOptions()])
}

const handleRoleCandidateChange = (roleKey: RoleKey, value: number | undefined) => {
    const selected = roleCandidateMap[roleKey].find((item) => Number(item.staff_id) === Number(value || 0))
    if (roleKey === 'butler') {
        offlineForm.butler_package_id = selected ? Number(selected.package_id || 0) : undefined
        return
    }
    offlineForm.director_package_id = selected ? Number(selected.package_id || 0) : undefined
}

const submitOfflineOrder = async () => {
    await formRef.value?.validate()
    if (submitting.value) return
    const candidate = props.waitlist
    if (candidate && Number(offlineForm.user_id) !== Number(candidate.user_id)) {
        feedback.msgError('请用完整手机号查询并选择本次候补客户')
        return
    }
    if (candidate && !estimate.quote_hash) {
        feedback.msgError('请重新核价后确认金额')
        await refreshEstimate()
        return
    }
    if (offlineForm.payment_entry_mode === 'offline_voucher' && inlineReceipt.enabled && !inlineReceipt.voucher) {
        feedback.msgError('请上传收款凭证')
        return
    }
    submitting.value = true
    try {
        const result = await props.addOffline(buildPayload())
        feedback.msgSuccess(candidate ? '已创建订单 ' + result.order_sn : entryMeta.value.successText)
        drawerVisible.value = false
        emit('created')
    } catch (error) {
        if (candidate) await refreshEstimate()
        throw error
    } finally {
        submitting.value = false
    }
}

const submitCommercialOrder = async () => {
    if (!props.addCommercial) return
    await commercialFormRef.value?.validate()
    if (commercialReceipt.enabled && !commercialReceipt.voucher) {
        feedback.msgError('请上传收款凭证')
        return
    }
    submitting.value = true
    try {
        await props.addCommercial(buildCommercialPayload())
        feedback.msgSuccess('商单已登记，待线下收款')
        drawerVisible.value = false
        emit('created')
    } finally {
        submitting.value = false
    }
}

const submit = async () => {
    if (entryType.value === 'commercial') {
        await submitCommercialOrder()
        return
    }
    await submitOfflineOrder()
}

watch(drawerVisible, async (visible) => {
    if (!visible) return
    entryType.value = canUseCommercial.value && props.initialEntryType === 'commercial' ? 'commercial' : 'normal'
    resetForm()
    resetCommercialForm()
    await Promise.all([loadStaffList(), loadCityOptions()])
    const candidate = props.waitlist
    if (!candidate || !drawerVisible.value) return
    offlineForm.main_staff_id = Number(candidate.staff_id)
    offlineForm.service_date = candidate.schedule_date
    offlineForm.contact_name = candidate.customer_name || ''
    offlineForm.contact_mobile = candidate.customer_phone || ''
    await remoteUserSearch(offlineForm.contact_mobile)
    if (candidate.id === props.waitlist?.id && userOptions.value.some(user => user.id === Number(candidate.user_id))) {
        offlineForm.user_id = Number(candidate.user_id)
    }
})

watch(() => props.fixedMainStaff?.id, (id) => {
    if (drawerVisible.value && isFixedMainStaff.value) {
        offlineForm.main_staff_id = Number(id || 0) || undefined
        commercialForm.staff_id = Number(id || 0) || undefined
    }
})

watch(() => offlineForm.payment_entry_mode, () => {
    if (drawerVisible.value) {
        refreshEstimate()
    }
})

watch(packageIncludesButler, (included) => {
    if (included) clearRoleSelection('butler')
})

watch(packageIncludesDirector, (included) => {
    if (included) clearRoleSelection('director')
})

watch(() => Number(estimate.deposit_amount || 0), (deposit) => {
    if (deposit <= 0) {
        inlineReceipt.pay_type = 3
    }
})

watch(entryType, async (value) => {
    if (!drawerVisible.value) return
    if (value === 'commercial') {
        commercialFormRef.value?.clearValidate()
        return
    }
    await refreshEstimate()
})

watch(() => offlineForm.bind_mode, (mode) => {
    offlineForm.payment_entry_mode = mode === 'user' ? 'online_pending' : 'offline_voucher'
    if (mode === 'temp') {
        offlineForm.user_id = undefined
    }
})

watch(() => JSON.stringify({
    service_date: offlineForm.service_date,
    city_code: offlineForm.city_code,
    district_code: offlineForm.district_code
}), async () => {
    if (!drawerVisible.value || !offlineForm.main_staff_id) return
    offlineForm.main_package_id = undefined
    clearRoleSelection('butler')
    clearRoleSelection('director')
    await refreshContextOptions()
})

watch(() => offlineForm.main_package_id, async () => {
    await loadAddonOptions()
})

watch(() => JSON.stringify({
    main_package_id: offlineForm.main_package_id,
    addon_ids: offlineForm.addon_ids,
    butler_staff_id: offlineForm.butler_staff_id,
    butler_package_id: offlineForm.butler_package_id,
    director_staff_id: offlineForm.director_staff_id,
    director_package_id: offlineForm.director_package_id,
    discount_amount: offlineForm.discount_amount,
    bind_mode: offlineForm.bind_mode,
    user_id: offlineForm.user_id
}), async () => {
    await refreshEstimate()
})
</script>

<style scoped>
.offline-order-drawer__header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}

.offline-order-drawer__body {
    padding-right: 4px;
}

.offline-entry-switch {
    margin-bottom: 16px;
}

.offline-section-card {
    border: 1px solid var(--el-border-color-light);
    border-radius: 16px;
    padding: 18px 18px 8px;
    background: linear-gradient(180deg, #fff8fb 0%, #ffffff 100%);
}

.offline-section-card + .offline-section-card {
    margin-top: 16px;
}

.offline-section-card__title {
    margin-bottom: 16px;
    font-size: 15px;
    font-weight: 600;
    color: #7a284d;
}

.offline-summary-panel {
    border-radius: 12px;
    background: #fff4f8;
    padding: 12px 14px;
    line-height: 1.8;
}

.offline-addon-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 10px 16px;
    width: 100%;
}

.offline-role-card {
    border: 1px solid #f4d3df;
    border-radius: 14px;
    padding: 14px;
    background: #fff;
}

.offline-role-card__title {
    margin-bottom: 10px;
    font-size: 14px;
    font-weight: 600;
}

.offline-role-card__desc {
    margin-top: 8px;
    font-size: 12px;
    line-height: 1.6;
}

.offline-amount-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
}

.offline-amount-card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 14px;
    border-radius: 14px;
    background: #fff7f9;
    border: 1px solid #f4d3df;
}

.offline-amount-card--primary {
    background: linear-gradient(135deg, #ca8a04 0%, #db2777 100%);
    color: #fff;
    border-color: transparent;
}

.offline-entry-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 14px;
    font-size: 12px;
    line-height: 1.7;
    color: #6b7280;
}

.offline-order-drawer__footer {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
}
</style>
