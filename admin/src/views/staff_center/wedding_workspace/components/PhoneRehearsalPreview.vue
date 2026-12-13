<template>
    <div class="rehearsal">
        <div class="rehearsal__phone">
            <div class="rehearsal__stage">
                <div
                    class="backdrop"
                    :style="
                        heroCoverUrl ? { backgroundImage: `url(${heroCoverUrl})` } : undefined
                    "
                >
                    <div class="backdrop__scrim"></div>
                </div>

                <div class="rehearsal__scroll">
                    <header class="hero">
                        <div class="hero__names">{{ coupleNames }}</div>
                        <div class="hero__meta">
                            <span class="hero__eyebrow">WEDDING</span>
                            <span class="hero__seal" :class="`is-${statusKey}`">
                                {{ statusText }}
                            </span>
                        </div>
                        <div class="hero__rule"></div>
                        <div v-if="daysLeft !== null" class="hero__cd">
                            <template v-if="daysLeft > 0">
                                <span class="hero__cd-pre">距婚礼还有</span>
                                <span class="hero__cd-num">{{ daysLeft }}</span>
                                <span class="hero__cd-unit">天</span>
                            </template>
                            <span v-else class="hero__cd-today">就是今天</span>
                        </div>
                    </header>

                    <div v-if="serviceDateText || venueName" class="meta-card">
                        <div v-if="serviceDateText" class="meta-card__col">
                            <span class="meta-card__label">婚礼时间</span>
                            <span class="meta-card__value">{{ serviceDateText }}</span>
                        </div>
                        <div v-if="serviceDateText && venueName" class="meta-card__divider"></div>
                        <div v-if="venueName" class="meta-card__col">
                            <span class="meta-card__label">婚礼地点</span>
                            <span class="meta-card__value meta-card__value--ellipsis">
                                {{ venueName }}
                            </span>
                        </div>
                    </div>

                    <section class="flow-card">
                        <div class="flow-card__head">
                            <span class="flow-card__title">婚礼流程</span>
                            <span class="flow-card__count">共 {{ totalScenes }} 环节</span>
                        </div>

                        <template v-if="actGroups.length">
                            <div
                                v-for="group in actGroups"
                                :key="group.key"
                                class="flow-group"
                            >
                                <span v-if="actGroups.length > 1" class="flow-group__title">
                                    {{ padNo(group.actIndex + 1) }} · {{ group.title }}
                                </span>

                                <div
                                    v-for="item in group.items"
                                    :key="`${item.actCode}-${item.blockIndex}-${item.scene.scene_no}`"
                                    class="row"
                                    :class="{ 'is-open': activeSceneNo === item.scene.scene_no }"
                                >
                                    <div class="row__main" @click="onRowTap(item)">
                                        <span
                                            class="row__no"
                                            :class="{ 'is-playing': isScenePlaying(item) }"
                                        >
                                            {{ padNo(item.scene.scene_no) }}
                                        </span>
                                        <div class="row__info">
                                            <span class="row__title">
                                                {{ item.scene.title || '未命名环节' }}
                                            </span>
                                            <span
                                                v-if="item.block.track_title"
                                                class="row__sub"
                                                :class="{ 'is-playing': isScenePlaying(item) }"
                                            >
                                                ♪ {{ item.block.track_title }} ·
                                                {{ formatSec(item.scene.cue_sec) }}
                                            </span>
                                        </div>
                                        <div class="row__right">
                                            <span
                                                v-if="
                                                    item.scene.confirm_status === 'locked' ||
                                                    item.scene.confirm_status === 'swapped'
                                                "
                                                class="row__ok"
                                            >
                                                ✓
                                            </span>
                                            <span
                                                v-else-if="item.scene.confirm_status === 'comment'"
                                                class="row__dot"
                                            ></span>
                                            <button
                                                v-if="item.block.audio_url"
                                                class="row__play"
                                                :class="{ 'is-on': isScenePlaying(item) }"
                                                type="button"
                                                @click.stop="onPlayTap(item)"
                                            >
                                                <span v-if="isScenePlaying(item)" class="row__bars">
                                                    <span class="row__bar"></span>
                                                    <span class="row__bar"></span>
                                                </span>
                                                <span v-else>▶</span>
                                            </button>
                                        </div>
                                    </div>

                                    <div
                                        v-if="activeSceneNo === item.scene.scene_no"
                                        class="row__detail"
                                    >
                                        <p v-if="item.scene.action_prompt" class="row__action">
                                            {{ item.scene.action_prompt }}
                                        </p>
                                        <p v-if="item.scene.mc_design" class="row__design">
                                            {{ item.scene.mc_design }}
                                        </p>
                                        <p v-if="item.scene.couple_comment" class="row__comment">
                                            批注 · {{ item.scene.couple_comment }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <div v-else class="rehearsal-empty">尚未套用母版</div>
                    </section>
                </div>
            </div>

            <footer class="mini-player">
                <button class="mini-player__toggle" type="button" @click="togglePlay">
                    <span v-if="isPlaying">❚❚</span>
                    <span v-else>▶</span>
                </button>
                <div class="mini-player__main">
                    <div class="mini-player__title">
                        {{ activeTrackTitle || '轻触环节播放键开始试听' }}
                    </div>
                    <div
                        class="mini-player__progress"
                        role="presentation"
                        @click="handleSeek"
                    >
                        <div
                            class="mini-player__bar"
                            :style="{ width: `${progressPercent}%` }"
                        ></div>
                    </div>
                </div>
                <span class="mini-player__time">
                    {{ formatSec(currentSec) }} / {{ formatSec(durationSec) }}
                </span>
                <audio
                    ref="previewAudioRef"
                    preload="none"
                    @timeupdate="handleTimeUpdate"
                    @loadedmetadata="handleLoadedMetadata"
                    @play="isPlaying = true"
                    @pause="isPlaying = false"
                    @ended="isPlaying = false"
                ></audio>
            </footer>
        </div>
    </div>
</template>

<script setup lang="ts">
import type {
    WeddingCeremonyStatus,
    WeddingProgramActItem,
    WeddingProgramAudioBlock,
    WeddingProgramSceneItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import {
    WEDDING_ACT_LABEL,
    WEDDING_CEREMONY_STATUS_LABEL
} from '@shared/contracts'
import { formatDate, parseDateValue } from '@shared/utils/format'
import { computed, ref } from 'vue'

const props = defineProps<{
    workspace: WeddingWorkspaceDto | null
    orderSummary: Record<string, any> | null
    acts: WeddingProgramActItem[]
    programTitle?: string
    coverUrl?: string
}>()

interface FlowItem {
    actCode: string
    actIndex: number
    blockIndex: number
    block: WeddingProgramAudioBlock
    scene: WeddingProgramSceneItem
}

interface ActGroup {
    key: string
    actIndex: number
    title: string
    items: FlowItem[]
}

const previewAudioRef = ref<HTMLAudioElement | null>(null)
const activeSceneNo = ref(0)
const activeTrackTitle = ref('')
const isPlaying = ref(false)
const currentSec = ref(0)
const durationSec = ref(0)

const actGroups = computed<ActGroup[]>(() => {
    const groups: ActGroup[] = []
    ;(props.acts || []).forEach((act, actIndex) => {
        const items: FlowItem[] = []
        ;(act.audio_blocks || []).forEach((block, blockIndex) => {
            ;(block.scenes || []).forEach((scene) => {
                items.push({
                    actCode: act.act_code,
                    actIndex,
                    blockIndex,
                    block,
                    scene
                })
            })
        })
        if (items.length > 0) {
            groups.push({
                key: `${act.act_code}-${actIndex}`,
                actIndex,
                title: act.act_title || actLabel(act.act_code),
                items
            })
        }
    })
    return groups
})

const allScenes = computed(() => actGroups.value.flatMap((group) => group.items.map((i) => i.scene)))

const totalScenes = computed(() => allScenes.value.length)

const heroCoverUrl = computed(() => {
    const explicit = String(props.coverUrl || '').trim()
    if (explicit) return explicit
    const workspaceCover = String(props.workspace?.rehearsal_cover_url || '').trim()
    if (workspaceCover) return workspaceCover
    const memorial = String(props.workspace?.memorial_photos?.[0] || '').trim()
    if (memorial) return memorial
    return (
        allScenes.value.find((scene) => String(scene.mood_image_url || '').trim())
            ?.mood_image_url || ''
    )
})

const coupleNames = computed(() => {
    const groom = String(props.workspace?.groom_name || '').trim()
    const bride = String(props.workspace?.bride_name || '').trim()
    if (groom || bride) {
        return [groom, bride].filter(Boolean).join(' & ')
    }
    return String(
        props.orderSummary?.customer_name || props.programTitle || '仪式原声流程'
    )
})

const statusKey = computed(() => String(props.workspace?.ceremony_status || 'draft'))

const statusText = computed(() => {
    if (statusKey.value === 'published') return '待确认'
    if (statusKey.value === 'confirmed') return '已定稿'
    return WEDDING_CEREMONY_STATUS_LABEL[statusKey.value as WeddingCeremonyStatus] || '草稿'
})

const serviceDateText = computed(() => {
    const date = parseDateValue(props.orderSummary?.service_date)
    return date ? formatDate(date, 'YYYY.MM.DD') : ''
})

const daysLeft = computed<number | null>(() => {
    const date = parseDateValue(props.orderSummary?.service_date)
    if (!date) return null
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    const target = new Date(date.getFullYear(), date.getMonth(), date.getDate())
    const diff = Math.round((target.getTime() - today.getTime()) / 86400000)
    return diff >= 0 ? diff : null
})

const venueName = computed(() => String(props.orderSummary?.service_address || '').trim())

const progressPercent = computed(() => {
    if (durationSec.value <= 0) return 0
    return Math.min(100, Math.round((currentSec.value / durationSec.value) * 100))
})

const padNo = (value: number) => String(Math.max(0, Math.floor(Number(value) || 0))).padStart(2, '0')

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const minute = Math.floor(safe / 60)
    const second = safe % 60
    return `${String(minute).padStart(2, '0')}:${String(second).padStart(2, '0')}`
}

const actLabel = (code: string) => (WEDDING_ACT_LABEL as Record<string, string>)[code] || code

const isScenePlaying = (item: FlowItem) =>
    isPlaying.value && activeSceneNo.value === item.scene.scene_no

const seekWhenReady = (audio: HTMLAudioElement, sec: number) => {
    if (audio.readyState >= 1) {
        audio.currentTime = sec
        return
    }
    audio.addEventListener(
        'loadedmetadata',
        () => {
            audio.currentTime = sec
        },
        { once: true }
    )
}

const playCue = async (item: FlowItem) => {
    const audio = previewAudioRef.value
    if (!audio || !item.block.audio_url) return
    if (audio.getAttribute('src') !== item.block.audio_url) {
        audio.src = item.block.audio_url
    }
    activeTrackTitle.value = item.block.track_title || item.block.block_title || ''
    activeSceneNo.value = item.scene.scene_no
    seekWhenReady(audio, Math.max(0, Number(item.scene.cue_sec || 0)))
    try {
        await audio.play()
    } catch {
        // 浏览器阻止自动播放时保持暂停
    }
}

const onRowTap = (item: FlowItem) => {
    if (activeSceneNo.value === item.scene.scene_no) {
        activeSceneNo.value = 0
        return
    }
    activeSceneNo.value = item.scene.scene_no
    if (!isScenePlaying(item) && item.block.audio_url) {
        void playCue(item)
    }
}

const onPlayTap = (item: FlowItem) => {
    if (isScenePlaying(item)) {
        togglePlay()
        return
    }
    void playCue(item)
}

const togglePlay = async () => {
    const audio = previewAudioRef.value
    if (!audio) return
    if (isPlaying.value) {
        audio.pause()
        return
    }
    if (!audio.getAttribute('src')) {
        const firstGroup = actGroups.value[0]
        const firstItem = firstGroup?.items?.[0]
        if (!firstItem?.block.audio_url) return
        audio.src = firstItem.block.audio_url
        activeTrackTitle.value =
            firstItem.block.track_title || firstItem.block.block_title || ''
        activeSceneNo.value = firstItem.scene.scene_no
        seekWhenReady(
            audio,
            Math.max(
                0,
                Number(firstItem.block.start_sec || 0) +
                    Number(firstItem.scene.cue_sec || 0)
            )
        )
    }
    try {
        await audio.play()
    } catch {
        // 忽略播放失败
    }
}

const handleSeek = (event: MouseEvent) => {
    const audio = previewAudioRef.value
    if (!audio || durationSec.value <= 0) return
    const target = event.currentTarget as HTMLElement
    const rect = target.getBoundingClientRect()
    const ratio = Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width))
    audio.currentTime = ratio * durationSec.value
}

