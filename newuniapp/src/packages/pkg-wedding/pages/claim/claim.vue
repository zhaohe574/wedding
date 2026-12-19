<template>
    <page-shell :title="pageTitle" bg="page" :show-back="true" :bottom-bar="showBottomBar">
        <view class="page-wrap claim">
            <!-- 顶部模式切换：成员管理 / 输入口令认领 -->
            <view v-if="isLogin && managedWedding" class="claim__tabs">
                <view
                    class="claim__tab"
                    :class="{ 'is-active': pageMode === 'manage' }"
                    hover-class="is-pressed"
                    @tap="pageMode = 'manage'"
                >
                    <text class="claim__tab-t">婚礼成员</text>
                </view>
                <view
                    class="claim__tab"
                    :class="{ 'is-active': pageMode === 'claim' }"
                    hover-class="is-pressed"
                    @tap="pageMode = 'claim'"
                >
                    <text class="claim__tab-t">口令认领</text>
                </view>
            </view>

            <!-- ==================== 模式 A：成员关系、邀请与 8.3 解绑管理 ==================== -->
            <template v-if="pageMode === 'manage'">
                <view v-if="manageLoading" class="claim__sk">
                    <base-skeleton :rows="4" />
                </view>

                <base-empty
                    v-else-if="!managedWedding"
                    status="empty"
                    empty-text="暂未找到共同婚礼"
                    desc="如果你有伴侣或代办人发来的邀请口令，可切换到「口令认领」加入"
                    :show-action="true"
                    action-text="去输入邀请口令"
                    @action="switchToClaimInput"
                />

                <!-- 子页 A3：8.3 解除伴侣关系 / 退出筹备告知 -->
                <template v-else-if="manageSub === 'unbind'">
                    <base-card>
                        <view class="claim__notice claim__notice--warn">
                            <tn-icon name="tips" :size="26" />
                            <view class="claim__notice-body">
                                <text class="claim__notice-title">解除前请核对你的出资与权益范围</text>
                                <text class="claim__notice-desc">
                                    解除后将停止查看共同流程、问卷与待办，但你本人历史支付记录、原路退款进度与异议申诉权永久保留。
                                </text>
                            </view>
                        </view>

                        <view class="claim__roles">
                            <view
                                class="claim__role"
                                :class="{ 'is-active': unbindMode === 'relationship' }"
                                hover-class="is-pressed"
                                @tap="unbindMode = 'relationship'"
                            >
                                <text class="claim__role-name">解除伴侣关系</text>
                                <text class="claim__role-sub">退出全部共同筹备婚礼</text>
                            </view>
                            <view
                                class="claim__role"
                                :class="{ 'is-active': unbindMode === 'wedding_member' }"
                                hover-class="is-pressed"
                                @tap="unbindMode = 'wedding_member'"
                            >
                                <text class="claim__role-name">仅退出本场婚礼</text>
                                <text class="claim__role-sub">不影响其他婚礼</text>
                            </view>
                        </view>

                        <view v-if="unbindLoading" class="claim__sk">
                            <base-skeleton :rows="3" />
                        </view>
                        <view v-else-if="unbindImpact?.weddings?.length" class="claim__impacts">
                            <view v-for="w in unbindImpact.weddings" :key="w.wedding_id" class="claim__impact">
                                <view class="claim__impact-head">
                                    <text class="claim__impact-title">{{ w.wedding_title }}</text>
                                    <text class="claim__impact-date t-num">{{ w.event_date || '待定' }}</text>
                                </view>
                                <text v-for="(line, i) in w.summary_lines" :key="i" class="claim__impact-line">
                                    {{ line }}
                                </text>
                            </view>
                        </view>

                        <view class="claim__fields">
                            <base-input
                                v-model="unbindReason"
                                label="解除说明（选填）"
                                placeholder="如：误绑定 / 更改联系人"
                                :maxlength="100"
                            />
                        </view>
                    </base-card>
                </template>

                <!-- 子页 A2：发起邀请 / 代办发双人认领卡 -->
                <template v-else-if="manageSub === 'invite'">
                    <base-card>
                        <template v-if="!managedWedding.can_send_claim_card && needChooseMyRole">
                            <text class="claim__sec-title">请选择你在本场婚礼的身份</text>
                            <view class="claim__roles">
                                <view
                                    class="claim__role"
                                    :class="{ 'is-active': myRole === 'groom' }"
                                    hover-class="is-pressed"
                                    @tap="myRole = 'groom'"
                                >
                                    <text class="claim__role-name">我是新郎</text>
                                    <text class="claim__role-sub">将邀请新娘加入</text>
                                </view>
                                <view
                                    class="claim__role"
                                    :class="{ 'is-active': myRole === 'bride' }"
                                    hover-class="is-pressed"
                                    @tap="myRole = 'bride'"
                                >
                                    <text class="claim__role-name">我是新娘</text>
                                    <text class="claim__role-sub">将邀请新郎加入</text>
                                </view>
                            </view>
                        </template>

                        <view v-else-if="managedWedding.can_send_claim_card" class="claim__notice claim__notice--info">
                            <tn-icon name="tips" :size="26" />
                            <view class="claim__notice-body">
                                <text class="claim__notice-title">代办转交双人认领卡</text>
                                <text class="claim__notice-desc">
                                    发给新郎或新娘本人认领后，筹备权限将移交给新人；你本人已支付款项的查询与退款保障独立保留。
                                </text>
                            </view>
                        </view>

                        <view class="claim__fields">
                            <base-input
                                v-model="expectedName"
                                label="对方称呼（选填）"
                                placeholder="如：陈曦"
                                :maxlength="20"
                            />
                            <base-input
                                v-model="expectedMobile"
                                label="对方手机号（选填，填写后将核验认领）"
                                type="number"
                                placeholder="11 位手机号，不填则由对方自行登录确认"
                                :maxlength="11"
                            />
                        </view>

                        <view v-if="createdCode" class="claim__code-box">
                            <view class="claim__code-head">
                                <text class="claim__code-title">邀请口令已生成</text>
                                <text class="claim__code-val t-num">{{ createdCode }}</text>
                            </view>
                            <text class="claim__sec-desc">
                                复制口令发给对方，或点击右上角转发本页面即可邀请对方登录确认。
                            </text>
                            <view class="claim__code-ops">
                                <base-button
                                    text="复制口令"
                                    variant="ink"
                                    size="sm"
                                    :block="false"
                                    @click="copyInviteCode(createdCode)"
                                />
                                <!-- #ifdef MP-WEIXIN -->
                                <button class="claim__share-btn press-spring" open-type="share">转发给对方</button>
                                <!-- #endif -->
                            </view>
                        </view>
                    </base-card>
                </template>

                <!-- 子页 A1：婚礼成员总览 -->
                <template v-else>
                    <base-card v-if="managedWedding.dispute_status === 1">
                        <view class="claim__notice claim__notice--danger">
                            <tn-icon name="lock" :size="26" />
                            <view class="claim__notice-body">
                                <text class="claim__notice-title">关系核实中 · 敏感操作已暂缓</text>
                                <text class="claim__notice-desc">{{
                                    managedWedding.dispute_reason || '平台正在核实归属，正常履约与本人出资查询不受影响。'
                                }}</text>
                            </view>
                        </view>
                    </base-card>

                    <base-card>
                        <view class="claim__hero">
                            <status-tag :label="managedWedding.binding_stage_text" tone="primary" size="sm" />
                            <text class="claim__title">{{ managedWedding.title || '我们的婚礼' }}</text>
                            <text class="claim__meta t-num">
                                {{ managedWedding.event_date || '婚期待定'
                                }}{{ managedWedding.venue_name ? ` · ${managedWedding.venue_name}` : '' }}
                            </text>
                        </view>

                        <view class="claim__members">
                            <view v-for="m in activeManagedMembers" :key="m.id" class="claim__member">
                                <view class="claim__member-av">
                                    <text class="claim__member-init">{{ (m.display_name || m.seat_role_label || '新').slice(0, 1) }}</text>
                                </view>
                                <view class="claim__member-body">
                                    <view class="claim__member-top">
                                        <text class="claim__member-name ellipsis">{{ m.display_name || m.seat_role_label }}</text>
                                        <status-tag :label="m.seat_role_label" :tone="m.seat_role === 'proxy' ? 'info' : 'primary'" size="sm" :dot="false" />
                                        <status-tag v-if="m.is_primary_contact" label="主联系人" tone="success" size="sm" :dot="false" />
                                    </view>
                                    <text class="claim__member-sub">{{ m.masked_mobile || '暂未留手机号' }}{{ m.is_self ? ' · 本人' : '' }}</text>
                                </view>
                                <view
                                    v-if="canSetPrimary(m)"
                                    class="claim__member-op hit-88"
                                    hover-class="is-pressed"
                                    @tap="handleSetPrimary(m)"
                                >
                                    <text class="claim__member-opt">设为主联</text>
                                </view>
                            </view>
                        </view>
                    </base-card>

                    <base-card v-if="pendingManagedCode">
                        <view class="claim__code-box">
                            <view class="claim__code-head">
                                <text class="claim__code-title">等待对方加入</text>
                                <text class="claim__code-val t-num">{{ pendingManagedCode }}</text>
                            </view>
                            <view class="claim__code-ops">
                                <base-button text="复制口令" variant="ink" size="sm" :block="false" @click="copyInviteCode(pendingManagedCode)" />
                                <base-button text="撤销邀请" variant="ghost" size="sm" :block="false" :loading="submitting" @click="handleRevokeInvite" />
                                <!-- #ifdef MP-WEIXIN -->
                                <button class="claim__share-btn press-spring" open-type="share">转发给对方</button>
                                <!-- #endif -->
                            </view>
                        </view>
                    </base-card>

                    <base-card>
                        <view class="claim__links">
                            <view
                                v-if="managedWedding.can_invite_partner || managedWedding.can_send_claim_card"
                                class="claim__link-row hit-88"
                                hover-class="is-pressed"
                                @tap="openInviteSub"
                            >
                                <text class="claim__link-label">
                                    {{ managedWedding.can_send_claim_card ? '发送双人认领卡给新人' : '邀请另一半共同筹备' }}
                                </text>
                                <tn-icon name="right" :size="24" />
                            </view>
                            <view class="claim__link-row hit-88" hover-class="is-pressed" @tap="goMyFunding">
                                <text class="claim__link-label">我的出资与退款保障</text>
                                <tn-icon name="right" :size="24" />
                            </view>
                            <view
                                v-if="managedWedding.can_unbind"
                                class="claim__link-row hit-88"
                                hover-class="is-pressed"
                                @tap="openUnbindSub"
                            >
                                <text class="claim__link-label claim__link-label--danger">解除伴侣关系 / 退出筹备</text>
                                <tn-icon name="right" :size="24" />
                            </view>
                        </view>
                    </base-card>
                </template>
            </template>

            <!-- ==================== 模式 B：邀请卡脱敏预览与认领 ==================== -->
            <template v-else>
                <base-card v-if="!activeCode || showCodeInput || !!loadError">
                    <text class="claim__sec-title">输入婚礼邀请口令</text>
                    <text class="claim__sec-desc">
                        粘贴来自伴侣、代办人或顾问发来的邀请口令，核对婚期与身份后本人确认加入。
                    </text>
                    <view class="claim__input-row">
                        <base-input v-model="manualCode" placeholder="请输入邀请口令" :maxlength="32" />
                        <base-button text="查看邀请" variant="ink" size="md" :loading="loading" @click="submitManualCode" />
                    </view>
                    <view class="claim__paste hit-88" hover-class="is-pressed" @tap="pasteInviteCode">
                        <text class="claim__paste-t">从剪贴板粘贴</text>
                    </view>
                </base-card>

                <view v-if="loading && activeCode" class="claim__sk">
                    <base-skeleton :rows="4" />
                </view>

                <base-empty
                    v-else-if="loadError"
                    status="error"
                    error-text="邀请信息暂不可用"
                    :desc="loadError"
                    @retry="loadPreview"
                />

                <template v-else-if="preview">
                    <base-card>
                        <view class="claim__hero">
                            <status-tag :label="preview.status_text" :tone="statusTone" size="sm" />
                            <text class="claim__title">{{ preview.wedding_title || '我们的婚礼' }}</text>
                            <text class="claim__meta t-num">
                                {{ preview.event_date || '婚期待定'
                                }}{{ preview.venue_name ? ` · ${preview.venue_name}` : '' }}
                            </text>
                            <text class="claim__inviter">
                                由 {{ preview.inviter_name || '对方' }}（{{ preview.inviter_role_label || '发起人' }}）发出
                            </text>
                        </view>
                        <view
                            v-if="!showCodeInput"
                            class="claim__switch-code hit-88"
                            hover-class="is-pressed"
                            @tap="reopenCodeInput"
                        >
                            <text class="claim__switch-code-t">更换其他邀请口令</text>
                        </view>
                    </base-card>

                    <base-card v-if="preview.already_joined">
                        <view class="claim__notice claim__notice--ok">
                            <tn-icon name="success" :size="28" />
                            <view class="claim__notice-body">
                                <text class="claim__notice-title">你已在本场婚礼中</text>
                                <text class="claim__notice-desc">
                                    当前身份：{{ preview.my_seat_role === 'bride' ? '新娘' : preview.my_seat_role === 'groom' ? '新郎' : '成员' }}。
                                </text>
                            </view>
                        </view>
                    </base-card>

                    <base-card v-else-if="isBlockedStatus">
                        <view class="claim__notice claim__notice--danger">
                            <tn-icon name="warning" :size="28" />
                            <view class="claim__notice-body">
                                <text class="claim__notice-title">{{ blockedTitle }}</text>
                                <text class="claim__notice-desc">
                                    {{ preview.conflict_reason || '请核实邀请来源，或联系发起人重新生成邀请口令。' }}
                                </text>
                            </view>
                        </view>
                    </base-card>

                    <template v-else>
                        <base-card v-if="preview.is_proxy_handover">
                            <view class="claim__notice claim__notice--info">
                                <tn-icon name="tips" :size="26" />
                                <view class="claim__notice-body">
                                    <text class="claim__notice-title">代办订单转交说明</text>
                                    <text class="claim__notice-desc">
                                        确认认领后，本场婚礼的备婚与管理权限将正式移交给你；代办人已付款项的退款进度与出资记录仍独立保留。
                                    </text>
                                </view>
                            </view>
                        </base-card>

                        <base-card>
                            <text class="claim__sec-title">确认你在本场婚礼的身份</text>
                            <view class="claim__roles">
                                <view
                                    v-for="role in roleOptions"
                                    :key="role.value"
                                    class="claim__role"
                                    :class="{ 'is-active': selectedRole === role.value, 'is-disabled': role.occupied }"
                                    :hover-class="role.occupied ? 'none' : 'is-pressed'"
                                    @tap="pickRole(role.value, role.occupied)"
                                >
                                    <text class="claim__role-name">{{ role.label }}</text>
                                    <text class="claim__role-sub">{{ role.occupied ? '席位已被占用' : '本人认领该席位' }}</text>
                                </view>
                            </view>

                            <view v-if="preview.requires_mobile_verify" class="claim__verify">
                                <tn-icon name="lock" :size="24" />
                                <text class="claim__verify-txt">
                                    本次认领需核验预留手机号（{{ preview.expected_mobile_masked }}）。
                                </text>
                            </view>

                            <view class="claim__fields">
                                <base-input v-model="displayName" label="婚礼中的称呼（选填）" placeholder="不填则使用账号昵称" :maxlength="20" />
                                <base-input v-model="contactMobile" label="业务联系手机号（选填）" type="number" placeholder="用于服务人员联络与手机号核验" :maxlength="11" />
                            </view>
                        </base-card>
                    </template>
                </template>
            </template>
        </view>

        <template #bottom>
            <bottom-bar v-if="showBottomBar">
                <template v-if="pageMode === 'manage' && manageSub === 'invite'">
                    <view class="claim__foot-pair">
                        <view class="claim__foot-sub">
                            <base-button text="返回" variant="ghost" size="lg" :disabled="submitting" @click="manageSub = 'overview'" />
                        </view>
                        <view class="claim__foot-main">
                            <base-button :text="createdCode ? '重新生成口令' : '生成邀请口令'" variant="ink" size="lg" :loading="submitting" @click="handleCreateInvite" />
                        </view>
                    </view>
                </template>
                <template v-else-if="pageMode === 'manage' && manageSub === 'unbind'">
                    <view class="claim__foot-pair">
                        <view class="claim__foot-sub">
                            <base-button text="返回" variant="ghost" size="lg" :disabled="submitting" @click="manageSub = 'overview'" />
                        </view>
                        <view class="claim__foot-main">
                            <base-button text="确认解除" variant="danger" size="lg" :loading="submitting" :disabled="unbindLoading" @click="handleConfirmUnbind" />
                        </view>
                    </view>
                </template>
                <template v-else-if="pageMode === 'claim'">
                    <view v-if="preview?.already_joined" class="claim__foot-single">
                        <base-button text="前往我的婚礼" variant="ink" size="lg" @click="goUserHome" />
                    </view>
                    <view v-else-if="!isLogin" class="claim__foot-single">
                        <base-button text="登录后确认加入婚礼" variant="ink" size="lg" @click="goLoginThenReturn" />
                    </view>
                    <view v-else class="claim__foot-pair">
                        <view class="claim__foot-sub">
                            <base-button text="暂不加入" variant="ghost" size="lg" :disabled="submitting" @click="handleReject" />
                        </view>
                        <view class="claim__foot-main">
                            <base-button text="本人确认加入" variant="ink" size="lg" :loading="submitting" :disabled="!selectedRole" @click="handleAccept" />
                        </view>
                    </view>
                </template>
            </bottom-bar>
        </template>
        <app-toast />
    </page-shell>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { onLoad, onShareAppMessage, onShow } from '@dcloudio/uni-app'
