<template>
    <page-shell
        title=""
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
        :nav-capsule-avoid="true"
    >
        <template #nav-right>
            <button
                v-if="workspace || program"
                class="nav-share press-spring"
                open-type="share"
                aria-label="转发听觉彩排"
            >
                <tn-icon name="share" :size="28" />
            </button>
        </template>

        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <view class="backdrop">
                <image class="backdrop__img" :src="heroCoverUrl" mode="aspectFill" />
                <view class="backdrop__scrim" />
            </view>

            <view v-if="loading" class="state">
                <view class="sk sk--head" />
                <view class="sk sk--card" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="errorText && !program" class="state state--center">
                <text class="state__title">彩排暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn press-spring" @tap="load">
                    <text class="state__btn-t">重新加载</text>
                </view>
            </view>

            <view v-else-if="!program" class="state state--center">
                <text class="state__title">仪式流程尚未编排</text>
                <text class="state__desc">铁三角编排完成后即可逐幕试听定稿</text>
            </view>

            <template v-else>
                <!-- 请柬感 Hero：新人姓名 + 倒计时 -->
                <view class="hero">
                    <text class="hero__names">{{ coupleNames }}</text>
                    <view class="hero__meta">
                        <text class="hero__eyebrow">WEDDING</text>
                        <text v-if="locked" class="hero__seal">已定稿</text>
                    </view>
                    <view class="hero__rule" />
                    <view v-if="daysLeft !== null" class="hero__cd">
                        <template v-if="daysLeft > 0">
                            <text class="hero__cd-pre">距婚礼还有</text>
                            <text class="hero__cd-num t-num">{{ daysLeft }}</text>
                            <text class="hero__cd-unit">天</text>
                        </template>
                        <text v-else class="hero__cd-today">就是今天</text>
                    </view>
                </view>

                <!-- 双栏磨砂信息卡 -->
                <view v-if="serviceDateText || venueName" class="meta-card">
                    <view v-if="serviceDateText" class="meta-card__col">
                        <text class="meta-card__label">婚礼时间</text>
                        <text class="meta-card__value t-num">{{ serviceDateText }}</text>
                    </view>
                    <view v-if="serviceDateText && venueName" class="meta-card__divider" />
                    <view v-if="venueName" class="meta-card__col">
                        <text class="meta-card__label">婚礼地点</text>
                        <text class="meta-card__value ellipsis">{{ venueName }}</text>
                    </view>
                </view>

                <!-- V11 P0-07 / 8.4 / 11.2 双人分版本确认回执条 -->
                <view v-if="dualReceipt" class="receipt-wrap">
                    <dual-receipt-bar :receipt="dualReceipt" dark :busy="signing" @confirm="openSign" />
                </view>

                <!-- 婚礼流程：编号清单，行内展开详情 -->
                <view class="flow-card">
                    <view class="flow-card__head">
                        <text class="flow-card__title">婚礼流程</text>
                        <text class="flow-card__count t-num">{{
                            locked
                                ? '共 ' + totalScenes + ' 环节'
                                : '已确认 ' + confirmedCount + '/' + totalScenes
                        }}</text>
                    </view>

                    <view
                        v-for="group in actGroups"
                        :key="`grp-${group.actIndex}`"
                        class="flow-group"
                    >
                        <text v-if="actGroups.length > 1" class="flow-group__title"
                            >{{ padNo(group.actIndex + 1) }} · {{ group.actTitle }}</text
                        >

                        <view
                            v-for="item in group.items"
                            :key="`${item.actIndex}-${item.blockIndex}-${item.scene.scene_no}`"
                            class="row"
                            :class="{ 'is-open': activeSceneNo === item.scene.scene_no }"
                        >
                            <view class="row__main" @tap="onRowTap(item)">
                                <text
                                    class="row__no t-num"
                                    :class="{ 'is-playing': isScenePlaying(item) }"
                                    >{{ padNo(item.scene.scene_no) }}</text
                                >
                                <view class="row__info">
                                    <text class="row__title ellipsis">{{ item.scene.title }}</text>
                                    <text
                                        v-if="item.block.track_title"
                                        class="row__sub ellipsis"
                                        :class="{ 'is-playing': isScenePlaying(item) }"
                                        >♪ {{ item.block.track_title }} ·
                                        {{ fmtTime(item.scene.cue_sec) }}</text
                                    >
                                </view>
                                <view class="row__right">
                                    <tn-icon
                                        v-if="
                                            item.scene.confirm_status === 'locked' ||
                                            item.scene.confirm_status === 'swapped'
                                        "
                                        class="row__ok"
                                        name="check"
                                        :size="20"
                                    />
                                    <view
                                        v-else-if="item.scene.confirm_status === 'comment'"
                                        class="row__dot"
                                    />
                                    <view
                                        v-if="item.block.audio_url"
                                        class="row__play press-spring"
                                        :class="{ 'is-on': isScenePlaying(item) }"
                                        @tap.stop="onPlayTap(item)"
                                    >
                                        <view v-if="isScenePlaying(item)" class="row__bars">
                                            <view class="row__bar" />
                                            <view class="row__bar" />
                                        </view>
                                        <tn-icon v-else name="play-fill" :size="18" />
                                    </view>
                                </view>
                            </view>

                            <view
                                v-if="activeSceneNo === item.scene.scene_no"
                                class="row__detail"
                            >
                                <text v-if="item.scene.action_prompt" class="row__action">{{
                                    item.scene.action_prompt
                                }}</text>
                                <text v-if="item.scene.mc_design" class="row__design">{{
                                    item.scene.mc_design
                                }}</text>
                                <text v-if="item.scene.couple_comment" class="row__comment"
                                    >批注 · {{ item.scene.couple_comment }}</text
                                >

                                <view v-if="!locked" class="row__ops">
                                    <view
                                        v-if="item.block.candidate_tracks.length > 0"
                                        class="op press-spring"
                                        @tap.stop="openSwap(item.actIndex, item.blockIndex)"
                                    >
                                        <text class="op__t">换一首</text>
                                    </view>
                                    <view
                                        class="op press-spring"
                                        :class="{
                                            'is-on':
                                                item.scene.confirm_status === 'locked' ||
                                                item.scene.confirm_status === 'swapped'
                                        }"
                                        @tap.stop="markSatisfied(item.scene)"
                                    >
                                        <tn-icon
                                            v-if="
                                                item.scene.confirm_status === 'locked' ||
                                                item.scene.confirm_status === 'swapped'
                                            "
                                            name="check"
                                            :size="20"
                                        />
                                        <text class="op__t">满意</text>
                                    </view>
                                    <view
                                        class="op press-spring"
                                        @tap.stop="openComment(item.scene)"
                                    >
                                        <text class="op__t">{{
                                            item.scene.couple_comment ? '改批注' : '批注'
                                        }}</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 吸底可拖动 Seek Mini-Player + 定稿 CTA -->
        <template #bottom>
            <wedding-mini-player
                v-if="program"
                :playing="state.playing"
                :title="state.currentTrackTitle"
                :scene-no="state.currentSceneNo"
                :current-time="state.currentTime"
                :duration="state.duration"
                :has-right="true"
                @toggle="togglePlay"
                @seek="onSeek"
            >
                <template #right>
                    <view v-if="!locked || dualReceipt?.can_confirm_now" class="sign-btn press-spring" @tap="openSign">
                        <text class="sign-btn__t">{{ locked ? '补确认' : '定稿' }}</text>
                    </view>
                    <view v-else class="seal-pill">
                        <text class="seal-pill__t">{{ sealText }}</text>
                    </view>
                </template>
            </wedding-mini-player>
        </template>

        <!-- 自助换歌抽屉（多 Cue 试听） -->
        <rehearsal-swap-sheet
            v-model="swapVisible"
            :candidates="swapCandidates"
            :current-track-id="swapCurrentTrackId"
            :swapping-id="swappingId"
            @preview="previewCandidate"
            @choose="chooseCandidate"
        />

        <!-- 批注抽屉 -->
        <view class="scheme-dark">
            <snap-sheet
                v-model="commentVisible"
                :title="commentScene ? `批注 · ${commentScene.title}` : '场景批注'"
                initial-snap="half"
                :enable-full="false"
            >
                <view class="sheet-form">
                    <textarea
                        v-model="commentText"
                        class="field field--area"
                        maxlength="200"
                        placeholder="写下希望调整的细节"
                        placeholder-class="ph"
                    />
                    <view
                        class="submit-btn press-spring"
                        :class="{ 'is-busy': submittingFeedback }"
                        @tap="submitComment"
                    >
                        <text class="submit-btn__t">{{
                            submittingFeedback ? '提交中' : '提交批注'
                        }}</text>
                    </view>
                </view>
            </snap-sheet>
        </view>

        <!-- 签署锁定终版抽屉 -->
        <view class="scheme-dark">
            <snap-sheet
                v-model="signVisible"
                title="签署锁定终版"
                initial-snap="half"
                :enable-full="false"
            >
                <view class="sheet-form">
                    <view class="sign-progress">
                        <text class="sign-progress__text t-num"
                            >已确认 {{ confirmedCount }}/{{ totalScenes }} 环节<text
                                v-if="commentCount > 0"
                                class="sign-progress__note"
                                >· {{ commentCount }} 条批注</text
                            ></text
                        >
                        <view
                            v-if="pendingCount > 0"
                            class="sign-progress__all press-spring"
                            :class="{ 'is-busy': batchBusy }"
                            @tap="markAllSatisfied"
                        >
                            <text class="sign-progress__all-t">{{
                                batchBusy ? '处理中' : '一键全满意'
                            }}</text>
                        </view>
                    </view>
                    <text class="sheet-note">锁定后铁三角将以此版作为婚礼当日唯一执行快照</text>
                    <input
                        v-model="signName"
                        class="field"
                        maxlength="30"
                        placeholder="请输入签署人姓名"
                        placeholder-class="ph"
                    />
                    <view
                        class="submit-btn press-spring"
                        :class="{ 'is-busy': signing }"
                        @tap="submitSign"
                    >
                        <text class="submit-btn__t">{{ signing ? '签署中' : '确认锁定终版' }}</text>
                    </view>
                </view>
            </snap-sheet>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { onLoad, onShareAppMessage, onUnload } from '@dcloudio/uni-app'
