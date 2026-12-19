<template>
    <page-shell title="专属备婚空间" bg="page" :show-back="true">
        <view v-if="loading" class="hub">
            <view class="sk sk--hero" />
            <view class="sk sk--card" />
            <view class="sk sk--duo" />
        </view>

        <view v-else-if="errorText && !hub" class="hub hub--empty">
            <text class="empty__title">空间暂时打不开</text>
            <text class="empty__desc">{{ errorText }}</text>
            <view class="empty__btn press-spring" @tap="load">
                <text class="empty__btn-t">重新加载</text>
            </view>
        </view>

        <view v-else class="hub stagger is-in">
            <!-- 婚礼请柬感 Hero 卡（融入背景顶部渐层） -->
            <view class="hero" style="--i: 0">
                <view class="hero__top">
                    <text class="hero__eyebrow">OUR WEDDING DAY</text>
                    <view class="hero__right">
                        <view v-if="daysLeft !== null" class="hero__cd">
                            <template v-if="daysLeft > 0">
                                <text class="hero__cd-pre">倒计时</text>
                                <rolling-number :value="daysLeft" suffix=" 天" />
                            </template>
                            <text v-else class="hero__cd-today">就是今天</text>
                        </view>
                        <button
                            class="hero__share press-spring"
                            open-type="share"
                            aria-label="转发备婚空间"
                        >
                            <tn-icon name="share" :size="22" />
                            <text class="hero__share-t">转发</text>
                        </button>
                    </view>
                </view>

                <view class="hero__names">
                    <text class="hero__name">{{ groomName }}</text>
                    <text class="hero__amp">&</text>
                    <text class="hero__name">{{ brideName }}</text>
                </view>

                <view class="hero__meta">
                    <text class="hero__date t-num">{{ dateText || '婚期待定' }}</text>
                    <view v-if="venue" class="hero__venue">
                        <tn-icon name="location" :size="22" />
                        <text class="hero__venue-t ellipsis">{{ venue }}</text>
                    </view>
                </view>

                <view v-if="team.length" class="team">
                    <view
                        v-for="member in team"
                        :key="member.staff_id || member.role"
                        class="team__i press-spring"
                        @tap="openStaffProfile(member.staff_id)"
                    >
                        <image
                            v-if="member.avatar"
                            class="team__avatar"
                            :src="imgUrl(member.avatar)"
                            mode="aspectFill"
                        />
                        <view v-else class="team__avatar team__avatar--init">
                            <text class="team__init">{{ (member.name || '师').slice(0, 1) }}</text>
                        </view>
                        <view class="team__info">
                            <text class="team__name ellipsis">{{ member.name || '待定' }}</text>
                            <text class="team__role">{{ member.role_label }}</text>
                        </view>
                    </view>
                </view>
            </view>

            <!-- 临门一脚待办体检条 -->
            <view v-if="hub?.readiness" class="check" style="--i: 1">
                <template v-if="todoChips.length">
                    <view
                        v-for="(chip, index) in todoChips"
                        :key="chip.key"
                        class="check__pill press-spring"
                        :class="{ 'check__pill--next': index === 0 }"
                        @tap="goChip(chip.key)"
                    >
                        <text class="check__t"
                            >{{ index === 0 ? '下一项 · ' : '' }}{{ chip.label }}</text
                        >
                        <tn-icon name="right" :size="16" />
                    </view>
                </template>
                <view v-else class="check__pill check__pill--ok">
                    <tn-icon name="check" :size="18" />
                    <text class="check__t">当前待办已完成</text>
                </view>
            </view>

            <!-- V11 双人成员胶囊 + 仪式双人回执 + 档期确认函在线回执 + 三合一任务 -->
            <view v-if="hubSummary" class="v11-block" style="--i: 1">
                <couple-status :summary="hubSummary" :order-id="orderId" surface="light" compact />
            </view>

            <view v-if="hubDualReceipt" class="v11-block" style="--i: 2">
                <dual-receipt-bar :receipt="hubDualReceipt" @confirm="goRehearsal" />
            </view>

            <view v-if="activeConfirmLetter" class="v11-block" style="--i: 2">
                <dual-receipt-bar
                    :receipt="activeConfirmLetter.dual_receipt"
                    :busy="signingLetter"
                    @confirm="handleSignConfirmLetter"
                />
            </view>

            <view v-if="unifiedTasks.length" class="v11-tasks" style="--i: 2">
                <view class="v11-tasks__head">
                    <text class="v11-tasks__title">共同筹备与物资任务</text>
                    <text class="v11-tasks__count t-num">{{ doneTaskCount }}/{{ unifiedTasks.length }}</text>
                </view>
                <view
                    v-for="t in unifiedTasks.slice(0, 6)"
                    :key="t.id"
                    class="v11-task"
                    hover-class="is-pressed"
                    @tap="handleToggleTask(t)"
                >
                    <tn-icon
                        :name="t.status === 'done' ? 'success-circle-fill' : 'circle'"
                        :size="30"
                        :class="t.status === 'done' ? 'v11-task__ic-done' : 'v11-task__ic'"
                    />
                    <text class="v11-task__t" :class="{ 'is-done': t.status === 'done' }">{{ t.title }}</text>
                    <text class="v11-task__g">{{ t.task_group === 'material' ? '物资' : t.task_group === 'staff_check' ? '自检' : '筹备' }}</text>
                </view>
            </view>

            <!-- 已点亮《婚礼声音纪念卡》黑金高光入口 -->
            <view
                v-if="memorialPublished"
                class="memorial press-spring"
                style="--i: 2"
                @tap="goMemorial"
            >
                <view class="memorial__left">
                    <text class="memorial__eyebrow">SOUND MEMORIAL</text>
                    <text class="memorial__title">婚礼声音纪念卡已点亮</text>
                    <text class="memorial__sub">重温入场原声与现场瞬间</text>
                </view>
                <view class="memorial__go">
                    <tn-icon name="play-fill" :size="24" />
                </view>
            </view>

            <!-- 听觉彩排 & 仪式定稿（通栏核心主卡） -->
            <view class="entry press-spring" style="--i: 3" @tap="goRehearsal">
                <view class="entry__head">
                    <view class="entry__ic">
                        <tn-icon name="headset" :size="34" />
                    </view>
                    <view class="entry__body">
                        <text class="entry__title">听觉彩排 & 仪式定稿</text>
                        <text class="entry__stat t-num">
                            {{ sceneCount }} 环节 · {{ trackCount }} 首配乐
                        </text>
                    </view>
                    <text class="badge" :class="`is-${ceremonyStatus}`">{{ rehearsalBadge }}</text>
                </view>
                <view class="entry__foot">
                    <text class="entry__action">{{ rehearsalCta }}</text>
                    <tn-icon name="right" :size="22" />
                </view>
            </view>

            <!-- 备婚物资 / 致辞誓言（错落进度双卡） -->
            <view class="duo" style="--i: 4">
                <view class="mini press-spring" @tap="goMaterials">
                    <view class="mini__head">
                        <text class="mini__title">备婚物资</text>
                        <text v-if="unboundCritical > 0" class="mini__warn t-num">
                            {{ unboundCritical }} 道具待绑人
                        </text>
                    </view>
                    <view class="mini__num">
                        <rolling-number :value="materialPercent" suffix="%" />
                    </view>
                    <view class="bar">
                        <view class="bar__fill" :style="{ width: materialPercent + '%' }" />
                    </view>
                    <text class="mini__sub t-num">贵重道具已绑 {{ criticalBound }}/{{ criticalTotal }}</text>
                </view>

                <view class="mini press-spring" @tap="goSpeech">
                    <view class="mini__head">
                        <text class="mini__title">致辞誓言</text>
                    </view>
                    <view class="mini__num">
                        <text class="mini__big t-num">{{ speechSubmitted }}</text>
                        <text class="mini__unit t-num">/ {{ speechTotal || 5 }}</text>
                    </view>
                    <view class="bar">
                        <view class="bar__fill" :style="{ width: speechPercent + '%' }" />
                    </view>
                    <text class="mini__sub">誓言与父母致辞</text>
                </view>
            </view>

            <!-- 全天时间轴可点通栏入口 -->
            <view class="tl-card press-spring" style="--i: 5" @tap="goTimeline">
                <view class="tl-card__head">
                    <view class="tl-card__left">
                        <tn-icon name="clock" :size="28" />
                        <text class="tl-card__title">全天婚礼时间轴</text>
                    </view>
                    <view class="tl-card__right">
                        <text v-if="timelineTotal > 0" class="tl-card__stat t-num">
                            {{ timelineDone }}/{{ timelineTotal }}
                        </text>
                        <text v-else class="tl-card__stat">待补充</text>
                        <tn-icon name="right" :size="20" />
                    </view>
                </view>
                <view v-if="timelineTotal > 0" class="bar">
                    <view class="bar__fill" :style="{ width: timelinePercent + '%' }" />
                </view>
            </view>

            <!-- 称呼与避讳核对 -->
            <view class="meta-entry press-spring" style="--i: 6" @tap="goMeta">
                <view class="meta-entry__left">
                    <tn-icon name="notebook" :size="26" />
                    <text class="meta-entry__title">称呼与避讳核对</text>
                </view>
                <view class="meta-entry__right">
                    <text class="meta-entry__state" :class="{ 'is-ok': metaReady }">{{
                        metaReady ? '已核对' : '待核对'
                    }}</text>
                    <tn-icon name="right" :size="20" />
                </view>
            </view>

            <pc-prep-guide-sheet
                class="stagger-item"
                style="--i: 6"
                :pc-url="hub?.pc_prep_url"
                :pc-path="hub?.pc_prep_path"
            />

            <!-- 4 类亲友专属切片卡（纵向行式，预览与转发分离大热区） -->
            <view class="kin" style="--i: 6">
                <view class="kin__head">
                    <text class="kin__title">亲友专属任务卡</text>
                    <text class="kin__sub">免登录 · 仅看本人事项</text>
                </view>
                <view class="kin__list">
                    <view v-for="card in kinCards" :key="card.role" class="kin-row">
                        <view class="kin-row__mark">
                            <text class="kin-row__mark-t">{{ card.mark }}</text>
                        </view>
                        <view class="kin-row__body">
                            <text class="kin-row__title">{{ card.label }}</text>
                            <text class="kin-row__desc">{{ card.desc }}</text>
                            <view v-if="isSplittable(card.role)" class="kin-row__sides">
                                <view
                                    v-for="opt in SIDE_OPTIONS"
                                    :key="opt.value"
                                    class="kin-side"
                                    :class="{ 'is-on': kinSideMap[card.role] === opt.value }"
                                    @tap="setKinSide(card.role, opt.value)"
                                >
                                    <text class="kin-side__t">{{ opt.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="kin-row__ops">
                            <view class="kin-btn press-spring" @tap="previewKin(card.role)">
                                <text class="kin-btn__t">预览</text>
                            </view>
                            <button
                                class="kin-btn kin-btn--primary"
                                open-type="share"
                                :data-role="card.role"
                            >
                                转发
                            </button>
                        </view>
                    </view>
                </view>
            </view>

            <view class="foot-space" />
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad, onShareAppMessage, onShow } from '@dcloudio/uni-app'
import type { WeddingCeremonyProgramDto, WeddingKinRole } from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import {
    getWeddingCoupleHub,
    getWeddingProgramDetail
} from '@/api/wedding-workspace'
import DualReceiptBar from '../../components/dual-receipt-bar/dual-receipt-bar.vue'
import {
    getCoupleConfirmLetters,
    signCoupleConfirmLetter,
    toggleWeddingTask
} from '../../api/delivery'
import type { DualReceiptSummaryDto, WeddingSummaryDto, WeddingTaskDto } from '@shared/contracts'
import type { WeddingCoupleHub } from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'
import { buildWeddingSharePayload } from '@/utils/wedding-share'
import PcPrepGuideSheet from '../../components/pc-prep-guide-sheet.vue'

interface KinCardConfig {
    role: WeddingKinRole
    label: string
    mark: string
    desc: string
}

type KinSide = 'all' | 'groom' | 'bride'
type ReadinessKey = 'rehearsal' | 'address' | 'keeper' | 'material' | 'speech' | 'meta'

const SIDE_OPTIONS: Array<{ value: KinSide; label: string }> = [
    { value: 'all', label: '全部' },
    { value: 'groom', label: '男方' },
    { value: 'bride', label: '女方' }
]

const KIN_CARDS: KinCardConfig[] = [
    { role: 'parents', label: '父母大字卡', mark: '父', desc: '1.5x 适老大字走位与直拨' },
    { role: 'car_captain', label: '车队长导航卡', mark: '车', desc: '接亲多站点一键导航' },
    { role: 'bridesmaid', label: '伴娘伴郎卡', mark: '伴', desc: '道具交接与时刻提醒' },
    { role: 'chief', label: '亲友总管卡', mark: '总', desc: '统筹关键节点与应急联络' }
]

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const errorText = ref('')
const hub = ref<WeddingCoupleHub | null>(null)
const program = ref<WeddingCeremonyProgramDto | null>(null)
const kinSideMap = reactive<Record<string, KinSide>>({ parents: 'all', bridesmaid: 'all' })

const kinCards = KIN_CARDS

const metaReady = computed(() => Boolean(hub.value?.readiness?.meta_ready))

const todoChips = computed<Array<{ key: ReadinessKey; label: string }>>(() => {
    const readiness = hub.value?.readiness
    if (!readiness) return []
    const chips: Array<{ key: ReadinessKey; label: string }> = []
    const missingAddress = Number(readiness.missing_address_count || 0)
    const unboundCritical = Number(readiness.unbound_critical_count || 0)
    const pendingMaterial = Number(readiness.pending_material_count || 0)
    const pendingSpeech = Number(readiness.pending_speech_count || 0)
    if (missingAddress > 0) chips.push({ key: 'address', label: `缺地址 ${missingAddress}` })
    if (unboundCritical > 0) chips.push({ key: 'keeper', label: `待绑保管人 ${unboundCritical}` })
    if (hub.value?.rehearsal?.ceremony_status === 'published') {
        chips.push({ key: 'rehearsal', label: '核对仪式流程' })
    }
    if (pendingMaterial > 0) chips.push({ key: 'material', label: `待备物资 ${pendingMaterial}` })
    if (pendingSpeech > 0) chips.push({ key: 'speech', label: `待交致辞 ${pendingSpeech}` })
    if (!readiness.meta_ready) chips.push({ key: 'meta', label: '待核避讳' })
    return chips
})

const groomName = computed(() => hub.value?.workspace?.groom_name || '新郎')
const brideName = computed(() => hub.value?.workspace?.bride_name || '新娘')
const venue = computed(() => hub.value?.order?.service_address || '')
const team = computed(() => hub.value?.team_cards || [])

const dateText = computed(() => {
    const date = parseDateValue(hub.value?.order?.service_date)
    if (!date) return ''
    const week = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][date.getDay()]
    return `${formatDate(date, 'YYYY.MM.DD')} ${week}`
})

