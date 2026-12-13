<template>
    <page-shell title="称呼与避讳" bg="page" :show-back="true">
        <view class="page">
            <view v-if="loading" class="state">
                <view class="sk sk--card" />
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
                <view class="topbar">
                    <button class="share-pill press-spring" open-type="share">
                        <tn-icon name="share" :size="20" />
                        <text class="share-pill__t">转发核对</text>
                    </button>
                </view>

                <view class="card">
                    <view class="sec-head">
                        <text class="sec-head__t">新人姓名</text>
                        <text class="sec-head__sub">生僻字注音</text>
                    </view>
                    <view class="grid2">
                        <view class="field">
                            <text class="field__label">新郎姓名</text>
                            <input
                                v-model="form.groom_name"
                                class="field__input"
                                placeholder="新郎"
                                placeholder-class="ph"
                                maxlength="20"
                            />
                        </view>
                        <view class="field">
                            <text class="field__label">姓名注音</text>
                            <input
                                v-model="form.groom_pinyin"
                                class="field__input"
                                placeholder="选填"
                                placeholder-class="ph"
                                maxlength="40"
                            />
                        </view>
                        <view class="field">
                            <text class="field__label">新娘姓名</text>
                            <input
                                v-model="form.bride_name"
                                class="field__input"
                                placeholder="新娘"
                                placeholder-class="ph"
                                maxlength="20"
                            />
                        </view>
                        <view class="field">
                            <text class="field__label">姓名注音</text>
                            <input
                                v-model="form.bride_pinyin"
                                class="field__input"
                                placeholder="选填"
                                placeholder-class="ph"
                                maxlength="40"
                            />
                        </view>
                    </view>
                </view>

                <view class="card">
                    <view class="sec-head">
                        <text class="sec-head__t">彩排封面图</text>
                        <text class="sec-head__sub">分享卡片封面</text>
                    </view>
                    <view class="cover">
                        <image
                            v-if="form.rehearsal_cover_url"
                            class="cover__img"
                            :src="imgUrl(form.rehearsal_cover_url)"
                            mode="aspectFill"
                            @tap="previewCover"
                        />
                        <view v-else class="cover__add press-spring" @tap="pickCover">
                            <tn-icon :name="coverUploading ? 'clock' : 'camera'" :size="32" />
                            <text class="cover__add-t">{{
                                coverUploading ? '上传中' : '上传封面'
                            }}</text>
                        </view>
                        <view v-if="form.rehearsal_cover_url" class="cover__ops">
                            <view class="cover__op press-spring" @tap="pickCover">
                                <text class="cover__op-t">更换</text>
                            </view>
                            <view class="cover__op press-spring" @tap="removeCover">
                                <text class="cover__op-t">移除</text>
                            </view>
                        </view>
                    </view>
                </view>

                <view class="card">
                    <view class="sec-head">
                        <text class="sec-head__t">双方父母称呼</text>
                    </view>
                    <view class="field">
                        <text class="field__label">男方父母</text>
                        <input
                            v-model="form.groom_parents"
                            class="field__input"
                            placeholder="如：新郎父亲 / 新郎母亲"
                            placeholder-class="ph"
                            maxlength="60"
                        />
                    </view>
                    <view class="field">
                        <text class="field__label">女方父母</text>
                        <input
                            v-model="form.bride_parents"
                            class="field__input"
                            placeholder="如：新娘父亲 / 新娘母亲"
                            placeholder-class="ph"
                            maxlength="60"
                        />
                    </view>
                </view>

                <view class="card">
                    <view class="sec-head">
                        <text class="sec-head__t">重要嘉宾 / 证婚人</text>
                        <view class="add press-spring" @tap="addVip">
                            <tn-icon name="add" :size="18" />
                            <text class="add__t">添加嘉宾</text>
                        </view>
                    </view>

                    <text v-if="!form.vip_titles.length" class="quiet">暂无嘉宾头衔</text>

                    <view v-for="(vip, idx) in form.vip_titles" :key="`vip-${idx}`" class="vip">
                        <view class="vip__row">
                            <input
                                v-model="vip.name"
                                class="vip__input vip__input--name"
                                placeholder="姓名"
                                placeholder-class="ph"
                                maxlength="20"
                            />
                            <view class="del press-spring" @tap="removeVip(idx)">
                                <tn-icon name="close" :size="18" />
                            </view>
                        </view>
                        <view class="vip__row">
                            <input
                                v-model="vip.title"
                                class="vip__input"
                                placeholder="头衔，如证婚人 / 主婚人"
                                placeholder-class="ph"
                                maxlength="30"
                            />
                            <input
                                v-model="vip.pinyin"
                                class="vip__input vip__input--py"
                                placeholder="注音（选填）"
                                placeholder-class="ph"
                                maxlength="40"
                            />
                        </view>
                    </view>
                </view>

                <view class="card">
                    <view class="sec-head">
                        <text class="sec-head__t">避讳红线</text>
                        <view class="add press-spring" @tap="addTaboo">
                            <tn-icon name="add" :size="18" />
                            <text class="add__t">添加避讳</text>
                        </view>
                    </view>

                    <view class="chips">
                        <view
                            v-for="label in TABOO_PRESETS"
                            :key="label"
                            class="chip press-spring"
                            @tap="quickAddTaboo(label)"
                        >
                            <text class="chip__t">{{ label }}</text>
                        </view>
                    </view>

                    <text v-if="!form.taboo_alerts.length" class="quiet">点上方标签快速追加</text>

                    <view
                        v-for="(item, idx) in form.taboo_alerts"
                        :key="`taboo-${idx}`"
                        class="taboo"
                        :class="{ 'is-hl': item.highlight }"
                    >
                        <view class="taboo__head">
                            <input
                                v-model="item.title"
                                class="taboo__title"
                                placeholder="避讳标题"
                                placeholder-class="ph"
                                maxlength="30"
                            />
                            <view
                                class="hl press-spring"
                                :class="{ 'is-on': item.highlight }"
                                @tap="item.highlight = !item.highlight"
                            >
                                <tn-icon name="up" :size="16" />
                                <text class="hl__t">红线</text>
                            </view>
                            <view class="del press-spring" @tap="removeTaboo(idx)">
                                <tn-icon name="close" :size="18" />
                            </view>
                        </view>
                        <textarea
                            v-model="item.content"
                            class="taboo__content"
                            placeholder="具体说明"
                            placeholder-class="ph"
                            :maxlength="300"
                            auto-height
                        />
                    </view>
                </view>

                <view class="save press-spring" :class="{ 'is-busy': saving }" @tap="submit">
                    <text class="save__t">{{ saving ? '同步中…' : '保存核对' }}</text>
                </view>

                <view class="foot-space" />
            </template>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { onLoad, onShareAppMessage } from '@dcloudio/uni-app'
