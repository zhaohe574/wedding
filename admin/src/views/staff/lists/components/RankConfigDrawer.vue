<template>
    <el-drawer
        v-model="visible"
        title="推荐排序设置"
        :size="drawerSize"
        destroy-on-close
        class="rank-config-drawer"
    >
        <el-tabs v-model="activeTab" class="rank-config">
            <el-tab-pane label="排序策略" name="config">
                <div class="rank-config__section">
                    <div class="rank-config__label">策略预设</div>
                    <div class="rank-preset-list">
                        <button
                            v-for="item in presetList"
                            :key="item.value"
                            type="button"
                            class="rank-preset"
                            :class="{ 'is-active': form.preset === item.value }"
                            :aria-pressed="form.preset === item.value"
                            @click="form.preset = item.value"
                        >
                            <span class="rank-preset__name">{{ item.label }}</span>
                            <span class="rank-preset__weights">{{ presetWeightText(item.weights) }}</span>
                        </button>
                    </div>
                </div>

                <div class="rank-config__section">
                    <div class="rank-config__row">
                        <div class="rank-config__label">同梯队公平轮换</div>
                        <el-switch
                            v-model="form.rotation_enabled"
                            :active-value="1"
                            :inactive-value="0"
                        />
                    </div>
                    <div v-if="form.rotation_enabled === 1" class="rank-config__row rank-config__row--sub">
                        <div class="rank-config__field">
                            <span class="rank-config__field-label">轮换周期</span>
                            <el-select v-model="form.rotation_window_hours" class="w-[130px]">
                                <el-option
                                    v-for="hours in windowOptions"
                                    :key="hours"
                                    :label="`${hours} 小时`"
                                    :value="hours"
                                />
                            </el-select>
                        </div>
                        <div class="rank-config__field">
                            <span class="rank-config__field-label">分桶跨度</span>
                            <el-input-number
                                v-model="form.rotation_bucket_size"
                                :min="1"
                                :max="20"
                                class="w-[130px]"
                            />
                        </div>
                    </div>
                </div>

                <div class="rank-config__section">
                    <div class="rank-config__label">推荐高权加分</div>
                    <el-slider v-model="form.recommend_bonus" show-input :min="0" :max="40" />
                </div>

                <div class="rank-config__section">
                    <div class="rank-config__label">高报价加分上限</div>
                    <el-slider v-model="form.price_bonus_cap" show-input :min="0" :max="20" />
                </div>

                <div class="rank-config__section">
                    <div class="rank-config__label">人工排序加分上限</div>
                    <el-slider v-model="form.manual_sort_cap" show-input :min="0" :max="30" />
                </div>

                <div class="rank-config__section">
                    <div class="rank-config__row">
                        <div class="rank-config__label">新人 30 天冷启动</div>
                        <el-switch
                            v-model="form.newcomer_boost_enabled"
                            :active-value="1"
                            :inactive-value="0"
                        />
                    </div>
                </div>

                <div class="rank-config__actions">
                    <el-button @click="handlePreview">试算榜单</el-button>
                    <el-button
                        v-perms="['ops.staff/saveRankConfig']"
                        type="primary"
                        :loading="saving"
                        @click="handleSave"
                    >
                        保存策略
                    </el-button>
                </div>
            </el-tab-pane>

            <el-tab-pane label="榜单预览" name="preview" lazy>
                <div class="rank-preview__filters">
                    <el-select v-model="previewQuery.category_id" placeholder="全部" class="w-[150px]">
                        <el-option label="全部" :value="0" />
                        <el-option
                            v-for="item in categories"
                            :key="item.id"
                            :label="item.name"
                            :value="item.id"
                        />
                    </el-select>
                    <el-date-picker
                        v-model="previewQuery.date"
                        type="date"
                        value-format="YYYY-MM-DD"
                        placeholder="预约日期"
                        clearable
                        class="w-[150px]"
                    />
                    <el-button type="primary" :loading="previewLoading" @click="loadPreview">
                        查询
                    </el-button>
                    <el-button :loading="previewLoading" @click="handleRefreshBatch">换一批</el-button>
                    <span class="rank-preview__seed">{{ rankSeed || '自动 seed' }}</span>
                </div>

                <el-table
                    v-loading="previewLoading"
                    :data="previewList"
                    size="small"
                    class="rank-preview__table"
                >
                    <el-table-column label="#" width="52">
                        <template #default="{ row }">
                            <span
                                class="rank-preview__rank"
                                :class="{ 'is-top3': Number(row.rank) <= 3 }"
                            >
                                {{ row.rank }}
                            </span>
                        </template>
                    </el-table-column>
                    <el-table-column label="梯队" width="110">
                        <template #default="{ row }">
                            <el-tag v-if="row.tier === 'top'" size="small" type="danger" effect="dark">
                                置顶
                            </el-tag>
                            <el-tag v-else size="small" type="info">
                                推荐池·桶{{ row.bucket ?? 0 }}
                            </el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="服务人员" min-width="170">
                        <template #default="{ row }">
                            <div class="rank-preview__staff">
                                <el-avatar :src="row.avatar" :size="28">
                                    {{ String(row.name || '人').slice(0, 1) }}
                                </el-avatar>
                                <span class="rank-preview__name">{{ row.name || '-' }}</span>
                                <span class="rank-preview__category">{{ row.category_name || '-' }}</span>
                                <el-tag
                                    v-if="Number(row.is_top) === 1"
                                    size="small"
                                    type="danger"
                                    effect="dark"
                                >
                                    置顶
                                </el-tag>
                                <el-tag
                                    v-if="Number(row.is_recommend) === 1"
                                    size="small"
                                    type="warning"
                                    effect="plain"
                                >
                                    推荐
                                </el-tag>
                            </div>
                        </template>
                    </el-table-column>
                    <el-table-column label="口碑 / 场次" width="110">
                        <template #default="{ row }">
                            <span class="rank-preview__stats">
                                {{ row.rating }} / {{ row.order_count }} 单
                            </span>
                        </template>
                    </el-table-column>
                    <el-table-column label="总分" width="70">
                        <template #default="{ row }">
                            <strong class="rank-preview__score">{{ formatScore(row.total_score) }}</strong>
                        </template>
                    </el-table-column>
                    <el-table-column label="得分拆解" min-width="220">
                        <template #default="{ row }">
                            <div class="rank-preview__breakdown">
                                <span
                                    v-for="item in breakdownItems(row)"
                                    :key="item.key"
                                    class="rank-preview__pill"
                                >
                                    {{ item.label }}{{ formatScore(item.value) }}
                                </span>
                            </div>
                        </template>
                    </el-table-column>
                </el-table>
            </el-tab-pane>
        </el-tabs>
    </el-drawer>
