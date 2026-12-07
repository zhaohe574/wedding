<template>
    <div class="crop-stage">
        <div
            ref="frameRef"
            class="crop-stage__frame"
            :class="{ 'is-dragging': dragging }"
            :style="frameStyle"
            tabindex="0"
            @pointerdown="handlePointerDown"
            @pointermove="handlePointerMove"
            @pointerup="handlePointerEnd"
            @pointercancel="handlePointerEnd"
            @lostpointercapture="handlePointerEnd"
            @pointerenter="hovering = true"
            @pointerleave="hovering = false"
            @wheel.prevent="handleWheel"
            @keydown="handleKeydown"
        >
            <img
                v-if="imageUrl"
                :src="imageUrl"
                class="crop-stage__image"
                :style="imageStyle"
                draggable="false"
                @load="handleImageLoad"
            />
            <div v-else class="crop-stage__empty">选择素材后拖拽调整</div>

            <div v-show="showGuides" class="crop-stage__guides">
                <span class="crop-stage__line crop-stage__line--v1" />
                <span class="crop-stage__line crop-stage__line--v2" />
                <span class="crop-stage__line crop-stage__line--h1" />
                <span class="crop-stage__line crop-stage__line--h2" />
                <span class="crop-stage__cross" />
            </div>
        </div>

        <div class="crop-stage__controls">
            <div class="crop-stage__row">
                <el-button-group size="small">
                    <el-button @click="handleFill">铺满居中</el-button>
                    <el-button :disabled="!loaded" @click="handleContain">完整居中</el-button>
                    <el-button @click="handleCenter">居中</el-button>
                </el-button-group>
            </div>

            <div class="crop-stage__row">
                <span class="crop-stage__label">缩放</span>
                <el-slider
                    class="crop-stage__slider"
                    :model-value="scale"
                    :min="0.5"
                    :max="3"
                    :step="0.01"
                    :show-tooltip="false"
                    @update:model-value="handleScaleInput"
                />
                <span class="crop-stage__value">{{ percent }}%</span>
            </div>

            <div class="crop-stage__row">
                <span class="crop-stage__label">水平 X</span>
                <el-input-number
                    class="crop-stage__number"
                    :model-value="offsetX"
                    :min="-100"
                    :max="100"
                    :step="1"
                    :precision="1"
                    size="small"
                    controls-position="right"
                    @update:model-value="(value) => emitOffset('x', value)"
                />
                <span class="crop-stage__label">垂直 Y</span>
                <el-input-number
                    class="crop-stage__number"
                    :model-value="offsetY"
                    :min="-100"
                    :max="100"
                    :step="1"
                    :precision="1"
                    size="small"
                    controls-position="right"
                    @update:model-value="(value) => emitOffset('y', value)"
                />
            </div>

            <div class="crop-stage__row">
                <span class="crop-stage__label">留白底色</span>
                <button
                    v-for="preset in BG_PRESETS"
                    :key="preset"
                    type="button"
                    class="crop-stage__swatch"
                    :class="{ 'is-active': bgColor.toUpperCase() === preset }"
                    :style="{ backgroundColor: preset }"
                    @click="emit('update:bgColor', preset)"
                />
                <el-color-picker
                    :model-value="bgColor"
                    size="small"
                    @update:model-value="handleColorPick"
                />
            </div>
        </div>
    </div>
</template>

<script lang="ts" setup name="shareImageCropStage">
import type { CSSProperties } from 'vue'

/**
 * 分享图交互调图区：拖拽定位 + 滚轮缩放 + 方向键微调 + 留白底色。
 *
 * 画框尺寸，归一化公式与服务端 MiniappShareConfigService::computeDrawGeometry 完全一致：
 *   baseScale = max(stageW / imgW, stageH / imgH)
 *   drawW/H   = imgW/H * baseScale * scale
 *   left/top  = 居中 + offset 百分比 * 画框尺寸
 * 服务端按 750×600（5:4）/ 480×480（1:1）出图，这里等比反映到画框里。
 */
const props = withDefaults(
    defineProps<{
        imageUrl: string
        ratio?: '5:4' | '1:1'
        scale: number
        offsetX: number
        offsetY: number
        bgColor?: string
    }>(),
    {
        ratio: '5:4',
        bgColor: '#FFFFFF'
    }
)

const emit = defineEmits<{
    (e: 'update:scale', value: number): void
    (e: 'update:offsetX', value: number): void
    (e: 'update:offsetY', value: number): void
    (e: 'update:bgColor', value: string): void
}>()

const BG_PRESETS = ['#FFFFFF', '#FAF6EE', '#14110F']

