<template>
    <page-shell
        title="听觉彩排"
        bg="page"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
        nav-title-color="#f6efe2"
    >
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <!-- 加载 -->
            <view v-if="loading" class="state">
                <view class="state__sk state__sk--title" />
                <view class="state__sk state__sk--block" />
                <view class="state__sk state__sk--block" />
            </view>

            <!-- 加载失败 -->
            <view v-else-if="errorText && !program" class="state state--center">
                <text class="state__title">彩排暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn" hover-class="is-pressed" @tap="load">重新加载</view>
            </view>

            <!-- 尚未编排 -->
            <view v-else-if="!program" class="state state--center">
                <text class="state__title">仪式流程尚未编排</text>
                <text class="state__desc">铁三角完成编排后，这里会出现逐幕试听与定稿入口</text>
            </view>

            <template v-else>
                <!-- 流程头 -->
                <view class="head">
                    <text class="head__eyebrow">CEREMONY SOUND TRACK</text>
                    <text class="head__title">{{ program.title || '仪式流程' }}</text>
                    <view class="head__meta">
                        <text class="head__meta-text"
                            >{{ program.summary.scene_count }} 环节 · {{ program.summary.track_count }} 配乐 ·
                            约 {{ program.summary.est_minutes }} 分钟</text
                        >
                        <text v-if="locked" class="head__locked">已定稿</text>
                    </view>
                </view>

                <!-- 吸顶幕次目录 -->
                <view class="acts" :style="{ top: navPx + 'px' }">
                    <scroll-view class="acts__scroll" scroll-x :show-scrollbar="false">
                        <view class="acts__row">
                            <view
                                v-for="(act, index) in acts"
                                :key="act.act_code + index"
                                class="act-pill"
                                :class="{ 'is-active': activeAct === index }"
                                @tap="scrollToAct(index)"
                            >
                                <text class="act-pill__text">{{ act.act_title }}</text>
                            </view>
                        </view>
                    </scroll-view>
                </view>

                <!-- 逐幕 -->
                <view
                    v-for="(act, actIndex) in acts"
                    :id="`wd-act-${actIndex}`"
                    :key="act.act_code + actIndex"
                    class="act"
                >
                    <view class="act__head">
                        <text class="act__no">ACT 0{{ actIndex + 1 }}</text>
                        <text class="act__title">{{ act.act_title }}</text>
                    </view>

                    <view
                        v-for="(block, blockIndex) in act.audio_blocks"
                        :key="block.track_id + '-' + blockIndex"
                        class="block"
                    >
                        <!-- 曲目头部条 -->
                        <view class="track">
                            <view
                                class="track__disc"
                                :class="{ 'is-spin': isBlockPlaying(actIndex, blockIndex) }"
                            >
                                <view class="track__disc-core" />
                            </view>
                            <view class="track__meta">
                                <text class="track__title ellipsis">{{ block.track_title }}</text>
                                <text class="track__sub"
                                    >{{ block.scenes.length }} 个环节 · {{ fmtTime(block.start_sec) }} 起</text
                                >
                            </view>

                            <view v-if="isBlockPlaying(actIndex, blockIndex)" class="eq" aria-hidden="true">
                                <view class="eq__bar" />
                                <view class="eq__bar" />
                                <view class="eq__bar" />
                            </view>

                            <view
                                v-if="!locked && block.candidate_tracks.length > 0"
                                class="track__swap"
                                hover-class="is-pressed"
                                @tap="openSwap(actIndex, blockIndex)"
                            >
                                <text class="track__swap-text">换一首试听</text>
                            </view>
                        </view>

                        <!-- 场景卡 -->
                        <view
                            v-for="scene in block.scenes"
                            :key="scene.scene_no"
                            class="scene"
                        >
                            <image
                                v-if="scene.mood_image_url"
                                class="scene__bg"
                                :src="imgUrl(scene.mood_image_url)"
                                mode="aspectFill"
                            />
                            <view class="scene__shade" aria-hidden="true" />

                            <view class="scene__body">
                                <view class="scene__top">
                                    <text class="scene__no">NO.{{ padNo(scene.scene_no) }}</text>
                                    <view
                                        class="scene__badge"
                                        :class="`is-${scene.confirm_status}`"
                                    >
                                        <text class="scene__badge-text">{{
                                            confirmText(scene.confirm_status)
                                        }}</text>
                                    </view>
                                </view>

                                <text class="scene__title">{{ scene.title }}</text>
                                <text v-if="scene.action_prompt" class="scene__action">{{
                                    scene.action_prompt
                                }}</text>
                                <text v-if="scene.mc_design" class="scene__design">{{
                                    scene.mc_design
                                }}</text>

                                <!-- 发光 Cue 芯片：00:46 父亲托付 -->
                                <view
                                    class="cue"
                                    hover-class="is-pressed"
                                    @tap="playSceneCue(actIndex, blockIndex, scene)"
                                >
                                    <view class="cue__dot" aria-hidden="true" />
                                    <text class="cue__time t-num">{{ fmtTime(scene.cue_sec) }}</text>
                                    <text class="cue__label">{{
                                        scene.cue_button_label || scene.title
                                    }}</text>
                                </view>

                                <text v-if="scene.couple_comment" class="scene__comment"
                                    >批注：{{ scene.couple_comment }}</text
                                >

                                <view v-if="!locked" class="scene__ops">
                                    <view
                                        class="op"
                                        :class="{ 'is-on': scene.confirm_status === 'locked' }"
                                        hover-class="is-pressed"
                                        @tap="markSatisfied(scene)"
                                    >
                                        <text class="op__text">满意</text>
                                    </view>
                                    <view
                                        class="op"
                                        :class="{ 'is-on': scene.confirm_status === 'comment' }"
                                        hover-class="is-pressed"
                                        @tap="openComment(scene)"
                                    >
                                        <text class="op__text">批注</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 吸底 Mini-Player + 签署操作栏 -->
        <template #bottom>
            <view v-if="program" class="dock">
                <view class="dock__inner">
                    <view class="dock__player" @tap="togglePlay">
                        <view class="dock__play" :class="{ 'is-playing': state.playing }">
                            <view v-if="state.playing" class="dock__pause" aria-hidden="true">
                                <view class="dock__pause-bar" />
                                <view class="dock__pause-bar" />
                            </view>
                            <tn-icon v-else name="play-fill" :size="26" />
                        </view>
                        <view class="dock__meta">
                            <view class="dock__title-row">
                                <text class="dock__title ellipsis">{{
                                    state.currentTrackTitle || '轻触 Cue 开始试听'
                                }}</text>
                                <text v-if="state.currentSceneNo" class="dock__scene"
                                    >NO.{{ padNo(state.currentSceneNo) }}</text
                                >
                            </view>
                            <view class="dock__bar">
                                <view
                                    class="dock__bar-fill"
                                    :style="{ width: progressPct + '%' }"
                                    aria-hidden="true"
                                />
                            </view>
                            <text class="dock__time t-num"
                                >{{ fmtTime(state.currentTime) }} / {{ fmtTime(state.duration) }}</text
                            >
                        </view>
                    </view>

                    <view v-if="!locked" class="dock__sign" hover-class="is-pressed" @tap="openSign">
                        <text class="dock__sign-text">签署锁定终版</text>
                    </view>
                    <view v-else class="dock__seal">
                        <text class="dock__seal-mark">定</text>
                        <view class="dock__seal-meta">
                            <text class="dock__seal-title">已定稿</text>
                            <text class="dock__seal-text">{{ sealText }}</text>
                        </view>
                    </view>
                </view>
            </view>
        </template>

        <!-- 自助换歌抽屉 -->
        <view v-if="swapVisible" class="sheet">
            <view class="sheet__mask" @tap="closeSwap" />
            <view class="sheet__panel">
                <view class="sheet__head">
                    <text class="sheet__title">换一首试听</text>
                    <view class="sheet__close hit-88" @tap="closeSwap">
                        <tn-icon name="close" :size="26" />
                    </view>
                </view>
                <scroll-view class="sheet__body" scroll-y>
                    <view
                        v-for="track in swapCandidates"
                        :key="track.id"
                        class="cand"
                        :class="{ 'is-current': track.id === swapCurrentTrackId }"
                    >
                        <view
                            class="cand__play"
                            hover-class="is-pressed"
                            @tap.stop="previewCandidate(track)"
                        >
                            <tn-icon name="play-fill" :size="22" />
                        </view>
                        <view class="cand__meta">
                            <text class="cand__title ellipsis">{{ track.title }}</text>
                            <text class="cand__sub ellipsis">{{
                                track.subtitle || firstCueLabel(track)
                            }}</text>
                        </view>
                        <view
                            class="cand__pick"
                            :class="{ 'is-busy': swappingId === track.id }"
                            hover-class="is-pressed"
                            @tap.stop="chooseCandidate(track)"
                        >
                            <text class="cand__pick-text">{{
                                swappingId === track.id ? '更换中' : '选定这首'
                            }}</text>
                        </view>
                    </view>
                    <view class="sheet__bottom-space" />
                </scroll-view>
            </view>
        </view>

        <!-- 批注弹窗 -->
        <view v-if="commentVisible" class="modal">
            <view class="modal__mask" @tap="closeComment" />
            <view class="modal__panel">
                <text class="modal__title">场景批注</text>
                <text class="modal__sub">{{ commentScene?.title }}</text>
                <textarea
                    v-model="commentText"
                    class="field field--area"
                    maxlength="200"
                    placeholder="写下你希望调整的地方"
                    placeholder-style="color: rgba(246,239,226,0.3)"
                />
                <view class="modal__actions">
                    <view class="modal__btn" hover-class="is-pressed" @tap="closeComment">
                        <text class="modal__btn-text">取消</text>
                    </view>
                    <view
                        class="modal__btn modal__btn--gold"
                        hover-class="is-pressed"
                        @tap="submitComment"
                    >
                        <text class="modal__btn-text modal__btn-text--dark">{{
                            submittingFeedback ? '提交中' : '提交批注'
                        }}</text>
                    </view>
                </view>
            </view>
        </view>

        <!-- 签署锁定弹窗 -->
        <view v-if="signVisible" class="modal">
            <view class="modal__mask" @tap="closeSign" />
            <view class="modal__panel">
                <text class="modal__title">签署锁定终版</text>
                <text class="modal__sub">签署后流程与曲目将锁定，不可再修改</text>
                <input
                    v-model="signName"
                    class="field"
                    maxlength="30"
                    placeholder="请输入签署人姓名"
                    placeholder-style="color: rgba(246,239,226,0.3)"
                />
                <view class="modal__actions">
                    <view class="modal__btn" hover-class="is-pressed" @tap="closeSign">
                        <text class="modal__btn-text">取消</text>
                    </view>
                    <view
                        class="modal__btn modal__btn--gold"
                        hover-class="is-pressed"
                        @tap="submitSign"
                    >
                        <text class="modal__btn-text modal__btn-text--dark">{{
                            signing ? '签署中' : '确认签署'
                        }}</text>
                    </view>
                </view>
            </view>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