import {
    coupleSaveWeddingMeta,
    getWeddingCoupleHub,
    uploadCoupleWeddingImage
} from '@/api/wedding-workspace'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'
import { haptic } from '@/utils/haptics'
import { buildWeddingSharePayload } from '@/utils/wedding-share'

interface VipTitleForm {
    name: string
    title: string
    pinyin: string
}

interface TabooAlertForm {
    title: string
    content: string
    highlight: boolean
}

const TABOO_PRESETS = [
    '长辈不便上台',
    '家庭称呼注意',
    '勿开低俗玩笑',
    '饮食过敏忌口',
    '宾客席位避讳'
]

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const loaded = ref(false)
const errorText = ref('')
const saving = ref(false)
const shareToken = ref('')
const coverUploading = ref(false)

const form = reactive<{
    groom_name: string
    groom_pinyin: string
    bride_name: string
    bride_pinyin: string
    groom_parents: string
    bride_parents: string
    rehearsal_cover_url: string
    vip_titles: VipTitleForm[]
    taboo_alerts: TabooAlertForm[]
}>({
    groom_name: '',
    groom_pinyin: '',
    bride_name: '',
    bride_pinyin: '',
    groom_parents: '',
    bride_parents: '',
    rehearsal_cover_url: '',
    vip_titles: [],
    taboo_alerts: []
})

