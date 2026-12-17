<template>
    <view class="bw-root">
        <!-- 预设婚礼吉祥话一键上墙 -->
        <view class="bw-card">
            <view class="bw-card__head">
                <text class="bw-card__title">一键送祝福</text>
                <text class="bw-card__sub">轻触直接上大屏</text>
            </view>
            <view class="preset-wrap">
                <view
                    v-for="(phrase, idx) in presetList"
                    :key="idx"
                    class="preset-chip press-spring"
                    :class="{ 'is-disabled': sending || cooldownLeft > 0 }"
                    @tap="onQuickPreset(phrase)"
                >
                    <text class="preset-chip__text">{{ phrase }}</text>
                </view>
            </view>
        </view>

        <!-- 自定义祝福 + 样式 + 合影上传 -->
        <view class="bw-card">
            <view class="bw-card__head">
                <text class="bw-card__title">写下专属祝福</text>
                <text class="bw-card__count t-num">{{ content.length }}/100</text>
            </view>

            <textarea
                v-model="content"
                class="bw-textarea"
                :maxlength="100"
                :auto-height="false"
                placeholder="写下对新人的真挚祝福，大屏实时霸屏展示…"
                placeholder-class="bw-textarea__ph"
            />

            <!-- 弹幕样式切换 -->
            <view v-if="!uploadedImage" class="style-row">
                <view
                    class="style-pill press-spring"
                    :class="{ 'is-on': styleType === 'normal' }"
                    @tap="styleType = 'normal'"
                >
                    <text class="style-pill__text">普通弹幕</text>
                </view>
                <view
                    class="style-pill press-spring"
                    :class="{ 'is-on': styleType === 'highlight' }"
                    @tap="styleType = 'highlight'"
                >
                    <text class="style-pill__text">✨ 金光霸屏</text>
                </view>
            </view>

            <!-- 可选合影照片上传 -->
            <view v-if="allowPhoto" class="photo-box">
                <view v-if="uploadedImage" class="photo-preview">
                    <image
                        class="photo-preview__img"
                        :src="uploadedImage.previewUrl"
                        mode="aspectFill"
                    />
                    <view class="photo-preview__info">
                        <text class="photo-preview__title">合影已就绪</text>
                        <text class="photo-preview__hint">照片审核通过后自动上大屏</text>
                    </view>
                    <view class="photo-preview__del press-spring" @tap="removeUploadedImage">
                        <text class="photo-preview__del-t">移除</text>
                    </view>
                </view>
                <view
                    v-else
                    class="photo-pick press-spring"
                    :class="{ 'is-busy': uploadingPhoto }"
                    @tap="onChoosePhoto"
                >
                    <text class="photo-pick__text">{{
                        uploadingPhoto ? '照片上传中…' : '＋ 添加合影'
                    }}</text>
                </view>
                <text v-if="!uploadedImage" class="photo-box__note">
                    温馨提示：合影将经安全审核，审核通过后自动展示在大屏
                </text>
            </view>

            <view
                class="bw-submit press-spring"
                :class="{ 'is-disabled': sending || uploadingPhoto || cooldownLeft > 0 }"
                @tap="onSubmitCustom"
            >
                <text class="bw-submit__text">{{
                    sending
                        ? '发送中…'
                        : cooldownLeft > 0
                          ? `发送冷却中（${cooldownLeft}s）`
                          : uploadedImage
                            ? '提交合影祝福'
                            : '发送祝福上大屏'
                }}</text>
            </view>
        </view>

        <!-- 我的祝福记录 -->
        <view v-if="myBlessings.length" class="bw-card">
            <view class="bw-card__head">
                <text class="bw-card__title">我的祝福记录</text>
                <text class="bw-card__sub t-num">共 {{ myBlessings.length }} 条</text>
            </view>
            <view class="my-list">
                <view v-for="item in myBlessings" :key="item.localKey" class="my-row">
                    <view class="my-row__head">
                        <text class="my-row__status" :class="`is-${item.audit_status}`">{{
                            statusLabel(item.audit_status)
                        }}</text>
                        <text v-if="item.style_type === 'highlight'" class="my-row__style">金光霸屏</text>
                    </view>
                    <text class="my-row__content">{{ item.content }}</text>
                    <image
                        v-if="item.preview_url"
                        class="my-row__img"
                        :src="item.preview_url"
                        mode="aspectFill"
                    />
                    <text v-if="item.audit_status === 'pending'" class="my-row__hint">
                        照片审核中，通过后将自动飞上主大屏
                    </text>
                    <text v-else-if="item.audit_status === 'rejected'" class="my-row__err">
                        未通过内容安全检测，请调整文案后重试
                    </text>
                </view>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import {
    DEFAULT_BLESSING_PRESETS,
    interactGuestGameAction,
    interactGuestUploadBlessingImage
} from '@/api/wedding-interact'
import type { InteractBlessingItemDto } from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'

