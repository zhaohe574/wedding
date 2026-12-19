<template>
    <view class="schedule-canvas-wrap" aria-hidden="true">
        <canvas
            id="scheduleListCanvas"
            canvas-id="scheduleListCanvas"
            type="2d"
            class="poster-canvas"
        />
    </view>
</template>

<script setup lang="ts">
/**
 * 服务人员档期分享图离屏 Canvas 2D 导出组件。
 *
 * 支持对外查档版 / 内部明细版双模式：先以 1x 测算动态总高度，
 * 再按高度自适应 DPR 渲染导出 PNG；低内存设备导出异常时自动回落 1x 重试。
 */
import { getCurrentInstance } from 'vue'
import { useBrand } from '@/composables/useBrand'
import {
    POSTER_W,
    drawSchedulePoster,
    measureSchedulePosterHeight,
    resolveAdaptiveDpr,
    type DrawSchedulePosterOptions
} from './painter'

type ExportScheduleOptions = Omit<DrawSchedulePosterOptions, 'brandName' | 'images'> & {
    qrcodeUrl?: string
}

const instance = getCurrentInstance()
const { brand } = useBrand()

function resolveLocalImagePath(src: string): Promise<string> {
    return new Promise((resolve) => {
        const clean = String(src || '').trim()
        if (!clean) {
            resolve('')
            return
        }
        uni.getImageInfo({
            src: clean,
            success: (res) => resolve(res.path || ''),
            fail: () => resolve('')
        })
    })
}

async function loadCanvasImage(node: any, src: string): Promise<any | null> {
    const clean = String(src || '').trim()
    if (!clean) return null
    const localPath = await resolveLocalImagePath(clean)
    if (!localPath || typeof node?.createImage !== 'function') return null

    return new Promise((resolve) => {
        const timer = setTimeout(() => resolve(null), 5000)
        const img = node.createImage()
        img.onload = () => {
            clearTimeout(timer)
            resolve(img)
        }
        img.onerror = () => {
            clearTimeout(timer)
            resolve(null)
        }
        img.src = localPath
    })
}

function queryCanvasNode(): Promise<any | null> {
    return new Promise((resolve) => {
        const proxy = instance?.proxy
        if (!proxy) {
            resolve(null)
            return
        }
        uni.createSelectorQuery()
            .in(proxy)
            .select('#scheduleListCanvas')
            .fields({ node: true, size: true } as any, (res: any) => {
                resolve(res?.node || null)
            })
            .exec()
    })
}

function exportTempFile(node: any, pixelW: number, pixelH: number): Promise<string> {
    return new Promise((resolve, reject) => {
        uni.canvasToTempFilePath(
            {
                canvasId: 'scheduleListCanvas',
                canvas: node,
                x: 0,
                y: 0,
                width: pixelW,
                height: pixelH,
                destWidth: pixelW,
                destHeight: pixelH,
                fileType: 'png',
                quality: 1,
                success: (res: any) => resolve(res.tempFilePath),
                fail: (err: any) => reject(new Error(err?.errMsg || '生成档期图失败'))
            } as any,
            instance?.proxy as any
        )
    })
}

async function renderAtScale(
    node: any,
    options: DrawSchedulePosterOptions,
    dpr: number
): Promise<string> {
    // 1x 先测高
    node.width = POSTER_W
    node.height = 1200
    const measureCtx = node.getContext('2d')
    if (!measureCtx) {
        throw new Error('画布初始化失败，请稍后重试')
    }
    const totalHeight = measureSchedulePosterHeight(measureCtx, options)

    const pixelW = Math.round(POSTER_W * dpr)
    const pixelH = Math.round(totalHeight * dpr)
    node.width = pixelW
    node.height = pixelH

    const ctx = node.getContext('2d')
    if (!ctx) {
        throw new Error('画布初始化失败，请稍后重试')
    }
    ctx.scale(dpr, dpr)
    drawSchedulePoster(ctx, options)

    return await exportTempFile(node, pixelW, pixelH)
}

async function exportImage(options: ExportScheduleOptions): Promise<string> {
    if (!options?.staff) {
        throw new Error('档期信息尚未加载完成')
    }

    const node = await queryCanvasNode()
    if (!node || typeof node.getContext !== 'function') {
        throw new Error('当前运行环境暂不支持离线生成档期图，请在微信小程序中使用')
    }

    const isExternal = options.mode === 'external'
    const avatarUrl = String(options.staff.avatar || '').trim()
    const qrUrl = isExternal ? String(options.qrcodeUrl || '').trim() : ''

    const [avatarImg, qrImg] = await Promise.all([
        loadCanvasImage(node, avatarUrl),
        qrUrl ? loadCanvasImage(node, qrUrl) : Promise.resolve(null)
    ])

    const drawOptions: DrawSchedulePosterOptions = {
        ...options,
        brandName: String(brand.value?.name || '婚礼服务工作台').trim(),
        images: {
            avatar: avatarImg,
            qr: isExternal ? qrImg : null
        }
    }

    // 1x 测高后决定自适应 DPR
    node.width = POSTER_W
    node.height = 1200
    const measureCtx = node.getContext('2d')
    if (!measureCtx) {
        throw new Error('画布初始化失败，请稍后重试')
    }
    const totalHeight = measureSchedulePosterHeight(measureCtx, drawOptions)
    const dpr = resolveAdaptiveDpr(totalHeight)

    try {
        return await renderAtScale(node, drawOptions, dpr)
    } catch (err) {
        if (dpr <= 1) throw err
        // 低内存设备自动回落 1x 重试一次
        return await renderAtScale(node, drawOptions, 1)
    }
}

defineExpose({ exportImage })
</script>

<style lang="scss" scoped>
.schedule-canvas-wrap {
    position: fixed;
    left: -9999px;
    top: 0;
    width: 750px;
    height: 1400px;
    overflow: hidden;
    pointer-events: none;
    opacity: 0;
    background: var(--c-dark-1);
    border-radius: var(--r-lg);
}

.poster-canvas {
    width: 750px;
    height: 1400px;
    display: block;
    box-sizing: border-box;
}
</style>