const daysLeft = computed<number | null>(() => {
    const date = parseDateValue(hub.value?.order?.service_date)
    if (!date) return null
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    const target = new Date(date.getFullYear(), date.getMonth(), date.getDate())
    const diff = Math.round((target.getTime() - today.getTime()) / 86400000)
    return diff >= 0 ? diff : null
})

const memorialPublished = computed(() => hub.value?.memorial_summary?.status === 'published')

const ceremonyStatus = computed(() => hub.value?.rehearsal?.ceremony_status || 'draft')
const rehearsalBadge = computed(() => {
    if (ceremonyStatus.value === 'confirmed') {
        const v = hub.value?.rehearsal?.confirmed_version || hub.value?.rehearsal?.latest_version_no || 0
        return v > 0 ? `已定稿 v${v}` : '已定稿'
    }
    if (ceremonyStatus.value === 'published') return '待确认'
    return '编排中'
})
const rehearsalCta = computed(() => {
    if (!program.value) return '方案整理中'
    if (ceremonyStatus.value === 'confirmed') return '重温终版原声流程'
    return '试听配乐、自助换歌与定稿'
})

const sceneCount = computed(() => program.value?.summary?.scene_count || 0)
const trackCount = computed(() => program.value?.summary?.track_count || 0)

const materialPercent = computed(() => {
    const total = Number(hub.value?.materials_summary?.total || 0)
    if (total <= 0) return 0
    return Math.min(100, Math.round((Number(hub.value?.materials_summary?.ready_count || 0) / total) * 100))
})
const criticalTotal = computed(() => Number(hub.value?.materials_summary?.critical_count || 0))
const criticalBound = computed(() =>
    Number(hub.value?.materials_summary?.critical_keeper_bound_count || 0)
)
const unboundCritical = computed(() => Math.max(0, criticalTotal.value - criticalBound.value))