import type {
    WeddingCeremonyProgramDto,
    WeddingMusicTrackDto,
    WeddingProgramActItem,
    WeddingProgramAudioBlock,
    WeddingProgramSceneItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import {
    batchConfirmWeddingScenes,
    confirmWeddingProgramFinal,
    getWeddingProgramDetail,
    submitWeddingSceneFeedback,
    swapWeddingTrack
} from '@/api/wedding-workspace'
import type { WeddingCoupleHubOrder } from '@/api/wedding-workspace'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload, formatWeddingCoupleNames } from '@/utils/wedding-share'
import { useWeddingAudioEngine } from '../../composables/useWeddingAudioEngine'
import WeddingMiniPlayer from '../../components/wedding-mini-player.vue'
import RehearsalSwapSheet from '../../components/rehearsal-swap-sheet.vue'
import DualReceiptBar from '../../components/dual-receipt-bar/dual-receipt-bar.vue'
import type { DualReceiptSummaryDto } from '@shared/contracts'

interface FlowItem {
    actIndex: number
    blockIndex: number
    block: WeddingProgramAudioBlock
    scene: WeddingProgramSceneItem
}

interface ActGroup {
    actIndex: number
    actTitle: string
    items: FlowItem[]
}

const navPx = getNavBarHeight()
const engine = useWeddingAudioEngine()
const state = engine.state

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const errorText = ref('')
const workspace = ref<WeddingWorkspaceDto | null>(null)
const order = ref<WeddingCoupleHubOrder | null>(null)
const program = ref<WeddingCeremonyProgramDto | null>(null)