/**
 * 听觉彩排 & 在线定稿（暗黑暖金）。
 *
 * 音控全部走 useWeddingAudioEngine 单例：Cue 芯片秒跳、换歌抽屉试听、
 * 吸底 Mini-Player 共用一个 InnerAudioContext，避免多入口串音。
 */
import { computed, ref } from 'vue'
import { onLoad, onUnload } from '@dcloudio/uni-app'
import type {
    WeddingCeremonyProgramDto,
    WeddingMusicTrackDto,
    WeddingProgramAudioBlock,
    WeddingProgramSceneItem,
    WeddingSceneConfirmStatus,
    WeddingWorkspaceDto
} from '@shared/contracts'
import {
    confirmWeddingProgramFinal,
    getWeddingProgramDetail,
    submitWeddingSceneFeedback,
    swapWeddingTrack
} from '@/api/wedding-workspace'
import { useWeddingAudioEngine } from '@/packages/pkg-wedding/composables/useWeddingAudioEngine'
import { getNavBarHeight } from '@/platform/device'
import { formatDate } from '@shared/utils/format'
import { haptic } from '@/utils/haptics'
import { toast } from '@/composables/useToast'

const navPx = getNavBarHeight()
const engine = useWeddingAudioEngine()
const state = engine.state

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const errorText = ref('')
const workspace = ref<WeddingWorkspaceDto | null>(null)
const program = ref<WeddingCeremonyProgramDto | null>(null)
const activeAct = ref(0)
const playingKey = ref('')