const speechSubmitted = computed(() => Number(hub.value?.speeches_summary?.submitted_count || 0))
const speechTotal = computed(() => Number(hub.value?.speeches_summary?.total_roles || 0))
const speechPercent = computed(() => {
    const total = speechTotal.value || 5
    return Math.min(100, Math.round((speechSubmitted.value / total) * 100))
})

const timelineTotal = computed(() => Number(hub.value?.timeline_summary?.total || 0))
const timelineDone = computed(() => Number(hub.value?.timeline_summary?.done_count || 0))
const timelinePercent = computed(() =>
    timelineTotal.value > 0 ? Math.round((timelineDone.value / timelineTotal.value) * 100) : 0
)

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function params() {
    const p: { token?: string; order_id?: number } = {}
    if (token.value) p.token = token.value
    if (orderId.value) p.order_id = orderId.value
    return p
}

function workspaceQuery() {
    return token.value ? `token=${encodeURIComponent(token.value)}` : `order_id=${orderId.value}`
}

const hubSummary = computed<WeddingSummaryDto | null>(() => (hub.value as any)?.wedding_summary || null)
const hubDualReceipt = computed<DualReceiptSummaryDto | null>(() => (hub.value as any)?.dual_receipt || null)
const unifiedTasks = ref<WeddingTaskDto[]>([])
const confirmLetters = ref<any[]>([])
const signingLetter = ref(false)
const activeConfirmLetter = computed(() =>
    confirmLetters.value.find((l) => Number(l.is_outdated || 0) === 0) || confirmLetters.value[0] || null
)
const doneTaskCount = computed(() => unifiedTasks.value.filter((t) => t.status === 'done').length)