const frameRef = ref<HTMLElement | null>(null)
const dragging = ref(false)
const hovering = ref(false)

const defaultStageWidth = computed(() => (props.ratio === '1:1' ? 280 : 350))
const defaultStageHeight = 280
const stageW = ref(defaultStageWidth.value)
const stageH = ref(defaultStageHeight)

const imgW = ref(0)
const imgH = ref(0)
const loaded = computed(() => imgW.value > 0 && imgH.value > 0)
const percent = computed(() => Math.round(props.scale * 100))

const baseScale = computed(() => {
    if (!loaded.value) return 1
    return Math.max(stageW.value / imgW.value, stageH.value / imgH.value)
})

const geometry = computed(() => {
    if (!loaded.value) return null
    const drawW = imgW.value * baseScale.value * props.scale
    const drawH = imgH.value * baseScale.value * props.scale
    const left = (stageW.value - drawW) / 2 + (props.offsetX / 100) * stageW.value
    const top = (stageH.value - drawH) / 2 + (props.offsetY / 100) * stageH.value
    return { drawW, drawH, left, top }
})

const frameStyle = computed(() => ({
    backgroundColor: props.bgColor,
    maxWidth: props.ratio === '1:1' ? '280px' : '350px',
    aspectRatio: props.ratio === '1:1' ? '1 / 1' : '5 / 4'
}))

const imageStyle = computed<CSSProperties>(() => {
    // 图片加载前不渲染，避免用默认尺寸画出错误位置
    if (!geometry.value) return { display: 'none' }
    return {
        position: 'absolute',
        maxWidth: 'none',
        maxHeight: 'none',
        left: `${geometry.value.left}px`,
        top: `${geometry.value.top}px`,
        width: `${geometry.value.drawW}px`,
        height: `${geometry.value.drawH}px`,
        pointerEvents: 'none'
    }
})

const showGuides = computed(() => loaded.value && (dragging.value || hovering.value))

let dragPointerId: number | null = null
let dragStartX = 0
let dragStartY = 0
let dragStartOffsetX = 0
let dragStartOffsetY = 0

function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value))
}

function round1(value: number): number {
    return Math.round(value * 10) / 10
}

function round2(value: number): number {
    return Math.round(value * 100) / 100
}

function handleImageLoad(event: Event): void {
    const img = event.target as HTMLImageElement
    imgW.value = img.naturalWidth || 0
    imgH.value = img.naturalHeight || 0
}

function handlePointerDown(event: PointerEvent): void {
    if (event.button !== 0 || !loaded.value) return
    dragging.value = true
    dragPointerId = event.pointerId
    dragStartX = event.clientX
    dragStartY = event.clientY
    dragStartOffsetX = props.offsetX
    dragStartOffsetY = props.offsetY
    const target = event.currentTarget as HTMLElement
    target.setPointerCapture(event.pointerId)
    target.focus()
}

function handlePointerMove(event: PointerEvent): void {
    if (!dragging.value || event.pointerId !== dragPointerId) return
    const target = event.currentTarget as HTMLElement
    if (!target.hasPointerCapture(event.pointerId)) return
    const deltaX = event.clientX - dragStartX
    const deltaY = event.clientY - dragStartY
    emit(
        'update:offsetX',
        round1(clamp(dragStartOffsetX + (deltaX / stageW.value) * 100, -100, 100))
    )
    emit(
        'update:offsetY',
        round1(clamp(dragStartOffsetY + (deltaY / stageH.value) * 100, -100, 100))
    )
}

function handlePointerEnd(event: PointerEvent): void {
    if (event.pointerId !== dragPointerId) return
    dragging.value = false
    dragPointerId = null
    const target = event.currentTarget as HTMLElement
    if (target.hasPointerCapture(event.pointerId)) {
        target.releasePointerCapture(event.pointerId)
    }
}

function handleWheel(event: WheelEvent): void {
    const step = event.deltaY < 0 ? 0.05 : -0.05
    emit('update:scale', round2(clamp(props.scale + step, 0.5, 3)))
}

function handleKeydown(event: KeyboardEvent): void {
    const step = event.shiftKey ? 5 : 1
    switch (event.key) {
        case 'ArrowUp':
            emitOffset('y', props.offsetY - step)
            break
        case 'ArrowDown':
            emitOffset('y', props.offsetY + step)
            break
        case 'ArrowLeft':
            emitOffset('x', props.offsetX - step)
            break
        case 'ArrowRight':
            emitOffset('x', props.offsetX + step)
            break
        default:
            return
    }
    event.preventDefault()
}

function emitOffset(axis: 'x' | 'y', value: number | undefined | null): void {
    const next = round1(clamp(Number(value) || 0, -100, 100))
    if (axis === 'x') {
        emit('update:offsetX', next)
        return
    }
    emit('update:offsetY', next)
}