const swapVisible = ref(false)
const swapActIndex = ref(0)
const swapBlockIndex = ref(0)
const swappingId = ref(0)

const commentVisible = ref(false)
const commentScene = ref<WeddingProgramSceneItem | null>(null)
const commentText = ref('')
const submittingFeedback = ref(false)

const signVisible = ref(false)
const signName = ref('')
const signing = ref(false)

const acts = computed(() => program.value?.acts || [])

const locked = computed(
    () =>
        workspace.value?.ceremony_status === 'confirmed' ||
        Number(program.value?.is_locked_snapshot || 0) === 1
)

const progressPct = computed(() => {
    const duration = Number(state.duration || 0)
    if (duration <= 0) return 0
    return Math.min(100, Math.max(0, (Number(state.currentTime || 0) / duration) * 100))
})

const sealText = computed(() => {
    const version = Number(workspace.value?.confirmed_version || 0)
    const time = formatDate(Number(workspace.value?.confirmed_at || 0), 'MM.DD HH:mm')
    return [version > 0 ? `v${version}` : '', time].filter(Boolean).join(' · ')
})

const swapBlock = computed<WeddingProgramAudioBlock | null>(() => {
    return acts.value[swapActIndex.value]?.audio_blocks?.[swapBlockIndex.value] || null
})
const swapCandidates = computed<WeddingMusicTrackDto[]>(() => swapBlock.value?.candidate_tracks || [])
const swapCurrentTrackId = computed(() => Number(swapBlock.value?.track_id || 0))