async function handleSignConfirmLetter() {
    const letter = activeConfirmLetter.value
    if (!letter || signingLetter.value) return
    signingLetter.value = true
    try {
        await signCoupleConfirmLetter({ letter_id: letter.id })
        toast.success('档期确认函已本人确认')
        await load()
    } catch (e: any) {
        toast.error(e?.message || '确认失败')
    } finally {
        signingLetter.value = false
    }
}

async function handleToggleTask(task: WeddingTaskDto) {
    const next = task.status === 'done' ? 'todo' : 'done'
    try {
        await toggleWeddingTask({ id: task.id, status: next })
        task.status = next
    } catch (e: any) {
        toast.error(e?.message || '状态同步失败')
    }
}

let loadSeq = 0
async function load() {
    const seq = ++loadSeq
    loading.value = !hub.value
    errorText.value = ''
    try {
        const next: any = await getWeddingCoupleHub(params())
        if (seq !== loadSeq) return
        hub.value = next
        unifiedTasks.value = Array.isArray(next?.unified_tasks) ? next.unified_tasks : []
        if (orderId.value > 0) {
            getCoupleConfirmLetters(orderId.value)
                .then((res) => {
                    if (seq === loadSeq) confirmLetters.value = Array.isArray(res?.lists) ? res.lists : []
                })
                .catch(() => undefined)
        }
        try {
            const detail = await getWeddingProgramDetail(params())
            if (seq === loadSeq) program.value = detail?.program || null
        } catch {
            if (seq === loadSeq) program.value = null
        }
    } catch (err: any) {
        if (seq !== loadSeq) return
        errorText.value = String(err?.message || '加载失败，请重试')
        if (hub.value) toast.info('待办未刷新，当前显示上次记录')
    } finally {
        if (seq === loadSeq) loading.value = false
    }
}

