<template>
    <page-shell title="致辞提报" bg="page" :show-back="true">
        <view class="page">
            <view v-if="loading" class="state">
                <view class="sk sk--hero" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="errorText && !loaded" class="state state--center">
                <text class="state__title">暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn press-spring" @tap="load">
                    <text class="state__btn-t">重新加载</text>
                </view>
            </view>

            <template v-else>
                <view class="head">
                    <view class="head__main">
                        <text class="head__couple">{{ headerLine }}</text>
                        <text class="head__role">{{ roleLabel }}</text>
                    </view>
                    <button v-if="token" class="head__share press-spring" open-type="share">
                        <tn-icon name="share" :size="20" />
                        <text class="head__share-t">转发</text>
                    </button>
                </view>

                <view class="editor">
                    <view class="editor__head">
                        <text class="editor__title">致辞正文</text>
                        <view class="editor__sample press-spring" @tap="sampleOpen = true">
                            <text class="editor__sample-t">参考范本</text>
                        </view>
                    </view>

                    <view class="field">
                        <text class="field__label">发言人</text>
                        <input
                            v-model="form.speaker_name"
                            class="field__input"
                            placeholder="填写发言人姓名"
                            placeholder-class="ph"
                            maxlength="20"
                        />
                    </view>

                    <view class="field">
                        <view class="field__head">
                            <text class="field__label">想说的话</text>
                            <text class="field__count t-num">{{ charCount }} 字{{ readingTimeText ? ` · ${readingTimeText}` : '' }}</text>
                        </view>
                        <textarea
                            v-model="form.content_text"
                            class="field__textarea"
                            placeholder="慢慢写，写给自己家人听"
                            placeholder-class="ph"
                            :maxlength="2000"
                            auto-height
                        />
                    </view>

                    <view class="field">
                        <text class="field__label">手写稿（选填 {{ form.image_urls.length }}/6）</text>
                        <view class="photos">
                            <view
                                v-for="(url, idx) in form.image_urls"
                                :key="url + idx"
                                class="photo"
                            >
                                <image
                                    class="photo__img"
                                    :src="imgUrl(url)"
                                    mode="aspectFill"
                                    @tap="previewPhoto(idx)"
                                />
                                <view class="photo__del" @tap.stop="removePhoto(idx)">
                                    <tn-icon name="close" :size="16" />
                                </view>
                            </view>
                            <view
                                v-if="form.image_urls.length < 6"
                                class="photo photo--add press-spring"
                                @tap="addPhotos"
                            >
                                <tn-icon :name="uploading ? 'clock' : 'camera'" :size="30" />
                                <text class="photo__add-t">{{ uploading ? '上传中' : '拍照上传' }}</text>
                            </view>
                        </view>
                    </view>

                    <view
                        class="save press-spring"
                        :class="{ 'is-busy': saving }"
                        @tap="submit"
                    >
                        <text class="save__t">{{ saving ? '保存中…' : '提交保存' }}</text>
                    </view>
                </view>
            </template>

            <view class="foot-space" />
        </view>

        <snap-sheet v-model="sampleOpen" title="参考范本" initial-snap="half">
            <view class="sheet-box">
                <view v-if="!samples.length" class="empty">
                    <text class="empty__title">暂无致辞范本</text>
                </view>
                <view
                    v-for="sample in samples"
                    :key="sample.id"
                    class="sample-card press-spring"
                    @tap="applySample(sample)"
                >
                    <text class="sample-card__title">{{ sample.tpl_name }}</text>
                    <text class="sample-card__preview">{{ samplePreview(sample) }}</text>
                </view>
            </view>
        </snap-sheet>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import { WEDDING_SPEECH_ROLE_LABEL } from '@shared/contracts'
import type { WeddingDayPlanTplDto, WeddingSpeechRole } from '@shared/contracts'
import { getWeddingSpeechSlot, saveWeddingSpeech, uploadCoupleWeddingImage } from '@/api/wedding-workspace'
import type { WeddingSpeechInviteSlotResult } from '@/api/wedding-workspace'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload } from '@/utils/wedding-share'

const SPEECH_ROLES: WeddingSpeechRole[] = [
    'groom_vow',
    'bride_vow',
    'groom_parent',
    'bride_parent',
    'witness'
]

const token = ref('')
const role = ref<WeddingSpeechRole>('groom_vow')
const loading = ref(true)
const loaded = ref(false)
const errorText = ref('')
const detail = ref<WeddingSpeechInviteSlotResult | null>(null)
const samples = ref<WeddingDayPlanTplDto[]>([])

const form = reactive<{ speaker_name: string; content_text: string; image_urls: string[] }>({
    speaker_name: '',
    content_text: '',
    image_urls: []
})

const sampleOpen = ref(false)
const uploading = ref(false)
const saving = ref(false)

const headerLine = computed(() => {
    const header = detail.value?.wedding_header
    if (!header) return '婚礼致辞提报'
    const couple = [header.groom_name, header.bride_name].filter(Boolean).join(' & ')
    return [couple || '婚礼致辞', header.service_date].filter(Boolean).join(' · ')
})

const roleLabel = computed(() => {
    const slot = detail.value?.slot
    return slot?.role_label || WEDDING_SPEECH_ROLE_LABEL[role.value] || '致辞'
})

const charCount = computed(() => form.content_text.length)

const readingTimeText = computed(() => {
    const len = form.content_text.replace(/\s+/g, '').length
    if (len < 15) return ''
    const totalSec = Math.max(10, Math.round((len / 180) * 60))
    const m = Math.floor(totalSec / 60)
    const s = totalSec % 60
    return m > 0 ? `约 ${m} 分 ${s} 秒` : `约 ${s} 秒`
})

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function sampleContent(sample: WeddingDayPlanTplDto) {
    return (sample.content || {}) as { content_text?: string }
}