interface LocalBlessingItem {
    localKey: string
    id: number
    content: string
    style_type: string
    audit_status: string
    preview_url: string
}

const props = withDefaults(
    defineProps<{
        roundId: number
        gameConfig?: Record<string, any> | null
        ticket: string
        latestPublishedBlessing?: InteractBlessingItemDto | null
        latestHiddenBlessingId?: number
    }>(),
    {
        gameConfig: () => ({}),
        latestPublishedBlessing: null,
        latestHiddenBlessingId: 0
    }
)

const emit = defineEmits<{
    (e: 'blessing-sent', item: InteractBlessingItemDto): void
}>()

const allowPhoto = computed(() => Boolean(props.gameConfig?.allow_photo ?? true))
const cooldownSec = computed(() => {
    const n = Number(props.gameConfig?.cooldown_sec || 5)
    return Number.isFinite(n) && n >= 2 ? Math.min(30, Math.floor(n)) : 5
})
const presetList = computed<string[]>(() => {
    const raw = props.gameConfig?.preset_blessings
    if (Array.isArray(raw) && raw.length > 0) {
        return raw.map((s) => String(s || '').trim()).filter(Boolean)
    }
    return [...DEFAULT_BLESSING_PRESETS]
})

const content = ref('')
const styleType = ref<'normal' | 'highlight'>('normal')
const uploadedImage = ref<{ relativePath: string; previewUrl: string } | null>(null)
const uploadingPhoto = ref(false)
const sending = ref(false)
const cooldownLeft = ref(0)
const myBlessings = ref<LocalBlessingItem[]>([])

let cooldownTimer: ReturnType<typeof setInterval> | null = null
let seq = 0

watch(
    () => props.latestPublishedBlessing,
    (bl) => {
        if (!bl || !bl.id) return
        const bid = Number(bl.id)
        myBlessings.value = myBlessings.value.map((row) =>
            row.id === bid ? { ...row, audit_status: 'approved' } : row
        )
    }
)

watch(
    () => props.latestHiddenBlessingId,
    (bid) => {
        if (!bid) return
        myBlessings.value = myBlessings.value.map((row) =>
            row.id === bid ? { ...row, audit_status: 'hidden' } : row
        )
    }
)

watch(
    () => props.roundId,
    () => {
        content.value = ''
        uploadedImage.value = null
        myBlessings.value = []
    }
)

function statusLabel(status: string): string {
    if (status === 'approved') return '已上墙'
    if (status === 'pending') return '照片审核中'
    if (status === 'rejected') return '审核未通过'
    if (status === 'hidden') return '已撤回'
    return '已发送'
}

