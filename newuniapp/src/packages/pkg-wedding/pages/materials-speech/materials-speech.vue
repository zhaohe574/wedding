<template>
    <page-shell title="物资与致辞" bg="page" :show-back="true">
        <view class="page">
            <!-- 加载 -->
            <view v-if="loading" class="state">
                <view class="state__sk state__sk--hero" />
                <view class="state__sk state__sk--row" />
                <view class="state__sk state__sk--block" />
            </view>

            <!-- 加载失败 -->
            <view v-else-if="errorText && !loaded" class="state state--center">
                <text class="state__title">暂时打不开</text>
                <text class="state__desc">{{ errorText }}</text>
                <view class="state__btn" hover-class="is-pressed" @tap="load">重新加载</view>
            </view>

            <template v-else>
                <!-- 两段切换 -->
                <view class="seg">
                    <view
                        class="seg__i"
                        :class="{ 'is-active': activeTab === 'materials' }"
                        hover-class="is-pressed"
                        @tap="activeTab = 'materials'"
                    >
                        <text class="seg__text">备婚物资</text>
                        <text class="seg__badge">{{ readyCount }}/{{ totalCount }}</text>
                    </view>
                    <view
                        class="seg__i"
                        :class="{ 'is-active': activeTab === 'speech' }"
                        hover-class="is-pressed"
                        @tap="activeTab = 'speech'"
                    >
                        <text class="seg__text">致辞誓言</text>
                        <text class="seg__badge">{{ submittedCount }}/{{ speeches.length || 5 }}</text>
                    </view>
                </view>

                <!-- ============ Tab 1 备婚物资 ============ -->
                <template v-if="activeTab === 'materials'">
                    <view class="overview">
                        <view class="overview__top">
                            <text class="overview__eyebrow">CHECKLIST</text>
                            <view class="overview__num">
                                <text class="overview__main">{{ readyCount }}</text>
                                <text class="overview__unit">/ {{ totalCount }}</text>
                            </view>
                        </view>
                        <view class="bar">
                            <view class="bar__fill" :style="{ width: readyPercent + '%' }" />
                        </view>
                        <view class="overview__foot">
                            <text class="overview__stat">已备齐 {{ readyPercent }}%</text>
                            <text v-if="criticalCount > 0" class="overview__stat overview__stat--gold">
                                贵重道具保管人已绑定 {{ criticalBoundCount }}/{{ criticalCount }}
                            </text>
                        </view>
                    </view>

                    <view class="pills">
                        <view
                            v-for="tab in materialFilters"
                            :key="tab.key"
                            class="pill"
                            :class="{ 'is-active': filterKey === tab.key }"
                            hover-class="is-pressed"
                            @tap="filterKey = tab.key"
                        >
                            <text class="pill__text">{{ tab.label }}</text>
                        </view>
                    </view>

                    <view v-if="!filteredMaterials.length" class="empty">
                        <tn-icon name="receipt" :size="52" class="empty__ic" />
                        <text class="empty__title">暂无物资</text>
                        <text class="empty__desc">铁三角整理好备婚清单后会同步到这里</text>
                    </view>

                    <view
                        v-for="item in filteredMaterials"
                        :key="item.id"
                        class="mat"
                        :class="{
                            'is-critical': item.is_critical_prop === 1,
                            'is-ready': item.prepare_status === 'ready'
                        }"
                    >
                        <view class="mat__main" hover-class="is-pressed" @tap="togglePrepare(item)">
                            <view class="check" :class="{ 'is-on': item.prepare_status === 'ready' }">
                                <tn-icon
                                    v-if="item.prepare_status === 'ready'"
                                    name="check"
                                    :size="22"
                                />
                            </view>
                            <view class="mat__body">
                                <view class="mat__title-row">
                                    <text class="mat__name">{{ item.item_name }}</text>
                                    <text v-if="item.is_critical_prop === 1" class="mat__tag">贵重道具</text>
                                </view>
                                <view class="mat__meta">
                                    <text class="mat__qty">{{ item.quantity_text || '1 份' }}</text>
                                    <text
                                        v-if="item.is_critical_prop === 1"
                                        class="mat__handover"
                                        :class="`is-${item.handover_status}`"
                                        >{{ handoverLabel(item.handover_status) }}</text
                                    >
                                </view>
                                <view
                                    v-if="item.keeper_name"
                                    class="mat__keeper"
                                >
                                    <tn-icon name="phone" :size="20" class="mat__keeper-ic" />
                                    <text class="mat__keeper-text"
                                        >{{ item.keeper_name
                                        }}<text v-if="item.keeper_mobile"
                                            > · {{ item.keeper_mobile }}</text
                                        ></text
                                    >
                                </view>
                                <text v-if="item.remark" class="mat__remark">{{ item.remark }}</text>
                            </view>
                        </view>
                        <view class="mat__actions">
                            <view
                                class="mat__bind"
                                hover-class="is-pressed"
                                @tap.stop="openKeeper(item)"
                            >
                                <tn-icon name="edit" :size="20" />
                                <text class="mat__bind-text">{{
                                    item.keeper_name ? '更换保管人' : '绑定保管人'
                                }}</text>
                            </view>
                        </view>
                    </view>
                </template>

                <!-- ============ Tab 2 致辞誓言 ============ -->
                <template v-else>
                    <view class="roles">
                        <view
                            v-for="slot in speeches"
                            :key="slot.speech_role"
                            class="role"
                            :class="{ 'is-active': activeRole === slot.speech_role }"
                            hover-class="is-pressed"
                            @tap="selectRole(slot)"
                        >
                            <text class="role__text">{{ slot.role_label }}</text>
                            <tn-icon
                                v-if="slot.submitted"
                                name="check"
                                :size="20"
                                class="role__check"
                            />
                        </view>
                    </view>

                    <view class="editor">
                        <view class="editor__head">
                            <view class="editor__titles">
                                <text class="editor__title">{{ activeRoleLabel }}</text>
                                <text class="editor__sub">{{
                                    activeSlot?.submitted ? '已提报，可继续修改' : '尚未提报'
                                }}</text>
                            </view>
                            <view class="editor__sample" hover-class="is-pressed" @tap="sampleOpen = true">
                                <tn-icon name="comment" :size="20" />
                                <text class="editor__sample-text">选用范本</text>
                            </view>
                        </view>

                        <view class="field">
                            <text class="field__label">发言人</text>
                            <input
                                v-model="form.speaker_name"
                                class="field__input"
                                placeholder="填写发言人姓名"
                                placeholder-class="field__ph"
                                maxlength="20"
                            />
                        </view>

                        <view class="field">
                            <view class="field__head">
                                <text class="field__label">致辞正文</text>
                                <text class="field__count">{{ form.content_text.length }}/2000</text>
                            </view>
                            <textarea
                                v-model="form.content_text"
                                class="field__textarea"
                                placeholder="可亲手写下想说的话，也可选用范本后再修改"
                                placeholder-class="field__ph"
                                :maxlength="2000"
                                auto-height
                            />
                        </view>

                        <view class="field">
                            <text class="field__label">手写稿照片</text>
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
                                        <tn-icon name="close" :size="18" />
                                    </view>
                                </view>
                                <view
                                    v-if="form.image_urls.length < 6"
                                    class="photo photo--add"
                                    hover-class="is-pressed"
                                    @tap="addPhotos"
                                >
                                    <tn-icon :name="uploading ? 'clock' : 'camera'" :size="32" />
                                    <text class="photo__add-text">{{
                                        uploading ? '上传中' : '拍照上传'
                                    }}</text>
                                </view>
                            </view>
                            <text class="field__hint">最多 6 张，字迹清晰即可</text>
                        </view>

                        <view
                            class="save"
                            :class="{ 'is-busy': savingSpeech }"
                            hover-class="is-pressed"
                            @tap="submitSpeech"
                        >
                            <text class="save__text">{{ savingSpeech ? '保存中…' : '保存提报' }}</text>
                        </view>
                    </view>
                </template>
            </template>
        </view>
    </page-shell>

    <!-- 保管人底部弹层 -->
    <view v-if="keeperOpen" class="mask" @tap="closeKeeper">
        <view class="sheet" @tap.stop>
            <view class="sheet__head">
                <text class="sheet__title">绑定保管人</text>
                <view class="sheet__close" hover-class="is-pressed" @tap="closeKeeper">
                    <tn-icon name="close" :size="28" />
                </view>
            </view>
            <text v-if="editingItem" class="sheet__item">{{ editingItem.item_name }}</text>

            <view class="field field--sheet">
                <text class="field__label">保管人姓名</text>
                <input
                    v-model="keeperForm.keeper_name"
                    class="field__input"
                    placeholder="谁负责保管这件道具"
                    placeholder-class="field__ph"
                    maxlength="20"
                />
            </view>
            <view class="field field--sheet">
                <text class="field__label">联系电话</text>
                <input
                    v-model="keeperForm.keeper_mobile"
                    class="field__input"
                    type="number"
                    placeholder="现场可联系的手机号"
                    placeholder-class="field__ph"
                    maxlength="11"
                />
            </view>
            <view class="field field--sheet">
                <text class="field__label">交接备注</text>
                <textarea
                    v-model="keeperForm.remark"
                    class="field__textarea field__textarea--short"
                    placeholder="例如：仪式结束后交还新人"
                    placeholder-class="field__ph"
                    maxlength="120"
                    auto-height
                />
            </view>

            <view
                class="save save--sheet"
                :class="{ 'is-busy': keeperSaving }"
                hover-class="is-pressed"
                @tap="saveKeeper"
            >
                <text class="save__text">{{ keeperSaving ? '保存中…' : '确认绑定' }}</text>
            </view>
        </view>
    </view>

    <!-- 范本抽屉 -->
    <view v-if="sampleOpen" class="mask" @tap="sampleOpen = false">
        <view class="sheet sheet--sample" @tap.stop>
            <view class="sheet__head">
                <text class="sheet__title">致辞范本</text>
                <view class="sheet__close" hover-class="is-pressed" @tap="sampleOpen = false">
                    <tn-icon name="close" :size="28" />
                </view>
            </view>
            <text class="sheet__hint">范本由铁三角整理，填入后仍可自由修改</text>

            <scroll-view class="samples" scroll-y :show-scrollbar="false">
                <view v-if="!sortedSamples.length" class="samples__empty">
                    <text>暂无范本，直接写下想说的话也很好</text>
                </view>
                <view
                    v-for="sample in sortedSamples"
                    :key="sample.id"
                    class="sample"
                    hover-class="is-pressed"
                    @tap="applySample(sample)"
                >
                    <view class="sample__head">
                        <text class="sample__title">{{ sample.tpl_name || '致辞范本' }}</text>
                        <text v-if="sampleRoleLabel(sample)" class="sample__role">{{
                            sampleRoleLabel(sample)
                        }}</text>
                    </view>
                    <text class="sample__preview">{{ samplePreview(sample) }}</text>
                </view>
            </scroll-view>
        </view>
    </view>

    <app-toast />
