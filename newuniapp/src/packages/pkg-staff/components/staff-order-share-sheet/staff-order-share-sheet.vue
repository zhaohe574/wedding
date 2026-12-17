<template>
    <snap-sheet
        :model-value="modelValue"
        :title="sheetTitle"
        initial-snap="half"
        :enable-full="true"
        @update:model-value="emit('update:modelValue', $event)"
    >
        <!-- V11 分层转发四类对象切换（先选接收对象，再选用途） -->
        <view class="tier-tabs">
            <view
                v-for="tab in TIER_TABS"
                :key="tab.key"
                class="tier-tab"
                :class="{ 'is-active': activeTier === tab.key }"
                hover-class="is-pressed"
                @tap="activeTier = tab.key"
            >
                <text class="tier-tab__t">{{ tab.label }}</text>
            </view>
        </view>

        <!-- 分类 1：发给新人（含双人认领卡创建与转发解耦、订单、问卷、备婚协同） -->
        <view v-if="activeTier === 'couple'" class="block">
            <view v-if="!isCommercial" class="claim-card">
                <view class="claim-card__main">
                    <text class="share-row__title">双人认领卡（不重复建单）</text>
                    <text class="share-row__desc">
                        {{ claimCode ? `待分享口令 ${claimCode}，取消转发不重复创建` : '生成后发给新郎/新娘各自登录本人认领' }}
                    </text>
                </view>
                <button
                    v-if="claimCode"
                    class="claim-card__btn"
                    open-type="share"
                    :data-share-path="claimSharePayload.path"
                    :data-share-title="claimSharePayload.title"
                    @tap="onPrepare(claimSharePayload)"
                >
                    <text class="claim-card__btn-t">转发认领</text>
                </button>
                <view v-else class="claim-card__btn" hover-class="is-pressed" @tap="createClaimCard">
                    <text class="claim-card__btn-t">{{ issuingClaim ? '生成中…' : '创建认领' }}</text>
                </view>
            </view>
            <button
                class="share-row"
                open-type="share"
                :data-share-path="orderPayPayload.path"
                :data-share-title="orderPayPayload.title"
                :data-share-image="orderPayPayload.imageUrl || ''"
                @tap="onPrepare(orderPayPayload)"
            >
                <view class="share-row__icon">
                    <tn-icon name="receipt" :size="34" />
                </view>
                <view class="share-row__main">
                    <view class="share-row__line">
                        <text class="share-row__title">订单详情</text>
                        <text v-if="target?.isUnpaid" class="tag tag--gold">待付款</text>
                    </view>
                    <text class="share-row__desc">在线支付</text>
                </view>
                <tn-icon class="share-row__act" name="share" :size="28" />
            </button>

            <template v-if="!isCommercial">
                <button
                    v-if="questionnaireReady"
                    class="share-row"
                    open-type="share"
                    :data-share-path="questionnairePayload.path"
                    :data-share-title="questionnairePayload.title"
                    :data-share-image="questionnairePayload.imageUrl || ''"
                    @tap="onPrepare(questionnairePayload)"
                >
                    <view class="share-row__icon">
                        <tn-icon name="notebook" :size="34" />
                    </view>
                    <view class="share-row__main">
                        <view class="share-row__line">
                            <text class="share-row__title">新人问卷</text>
                            <text class="tag" :class="sending ? 'tag--muted' : ''">
                                {{ questionnaireBadge }}
                            </text>
                        </view>
                        <text class="share-row__desc">点击转发给新人填写</text>
                    </view>
                    <tn-icon class="share-row__act" name="share" :size="28" />
                </button>

                <view
                    v-else-if="target?.canSendQuestionnaire"
                    class="share-row is-plain"
                    hover-class="is-pressed"
                    @tap="sendQuestionnaire"
                >
                    <view class="share-row__icon">
                        <tn-icon name="notebook" :size="34" />
                    </view>
                    <view class="share-row__main">
                        <text class="share-row__title">发放并转发问卷</text>
                    </view>
                    <text class="share-row__action">{{ sending ? '发送中…' : '发放' }}</text>
                </view>
            </template>
        </view>

        <!-- 区块 2：备婚协同（归属「发给新人」） -->
        <view v-if="activeTier === 'couple' && !isCommercial" class="block">
            <text class="block__title">备婚协同</text>
            <view v-if="loading && !hub" class="grid">
                <view v-for="n in 4" :key="n" class="sk sk--card" />
            </view>
            <view v-else-if="!shareToken" class="retry" hover-class="is-pressed" @tap="loadHub">
                <tn-icon name="warning" :size="26" />
                <text class="retry__text">协同链接未就绪，点击重试</text>
            </view>
            <view v-else class="grid">
                <button
                    v-for="card in prepCards"
                    :key="card.target"
                    class="grid-card"
                    open-type="share"
                    :data-share-path="card.payload.path"
                    :data-share-title="card.payload.title"
                    :data-share-image="card.payload.imageUrl || ''"
                    @tap="onPrepare(card.payload)"
                >
                    <view class="grid-card__head">
                        <tn-icon :name="card.icon" :size="32" />
                        <text v-if="card.badge" class="tag">{{ card.badge }}</text>
                    </view>
                    <text class="grid-card__label">{{ card.label }}</text>
                </button>
            </view>
        </view>

        <!-- 分类 2：发给亲友（亲友任务卡 + 致辞邀请） -->
        <view v-if="activeTier === 'kin' && !isCommercial && shareToken" class="block">
            <view class="block__head">
                <text class="block__title">亲友专属卡</text>
                <view class="seg">
                    <view
                        v-for="item in KIN_SIDES"
                        :key="item.value"
                        class="seg__item"
                        :class="{ 'is-active': kinSide === item.value }"
                        @tap="kinSide = item.value"
                    >
                        <text class="seg__text">{{ item.label }}</text>
                    </view>
                </view>
            </view>
            <view class="grid">
                <button
                    v-for="card in kinCards"
                    :key="card.option.value"
                    class="grid-card"
                    open-type="share"
                    :data-share-path="card.payload.path"
                    :data-share-title="card.payload.title"
                    :data-share-image="card.payload.imageUrl || ''"
                    @tap="onPrepare(card.payload)"
                >
                    <view class="grid-card__head">
                        <tn-icon :name="card.icon" :size="32" />
                        <text class="grid-card__mark">{{ card.option.mark }}</text>
                    </view>
                    <text class="grid-card__label">{{ card.label }}</text>
                </button>
            </view>
        </view>

        <!-- 区块 4：邀请写致辞（归属「发给亲友」） -->
        <view v-if="activeTier === 'kin' && !isCommercial && shareToken" class="block">
            <text class="block__title">邀请写致辞</text>
            <view class="chips">
                <button
                    v-for="card in speechCards"
                    :key="card.option.value"
                    class="chip"
                    open-type="share"
                    :data-share-path="card.payload.path"
                    :data-share-title="card.payload.title"
                    :data-share-image="card.payload.imageUrl || ''"
                    @tap="onPrepare(card.payload)"
                >
                    <text class="chip__text">{{ card.label }}</text>
                </button>
            </view>
        </view>

        <!-- 分类 3：服务团队 / 分类 4：对外展示 -->
        <view v-if="activeTier === 'team' && !isCommercial" class="block">
            <view class="share-row is-plain" hover-class="is-pressed" @tap="openLiveCockpit">
                <view class="share-row__icon"><tn-icon name="calendar" :size="34" /></view>
                <view class="share-row__main">
                    <text class="share-row__title">现场执行台</text>
                    <text class="share-row__desc">仅限本场已授权服务人员进入执行</text>
                </view>
                <tn-icon name="right" :size="24" />
            </view>
            <view class="share-row is-plain" hover-class="is-pressed" @tap="openInteractConsole">
                <view class="share-row__icon"><tn-icon name="share" :size="34" /></view>
                <view class="share-row__main">
                    <text class="share-row__title">现场互动 · 投屏链接与控场</text>
                    <text class="share-row__desc">导播主控台链接、多屏投屏与中奖核销</text>
                </view>
                <tn-icon name="right" :size="24" />
            </view>
        </view>

        <view v-if="activeTier === 'public'" class="block">
            <view v-if="pcPrepUrl" class="pc-entry" hover-class="is-pressed" @tap="copyPcLink">
                <tn-icon name="computer" :size="28" />
                <text class="pc-entry__text">复制电脑版备婚链接</text>
            </view>
        </view>
    </snap-sheet>