</template>

<script lang="ts" setup name="staffRankConfigDrawer">
import {
    staffRankConfig,
    staffRankPreview,
    staffSaveRankConfig,
    type StaffRankPreset,
    type StaffRankRotationWindowHours
} from '@/api/staff'
import feedback from '@/utils/feedback'

interface CategoryOption {
    id: number
    name: string
}

interface PresetOption {
    value: StaffRankPreset
    label: string
    weights: Record<string, number>
}

interface RankRow {
    rank: number
    id: number
    name: string
    avatar: string
    category_name: string
    is_top: number
    is_recommend: number
    tier: string
    bucket: number | null
    rating: number
    order_count: number
    total_score: number
    breakdown: Record<string, number>
}

const props = withDefaults(
    defineProps<{
        modelValue: boolean
        categories?: CategoryOption[]
    }>(),
    {
        categories: () => []
    }
)

const emit = defineEmits<{
    (e: 'update:modelValue', value: boolean): void
    (e: 'saved'): void
}>()

const visible = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit('update:modelValue', value)
})

const DEFAULT_PRESETS: PresetOption[] = [
    { value: 'balanced', label: '平衡推荐', weights: { rating: 30, order: 20, completeness: 15, authority: 15 } },
    { value: 'reputation', label: '口碑优先', weights: { rating: 45, order: 15, completeness: 10, authority: 10 } },
    { value: 'popularity', label: '热度成交优先', weights: { rating: 20, order: 35, completeness: 10, authority: 15 } },
    { value: 'manual', label: '纯人工优先', weights: { rating: 25, order: 15, completeness: 15, authority: 15 } }
]

