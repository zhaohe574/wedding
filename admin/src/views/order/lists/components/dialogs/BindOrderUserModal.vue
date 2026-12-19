<template>
    <el-dialog v-model="dialogVisible" title="绑定平台用户" width="520px" destroy-on-close>
        <el-form :model="formData" label-width="100px">
            <el-form-item label="订单编号">
                <span>{{ orderData?.order_sn || '-' }}</span>
            </el-form-item>
            <el-form-item label="当前联系人">
                <span>{{ orderData?.contact_name || '-' }}</span>
                <span v-if="orderData?.contact_mobile" class="text-gray-400 ml-2">{{ orderData.contact_mobile }}</span>
            </el-form-item>
            <el-form-item label="平台用户" required>
                <el-select
                    v-model="formData.user_id"
                    filterable
                    remote
                    reserve-keyword
                    :remote-method="remoteUserSearch"
                    :loading="userLoading"
                    placeholder="输入客户完整的 11 位手机号"
                    class="w-full"
                    clearable
                >
                    <el-option v-for="item in userOptions" :key="item.id" :label="item.label" :value="item.id" />
                </el-select>
            </el-form-item>
            <el-form-item v-if="showUnpaidTip" label-width="0">
                <div class="bind-unpaid-tip">绑定后客户可在线微信支付，同时仍支持单后补传线下凭证</div>
            </el-form-item>
            <el-form-item label-width="0">
                <el-checkbox v-model="formData.sync_contact">
                    同步更新订单联系人为该用户昵称与手机号
                </el-checkbox>
            </el-form-item>
        </el-form>
        <template #footer>
            <el-button @click="dialogVisible = false">取消</el-button>
            <el-button type="primary" :loading="submitting" @click="handleSubmit">确认绑定</el-button>
        </template>
    </el-dialog>
</template>

<script lang="ts" setup>
import { computed, reactive, ref, watch } from 'vue'

import { getOrderCustomerOptions } from '@/api/consumer'
import { orderBindUser } from '@/api/order'
import feedback from '@/utils/feedback'

const props = withDefaults(
    defineProps<{
        modelValue: boolean
        orderData?: {
            id: number
            order_sn: string
            contact_name?: string
            contact_mobile?: string
            order_status?: number
            paid_amount?: number | string
        } | null
        submitApi?: (params: any) => Promise<any>
    }>(),
    {
        orderData: null,
        submitApi: undefined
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

const formData = reactive({
    user_id: undefined as number | undefined,
    sync_contact: false
})

const userLoading = ref(false)
const userOptions = ref<any[]>([])
const submitting = ref(false)

const showUnpaidTip = computed(() =>
    Number(props.orderData?.order_status) === 1 && Number(props.orderData?.paid_amount || 0) <= 0
)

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
            label: buildUserOptionLabel(item)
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

const handleSubmit = async () => {
    if (!props.orderData?.id) return
    if (!formData.user_id) {
        feedback.msgError('请选择平台用户')
        return
    }
    submitting.value = true
    try {
        const submitApi: (params: any) => Promise<any> = props.submitApi || orderBindUser
        await submitApi({
            id: props.orderData.id,
            user_id: formData.user_id,
            sync_contact: formData.sync_contact ? 1 : 0,
            switch_to_online_pay: 1
        })
        feedback.msgSuccess('平台用户绑定成功')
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
        formData.user_id = undefined
        formData.sync_contact = false
        userOptions.value = []
    }
)
</script>

<style lang="scss" scoped>
.bind-unpaid-tip {
    width: 100%;
    padding: 8px 12px;
    border-radius: 8px;
    background: #edf3f9;
    border: 1px solid #cfe0ee;
    color: #1f4d7a;
    font-size: 12px;
    line-height: 1.5;
}
</style>