</template>

<script setup lang="ts">
/**
 * 备婚物资核对 & 父母致辞 / 新人誓言提报。
 *
 * 访问凭证二选一：分享链接 token（免登录）或本人订单 order_id（登录态）。
 * 物资勾选与保管人绑定只写备婚字段，现场交接核销仍由督导在后台完成。
 */
import { computed, reactive, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import {
    WEDDING_PROP_HANDOVER_LABEL,
    WEDDING_SPEECH_ROLE_LABEL
} from '@shared/contracts'
import type {
    WeddingDayPlanTplDto,
    WeddingMaterialPrepareStatus,
    WeddingMaterialPropDto,
    WeddingPropHandoverStatus,
    WeddingSpeechRole
} from '@shared/contracts'
import {
    coupleUpdateWeddingMaterial,
    getWeddingMaterialsAndSpeeches,
    saveWeddingSpeech
} from '@/api/wedding-workspace'
import type {
    WeddingMaterialsResult,
    WeddingSpeechSubmissionSlot
} from '@/api/wedding-workspace'
import { uploadImage } from '@/api/app'
import { chooseImages } from '@/composables/useChooseImage'
import { toast } from '@/composables/useToast'

type MaterialFilter = 'all' | 'critical' | 'todo'

const MATERIAL_FILTERS: Array<{ key: MaterialFilter; label: string }> = [
    { key: 'all', label: '全部' },
    { key: 'critical', label: '贵重道具' },
    { key: 'todo', label: '待准备' }
]

const token = ref('')
const orderId = ref(0)
const loading = ref(true)
const loaded = ref(false)
const errorText = ref('')
const activeTab = ref<'materials' | 'speech'>('materials')

const materials = ref<WeddingMaterialPropDto[]>([])
const summary = ref<WeddingMaterialsResult['summary']>({
    total: 0,
    ready_count: 0,
    critical_count: 0,
    critical_keeper_bound_count: 0,
    director_received_count: 0,
    returned_count: 0
})
const filterKey = ref<MaterialFilter>('all')
const togglingId = ref(0)

const speeches = ref<WeddingSpeechSubmissionSlot[]>([])
const speechSamples = ref<WeddingDayPlanTplDto[]>([])
const activeRole = ref<WeddingSpeechRole>('groom_vow')
const form = reactive({
    speaker_name: '',
    content_text: '',
    image_urls: [] as string[]
})
const savingSpeech = ref(false)
const uploading = ref(false)

const keeperOpen = ref(false)
const keeperSaving = ref(false)
const editingItem = ref<WeddingMaterialPropDto | null>(null)
const keeperForm = reactive({
    keeper_name: '',
    keeper_mobile: '',
    remark: ''
})

const sampleOpen = ref(false)

const materialFilters = MATERIAL_FILTERS

const totalCount = computed(() => Number(summary.value.total || 0))
const readyCount = computed(() => Number(summary.value.ready_count || 0))
const criticalCount = computed(() => Number(summary.value.critical_count || 0))
const criticalBoundCount = computed(() => Number(summary.value.critical_keeper_bound_count || 0))
const readyPercent = computed(() => {
    if (totalCount.value <= 0) return 0
    return Math.round((readyCount.value / totalCount.value) * 100)
})

const filteredMaterials = computed(() => {
    if (filterKey.value === 'critical') {
        return materials.value.filter((item) => item.is_critical_prop === 1)
    }
    if (filterKey.value === 'todo') {
        return materials.value.filter((item) => item.prepare_status !== 'ready')
    }
    return materials.value
})

const submittedCount = computed(() => speeches.value.filter((item) => item.submitted).length)
const activeSlot = computed(
    () => speeches.value.find((item) => item.speech_role === activeRole.value) || null
)
const activeRoleLabel = computed(
    () =>
        activeSlot.value?.role_label ||
        WEDDING_SPEECH_ROLE_LABEL[activeRole.value] ||
        '致辞'
)

const sortedSamples = computed(() => {
    const list = [...speechSamples.value]
    return list.sort((a, b) => {
        const aMatch = sampleRole(a) === activeRole.value ? 1 : 0
        const bMatch = sampleRole(b) === activeRole.value ? 1 : 0
        return bMatch - aMatch
    })
})

function authParams() {
    const payload: { token?: string; order_id?: number } = {}
    if (token.value) payload.token = token.value
    if (orderId.value) payload.order_id = orderId.value
    return payload
}

function imgUrl(url?: string) {
    if (!url) return ''
    if (/^https?:/.test(url)) return url
    const domain = (uni.getStorageSync('domain') as string) || ''
    return domain ? `${domain}${url}` : url
}

function handoverLabel(status: WeddingPropHandoverStatus | string) {
    return (
        WEDDING_PROP_HANDOVER_LABEL[status as WeddingPropHandoverStatus] || '保管人持有'
    )
}

function applyMaterials(result: WeddingMaterialsResult) {
    materials.value = result?.lists || []
    summary.value = result?.summary || summary.value
}

function selectRole(slot: WeddingSpeechSubmissionSlot) {
    activeRole.value = slot.speech_role
    form.speaker_name = slot.speaker_name || ''
    form.content_text = slot.content_text || ''
    form.image_urls = [...(slot.image_urls || [])]
}

async function load() {
    loading.value = true
    errorText.value = ''
    try {
        const result = await getWeddingMaterialsAndSpeeches(authParams())
        applyMaterials(result.materials)
        speeches.value = result.speeches?.submissions || []
        speechSamples.value = result.speeches?.speech_samples || []
        const first = activeSlot.value || speeches.value[0]
        if (first) selectRole(first)
        loaded.value = true
    } catch (err: any) {
        errorText.value = String(err?.message || '加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

async function togglePrepare(item: WeddingMaterialPropDto) {
    if (togglingId.value) return
    togglingId.value = item.id
    const next: WeddingMaterialPrepareStatus =
        item.prepare_status === 'ready' ? 'todo' : 'ready'
    try {
        const result = await coupleUpdateWeddingMaterial({
            ...authParams(),
            item_id: item.id,
            prepare_status: next
        })
        applyMaterials(result.materials)
    } catch (err: any) {
        toast.error(err?.message || '更新失败，请重试')
    } finally {
        togglingId.value = 0
    }
}

function openKeeper(item: WeddingMaterialPropDto) {
    editingItem.value = item
    keeperForm.keeper_name = item.keeper_name || ''
    keeperForm.keeper_mobile = item.keeper_mobile || ''
    keeperForm.remark = item.remark || ''
    keeperOpen.value = true
}

function closeKeeper() {
    if (keeperSaving.value) return
    keeperOpen.value = false
}

async function saveKeeper() {
    if (!editingItem.value || keeperSaving.value) return
    const name = keeperForm.keeper_name.trim()
    const mobile = keeperForm.keeper_mobile.trim()
    if (!name) {
        toast.info('请填写保管人姓名')
        return
    }
    if (mobile && !/^1\d{10}$/.test(mobile)) {
        toast.info('请填写正确的手机号')
        return
    }
    keeperSaving.value = true
    try {
        const result = await coupleUpdateWeddingMaterial({
            ...authParams(),
            item_id: editingItem.value.id,
            keeper_name: name,
            keeper_mobile: mobile,
            remark: keeperForm.remark.trim()
        })
        applyMaterials(result.materials)
        keeperOpen.value = false
        toast.success('保管人已更新')
    } catch (err: any) {
        toast.error(err?.message || '保存失败，请重试')
    } finally {
        keeperSaving.value = false
    }
}

function sampleContent(sample: WeddingDayPlanTplDto) {
    return (sample.content || {}) as { content_text?: string; speech_role?: WeddingSpeechRole }
}

function sampleRole(sample: WeddingDayPlanTplDto): WeddingSpeechRole | '' {
    return sampleContent(sample).speech_role || ''
}

function sampleRoleLabel(sample: WeddingDayPlanTplDto) {
    const role = sampleRole(sample)
    return role ? WEDDING_SPEECH_ROLE_LABEL[role] || '' : ''
}

function samplePreview(sample: WeddingDayPlanTplDto) {
    const text = String(sampleContent(sample).content_text || '').trim()
    return text.length > 64 ? `${text.slice(0, 64)}…` : text || '点击填入这段范本'
}

function applySample(sample: WeddingDayPlanTplDto) {
    form.content_text = String(sampleContent(sample).content_text || '')
    sampleOpen.value = false
    toast.success('范本已填入，可继续修改')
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
            const up: any = await uploadImage(path)
            const url = String(up?.url || up?.uri || up?.path || '').trim()
            if (url) form.image_urls.push(url)
        }
        if (form.image_urls.length > 6) form.image_urls = form.image_urls.slice(0, 6)
    } catch (err: any) {
        toast.error(err?.message || '图片上传失败，请重试')
    } finally {
        uploading.value = false
    }
}

function removePhoto(index: number) {
    form.image_urls.splice(index, 1)
}

function previewPhoto(index: number) {
    const urls = form.image_urls.map((url) => imgUrl(url))
    uni.previewImage({ urls, current: urls[index] })
}

async function submitSpeech() {
    if (savingSpeech.value) return
    const content = form.content_text.trim()
    if (!content && !form.image_urls.length) {
        toast.info('请先写下致辞或上传手写稿')
        return
    }
    savingSpeech.value = true
    try {
        const result = await saveWeddingSpeech({
            ...authParams(),
            speech_role: activeRole.value,
            speaker_name: form.speaker_name.trim(),
            content_text: content,
            image_urls: [...form.image_urls]
        })
        speeches.value = result.speeches?.submissions || speeches.value
        const slot = activeSlot.value
        if (slot) {
            form.speaker_name = slot.speaker_name || form.speaker_name
            form.content_text = slot.content_text || form.content_text
            form.image_urls = [...(slot.image_urls || [])]
        }
        toast.success('提报已保存')
    } catch (err: any) {
        toast.error(err?.message || '保存失败，请重试')
    } finally {
        savingSpeech.value = false
    }
}

onLoad((options: any) => {
    token.value = String(options?.token || '').trim()
    orderId.value = Number(options?.order_id || 0)
    if (String(options?.tab || '') === 'speech') activeTab.value = 'speech'
    if (!token.value && !orderId.value) {
        errorText.value = '缺少访问凭证，请从备婚空间或分享链接进入'
        loading.value = false
        return
    }
    load()
})
</script>

<style lang="scss" scoped>
.page {
    padding: var(--sp-3) var(--page-gutter) var(--sp-7);
}

/* ========== 状态 ========== */
.state {
    &--center {
        display: flex;
        flex-direction: column;
        align-items: center;
        padding-top: 180rpx;
    }

    &__sk {
        border-radius: var(--r-md);
        background: var(--c-surface-2);

        &--hero {
            height: 200rpx;
        }

        &--row {
            height: 72rpx;
            margin-top: var(--sp-3);
        }

        &--block {
            height: 300rpx;
            margin-top: var(--sp-3);
        }
    }

    &__title {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__desc {
        margin-top: var(--sp-2);
        padding: 0 var(--sp-5);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
        text-align: center;
    }

    &__btn {
        margin-top: var(--sp-4);
        padding: 18rpx 56rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        color: var(--c-ink-inverse);
        font-size: var(--fs-xs);
    }
}

/* ========== 两段切换 ========== */
.seg {
    display: flex;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface-2);

    &__i {
        flex: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10rpx;
        height: 72rpx;
        border-radius: var(--r-pill);
        transition: background var(--dur-base) var(--ease-out);

        &.is-active {
            background: var(--c-surface);
            box-shadow: var(--shadow-card);
        }
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-2);
    }

    &__i.is-active &__text {
        color: var(--c-ink);
        font-weight: var(--fw-semibold);
    }

    &__badge {
        font-family: var(--font-serif);
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }

    &__i.is-active &__badge {
        color: var(--c-brand-text);
    }
}

/* ========== 物资进度 ========== */
.overview {
    margin-top: var(--sp-3);
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: linear-gradient(150deg, var(--c-dark-1) 0%, var(--c-dark-2) 100%);
    box-shadow: var(--shadow-card);

    &__top {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
    }

    &__eyebrow {
        font-family: var(--font-serif);
        font-size: var(--fs-18);
        letter-spacing: 0.2em;
        color: var(--c-brand-soft);
    }

    &__num {
        display: flex;
        align-items: baseline;
        gap: 6rpx;
    }

    &__main {
        font-family: var(--font-serif);
        font-size: var(--fs-52);
        color: var(--c-on-dark);
    }

    &__unit {
        font-size: var(--fs-xs);
        color: var(--c-on-dark-2);
    }

    &__foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
        margin-top: var(--sp-3);
    }

    &__stat {
        font-size: var(--fs-19);
        color: var(--c-on-dark-2);

        &--gold {
            color: var(--c-brand-soft);
            text-align: right;
        }
    }
}