import type {
    UnbindImpactDto,
    WeddingInvitationPreviewDto,
    WeddingMemberDto,
    WeddingSummaryDto
} from '@shared/contracts'
import {
    acceptWeddingInvite,
    createWeddingInvite,
    getUnbindPreview,
    getWeddingSummary,
    previewWeddingInvite,
    rejectWeddingInvite,
    revokeWeddingInvite,
    setWeddingPrimaryContact,
    unbindWedding
} from '@/api/wedding-relation'
import { useUserStore } from '@/stores/user'
import { useBadgeStore } from '@/stores/badge'
import cache from '@/utils/cache'
import { BACK_URL, BACK_URL_AT } from '@/enums/constantEnums'
import { navigate } from '@/utils/link'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'

const userStore = useUserStore()
const badgeStore = useBadgeStore()

const pageMode = ref<'manage' | 'claim'>('claim')
const manageSub = ref<'overview' | 'invite' | 'unbind'>('overview')
const manageLoading = ref(false)
const managedWeddingId = ref(0)
const managedOrderId = ref(0)
const managedWedding = ref<WeddingSummaryDto | null>(null)
const myRole = ref<'groom' | 'bride'>('groom')
const expectedName = ref('')
const expectedMobile = ref('')
const createdCode = ref('')
const unbindLoading = ref(false)
const unbindImpact = ref<UnbindImpactDto | null>(null)
const unbindMode = ref<'relationship' | 'wedding_member'>('relationship')
const unbindReason = ref('')

