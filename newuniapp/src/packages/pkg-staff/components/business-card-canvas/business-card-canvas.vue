<template>
    <view class="card-canvas-wrap" aria-hidden="true">
        <canvas
            id="staffCardCanvas"
            canvas-id="staffCardCanvas"
            type="2d"
            class="card-canvas"
        />
    </view>
</template>

<script setup lang="ts">
/**
 * 服务人员电子名片离屏 Canvas 2D 导出组件。
 *
 * 采用「高定黑金礼帖」版式，按内容动态计算高度并以 2x 超清分辨率导出 PNG；
 * 低内存设备导出异常时自动回退 1x 分辨率，保障保存成功率。
 */
import { getCurrentInstance } from 'vue'
import type { StaffBusinessCard } from '@/api/staff'
import { useBrand } from '@/composables/useBrand'
import {
    CARD_DPR,
    CARD_W,
    drawBusinessCard,
    measureBusinessCardHeight,
    type DrawBusinessCardOptions
} from './painter'

const props = defineProps<{
    card: StaffBusinessCard | null
}>()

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
    const localPath = await resolveLocalImagePath(src)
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
            .select('#staffCardCanvas')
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
                canvasId: 'staffCardCanvas',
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
                fail: (err: any) => reject(new Error(err?.errMsg || '生成名片图片失败'))
            } as any,
            instance?.proxy as any
        )
    })
}

/** 从名片数据中挑选头图与作品缩略图（避免封面与头像或画廊重复） */
function pickVisualAssetUrls(data: StaffBusinessCard): {
    avatarUrl: string
    heroUrl: string
    galleryUrls: string[]
} {
    const avatarUrl = String(data.staff.avatar || '').trim()
    const coverUrl = String(data.staff.cover || '').trim()
    const workCovers = (Array.isArray(data.works) ? data.works : [])
        .map((w) => String(w?.cover || '').trim())
        .filter(Boolean)

    // 优先使用独立封面图；若封面为空或与头像相同，仅在作品有图且与头像不同时取首张作大片头图
    let heroUrl = ''
    if (coverUrl && coverUrl !== avatarUrl) {
        heroUrl = coverUrl
    } else if (workCovers.length >= 3 && workCovers[0] !== avatarUrl) {
        heroUrl = workCovers[0]
    }

    // 画廊缩略图剔除已用作头图的那一张，至少保留 2 张才展示
    const restWorks = workCovers.filter((u) => u !== heroUrl)
    const galleryUrls = restWorks.length >= 2 ? restWorks.slice(0, 3) : []

    return { avatarUrl, heroUrl, galleryUrls }
}

async function renderAtScale(
    node: any,
    options: DrawBusinessCardOptions,
    dpr: number
): Promise<string> {
    // 先用 1x 临时尺寸测量动态总高度
    node.width = CARD_W
    node.height = 1200
    const measureCtx = node.getContext('2d')
    if (!measureCtx) {
        throw new Error('画布初始化失败，请稍后重试')
    }
    const { totalHeight } = measureBusinessCardHeight(measureCtx, options)

    const pixelW = Math.round(CARD_W * dpr)
    const pixelH = Math.round(totalHeight * dpr)
    node.width = pixelW
    node.height = pixelH
    const ctx = node.getContext('2d')
    if (!ctx) {
        throw new Error('画布初始化失败，请稍后重试')
    }
    ctx.scale(dpr, dpr)
    drawBusinessCard(ctx, options)

    return await exportTempFile(node, pixelW, pixelH)
}

async function exportImage(): Promise<string> {
    const data = props.card
    if (!data?.staff) {
        throw new Error('名片信息尚未加载完成')
    }

    const node = await queryCanvasNode()
    if (!node || typeof node.getContext !== 'function') {
        throw new Error('当前运行环境暂不支持离线生成名片海报，请在微信小程序中使用')
    }

    const qrUrl = String(data.qrcode_image_url || '').trim()
    const { avatarUrl, heroUrl, galleryUrls } = pickVisualAssetUrls(data)

    const [avatarImg, heroImg, qrImg, ...galleryImgs] = await Promise.all([
        loadCanvasImage(node, avatarUrl),
        heroUrl ? loadCanvasImage(node, heroUrl) : Promise.resolve(null),
        loadCanvasImage(node, qrUrl),
        ...galleryUrls.map((url) => loadCanvasImage(node, url))
    ])

    // 小程序码是名片唯一的转化入口：缺失 / 加载失败直接阻断，绝不保存无码废图
    if (!qrUrl || !qrImg) {
        throw new Error('小程序码加载失败，请稍后重试')
    }

    const drawOptions: DrawBusinessCardOptions = {
        card: data,
        brandName: String(brand.value?.name || '婚礼服务工作台').trim(),
        images: {
            avatar: avatarImg,
            hero: heroImg,
            qr: qrImg,
            works: galleryImgs.filter(Boolean)
        }
    }

    try {
        return await renderAtScale(node, drawOptions, CARD_DPR)
    } catch {
        // 极端低内存机型自动回退 1x 导出
        return await renderAtScale(node, drawOptions, 1)
    }
}

defineExpose({ exportImage })
</script>

<style lang="scss" scoped>
.card-canvas-wrap {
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

.card-canvas {
    width: 750px;
    height: 1400px;
    display: block;
    box-sizing: border-box;
}
</style>