function openStaffProfile(staffId: number) {
    if (!staffId) return
    uni.navigateTo({ url: `/packages/pkg-catalog/pages/staff-detail/staff-detail?id=${staffId}` })
}

function goMemorial() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/memorial-card/memorial-card?${workspaceQuery()}`
    })
}

function goRehearsal() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/audio-rehearsal/audio-rehearsal?${workspaceQuery()}`
    })
}

function goMaterials() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?${workspaceQuery()}`
    })
}

function goSpeech() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?tab=speech&${workspaceQuery()}`
    })
}

function goTimeline() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/couple-timeline/couple-timeline?${workspaceQuery()}`
    })
}

function goMeta() {
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/couple-meta/couple-meta?${workspaceQuery()}`
    })
}

function goChip(key: ReadinessKey) {
    if (key === 'rehearsal') return goRehearsal()
    const query = workspaceQuery()
    if (key === 'address') {
        uni.navigateTo({
            url: `/packages/pkg-wedding/pages/couple-timeline/couple-timeline?filter=missing_address&${query}`
        })
        return
    }
    if (key === 'keeper') {
        uni.navigateTo({
            url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?filter=unbound&${query}`
        })
        return
    }
    if (key === 'material') {
        uni.navigateTo({
            url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?filter=todo&${query}`
        })
        return
    }
    if (key === 'speech') {
        uni.navigateTo({
            url: `/packages/pkg-wedding/pages/materials-speech/materials-speech?tab=speech&${query}`
        })
        return
    }
    goMeta()
}

