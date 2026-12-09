<template>
    <div class="cue-editor">
        <div class="cue-editor__source">
            <upload
                type="file"
                :limit="1"
                :data="{ scope: uploadScope || 'mine' }"
                @success="handleUploadSuccess"
            >
                <el-button>上传音频</el-button>
            </upload>
            <el-input
                :model-value="audioUrl"
                clearable
                placeholder="音频 URL"
                @update:model-value="handleUrlInput"
            />
        </div>

        <audio
            ref="audioRef"
            controls
            preload="metadata"
            :src="audioUrl"
            @loadedmetadata="handleLoadedMetadata"
            @timeupdate="handleTimeUpdate"
        />

        <div class="cue-editor__toolbar">
            <span class="cue-editor__duration">{{ formatSec(durationSec) }}</span>
            <el-button type="primary" plain :disabled="!audioUrl" @click="addCueAtCurrent">
                在当前播放秒打 Cue 点
            </el-button>
            <el-button plain @click="addManualCue">手动添加 Cue</el-button>
        </div>

        <div v-if="cues.length" class="cue-editor__chips">
            <button
                v-for="(cue, index) in cues"
                :key="`${cue.sec}-${index}`"
                type="button"
                class="cue-chip"
                @click="seekTo(cue)"
            >
                <span class="cue-chip__sec">{{ formatSec(cue.sec) }}</span>
                <span class="cue-chip__label">{{ cue.label || '未命名' }}</span>
            </button>
        </div>

        <div v-if="cues.length" class="cue-editor__rows">
            <div v-for="(cue, index) in cues" :key="`row-${index}`" class="cue-row">
                <el-input-number
                    :model-value="cue.sec"
                    :min="0"
                    :step="1"
                    controls-position="right"
                    class="cue-row__sec"
                    @update:model-value="updateCue(index, 'sec', Number($event) || 0)"
                />
                <el-input
                    :model-value="cue.label"
                    placeholder="Cue 名称"
                    @update:model-value="updateCue(index, 'label', String($event))"
                />
                <el-input
                    :model-value="cue.action_tip"
                    placeholder="动作提示"
                    @update:model-value="updateCue(index, 'action_tip', String($event))"
                />
                <el-button link type="danger" @click="removeCue(index)">删除</el-button>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type { WeddingMusicCue } from '@shared/contracts'
import { ref } from 'vue'

const props = withDefaults(
    defineProps<{
        audioUrl: string
        durationSec: number
        cues: WeddingMusicCue[]
        uploadScope?: 'mine' | 'public'
    }>(),
    {
        uploadScope: 'mine'
    }
)

const emit = defineEmits<{
    (event: 'update:audioUrl', value: string): void
    (event: 'update:durationSec', value: number): void
    (event: 'update:cues', value: WeddingMusicCue[]): void
}>()

const audioRef = ref<HTMLAudioElement | null>(null)

const formatSec = (sec: number) => {
    const safe = Math.max(0, Math.floor(Number(sec) || 0))
    const minute = Math.floor(safe / 60)
    const second = safe % 60
    return `${String(minute).padStart(2, '0')}:${String(second).padStart(2, '0')}`
}

const handleUrlInput = (value: string) => {
    emit('update:audioUrl', String(value || ''))
    emit('update:durationSec', 0)
}

const handleUploadSuccess = (response: any) => {
    const data = response?.data || {}
    const url = String(data.uri || data.url || '')
    if (!url) return
    emit('update:audioUrl', url)
    emit('update:durationSec', 0)
}

const handleLoadedMetadata = () => {
    const audio = audioRef.value
    if (!audio || !Number.isFinite(audio.duration)) return
    emit('update:durationSec', Math.round(audio.duration))
}

const handleTimeUpdate = () => {
    const audio = audioRef.value
    if (!audio || !Number.isFinite(audio.duration) || props.durationSec > 0) return
    emit('update:durationSec', Math.round(audio.duration))
}

const sortCues = (list: WeddingMusicCue[]) =>
    [...list].sort((a, b) => Number(a.sec) - Number(b.sec))

const addCueAtCurrent = () => {
    const sec = Math.max(0, Math.floor(audioRef.value?.currentTime || 0))
    const next = sortCues([...props.cues, { sec, label: '', action_tip: '' }])
    emit('update:cues', next)
}

const addManualCue = () => {
    const lastSec = props.cues.length
        ? Math.max(...props.cues.map((cue) => Number(cue.sec) || 0))
        : 0
    emit(
        'update:cues',
        sortCues([...props.cues, { sec: lastSec + 1, label: '', action_tip: '' }])
    )
}

const updateCue = (index: number, key: keyof WeddingMusicCue, value: string | number) => {
    const next = props.cues.map((cue, cueIndex) =>
        cueIndex === index ? { ...cue, [key]: value } : { ...cue }
    )
    emit('update:cues', key === 'sec' ? sortCues(next) : next)
}

const removeCue = (index: number) => {
    emit(
        'update:cues',
        props.cues.filter((_, cueIndex) => cueIndex !== index)
    )
}

const seekTo = (cue: WeddingMusicCue) => {
    const audio = audioRef.value
    if (!audio) return
    audio.currentTime = Math.max(0, Number(cue.sec) || 0)
    void audio.play().catch(() => undefined)
}
</script>

<style scoped lang="scss">
.cue-editor {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.cue-editor__source {
    display: flex;
    gap: 10px;
    align-items: center;

    .el-input {
        flex: 1;
    }
}

.cue-editor audio {
    width: 100%;
    height: 40px;
}

.cue-editor__toolbar {
    display: flex;
    gap: 10px;
    align-items: center;
}

.cue-editor__duration {
    margin-right: auto;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    color: var(--el-text-color-secondary);
}

.cue-editor__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.cue-chip {
    display: inline-flex;
    gap: 6px;
    align-items: center;
    padding: 4px 10px;
    font-size: 12px;
    color: var(--el-color-primary);
    cursor: pointer;
    background: var(--el-color-primary-light-9);
    border: 1px solid var(--el-color-primary-light-7);
    border-radius: 999px;
}

.cue-chip__sec {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.cue-chip__label {
    color: var(--el-text-color-regular);
}

.cue-editor__rows {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.cue-row {
    display: grid;
    grid-template-columns: 120px 1fr 1fr 48px;
    gap: 8px;
    align-items: center;
}
</style>