function blockKey(actIndex: number, blockIndex: number) {
    return `${actIndex}-${blockIndex}`
}

function isBlockPlaying(actIndex: number, blockIndex: number) {
    return state.playing && playingKey.value === blockKey(actIndex, blockIndex)
}

function padNo(value: number) {
    return String(value).padStart(2, '0')
}

function fmtTime(sec: number) {
    const total = Math.max(0, Math.floor(Number(sec) || 0))
    return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`
}

function confirmText(status: WeddingSceneConfirmStatus) {
    if (status === 'locked') return '已确认'
    if (status === 'swapped') return '已换曲'
    if (status === 'comment') return '待调整'
    return '待确认'
}

function firstCueLabel(track: WeddingMusicTrackDto) {
    return track.default_cues?.[0]?.label || ''
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function params() {
    const payload: { token?: string; order_id?: number } = {}
    if (token.value) payload.token = token.value
    if (orderId.value) payload.order_id = orderId.value
    return payload
}

async function load() {
    loading.value = true
    try {
        const res = await getWeddingProgramDetail(params())
        workspace.value = res.workspace
        program.value = res.program
        errorText.value = ''
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

function scrollToAct(index: number) {
    activeAct.value = index
    uni.pageScrollTo({
        selector: `#wd-act-${index}`,
        offsetTop: navPx + 52,
        duration: 300
    })
}

function playSceneCue(actIndex: number, blockIndex: number, scene: WeddingProgramSceneItem) {
    const block = acts.value[actIndex]?.audio_blocks?.[blockIndex]
    if (!block?.audio_url) {
        toast.info('该环节暂未配置音乐')
        return
    }
    haptic('light', 'wedding-cue')
    playingKey.value = blockKey(actIndex, blockIndex)
    engine.playCue({
        url: block.audio_url,
        title: block.track_title,
        sceneNo: scene.scene_no,
        cueSec: scene.cue_sec
    })
}

function togglePlay() {
    if (!state.currentUrl) {
        toast.info('先点一下 Cue 芯片开始试听')
        return
    }
    engine.togglePlay()
}

/* ---------------- 换歌 ---------------- */

function openSwap(actIndex: number, blockIndex: number) {
    swapActIndex.value = actIndex
    swapBlockIndex.value = blockIndex
    swapVisible.value = true
    engine.duckTo()
}

function closeSwap() {
    if (swappingId.value) return
    swapVisible.value = false
    engine.swellTo()
}

function previewCandidate(track: WeddingMusicTrackDto) {
    if (!track.audio_url) return
    playingKey.value = ''
    engine.playCue({
        url: track.audio_url,
        title: track.title,
        cueSec: track.default_cues?.[0]?.sec || 0
    })
}

async function chooseCandidate(track: WeddingMusicTrackDto) {
    if (swappingId.value) return
    swappingId.value = track.id
    try {
        const res = await swapWeddingTrack({
            ...params(),
            act_index: swapActIndex.value,
            audio_block_index: swapBlockIndex.value,
            candidate_track_id: track.id
        })
        workspace.value = res.workspace
        program.value = res.program
        toast.success('已更换，可继续试听')
        swapVisible.value = false
        engine.swellTo()
    } catch {
        // 请求层已提示
    } finally {
        swappingId.value = 0
    }
}