</template>

<script setup lang="ts">
/**
 * 服务人员订单「统一转发」抽屉。
 *
 * 抽屉里所有可转发项都是原生 `<button open-type="share">`：微信点击时会把
 * `data-share-*` 同步交给页面 `onShareAppMessage(res)`，页面侧再经
 * `resolveOrderShareMessage` 读出，避免「点转发时异步载荷还没写好」的丢卡。
 *
 * 新人协同区块依赖订单级分享令牌（`workspace.couple_share_token`）：
 * 令牌未就绪时只给一条重试入口，不渲染必然打开失败的卡片。
 */
import { computed, ref, watch } from 'vue'
import { getWeddingCoupleHub, type WeddingCoupleHub } from '@/api/wedding-workspace'
import { sendStaffCoupleQuestionnaire } from '@/api/staff'
import { issueStaffClaimCard } from '@/api/wedding-relation'
import { toast } from '@/composables/useToast'
import type { StaffOrderShareTarget } from '../../composables/useStaffOrderShare'
import {
    buildOrderPaymentSharePayload,
    buildQuestionnaireSharePayload,
    buildWeddingSharePayload,
    formatWeddingCoupleNames,
    WEDDING_KIN_SHARE_OPTIONS,
    WEDDING_SPEECH_SHARE_OPTIONS,
    type WeddingKinSide,
    type WeddingShareContext,
    type WeddingSharePayload,
    type WeddingShareTarget
} from '@/utils/wedding-share'