function handleScaleInput(value: number | number[] | undefined): void {
    const next = Array.isArray(value) ? value[0] : value
    emit('update:scale', round2(clamp(Number(next) || 0.5, 0.5, 3)))
}

function handleFill(): void {
    emit('update:scale', 1)
    emit('update:offsetX', 0)
    emit('update:offsetY', 0)
}

function handleContain(): void {
    if (!loaded.value) return
    const containScale = Math.min(stageW.value / imgW.value, stageH.value / imgH.value)
    emit('update:scale', round2(clamp(containScale / baseScale.value, 0.5, 3)))
    emit('update:offsetX', 0)
    emit('update:offsetY', 0)
}

function handleCenter(): void {
    emit('update:offsetX', 0)
    emit('update:offsetY', 0)
}

function handleColorPick(value: string | null): void {
    if (!value) return
    const match = /^#([0-9a-f]{6})$/i.exec(value)
    if (!match) return
    emit('update:bgColor', `#${match[1].toUpperCase()}`)
}

watch(
    () => props.imageUrl,
    () => {
        imgW.value = 0
        imgH.value = 0
    }
)

watch(
    () => props.ratio,
    () => {
        stageW.value = defaultStageWidth.value
        stageH.value = defaultStageHeight
    }
)

let resizeObserver: ResizeObserver | null = null

onMounted(() => {
    if (typeof ResizeObserver === 'undefined' || !frameRef.value) return
    resizeObserver = new ResizeObserver((entries) => {
        const rect = entries[0]?.contentRect
        if (!rect || rect.width <= 0 || rect.height <= 0) return
        stageW.value = rect.width
        stageH.value = rect.height
    })
    resizeObserver.observe(frameRef.value)
})

onBeforeUnmount(() => {
    resizeObserver?.disconnect()
    resizeObserver = null
})
</script>

<style lang="scss" scoped>
.crop-stage {
    display: flex;
    flex-direction: column;
    gap: 12px;

    &__frame {
        position: relative;
        width: 100%;
        overflow: hidden;
        border: 1px solid var(--el-border-color-light);
        border-radius: 8px;
        cursor: grab;
        outline: none;
        touch-action: none;
        user-select: none;
        -webkit-user-select: none;

        &.is-dragging {
            cursor: grabbing;
        }

        &:focus-visible {
            box-shadow: 0 0 0 2px var(--el-color-primary-light-5);
        }
    }

    &__image {
        display: block;
    }

    &__empty {
        position: absolute;
        inset: 0;
        display: grid;
        place-items: center;
        font-size: 12px;
        color: var(--el-text-color-placeholder);
    }

    &__guides {
        position: absolute;
        inset: 0;
        pointer-events: none;
    }

    &__line {
        position: absolute;
        background: rgba(255, 255, 255, 0.45);

        &--v1,
        &--v2 {
            top: 0;
            bottom: 0;
            width: 1px;
        }

        &--v1 {
            left: 33.333%;
        }

        &--v2 {
            left: 66.666%;
        }

        &--h1,
        &--h2 {
            left: 0;
            right: 0;
            height: 1px;
        }

        &--h1 {
            top: 33.333%;
        }

        &--h2 {
            top: 66.666%;
        }
    }

    &__cross {
        position: absolute;
        left: 50%;
        top: 0;
        bottom: 0;
        width: 1px;
        background: rgba(255, 255, 255, 0.75);
        box-shadow: 0 0 2px rgba(0, 0, 0, 0.35);

        &::after {
            content: '';
            position: absolute;
            top: 50%;
            left: -50vw;
            width: 100vw;
            height: 1px;
            background: rgba(255, 255, 255, 0.75);
            box-shadow: 0 0 2px rgba(0, 0, 0, 0.35);
        }
    }

    &__controls {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    &__row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    &__label {
        font-size: 12px;
        color: var(--el-text-color-secondary);
        white-space: nowrap;
    }

    &__slider {
        flex: 1;
        min-width: 120px;
        margin: 0 4px;
    }

    &__value {
        min-width: 40px;
        font-size: 12px;
        color: var(--el-text-color-regular);
        text-align: right;
        font-variant-numeric: tabular-nums;
    }

    &__number {
        width: 96px;
    }

    &__swatch {
        width: 22px;
        height: 22px;
        padding: 0;
        border: 1px solid var(--el-border-color);
        border-radius: 4px;
        cursor: pointer;
        transition: box-shadow 0.15s;

        &.is-active {
            box-shadow: 0 0 0 2px var(--el-color-primary);
        }
    }
}
</style>
