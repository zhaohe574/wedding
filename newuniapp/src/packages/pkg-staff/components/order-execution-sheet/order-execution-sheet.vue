<template>
    <snap-sheet v-model="visible" title="现场服务核对" :close-on-mask="false" :has-foot="true">
        <view class="checklist">
            <text v-if="busy && !execution">正在核对服务项…</text>
            <text v-if="error" class="hint">{{ error }}</text>
            <template v-if="execution">
                <text class="t-num">订单 {{ orderSn }}</text>
                <view v-for="item in execution.items" :key="item.id" class="item">
                    <text>{{ item.staff_name }}{{ item.mine ? '（本人）' : '' }} · {{ item.package_name }}</text>
                    <text class="hint">{{ item.status_text }}</text>
                    <view v-if="item.actions.length" class="actions">
                        <base-button v-for="action in item.actions" :key="action" size="sm" :block="false"
                            :variant="action === 'exception' ? 'ghost' : 'ink'" :disabled="busy"
                            :text="labels[action]" @click="selectAction(item.id, action)" />
                    </view>
                    <template v-if="draft?.id === item.id">
                        <form-field v-model="note" label="核实说明" type="textarea" layout="stack"
                            :maxlength="300" placeholder="请说明服务项、现场情况及需要协助的事项" />
                        <base-button text="提交说明" size="sm" :disabled="busy || !note.trim()"
                            @click="sendNote" />
                        <base-button text="取消填写" size="sm" variant="ghost" :disabled="busy" @click="draft = undefined" />
                    </template>
                </view>
                <text v-if="execution.blocked_reason" class="hint">{{ execution.blocked_reason }}</text>
                <text v-if="execution.can_check">{{ execution.balance_effect }}</text>
                <view v-if="execution.can_complete" class="actions" aria-role="checkbox" :aria-checked="handover"
                    @tap="handover = !handover">
                    <tn-icon :name="handover ? 'check' : 'circle'" :size="34" />
                    <text>已核对本单全部服务项与现场交接</text>
                </view>
            </template>
        </view>
        <template #foot>
            <view class="actions">
                <base-button text="重新核对" variant="ghost" :block="false" :disabled="busy" @click="refresh()" />
                <base-button v-if="execution?.can_check" text="确认本单完工" variant="gold" :block="false"
                    :disabled="busy || !execution.can_complete || !handover || !!draft" @click="finish" />
            </view>
        </template>
    </snap-sheet>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { OrderExecution, ServiceAction } from '@shared/contracts'
import { getStaffOrderDetail, staffOrderComplete, staffOrderItemAction } from '@/api/staff'
import { toast } from '@/composables/useToast'

const props = defineProps<{ orderId: number }>()
const emit = defineEmits<{ (event: 'close'): void; (event: 'changed'): void }>()
const execution = ref<OrderExecution>()
const orderSn = ref('')
const busy = ref(false)
const error = ref('')
const handover = ref(false)
const draft = ref<{ id: number; action: ServiceAction }>()
const note = ref('')
const labels: Record<ServiceAction, string> = {
    arrive: '到场', start: '本人开工', complete: '完成本人项', exception: '登记异常', verify: '申请核实'
}
const visible = computed({
    get: () => props.orderId > 0,
    set: (open) => { if (!open && !busy.value) emit('close') }
})

async function refresh(failure = '') {
    error.value = failure
    const id = props.orderId
    busy.value = true
    handover.value = false
    execution.value = undefined
    try {
        const order = await getStaffOrderDetail({ id })
        if (id !== props.orderId) return
        execution.value = order.execution
        const pending = draft.value
        if (pending && !execution.value?.items.some(item => item.id === pending.id && item.actions.includes(pending.action))) {
            draft.value = undefined
            note.value = ''
        }
        orderSn.value = order.order_sn
        if (!execution.value) error.value = '服务项暂不可用，请联系平台核实'
    } catch (e: any) {
        error.value = e?.message || '核对失败，请重试'
    } finally {
        busy.value = false
    }
}
watch(() => props.orderId, (id) => {
    draft.value = undefined
    note.value = error.value = ''
    if (id) void refresh()
})

function selectAction(id: number, action: ServiceAction) {
    if (action === 'exception' || action === 'verify') {
        if (draft.value?.id !== id) note.value = ''
        draft.value = { id, action }
        handover.value = false
        return
    }
    void submit(id, action)
}
function sendNote() {
    if (draft.value && note.value.trim()) void submit(draft.value.id, draft.value.action)
}
async function submit(itemId?: number, action?: ServiceAction) {
    if (busy.value || !execution.value) return
    const id = props.orderId
    busy.value = true
    error.value = ''
    try {
        if (action && itemId) {
            await staffOrderItemAction({ id, item_id: itemId, action, note: note.value.trim() })
            toast.success(labels[action] + '已记录')
            draft.value = undefined
            note.value = ''
        } else {
            await staffOrderComplete({ id, execution_version: execution.value.version, handover_confirmed: 1 })
            toast.success('本单已完工')
            emit('close')
            return
        }
    } catch (e: any) {
        error.value = e?.message || '提交结果待核实，请重新核对'
    } finally {
        busy.value = false
        emit('changed')
    }
    await refresh(error.value)
}
function finish() {
    if (handover.value && execution.value?.can_complete && !draft.value) void submit()
}
</script>

<style scoped lang="scss">
.checklist, .item, .actions {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    color: var(--c-ink);
    font-size: var(--fs-md);
}
.checklist { padding: var(--sp-3) var(--page-gutter); }
.item { padding: var(--sp-3); background: var(--c-neutral-bg); border-radius: var(--r-md); }
.hint { color: var(--c-ink-3); font-size: var(--fs-sm); }
.actions { flex-direction: row; flex-wrap: wrap; align-items: center; }
</style>