const props = defineProps<{
    modelValue: boolean
    target: StaffOrderShareTarget | null
}>()

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'prepare-share', payload: WeddingSharePayload): void
    (e: 'questionnaire-sent', orderId: number): void
}>()

/** 订单 → 主舱数据缓存：再次打开先秒出旧数据，再静默刷新 */
const hubCache = new Map<number, WeddingCoupleHub>()

const KIN_SIDES: Array<{ value: WeddingKinSide; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: '男方' },
    { value: 'bride', label: '女方' }
]

const TIER_TABS = [
    { key: 'couple' as const, label: '发给新人' },
    { key: 'kin' as const, label: '亲友' },
    { key: 'team' as const, label: '服务团队' },
    { key: 'public' as const, label: '对外展示' }
]
const activeTier = ref<'couple' | 'kin' | 'team' | 'public'>('couple')
const claimCode = ref('')
const issuingClaim = ref(false)
const sheetTitle = computed(() => {
    if (activeTier.value === 'kin') return '发给亲友'
    if (activeTier.value === 'team') return '服务团队协同'
    if (activeTier.value === 'public') return '对外展示与链接'
    return '发送给新人'
})
const claimSharePayload = computed<WeddingSharePayload>(() => ({
    title: coupleNames.value ? `邀请你认领「${coupleNames.value}」的共同婚礼` : '邀请你认领共同婚礼档案',
    path: `/packages/pkg-wedding/pages/claim/claim?code=${encodeURIComponent(claimCode.value)}`
}))

async function createClaimCard() {
    if (!orderId.value || issuingClaim.value) return
    issuingClaim.value = true
    try {
        const res = await issueStaffClaimCard({ order_id: orderId.value })
        claimCode.value = res.invite_code
        toast.success('双人认领卡已就绪，点击「转发认领」即可发送')
    } catch (e: any) {
        toast.error(e?.message || '生成认领卡失败')
    } finally {
        issuingClaim.value = false
    }
}

