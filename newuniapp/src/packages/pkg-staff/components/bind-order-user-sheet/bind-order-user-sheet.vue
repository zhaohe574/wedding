<template>
    <!-- 绑定线上用户抽屉：标题 / 关闭 / 拖拽 / 脚部安全区由 snap-sheet 统一承担 -->
    <snap-sheet v-model="visible" title="绑定线上用户" :enable-full="false" :has-foot="true">
        <view class="field">
            <text class="field__label">手机号</text>
            <view class="search">
                <input
                    v-model="mobileQuery"
                    class="search__input t-num"
                    type="number"
                    maxlength="11"
                    placeholder="输入客户注册手机号"
                    placeholder-class="search__ph"
                    :disabled="submitting"
                    @input="onMobileInput"
                />
                <view class="search__btn">
                    <base-button
                        text="查询"
                        variant="ghost"
                        size="sm"
                        :block="false"
                        :loading="searching"
                        :disabled="searching || submitting"
                        @click="lookup"
                    />
                </view>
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
            :aria-label="customer.nickname || '注册客户'"
            @tap="selectCustomer(customer)"
        >
            <view class="choice__body">
                <text class="choice__title">{{ customer.nickname || '注册客户' }}</text>
                <text class="choice__meta t-num">{{ maskMobile(customer.mobile) }}</text>
            </view>
            <tn-icon
                v-if="selection?.selection_token === customer.selection_token"
                name="check"
                :size="24"
                class="choice__check"
            />
        </view>

        <text v-if="searched && !customers.length" class="hint-text"
            >未查询到该手机号的注册账号</text
        >

        <view class="switch-row">
            <text class="switch-row__label">同步更新联系人与手机号</text>
            <switch
                :checked="syncContact"
                color="var(--c-brand-text)"
                :disabled="submitting"
                @change="onSyncContactChange"
            />
        </view>

        <view v-if="isUnpaid" class="switch-row">
            <text class="switch-row__label">同时切换为客户线上支付</text>
            <switch
                :checked="switchToOnlinePay"
                color="var(--c-brand-text)"
                :disabled="submitting"
                @change="onSwitchToOnlinePayChange"
            />
        </view>

        <template #foot>
            <view class="foot">
                <view class="foot__btn">
                    <base-button
                        text="取消"
                        variant="ghost"
                        size="md"
                        :disabled="submitting"
                        @click="close"
                    />
                </view>
                <view class="foot__btn">
                    <base-button
                        text="确认绑定"
                        variant="ink"
                        size="md"
                        :loading="submitting"
                        :disabled="submitting || !selection"
                        @click="submit"
                    />
                </view>
            </view>
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
/**
 * 订单详情页临时客户绑定线上用户抽屉。
 *
 * 按手机号查询注册客户，选中后调用 orderBindUser；
 * 待支付订单可在抽屉内选择是否同时切换为客户线上支付，结果由服务端下发 switched_to_online_pay。
 * 每次打开重置查询与选择，避免残留上一单的 selection_token。
 */
import { computed, ref, watch } from 'vue'
import { toast } from '@/composables/useToast'
import {
    staffOrderBindUser,
    staffOrderCustomerLookup,
    type ManualOrderCustomer,
    type OrderBindUserResult
} from '@/api/staff-manual-order'

const props = defineProps<{
    modelValue: boolean
    orderId: number
    isUnpaid?: boolean
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'bound', res: OrderBindUserResult): void
}>()

const visible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})

const mobileQuery = ref('')
const customers = ref<ManualOrderCustomer[]>([])
const searching = ref(false)
const searched = ref(false)
const selection = ref<ManualOrderCustomer | null>(null)
const syncContact = ref(false)
/** isUnpaid 时可用：绑定同时把订单切到客户线上支付 */
const switchToOnlinePay = ref(false)
const submitting = ref(false)

function maskMobile(value: unknown): string {
    const mobile = String(value || '')
    return mobile.replace(/^(\d{3})\d{4}(\d{4})$/, '$1****$2')
}

function onMobileInput(event: any): void {
    const value = String(event?.detail?.value || '').replace(/\D/g, '').slice(0, 11)
    mobileQuery.value = value
}

function onSyncContactChange(event: any): void {
    syncContact.value = Boolean(event?.detail?.value)
}

function onSwitchToOnlinePayChange(event: any): void {
    switchToOnlinePay.value = Boolean(event?.detail?.value)
}

async function lookup(): Promise<void> {
    if (searching.value || submitting.value) return
    const mobile = mobileQuery.value.trim()
    if (!/^1\d{10}$/.test(mobile)) {
        toast.warning('请输入完整的 11 位手机号')
        return
    }
    searching.value = true
    try {
        const res = await staffOrderCustomerLookup({ mobile })
        customers.value = Array.isArray(res) ? res : []
        selection.value = null
        searched.value = true
    } catch (e: any) {
        customers.value = []
        selection.value = null
        searched.value = true
        toast.error(String(e?.message || '查询失败，请稍后重试'))
    } finally {
        searching.value = false
    }
}

function selectCustomer(customer: ManualOrderCustomer): void {
    if (submitting.value) return
    selection.value = customer
}

function close(): void {
    if (submitting.value) return
    emit('update:modelValue', false)
}

async function submit(): Promise<void> {
    if (submitting.value) return
    if (!props.orderId) {
        toast.warning('订单信息缺失，请返回重试')
        return
    }
    if (!selection.value) {
        toast.warning('请先查询并选择注册用户')
        return
    }

    submitting.value = true
    try {
        const res = await staffOrderBindUser({
            order_id: props.orderId,
            selection_token: selection.value.selection_token,
            sync_contact: syncContact.value,
            switch_to_online_pay: props.isUnpaid && switchToOnlinePay.value ? 1 : 0
        })
        emit('update:modelValue', false)
        emit('bound', res)
    } catch (e: any) {
        toast.error(String(e?.message || '绑定失败，请稍后重试'))
    } finally {
        submitting.value = false
    }
}

watch(
    () => props.modelValue,
    (open) => {
        if (!open) return
        mobileQuery.value = ''
        customers.value = []
        searched.value = false
        selection.value = null
        syncContact.value = false
        switchToOnlinePay.value = false
    },
    { immediate: true }
)
</script>

<style lang="scss" scoped>
.field {
    margin-top: var(--sp-3);

    &__label {
        display: block;
        margin-bottom: var(--sp-1);
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink-2);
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

    &__ph {
        color: var(--c-ink-3);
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

    &.is-on {
        border-color: var(--c-brand);
        background: var(--c-brand-bg);
    }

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

        .is-on & {
            color: var(--c-brand-text);
            font-weight: var(--fw-semibold);
        }
    }

    &__meta {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__check {
        flex-shrink: 0;
        color: var(--c-brand-text);
    }
}

.hint-text {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    line-height: var(--lh-body);
    color: var(--c-ink-3);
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

.foot {
    display: flex;
    gap: var(--sp-2);
}

.foot__btn {
    flex: 1;
    min-width: 0;
}
</style>