const activeCode = ref('')
const manualCode = ref('')
const showCodeInput = ref(false)
const loading = ref(false)
const loadError = ref('')
const preview = ref<WeddingInvitationPreviewDto | null>(null)
const selectedRole = ref<'groom' | 'bride' | ''>('')
const displayName = ref('')
const contactMobile = ref('')
const submitting = ref(false)
let loadedOnce = false

const isLogin = computed(() => userStore.isLogin)
const pageTitle = computed(() => {
    if (pageMode.value === 'manage') {
        if (manageSub.value === 'invite') return '邀请与双人认领'
        if (manageSub.value === 'unbind') return '解除绑定告知'
        return '我们的婚礼成员'
    }
    return '认领与加入婚礼'
})

const activeManagedMembers = computed(() =>
    (managedWedding.value?.members || []).filter((m) => m.member_status !== 'exited')
)
const pendingManagedCode = computed(
    () => createdCode.value || managedWedding.value?.pending_invitation_code || ''
)
const needChooseMyRole = computed(() => {
    const r = String(managedWedding.value?.my_seat_role || '')
    return r !== 'groom' && r !== 'bride'
})

const isBlockedStatus = computed(() => {
    const st = preview.value?.status
    return st === 'expired' || st === 'revoked' || st === 'rejected' || st === 'conflict' || st === 'accepted'
})
const blockedTitle = computed(() => {
    const st = preview.value?.status
    if (st === 'conflict') return '认领存在归属冲突 · 已交由核实'
    if (st === 'expired') return '该邀请口令已过期'
    if (st === 'revoked') return '发起人已撤销该邀请'
    if (st === 'rejected') return '该邀请已被拒绝'
    if (st === 'accepted') return '该邀请已完成认领'
    return '当前无法认领'
})
const statusTone = computed<'primary' | 'success' | 'warning' | 'danger' | 'neutral'>(() => {
    const st = preview.value?.status
    if (st === 'accepted') return 'success'
    if (st === 'conflict') return 'danger'
    if (st === 'expired' || st === 'revoked' || st === 'rejected') return 'neutral'
    return 'primary'
})
const roleOptions = computed(() => {
    const available = new Set(preview.value?.available_roles || [])
    const occupied = new Set(preview.value?.occupied_roles || [])
    return [
        { value: 'groom' as const, label: '新郎', occupied: occupied.has('groom') || (available.size > 0 && !available.has('groom')) },
        { value: 'bride' as const, label: '新娘', occupied: occupied.has('bride') || (available.size > 0 && !available.has('bride')) }
    ]
})