/* ---------------- 场景确认 / 批注 ---------------- */

async function submitFeedback(sceneNo: number, confirmStatus: 'locked' | 'comment', comment = '') {
    if (submittingFeedback.value) return
    submittingFeedback.value = true
    try {
        const res = await submitWeddingSceneFeedback({
            ...params(),
            scene_no: sceneNo,
            confirm_status: confirmStatus,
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
    haptic('light', 'wedding-scene-ok')
    const ok = await submitFeedback(scene.scene_no, 'locked')
    if (ok) toast.success('已标记满意')
}

function openComment(scene: WeddingProgramSceneItem) {
    if (locked.value) return
    commentScene.value = scene
    commentText.value = scene.couple_comment || ''
    commentVisible.value = true
}

function closeComment() {
    if (submittingFeedback.value) return
    commentVisible.value = false
}

async function submitComment() {
    const scene = commentScene.value
    if (!scene) return
    const text = commentText.value.trim()
    if (!text) {
        toast.info('请填写批注内容')
        return
    }
    const ok = await submitFeedback(scene.scene_no, 'comment', text)
    if (ok) {
        commentVisible.value = false
        toast.success('批注已提交')
    }
}

/* ---------------- 签署锁定 ---------------- */

function openSign() {
    if (locked.value) return
    const groom = workspace.value?.groom_name || ''
    const bride = workspace.value?.bride_name || ''
    signName.value = [groom, bride].filter(Boolean).join(' & ')
    signVisible.value = true
}

function closeSign() {
    if (signing.value) return
    signVisible.value = false
}

async function submitSign() {
    if (signing.value) return
    signing.value = true
    void engine.fadeOutAndPause()
    try {
        const res = await confirmWeddingProgramFinal({
            ...params(),
            ...(signName.value.trim() ? { confirmed_by_name: signName.value.trim() } : {})
        })
        workspace.value = res.workspace
        program.value = res.program
        signVisible.value = false
        toast.success('已签署锁定终版')
    } catch {
        // 请求层已提示
    } finally {
        signing.value = false
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证，请从备婚空间进入'
        loading.value = false
        return
    }
    load()
})

onUnload(() => {
    engine.pause()
})
</script>

<style lang="scss" scoped>
.stage {
    --wd-bg: #0f0e13;
    --wd-surface: #17151d;
    --wd-gold: #d6b26e;
    --wd-gold-line: rgba(214, 178, 110, 0.22);
    --wd-gold-fill: rgba(214, 178, 110, 0.12);
    --wd-ivory: #f6efe2;
    --wd-ivory-2: rgba(246, 239, 226, 0.64);
    --wd-ivory-3: rgba(246, 239, 226, 0.4);
    --wd-line: rgba(214, 178, 110, 0.16);

    min-height: 100vh;
    padding-bottom: 300rpx;
    background:
        radial-gradient(120% 46% at 52% 0%, rgba(214, 178, 110, 0.14) 0%, rgba(15, 14, 19, 0) 62%),
        linear-gradient(180deg, #121018 0%, var(--wd-bg) 34%, var(--wd-bg) 100%);
    color: var(--wd-ivory);
}

/* ========== 加载 / 异常 ========== */
.state {
    padding: var(--sp-4) 42rpx;

    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 200rpx;
    }

    &__sk {
        border-radius: 24rpx;
        background: rgba(246, 239, 226, 0.06);

        &--title {
            height: 96rpx;
        }

        &--block {
            height: 300rpx;
            margin-top: var(--sp-3);
        }
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-lg);
        color: var(--wd-ivory);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--wd-ivory-2);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 56rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        font-size: var(--fs-xs);
        color: var(--wd-gold);
    }
}

/* ========== 流程头 ========== */
.head {
    padding: var(--sp-2) 42rpx 0;

    &__eyebrow {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.26em;
        color: var(--wd-gold);
    }

    &__title {
        display: block;
        margin-top: 14rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-46);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--wd-ivory);
    }

    &__meta {
        display: flex;
        align-items: center;
        gap: var(--sp-2);
        margin-top: 14rpx;
    }

    &__meta-text {
        font-size: var(--fs-20);
        color: var(--wd-ivory-3);
    }

    &__locked {
        padding: 4rpx 14rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }
}