.bar {
    height: 8rpx;
    margin-top: var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-on-dark-fill-3);
    overflow: hidden;

    &__fill {
        height: 100%;
        border-radius: var(--r-pill);
        background: var(--c-brand);
        transition: width var(--dur-base) var(--ease-out);
    }
}

/* ========== 筛选胶囊 ========== */
.pills {
    display: flex;
    gap: var(--sp-2);
    margin-top: var(--sp-3);
}

.pill {
    padding: 12rpx 28rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);

    &__text {
        font-size: var(--fs-20);
        color: var(--c-ink-2);
    }

    &.is-active {
        border-color: var(--c-primary-border);
        background: var(--c-brand-bg);
    }

    &.is-active &__text {
        color: var(--c-brand-text);
        font-weight: var(--fw-medium);
    }
}

/* ========== 物资卡片 ========== */
.mat {
    margin-top: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);
    overflow: hidden;

    &.is-critical {
        border-color: var(--c-warning-border);
    }

    &__main {
        display: flex;
        gap: var(--sp-3);
        padding: var(--sp-4);
    }

    &__body {
        flex: 1;
        min-width: 0;
    }

    &__title-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 12rpx;
    }

    &__name {
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &.is-ready &__name {
        color: var(--c-ink-3);
        text-decoration: line-through;
    }

    &__tag {
        padding: 4rpx 12rpx;
        border-radius: var(--r-xs);
        background: linear-gradient(120deg, var(--c-brand-bg), var(--c-warning-bg));
        border: 1rpx solid var(--c-warning-border);
        font-size: var(--fs-17);
        color: var(--c-warning);
    }

    &__meta {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 14rpx;
        margin-top: 10rpx;
    }

    &__qty {
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }

    &__handover {
        padding: 4rpx 12rpx;
        border-radius: var(--r-xs);
        font-size: var(--fs-17);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);

        &.is-director_received {
            background: var(--c-warning-bg);
            color: var(--c-warning);
        }

        &.is-returned {
            background: var(--c-success-bg);
            color: var(--c-success);
        }
    }

    &__keeper {
        display: flex;
        align-items: center;
        gap: 8rpx;
        margin-top: 12rpx;
    }

    &__keeper-ic {
        flex: none;
        color: var(--c-brand-text);
    }

    &__keeper-text {
        font-size: var(--fs-20);
        color: var(--c-ink-2);
    }

    &__remark {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-19);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }

    &__actions {
        display: flex;
        justify-content: flex-end;
        padding: 0 var(--sp-4) var(--sp-3);
    }

    &__bind {
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        padding: 10rpx 22rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__bind-text {
        font-size: var(--fs-19);
    }
}