const showBottomBar = computed(() => {
    if (pageMode.value === 'manage') {
        return manageSub.value === 'invite' || manageSub.value === 'unbind'
    }
    if (!preview.value || loading.value || !!loadError.value) return false
    if (preview.value.already_joined) return true
    return !isBlockedStatus.value
})

async function loadManage() {
    if (!isLogin.value) return
    manageLoading.value = true
    try {
        const res = await getWeddingSummary()
        const list = res?.weddings || []
        managedWedding.value =
            list.find((w) => w.id === managedWeddingId.value) || res?.active_wedding || list[0] || null
    } finally {
        manageLoading.value = false
    }
}

function canSetPrimary(m: WeddingMemberDto) {
    if (!managedWedding.value || managedWedding.value.dispute_status === 1 || m.is_primary_contact) return false
    return m.seat_role === 'groom' || m.seat_role === 'bride'
}

async function handleSetPrimary(m: WeddingMemberDto) {
    if (!managedWedding.value || submitting.value) return
    submitting.value = true
    try {
        await setWeddingPrimaryContact({ wedding_id: managedWedding.value.id, member_id: m.id })
        toast.success('主联系人已更新')
        await loadManage()
    } catch (e: any) {
        toast.error(e?.message || '更新失败')
    } finally {
        submitting.value = false
    }
}

