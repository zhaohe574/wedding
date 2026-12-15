<template>
    <el-drawer
        :model-value="modelValue"
        title="婚礼双人关系与纠偏"
        size="720px"
        destroy-on-close
        @update:model-value="emit('update:modelValue', $event)"
    >
        <div v-loading="loading" class="space-y-4">
            <template v-if="detail">
                <el-alert
                    v-if="detail.wedding?.dispute_status === 1"
                    type="error"
                    :closable="false"
                    show-icon
                    title="当前婚礼处于争议冻结状态"
                    :description="detail.wedding?.dispute_reason || '请核实双方身份归属后解除冻结或强制纠偏。'"
                />

                <el-descriptions :column="2" border size="small">
                    <el-descriptions-item label="婚礼编号">{{ detail.wedding?.wedding_no || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="双人状态">
                        <el-tag :type="detail.wedding?.binding_stage === 'bound' ? 'success' : detail.wedding?.binding_stage === 'disputed' ? 'danger' : 'warning'" size="small">
                            {{ detail.wedding?.binding_stage_text || '-' }}
                        </el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="婚期">{{ detail.wedding?.event_date || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="场地">{{ detail.wedding?.venue_name || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="关联订单数">{{ detail.wedding?.order_count || 0 }} 笔</el-descriptions-item>
                    <el-descriptions-item label="待确认邀请码">{{ detail.wedding?.pending_invitation_code || '-' }}</el-descriptions-item>
                </el-descriptions>

                <!-- 成员列表 -->
                <div>
                    <div class="flex items-center justify-between mb-2">
                        <span class="font-medium text-tx-primary">婚礼成员</span>
                        <el-button
                            v-perms="['ops.wedding/createInvite']"
                            type="primary"
                            size="small"
                            @click="inviteDialogVisible = true"
                        >
                            代发绑定/认领邀请
                        </el-button>
                    </div>
                    <el-table :data="detail.wedding?.members || []" size="small" border>
                        <el-table-column label="身份" prop="seat_role_label" width="90" />
                        <el-table-column label="称呼" prop="display_name" min-width="110" />
                        <el-table-column label="手机号" prop="masked_mobile" width="120" />
                        <el-table-column label="状态" width="100">
                            <template #default="{ row }">
                                <el-tag size="small" :type="row.member_status === 'joined' ? 'success' : row.member_status === 'exited' ? 'info' : 'warning'">
                                    {{ row.member_status }}
                                </el-tag>
                            </template>
                        </el-table-column>
                        <el-table-column label="主联系人" width="90">
                            <template #default="{ row }">
                                {{ row.is_primary_contact ? '是' : '-' }}
                            </template>
                        </el-table-column>
                        <el-table-column label="操作" width="100">
                            <template #default="{ row }">
                                <el-button
                                    v-if="row.member_status !== 'exited'"
                                    v-perms="['ops.wedding/correctRelation']"
                                    type="danger"
                                    link
                                    size="small"
                                    @click="openCorrect('force_unbind', row.id)"
                                >
                                    强制移除
                                </el-button>
                            </template>
                        </el-table-column>
                    </el-table>
                </div>

                <!-- 实际出资人流水 -->
                <div>
                    <div class="mb-2 font-medium text-tx-primary">关联支付与实际付款人</div>
                    <el-table :data="detail.payments || []" size="small" border>
                        <el-table-column label="支付单号" prop="payment_sn" min-width="150" />
                        <el-table-column label="实付金额" width="100">
                            <template #default="{ row }">¥{{ row.pay_amount }}</template>
                        </el-table-column>
                        <el-table-column label="实际付款人" min-width="110">
                            <template #default="{ row }">
                                {{ row.payer_name || (row.payer_user_id ? `用户#${row.payer_user_id}` : '-') }}
                            </template>
                        </el-table-column>
                        <el-table-column label="核验" width="90">
                            <template #default="{ row }">
                                <el-tag size="small" :type="Number(row.payer_verified) === 1 ? 'success' : 'warning'">
                                    {{ Number(row.payer_verified) === 1 ? '已核实' : '待核实' }}
                                </el-tag>
                            </template>
                        </el-table-column>
                    </el-table>
                </div>

                <!-- 关系纠偏快捷栏 -->
                <div v-perms="['ops.wedding/correctRelation']" class="p-3 rounded bg-page border border-br-light">
                    <div class="mb-2 font-medium text-tx-primary">专项关系纠偏（全量写入审计日志）</div>
                    <div class="flex flex-wrap gap-2">
                        <el-button
                            v-if="detail.wedding?.dispute_status !== 1"
                            type="warning"
                            size="small"
                            @click="openCorrect('freeze')"
                        >
                            争议冻结
                        </el-button>
                        <el-button
                            v-else
                            type="success"
                            size="small"
                            @click="openCorrect('unfreeze')"
                        >
                            解除争议冻结
                        </el-button>
                        <el-button
                            size="small"
                            @click="openCorrect('resolve_conflict')"
                        >
                            关闭归属冲突标记
                        </el-button>
                    </div>
                </div>

                <!-- 审计记录 -->
                <div>
                    <div class="mb-2 font-medium text-tx-primary">关系变更与审计日志</div>
                    <el-table :data="detail.audit_logs || []" size="small" border max-height="220">
                        <el-table-column label="动作" prop="action" width="140" />
                        <el-table-column label="操作者" width="110">
                            <template #default="{ row }">{{ row.operator_type }}#{{ row.operator_id }}</template>
                        </el-table-column>
                        <el-table-column label="原因/备注" prop="reason" min-width="180" show-overflow-tooltip />
                    </el-table>
                </div>
            </template>
        </div>

        <!-- 后台代发邀请弹窗 -->
        <el-dialog v-model="inviteDialogVisible" title="代发婚礼绑定/认领邀请" width="460px" append-to-body>
            <el-form label-width="100px">
                <el-form-item label="邀请类型">
                    <el-radio-group v-model="inviteForm.invite_kind">
                        <el-radio value="admin_invite">顾问代发邀请</el-radio>
                        <el-radio value="dual_claim">双人认领卡</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="目标席位">
                    <el-select v-model="inviteForm.target_role" class="w-full">
                        <el-option label="由新人自选（新郎/新娘）" value="any" />
                        <el-option label="指定新郎" value="groom" />
                        <el-option label="指定新娘" value="bride" />
                    </el-select>
                </el-form-item>
                <el-form-item label="受邀人称呼">
                    <el-input v-model="inviteForm.expected_name" placeholder="选填" />
                </el-form-item>
                <el-form-item label="预留手机号">
                    <el-input v-model="inviteForm.expected_mobile" placeholder="选填，填写后认领时将核验手机号" maxlength="11" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="inviteDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="submitting" @click="submitInvite">生成邀请口令</el-button>
            </template>
        </el-dialog>

        <!-- 纠偏原因弹窗 -->
        <el-dialog v-model="correctVisible" title="确认关系纠偏操作" width="460px" append-to-body>
            <el-form label-width="90px">
                <el-form-item label="纠偏动作">
                    <el-tag type="warning">{{ correctActionLabel }}</el-tag>
                </el-form-item>
                <el-form-item label="审计原因" required>
                    <el-input
                        v-model="correctForm.reason"
                        type="textarea"
                        :rows="3"
                        placeholder="请填写核实依据与纠偏原因（必填，写入不可篡改审计日志）"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="correctVisible = false">取消</el-button>
                <el-button type="danger" :loading="submitting" @click="submitCorrect">确认执行</el-button>
            </template>
        </el-dialog>
    </el-drawer>
</template>

<script lang="ts" setup>
import { computed, reactive, ref, watch } from 'vue'
import { weddingCorrectRelation, weddingCreateInvite, weddingDetail } from '@/api/wedding'
import feedback from '@/utils/feedback'

const props = defineProps<{
    modelValue: boolean
    orderId: number
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', v: boolean): void
    (e: 'updated'): void
}>()

const loading = ref(false)
const submitting = ref(false)
const detail = ref<any>(null)
const inviteDialogVisible = ref(false)
const correctVisible = ref(false)

const inviteForm = reactive({
    invite_kind: 'admin_invite' as 'admin_invite' | 'dual_claim',
    target_role: 'any' as 'groom' | 'bride' | 'any',
    expected_name: '',
    expected_mobile: ''
})

const correctForm = reactive({
    action: 'freeze' as 'freeze' | 'unfreeze' | 'force_unbind' | 'resolve_conflict',
    member_id: 0,
    reason: ''
})

const correctActionLabel = computed(() => {
    const map: Record<string, string> = {
        freeze: '争议冻结',
        unfreeze: '解除争议冻结',
        force_unbind: '强制移除成员（保留出资记录）',
        resolve_conflict: '关闭归属冲突标记'
    }
    return map[correctForm.action] || correctForm.action
})

const load = async () => {
    if (!props.orderId) return
    loading.value = true
    try {
        detail.value = await weddingDetail({ order_id: props.orderId })
    } finally {
        loading.value = false
    }
}

watch(
    () => [props.modelValue, props.orderId],
    ([open]) => {
        if (open && props.orderId) void load()
    }
)

const openCorrect = (action: 'freeze' | 'unfreeze' | 'force_unbind' | 'resolve_conflict', memberId = 0) => {
    correctForm.action = action
    correctForm.member_id = memberId
    correctForm.reason = ''
    correctVisible.value = true
}

const submitInvite = async () => {
    if (!detail.value?.wedding?.id || submitting.value) return
    submitting.value = true
    try {
        const res = await weddingCreateInvite({
            wedding_id: detail.value.wedding.id,
            order_id: props.orderId,
            invite_kind: inviteForm.invite_kind,
            target_role: inviteForm.target_role,
            expected_name: inviteForm.expected_name.trim() || undefined,
            expected_mobile: inviteForm.expected_mobile.trim() || undefined,
            force_new: true
        })
        inviteDialogVisible.value = false
        feedback.msgSuccess(`邀请口令已生成：${res?.invite_code || ''}`)
        await load()
        emit('updated')
    } finally {
        submitting.value = false
    }
}

const submitCorrect = async () => {
    if (!detail.value?.wedding?.id || submitting.value) return
    if (!correctForm.reason.trim()) {
        feedback.msgWarning('请填写审计原因')
        return
    }
    submitting.value = true
    try {
        await weddingCorrectRelation({
            wedding_id: detail.value.wedding.id,
            action: correctForm.action,
            reason: correctForm.reason.trim(),
            member_id: correctForm.member_id || undefined
        })
        correctVisible.value = false
        feedback.msgSuccess('纠偏已执行并记入审计日志')
        await load()
        emit('updated')
    } finally {
        submitting.value = false
    }
}
</script>