function isSplittable(role: WeddingKinRole) {
    return role === 'parents' || role === 'bridesmaid'
}

function setKinSide(role: WeddingKinRole, side: KinSide) {
    if (!isSplittable(role)) return
    kinSideMap[role] = side
}

function sideFor(role: WeddingKinRole): KinSide {
    return kinSideMap[role] || 'all'
}

function sideQueryFor(role: WeddingKinRole) {
    const side = sideFor(role)
    return side === 'all' ? '' : `&side=${side}`
}

function tokenFromSharePath(role: WeddingKinRole): string {
    const path = hub.value?.share_paths?.[role]?.path || ''
    const matched = /[?&]token=([^&]+)/.exec(path)
    return matched ? decodeURIComponent(matched[1]) : ''
}

function previewKin(role: WeddingKinRole) {
    const previewToken = token.value || tokenFromSharePath(role) || hub.value?.workspace?.couple_share_token || ''
    if (!previewToken) {
        toast.info('当前缺少分享令牌')
        return
    }
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/kin-role-card/kin-role-card?token=${encodeURIComponent(previewToken)}&role=${role}${sideQueryFor(role)}`
    })
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    void load()
})

onShow(() => {
    if (hub.value && !loading.value) void load()
})

onShareAppMessage((res: any) => {
    const isKinShare = res?.from === 'button' && Boolean(res?.target?.dataset?.role)
    const role = (isKinShare ? res?.target?.dataset?.role : '') as WeddingKinRole | ''
    const tk =
        token.value ||
        String(hub.value?.workspace?.couple_share_token || '').trim() ||
        tokenFromSharePath('parents')
    const coverUrl = hub.value?.workspace?.rehearsal_cover_url
    const imageUrls = [hub.value?.workspace?.memorial_photos?.[0]]

    if (role) {
        return buildWeddingSharePayload('kin_card', {
            token: tk,
            groomName: hub.value?.workspace?.groom_name,
            brideName: hub.value?.workspace?.bride_name,
            coverUrl,
            imageUrls,
            kinRole: role,
            kinSide: sideFor(role)
        })
    }
    return buildWeddingSharePayload('couple_hub', {
        token: tk,
        orderId: orderId.value,
        groomName: hub.value?.workspace?.groom_name,
        brideName: hub.value?.workspace?.bride_name,
        coverUrl,
        imageUrls
    })
})
</script>

<style lang="scss" scoped>
.hub {
    padding: var(--sp-3) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}
.v11-block { margin-top: 0; }
.v11-tasks {
    padding: var(--sp-3); border-radius: var(--r-md);
    background: var(--c-surface); border: 1rpx solid var(--c-line); box-shadow: var(--shadow-card);
    display: flex; flex-direction: column; gap: var(--sp-2);
}
.v11-tasks__head { display: flex; align-items: center; justify-content: space-between; }
.v11-tasks__title { font-size: var(--fs-md); font-weight: var(--fw-semibold); color: var(--c-ink); }
.v11-tasks__count { font-size: var(--fs-xs); color: var(--c-ink-3); }
.v11-task {
    display: flex; align-items: center; gap: var(--sp-2); padding: var(--sp-2) 0;
    border-top: 1rpx solid var(--c-line); min-height: 76rpx;
}
.v11-task__ic { color: var(--c-ink-3); }
.v11-task__ic-done { color: var(--c-success); }
.v11-task__t { flex: 1; font-size: var(--fs-md); color: var(--c-ink); &.is-done { color: var(--c-ink-3); text-decoration: line-through; } }
.v11-task__g { font-size: var(--fs-xs); color: var(--c-brand-text); }

.hub--empty {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.empty__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.empty__desc {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.empty__btn {
    margin-top: var(--sp-2);
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
}

.empty__btn-t {
    font-size: var(--fs-md);
    color: var(--c-action-fg);
    font-weight: var(--fw-semibold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-surface);
}

.sk--hero {
    height: 300rpx;
}

.sk--card {
    height: 170rpx;
}

.sk--duo {
    height: 210rpx;
}

.hero {
    padding: var(--sp-4);
    border-radius: var(--r-xl);
    background: linear-gradient(180deg, var(--c-hero-bg) 0%, var(--c-surface) 100%);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.hero__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.hero__right {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.hero__share {
    margin: 0;
    padding: 6rpx var(--sp-2);
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    border-radius: var(--r-pill);
    background: transparent;
    color: var(--c-brand-text);
    line-height: var(--lh-none);

    &::after {
        border: none;
    }
}

.hero__share-t {
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    color: var(--c-brand-text);
}

.hero__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-20);
    letter-spacing: 0.14em;
    color: var(--c-brand-text);
}

.hero__cd {
    display: inline-flex;
    align-items: baseline;
    gap: 6rpx;
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
}

.hero__cd-pre {
    font-size: var(--fs-20);
    font-weight: var(--fw-regular);
}

.hero__cd-today {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
}

.hero__names {
    display: flex;
    align-items: baseline;
    gap: var(--sp-2);
    margin-top: var(--sp-1);
}

.hero__name {
    font-size: var(--fs-46);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
    line-height: var(--lh-tight);
}

.hero__amp {
    font-family: var(--font-serif);
    font-size: var(--fs-2xl);
    color: var(--c-brand-text);
}

.hero__meta {
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.hero__date {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.hero__venue {
    display: flex;
    align-items: center;
    gap: 6rpx;
    color: var(--c-ink-3);
}

.hero__venue-t {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.team {
    margin-top: var(--sp-2);
    padding-top: var(--sp-3);
    border-top: 1rpx solid var(--c-line);
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.team__i {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    padding: 8rpx var(--sp-2) 8rpx 8rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
}

.team__avatar {
    width: 52rpx;
    height: 52rpx;
    border-radius: var(--r-pill);
    overflow: hidden;
}

.team__avatar--init {
    background: var(--c-brand-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.team__init {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
}

.team__info {
    display: flex;
    flex-direction: column;
}

.team__name {
    max-width: 120rpx;
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-ink);
    line-height: var(--lh-tight);
}

.team__role {
    font-size: var(--fs-18);
    color: var(--c-ink-3);
    line-height: var(--lh-tight);
}

.memorial {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(135deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
}

.memorial__left {
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.memorial__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-18);
    letter-spacing: 0.14em;
    color: var(--c-stage-gold);
}

.memorial__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.memorial__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.memorial__go {
    width: 72rpx;
    height: 72rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
}

.entry {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.entry__head {
    display: flex;
    align-items: center;
    gap: var(--sp-3);
}

.entry__ic {
    width: 76rpx;
    height: 76rpx;
    border-radius: var(--r-16);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    display: flex;
    align-items: center;
    justify-content: center;
}

.entry__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.entry__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.entry__stat {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.badge {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    color: var(--c-neutral);
    background: var(--c-neutral-bg);
    border: 1rpx solid var(--c-neutral-border);
}

.badge.is-published {
    color: var(--c-warning);
    background: var(--c-warning-bg);
    border-color: var(--c-warning-border);
}

.badge.is-confirmed {
    color: var(--c-success);
    background: var(--c-success-bg);
    border-color: var(--c-success-border);
}

.entry__foot {
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    color: var(--c-brand-text);
}

.entry__action {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.duo {
    display: grid;
    grid-template-columns: 1.15fr 0.85fr;
    gap: var(--sp-2);
}

.mini {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.mini__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-1);
}

.mini__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.mini__warn {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    color: var(--c-danger);
    background: var(--c-danger-bg);
}

.mini__num {
    display: flex;
    align-items: baseline;
    gap: 4rpx;
    font-size: var(--fs-42);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
    line-height: var(--lh-none);
}

.mini__big {
    font-size: var(--fs-42);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.mini__unit {
    font-size: var(--fs-xs);
    color: var(--c-ink-3);
}

.mini__sub {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.bar {
    height: 8rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    overflow: hidden;
}

.bar__fill {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-brand);
}

.tl-card {
    padding: var(--sp-3) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.tl-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.tl-card__left {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    color: var(--c-brand-text);
}

.tl-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.tl-card__right {
    display: flex;
    align-items: center;
    gap: 6rpx;
    color: var(--c-ink-3);
}

.tl-card__stat {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.kin {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.kin__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}

.kin__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.kin__sub {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
}

.kin__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.kin-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
}

.kin-row__mark {
    width: 64rpx;
    height: 64rpx;
    border-radius: var(--r-sm);
    background: var(--c-brand-bg);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.kin-row__mark-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-brand-text);
}

.kin-row__body {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.kin-row__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.check {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.check__pill {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-warning-bg);
    border: 1rpx solid var(--c-warning-border);
    color: var(--c-warning);
}

.check__pill--next {
    width: 100%;
    justify-content: space-between;
    padding: var(--sp-2) var(--sp-3);
    border-color: var(--c-active-border);
    color: var(--c-active-fg);
    background: var(--c-active-bg);

    .check__t {
        font-size: var(--fs-xs);
    }
}

.check__pill--ok {
    background: var(--c-success-bg);
    border-color: var(--c-success-border);
    color: var(--c-success);
}

.check__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
}

.meta-entry {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
}

.meta-entry__left {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    color: var(--c-brand-text);
}

.meta-entry__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-ink);
}

.meta-entry__right {
    display: flex;
    align-items: center;
    gap: 4rpx;
    color: var(--c-ink-3);
}

.meta-entry__state {
    font-size: var(--fs-20);
    color: var(--c-warning);
}

.meta-entry__state.is-ok {
    color: var(--c-success);
}

.kin-row__desc {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.kin-row__sides {
    margin-top: 4rpx;
    display: flex;
    gap: 4rpx;
}

.kin-side {
    padding: 4rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);
}

.kin-side.is-on {
    background: var(--c-brand-bg);
    border-color: var(--c-brand-bg);
}

.kin-side__t {
    font-size: var(--fs-18);
    color: var(--c-ink-3);
}

.kin-side.is-on .kin-side__t {
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.kin-row__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    flex-shrink: 0;
}

.kin-btn {
    height: 64rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line-strong);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    line-height: var(--lh-none);
}

.kin-btn--primary {
    margin: 0;
    background: var(--c-action-bg);
    border-color: var(--c-action-border);
    color: var(--c-action-fg);
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
}

.kin-btn--primary::after {
    border: none;
}

.kin-btn__t {
    font-size: var(--fs-22);
    color: var(--c-ink-2);
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}

</style>