function openInviteSub() {
    createdCode.value = managedWedding.value?.pending_invitation_code || ''
    myRole.value = managedWedding.value?.my_seat_role === 'bride' ? 'bride' : 'groom'
    manageSub.value = 'invite'
}

async function openUnbindSub() {
    manageSub.value = 'unbind'
    unbindLoading.value = true
    try {
        unbindImpact.value = await getUnbindPreview(managedWedding.value?.id)
    } catch {
        unbindImpact.value = null
    } finally {
        unbindLoading.value = false
    }
}

async function handleCreateInvite() {
    if (!managedWedding.value || submitting.value) return
    const mobile = expectedMobile.value.trim()
    if (mobile && !/^1\d{10}$/.test(mobile)) {
        toast.info('请输入正确的 11 位手机号，或留空')
        return
    }
    submitting.value = true
    try {
        const isProxy = Boolean(managedWedding.value.can_send_claim_card)
        const resolvedRole =
            managedWedding.value.my_seat_role === 'groom' || managedWedding.value.my_seat_role === 'bride'
                ? (managedWedding.value.my_seat_role as 'groom' | 'bride')
                : myRole.value
        const res = await createWeddingInvite({
            wedding_id: managedWedding.value.id,
            order_id: managedOrderId.value || managedWedding.value.primary_order_id || undefined,
            invite_kind: isProxy ? 'dual_claim' : 'partner',
            my_role: isProxy ? '' : resolvedRole,
            target_role: isProxy ? 'any' : resolvedRole === 'groom' ? 'bride' : 'groom',
            expected_name: expectedName.value.trim() || undefined,
            expected_mobile: mobile || undefined,
            force_new: Boolean(createdCode.value)
        })
        createdCode.value = res.invite_code
        haptic('light', 'wedding-invite')
        toast.success('邀请口令已生成')
        await loadManage()
    } catch (e: any) {
        toast.error(e?.message || '生成邀请失败')
    } finally {
        submitting.value = false
    }
}