const form = reactive({
    preset: 'balanced' as StaffRankPreset,
    rotation_enabled: 1 as 0 | 1,
    rotation_window_hours: 2 as StaffRankRotationWindowHours,
    rotation_bucket_size: 5,
    recommend_bonus: 15,
    newcomer_boost_enabled: 1 as 0 | 1,
    manual_sort_cap: 10,
    price_bonus_cap: 8
})

const activeTab = ref('config')
const presetList = ref<PresetOption[]>(DEFAULT_PRESETS)
const windowOptions = ref<number[]>([1, 2, 4, 12, 24])
const saving = ref(false)
const previewLoading = ref(false)
const previewList = ref<RankRow[]>([])
const rankSeed = ref('')
const previewQuery = reactive({
    category_id: 0,
    date: ''
})

const isMobile = ref(window.innerWidth < 900)
const drawerSize = computed(() => (isMobile.value ? '100%' : '860px'))
const onResize = () => {
    isMobile.value = window.innerWidth < 900
}

onMounted(() => window.addEventListener('resize', onResize))
onBeforeUnmount(() => window.removeEventListener('resize', onResize))

const presetWeightText = (weights: Record<string, number> = {}) =>
    [
        ['rating', '口碑'],
        ['order', '场次'],
        ['completeness', '完整'],
        ['authority', '背书']
    ]
        .map(([key, label]) => `${label}${Number(weights?.[key] || 0)}`)
        .join(' · ')

const formatScore = (value: number) => {
    const num = Number(value || 0)
    return Number.isInteger(num) ? String(num) : num.toFixed(1)
}

const breakdownItems = (row: RankRow) => {
    const keys: [string, string][] = [
        ['rating', '口碑'],
        ['order', '场次'],
        ['completeness', '完整'],
        ['authority', '背书'],
        ['recommend', '推荐'],
        ['newcomer', '新人'],
        ['manual_sort', '排序'],
        ['price_tier', '报价']
    ]
    return keys
        .map(([key, label]) => ({ key, label, value: Number(row.breakdown?.[key] || 0) }))
        .filter((item) => item.value !== 0)
}

const applyConfig = (config: Record<string, any> = {}) => {
    form.preset = (config.preset || 'balanced') as StaffRankPreset
    form.rotation_enabled = Number(config.rotation_enabled ?? 1) === 1 ? 1 : 0
    form.rotation_window_hours = (Number(config.rotation_window_hours) || 2) as StaffRankRotationWindowHours
    form.rotation_bucket_size = Number(config.rotation_bucket_size ?? 5)
    form.recommend_bonus = Number(config.recommend_bonus ?? 15)
    form.newcomer_boost_enabled = Number(config.newcomer_boost_enabled ?? 1) === 1 ? 1 : 0
    form.manual_sort_cap = Number(config.manual_sort_cap ?? 10)
    form.price_bonus_cap = Number(config.price_bonus_cap ?? 8)
}

const loadConfig = async () => {
    try {
        const data = await staffRankConfig()
        applyConfig(data?.config || {})
        if (Array.isArray(data?.presets) && data.presets.length) {
            presetList.value = data.presets
        }
        if (Array.isArray(data?.window_options) && data.window_options.length) {
            windowOptions.value = data.window_options.map(Number)
        }
    } catch (error: any) {
        feedback.msgError(error?.message || '推荐排序配置加载失败')
    }
}

const buildPreviewParams = () => ({
    preset: form.preset,
    rotation_enabled: form.rotation_enabled,
    rotation_window_hours: form.rotation_window_hours,
    rotation_bucket_size: form.rotation_bucket_size,
    recommend_bonus: form.recommend_bonus,
    newcomer_boost_enabled: form.newcomer_boost_enabled,
    manual_sort_cap: form.manual_sort_cap,
    price_bonus_cap: form.price_bonus_cap,
    category_id: Number(previewQuery.category_id) || 0,
    date: previewQuery.date || '',
    rank_seed: rankSeed.value,
    limit: 30
})

const loadPreview = async () => {
    previewLoading.value = true
    try {
        const data = await staffRankPreview(buildPreviewParams())
        previewList.value = Array.isArray(data?.list) ? data.list : []
        rankSeed.value = String(data?.rank_seed || rankSeed.value || '')
    } catch (error: any) {
        previewList.value = []
        feedback.msgError(error?.message || '榜单预览失败')
    } finally {
        previewLoading.value = false
    }
}

const handlePreview = () => {
    activeTab.value = 'preview'
    loadPreview()
}