const activeSceneNo = ref(0)

const swapVisible = ref(false)
const swapActIndex = ref(0)
const swapBlockIndex = ref(0)
const swappingId = ref(0)

const commentVisible = ref(false)
const commentScene = ref<WeddingProgramSceneItem | null>(null)
const commentText = ref('')
const submittingFeedback = ref(false)
const batchBusy = ref(false)

const signVisible = ref(false)
const signName = ref('')
const signing = ref(false)

const acts = computed<WeddingProgramActItem[]>(() => program.value?.acts || [])
const locked = computed(
    () => Number(program.value?.is_locked_snapshot || 0) === 1 || workspace.value?.ceremony_status === 'confirmed'
)

const shareToken = computed(
    () => String(token.value || '').trim() || String(workspace.value?.couple_share_token || '').trim()
)

const coupleNames = computed(() =>
    formatWeddingCoupleNames(
        workspace.value?.groom_name,
        workspace.value?.bride_name,
        order.value?.customer_name || program.value?.title || '仪式原声流程'
    )
)

const serviceDateText = computed(() => {
    const date = parseDateValue(order.value?.service_date)
    return date ? formatDate(date, 'YYYY.MM.DD') : ''
})

const daysLeft = computed<number | null>(() => {
    const date = parseDateValue(order.value?.service_date)
    if (!date) return null
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    const target = new Date(date.getFullYear(), date.getMonth(), date.getDate())
    const diff = Math.round((target.getTime() - today.getTime()) / 86400000)
    return diff >= 0 ? diff : null
})