.check {
    flex: none;
    width: 44rpx;
    height: 44rpx;
    margin-top: 2rpx;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-line-strong);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--c-ink-inverse);
    transition: background var(--dur-fast) var(--ease-out);

    &.is-on {
        border-color: var(--c-brand);
        background: var(--c-brand);
        color: var(--c-on-brand);
    }
}

/* ========== 致辞角色 ========== */
.roles {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
    margin-top: var(--sp-3);
}

.role {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 14rpx 26rpx;
    border-radius: var(--r-pill);
    background: var(--c-surface);
    border: 1rpx solid var(--c-line);

    &__text {
        font-size: var(--fs-20);
        color: var(--c-ink-2);
    }

    &__check {
        color: var(--c-success);
    }

    &.is-active {
        border-color: var(--c-primary-border);
        background: var(--c-brand-bg);
    }

    &.is-active &__text {
        color: var(--c-brand-text);
        font-weight: var(--fw-medium);
    }
}

/* ========== 编辑区 ========== */
.editor {
    margin-top: var(--sp-3);
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-surface);
    border: 1rpx solid var(--c-card-border);
    box-shadow: var(--shadow-card);

    &__head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: var(--sp-2);
        padding-bottom: var(--sp-3);
        border-bottom: 1rpx solid var(--c-line);
    }

    &__titles {
        flex: 1;
        min-width: 0;
    }

    &__title {
        display: block;
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__sub {
        display: block;
        margin-top: 6rpx;
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }

    &__sample {
        flex: none;
        display: inline-flex;
        align-items: center;
        gap: 6rpx;
        padding: 10rpx 20rpx;
        border-radius: var(--r-pill);
        border: 1rpx solid var(--c-primary-border);
        background: var(--c-brand-bg);
        color: var(--c-brand-text);
    }

    &__sample-text {
        font-size: var(--fs-19);
    }
}

