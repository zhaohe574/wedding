<template>
    <view class="share-sheet-root">
        <!-- 离屏 Canvas 导出组件：常驻挂载，不进入可视布局 -->
        <schedule-list-canvas ref="canvasRef" />

        <snap-sheet
            :model-value="modelValue"
            title="分享档期图"
            initial-snap="full"
            :has-foot="true"
            @update:model-value="onSheetVisible"
        >
            <!-- 1. 模式分段胶囊 -->
            <view class="block">
                <text class="block__title">分享模式</text>
                <view class="mode-list">
                    <view
                        v-for="item in MODES"
                        :key="item.value"
                        class="mode-card"
                        :class="{ 'is-active': mode === item.value }"
                        hover-class="is-pressed"
                        @tap="mode = item.value"
                    >
                        <text class="mode-card__title">{{ item.title }}</text>
                        <text class="mode-card__sub">{{ item.sub }}</text>
                    </view>
                </view>
            </view>

            <!-- 2. 导出范围 -->
            <view class="block">
                <text class="block__title">导出范围</text>
                <view class="range-pills">
                    <view
                        v-for="item in RANGE_PRESETS"
                        :key="item.value"
                        class="range-pill"
                        :class="{ 'is-active': rangePreset === item.value }"
                        hover-class="is-pressed"
                        @tap="selectRangePreset(item.value)"
                    >
                        <text class="range-pill__text">{{ item.label }}</text>
                    </view>
                </view>

                <view v-if="monthOptions.length" class="month-chips">
                    <view
                        v-for="item in monthOptions"
                        :key="item.month"
                        class="month-chip"
                        :class="{ 'is-active': selectedMonths.includes(item.month) }"
                        hover-class="is-pressed"
                        @tap="toggleMonth(item.month)"
                    >
                        <text class="month-chip__text">{{ item.label }}</text>
                    </view>
                </view>
                <text class="summary-line">
                    已选 {{ filteredResult.activeMonths }} 个月 · 共 {{ filteredResult.totalCount }} 条档期
                </text>
            </view>

            <!-- 3. 展示字段开关 -->
            <view class="block">
                <text class="block__title">展示字段</text>
                <view v-if="mode === 'external'" class="switch-row">
                    <view class="switch-row__main">
                        <text class="switch-row__label">显示联系电话</text>
                        <text class="switch-row__desc">开启后在底部展示 3-4-4 分组手机号</text>
                    </view>
                    <elastic-switch v-model="showMobile" aria-label="显示联系电话" />
                </view>
                <template v-else>
                    <view class="switch-row">
                        <view class="switch-row__main">
                            <text class="switch-row__label">显示场地与套餐</text>
                            <text class="switch-row__desc">中列展示场地地址或套餐标题</text>
                        </view>
                        <elastic-switch v-model="showVenue" aria-label="显示场地与套餐" />
                    </view>
                    <view class="switch-row">
                        <view class="switch-row__main">
                            <text class="switch-row__label">显示客户姓名</text>
                            <text class="switch-row__desc">右列首行展示客户姓名</text>
                        </view>
                        <elastic-switch v-model="showCustomer" aria-label="显示客户姓名" />
                    </view>
                    <view class="switch-row">
                        <view class="switch-row__main">
                            <text class="switch-row__label">显示预估收入</text>
                            <text class="switch-row__desc">汇总与条目中展示预估金额</text>
                        </view>
                        <elastic-switch v-model="showIncome" aria-label="显示预估收入" />
                    </view>
                </template>
            </view>

            <!-- 4. 预览卡片 -->
            <view v-if="previewPath" class="preview-card">
                <image
                    :src="previewPath"
                    mode="widthFix"
                    class="preview-card__img"
                    @tap="openPreview"
                />
                <view class="preview-card__hint" hover-class="is-pressed" @tap="openPreview">
                    <tn-icon name="eye" :size="24" class="preview-card__icon" />
                    <text class="preview-card__hint-text">点击放大核对</text>
                </view>
            </view>

            <!-- 5. 底部操作栏 -->
            <template #foot>
                <view v-if="!previewPath" class="foot-single">
                    <base-button
                        text="生成档期图"
                        variant="ink"
                        size="lg"
                        block
                        :loading="generating"
                        :disabled="generating || filteredResult.totalCount === 0"
                        @click="handleGenerate"
                    />
                </view>
                <view v-else class="foot-dual">
                    <view class="foot-dual__btn">
                        <base-button
                            text="保存到相册"
                            variant="ghost"
                            size="lg"
                            block
                            :disabled="saving"
                            @click="handleSaveAlbum"
                        />
                    </view>
                    <view class="foot-dual__btn">
                        <base-button
                            text="转发给好友"
                            variant="ink"
                            size="lg"
                            block
                            @click="handleForward"
                        />
                    </view>
                </view>
            </template>
        </snap-sheet>
    </view>