async function handleRevokeInvite() {
    if (!pendingManagedCode.value || submitting.value) return
    submitting.value = true
    try {
        await revokeWeddingInvite(pendingManagedCode.value)
        createdCode.value = ''
        toast.success('已撤销邀请')
        await loadManage()
    } catch (e: any) {
        toast.error(e?.message || '撤销失败')
    } finally {
        submitting.value = false
    }
}

async function handleConfirmUnbind() {
    if (!managedWedding.value || submitting.value) return
    submitting.value = true
    try {
        await unbindWedding({
            mode: unbindMode.value,
            wedding_id: unbindMode.value === 'wedding_member' ? managedWedding.value.id : undefined,
            reason: unbindReason.value.trim() || undefined
        })
        haptic('medium', 'wedding-unbind')
        badgeStore.invalidate()
        toast.success('已解除关系，本人出资记录已保留')
        manageSub.value = 'overview'
        await loadManage()
    } catch (e: any) {
        toast.error(e?.message || '解除失败')
    } finally {
        submitting.value = false
    }
}

function switchToClaimInput() {
    pageMode.value = 'claim'
    showCodeInput.value = true
}

function reopenCodeInput() {
    showCodeInput.value = true
    manualCode.value = activeCode.value
}

function pasteInviteCode() {
    uni.getClipboardData({
        success: (res: any) => {
            const text = String(res?.data || '').trim()
            if (!text) {
                toast.info('剪贴板暂无内容')
                return
            }
            manualCode.value = text
        },
        fail: () => {
            toast.info('未能读取剪贴板')
        }
    })
}

function copyInviteCode(code: string) {
    uni.setClipboardData({
        data: code,
        success: () => toast.success('邀请口令已复制，发给另一半即可认领')
    })
}

function goMyFunding() {
    navigate({ path: '/packages/pkg-user/pages/funding/funding' })
}

function pickRole(role: 'groom' | 'bride', occupied: boolean) {
    if (occupied) {
        toast.info('该席位已被认领，请选择另一席位')
        return
    }
    selectedRole.value = role
}

async function loadPreview() {
    if (!activeCode.value) return
    loading.value = true
    loadError.value = ''
    try {
        const res = await previewWeddingInvite(activeCode.value)
        preview.value = res
        showCodeInput.value = false
        const avail = Array.isArray(res.available_roles) ? res.available_roles : []
        if (avail.length === 1) selectedRole.value = avail[0]
        else if (selectedRole.value && !avail.includes(selectedRole.value)) selectedRole.value = ''
    } catch (e: any) {
        preview.value = null
        loadError.value = e?.message || '邀请口令无效或已过期'
    } finally {
        loading.value = false
    }
}

