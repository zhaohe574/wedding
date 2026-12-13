<template>
    <div>
        <div
            class="file-item relative"
            :style="{ height: height || fileSize, width: width || fileSize }"
        >
            <el-image class="image" v-if="type == 'image'" fit="contain" :src="uri"></el-image>
            <video class="video" v-else-if="type == 'video'" :src="uri"></video>
            <div
                v-else-if="type == 'audio'"
                class="audio-card"
                :class="{ 'is-fallback': waveformStatus === 'fallback' }"
            >
                <div class="audio-wave">
                    <span
                        v-for="(bar, index) in audioBars"
                        :key="index"
                        class="audio-bar"
                        :style="{ height: bar + '%' }"
                    ></span>
                </div>
                <div class="audio-meta">
                    <span class="audio-play">
                        <icon name="el-icon-CaretRight" :size="10" color="#fff" />
                    </span>
                    <span v-if="durationSec > 0" class="audio-duration">
                        {{ formatAudioDuration(durationSec) }}
                    </span>
                </div>
            </div>
            <el-image
                class="image"
                v-else
                src="https://img95.699pic.com/element/40103/3946.png_860.png"
            ></el-image>
            <div
                v-if="type == 'video'"
                class="absolute left-1/2 top-1/2 translate-x-[-50%] translate-y-[-50%] rounded-full w-5 h-5 flex justify-center items-center bg-[rgba(0,0,0,0.3)]"
            >
                <icon name="el-icon-CaretRight" :size="18" color="#fff" />
            </div>
            <slot></slot>
        </div>
    </div>
</template>

<script lang="ts">
import type { PropType } from 'vue'
import { defineComponent } from 'vue'

import { formatAudioDuration } from '@/utils/audio-waveform'

const STATIC_BARS = [26, 44, 62, 38, 72, 52, 84, 46, 66, 34, 58, 78, 42, 64, 36, 54, 70, 46]

const clampBar = (value: unknown) => {
    const num = Number(value)
    if (!Number.isFinite(num)) return 14
    return Math.max(14, Math.min(100, Math.round(num)))
}

export default defineComponent({
    props: {
        // 图片地址
        uri: {
            type: String
        },
        // 图片尺寸
        fileSize: {
            type: String,
            default: '100px'
        },
        // 选择器尺寸-宽度（不传则是使用size
        width: {
            type: String,
            default: ''
        },
        // 选择器尺寸-高度（不传则是使用size
        height: {
            type: String,
            default: ''
        },
        // 文件类型
        type: {
            type: String,
            default: 'image'
        },
        // 音频时长（秒）
        durationSec: {
            type: Number,
            default: 0
        },
        // 音频波形峰值（0~100）
        waveformPeaks: {
            type: Array as PropType<number[]>,
            default: () => []
        },
        // 波形状态：ready / fallback / ''
        waveformStatus: {
            type: String,
            default: ''
        }
    },
    emits: ['close'],
    setup(props) {
        const audioBars = computed(() => {
            const count = 18
            const peaks = Array.isArray(props.waveformPeaks) ? props.waveformPeaks : []
            if (!peaks.length) {
                return STATIC_BARS
            }
            if (peaks.length <= count) {
                return peaks.map((item) => clampBar(item))
            }
            const step = peaks.length / count
            return Array.from({ length: count }, (_, index) =>
                clampBar(peaks[Math.floor(index * step)])
            )
        })
        return {
            audioBars,
            formatAudioDuration
        }
    }
})
</script>

<style scoped lang="scss">
.file-item {
    box-sizing: border-box;
    position: relative;
    border-radius: 4px;
    overflow: hidden;
    @apply bg-br-extra-light border border-br-extra-light;
    .image,
    .video {
        display: block;
        box-sizing: border-box;
        width: 100%;
        height: 100%;
    }
    .audio-card {
        position: absolute;
        inset: 0;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        padding: 10px 10px 8px;
        box-sizing: border-box;
        background: linear-gradient(135deg, #332b24 0%, #5a4b3e 100%);
        .audio-wave {
            display: flex;
            align-items: center;
            gap: 2px;
            height: calc(100% - 22px);
            opacity: 0.92;
        }
        .audio-bar {
            flex: 1;
            min-height: 6px;
            border-radius: 999px;
            background: rgba(255, 213, 166, 0.85);
        }
        .audio-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            height: 16px;
        }
        .audio-play {
            width: 16px;
            height: 16px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.18);
        }
        .audio-duration {
            color: rgba(255, 255, 255, 0.85);
            font-size: 10px;
            letter-spacing: 0.5px;
            font-variant-numeric: tabular-nums;
        }
        &.is-fallback .audio-bar {
            background: rgba(255, 213, 166, 0.55);
        }
    }
}
</style>
