<template>
    <admin-page-shell class="staff-lists" title="服务人员">
        <template #search>
            <search-panel>
                <el-form ref="formRef" class="mb-[-16px]" :model="queryParams" :inline="true">
                    <el-form-item class="w-[200px]" label="人员名称">
                        <el-input
                            v-model="queryParams.name"
                            placeholder="输入人员名称"
                            clearable
                            @keyup.enter="resetPage"
                        />
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="工号">
                        <el-input
                            v-model="queryParams.sn"
                            placeholder="输入工号"
                            clearable
                            @keyup.enter="resetPage"
                        />
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="服务分类">
                        <el-cascader
                            v-model="queryParams.category_id"
                            :options="optionsData.categories"
                            :props="{
                                value: 'id',
                                label: 'name',
                                checkStrictly: true,
                                emitPath: false
                            }"
                            placeholder="选择服务分类"
                            clearable
                        />
                    </el-form-item>
                    <el-form-item class="w-[180px]" label="审核状态">
                        <el-select v-model="queryParams.audit_status" placeholder="全部" clearable>
                            <el-option label="待审核" :value="0" />
                            <el-option label="已通过" :value="1" />
                            <el-option label="已拒绝" :value="2" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[160px]" label="状态">
                        <el-select v-model="queryParams.status" placeholder="选择状态" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="启用" :value="1" />
                            <el-option label="禁用" :value="0" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[140px]" label="置顶">
                        <el-select v-model="queryParams.is_top" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="已置顶" :value="1" />
                            <el-option label="未置顶" :value="0" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[160px]" label="推荐">
                        <el-select v-model="queryParams.is_recommend" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="推荐" :value="1" />
                            <el-option label="普通" :value="0" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[170px]" label="官方头衔">
                        <el-select v-model="queryParams.badge_id" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option
                                v-for="item in badgeOptions"
                                :key="item.id"
                                :label="item.name"
                                :value="item.id"
                            />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[170px]" label="所属团队">
                        <el-select v-model="queryParams.team_id" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option
                                v-for="item in teamOptions"
                                :key="item.id"
                                :label="item.name"
                                :value="item.id"
                            />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[140px]" label="团队身份">
                        <el-select v-model="queryParams.team_role" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="队长" value="leader" />
                            <el-option label="队员" value="member" />
                            <el-option label="未入队" value="none" />
                        </el-select>
                    </el-form-item>
                    <el-form-item>
                        <el-button type="primary" @click="resetPage">查询</el-button>
                        <el-button @click="handleReset">重置</el-button>
                    </el-form-item>
                </el-form>
            </search-panel>
        </template>

        <template #stats>
            <div class="staff-lists__stats">
                <div
                    v-for="stat in statCards"
                    :key="stat.key"
                    class="staff-lists__stat"
                    :class="{ 'is-active': activeStatKey === stat.key }"
                    @click="applyStat(stat.key)"
                >
                    <span class="staff-lists__stat-label">{{ stat.label }}</span>
                    <strong class="staff-lists__stat-value">{{ stat.value }}</strong>
                    <span class="staff-lists__stat-hint">{{ stat.hint }}</span>
                </div>
            </div>
        </template>

        <div class="admin-page-section">
            <admin-table-toolbar :hint="`共 ${pager.count || 0} 位服务人员`">
                <template #right>
                    <router-link v-perms="['ops.staff/add']" :to="{ path: staffEditPath }">
                        <el-button type="primary">
                            <template #icon>
                                <icon name="el-icon-Plus" />
                            </template>
                            新增人员
                        </el-button>
                    </router-link>
                    <el-button
                        v-perms="['ops.staff/rankConfig']"
                        @click="rankDrawerVisible = true"
                    >
                        <template #icon>
                            <icon name="el-icon-Setting" />
                        </template>
                        推荐排序设置
                    </el-button>
                    <el-button
                        v-perms="['ops.staff/batchAssignBadges']"
                        :disabled="!selectedStaffIds.length"
                        @click="openBatchBadgeDialog"
                    >
                        批量设置头衔{{ selectedStaffIds.length ? ` (${selectedStaffIds.length})` : '' }}
                    </el-button>
                </template>
            </admin-table-toolbar>

            <el-table
                size="large"
                v-loading="pager.loading"
                :data="pager.lists"
                @selection-change="handleSelectionChange"
            >
                <el-table-column type="selection" width="46" />
                <el-table-column label="服务人员" min-width="280">
                    <template #default="{ row }">
                        <div class="staff-cell">
                            <el-avatar :src="row.avatar" :size="42">
                                <el-icon><User /></el-icon>
                            </el-avatar>
                            <div class="staff-cell__main">
                                <div class="staff-cell__title">
                                    <span class="staff-cell__name">{{ row.name || '-' }}</span>
                                    <el-tag
                                        v-if="Number(row.is_top) === 1"
                                        size="small"
                                        type="danger"
                                        effect="dark"
                                        class="staff-top-tag"
                                    >
                                        置顶{{ Number(row.top_sort) > 0 ? ` ${row.top_sort}` : '' }}
                                    </el-tag>
                                    <el-tag
                                        v-if="Number(row.is_recommend) === 1"
                                        size="small"
                                        type="warning"
                                        effect="plain"
                                    >
                                        推荐
                                    </el-tag>
                                    <span class="staff-cell__sn">工号 {{ row.sn || '-' }}</span>
                                </div>
                                <div
                                    v-if="row.admin_badges?.length || row.team_badge"
                                    class="staff-cell__badges"
                                >
                                    <StaffBadgePill
                                        v-for="b in row.admin_badges || []"
                                        :key="`admin-${b.id}`"
                                        :label="b.name"
                                        :style-key="b.style_key"
                                        :icon-key="b.icon_key"
                                    />
                                    <StaffBadgePill
                                        v-if="row.team_badge"
                                        kind="team"
                                        :team-role="row.team_badge.role"
                                        :label="row.team_badge.label"
                                        :muted="row.team_badge.show_badge === 0"
                                    />
                                </div>
                                <div
                                    class="staff-cell__intro"
                                    :class="{ 'is-empty': !row.list_intro }"
                                >
                                    {{ row.list_intro || '未填写列表页简介' }}
                                </div>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="服务分类" prop="category_name" min-width="120">
                    <template #default="{ row }">{{ row.category_name || '-' }}</template>
                </el-table-column>
                <el-table-column label="服务价格" width="130">
                    <template #default="{ row }">
                        <span v-if="row.has_price" class="staff-price">¥{{ row.price_text }}</span>
                        <span v-else class="admin-edit-muted">面议</span>
                    </template>
                </el-table-column>
                <el-table-column label="评分" width="80">
                    <template #default="{ row }">
                        <span class="staff-rating">{{ row.rating }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="接单量" prop="order_count" width="90" />
                <el-table-column label="状态" width="80">
                    <template #default="{ row }">
                        <el-switch
                            v-perms="['ops.staff/changeStatus']"
                            v-model="row.status"
                            :active-value="1"
                            :inactive-value="0"
                            @change="handleChangeStatus($event, row.id)"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="置顶 / 推荐" width="175">
                    <template #default="{ row }">
                        <div class="staff-quick-flags">
                            <div class="staff-quick-flags__row">
                                <el-switch
                                    v-perms="['ops.staff/changeTop']"
                                    v-model="row.is_top"
                                    size="small"
                                    :active-value="1"
                                    :inactive-value="0"
                                    @change="handleChangeTop($event, row)"
                                />
                                <span class="staff-quick-flags__label">置顶</span>
                                <el-popover
                                    v-if="Number(row.is_top) === 1"
                                    trigger="click"
                                    placement="bottom-start"
                                    :width="200"
                                    @show="topSortDraft = Number(row.top_sort) || 0"
                                >
                                    <template #reference>
                                        <button
                                            type="button"
                                            class="staff-top-weight"
                                            @click="topSortDraft = Number(row.top_sort) || 0"
                                        >
                                            {{ Number(row.top_sort) || 0 }}
                                        </button>
                                    </template>
                                    <div class="staff-top-weight-panel">
                                        <el-input-number
                                            v-model="topSortDraft"
                                            :min="0"
                                            :max="9999"
                                            size="small"
                                        />
                                        <el-button
                                            type="primary"
                                            size="small"
                                            :loading="topSortSavingId === row.id"
                                            @click="submitTopSort(row)"
                                        >
                                            确定
                                        </el-button>
                                    </div>
                                </el-popover>
                            </div>
                            <div class="staff-quick-flags__row">
                                <el-switch
                                    v-perms="['ops.staff/changeRecommend']"
                                    v-model="row.is_recommend"
                                    size="small"
                                    :active-value="1"
                                    :inactive-value="0"
                                    @change="handleChangeRecommend($event, row)"
                                />
                                <span class="staff-quick-flags__label">推荐</span>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="创建时间" prop="create_time" width="170" />
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button v-perms="['ops.staff/edit']" type="primary" link>
                            <router-link :to="{ path: staffEditPath, query: { id: row.id } }">
                                编辑
                            </router-link>
                        </el-button>
                        <el-button
                            v-perms="['ops.staffCertificate/lists']"
                            type="primary"
                            link
                            @click="goCertificateList(row.id)"
                        >
                            证书
                        </el-button>
                        <el-button
                            v-perms="['ops.staff/delete']"
                            type="danger"
                            link
                            @click="handleDelete(row.id)"
                        >
                            删除
                        </el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <pagination v-model="pager" @change="getLists" />
            </div>
        </div>

        <el-dialog v-model="batchDialogVisible" title="批量设置官方头衔" width="540px" destroy-on-close>
            <div class="batch-badge-head">已选 {{ selectedStaffIds.length }} 位服务人员</div>
            <el-form label-width="72px">
                <el-form-item label="设置方式">
                    <el-radio-group v-model="batchForm.mode">
                        <el-radio value="append">追加头衔</el-radio>
                        <el-radio value="replace">覆盖原有头衔</el-radio>
                        <el-radio value="clear">清空全部头衔</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item v-if="batchForm.mode !== 'clear'" label="头衔">
                    <div class="badge-pick-list">
                        <button
                            v-for="item in badgeOptions"
                            :key="item.id"
                            type="button"
                            class="badge-pick-chip"
                            :class="{ 'is-selected': batchForm.badge_ids.includes(item.id) }"
                            :aria-pressed="batchForm.badge_ids.includes(item.id)"
                            @click="toggleBatchBadge(item.id)"
                        >
                            <StaffBadgePill
                                :label="item.name"
                                :style-key="item.style_key"
                                :icon-key="item.icon_key"
                                size="md"
                            />
                            <span v-if="item.category_id > 0" class="badge-pick-chip__category">
                                {{ item.category_name }}
                            </span>
                        </button>
                        <span v-if="!badgeOptions.length" class="admin-edit-muted">暂无可选头衔</span>
                    </div>
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="batchDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="batchSaving" @click="submitBatchBadges">
                    确定
                </el-button>
            </template>
        </el-dialog>

        <RankConfigDrawer
            v-model="rankDrawerVisible"
            :categories="rankCategories"
            @saved="handleRankSaved"
        />
    </admin-page-shell>
</template>

<script lang="ts" setup name="staffLists">
import { useRouteFilters } from '@/hooks/useRouteFilters'
import { User } from '@element-plus/icons-vue'
import { useRouter } from 'vue-router'

import { categoryTree } from '@/api/service'
import {
    staffBadgeAll,
    staffBatchAssignBadges,
    staffChangeRecommend,
    staffChangeStatus,
    staffChangeTop,
    staffDelete,
    staffLists,
    staffStatistics,
    staffTeamOptions
} from '@/api/staff'
import StaffBadgePill from '@/components/staff-badge-pill/index.vue'
import { useDictOptions } from '@/hooks/useDictOptions'
import { usePaging } from '@/hooks/usePaging'
import { getRoutePath } from '@/router'
import feedback from '@/utils/feedback'

import RankConfigDrawer from './components/RankConfigDrawer.vue'

// 新增/编辑页路径：优先从权限路由获取，若无对应菜单则兜底（需执行 015_add_staff_add_edit_menu.sql）
const staffEditPath = computed(() => getRoutePath('ops.staff/add:edit') || '/service/staff/edit')
// 证书页路径：优先从权限路由获取，若菜单缓存未刷新则回退到约定路径
const certificateListPath = computed(() => getRoutePath('ops.staffCertificate/lists') || '/service/certificate')
const router = useRouter()

const queryParams = reactive({
    name: '',
    sn: '',
    category_id: '' as string | number,
    status: '' as string | number,
    audit_status: '' as string | number,
    is_top: '' as string | number,
    is_recommend: '' as string | number,
    badge_id: '' as string | number,
    team_id: '' as string | number,
    team_role: '' as string
})

const badgeOptions = ref<any[]>([])
const teamOptions = ref<any[]>([])
const selectedStaffIds = ref<number[]>([])
const batchDialogVisible = ref(false)
const batchSaving = ref(false)
const batchForm = reactive({
    mode: 'append' as 'append' | 'replace' | 'clear',
    badge_ids: [] as number[]
})

const statistics = ref<any>({})
const rankDrawerVisible = ref(false)
const topSortDraft = ref(0)
const topSortSavingId = ref(0)

const statCards = computed(() => [
    {
        key: 'all',
        label: '全部人员',
        value: Number(statistics.value.total || 0),
        hint: '含启用、禁用与推荐人员'
    },
    {
        key: 'enable',
        label: '启用人员',
        value: Number(statistics.value.enable || 0),
        hint: '当前可正常接单'
    },
    {
        key: 'disable',
        label: '禁用人员',
        value: Number(statistics.value.disable || 0),
        hint: '已暂停接单'
    },
    {
        key: 'recommend',
        label: '推荐人员',
        value: Number(statistics.value.recommend || 0),
        hint: '高权重加分 · 首页推荐'
    },
    {
        key: 'top',
        label: '已置顶',
        value: Number(statistics.value.top || 0),
        hint: '锁定推荐排序前排'
    }
])

const isEmptyFilter = (value: unknown) => value === '' || value === undefined || value === null

const activeStatKey = computed(() => {
    if (!isEmptyFilter(queryParams.is_top) && Number(queryParams.is_top) === 1) {
        return 'top'
    }
    if (!isEmptyFilter(queryParams.is_recommend) && Number(queryParams.is_recommend) === 1) {
        return 'recommend'
    }
    if (!isEmptyFilter(queryParams.status) && Number(queryParams.status) === 1) {
        return 'enable'
    }
    if (!isEmptyFilter(queryParams.status) && Number(queryParams.status) === 0) {
        return 'disable'
    }
    if (
        isEmptyFilter(queryParams.status) &&
        isEmptyFilter(queryParams.is_top) &&
        isEmptyFilter(queryParams.is_recommend) &&
        isEmptyFilter(queryParams.badge_id) &&
        isEmptyFilter(queryParams.team_id) &&
        isEmptyFilter(queryParams.team_role) &&
        !queryParams.name &&
        !queryParams.sn &&
        isEmptyFilter(queryParams.category_id)
    ) {
        return 'all'
    }
    return ''
})

const { pager, getLists, resetPage } = usePaging({
    fetchFun: staffLists,
    params: queryParams
})

const { optionsData } = useDictOptions<{
    categories: any[]
}>({
    categories: {
        api: categoryTree
    }
})

const rankCategories = computed(() => {
    const list: { id: number; name: string }[] = []
    const walk = (nodes: any[]) => {
        ;(nodes || []).forEach((node) => {
            if (!node?.id) return
            list.push({ id: Number(node.id), name: String(node.name || '') })
            if (Array.isArray(node.children) && node.children.length) {
                walk(node.children)
            }
        })
    }
    walk(optionsData.categories || [])
    return list
})

const getStatistics = async () => {
    statistics.value = await staffStatistics()
}

const clearFilters = () => {
    queryParams.name = ''
    queryParams.sn = ''
    queryParams.category_id = ''
    queryParams.status = ''
    queryParams.audit_status = ''
    queryParams.is_top = ''
    queryParams.is_recommend = ''
    queryParams.badge_id = ''
    queryParams.team_id = ''
    queryParams.team_role = ''
}

const getFilterOptions = async () => {
    badgeOptions.value = (await staffBadgeAll().catch(() => [])) || []
    teamOptions.value = (await staffTeamOptions().catch(() => [])) || []
}

const handleSelectionChange = (rows: any[]) => {
    selectedStaffIds.value = rows.map((row) => Number(row.id))
}

const openBatchBadgeDialog = () => {
    batchForm.mode = 'append'
    batchForm.badge_ids = []
    batchDialogVisible.value = true
}

const toggleBatchBadge = (id: number) => {
    const index = batchForm.badge_ids.indexOf(id)
    if (index > -1) {
        batchForm.badge_ids.splice(index, 1)
    } else {
        batchForm.badge_ids.push(id)
    }
}

const submitBatchBadges = async () => {
    if (batchForm.mode !== 'clear' && !batchForm.badge_ids.length) {
        feedback.msgWarning('请选择要设置的头衔')
        return
    }
    batchSaving.value = true
    try {
        await staffBatchAssignBadges({
            staff_ids: selectedStaffIds.value,
            badge_ids: batchForm.mode === 'clear' ? [] : batchForm.badge_ids,
            mode: batchForm.mode
        })
        feedback.msgSuccess('头衔设置成功')
        batchDialogVisible.value = false
        getLists()
    } catch (error: any) {
        feedback.msgError(error?.message || '头衔设置失败')
    } finally {
        batchSaving.value = false
    }
}

const applyStat = (key: string) => {
    clearFilters()
    if (key === 'enable') {
        queryParams.status = 1
    } else if (key === 'disable') {
        queryParams.status = 0
    } else if (key === 'recommend') {
        queryParams.is_recommend = 1
    } else if (key === 'top') {
        queryParams.is_top = 1
    }
    resetPage()
}

const handleReset = () => {
    clearFilters()
    resetPage()
}

const handleChangeStatus = async (status: any, id: number) => {
    try {
        await staffChangeStatus({ id, status })
        getLists()
        getStatistics()
    } catch (error) {
        getLists()
    }
}

const handleChangeTop = async (value: any, row: any) => {
    const next = Number(value) === 1 ? 1 : 0
    try {
        await staffChangeTop({ id: row.id, is_top: next, top_sort: Number(row.top_sort) || 0 })
        getStatistics()
    } catch (error: any) {
        row.is_top = next === 1 ? 0 : 1
        feedback.msgError(error?.message || '置顶操作失败')
    }
}

const submitTopSort = async (row: any) => {
    topSortSavingId.value = row.id
    try {
        await staffChangeTop({
            id: row.id,
            is_top: 1,
            top_sort: Number(topSortDraft.value) || 0
        })
        feedback.msgSuccess('置顶权重已更新')
        getLists()
        getStatistics()
    } catch (error: any) {
        feedback.msgError(error?.message || '置顶权重更新失败')
    } finally {
        topSortSavingId.value = 0
    }
}

const handleChangeRecommend = async (value: any, row: any) => {
    const next = Number(value) === 1 ? 1 : 0
    try {
        await staffChangeRecommend({ id: row.id, is_recommend: next })
        getStatistics()
    } catch (error: any) {
        row.is_recommend = next === 1 ? 0 : 1
        feedback.msgError(error?.message || '推荐操作失败')
    }
}

const handleRankSaved = () => {
    getLists()
    getStatistics()
}

const handleDelete = async (id: number) => {
    await feedback.confirm('确定要删除该工作人员？')
    await staffDelete({ id })
    getLists()
    getStatistics()
}

const goCertificateList = (staffId: number) => {
    router.push({
        path: certificateListPath.value,
        query: { staff_id: staffId },
    })
}

useRouteFilters(queryParams, ['audit_status'], () => {
    resetPage()
    getStatistics()
})

getLists()
getStatistics()
getFilterOptions()
</script>

<style lang="scss" scoped>
.staff-lists {
    &__stats {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 12px;
    }

    &__stat {
        display: flex;
        flex-direction: column;
        gap: 6px;
        padding: 12px 14px;
        border: 1px solid var(--admin-color-border);
        border-radius: var(--admin-radius-md);
        background: var(--admin-surface-card);
        cursor: pointer;
        transition:
            border-color 0.2s ease,
            background-color 0.2s ease;

        &:hover,
        &.is-active {
            border-color: var(--el-color-primary-light-5);
            background: var(--el-color-primary-light-9);
        }
    }

    &__stat-label {
        font-size: 12px;
        line-height: 1.4;
        color: var(--admin-color-muted);
    }

    &__stat-value {
        font-size: 20px;
        font-weight: 600;
        line-height: 1.1;
        color: var(--admin-color-title);
        font-variant-numeric: tabular-nums;
    }

    &__stat-hint {
        font-size: 12px;
        line-height: 1.4;
        color: var(--admin-color-muted);
    }
}

.staff-cell {
    display: flex;
    align-items: center;
    gap: 12px;

    &__main {
        min-width: 0;
    }

    &__title {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    &__name {
        font-size: 14px;
        font-weight: 600;
        line-height: 1.5;
        color: var(--admin-color-title);
    }

    &__sn {
        font-size: 12px;
        line-height: 1.5;
        color: var(--admin-color-muted);
    }

    &__intro {
        margin-top: 2px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 12px;
        line-height: 1.5;
        color: var(--admin-color-muted);

        &.is-empty {
            color: var(--el-text-color-placeholder);
        }
    }

    &__badges {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 4px;
        margin-top: 4px;
    }
}

.staff-price {
    font-weight: 600;
    color: var(--el-color-danger);
}

.staff-rating {
    color: var(--el-color-warning);
}

.staff-top-tag {
    --el-tag-bg-color: #8a5a12;
    --el-tag-border-color: #8a5a12;
    --el-tag-text-color: #fff7e6;
}

.staff-quick-flags {
    display: flex;
    flex-direction: column;
    gap: 6px;

    &__row {
        display: flex;
        align-items: center;
        gap: 6px;
    }

    &__label {
        font-size: 12px;
        line-height: 1.4;
        color: var(--admin-color-muted);
    }
}

.staff-top-weight {
    min-width: 30px;
    padding: 0 6px;
    border: 1px solid #c99a4a;
    border-radius: 999px;
    background: #fdf3e0;
    font-size: 11px;
    line-height: 18px;
    color: #8a5a12;
    cursor: pointer;
    font-variant-numeric: tabular-nums;

    &:hover {
        border-color: #8a5a12;
    }
}

.staff-top-weight-panel {
    display: flex;
    align-items: center;
    gap: 8px;
}

.batch-badge-head {
    margin-bottom: 16px;
    font-size: 13px;
    color: var(--admin-color-muted);
}

.badge-pick-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.badge-pick-chip {
    display: inline-flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    padding: 6px 8px;
    border: 1px solid var(--admin-color-border);
    border-radius: var(--admin-radius-sm);
    background: var(--admin-surface-card);
    cursor: pointer;
    transition:
        border-color 0.2s ease,
        background-color 0.2s ease;

    &:hover {
        border-color: var(--el-color-primary-light-5);
    }

    &.is-selected {
        border-color: var(--el-color-primary);
        background: var(--el-color-primary-light-9);
    }

    &:focus-visible {
        outline: 2px solid var(--el-color-primary);
        outline-offset: 2px;
    }
}

.badge-pick-chip__category {
    font-size: 11px;
    line-height: 1.4;
    color: var(--admin-color-muted);
}

@media (max-width: 1200px) {
    .staff-lists__stats {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 768px) {
    .staff-lists__stats {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