</template>

<script setup lang="ts">
/**
 * 服务人员档期分享配置抽屉。
 *
 * 双模式（对外查档版 / 内部明细版）、范围与多月选择、字段开关、先预览再转发/存相册。
 * 任一配置变化立即清空预览，避免误发旧配置截图。
 */
import { computed, ref, watch } from 'vue'
import { getStaffBusinessCard, type StaffScheduleYearMonthGroup, type StaffScheduleYearStaffInfo } from '@/api/staff'
import { toast } from '@/composables/useToast'
import SnapSheet from '@/components/snap-sheet/snap-sheet.vue'
import ElasticSwitch from '@/components/elastic-switch/elastic-switch.vue'
import BaseButton from '@/components/base-button/base-button.vue'
import ScheduleListCanvas from '../schedule-list-canvas/schedule-list-canvas.vue'
import { filterYearMonths } from '../../pages/schedule/schedule-state'
import type { ScheduleShareMode } from '../schedule-list-canvas/painter'

const props = withDefaults(
    defineProps<{
        modelValue: boolean
        year: number
        today: string
        staff: StaffScheduleYearStaffInfo | null
        months: StaffScheduleYearMonthGroup[]
        defaultShowIncome?: boolean
    }>(),
    {
        defaultShowIncome: false
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
}>()

const MODES: Array<{ value: ScheduleShareMode; title: string; sub: string }> = [
    { value: 'external', title: '对外查档版', sub: '隐藏客户与金额 · 附预约码' },
    { value: 'internal', title: '内部明细版', sub: '含场地客户 · 适合自用/团队' }
]

const RANGE_PRESETS: Array<{ value: 'upcoming' | 'all'; label: string }> = [
    { value: 'upcoming', label: '仅未来档期' },
    { value: 'all', label: '全年档期' }
]

const canvasRef = ref<InstanceType<typeof ScheduleListCanvas> | null>(null)

const mode = ref<ScheduleShareMode>('external')
const rangePreset = ref<'upcoming' | 'all'>('upcoming')
const selectedMonths = ref<number[]>([])
const showMobile = ref(true)
const showVenue = ref(true)
const showCustomer = ref(true)
const showIncome = ref(false)

const previewPath = ref('')
const generating = ref(false)
const saving = ref(false)

/** 懒加载的小程序码地址（复用同一 Promise 防竞态，失败静默降级） */
const qrcodeUrl = ref('')
let qrPromise: Promise<void> | null = null

const monthsList = computed(() =>
    Array.isArray(props.months) ? props.months.filter(Boolean) : []
)

const scopedMonthsList = computed(() =>
    filterYearMonths(monthsList.value, {
        today: String(props.today || ''),
        scope: rangePreset.value === 'upcoming' ? 'upcoming' : 'all',
        bizScope: 'all'
    }).months
)

const monthOptions = computed(() =>
    scopedMonthsList.value.map((group) => ({
        month: Number(group.month),
        label: group.label || `${Number(group.month)}月`
    }))
)

const allMonthSignature = computed(() =>
    monthsList.value.map((group) => Number(group.month)).join(',')
)

const hasFuture = computed(() =>
    monthsList.value.some((group) =>
        (Array.isArray(group.items) ? group.items : []).some(
            (item) => String(item.service_date || '') >= String(props.today || '')
        )
    )
)

function selectRangePreset(preset: 'upcoming' | 'all'): void {
    rangePreset.value = preset
    selectedMonths.value = filterYearMonths(monthsList.value, {
        today: String(props.today || ''),
        scope: preset,
        bizScope: 'all'
    }).months.map((m) => Number(m.month))
}

function syncDefaults(): void {
    selectRangePreset(hasFuture.value ? 'upcoming' : 'all')
}

syncDefaults()

watch(allMonthSignature, () => {
    syncDefaults()
    previewPath.value = ''
})

watch(
    () => props.defaultShowIncome,
    (value) => {
        showIncome.value = Boolean(value)
    },
    { immediate: true }
)

const filteredResult = computed(() =>
    filterYearMonths(monthsList.value, {
        today: String(props.today || ''),
        scope: rangePreset.value === 'upcoming' ? 'upcoming' : 'all',
        bizScope: 'all',
        selectedMonths: selectedMonths.value
    })
)

const rangeLabel = computed(() => {
    const scopeLabel = rangePreset.value === 'upcoming' ? '未来档期' : '全年档期'
    const totalMonths = monthOptions.value.length
    if (totalMonths > 0 && selectedMonths.value.length < totalMonths) {
        return `${scopeLabel} · 已选 ${selectedMonths.value.length} 个月`
    }
    return `${Number(props.year) || 0}年 ${scopeLabel}`
})

function formatGeneratedAt(): string {
    const d = new Date()
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(
        d.getHours()
    )}:${pad(d.getMinutes())}`
}

function toggleMonth(month: number): void {
    const set = new Set(selectedMonths.value)
    if (set.has(month)) set.delete(month)
    else set.add(month)
    selectedMonths.value = Array.from(set).sort((a, b) => a - b)
}

// 任一配置变化立即清空预览，防止误发旧配置截图
watch(
    [
        mode,
        rangePreset,
        selectedMonths,
        showMobile,
        showVenue,
        showCustomer,
        showIncome,
        () => props.year
    ],
    () => {
        if (previewPath.value) previewPath.value = ''
    },
    { deep: true }
)

function ensureQrcode(): Promise<void> {
    if (qrPromise) return qrPromise
    qrPromise = (async () => {
        try {
            const card = await getStaffBusinessCard()
            qrcodeUrl.value = String(card?.qrcode_image_url || '').trim()
        } catch {
            qrcodeUrl.value = ''
        }
    })()
    return qrPromise
}

watch(
    () => props.modelValue,
    (visible) => {
        if (visible) void ensureQrcode()
    }
)

watch(mode, (value) => {
    if (value === 'external' && props.modelValue) void ensureQrcode()
})

function onSheetVisible(value: boolean): void {
    emit('update:modelValue', value)
}

function openPreview(): void {
    if (!previewPath.value) return
    uni.previewImage({ urls: [previewPath.value], current: previewPath.value })
}

async function handleGenerate(): Promise<void> {
    if (generating.value) return
    if (filteredResult.value.totalCount === 0) {
        toast.warning('所选范围内暂无可导出的档期')
        return
    }
    if (!props.staff) {
        toast.error('人员信息尚未加载完成')
        return
    }
    if (!canvasRef.value) {
        toast.error('画布尚未就绪，请稍后重试')
        return
    }

    generating.value = true
    try {
        if (mode.value === 'external') {
            await ensureQrcode()
        }
        const path = await canvasRef.value.exportImage({
            mode: mode.value,
            year: Number(props.year) || 0,
            rangeLabel: rangeLabel.value,
            generatedAt: formatGeneratedAt(),
            staff: props.staff,
            months: filteredResult.value.months,
            totalCount: filteredResult.value.totalCount,
            totalIncome: filteredResult.value.totalIncome,
            showMobile: showMobile.value,
            showVenue: showVenue.value,
            showCustomer: showCustomer.value,
            showIncome: showIncome.value,
            qrcodeUrl: qrcodeUrl.value
        })
        if (!path) {
            throw new Error('生成档期图失败')
        }
        previewPath.value = path
    } catch (e: any) {
        toast.error(String(e?.message || '生成档期图失败'))
    } finally {
        generating.value = false
    }
}

function saveToAlbumWithAuth(filePath: string): Promise<void> {
    return new Promise((resolve, reject) => {
        uni.saveImageToPhotosAlbum({
            filePath,
            success: () => resolve(),
            fail: (err) => {
                const msg = String(err?.errMsg || '')
                if (msg.includes('auth deny') || msg.includes('authorize')) {
                    uni.showModal({
                        title: '需要相册权限',
                        content: '请在设置中允许保存图片到相册后重试',
                        confirmText: '去设置',
                        cancelText: '取消',
                        success: (modalRes) => {
                            if (modalRes.confirm) {
                                uni.openSetting({})
                            }
                        }
                    })
                    reject(new Error('未授予相册保存权限'))
                    return
                }
                reject(new Error('保存相册失败，可点击预览长按保存'))
            }
        })
    })
}

async function handleSaveAlbum(): Promise<void> {
    if (saving.value || !previewPath.value) return
    const path = previewPath.value
    saving.value = true
    try {
        await saveToAlbumWithAuth(path)
        toast.success('档期图已保存到相册')
    } catch (albumErr: any) {
        toast.warning(String(albumErr?.message || '保存失败，可点击预览长按保存'))
        uni.previewImage({ urls: [path], current: path })
    } finally {
        saving.value = false
    }
}

function fallbackForward(path: string): void {
    uni.previewImage({ urls: [path], current: path })
    toast.info('已打开预览，长按即可转发或保存')
}

function handleForward(): void {
    const path = previewPath.value
    if (!path) return
    // #ifdef MP-WEIXIN
    try {
        const wxApi = (globalThis as any).wx
        if (wxApi && typeof wxApi.showShareImageMenu === 'function') {
            wxApi.showShareImageMenu({
                path,
                fail: () => fallbackForward(path)
            })
            return
        }
    } catch {
        // 走下方降级预览
    }
    // #endif
    fallbackForward(path)
}
</script>

<style lang="scss" scoped>
.share-sheet-root {
    width: 0;
    height: 0;
}

.block {
    & + & {
        margin-top: var(--sp-4);
    }

    &__title {
        display: block;
        margin-bottom: var(--sp-2);
        font-size: var(--fs-xs);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-ink-2);
    }
}

.mode-list {
    display: flex;
    gap: var(--sp-2);
}

.mode-card {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;
    transition:
        background-color var(--dur-fast) var(--ease-out),
        border-color var(--dur-fast) var(--ease-out);

    &.is-active {
        border-color: var(--c-active-border);
        background: var(--c-brand-bg);
    }

    &.is-pressed {
        transform: scale(0.99);
    }

    &__title {
        font-size: var(--fs-md);
        font-weight: var(--fw-semibold);
        line-height: var(--lh-tight);
        color: var(--c-ink);
    }

    &__sub {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.range-pills {
    display: flex;
    gap: var(--sp-2);
}

.range-pill {
    flex: 1;
    min-height: 76rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: var(--r-pill);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;

    &.is-active {
        border-color: var(--c-active-border);
        background: var(--c-active-bg);
    }

    &.is-pressed {
        transform: scale(0.99);
    }

    &__text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink);
    }

    &.is-active &__text {
        color: var(--c-active-fg);
        font-weight: var(--fw-semibold);
    }
}

.month-chips {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
    margin-top: var(--sp-3);
}

.month-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 96rpx;
    min-height: 68rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-sizing: border-box;

    &.is-active {
        border-color: var(--c-primary-border);
        background: var(--c-brand-bg);
    }

    &.is-pressed {
        transform: scale(0.98);
    }

    &__text {
        font-size: var(--fs-xs);
        font-weight: var(--fw-medium);
        color: var(--c-ink-2);
    }

    &.is-active &__text {
        color: var(--c-brand-text);
        font-weight: var(--fw-semibold);
    }
}

.summary-line {
    display: block;
    margin-top: var(--sp-2);
    font-size: var(--fs-xs);
    line-height: var(--lh-body);
    color: var(--c-ink-3);
}

.switch-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
    padding: var(--sp-2) 0;
    border-bottom: 1rpx solid var(--c-line);

    &:last-child {
        border-bottom: none;
    }

    &__main {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 4rpx;
    }

    &__label {
        font-size: var(--fs-md);
        font-weight: var(--fw-medium);
        line-height: var(--lh-tight);
        color: var(--c-ink);
    }

    &__desc {
        font-size: var(--fs-xs);
        line-height: var(--lh-body);
        color: var(--c-ink-3);
    }
}

.preview-card {
    margin-top: var(--sp-4);
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    border: 1rpx solid var(--c-line);
    background: var(--c-surface);
    box-shadow: var(--shadow-card);

    &__img {
        display: block;
        width: 100%;
        border-radius: var(--r-md);
        overflow: hidden;
    }

    &__hint {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: var(--sp-1);
        margin-top: var(--sp-2);
        min-height: 56rpx;
        color: var(--c-ink-3);
    }

    &__icon {
        color: var(--c-ink-3);
    }

    &__hint-text {
        font-size: var(--fs-xs);
        color: var(--c-ink-3);
    }
}

.foot-single {
    width: 100%;
}

.foot-dual {
    display: flex;
    gap: var(--sp-2);

    &__btn {
        flex: 1;
        min-width: 0;
    }
}
</style>
