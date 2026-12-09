<template>
    <el-dialog v-model="dialogVisible" title="编辑未支付订单" width="560px" destroy-on-close>
        <el-form :model="formData" label-width="100px">
            <el-form-item label="订单编号">
                <span>{{ orderData?.order_sn || '-' }}</span>
            </el-form-item>
            <el-form-item v-if="showPackageSelect" label="服务套餐">
                <el-select
                    v-model="formData.package_id"
                    filterable
                    clearable
                    placeholder="请选择服务套餐"
                    class="w-full"
                    @change="handlePackageChange"
                >
                    <el-option
                        v-for="item in packageOptions"
                        :key="item.id"
                        :label="`${item.name}｜¥${formatAmount(item.price)}`"
                        :value="item.id"
                        :disabled="item.disabled"
                    />
                </el-select>
            </el-form-item>
            <el-form-item label="应付金额" required>
                <el-input-number v-model="formData.pay_amount" :min="0.01" :precision="2" class="w-full" />
            </el-form-item>
            <el-form-item label="联系人">
                <el-input v-model="formData.contact_name" placeholder="请输入联系人" />
            </el-form-item>
            <el-form-item label="联系电话">
                <el-input v-model="formData.contact_mobile" placeholder="请输入联系电话" />
            </el-form-item>
            <el-form-item label="服务地址">
                <el-input v-model="formData.service_address" placeholder="请输入服务地址" />
            </el-form-item>
            <el-form-item label="管理备注">
                <el-input v-model="formData.admin_remark" type="textarea" :rows="3" placeholder="请输入备注" />
            </el-form-item>
        </el-form>
        <template #footer>
            <el-button @click="dialogVisible = false">取消</el-button>
            <el-button type="primary" :loading="submitting" @click="handleSubmit">保存</el-button>
        </template>
    </el-dialog>
</template>

<script lang="ts" setup>
import { formatMoney } from '@shared/utils/format'
import { computed, reactive, ref, watch } from 'vue'

import { orderEdit } from '@/api/order'
import { packageLists } from '@/api/service'
import feedback from '@/utils/feedback'

const props = defineProps<{
    modelValue: boolean
    orderData: {
        id: number
        order_sn: string
        is_commercial?: number
        main_staff_id?: number
        main_package_id?: number
        main_package_name?: string
        pay_amount?: number | string
        contact_name?: string
        contact_mobile?: string
        service_address?: string
        admin_remark?: string
    } | null
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', val: boolean): void
    (e: 'success'): void
}>()

const dialogVisible = computed({
    get: () => props.modelValue,
    set: (val) => emit('update:modelValue', val)
})

const formData = reactive({
    package_id: undefined as number | undefined,
    pay_amount: 0,
    contact_name: '',
    contact_mobile: '',
    service_address: '',
    admin_remark: ''
})

const packageOptions = ref<Array<{ id: number; name: string; price: number; disabled?: boolean }>>([])
const submitting = ref(false)
let originalPackageId = 0

const isCommercial = computed(() => Number(props.orderData?.is_commercial || 0) === 1)
const showPackageSelect = computed(() => !isCommercial.value && packageOptions.value.length > 0)

const formatAmount = (val: any) => formatMoney(val)

const loadPackageOptions = async () => {
    packageOptions.value = []
    const staffId = Number(props.orderData?.main_staff_id || 0)
    if (isCommercial.value || !staffId) return
    try {
        const res = await packageLists({ staff_id: staffId, page_size: 100 })
        const list = Array.isArray(res?.lists) ? res.lists : Array.isArray(res) ? res : []
        const options = list
            .filter((item: any) => item && item.id && (item.is_show === undefined || Number(item.is_show) === 1))
            .map((item: any) => ({
                id: Number(item.id),
                name: item.name || `套餐 #${item.id}`,
                price: Number(item.price || 0)
            }))
        const currentId = Number(props.orderData?.main_package_id || 0)
        if (currentId > 0 && !options.some((item: any) => item.id === currentId)) {
            options.unshift({
                id: currentId,
                name: props.orderData?.main_package_name || `套餐 #${currentId}`,
                price: Number(formData.pay_amount || 0),
                disabled: true
            })
        }
        packageOptions.value = options
        if (currentId > 0 && !formData.package_id) {
            formData.package_id = currentId
        }
    } catch (error) {
        packageOptions.value = []
    }
}

const handlePackageChange = (value: number | undefined) => {
    const selected = packageOptions.value.find((item) => item.id === Number(value || 0))
    if (selected && selected.price > 0) {
        formData.pay_amount = selected.price
    }
}

const handleSubmit = async () => {
    if (!props.orderData?.id) return
    if (!(Number(formData.pay_amount) > 0)) {
        feedback.msgError('应付金额必须大于0')
        return
    }
    const payload: Record<string, any> = {
        id: props.orderData.id,
        pay_amount: Number(formData.pay_amount),
        contact_name: formData.contact_name,
        contact_mobile: formData.contact_mobile,
        service_address: formData.service_address,
        admin_remark: formData.admin_remark
    }
    const packageId = Number(formData.package_id || 0)
    if (!isCommercial.value && packageId > 0 && packageId !== originalPackageId) {
        payload.package_id = packageId
    }
    submitting.value = true
    try {
        await orderEdit(payload)
        feedback.msgSuccess('订单信息已更新')
        dialogVisible.value = false
        emit('success')
    } catch (error) {
        console.error(error)
    } finally {
        submitting.value = false
    }
}

watch(
    () => props.modelValue,
    async (visible) => {
        if (!visible) return
        originalPackageId = Number(props.orderData?.main_package_id || 0)
        formData.package_id = originalPackageId || undefined
        formData.pay_amount = Number(props.orderData?.pay_amount || 0)
        formData.contact_name = props.orderData?.contact_name || ''
        formData.contact_mobile = props.orderData?.contact_mobile || ''
        formData.service_address = props.orderData?.service_address || ''
        formData.admin_remark = props.orderData?.admin_remark || ''
        await loadPackageOptions()
    }
)
</script>