/* ========== 吸顶幕次目录 ========== */
.acts {
    position: sticky;
    z-index: 30;
    margin-top: var(--sp-3);
    padding: 14rpx 0;
    background: rgba(15, 14, 19, 0.86);
    backdrop-filter: blur(18px);

    &__scroll {
        width: 100%;
        white-space: nowrap;
    }

    &__row {
        display: flex;
        gap: 14rpx;
        padding: 0 42rpx;
    }
}

.act-pill {
    flex: none;
    padding: 14rpx 26rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid rgba(246, 239, 226, 0.14);
    background: rgba(23, 21, 29, 0.7);

    &__text {
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }

    &.is-active {
        border-color: var(--wd-gold);
        background: var(--wd-gold-fill);
        box-shadow: 0 0 24rpx rgba(214, 178, 110, 0.22);

        .act-pill__text {
            color: var(--wd-gold);
        }
    }
}

/* ========== 幕次 ========== */
.act {
    padding: var(--sp-4) 42rpx 0;

    &__head {
        display: flex;
        align-items: baseline;
        gap: var(--sp-2);
    }

    &__no {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.18em;
        color: var(--wd-gold);
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }
}

.block {
    margin-top: var(--sp-3);
}

/* 曲目头部条 */
.track {
    display: flex;
    align-items: center;
    gap: 14rpx;
    padding: 4rpx 0 16rpx;

    &__disc {
        flex: none;
        width: 56rpx;
        height: 56rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: radial-gradient(circle at 50% 50%, rgba(214, 178, 110, 0.32), rgba(23, 21, 29, 0.2) 70%);
        display: flex;
        align-items: center;
        justify-content: center;

        &.is-spin {
            animation: wd-spin 6s linear infinite;
        }
    }

    &__disc-core {
        width: 12rpx;
        height: 12rpx;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
        box-shadow: 0 0 12rpx rgba(214, 178, 110, 0.6);
    }

    &__meta {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__sub {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__swap {
        flex: none;
        padding: 10rpx 18rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
    }

    &__swap-text {
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }
}

/* 播放动效 */
.eq {
    flex: none;
    display: flex;
    align-items: flex-end;
    gap: 4rpx;
    height: 30rpx;

    &__bar {
        width: 5rpx;
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
        transform-origin: bottom;
        animation: wd-eq 0.9s ease-in-out infinite alternate;

        &:nth-child(2) {
            animation-delay: 0.18s;
        }

        &:nth-child(3) {
            animation-delay: 0.34s;
        }
    }
}

/* 场景卡 */
.scene {
    position: relative;
    margin-top: 18rpx;
    border-radius: 24rpx;
    overflow: hidden;
    border: 1rpx solid var(--wd-line);
    background: var(--wd-surface);

    &__bg {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        opacity: 0.5;
    }

    &__shade {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: linear-gradient(
            180deg,
            rgba(15, 14, 19, 0.3) 0%,
            rgba(15, 14, 19, 0.84) 52%,
            rgba(15, 14, 19, 0.98) 100%
        );
    }

    &__body {
        position: relative;
        padding: 26rpx;
    }

    &__top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__no {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.16em;
        color: var(--wd-ivory-3);
    }

    &__badge {
        padding: 6rpx 14rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid rgba(246, 239, 226, 0.16);

        &-text {
            font-size: var(--fs-18);
            color: var(--wd-ivory-2);
        }

        &.is-locked {
            border-color: rgba(143, 194, 148, 0.44);
            background: rgba(143, 194, 148, 0.12);

            .scene__badge-text {
                color: #a9c0ac;
            }
        }

        &.is-swapped,
        &.is-comment {
            border-color: var(--wd-gold-line);
            background: var(--wd-gold-fill);

            .scene__badge-text {
                color: var(--wd-gold);
            }
        }
    }

    &__title {
        display: block;
        margin-top: 16rpx;
        font-family: var(--font-serif);
        font-size: var(--fs-33);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__action {
        display: block;
        margin-top: 12rpx;
        font-size: var(--fs-22);
        line-height: var(--lh-body);
        color: var(--wd-ivory-2);
    }

    &__design {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-loose);
        color: var(--wd-ivory-3);
    }

    &__comment {
        display: block;
        margin-top: 14rpx;
        padding: 12rpx 16rpx;
        border-radius: var(--r-sm);
        background: rgba(214, 178, 110, 0.08);
        font-size: var(--fs-18);
        line-height: var(--lh-body);
        color: var(--wd-gold);
    }

    &__ops {
        display: flex;
        gap: 12rpx;
        margin-top: 18rpx;
    }
}

/* 发光 Cue 芯片 */
.cue {
    display: inline-flex;
    align-items: center;
    gap: 12rpx;
    margin-top: 20rpx;
    padding: 14rpx 24rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid rgba(214, 178, 110, 0.4);
    background: rgba(214, 178, 110, 0.14);
    box-shadow: 0 0 26rpx rgba(214, 178, 110, 0.26);

    &__dot {
        width: 10rpx;
        height: 10rpx;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
        box-shadow: 0 0 14rpx rgba(214, 178, 110, 0.9);
    }

    &__time {
        font-family: var(--font-serif);
        font-size: var(--fs-22);
        color: var(--wd-gold);
    }

    &__label {
        font-size: var(--fs-22);
        color: var(--wd-ivory);
    }
}

.op {
    min-width: 128rpx;
    padding: 12rpx 26rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid rgba(246, 239, 226, 0.18);
    text-align: center;

    &__text {
        font-size: var(--fs-20);
        color: var(--wd-ivory-2);
    }

    &.is-on {
        border-color: var(--wd-gold-line);
        background: var(--wd-gold-fill);

        .op__text {
            color: var(--wd-gold);
        }
    }
}

/* ========== 吸底 Mini-Player ========== */
.dock {
    position: fixed;
    left: 24rpx;
    right: 24rpx;
    bottom: calc(20rpx + env(safe-area-inset-bottom));
    z-index: 60;

    &__inner {
        display: flex;
        align-items: center;
        gap: 14rpx;
        padding: 14rpx 16rpx 14rpx 20rpx;
        border-radius: 40rpx;
        border: 1rpx solid rgba(214, 178, 110, 0.28);
        background: rgba(23, 21, 29, 0.88);
        backdrop-filter: blur(24px);
        box-shadow: 0 16rpx 48rpx rgba(0, 0, 0, 0.55);
    }

    &__player {
        flex: 1;
        min-width: 0;
        display: flex;
        align-items: center;
        gap: 16rpx;
    }

    &__play {
        flex: none;
        width: 72rpx;
        height: 72rpx;
        border-radius: var(--r-pill);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #1a1510;
        background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        box-shadow: 0 0 24rpx rgba(214, 178, 110, 0.36);
    }

    &__pause {
        display: flex;
        align-items: center;
        gap: 6rpx;
    }

    &__pause-bar {
        width: 8rpx;
        height: 26rpx;
        border-radius: var(--r-pill);
        background: #1a1510;
    }

    &__meta {
        flex: 1;
        min-width: 0;
    }

    &__title-row {
        display: flex;
        align-items: center;
        gap: 10rpx;
        min-width: 0;
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-22);
        font-weight: var(--fw-medium);
        color: var(--wd-ivory);
    }

    &__scene {
        flex: none;
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }

    &__bar {
        height: 4rpx;
        margin-top: 10rpx;
        border-radius: var(--r-pill);
        background: rgba(246, 239, 226, 0.12);
        overflow: hidden;
    }

    &__bar-fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--wd-gold);
    }

    &__time {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__sign {
        flex: none;
        padding: 20rpx 26rpx;
        border-radius: var(--r-pill);
        background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
    }

    &__sign-text {
        font-size: var(--fs-20);
        font-weight: var(--fw-semibold);
        color: #1a1510;
    }

    &__seal {
        flex: none;
        display: flex;
        align-items: center;
        gap: 12rpx;
        padding: 12rpx 18rpx 12rpx 12rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--wd-gold-line);
        background: var(--wd-gold-fill);
    }

    &__seal-mark {
        width: 52rpx;
        height: 52rpx;
        border-radius: var(--r-sm);
        border: 1rpx solid rgba(214, 178, 110, 0.6);
        display: flex;
        align-items: center;
        justify-content: center;
        font-family: var(--font-serif);
        font-size: var(--fs-25);
        color: var(--wd-gold);
    }

    &__seal-meta {
        display: flex;
        flex-direction: column;
    }

    &__seal-title {
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }

    &__seal-text {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        color: var(--wd-ivory-2);
    }
}