.field {
    margin-top: var(--sp-3);

    &--sheet {
        margin-top: var(--sp-2);
    }

    &__head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
    }

    &__label {
        display: block;
        font-size: var(--fs-20);
        color: var(--c-ink-2);
    }

    &__count {
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }

    &__input {
        margin-top: 10rpx;
        height: 84rpx;
        padding: 0 var(--sp-3);
        border-radius: var(--r-sm);
        background: var(--c-bg);
        border: 1rpx solid var(--c-line);
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &__textarea {
        width: 100%;
        box-sizing: border-box;
        min-height: 280rpx;
        margin-top: 10rpx;
        padding: var(--sp-3);
        border-radius: var(--r-sm);
        background: var(--c-bg);
        border: 1rpx solid var(--c-line);
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink);

        &--short {
            min-height: 120rpx;
        }
    }

    &__ph {
        color: var(--c-ink-3);
    }

    &__hint {
        display: block;
        margin-top: 10rpx;
        font-size: var(--fs-18);
        color: var(--c-ink-3);
    }
}

/* ========== 手写稿照片 ========== */
.photos {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
    margin-top: 12rpx;
}

.photo {
    position: relative;
    width: 150rpx;
    height: 150rpx;
    border-radius: var(--r-sm);
    overflow: visible;

    &__img {
        width: 100%;
        height: 100%;
        border-radius: var(--r-sm);
        background: var(--c-surface-2);
    }

    &__del {
        position: absolute;
        top: -10rpx;
        right: -10rpx;
        width: 40rpx;
        height: 40rpx;
        border-radius: var(--r-pill);
        background: var(--c-ink);
        color: var(--c-ink-inverse);
        display: flex;
        align-items: center;
        justify-content: center;
    }

    &--add {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 8rpx;
        border: 1rpx dashed var(--c-line-strong);
        background: var(--c-bg);
        color: var(--c-ink-3);
    }

    &__add-text {
        font-size: var(--fs-18);
    }
}

