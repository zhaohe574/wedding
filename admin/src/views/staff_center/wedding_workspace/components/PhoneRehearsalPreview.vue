<template>
    <div class="rehearsal">
        <div class="rehearsal__phone">
            <header class="rehearsal__head">
                <div class="rehearsal__title-row">
                    <span class="rehearsal__title">{{ programTitle || '听觉彩排' }}</span>
                    <span class="rehearsal__badge" :class="`is-${statusKey}`">{{ statusText }}</span>
                </div>
                <div class="rehearsal__couple">{{ coupleNames }}</div>
                <div class="rehearsal__acts">
                    <button
                        v-for="act in actPills"
                        :key="act.act_code"
                        class="act-pill"
                        :class="{ 'is-active': activeAct === act.act_code }"
                        type="button"
                        @click="jumpAct(act.act_code)"
                    >
                        {{ actLabel(act.act_code) }}
                    </button>
                </div>
            </header>

            <div ref="bodyRef" class="rehearsal__body">
                <section
                    v-for="act in visibleActs"
                    :key="act.act_code"
                    class="rehearsal-act"
                    :data-act="act.act_code"
                >
                    <div class="rehearsal-act__head">
                        <span>{{ actLabel(act.act_code) }}</span>
                        <span v-if="act.act_title" class="rehearsal-act__title">
                            {{ act.act_title }}
                        </span>
                    </div>

                    <div v-if="!act.audio_blocks.length" class="rehearsal-empty">待编排</div>

                    <div
                        v-for="(block, blockIndex) in act.audio_blocks"
                        :key="`${act.act_code}-${blockIndex}`"
                        class="audio-block"
                    >
                        <div class="audio-block__head">
                            <span class="audio-block__note">♪</span>
                            <span class="audio-block__title">
                                {{ block.track_title || block.block_title || '未绑定曲目' }}
                            </span>
                            <span v-if="block.track_title && block.audio_url" class="audio-block__start">
                                {{ formatSec(block.start_sec) }}
                            </span>
                        </div>

                        <article
                            v-for="scene in block.scenes"
                            :key="scene.scene_no"
                            class="scene"
                            :class="{
                                'is-active': activeSceneKey === String(scene.scene_no),
                                'is-flagged': Boolean(scene.couple_comment) || scene.confirm_status !== 'pending'
                            }"
                        >
                            <div
                                class="scene__bg"
                                :style="
                                    scene.mood_image_url
                                        ? { backgroundImage: `url(${scene.mood_image_url})` }
                                        : undefined
                                "
                            ></div>
                            <div class="scene__body">
                                <div class="scene__head">
                                    <span class="scene__no">{{ scene.scene_no }}</span>
                                    <span class="scene__title">{{ scene.title || '未命名环节' }}</span>
                                </div>
                                <p v-if="scene.action_prompt" class="scene__action">
                                    {{ scene.action_prompt }}
                                </p>
                                <p v-if="scene.mc_design" class="scene__mc">{{ scene.mc_design }}</p>
                                <div class="scene__chips">
                                    <button
                                        class="cue-chip"
                                        type="button"
                                        :disabled="!block.audio_url"
                                        @click="playCue(block, scene)"
                                    >
                                        <span class="cue-chip__time">{{ formatSec(scene.cue_sec) }}</span>
                                        {{ scene.cue_button_label || '试听' }}
                                    </button>
                                </div>
                                <div v-if="scene.couple_comment" class="scene__comment">
                                    新人批注：{{ scene.couple_comment }}
                                </div>
                            </div>
                        </article>
                    </div>
                </section>

                <div v-if="!visibleActs.length" class="rehearsal-empty rehearsal-empty--page">
                    尚未套用母版
                </div>
            </div>

            <footer class="mini-player">
                <button class="mini-player__toggle" type="button" @click="togglePlay">
                    <span v-if="isPlaying">❚❚</span>
                    <span v-else>▶</span>
                </button>
                <div class="mini-player__main">
                    <div class="mini-player__title">
                        {{ activeTrackTitle || '点击 Cue 点试听' }}
                    </div>
                    <div
                        class="mini-player__progress"
                        role="presentation"
                        @click="handleSeek"
                    >
                        <div class="mini-player__bar" :style="{ width: `${progressPercent}%` }"></div>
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
import {
    WEDDING_ACT_LABEL,
    WEDDING_CEREMONY_STATUS_LABEL
} from '@shared/contracts'
import type {
    WeddingActCode,
    WeddingCeremonyStatus,
    WeddingProgramActItem,
    WeddingProgramAudioBlock,
    WeddingProgramSceneItem,
    WeddingWorkspaceDto
} from '@shared/contracts'
import { computed, ref } from 'vue'