function startCooldown(sec: number) {
    const s = Math.max(1, Math.ceil(sec))
    cooldownLeft.value = s
    if (cooldownTimer) clearInterval(cooldownTimer)
    cooldownTimer = setInterval(() => {
        if (cooldownLeft.value <= 1) {
            cooldownLeft.value = 0
            if (cooldownTimer) {
                clearInterval(cooldownTimer)
                cooldownTimer = null
            }
        } else {
            cooldownLeft.value -= 1
        }
    }, 1000)
}

function removeUploadedImage() {
    uploadedImage.value = null
}

function onChoosePhoto() {
    if (uploadingPhoto.value || !props.ticket) return
    uni.chooseImage({
        count: 1,
        sizeType: ['compressed'],
        sourceType: ['album', 'camera'],
        success: (res) => {
            const path = Array.isArray(res.tempFilePaths) ? res.tempFilePaths[0] : ''
            if (!path) return
            void uploadPhotoFile(path)
        }
    })
}

async function uploadPhotoFile(filePath: string) {
    uploadingPhoto.value = true
    try {
        const res = await interactGuestUploadBlessingImage(props.ticket, filePath)
        const rel = String(res?.relative_path || res?.url || '').trim()
        if (!rel) {
            toast.error('照片上传失败，请重试')
            return
        }
        uploadedImage.value = {
            relativePath: rel,
            previewUrl: String(res?.url || filePath)
        }
        toast.success('合影已上传，发送后经审核自动上屏')
    } catch (err: any) {
        toast.error(String(err?.message || '合影上传失败'))
    } finally {
        uploadingPhoto.value = false
    }
}

async function sendBlessing(text: string, useHighlight: boolean, image?: { relativePath: string; previewUrl: string } | null) {
    if (sending.value || cooldownLeft.value > 0 || !props.ticket) return
    const trimmed = String(text || '').trim()
    if (!trimmed && !image) {
        toast.info('请输入祝福语或选择预设吉祥话')
        return
    }
    if (trimmed.length > 100) {
        toast.info('祝福语请控制在 100 字以内')
        return
    }
    sending.value = true
    try {
        const res = await interactGuestGameAction(
            props.ticket,
            {
                game_type: 'blessing_wall',
                action: 'blessing_send',
                round_id: props.roundId,
                content: trimmed,
                style_type: image ? 'photo' : useHighlight ? 'highlight' : 'normal',
                ...(image ? { image_url: image.relativePath } : {})
            },
            { timeout: 5000 }
        )
        if (res?.code === 'COOLDOWN') {
            const retrySec = Number(res.retry_after_sec || cooldownSec.value)
            startCooldown(retrySec)
            toast.info(String(res.message || `请 ${retrySec} 秒后再发祝福`))
            return
        }
        if (res?.code === 'TEXT_RISKY' || res?.audit_status === 'rejected') {
            myBlessings.value = [
                {
                    localKey: `rej_${++seq}`,
                    id: Number(res.blessing_id || 0),
                    content: trimmed,
                    style_type: image ? 'photo' : useHighlight ? 'highlight' : 'normal',
                    audit_status: 'rejected',
                    preview_url: image?.previewUrl || ''
                },
                ...myBlessings.value
            ].slice(0, 20)
            toast.error(String(res.message || '祝福内容未通过安全检测，请修改后重试'))
            return
        }
        if (res?.accepted || res?.ok) {
            const auditStatus = String(res.audit_status || 'approved')
            const blObj = res.blessing && typeof res.blessing === 'object' ? (res.blessing as InteractBlessingItemDto) : null
            myBlessings.value = [
                {
                    localKey: `ok_${++seq}`,
                    id: Number(res.blessing_id || blObj?.id || 0),
                    content: String(blObj?.content || trimmed || '祝新人新婚快乐，百年好合！'),
                    style_type: String(blObj?.style_type || (image ? 'photo' : useHighlight ? 'highlight' : 'normal')),
                    audit_status: auditStatus,
                    preview_url: image?.previewUrl || String(blObj?.image_url || '')
                },
                ...myBlessings.value
            ].slice(0, 20)
            if (blObj) emit('blessing-sent', blObj)
            startCooldown(cooldownSec.value)
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'light' } as any)
            } catch {
                // ignore
            }
            if (auditStatus === 'pending') {
                toast.success('已提交！照片审核通过后自动上大屏')
            } else {
                toast.success('祝福已飞上主大屏！')
            }
            content.value = ''
            uploadedImage.value = null
            return
        }
        toast.error(String(res?.message || '发送失败，请重试'))
    } catch (err: any) {
        toast.error(String(err?.message || '发送失败，请稍后重试'))
    } finally {
        sending.value = false
    }
}