function submitManualCode() {
    const code = manualCode.value.trim()
    if (!code) {
        toast.info('请输入邀请口令')
        return
    }
    activeCode.value = code
    void loadPreview()
}

function goLoginThenReturn() {
    const target = `/packages/pkg-wedding/pages/claim/claim?code=${encodeURIComponent(activeCode.value)}`
    cache.set(BACK_URL, target)
    cache.set(BACK_URL_AT, Date.now())
    uni.navigateTo({ url: '/pages/login/login' })
}

async function handleAccept() {
    if (submitting.value || !activeCode.value) return
    if (!selectedRole.value) {
        toast.info('请选择你在本场婚礼的身份')
        return
    }
    const mobile = contactMobile.value.trim()
    if (mobile && !/^1\d{10}$/.test(mobile)) {
        toast.info('请输入正确的 11 位手机号，或留空')
        return
    }
    submitting.value = true
    try {
        haptic('medium', 'wedding-claim-accept')
        await acceptWeddingInvite({
            code: activeCode.value,
            seat_role: selectedRole.value,
            display_name: displayName.value.trim() || undefined,
            contact_mobile: mobile || undefined
        })
        badgeStore.invalidate()
        toast.success('已加入共同婚礼')
        setTimeout(() => goUserHome(), 600)
    } catch (e: any) {
        toast.error(e?.message || '确认加入失败')
        void loadPreview()
    } finally {
        submitting.value = false
    }
}

async function handleReject() {
    if (submitting.value || !activeCode.value) return
    submitting.value = true
    try {
        await rejectWeddingInvite(activeCode.value)
        toast.info('已拒绝该邀请')
        void loadPreview()
    } catch (e: any) {
        toast.error(e?.message || '操作失败')
    } finally {
        submitting.value = false
    }
}

function goUserHome() {
    uni.switchTab({ url: '/pages/user/user' })
}

onLoad((options: any) => {
    const code = String(options?.code || options?.invite_code || '').trim()
    managedWeddingId.value = Number(options?.wedding_id || 0)
    managedOrderId.value = Number(options?.order_id || 0)
    if (options?.mode === 'manage' && isLogin.value) {
        pageMode.value = 'manage'
        void loadManage()
    } else if (code) {
        pageMode.value = 'claim'
        activeCode.value = code
        manualCode.value = code
        void loadPreview()
    } else {
        pageMode.value = 'claim'
        showCodeInput.value = true
        if (isLogin.value) void loadManage()
    }
    loadedOnce = true
})

onShow(() => {
    if (!loadedOnce) return
    if (pageMode.value === 'manage') void loadManage()
    else if (activeCode.value) void loadPreview()
})

onShareAppMessage(() => {
    const shareCode = pendingManagedCode.value || activeCode.value
    const title = managedWedding.value?.title || preview.value?.wedding_title
    return {
        title: title ? `邀请你共同筹备「${title}」` : '邀请你加入我们的婚礼共同筹备',
        path: shareCode
            ? `/packages/pkg-wedding/pages/claim/claim?code=${encodeURIComponent(shareCode)}`
            : '/packages/pkg-wedding/pages/claim/claim'
    }
})
</script>