const props = defineProps<{
    workspace: WeddingWorkspaceDto | null
    orderSummary: Record<string, any> | null
    acts: WeddingProgramActItem[]
    programTitle?: string
}>()

const previewAudioRef = ref<HTMLAudioElement | null>(null)
const bodyRef = ref<HTMLElement | null>(null)
const activeAct = ref<WeddingActCode>('act1')
const activeSceneKey = ref('')
const activeTrackTitle = ref('')
const isPlaying = ref(false)
const currentSec = ref(0)
const durationSec = ref(0)

const visibleActs = computed(() => (props.acts || []).filter((act) => act.audio_blocks.length > 0))

const actPills = computed(() => props.acts || [])

const coupleNames = computed(() => {
    const groom = props.workspace?.groom_name?.trim() || ''
    const bride = props.workspace?.bride_name?.trim() || ''
    if (groom || bride) {
        return `${groom || '新郎'} × ${bride || '新娘'}`
    }
    return String(props.orderSummary?.customer_name || '未填写新人信息')
})

const statusKey = computed(() => String(props.workspace?.ceremony_status || 'draft'))

const statusText = computed(
    () =>
        WEDDING_CEREMONY_STATUS_LABEL[statusKey.value as WeddingCeremonyStatus] || '草稿'
)

const progressPercent = computed(() => {
    if (durationSec.value <= 0) return 0
    return Math.min(100, Math.round((currentSec.value / durationSec.value) * 100))
})

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const minute = Math.floor(safe / 60)
    const second = safe % 60
    return `${String(minute).padStart(2, '0')}:${String(second).padStart(2, '0')}`
}

const actLabel = (code: string) => (WEDDING_ACT_LABEL as Record<string, string>)[code] || code