function onQuickPreset(phrase: string) {
    if (sending.value || cooldownLeft.value > 0) return
    void sendBlessing(phrase, styleType.value === 'highlight', null)
}

function onSubmitCustom() {
    if (sending.value || uploadingPhoto.value || cooldownLeft.value > 0) return
    void sendBlessing(content.value, styleType.value === 'highlight', uploadedImage.value)
}

onUnmounted(() => {
    if (cooldownTimer) {
        clearInterval(cooldownTimer)
        cooldownTimer = null
    }
})
</script>

<style lang="scss" scoped>
.bw-root {
    position: relative;
    z-index: 2;
    width: 100%;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.bw-card {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.bw-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.bw-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.bw-card__sub,
.bw-card__count {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.preset-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 14rpx;
}

.preset-chip {
    padding: 12rpx 22rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.preset-chip.is-disabled {
    opacity: 0.48;
}

.preset-chip__text {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}

.bw-textarea {
    width: 100%;
    height: 168rpx;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
    line-height: 1.5;
    box-sizing: border-box;
}

.bw-textarea__ph {
    color: var(--c-stage-ink-2);
}

.style-row {
    display: flex;
    gap: var(--sp-2);
}

.style-pill {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.style-pill.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.style-pill__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.style-pill.is-on .style-pill__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.photo-box {
    display: flex;
    flex-direction: column;
    gap: 8rpx;
}

.photo-pick {
    min-height: 80rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx dashed var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 var(--sp-3);
}

.photo-pick.is-busy {
    opacity: 0.6;
}

.photo-pick__text {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}

.photo-box__note {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.photo-preview {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-gold-border);
}

.photo-preview__img {
    width: 96rpx;
    height: 96rpx;
    border-radius: var(--r-sm);
    flex-shrink: 0;
}

.photo-preview__info {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.photo-preview__title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.photo-preview__hint {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.photo-preview__del {
    padding: 10rpx 20rpx;
    border-radius: var(--r-pill);
    background: rgba(239, 68, 68, 0.16);
}

.photo-preview__del-t {
    font-size: var(--fs-20);
    color: #fca5a5;
}

.bw-submit {
    min-height: 90rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: flex;
    align-items: center;
    justify-content: center;
}

.bw-submit.is-disabled {
    opacity: 0.5;
}

.bw-submit__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.my-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.my-row {
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: 8rpx;
}

.my-row__head {
    display: flex;
    align-items: center;
    gap: 10rpx;
}

.my-row__status {
    padding: 2rpx 14rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    background: var(--c-stage-surface);
    color: var(--c-stage-ink-2);
}

.my-row__status.is-approved {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
}

.my-row__status.is-pending {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
}

.my-row__status.is-rejected {
    color: var(--c-stage-danger);
    background: rgba(239, 68, 68, 0.16);
}

.my-row__style {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.my-row__content {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink);
    line-height: 1.45;
    word-break: break-all;
}

.my-row__img {
    width: 120rpx;
    height: 120rpx;
    border-radius: var(--r-sm);
}

.my-row__hint {
    font-size: var(--fs-20);
    color: var(--c-stage-warning);
}

.my-row__err {
    font-size: var(--fs-20);
    color: var(--c-stage-danger);
}
</style>