function openLiveCockpit() {
    if (!orderId.value) return
    emit('update:modelValue', false)
    uni.navigateTo({ url: `/packages/pkg-wedding/pages/live-cockpit/live-cockpit?order_id=${orderId.value}` })
}

function openInteractConsole() {
    if (!orderId.value) return
    emit('update:modelValue', false)
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/interact-console/interact-console?order_id=${orderId.value}&tab=links`
    })
}

const hub = ref<WeddingCoupleHub | null>(null)
const loading = ref(false)
const sending = ref(false)
const kinSide = ref<WeddingKinSide>('all')
const localTaskId = ref(0)
const localStatus = ref(-1)
const localStatusDesc = ref('')
const localSendStatus = ref(0)

const isCommercial = computed(() => Boolean(props.target?.isCommercial))
const orderId = computed(() => Number(props.target?.orderId || 0))
const shareToken = computed(() => String(hub.value?.workspace?.couple_share_token || '').trim())
const pcPrepUrl = computed(() => String(hub.value?.pc_prep_url || '').trim())

const coupleNames = computed(() =>
    formatWeddingCoupleNames(
        hub.value?.workspace?.groom_name,
        hub.value?.workspace?.bride_name
    )
)

const customerName = computed(() => coupleNames.value || String(props.target?.customerName || ''))

const shareCtx = computed<WeddingShareContext>(() => ({
    token: shareToken.value,
    orderId: orderId.value,
    groomName: hub.value?.workspace?.groom_name,
    brideName: hub.value?.workspace?.bride_name,
    coupleNames: props.target?.customerName,
    coverUrl: hub.value?.workspace?.rehearsal_cover_url,
    imageUrls: [hub.value?.workspace?.memorial_photos?.[0]]
}))

const orderPayPayload = computed(() =>
    buildOrderPaymentSharePayload(orderId.value, {
        customerName: customerName.value,
        isUnpaid: Boolean(props.target?.isUnpaid),
        coverUrl: hub.value?.workspace?.rehearsal_cover_url
    })
)

const questionnairePayload = computed(() =>
    buildQuestionnaireSharePayload(localTaskId.value, {
        customerName: customerName.value,
        coverUrl: hub.value?.workspace?.rehearsal_cover_url
    })
)

/** 已发放且未取消/未过期的问卷才有现成任务可转发（send_status 1=已发 / 2=通知失败但任务可见） */
const questionnaireReady = computed(
    () =>
        localTaskId.value > 0 &&
        (localSendStatus.value === 1 || localSendStatus.value === 2) &&
        localStatus.value !== 2 &&
        localStatus.value !== 4
)
const questionnaireBadge = computed(() => {
    if (localStatusDesc.value) return localStatusDesc.value
    if (localStatus.value === 1) return '已提交'
    if (localStatus.value === 3) return '已查看'
    return '待填写'
})

const rehearsalBadge = computed(() => {
    const rehearsal = hub.value?.rehearsal
    if (!rehearsal) return ''
    if (Number(rehearsal.confirmed_version || 0) > 0 || rehearsal.is_locked) return '已定稿'
    if (rehearsal.ceremony_status === 'published') return '待确认'
    return '编排中'
})

const memorialPublished = computed(() => hub.value?.memorial_summary?.status === 'published')

const prepCards = computed(() => {
    const items: Array<{
        label: string
        icon: string
        target: WeddingShareTarget
        badge?: string
    }> = [
        { label: '专属备婚空间', icon: 'star-fill', target: 'couple_hub' },
        {
            label: '听觉彩排',
            icon: 'headset',
            target: 'audio_rehearsal',
            badge: rehearsalBadge.value
        },
        { label: '全天时间轴', icon: 'clock', target: 'couple_timeline' },
        { label: '备婚物资', icon: 'image', target: 'materials' },
        { label: '致辞誓言', icon: 'chat', target: 'speech' },
        { label: '称呼与避讳', icon: 'notebook', target: 'couple_meta' }
    ]
    if (memorialPublished.value) {
        items.push({
            label: '声音纪念卡',
            icon: 'music-fill',
            target: 'memorial_card',
            badge: '已点亮'
        })
    }
    return items.map((item) => ({
        ...item,
        payload: buildWeddingSharePayload(item.target, shareCtx.value)
    }))
})

const KIN_ICONS: Record<string, string> = {
    parents: 'star-fill',
    car_captain: 'map',
    bridesmaid: 'star-fill',
    chief: 'medal'
}

const kinCards = computed(() =>
    WEDDING_KIN_SHARE_OPTIONS.map((option) => ({
        option,
        icon: KIN_ICONS[option.value] || 'star-fill',
        label:
            option.value === 'parents' && kinSide.value !== 'all'
                ? kinSide.value === 'groom'
                    ? '男方父母卡'
                    : '女方父母卡'
                : option.value === 'bridesmaid' && kinSide.value !== 'all'
                  ? kinSide.value === 'groom'
                      ? '伴郎团卡'
                      : '伴娘团卡'
                  : option.label,
        payload: buildWeddingSharePayload('kin_card', {
            ...shareCtx.value,
            kinRole: option.value,
            kinSide: kinSide.value
        })
    }))
)

const speechCards = computed(() =>
    WEDDING_SPEECH_SHARE_OPTIONS.map((option) => ({
        option,
        label: option.label,
        payload: buildWeddingSharePayload('speech_invite', {
            ...shareCtx.value,
            speechRole: option.value
        })
    }))
)

function applyTarget(): void {
    const questionnaire = props.target?.questionnaire
    localTaskId.value = Number(questionnaire?.task_id || 0)
    localStatus.value = questionnaire?.status != null ? Number(questionnaire.status) : -1
    localStatusDesc.value = String(questionnaire?.status_desc || '').trim()
    localSendStatus.value = Number(questionnaire?.send_status || 0)
}

async function fetchHub(id: number, silent: boolean): Promise<void> {
    try {
        const data = await getWeddingCoupleHub({ order_id: id })
        hub.value = data
        hubCache.set(id, data)
    } catch (err: any) {
        if (!silent && !hub.value) {
            toast.error(String(err?.message || '协同链接加载失败'))
        }
    } finally {
        if (!silent) loading.value = false
    }
}

async function loadHub(): Promise<void> {
    const id = orderId.value
    if (!id || isCommercial.value) return

    const cached = hubCache.get(id)
    if (cached) {
        hub.value = cached
        loading.value = false
        void fetchHub(id, true)
        return
    }
    hub.value = null
    loading.value = true
    await fetchHub(id, false)
}

watch(
    () => props.modelValue,
    (visible) => {
        if (!visible) return
        applyTarget()
        void loadHub()
    }
)

watch(
    () => props.target?.questionnaire,
    () => {
        if (!props.modelValue) return
        applyTarget()
    },
    { deep: true }
)

watch(
    () => props.target?.orderId,
    () => {
        if (!props.modelValue) return
        applyTarget()
        void loadHub()
    }
)

function onPrepare(payload: WeddingSharePayload): void {
    emit('prepare-share', payload)
}

async function sendQuestionnaire(): Promise<void> {
    const id = orderId.value
    if (!id || sending.value) return
    sending.value = true
    try {
        const result: any = await sendStaffCoupleQuestionnaire({ order_id: id })
        const taskId = Number(result?.task_id || result?.id || 0)
        if (taskId > 0) localTaskId.value = taskId
        localStatus.value = 0
        localStatusDesc.value = '待填写'
        localSendStatus.value = 1
        toast.success('问卷已发放，点击即可转发给新人')
        emit('questionnaire-sent', id)
    } catch (err: any) {
        toast.error(String(err?.message || '发放失败，请重试'))
    } finally {
        sending.value = false
    }
}

function copyPcLink(): void {
    const url = pcPrepUrl.value
    if (!url) return
    uni.setClipboardData({
        data: url,
        success: () => toast.success('已复制电脑版链接')
    })
}
</script>

<style lang="scss" scoped>
/* 微信原生 button 默认带边框 / 内边距 / 行高，转发卡片里要全部抹平 */
.share-row,
.grid-card,
.chip {
    margin: 0;
    padding: 0;
    border: none;
    background: transparent;
    line-height: 1.2;
    text-align: left;
    border-radius: 0;

    &::after {
        border: none;
    }
}

.block {
    & + & {
        margin-top: var(--sp-4);
    }

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        margin-bottom: var(--sp-2);
    }

    &__title {
        display: block;
        margin-bottom: var(--sp-2);
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--c-ink-2);
    }

    &__head &__title {
        margin-bottom: 0;
    }
}

.share-row {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    width: 100%;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    box-sizing: border-box;

    & + & {
        margin-top: var(--sp-2);
    }

    &.is-plain {
        background: var(--c-surface-2);
    }

    &.is-pressed {
        transform: scale(0.99);
    }

    &__icon {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 72rpx;
        height: 72rpx;
        border-radius: var(--r-20);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
        flex-shrink: 0;
    }

    &__main {
        flex: 1;
        min-width: 0;
    }

    &__line {
        display: flex;
        align-items: center;
        gap: var(--sp-1);
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__desc {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }

    &__act {
        color: var(--c-ink-3);
        flex-shrink: 0;
    }

    &__action {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--c-brand-text);
        flex-shrink: 0;
    }
}

.tag {
    padding: 2rpx var(--sp-1);
    border-radius: var(--r-xs);
    background: var(--c-brand-bg);
    font-size: var(--fs-20);
    color: var(--c-brand-text);
    flex-shrink: 0;

    &--gold {
        background: var(--c-brand);
        color: var(--c-on-brand);
    }

    &--muted {
        background: var(--c-surface-2);
        color: var(--c-ink-3);
    }
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--sp-2);
}

.grid-card {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: var(--sp-3);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    box-sizing: border-box;

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        color: var(--c-brand-text);
    }

    &__label {
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }

    &__mark {
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        color: var(--c-ink-3);
    }
}

.tier-tabs {
    display: flex;
    gap: var(--sp-1);
    padding: var(--sp-1);
    margin-bottom: var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
}
.tier-tab {
    flex: 1;
    min-height: 68rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
    &.is-active { background: var(--c-surface); box-shadow: var(--shadow-card); }
    &__t { font-size: var(--fs-xs); font-weight: var(--fw-semibold); color: var(--c-ink); }
}
.claim-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: var(--sp-3);
    margin-bottom: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-brand-bg);
    border: 1rpx solid var(--c-primary-border);
    &__main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: var(--sp-1); }
    &__btn {
        margin: 0; padding: 0 var(--sp-3); height: 68rpx; line-height: 68rpx;
        border-radius: var(--r-pill); background: var(--c-action-bg); color: var(--c-action-fg);
        display: flex; align-items: center; justify-content: center;
    }
    &__btn::after { border: none; }
    &__btn-t { font-size: var(--fs-xs); font-weight: var(--fw-semibold); color: var(--c-action-fg); }
}
.chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.chip {
    display: inline-flex;
    align-items: center;
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);

    &__text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }
}

.seg {
    display: inline-flex;
    padding: 2rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);

    &__item {
        padding: 4rpx var(--sp-2);
        border-radius: var(--r-pill);
    }

    &__item.is-active {
        background: var(--c-surface);
    }

    &__text {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }

    &__item.is-active &__text {
        color: var(--c-ink);
        font-weight: var(--fw-semibold);
    }
}

.sk {
    height: 140rpx;
    border-radius: var(--r-md);
    background: var(--c-surface-2);
}

.retry {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
    min-height: 96rpx;
    border-radius: var(--r-md);
    background: var(--c-surface-2);
    color: var(--c-ink-3);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.pc-entry {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
    margin-top: var(--sp-4);
    min-height: 88rpx;
    color: var(--c-ink-2);

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }
}
</style>