/* ========== 换歌抽屉 ========== */
.sheet {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 120;
    display: flex;
    align-items: flex-end;

    &__mask {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0, 0, 0, 0.62);
    }

    &__panel {
        position: relative;
        width: 100%;
        max-height: 72vh;
        display: flex;
        flex-direction: column;
        border-radius: 32rpx 32rpx 0 0;
        border-top: 1rpx solid rgba(214, 178, 110, 0.24);
        background: var(--wd-surface);
        padding-bottom: env(safe-area-inset-bottom);
        box-shadow: 0 -20rpx 60rpx rgba(0, 0, 0, 0.5);
    }

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: var(--sp-3) var(--sp-3) var(--sp-2) var(--sp-4);
    }

    &__title {
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-ivory);
    }

    &__close {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        color: var(--wd-ivory-2);
    }

    &__body {
        flex: 1;
        min-height: 0;
        max-height: 56vh;
    }

    &__bottom-space {
        height: var(--sp-3);
    }
}

.cand {
    display: flex;
    align-items: center;
    gap: 14rpx;
    margin: 0 var(--sp-3) 12rpx;
    padding: 18rpx;
    border-radius: var(--r-sm);
    border: 1rpx solid rgba(246, 239, 226, 0.1);
    background: rgba(246, 239, 226, 0.04);

    &.is-current {
        border-color: var(--wd-gold-line);
        background: rgba(214, 178, 110, 0.08);
    }

    &__play {
        flex: none;
        width: 64rpx;
        height: 64rpx;
        border-radius: var(--r-pill);
        display: flex;
        align-items: center;
        justify-content: center;
        border: 1rpx solid var(--wd-gold-line);
        color: var(--wd-gold);
    }

    &__meta {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-22);
        color: var(--wd-ivory);
    }

    &__sub {
        display: block;
        margin-top: 4rpx;
        font-size: var(--fs-18);
        color: var(--wd-ivory-3);
    }

    &__pick {
        flex: none;
        padding: 12rpx 20rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid rgba(214, 178, 110, 0.4);
        background: var(--wd-gold-fill);

        &.is-busy {
            opacity: 0.6;
        }
    }

    &__pick-text {
        font-size: var(--fs-18);
        color: var(--wd-gold);
    }
}

