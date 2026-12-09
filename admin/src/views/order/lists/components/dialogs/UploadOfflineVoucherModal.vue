<template>
    <el-dialog v-model="dialogVisible" title="提交收款凭证" width="520px" destroy-on-close>
        <el-form :model="formData" label-width="100px">
            <el-form-item label="订单编号">
                <span>{{ orderData?.order_sn || '-' }}</span>
            </el-form-item>
            <el-form-item v-if="phases.length > 1" label="收款阶段">
                <el-radio-group v-model="formData.pay_type">
                    <el-radio-button v-for="phase in phases" :key="phase.value" :value="phase.value">
                        {{ phase.label }} ¥{{ formatAmount(phase.amount) }}
                    </el-radio-button>
                </el-radio-group>
            </el-form-item>
            <el-form-item v-else-if="phases.length === 1" label="收款阶段">
                <span>
                    {{ phases[0].label }} <strong class="text-red-500">¥{{ formatAmount(phases[0].amount) }}</strong>
                </span>
            </el-form-item>
            <el-form-item label="收款归属">
                <el-radio-group v-model="formData.collection_owner">
                    <el-radio-button :value="1">平台收款</el-radio-button>
                    <el-radio-button :value="2">服务人员代收</el-radio-button>
                </el-radio-group>
            </el-form-item>
            <el-form-item v-if="orderData?.pay_voucher_audit_remark" label-width="0">
                <el-alert
                    type="error"
                    :closable="false"
                    :title="`上次驳回原因：${orderData.pay_voucher_audit_remark}`"
                />
            </el-form-item>
            <el-form-item label="收款凭证" required>
                <material-picker v-model="formData.voucher" :limit="1" />
            </el-form-item>
        </el-form>
        <template #footer>
            <el-button @click="dialogVisible = false">取消</el-button>
            <el-button type="primary" :loading="submitting" @click="handleSubmit">提交审核</el-button>
        </template>
    </el-dialog>
</template>

<script lang="ts" setup>
import { formatMoney } from '@shared/utils/format'
import { computed, reactive, ref, watch } from 'vue'

import { orderUploadOfflineVoucher } from '@/api/order'
import feedback from '@/utils/feedback'

type ReceiptPhase = { value: number; label: string; amount: number }

const props = withDefaults(
    defineProps<{
        modelValue: boolean
        orderData?: {
            id: number
            order_sn: string
            pay_amount?: number | string
            pay_voucher?: string
            pay_voucher_audit_remark?: string
            deposit_amount?: number | string
            balance_amount?: number | string
            paid_amount?: number | string
            need_pay?: number | string
            need_pay_amount?: number | string
            is_commercial?: number | string
            receipt_phases?: ReceiptPhase[]
        } | null
        submitApi?: (params: any) => Promise<any>
        defaultCollectionOwner?: 1 | 2
    }>(),
    {
        orderData: null,
        submitApi: undefined,
        defaultCollectionOwner: 1
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', val: boolean): void
    (e: 'success'): void
}>()

const dialogVisible = computed({
    get: () => props.modelValue,
    set: (val) => emit('update:modelValue', val)
})

const phases = computed<ReceiptPhase[]>(() => {
    const data = props.orderData
    if (!data) return []
    if (Array.isArray(data.receipt_phases) && data.receipt_phases.length) {
        return data.receipt_phases
    }

    const payAmount = Number(data.pay_amount ?? 0)
    const depositAmount = Number(data.deposit_amount ?? 0)
    const balanceAmount = Number(data.balance_amount ?? 0)
    const paidAmount = Number(data.paid_amount ?? 0)
    const needPay = Number(data.need_pay_amount ?? data.need_pay ?? 0)
    const isCommercial = Number(data.is_commercial ?? 0) === 1

    if (isCommercial) {
        return [{ value: 3, label: '全款', amount: needPay > 0 ? needPay : payAmount }]
    }
    if (depositAmount > 0 && paidAmount <= 0) {
        return [
            { value: 1, label: '定金', amount: depositAmount },
            { value: 3, label: '全款', amount: payAmount || needPay }
        ]
    }
    if (depositAmount > 0 && paidAmount > 0 && balanceAmount > 0) {
        return [{ value: 2, label: '尾款', amount: needPay > 0 ? needPay : balanceAmount }]
    }
    return [{ value: 3, label: '全款', amount: needPay > 0 ? needPay : payAmount }]
})

const formData = reactive({
    pay_type: 3,
    collection_owner: 1 as 1 | 2,
    voucher: ''
})

const submitting = ref(false)

const formatAmount = (val: any) => formatMoney(val)

const handleSubmit = async () => {
    if (!props.orderData?.id) return
    if (!formData.voucher) {
        feedback.msgError('请上传收款凭证')
        return
    }
    submitting.value = true
    try {
        const submitApi: (params: any) => Promise<any> = props.submitApi || orderUploadOfflineVoucher
        await submitApi({
            id: props.orderData.id,
            voucher: formData.voucher,
            pay_type: formData.pay_type,
            collection_owner: formData.collection_owner
        })
        feedback.msgSuccess('凭证已上传，待后台审核')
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
    (visible) => {
        if (!visible) return
        formData.voucher =
            Number((props.orderData as any)?.pay_voucher_status) === 2
                ? props.orderData?.pay_voucher || ''
                : ''
        formData.pay_type = phases.value[0]?.value ?? 3
        formData.collection_owner = props.defaultCollectionOwner ?? 1
    }
)
</script>