function samplePreview(sample: WeddingDayPlanTplDto) {
    const text = String(sampleContent(sample).content_text || '').trim()
    return text.length > 68 ? `${text.slice(0, 68)}…` : text || '点击填入范本'
}

function applySample(sample: WeddingDayPlanTplDto) {
    form.content_text = String(sampleContent(sample).content_text || '')
    sampleOpen.value = false
    toast.success('已填入范本')
}

async function load() {
    loading.value = true
    errorText.value = ''
    try {
        const res = await getWeddingSpeechSlot({ token: token.value, speech_role: role.value })
        detail.value = res
        samples.value = res?.speech_samples || []
        const slot = res?.slot
        form.speaker_name = slot?.speaker_name || ''
        form.content_text = slot?.content_text || ''
        form.image_urls = [...(slot?.image_urls || [])]
        loaded.value = true
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败')
    } finally {
        loading.value = false
    }
}

async function addPhotos() {
    if (uploading.value) return
    const remain = 6 - form.image_urls.length
    if (remain <= 0) return
    const paths = await chooseImages({ count: remain })
    if (!paths.length) return
    uploading.value = true
    try {
        for (const path of paths) {
            const up: any = await uploadCoupleWeddingImage(path, { token: token.value })
            const url = String(up?.url || up?.uri || up?.path || '').trim()
            if (url) form.image_urls.push(url)
        }
        if (form.image_urls.length > 6) form.image_urls = form.image_urls.slice(0, 6)
    } catch (err: any) {
        toast.error(err?.message || '图片上传失败')
    } finally {
        uploading.value = false
    }
}

function removePhoto(idx: number) {
    form.image_urls.splice(idx, 1)
}

function previewPhoto(idx: number) {
    const urls = form.image_urls.map((url) => imgUrl(url))
    uni.previewImage({ urls, current: urls[idx] })
}

async function submit() {
    if (saving.value) return
    const content = form.content_text.trim()
    if (!content && !form.image_urls.length) {
        toast.info('请写下致辞或上传手写稿')
        return
    }
    saving.value = true
    try {
        await saveWeddingSpeech({
            token: token.value,
            speech_role: role.value,
            speaker_name: form.speaker_name.trim(),
            content_text: content,
            image_urls: [...form.image_urls]
        })
        haptic('medium')
        toast.success('已提交保存')
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

onShareAppMessage(() =>
    buildWeddingSharePayload('speech_invite', {
        token: token.value,
        groomName: detail.value?.wedding_header?.groom_name,
        brideName: detail.value?.wedding_header?.bride_name,
        speechRole: role.value
    })
)

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    const roleParam = String(options?.role || '').trim() as WeddingSpeechRole
    if (SPEECH_ROLES.includes(roleParam)) {
        role.value = roleParam
    } else {
        errorText.value = '致辞角色参数有误'
        loading.value = false
        return
    }
    if (!token.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    void load()
})
</script>

<style lang="scss" scoped>
.page {
    padding: var(--sp-3) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state {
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
    color: var(--c-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.state__btn {
    padding: var(--sp-2) var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
}

.state__btn-t {
    font-size: var(--fs-md);
    color: var(--c-action-fg);
    font-weight: var(--fw-semibold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-surface);
}

.sk--hero {
    height: 150rpx;
}

.sk--card {
    height: 420rpx;
}

.head {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
}

.head__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.head__share {
    flex-shrink: 0;
    margin: 0;
    padding: 0 var(--sp-3);
    height: 64rpx;
    line-height: 1;
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
}

.head__share::after {
    border: none;
}

.head__share-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
}

.head__couple {
    font-size: var(--fs-md);
    color: var(--c-ink-2);
}

.head__role {
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
    line-height: var(--lh-tight);
}

.editor {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-4);
}

.editor__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.editor__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.editor__sample {
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
}

.editor__sample-t {
    font-size: var(--fs-xs);
    color: var(--c-brand-text);
    font-weight: var(--fw-medium);
}

.field {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.field__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}

.field__label {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    font-weight: var(--fw-medium);
}

.field__count {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.field__input {
    height: 96rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-lg);
}

.field__textarea {
    width: 100%;
    min-height: 420rpx;
    box-sizing: border-box;
    padding: var(--sp-3);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-lg);
    line-height: var(--lh-loose);
}

.photos {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: var(--sp-2);
}

.photo {
    position: relative;
    height: 150rpx;
    border-radius: var(--r-sm);
    overflow: hidden;
    background: var(--c-surface-2);
}

.photo__img {
    width: 100%;
    height: 100%;
}

.photo__del {
    position: absolute;
    top: 8rpx;
    right: 8rpx;
    width: 36rpx;
    height: 36rpx;
    border-radius: var(--r-pill);
    background: var(--c-mask);
    color: var(--c-on-dark);
    display: flex;
    align-items: center;
    justify-content: center;
}

.photo--add {
    border: 1rpx dashed var(--c-control-border);
    color: var(--c-ink-3);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6rpx;
}

.photo__add-t {
    font-size: var(--fs-20);
}

.save {
    height: 104rpx;
    border-radius: var(--r-pill);
    background: var(--c-action-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}

.save.is-busy {
    opacity: 0.5;
}

.save__t {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-action-fg);
}

.empty {
    padding: var(--sp-6) 0;
    text-align: center;
}

.empty__title {
    font-size: var(--fs-md);
    color: var(--c-ink-3);
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}

.sheet-box {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-bottom: var(--sp-5);
}

.sample-card {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.sample-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.sample-card__preview {
    font-size: var(--fs-xs);
    color: var(--c-ink-2);
    line-height: var(--lh-body);
}
</style>