/* ========== 弹窗 ========== */
.modal {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 130;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 56rpx;

    &__mask {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(0, 0, 0, 0.66);
    }

    &__panel {
        position: relative;
        width: 100%;
        padding: var(--sp-4);
        border-radius: 28rpx;
        border: 1rpx solid rgba(214, 178, 110, 0.24);
        background: var(--wd-surface);
        box-shadow: 0 24rpx 64rpx rgba(0, 0, 0, 0.55);
    }

    &__title {
        display: block;
        font-family: var(--font-serif);
        font-size: var(--fs-30);
        color: var(--wd-ivory);
    }

    &__sub {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-20);
        line-height: var(--lh-body);
        color: var(--wd-ivory-3);
    }

    &__actions {
        display: flex;
        gap: 14rpx;
        margin-top: var(--sp-3);
    }

    &__btn {
        flex: 1;
        padding: 20rpx 0;
        border-radius: var(--r-pill);
        border: 1rpx solid rgba(246, 239, 226, 0.16);
        text-align: center;

        &--gold {
            border-color: rgba(214, 178, 110, 0.5);
            background: linear-gradient(135deg, #ecd49c 0%, #c9a35c 100%);
        }
    }

    &__btn-text {
        font-size: var(--fs-22);
        color: var(--wd-ivory-2);

        &--dark {
            font-weight: var(--fw-semibold);
            color: #1a1510;
        }
    }
}

.field {
    width: 100%;
    box-sizing: border-box;
    margin-top: var(--sp-3);
    padding: 20rpx 24rpx;
    border-radius: var(--r-sm);
    border: 1rpx solid rgba(246, 239, 226, 0.14);
    background: rgba(246, 239, 226, 0.05);
    font-size: var(--fs-xs);
    color: var(--wd-ivory);

    &--area {
        height: 220rpx;
        line-height: var(--lh-body);
    }
}

.foot-space {
    height: var(--sp-5);
}

@keyframes wd-spin {
    from {
        transform: rotate(0deg);
    }
    to {
        transform: rotate(360deg);
    }
}

@keyframes wd-eq {
    from {
        transform: scaleY(0.32);
    }
    to {
        transform: scaleY(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .track__disc.is-spin,
    .eq__bar {
        animation: none;
    }
}
</style>