function authParams() {
    const p: { token?: string; order_id?: number } = {}
    if (token.value) p.token = token.value
    if (orderId.value) p.order_id = orderId.value
    return p
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

async function load() {
    loading.value = true
    errorText.value = ''
    try {
        const hub = await getWeddingCoupleHub(authParams())
        const workspace = hub?.workspace
        shareToken.value = token.value || String(workspace?.couple_share_token || '').trim()
        form.groom_name = workspace?.groom_name || ''
        form.groom_pinyin = workspace?.groom_pinyin || ''
        form.bride_name = workspace?.bride_name || ''
        form.bride_pinyin = workspace?.bride_pinyin || ''
        form.groom_parents = workspace?.groom_parents || ''
        form.bride_parents = workspace?.bride_parents || ''
        form.rehearsal_cover_url = workspace?.rehearsal_cover_url || ''
        form.vip_titles = (workspace?.vip_titles || []).map((item) => ({
            name: item.name || '',
            title: item.title || '',
            pinyin: item.pinyin || ''
        }))
        form.taboo_alerts = (workspace?.taboo_alerts || []).map((item) => ({
            title: item.title || '',
            content: item.content || '',
            highlight: Boolean(item.highlight)
        }))
        loaded.value = true
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败')
    } finally {
        loading.value = false
    }
}

function addVip() {
    form.vip_titles.push({ name: '', title: '', pinyin: '' })
}

function removeVip(idx: number) {
    form.vip_titles.splice(idx, 1)
}

function addTaboo() {
    form.taboo_alerts.push({ title: '', content: '', highlight: false })
}

function removeTaboo(idx: number) {
    form.taboo_alerts.splice(idx, 1)
}

function quickAddTaboo(label: string) {
    const exists = form.taboo_alerts.some((item) => item.title.trim() === label)
    if (exists) {
        toast.info('已在避讳清单中')
        return
    }
    form.taboo_alerts.push({ title: label, content: '', highlight: false })
}

async function pickCover() {
    if (coverUploading.value) return
    const paths = await chooseImages({ count: 1 })
    const path = paths[0]
    if (!path) return
    coverUploading.value = true
    try {
        const up: any = await uploadCoupleWeddingImage(path, authParams())
        const url = String(up?.url || up?.uri || up?.path || '').trim()
        if (!url) {
            toast.error('图片上传失败')
            return
        }
        form.rehearsal_cover_url = url
        toast.success('封面已更新')
    } catch (err: any) {
        toast.error(err?.message || '图片上传失败')
    } finally {
        coverUploading.value = false
    }
}

function removeCover() {
    form.rehearsal_cover_url = ''
}

function previewCover() {
    const url = imgUrl(form.rehearsal_cover_url)
    if (!url) return
    uni.previewImage({ urls: [url], current: url })
}

async function submit() {
    if (saving.value) return
    saving.value = true
    try {
        const vipTitles = form.vip_titles
            .map((item) => ({
                name: item.name.trim(),
                title: item.title.trim(),
                pinyin: item.pinyin.trim()
            }))
            .filter((item) => item.name || item.title)
        const tabooAlerts = form.taboo_alerts
            .map((item) => ({
                title: item.title.trim(),
                content: item.content.trim(),
                highlight: Boolean(item.highlight)
            }))
            .filter((item) => item.title || item.content)

        await coupleSaveWeddingMeta({
            ...authParams(),
            groom_name: form.groom_name.trim(),
            groom_pinyin: form.groom_pinyin.trim(),
            bride_name: form.bride_name.trim(),
            bride_pinyin: form.bride_pinyin.trim(),
            groom_parents: form.groom_parents.trim(),
            bride_parents: form.bride_parents.trim(),
            rehearsal_cover_url: form.rehearsal_cover_url,
            vip_titles: vipTitles,
            taboo_alerts: tabooAlerts
        })
        haptic('medium')
        toast.success('已同步给主持与现场团队')
    } catch (err: any) {
        toast.error(err?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证'
        loading.value = false
        return
    }
    void load()
})

onShareAppMessage(() =>
    buildWeddingSharePayload('couple_meta', {
        token: shareToken.value || token.value,
        groomName: form.groom_name,
        brideName: form.bride_name,
        coverUrl: form.rehearsal_cover_url
    })
)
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

.sk--card {
    height: 300rpx;
}

.card {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.topbar {
    display: flex;
    justify-content: flex-end;
}

.share-pill {
    margin: 0;
    display: inline-flex;
    align-items: center;
    gap: 6rpx;
    padding: 10rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line-strong);
    color: var(--c-ink-2);
    line-height: var(--lh-none);

    &::after {
        border: none;
    }
}

.share-pill__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-ink-2);
}