const venueName = computed(() => String(order.value?.service_address || '').trim())

const allScenes = computed(() => {
    const list: WeddingProgramSceneItem[] = []
    for (const act of acts.value) {
        for (const blk of act.audio_blocks || []) {
            for (const sc of blk.scenes || []) list.push(sc)
        }
    }
    return list
})

const heroCoverUrl = computed(() => {
    const workspaceCover = String(workspace.value?.rehearsal_cover_url || '').trim()
    if (workspaceCover) return normalizeCover(workspaceCover)
    const memorial = String(workspace.value?.memorial_photos?.[0] || '').trim()
    if (memorial) return normalizeCover(memorial)
    const mood = allScenes.value.find((s) => String(s.mood_image_url || '').trim())?.mood_image_url || ''
    if (mood) return normalizeCover(mood)
    return '/static/images/hero-ceremony.jpg'
})

const actGroups = computed<ActGroup[]>(() => {
    const groups: ActGroup[] = []
    acts.value.forEach((act, actIndex) => {
        const items: FlowItem[] = []
        ;(act.audio_blocks || []).forEach((block, blockIndex) => {
            ;(block.scenes || []).forEach((scene) => {
                items.push({ actIndex, blockIndex, block, scene })
            })
        })
        if (items.length > 0) groups.push({ actIndex, actTitle: act.act_title, items })
    })
    return groups
})

const totalScenes = computed(() => allScenes.value.length)
const confirmedCount = computed(
    () => allScenes.value.filter((s) => s.confirm_status === 'locked' || s.confirm_status === 'swapped').length
)
const commentCount = computed(() => allScenes.value.filter((s) => s.confirm_status === 'comment').length)
const pendingCount = computed(
    () => allScenes.value.filter((s) => s.confirm_status !== 'locked' && s.confirm_status !== 'comment').length
)

const sealText = computed(() => {
    const by = workspace.value?.confirmed_by_name
    return by ? `${by} 已定` : '已锁定'
})

const swapBlock = computed(() => acts.value[swapActIndex.value]?.audio_blocks?.[swapBlockIndex.value] || null)
const swapCandidates = computed(() => swapBlock.value?.candidate_tracks || [])
const swapCurrentTrackId = computed(() => Number(swapBlock.value?.track_id || 0))

watch(swapVisible, (open) => {
    if (!open) engine.swellTo()
})

function padNo(n: number) {
    return String(Math.max(0, Math.floor(Number(n) || 0))).padStart(2, '0')
}