<style lang="scss" scoped>
.claim {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding: var(--sp-3) var(--page-gutter) var(--sp-6);
}
.claim__tabs {
    display: flex;
    gap: var(--sp-2);
    padding: var(--sp-1);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
}
.claim__tab {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    &.is-active { background: var(--c-surface); box-shadow: var(--shadow-card); }
}
.claim__tab-t { font-size: var(--fs-md); font-weight: var(--fw-medium); color: var(--c-ink); }
.claim__sk { padding: var(--sp-3) 0; }
.claim__sec-title { display: block; font-size: var(--fs-lg); font-weight: var(--fw-semibold); color: var(--c-ink); margin-bottom: var(--sp-1); }
.claim__sec-desc { display: block; font-size: var(--fs-xs); color: var(--c-ink-2); line-height: var(--lh-body); margin-bottom: var(--sp-3); }
.claim__input-row, .claim__fields, .claim__members, .claim__impacts { display: flex; flex-direction: column; gap: var(--sp-2); }
.claim__members { margin-top: var(--sp-3); }
.claim__hero { display: flex; flex-direction: column; align-items: flex-start; gap: var(--sp-2); }
.claim__title { font-size: var(--fs-xl); font-weight: var(--fw-semibold); color: var(--c-ink); }
.claim__meta { font-size: var(--fs-md); color: var(--c-ink-2); }
.claim__inviter { font-size: var(--fs-xs); color: var(--c-ink-3); }
.claim__notice {
    display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md);
    &--ok { background: var(--c-success-bg); color: var(--c-success); }
    &--info { background: var(--c-info-bg); color: var(--c-info); }
    &--warn { background: var(--c-warning-bg); color: var(--c-warning); }
    &--danger { background: var(--c-danger-bg); color: var(--c-danger); }
}
.claim__notice-body { flex: 1; display: flex; flex-direction: column; gap: var(--sp-1); }
.claim__notice-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
.claim__notice-desc { font-size: var(--fs-xs); line-height: var(--lh-body); }
.claim__member {
    display: flex; align-items: center; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md); background: var(--c-surface-2);
}
.claim__member-av {
    width: 64rpx; height: 64rpx; border-radius: var(--r-pill); background: var(--c-brand-bg); color: var(--c-brand-text);
    display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.claim__member-init { font-size: var(--fs-md); font-weight: var(--fw-semibold); }
.claim__member-body { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: var(--sp-1); }
.claim__member-top { display: flex; align-items: center; gap: var(--sp-1); flex-wrap: wrap; }
.claim__member-name { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.claim__member-sub { font-size: var(--fs-xs); color: var(--c-ink-3); }
.claim__member-op { display: flex; align-items: center; padding: 0 var(--sp-1); }
.claim__member-opt { font-size: var(--fs-xs); color: var(--c-brand-text); font-weight: var(--fw-medium); }
.claim__code-box {
    margin-top: var(--sp-2); padding: var(--sp-3); border-radius: var(--r-md);
    background: var(--c-brand-bg); border: 1rpx solid var(--c-primary-border); display: flex; flex-direction: column; gap: var(--sp-2);
}
.claim__code-head { display: flex; align-items: center; justify-content: space-between; }
.claim__code-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.claim__code-val { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-brand-text); letter-spacing: 2rpx; }
.claim__code-ops { display: flex; gap: var(--sp-2); flex-wrap: wrap; align-items: center; }
.claim__share-btn {
    margin: 0;
    padding: 0 var(--sp-3);
    height: 64rpx;
    line-height: 1;
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    border: 1rpx solid var(--c-primary-border);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    box-sizing: border-box;
    &::after { border: none; }
}
.claim__paste {
    margin-top: var(--sp-2);
    display: inline-flex;
    align-items: center;
    align-self: flex-start;
}
.claim__paste-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-brand-text);
}
.claim__switch-code {
    margin-top: var(--sp-2);
    display: flex;
    align-items: center;
    width: 100%;
}
.claim__switch-code-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-brand-text);
}
.claim__links { display: flex; flex-direction: column; }
.claim__link-row {
    display: flex; align-items: center; justify-content: space-between; padding: var(--sp-2) 0;
    border-bottom: 1rpx solid var(--c-line); color: var(--c-ink);
    &:last-child { border-bottom: none; }
}
.claim__link-label { font-size: var(--fs-md); font-weight: var(--fw-medium); &--danger { color: var(--c-danger); } }
.claim__roles { display: flex; gap: var(--sp-2); margin: var(--sp-2) 0 var(--sp-3); }
.claim__role {
    flex: 1; padding: var(--sp-3); border-radius: var(--r-md); border: 1rpx solid var(--c-line); background: var(--c-surface);
    display: flex; flex-direction: column; gap: var(--sp-1);
    &.is-active { border-color: var(--c-brand); background: var(--c-brand-bg); }
    &.is-disabled { opacity: 0.45; }
}
.claim__role-name { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.claim__role-sub { font-size: var(--fs-xs); color: var(--c-ink-3); }
.claim__verify {
    display: flex; align-items: flex-start; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-sm); background: var(--c-warning-bg); color: var(--c-warning); margin-bottom: var(--sp-3);
}
.claim__verify-txt { flex: 1; font-size: var(--fs-xs); line-height: var(--lh-body); }
.claim__impact {
    padding: var(--sp-3); border-radius: var(--r-md); background: var(--c-surface-2); display: flex; flex-direction: column; gap: var(--sp-1);
}
.claim__impact-head { display: flex; align-items: center; justify-content: space-between; }
.claim__impact-title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.claim__impact-date { font-size: var(--fs-xs); color: var(--c-ink-3); }
.claim__impact-line { font-size: var(--fs-xs); color: var(--c-ink-2); line-height: var(--lh-body); }
.claim__foot-single { width: 100%; }
.claim__foot-pair { width: 100%; display: flex; gap: var(--sp-2); }
.claim__foot-sub { width: 36%; }
.claim__foot-main { flex: 1; }
</style>