.cover {
    position: relative;
    height: 280rpx;
    border-radius: var(--r-md);
    overflow: hidden;
    background: var(--c-surface-2);
}

.cover__img {
    width: 100%;
    height: 100%;
}

.cover__add {
    height: 100%;
    border: 1rpx dashed var(--c-control-border);
    border-radius: var(--r-md);
    color: var(--c-ink-3);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8rpx;
}

.cover__add-t {
    font-size: var(--fs-22);
}

.cover__ops {
    position: absolute;
    right: var(--sp-2);
    bottom: var(--sp-2);
    display: flex;
    gap: var(--sp-1);
}

.cover__op {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-mask);
    color: var(--c-on-dark);
}

.cover__op-t {
    font-size: var(--fs-20);
    color: var(--c-on-dark);
}

.sec-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.sec-head__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-ink);
}

.sec-head__sub {
    font-size: var(--fs-20);
    color: var(--c-ink-3);
}

.grid2 {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: var(--sp-2);
}

.field {
    display: flex;
    flex-direction: column;
    gap: 6rpx;
    min-width: 0;
}

.field__label {
    font-size: var(--fs-20);
    color: var(--c-ink-2);
    font-weight: var(--fw-medium);
}

.field__input {
    height: 84rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-surface-2);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.add {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-brand-bg);
    color: var(--c-brand-text);
}

.add__t {
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
}

.vip {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
}

.vip__row {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.vip__input {
    flex: 1;
    min-width: 0;
    height: 76rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-xs);
    background: var(--c-surface);
    color: var(--c-ink);
    font-size: var(--fs-md);
}

.vip__input--name {
    font-weight: var(--fw-semibold);
}

.vip__input--py {
    flex: 0.7;
}

.del {
    width: 60rpx;
    height: 60rpx;
    flex-shrink: 0;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    color: var(--c-ink-3);
    display: flex;
    align-items: center;
    justify-content: center;
}

.chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-1);
}

.chip {
    padding: 10rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface-2);
    border: 1rpx solid var(--c-line);
}

.chip__t {
    font-size: var(--fs-20);
    color: var(--c-ink-2);
}

.taboo {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-surface-2);
    border: 1rpx solid transparent;
}

.taboo.is-hl {
    border-color: var(--c-danger);
}

.taboo__head {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.taboo__title {
    flex: 1;
    min-width: 0;
    height: 72rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-xs);
    background: var(--c-surface);
    color: var(--c-ink);
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
}

.hl {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    padding: 8rpx var(--sp-2);
    border-radius: var(--r-pill);
    background: var(--c-surface);
    color: var(--c-ink-3);
}

.hl.is-on {
    background: var(--c-danger-bg);
    color: var(--c-danger);
}

.hl__t {
    font-size: var(--fs-20);
}

.taboo__content {
    width: 100%;
    box-sizing: border-box;
    min-height: 100rpx;
    padding: var(--sp-2);
    border-radius: var(--r-xs);
    background: var(--c-surface);
    color: var(--c-ink-2);
    font-size: var(--fs-22);
    line-height: var(--lh-body);
}

.quiet {
    font-size: var(--fs-22);
    color: var(--c-ink-3);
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

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}
</style>