function fmtTime(sec: number) {
    const s = Math.max(0, Math.floor(Number(sec) || 0))
    const m = Math.floor(s / 60)
    const r = s % 60
    return `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function normalizeCover(url: string) {
    const raw = String(url || '').trim()
    if (!raw) return ''
    return raw.startsWith('/static/') ? raw : imgUrl(raw)
}

function params() {
    const p: { token?: string; order_id?: number } = {}
    if (token.value) p.token = token.value
    if (orderId.value) p.order_id = orderId.value
    return p
}

function isScenePlaying(item: FlowItem) {
    return state.playing && state.currentSceneNo === item.scene.scene_no
}

async function load() {
    loading.value = true
    try {
        const res: any = await getWeddingProgramDetail(params())
        workspace.value = res.workspace
        order.value = res.order || null
        program.value = res.program
        dualReceipt.value = res.dual_receipt || null
        errorText.value = ''
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败，请重试')
    } finally {
        loading.value = false
    }
}

function playSceneCue(actIndex: number, blockIndex: number, scene: WeddingProgramSceneItem) {
    const block = acts.value[actIndex]?.audio_blocks?.[blockIndex]
    if (!block?.audio_url) {
        toast.info('该环节暂未配置音乐')
        return
    }
    haptic('light', 'rehearsal-cue')
    engine.playCue({
        url: block.audio_url,
        title: block.track_title,
        sceneNo: scene.scene_no,
        cueSec: scene.cue_sec
    })
}

function onRowTap(item: FlowItem) {
    if (activeSceneNo.value === item.scene.scene_no) {
        activeSceneNo.value = 0
        return
    }
    activeSceneNo.value = item.scene.scene_no
    if (!isScenePlaying(item) && item.block.audio_url) {
        playSceneCue(item.actIndex, item.blockIndex, item.scene)
    }
}

function onPlayTap(item: FlowItem) {
    if (isScenePlaying(item)) {
        engine.togglePlay()
        return
    }
    playSceneCue(item.actIndex, item.blockIndex, item.scene)
    activeSceneNo.value = item.scene.scene_no
}

function togglePlay() {
    if (!state.currentUrl) {
        toast.info('轻触环节播放键开始试听')
        return
    }
    engine.togglePlay()
}

function onSeek(sec: number) {
    engine.seek(sec)
}

function openSwap(actIndex: number, blockIndex: number) {
    swapActIndex.value = actIndex
    swapBlockIndex.value = blockIndex
    swapVisible.value = true
    engine.duckTo()
}

function previewCandidate(track: WeddingMusicTrackDto, sec: number) {
    if (!track.audio_url) return
    engine.playCue({ url: track.audio_url, title: track.title, cueSec: sec })
}

function editParams() {
    return {
        ...params(),
        expected_version_no: Number(program.value?.version_no || 0),
        expected_content_hash: program.value?.content_hash || ''
    }
}

async function chooseCandidate(track: WeddingMusicTrackDto) {
    if (swappingId.value) return
    swappingId.value = track.id
    try {
        const res = await swapWeddingTrack({
            ...editParams(),
            act_index: swapActIndex.value,
            audio_block_index: swapBlockIndex.value,
            candidate_track_id: track.id
        })
        workspace.value = res.workspace
        program.value = res.program
        swapVisible.value = false
        haptic('medium')
        toast.success('已更换曲目')
    } finally {
        swappingId.value = 0
    }
}

async function submitFeedback(sceneNo: number, status: 'locked' | 'comment', comment = '') {
    if (submittingFeedback.value) return false
    submittingFeedback.value = true
    try {
        const res = await submitWeddingSceneFeedback({
            ...editParams(),
            scene_no: sceneNo,
            confirm_status: status,
            ...(comment ? { comment } : {})
        })
        workspace.value = res.workspace
        program.value = res.program
        return true
    } catch {
        return false
    } finally {
        submittingFeedback.value = false
    }
}

async function markSatisfied(scene: WeddingProgramSceneItem) {
    if (locked.value) return
    haptic('light', 'rehearsal-ok')
    const ok = await submitFeedback(scene.scene_no, 'locked')
    if (ok) toast.success('已标记满意')
}

async function markAllSatisfied() {
    if (locked.value || batchBusy.value) return
    batchBusy.value = true
    try {
        const res = await batchConfirmWeddingScenes(editParams())
        workspace.value = res.workspace
        program.value = res.program
        haptic('medium')
        toast.success(res.updated_count > 0 ? `已将 ${res.updated_count} 个环节标为满意` : '均已确认')
    } catch (err: any) {
        toast.error(String(err?.message || '操作失败'))
    } finally {
        batchBusy.value = false
    }
}

function openComment(scene: WeddingProgramSceneItem) {
    if (locked.value) return
    commentScene.value = scene
    commentText.value = scene.couple_comment || ''
    commentVisible.value = true
}

async function submitComment() {
    const scene = commentScene.value
    if (!scene) return
    const text = commentText.value.trim()
    if (!text) {
        toast.info('请填写批注')
        return
    }
    const ok = await submitFeedback(scene.scene_no, 'comment', text)
    if (ok) {
        commentVisible.value = false
        haptic('medium')
        toast.success('批注已提交')
    }
}

const dualReceipt = ref<DualReceiptSummaryDto | null>(null)

function openSign() {
    if (locked.value && !dualReceipt.value?.can_confirm_now) return
    signName.value = [workspace.value?.groom_name, workspace.value?.bride_name]
        .filter(Boolean)
        .join(' & ')
    signVisible.value = true
}

async function submitSign() {
    if (signing.value) return
    signing.value = true
    void engine.fadeOutOnly(1400)
    try {
        const res: any = await confirmWeddingProgramFinal({
            ...params(),
            ...(signName.value.trim() ? { confirmed_by_name: signName.value.trim() } : {}),
            expected_version_no: Number(program.value?.version_no || 0),
            expected_content_hash: program.value?.content_hash || ''
        })
        workspace.value = res.workspace
        program.value = res.program
        if (res.dual_receipt) dualReceipt.value = res.dual_receipt
        signVisible.value = false
        haptic('medium')
        toast.success(
            res.awaiting_partner
                ? '你的确认已记录，待另一半确认同版本后正式锁版'
                : '终版方案确认完成'
        )
    } catch (err: any) {
        // 版本不匹配 / 内容已更新时，关闭签署框并自动重新加载最新流程提示用户核对
        signVisible.value = false
        await load()
        toast.error(String(err?.message || '操作失败'))
    } finally {
        signing.value = false
    }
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

onShareAppMessage(() =>
    buildWeddingSharePayload('audio_rehearsal', {
        token: shareToken.value,
        orderId: orderId.value,
        groomName: workspace.value?.groom_name,
        brideName: workspace.value?.bride_name,
        coupleNames: order.value?.customer_name,
        coverUrl:
            heroCoverUrl.value === '/static/images/hero-ceremony.jpg' ? undefined : heroCoverUrl.value
    })
)

onUnload(() => {
    engine.pause()
})
</script>

<style lang="scss" scoped>
.nav-share {
    width: 68rpx;
    height: 68rpx;
    margin: 0;
    padding: 0;
    line-height: 1;
    border-radius: var(--r-pill);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-ink);
    display: flex;
    align-items: center;
    justify-content: center;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
.receipt-wrap {
    margin: var(--sp-3) var(--page-gutter) 0;
}

.nav-share::after {
    border: none;
}

.stage {
    position: relative;
    min-height: 100vh;
    background: var(--c-stage-bg);
    color: var(--c-stage-ink);
}

.backdrop {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 760rpx;
    overflow: hidden;
    pointer-events: none;
}

.backdrop__img {
    width: 100%;
    height: 100%;
}

.backdrop__scrim {
    position: absolute;
    inset: 0;
    background: linear-gradient(
        180deg,
        var(--c-stage-scrim-top) 0%,
        var(--c-stage-scrim-mid) 46%,
        var(--c-stage-bg) 100%
    );
}

.state {
    position: relative;
    z-index: 1;
    padding: var(--sp-4);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state--center {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.state__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.state__btn {
    margin-top: var(--sp-2);
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.state__btn-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
}

.sk--head {
    height: 140rpx;
}

.sk--card {
    height: 320rpx;
}

.hero {
    position: relative;
    z-index: 1;
    padding: var(--sp-3) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
}

.hero__names {
    font-size: var(--fs-46);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}

.hero__meta {
    margin-top: var(--sp-1);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.hero__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-20);
    letter-spacing: 0.32em;
    color: var(--c-stage-gold-soft);
}

.hero__seal {
    padding: 4rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}

.hero__rule {
    width: 56rpx;
    height: 1rpx;
    margin: var(--sp-2) 0;
    background: var(--c-stage-gold-border);
}

.hero__cd {
    display: flex;
    align-items: baseline;
    gap: var(--sp-1);
}

.hero__cd-pre {
    font-size: var(--fs-22);
    letter-spacing: 0.08em;
    color: var(--c-stage-ink-2);
}

.hero__cd-num {
    font-family: var(--font-serif);
    font-size: var(--fs-52);
    font-weight: var(--fw-semibold);
    line-height: var(--lh-none);
    color: var(--c-stage-gold-soft);
}

.hero__cd-unit {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.hero__cd-today {
    font-size: var(--fs-30);
    font-weight: var(--fw-medium);
    letter-spacing: 0.14em;
    color: var(--c-stage-gold-soft);
}

.meta-card {
    position: relative;
    z-index: 1;
    margin: var(--sp-5) var(--page-gutter) 0;
    padding: var(--sp-3) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-line);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    display: flex;
    align-items: stretch;
    gap: var(--sp-3);
}

.meta-card__col {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.meta-card__label {
    font-size: var(--fs-20);
    letter-spacing: 0.08em;
    color: var(--c-stage-ink-3);
}

.meta-card__value {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
}

.meta-card__divider {
    flex: none;
    width: 1rpx;
    background: var(--c-stage-line);
}

.flow-card {
    position: relative;
    z-index: 1;
    margin: var(--sp-4) var(--page-gutter) 0;
    border-radius: var(--r-xl);
    background: var(--c-stage-dock-bg);
    border: 1rpx solid var(--c-stage-line);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    overflow: hidden;
}

.flow-card__head {
    padding: var(--sp-4) var(--sp-4) var(--sp-3);
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--sp-2);
}

.flow-card__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.flow-card__count {
    flex: none;
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.flow-group__title {
    display: block;
    padding: var(--sp-3) var(--sp-4) var(--sp-1);
    font-family: var(--font-serif);
    font-size: var(--fs-20);
    letter-spacing: 0.16em;
    color: var(--c-stage-gold);
}

.row {
    border-top: 1rpx solid var(--c-stage-line);
}

.row__main {
    padding: var(--sp-3) var(--sp-4);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.row__no {
    flex: none;
    width: 44rpx;
    font-family: var(--font-serif);
    font-size: var(--fs-22);
    letter-spacing: 0.04em;
    color: var(--c-stage-ink-3);
}

.row__no.is-playing {
    color: var(--c-stage-gold);
}

.row__info {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.row__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    line-height: var(--lh-tight);
    color: var(--c-stage-ink);
}

.row__sub {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.row__sub.is-playing {
    color: var(--c-stage-gold-soft);
}

.row__right {
    flex: none;
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.row__ok {
    color: var(--c-stage-success);
}

.row__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-warning);
}

.row__play {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink-2);
    display: flex;
    align-items: center;
    justify-content: center;
}

.row__play.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
}

.row__bars {
    display: flex;
    align-items: center;
    gap: 5rpx;
}

.row__bar {
    width: 5rpx;
    height: 20rpx;
    border-radius: var(--r-2);
    background: currentColor;
    animation: row-bar 900ms ease-in-out infinite;
}

.row__bar:nth-child(2) {
    animation-delay: -450ms;
}

@keyframes row-bar {
    0%,
    100% {
        transform: scaleY(0.45);
    }
    50% {
        transform: scaleY(1);
    }
}

.row__detail {
    padding: var(--sp-2) var(--sp-4) var(--sp-3) calc(var(--sp-4) + 44rpx + var(--sp-2));
    border-top: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.row__action {
    font-size: var(--fs-xs);
    line-height: var(--lh-body);
    color: var(--c-stage-gold-soft);
}

.row__design {
    font-size: var(--fs-md);
    line-height: var(--lh-body);
    color: var(--c-stage-ink-2);
    white-space: pre-wrap;
}

.row__comment {
    padding: var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
    font-size: var(--fs-xs);
    color: var(--c-stage-warning);
}

.row__ops {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.op {
    height: 60rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink-2);
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
}

.op.is-on {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
}

.op__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
}

.foot-space {
    height: calc(176rpx + var(--safe-bottom));
}

.sign-btn {
    padding: 16rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
}

.sign-btn__t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.seal-pill {
    padding: 10rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}

.seal-pill__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-success);
}

.sheet-form {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-4);
}

.sign-progress {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.sign-progress__text {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.sign-progress__note {
    margin-left: 6rpx;
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
}

.sign-progress__all {
    flex: none;
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.sign-progress__all.is-busy {
    opacity: 0.5;
}

.sign-progress__all-t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.sheet-note {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    line-height: var(--lh-body);
}

.field {
    width: 100%;
    box-sizing: border-box;
    height: 88rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
}

.field--area {
    height: 240rpx;
    padding: var(--sp-3);
}

.submit-btn {
    height: 88rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: flex;
    align-items: center;
    justify-content: center;
}

.submit-btn.is-busy {
    opacity: 0.5;
}

.submit-btn__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}
</style>
