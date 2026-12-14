<template>
    <!-- 收款凭证抽屉：标题 / 关闭 / 拖拽 / 脚部安全区由 snap-sheet 统一承担 -->
    <snap-sheet v-model="visible" title="提交收款凭证" :enable-full="false" :has-foot="true">
        <view class="tip">
            <tn-icon name="tips" :size="22" class="tip__icon" />
            <text class="tip__text">凭证提交后由门店管理员核实到账，审核通过后记入实收</text>
        </view>

        <view class="field">
            <text class="field__label">收款阶段</text>
            <view class="pills">
                <view
                    v-for="phase in phases"
                    :key="phase.value"
                    hover-class="is-pressed"
                    class="pill"
                    :class="{ 'is-on': payType === phase.value }"
                    aria-role="radio"
                    :aria-checked="payType === phase.value"
                    :aria-label="`${phase.label} ${phase.amount} 元`"
                    @tap="pickPhase(phase.value)"
                >
                    <text class="pill__text t-num">{{ phase.label }} ¥{{ money(phase.amount) }}</text>
                </view>
            </view>
        </view>

        <view class="field">
            <text class="field__label">收款归属</text>
            <view class="pills">
                <view
                    v-for="owner in OWNER_OPTIONS"
                    :key="owner.value"
                    hover-class="is-pressed"
                    class="pill"
                    :class="{ 'is-on': collectionOwner === owner.value }"
                    aria-role="radio"
                    :aria-checked="collectionOwner === owner.value"
                    :aria-label="owner.label"
                    @tap="pickOwner(owner.value)"
                >
                    <text class="pill__text">{{ owner.label }}</text>
                </view>
            </view>
        </view>

        <view class="field">
            <text class="field__label">收款凭证</text>
            <view v-if="voucher" class="voucher">
                <image
                    class="voucher__img"
                    :src="voucherUrl"
                    mode="aspectFill"
                    @tap="previewVoucher"
                />
                <view hover-class="is-pressed" class="voucher__reset" @tap="uploadVoucher">
                    <text class="voucher__reset-text">{{ uploading ? '上传中…' : '重新上传' }}</text>
                </view>
            </view>
            <view
                v-else
                hover-class="is-pressed"
                class="upload"
                :class="{ 'is-busy': uploading }"
                aria-role="button"
                aria-label="上传收款凭证"
                @tap="uploadVoucher"
            >
                <tn-icon name="camera" :size="30" class="upload__icon" />
                <text class="upload__text">{{ uploading ? '上传中…' : '上传转账截图' }}</text>
            </view>
        </view>

        <template #foot>
            <view class="foot">
                <view class="foot__btn">
                    <base-button
                        text="取消"
                        variant="ghost"
                        size="md"
                        :disabled="submitting || uploading"
                        @click="close"
                    />
                </view>
                <view class="foot__btn">
                    <base-button
                        :text="submitting ? '提交中…' : '提交凭证'"
                        variant="ink"
                        size="md"
                        :loading="submitting"
                        :disabled="submitting || uploading"
                        @click="submit"
                    />
                </view>
            </view>
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
/**
 * 收款凭证提交抽屉（订单详情页补传 / 驳回重传 / 尾款提审）。
 *
 * 每次打开重新生成 submit_key：同一单多次提交互不覆盖，服务端按 key 幂等。
 * 凭证只上传一次（uri 交给服务端），url 仅用于本地预览。
 */
import { computed, ref, watch } from 'vue'
import { formatMoney, type MoneyLike } from '@shared/utils/format'
import { uploadImage } from '@/api/app'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import {
    newStaffSubmitKey,
    staffOrderReceiptSubmit,
    type ReceiptPhase
} from '@/api/staff-manual-order'

const props = withDefaults(
    defineProps<{
        modelValue: boolean
        orderId: number
        phases: ReceiptPhase[]
    }>(),
    {
        orderId: 0,
        phases: () => []
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'submitted'): void
}>()

const OWNER_OPTIONS: Array<{ value: 1 | 2; label: string }> = [
    { value: 2, label: '人员代收' },
    { value: 1, label: '平台收款' }
]

const visible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})

const payType = ref(3)
const collectionOwner = ref<1 | 2>(2)
const voucher = ref('')
const voucherUrl = ref('')
const uploading = ref(false)
const submitting = ref(false)
let submitKey = newStaffSubmitKey('rcpt')

function money(value: unknown): string {
    return formatMoney(value as MoneyLike)
}

function pickPhase(value: number): void {
    if (submitting.value) return
    payType.value = Number(value)
}

function pickOwner(value: 1 | 2): void {
    if (submitting.value) return
    collectionOwner.value = value === 1 ? 1 : 2
}

async function uploadVoucher(): Promise<void> {
    if (uploading.value || submitting.value) return
    const paths = await chooseImages({ count: 1 })
    const path = paths[0]
    if (!path) return
    uploading.value = true
    try {
        const res = await uploadImage(path)
        voucher.value = String(res?.uri || res?.url || '')
        voucherUrl.value = String(res?.url || res?.uri || path)
    } catch (e: any) {
        toast.error(String(e?.message || '凭证上传失败，请重试'))
    } finally {
        uploading.value = false
    }
}

function previewVoucher(): void {
    if (!voucherUrl.value) return
    uni.previewImage({ urls: [voucherUrl.value], current: voucherUrl.value })
}

function close(): void {
    if (submitting.value) return
    emit('update:modelValue', false)
}

async function submit(): Promise<void> {
    if (submitting.value || uploading.value) return
    if (!props.orderId) {
        toast.warning('订单信息缺失，请返回重试')
        return
    }
    if (!voucher.value) {
        toast.warning('请先上传收款凭证')
        return
    }

    submitting.value = true
    try {
        await staffOrderReceiptSubmit({
            order_id: props.orderId,
            submit_key: submitKey,
            pay_type: payType.value,
            collection_owner: collectionOwner.value,
            voucher: voucher.value
        })
        toast.success('收款凭证已提交，待管理员审核')
        emit('update:modelValue', false)
        emit('submitted')
    } catch (e: any) {
        toast.error(String(e?.message || '提交失败，请稍后重试'))
    } finally {
        submitting.value = false
    }
}

watch(
    () => props.modelValue,
    (open) => {
        if (!open) return
        // 每次打开换新 key：上一次提交失败重开也不会命中旧幂等记录
        submitKey = newStaffSubmitKey('rcpt')
        const first = props.phases[0]
        payType.value = first ? Number(first.value) : 3
        collectionOwner.value = 2
        voucher.value = ''
        voucherUrl.value = ''
    },
    { immediate: true }
)
</script>

<style lang="scss" scoped>
.tip {
    display: flex;
    align-items: flex-start;
    gap: var(--sp-1);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);

    &__icon {
        flex-shrink: 0;
        margin-top: 2rpx;
        color: var(--c-brand);
    }

    &__text {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-2);
    }
}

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
    transition: background-color var(--dur-fast) var(--ease-out),
        border-color var(--dur-fast) var(--ease-out);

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

.foot {
    display: flex;
    gap: var(--sp-2);
}

.foot__btn {
    flex: 1;
    min-width: 0;
}

@media (prefers-reduced-motion: reduce) {
    .pill {
        transition: none;
    }
}
</style>
