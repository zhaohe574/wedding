<template>
    <el-drawer
        v-model="drawerVisible"
        :title="drawerTitle"
        size="820px"
        destroy-on-close
        class="offline-order-drawer"
    >
        <template #header>
            <div class="offline-order-drawer__header">
                <div class="offline-order-drawer__title">{{ drawerTitle }}</div>
                <span class="offline-order-drawer__tag">待付款 · 预占档期</span>
            </div>
        </template>

        <div class="offline-order-drawer__body">
            <order-entry-form
                ref="entryFormRef"
                layout="drawer"
                :active="drawerVisible"
                :waitlist="waitlist"
                :add-offline="addOffline"
                :estimate-offline="estimateOffline"
                :offline-main-packages="offlineMainPackages"
                :offline-role-candidates="offlineRoleCandidates"
                :get-addon-config="getAddonConfig"
                :load-staff-options="loadStaffOptions"
                :fixed-main-staff="fixedMainStaff"
                :add-commercial="addCommercial"
                :initial-entry-type="initialEntryType"
                :hide-submit-footer="true"
                @update:entry-type="handleEntryTypeChange"
                @created="handleCreated"
            />
        </div>

        <template #footer>
            <div class="offline-order-drawer__footer">
                <el-button @click="drawerVisible = false">取消</el-button>
                <el-button
                    type="primary"
                    class="offline-order-drawer__submit"
                    :loading="submitting"
                    @click="handleSubmit"
                >
                    {{ submitLabel }}
                </el-button>
            </div>
        </template>
    </el-drawer>
</template>

<script lang="ts" setup>
import { computed, ref, watch } from 'vue'

import OrderEntryForm from '@/components/order/OrderEntryForm.vue'
import feedback from '@/utils/feedback'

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

const props = withDefaults(
    defineProps<{
        modelValue: boolean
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
    }>(),
    {
        fixedMainStaff: null,
        initialEntryType: 'normal'
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', val: boolean): void
    (e: 'created', summary: any): void
}>()

const entryFormRef = ref<InstanceType<typeof OrderEntryForm>>()
const submitting = ref(false)
const currentEntryType = ref<EntryType>(props.initialEntryType || 'normal')

const drawerVisible = computed({
    get: () => props.modelValue,
    set: (val: boolean) => emit('update:modelValue', val)
})

const drawerTitle = computed(() => {
    if (currentEntryType.value === 'commercial') return '录入商单'
    if (props.waitlist) return '候补代客录单'
    return '新建订单'
})

const submitLabel = computed(() =>
    currentEntryType.value === 'commercial' ? '登记商单' : '确认创建订单'
)

const handleEntryTypeChange = (type: EntryType) => {
    currentEntryType.value = type === 'commercial' ? 'commercial' : 'normal'
}

const handleSubmit = () => {
    entryFormRef.value?.submit()
}

const handleCreated = (summary: any) => {
    const label = summary?.entry_type === 'commercial' ? '商单已登记，待付款' : `订单已创建${summary?.order_sn ? `（${summary.order_sn}）` : ''}，档期已预占`
    feedback.msgSuccess(label)
    emit('created', summary)
    drawerVisible.value = false
}

watch(
    () => props.initialEntryType,
    (value) => {
        if (!props.modelValue) return
        currentEntryType.value = value === 'commercial' ? 'commercial' : 'normal'
    }
)

watch(
    () => props.modelValue,
    (visible) => {
        if (visible) {
            currentEntryType.value = props.waitlist
                ? 'normal'
                : props.initialEntryType === 'commercial'
                  ? 'commercial'
                  : 'normal'
        }
    }
)

watch(
    () => entryFormRef.value?.submitting,
    (val) => {
        submitting.value = !!val
    },
    { immediate: true }
)
</script>

<style lang="scss" scoped>
.offline-order-drawer__header {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.offline-order-drawer__title {
    font-size: 16px;
    font-weight: 600;
    color: var(--admin-color-title);
}

.offline-order-drawer__tag {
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
    white-space: nowrap;
}

.offline-order-drawer__body {
    min-width: 0;
}

.offline-order-drawer__footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}

.offline-order-drawer__submit {
    min-width: 132px;
    --el-button-bg-color: #1f4d7a;
    --el-button-border-color: #1f4d7a;
    --el-button-hover-bg-color: #173d61;
    --el-button-hover-border-color: #173d61;
    --el-button-active-bg-color: #173d61;
    --el-button-active-border-color: #173d61;
}
</style>