const jumpAct = (code: WeddingActCode) => {
    activeAct.value = code
    const target = bodyRef.value?.querySelector<HTMLElement>(`[data-act="${code}"]`)
    target?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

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

const playCue = async (block: WeddingProgramAudioBlock, scene: WeddingProgramSceneItem) => {
    const audio = previewAudioRef.value
    if (!audio || !block.audio_url) return
    if (audio.getAttribute('src') !== block.audio_url) {
        audio.src = block.audio_url
    }
    activeTrackTitle.value = block.track_title || block.block_title || ''
    activeSceneKey.value = String(scene.scene_no)
    seekWhenReady(audio, Math.max(0, Number(scene.cue_sec || block.start_sec || 0)))
    try {
        await audio.play()
    } catch {
        // 浏览器阻止自动播放时保持暂停
    }
}

const togglePlay = async () => {
    const audio = previewAudioRef.value
    if (!audio) return
    if (isPlaying.value) {
        audio.pause()
        return
    }
    if (!audio.getAttribute('src')) {
        const firstAct = visibleActs.value[0]
        const firstBlock = firstAct?.audio_blocks?.[0]
        const firstScene = firstBlock?.scenes?.[0]
        if (!firstBlock?.audio_url || !firstScene) return
        audio.src = firstBlock.audio_url
        activeTrackTitle.value = firstBlock.track_title || firstBlock.block_title || ''
        activeSceneKey.value = String(firstScene.scene_no)
        seekWhenReady(
            audio,
            Math.max(0, Number(firstBlock.start_sec || 0) + Number(firstScene.cue_sec || 0))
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
    background: #111014;
    border: 1px solid rgba(214, 178, 110, 0.24);
    border-radius: 22px;
    box-shadow: 0 18px 40px rgba(8, 7, 10, 0.45);
}

.rehearsal__head {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 18px 16px 12px;
    background: linear-gradient(160deg, #1a1712 0%, #111014 72%);
    border-bottom: 1px solid rgba(214, 178, 110, 0.16);
}

.rehearsal__title-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.rehearsal__title {
    font-size: 13px;
    letter-spacing: 0.16em;
    color: rgba(214, 178, 110, 0.86);
    text-transform: uppercase;
}

.rehearsal__badge {
    padding: 2px 10px;
    font-size: 11px;
    color: #d6b26e;
    background: rgba(214, 178, 110, 0.12);
    border: 1px solid rgba(214, 178, 110, 0.36);
    border-radius: 999px;

    &.is-confirmed {
        color: #9fd6b0;
        background: rgba(95, 180, 130, 0.12);
        border-color: rgba(95, 180, 130, 0.4);
    }
}

.rehearsal__couple {
    font-family: 'Songti SC', 'STSong', serif;
    font-size: 22px;
    line-height: 1.3;
    letter-spacing: 0.04em;
}

.rehearsal__acts {
    display: flex;
    gap: 8px;
    padding-top: 2px;
    overflow-x: auto;
}

.act-pill {
    flex: none;
    padding: 5px 12px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.72);
    cursor: pointer;
    background: transparent;
    border: 1px solid rgba(214, 178, 110, 0.22);
    border-radius: 999px;
    transition: all 0.16s ease;

    &.is-active {
        color: #111014;
        background: #d6b26e;
        border-color: #d6b26e;
    }
}

.rehearsal__body {
    flex: 1;
    padding: 12px 14px 16px;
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

.rehearsal-act {
    margin-bottom: 18px;
}

.rehearsal-act__head {
    display: flex;
    gap: 8px;
    align-items: baseline;
    margin-bottom: 10px;
    font-size: 12px;
    letter-spacing: 0.2em;
    color: rgba(214, 178, 110, 0.9);
}

.rehearsal-act__title {
    font-size: 11px;
    letter-spacing: 0.06em;
    color: rgba(245, 234, 211, 0.45);
}

.audio-block {
    margin-bottom: 12px;
}

.audio-block__head {
    display: flex;
    gap: 6px;
    align-items: center;
    margin-bottom: 8px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.78);
}

.audio-block__note {
    color: #d6b26e;
}

.audio-block__title {
    flex: 1;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.audio-block__start {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    color: rgba(245, 234, 211, 0.4);
}

.scene {
    position: relative;
    margin-bottom: 10px;
    overflow: hidden;
    background: #18161b;
    border: 1px solid rgba(245, 234, 211, 0.08);
    border-radius: 14px;
    transition: border-color 0.16s ease;

    &.is-active {
        border-color: rgba(214, 178, 110, 0.6);
    }

    &.is-flagged {
        border-color: rgba(214, 178, 110, 0.34);
    }
}

.scene__bg {
    position: absolute;
    inset: 0;
    background-color: #1c1916;
    background-position: center;
    background-size: cover;
    opacity: 0.34;
}

.scene__bg::after {
    position: absolute;
    inset: 0;
    content: '';
    background: linear-gradient(180deg, rgba(17, 16, 20, 0.2) 0%, #111014 88%);
}

.scene__body {
    position: relative;
    padding: 12px 14px 14px;
}

.scene__head {
    display: flex;
    gap: 8px;
    align-items: center;
}

.scene__no {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 20px;
    height: 20px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    color: #111014;
    background: #d6b26e;
    border-radius: 50%;
}

.scene__title {
    font-size: 15px;
    font-weight: 600;
    letter-spacing: 0.02em;
}

.scene__action {
    margin: 8px 0 0;
    font-size: 12px;
    line-height: 1.6;
    color: rgba(245, 234, 211, 0.6);
}

.scene__mc {
    margin: 6px 0 0;
    padding-left: 8px;
    font-family: 'Songti SC', 'STSong', serif;
    font-size: 12px;
    line-height: 1.7;
    color: rgba(245, 234, 211, 0.82);
    border-left: 2px solid rgba(214, 178, 110, 0.4);
}

.scene__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 10px;
}

.cue-chip {
    display: inline-flex;
    gap: 6px;
    align-items: center;
    padding: 4px 10px;
    font-size: 11px;
    color: #d6b26e;
    cursor: pointer;
    background: rgba(214, 178, 110, 0.1);
    border: 1px solid rgba(214, 178, 110, 0.34);
    border-radius: 999px;

    &:disabled {
        color: rgba(245, 234, 211, 0.3);
        cursor: not-allowed;
        border-color: rgba(245, 234, 211, 0.12);
    }
}

.cue-chip__time {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.scene__comment {
    margin-top: 8px;
    padding: 6px 10px;
    font-size: 11px;
    line-height: 1.6;
    color: #f0d9a8;
    background: rgba(214, 178, 110, 0.1);
    border-radius: 8px;
}

.rehearsal-empty {
    padding: 14px;
    font-size: 12px;
    color: rgba(245, 234, 211, 0.32);
    text-align: center;
    border: 1px dashed rgba(245, 234, 211, 0.12);
    border-radius: 12px;
}

.rehearsal-empty--page {
    margin-top: 40px;
}

.mini-player {
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 12px 14px;
    background: #0c0b0e;
    border-top: 1px solid rgba(214, 178, 110, 0.18);
}

.mini-player__toggle {
    display: inline-flex;
    flex: none;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    font-size: 12px;
    color: #111014;
    cursor: pointer;
    background: #d6b26e;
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
    font-size: 12px;
    color: rgba(245, 234, 211, 0.8);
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
    background: #d6b26e;
    border-radius: 3px;
    transition: width 0.2s linear;
}

.mini-player__time {
    flex: none;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    color: rgba(245, 234, 211, 0.4);
}
</style>