/* ========== 保存按钮 ========== */
.save {
    margin-top: var(--sp-4);
    height: 92rpx;
    border-radius: var(--r-pill);
    background: var(--c-ink);
    display: flex;
    align-items: center;
    justify-content: center;

    &.is-busy {
        opacity: 0.6;
    }

    &__text {
        font-size: var(--fs-xs);
        color: var(--c-ink-inverse);
        letter-spacing: 0.06em;
    }

    &--sheet {
        margin-top: var(--sp-4);
    }
}

/* ========== 空态 ========== */
.empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 110rpx 0;

    &__ic {
        color: var(--c-line-strong);
    }

    &__title {
        margin-top: var(--sp-2);
        font-size: var(--fs-md);
        color: var(--c-ink);
    }

    &__desc {
        margin-top: 8rpx;
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }
}

/* ========== 弹层 ========== */
.mask {
    position: fixed;
    inset: 0;
    z-index: 120;
    background: var(--c-mask);
    display: flex;
    align-items: flex-end;
}

.sheet {
    width: 100%;
    box-sizing: border-box;
    max-height: 82vh;
    padding: var(--sp-4) var(--page-gutter);
    padding-bottom: calc(var(--sp-5) + var(--safe-bottom));
    border-radius: var(--r-48) var(--r-48) 0 0;
    background: var(--c-surface);

    &--sample {
        display: flex;
        flex-direction: column;
    }

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    &__title {
        font-size: var(--fs-lg);
        font-weight: var(--fw-semibold);
        color: var(--c-ink);
    }

    &__close {
        width: 56rpx;
        height: 56rpx;
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--c-ink-3);
    }

    &__item {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-xs);
        color: var(--c-brand-text);
    }

    &__hint {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-19);
        color: var(--c-ink-3);
    }
}

.samples {
    max-height: 46vh;
    margin-top: var(--sp-3);

    &__empty {
        padding: var(--sp-6) 0;
        text-align: center;
        font-size: var(--fs-20);
        color: var(--c-ink-3);
    }
}

.sample {
    padding: var(--sp-3);
    margin-bottom: var(--sp-2);
    border-radius: var(--r-sm);
    background: var(--c-bg);
    border: 1rpx solid var(--c-line);

    &__head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--sp-2);
    }

    &__title {
        flex: 1;
        min-width: 0;
        font-size: var(--fs-xs);
        color: var(--c-ink);
    }

    &__role {
        flex: none;
        font-size: var(--fs-18);
        color: var(--c-brand-text);
    }

    &__preview {
        display: block;
        margin-top: 8rpx;
        font-size: var(--fs-19);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}
</style>