const handleTimeUpdate = () => {
    const audio = previewAudioRef.value
    if (!audio) return
    currentSec.value = audio.currentTime
}

const handleLoadedMetadata = () => {
    const audio = previewAudioRef.value
    if (!audio) return
    durationSec.value = Number.isFinite(audio.duration) ? audio.duration : 0
}
</script>

<style scoped lang="scss">
.rehearsal {
    display: flex;
    justify-content: center;
}

.rehearsal__phone {
    display: flex;
    flex-direction: column;
    width: 100%;
    max-width: 360px;
    height: 720px;
    overflow: hidden;
    color-scheme: only dark;
    color: #f5ead3;
    background: linear-gradient(158deg, #221a12 0%, #120f0c 48%, #0d0b09 100%);
    border: 1px solid rgba(214, 178, 110, 0.24);
    border-radius: 22px;
    box-shadow: 0 18px 40px rgba(8, 7, 10, 0.45);
}

.rehearsal__stage {
    position: relative;
    flex: 1;
    min-height: 0;
}

.backdrop {
    position: absolute;
    inset: 0 0 auto;
    height: 300px;
    pointer-events: none;
    background-color: #1b1712;
    background-position: center top;
    background-size: cover;
}

.backdrop__scrim {
    position: absolute;
    inset: 0;
    background: linear-gradient(
        180deg,
        rgba(14, 12, 10, 0.42) 0%,
        rgba(15, 12, 10, 0.72) 46%,
        #0d0b09 100%
    );
}

.rehearsal__scroll {
    position: relative;
    z-index: 1;
    height: 100%;
    padding: 22px 14px 18px;
    overflow-y: auto;
    scroll-behavior: smooth;

    &::-webkit-scrollbar {
        width: 4px;
    }

    &::-webkit-scrollbar-thumb {
        background: rgba(214, 178, 110, 0.3);
        border-radius: 4px;
    }
}

.hero {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    padding: 0 4px;
}

.hero__names {
    font-family: 'Songti SC', 'STSong', serif;
    font-size: 30px;
    font-weight: 600;
    line-height: 1.2;
    letter-spacing: 0.04em;
    color: #f7ecda;
    text-shadow: 0 2px 16px rgba(0, 0, 0, 0.4);
}

.hero__meta {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 8px;
}

.hero__eyebrow {
    font-size: 12px;
    letter-spacing: 0.32em;
    color: rgba(214, 178, 110, 0.8);
}

.hero__seal {
    padding: 2px 9px;
    font-size: 10px;
    color: #d6b26e;
    background: rgba(214, 178, 110, 0.14);
    border: 1px solid rgba(214, 178, 110, 0.36);
    border-radius: 999px;

    &.is-published {
        color: #e6c98d;
        background: rgba(214, 178, 110, 0.18);
    }

    &.is-confirmed {
        color: #9fd6b0;
        background: rgba(95, 180, 130, 0.14);
        border-color: rgba(95, 180, 130, 0.4);
    }
}

.hero__rule {
    width: 28px;
    height: 1px;
    margin: 12px 0 10px;
    background: rgba(214, 178, 110, 0.45);
}

.hero__cd {
    display: flex;
    align-items: baseline;
    gap: 4px;
}

.hero__cd-pre {
    font-size: 12px;
    letter-spacing: 0.08em;
    color: rgba(245, 234, 211, 0.62);
}

.hero__cd-num {
    font-family: 'Songti SC', 'STSong', serif;
    font-size: 30px;
    font-weight: 600;
    line-height: 1;
    color: #e8cd93;
}

.hero__cd-unit {
    font-size: 12px;
    color: rgba(245, 234, 211, 0.62);
}

.hero__cd-today {
    font-size: 16px;
    font-weight: 500;
    letter-spacing: 0.14em;
    color: #e8cd93;
}

.meta-card {
    display: flex;
    gap: 12px;
    align-items: stretch;
    margin: 18px 0 0;
    padding: 12px 14px;
    background: rgba(28, 23, 18, 0.52);
    border: 1px solid rgba(214, 178, 110, 0.16);
    border-radius: 14px;
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
}

.meta-card__col {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 3px;
    min-width: 0;
}

.meta-card__label {
    font-size: 10px;
    letter-spacing: 0.08em;
    color: rgba(245, 234, 211, 0.42);
}

.meta-card__value {
    font-size: 13px;
    color: #f0e5cf;
}

.meta-card__value--ellipsis {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.meta-card__divider {
    flex: none;
    width: 1px;
    background: rgba(245, 234, 211, 0.12);
}

.flow-card {
    margin-top: 12px;
    overflow: hidden;
    background: rgba(26, 22, 17, 0.62);
    border: 1px solid rgba(214, 178, 110, 0.16);
    border-radius: 16px;
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
}

.flow-card__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    padding: 14px 14px 10px;
}

.flow-card__title {
    font-size: 15px;
    font-weight: 600;
    color: #f5ead3;
}

.flow-card__count {
    font-size: 10px;
    color: rgba(245, 234, 211, 0.4);
}

.flow-group__title {
    display: block;
    padding: 8px 14px 2px;
    font-family: 'Songti SC', 'STSong', serif;
    font-size: 10px;
    letter-spacing: 0.16em;
    color: rgba(214, 178, 110, 0.72);
}

.row {
    border-top: 1px solid rgba(245, 234, 211, 0.08);

    &.is-open {
        background: rgba(214, 178, 110, 0.05);
    }
}

.row__main {
    display: flex;
    gap: 8px;
    align-items: center;
    padding: 10px 14px;
    cursor: pointer;
}

.row__no {
    flex: none;
    width: 22px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    letter-spacing: 0.04em;
    color: rgba(245, 234, 211, 0.38);

    &.is-playing {
        color: #d6b26e;
    }
}

.row__info {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}

.row__title {
    overflow: hidden;
    font-size: 13px;
    font-weight: 500;
    line-height: 1.35;
    color: #f3e9d7;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.row__sub {
    overflow: hidden;
    font-size: 10px;
    color: rgba(245, 234, 211, 0.4);
    text-overflow: ellipsis;
    white-space: nowrap;

    &.is-playing {
        color: #e0bd7c;
    }
}

.row__right {
    display: flex;
    flex: none;
    gap: 8px;
    align-items: center;
}

.row__ok {
    font-size: 12px;
    color: #9fd6b0;
}

.row__dot {
    width: 6px;
    height: 6px;
    background: #d6b26e;
    border-radius: 50%;
}

.row__play {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    font-size: 10px;
    color: rgba(245, 234, 211, 0.62);
    cursor: pointer;
    background: rgba(245, 234, 211, 0.06);
    border: 1px solid rgba(245, 234, 211, 0.12);
    border-radius: 50%;
    transition: all 0.16s ease;

    &.is-on {
        color: #e8cd93;
        background: rgba(214, 178, 110, 0.16);
        border-color: rgba(214, 178, 110, 0.4);
    }
}

.row__bars {
    display: flex;
    gap: 2px;
    align-items: center;
}

.row__bar {
    width: 2px;
    height: 9px;
    background: currentColor;
    border-radius: 2px;
    animation: row-bar 900ms ease-in-out infinite;

    &:nth-child(2) {
        animation-delay: -450ms;
    }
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
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 4px 14px 12px 44px;
    border-top: 1px solid rgba(245, 234, 211, 0.08);
}

.row__action {
    margin: 0;
    font-size: 10px;
    line-height: 1.6;
    color: rgba(232, 205, 147, 0.8);
}

.row__design {
    margin: 0;
    font-size: 12px;
    line-height: 1.65;
    color: rgba(245, 234, 211, 0.68);
    white-space: pre-wrap;
}

.row__comment {
    margin: 0;
    padding: 6px 9px;
    font-size: 10px;
    line-height: 1.6;
    color: #f0d9a8;
    background: rgba(214, 178, 110, 0.1);
    border: 1px solid rgba(214, 178, 110, 0.22);
    border-radius: 8px;
}

.rehearsal-empty {
    padding: 26px 14px;
    font-size: 11px;
    color: rgba(245, 234, 211, 0.32);
    text-align: center;
}

.mini-player {
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 12px 14px;
    background: rgba(9, 8, 7, 0.88);
    border-top: 1px solid rgba(214, 178, 110, 0.18);
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}

.mini-player__toggle {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    font-size: 11px;
    color: #16110b;
    cursor: pointer;
    background: linear-gradient(135deg, #e8cd93, #c99c4f);
    border: none;
    border-radius: 50%;
}

.mini-player__main {
    flex: 1;
    min-width: 0;
}

.mini-player__title {
    margin-bottom: 6px;
    overflow: hidden;
    font-size: 11px;
    color: rgba(245, 234, 211, 0.78);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.mini-player__progress {
    height: 3px;
    cursor: pointer;
    background: rgba(245, 234, 211, 0.14);
    border-radius: 3px;
}

.mini-player__bar {
    height: 100%;
    background: linear-gradient(90deg, #c99c4f, #e8cd93);
    border-radius: 3px;
    transition: width 0.2s linear;
}

.mini-player__time {
    flex: none;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 9px;
    color: rgba(245, 234, 211, 0.4);
}
</style>