const handleRefreshBatch = () => {
    rankSeed.value = `p${Date.now()}`
    loadPreview()
}

const handleSave = async () => {
    saving.value = true
    try {
        const data = await staffSaveRankConfig({
            preset: form.preset,
            rotation_enabled: form.rotation_enabled,
            rotation_window_hours: form.rotation_window_hours,
            rotation_bucket_size: form.rotation_bucket_size,
            recommend_bonus: form.recommend_bonus,
            newcomer_boost_enabled: form.newcomer_boost_enabled,
            manual_sort_cap: form.manual_sort_cap,
            price_bonus_cap: form.price_bonus_cap
        })
        if (data?.config) {
            applyConfig(data.config)
        }
        feedback.msgSuccess('策略已保存')
        emit('saved')
    } catch (error: any) {
        feedback.msgError(error?.message || '保存失败')
    } finally {
        saving.value = false
    }
}

watch(visible, (value) => {
    if (!value) return
    activeTab.value = 'config'
    previewList.value = []
    rankSeed.value = ''
    previewQuery.category_id = 0
    previewQuery.date = ''
    loadConfig()
})

watch(activeTab, (tab) => {
    if (tab === 'preview' && visible.value && !previewList.value.length && !previewLoading.value) {
        loadPreview()
    }
})
</script>

<style lang="scss" scoped>
.rank-config {
    :deep(.el-tabs__header) {
        margin-bottom: 18px;
    }

    &__section {
        padding: 14px 0;
        border-bottom: 1px solid var(--admin-color-border);

        &:last-of-type {
            border-bottom: none;
        }
    }

    &__label {
        font-size: 13px;
        font-weight: 600;
        line-height: 1.5;
        color: var(--admin-color-title);
    }

    &__row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    &__row--sub {
        justify-content: flex-start;
        margin-top: 12px;
        padding-left: 12px;
        border-left: 2px solid var(--el-color-primary-light-7);
    }

    &__field {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    &__field-label {
        font-size: 12px;
        color: var(--admin-color-muted);
    }

    &__actions {
        display: flex;
        justify-content: flex-end;
        gap: 10px;
        padding-top: 20px;
    }
}

.rank-preset-list {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-top: 10px;
}

.rank-preset {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
    padding: 10px 12px;
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-md);
    background: var(--admin-surface-card);
    text-align: left;
    cursor: pointer;
    transition:
        border-color 0.2s ease,
        background-color 0.2s ease;

    &:hover {
        border-color: var(--el-color-primary-light-5);
    }

    &.is-active {
        border-color: var(--el-color-primary);
        background: var(--el-color-primary-light-9);
    }

    &__name {
        font-size: 13px;
        font-weight: 600;
        color: var(--admin-color-title);
    }

    &__weights {
        font-size: 11px;
        line-height: 1.5;
        color: var(--admin-color-muted);
    }
}

.rank-preview {
    &__filters {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 12px;
    }

    &__seed {
        padding: 2px 8px;
        border-radius: 999px;
        background: var(--admin-surface-soft);
        font-size: 11px;
        color: var(--admin-color-muted);
    }

    &__table {
        :deep(.el-table__cell) {
            padding: 6px 0;
        }
    }

    &__rank {
        font-size: 12px;
        font-variant-numeric: tabular-nums;
        color: var(--admin-color-muted);

        &.is-top3 {
            font-weight: 700;
            color: var(--el-color-warning);
        }
    }

    &__staff {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }

    &__name {
        font-size: 13px;
        font-weight: 600;
        color: var(--admin-color-title);
    }

    &__category {
        font-size: 11px;
        color: var(--admin-color-muted);
    }

    &__stats {
        font-size: 12px;
        font-variant-numeric: tabular-nums;
        color: var(--admin-color-muted);
    }

    &__score {
        font-size: 14px;
        color: var(--admin-color-title);
        font-variant-numeric: tabular-nums;
    }

    &__breakdown {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
    }

    &__pill {
        padding: 1px 6px;
        border-radius: 999px;
        background: var(--admin-surface-soft);
        font-size: 11px;
        line-height: 1.6;
        color: var(--admin-color-muted);
        font-variant-numeric: tabular-nums;
    }
}

@media (max-width: 768px) {
    .rank-preset-list {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
