<template>
    <admin-page-shell class="staff-badge-lists" title="官方头衔标签">
        <template #search>
            <search-panel>
                <el-form ref="formRef" class="mb-[-16px]" :model="queryParams" :inline="true">
                    <el-form-item class="w-[200px]" label="头衔名称">
                        <el-input
                            v-model="queryParams.name"
                            placeholder="输入头衔名称"
                            clearable
                            @keyup.enter="resetPage"
                        />
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="视觉风格">
                        <el-select v-model="queryParams.style_key" placeholder="选择风格" clearable>
                            <el-option label="全部" value="" />
                            <el-option
                                v-for="item in styleRows"
                                :key="item.key"
                                :label="item.label"
                                :value="item.key"
                            />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="适用分类">
                        <el-select v-model="queryParams.category_id" placeholder="选择分类" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="全部分类通用" :value="0" />
                            <el-option
                                v-for="item in categoryOptions"
                                :key="item.id"
                                :label="item.name"
                                :value="item.id"
                            />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="快捷筛">
                        <el-select v-model="queryParams.is_filterable" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="开启" :value="1" />
                            <el-option label="关闭" :value="0" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="状态">
                        <el-select v-model="queryParams.status" placeholder="全部" clearable>
                            <el-option label="全部" value="" />
                            <el-option label="启用" :value="1" />
                            <el-option label="停用" :value="0" />
                        </el-select>
                    </el-form-item>
                    <el-form-item>
                        <el-button type="primary" @click="resetPage">查询</el-button>
                        <el-button @click="resetParams">重置</el-button>
                    </el-form-item>
                </el-form>
            </search-panel>
        </template>

        <div class="admin-page-section">
            <admin-table-toolbar>
                <template #right>
                    <el-button v-perms="['ops.staffBadge/add']" type="primary" @click="handleAdd()">
                        <template #icon>
                            <icon name="el-icon-Plus" />
                        </template>
                        新增头衔
                    </el-button>
                </template>
            </admin-table-toolbar>

            <el-table size="large" v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="头衔预览" min-width="150">
                    <template #default="{ row }">
                        <StaffBadgePill
                            :label="row.name"
                            :style-key="row.style_key"
                            :icon-key="row.icon_key"
                            size="md"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="视觉风格" prop="style_label" width="120" />
                <el-table-column label="适用分类" min-width="140">
                    <template #default="{ row }">
                        <span>{{ row.category_name || '全部分类通用' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="小程序快捷筛" width="130" align="center">
                    <template #default="{ row }">
                        <el-switch
                            v-perms="['ops.staffBadge/changeStatus']"
                            v-model="row.is_filterable"
                            :active-value="1"
                            :inactive-value="0"
                            @change="handleChangeFilterable($event, row)"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="授予人数" prop="staff_count" width="100" align="center" />
                <el-table-column label="权重排序" prop="sort" width="100" align="center" />
                <el-table-column label="状态" width="80" align="center">
                    <template #default="{ row }">
                        <el-switch
                            v-perms="['ops.staffBadge/changeStatus']"
                            v-model="row.status"
                            :active-value="1"
                            :inactive-value="0"
                            @change="handleChangeStatus($event, row)"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="备注" min-width="150" show-overflow-tooltip>
                    <template #default="{ row }">{{ row.remark || '-' }}</template>
                </el-table-column>
                <el-table-column label="操作" width="130" fixed="right">
                    <template #default="{ row }">
                        <el-button
                            v-perms="['ops.staffBadge/edit']"
                            type="primary"
                            link
                            @click="handleEdit(row)"
                        >
                            编辑
                        </el-button>
                        <el-button
                            v-perms="['ops.staffBadge/delete']"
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

        <el-dialog
            v-model="showEditDialog"
            :title="editForm.id ? '编辑头衔' : '新增头衔'"
            width="620px"
            destroy-on-close
        >
            <!-- 双底色实时预览 -->
            <div class="badge-preview">
                <div class="badge-preview__cell is-light">
                    <StaffBadgePill
                        :label="editForm.name || '主理人'"
                        :style-key="editForm.style_key"
                        :icon-key="editForm.icon_key"
                        size="md"
                    />
                </div>
                <div class="badge-preview__cell is-dark">
                    <StaffBadgePill
                        :label="editForm.name || '主理人'"
                        :style-key="editForm.style_key"
                        :icon-key="editForm.icon_key"
                        size="md"
                    />
                </div>
            </div>

            <el-form ref="editFormRef" :model="editForm" :rules="editRules" label-width="90px">
                <el-form-item label="头衔名称" prop="name">
                    <el-input v-model="editForm.name" placeholder="如：主理人" maxlength="16" />
                </el-form-item>

                <el-form-item label="视觉风格">
                    <div class="style-grid">
                        <button
                            v-for="item in styleRows"
                            :key="item.key"
                            type="button"
                            class="style-card"
                            :class="{ 'is-active': editForm.style_key === item.key }"
                            :aria-pressed="editForm.style_key === item.key"
                            @click="editForm.style_key = item.key"
                        >
                            <StaffBadgePill
                                :label="editForm.name || item.label"
                                :style-key="item.key"
                                :icon-key="editForm.icon_key"
                            />
                            <span class="style-card__name">{{ item.label }}</span>
                        </button>
                    </div>
                </el-form-item>

                <el-form-item label="前置图标">
                    <div class="icon-row">
                        <button
                            v-for="ic in iconRows"
                            :key="ic.key"
                            type="button"
                            class="icon-chip"
                            :class="{ 'is-active': editForm.icon_key === ic.key }"
                            :aria-pressed="editForm.icon_key === ic.key"
                            @click="editForm.icon_key = ic.key"
                        >
                            <StaffBadgePill
                                v-if="ic.key"
                                label=""
                                :style-key="editForm.style_key"
                                :icon-key="ic.key"
                            />
                            <span>{{ ic.label }}</span>
                        </button>
                    </div>
                </el-form-item>

                <el-form-item label="适用分类">
                    <el-select v-model="editForm.category_id" class="w-full">
                        <el-option label="全部分类通用" :value="0" />
                        <el-option
                            v-for="item in categoryOptions"
                            :key="item.id"
                            :label="item.name"
                            :value="item.id"
                        />
                    </el-select>
                </el-form-item>

                <div class="flex gap-4">
                    <el-form-item label="小程序快捷筛" class="flex-1">
                        <el-switch
                            v-model="editForm.is_filterable"
                            :active-value="1"
                            :inactive-value="0"
                        />
                    </el-form-item>
                    <el-form-item label="权重排序" class="flex-1">
                        <el-input-number v-model="editForm.sort" :min="0" :max="9999" class="w-full" />
                    </el-form-item>
                </div>

                <div class="flex gap-4">
                    <el-form-item label="状态" class="flex-1">
                        <el-switch
                            v-model="editForm.status"
                            :active-value="1"
                            :inactive-value="0"
                        />
                    </el-form-item>
                    <el-form-item label="内部备注" class="flex-1">
                        <el-input
                            v-model="editForm.remark"
                            placeholder="选填"
                            maxlength="120"
                        />
                    </el-form-item>
                </div>
            </el-form>
            <template #footer>
                <el-button @click="showEditDialog = false">取消</el-button>
                <el-button type="primary" @click="handleSave">保存</el-button>
            </template>
        </el-dialog>
    </admin-page-shell>
</template>

<script lang="ts" setup name="staffBadgeLists">
import type { FormInstance } from 'element-plus'

import {
    staffBadgeAdd,
    staffBadgeChangeStatus,
    staffBadgeDelete,
    staffBadgeEdit,
    staffBadgeLists,
    staffBadgeStyleOptions
} from '@/api/staff'
import { categoryAll } from '@/api/service'
import StaffBadgePill from '@/components/staff-badge-pill/index.vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'

const DEFAULT_STYLES = [
    { key: 'obsidian_gold', label: '黑金主理' },
    { key: 'champagne_filled', label: '香槟实心' },
    { key: 'champagne_outline', label: '香槟描边' },
    { key: 'jade_seal', label: '青玉印章' },
    { key: 'cinnabar_warm', label: '朱砂暖意' },
    { key: 'ivory_minimal', label: '象牙素雅' }
]

const DEFAULT_ICONS = [
    { key: '', label: '无图标' },
    { key: 'crown', label: '皇冠' },
    { key: 'star', label: '星章' },
    { key: 'medal', label: '勋章' },
    { key: 'shield', label: '严选盾' },
    { key: 'fire', label: '热度' },
    { key: 'sparkles', label: '星芒' }
]

const queryParams = reactive({
    name: '',
    style_key: '',
    category_id: '',
    is_filterable: '',
    status: ''
})

const showEditDialog = ref(false)
const editFormRef = shallowRef<FormInstance>()
const categoryOptions = ref<any[]>([])
const styleRows = ref<any[]>(DEFAULT_STYLES)
const iconRows = ref<any[]>(DEFAULT_ICONS)

const editForm = reactive<any>({
    id: 0,
    name: '',
    style_key: 'obsidian_gold',
    icon_key: '',
    category_id: 0,
    is_filterable: 1,
    sort: 0,
    status: 1,
    remark: ''
})

const editRules = reactive({
    name: [{ required: true, message: '请输入头衔名称', trigger: 'blur' }]
})

const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: staffBadgeLists,
    params: queryParams
})

const handleAdd = () => {
    Object.assign(editForm, {
        id: 0,
        name: '',
        style_key: 'obsidian_gold',
        icon_key: '',
        category_id: 0,
        is_filterable: 1,
        sort: 0,
        status: 1,
        remark: ''
    })
    showEditDialog.value = true
}

const handleEdit = (row: any) => {
    Object.assign(editForm, {
        id: row.id,
        name: row.name,
        style_key: row.style_key || 'obsidian_gold',
        icon_key: row.icon_key || '',
        category_id: row.category_id ?? 0,
        is_filterable: row.is_filterable ?? 1,
        sort: row.sort ?? 0,
        status: row.status ?? 1,
        remark: row.remark || ''
    })
    showEditDialog.value = true
}

const handleSave = async () => {
    await editFormRef.value?.validate()
    if (editForm.id) {
        await staffBadgeEdit(editForm)
    } else {
        await staffBadgeAdd(editForm)
    }
    showEditDialog.value = false
    getLists()
}

const handleChangeStatus = async (status: any, row: any) => {
    try {
        await staffBadgeChangeStatus({ id: row.id, status })
    } finally {
        getLists()
    }
}

const handleChangeFilterable = async (is_filterable: any, row: any) => {
    try {
        await staffBadgeChangeStatus({ id: row.id, is_filterable })
    } finally {
        getLists()
    }
}

const handleDelete = async (id: number) => {
    await feedback.confirm('确定要删除该头衔？')
    await staffBadgeDelete({ id })
    getLists()
}

const getCategories = async () => {
    const res = await categoryAll()
    categoryOptions.value = Array.isArray(res) ? res : []
}

const getStyleOptions = async () => {
    try {
        const res = await staffBadgeStyleOptions()
        if (Array.isArray(res?.styles) && res.styles.length) {
            styleRows.value = res.styles
        }
        if (Array.isArray(res?.icons) && res.icons.length) {
            iconRows.value = res.icons
        }
    } catch {
        // 接口异常时沿用内置预设
    }
}

onActivated(() => {
    getLists()
})

getCategories()
getStyleOptions()
getLists()
</script>

<style lang="scss" scoped>
.badge-preview {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 18px;
}

.badge-preview__cell {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 62px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);
}

.badge-preview__cell.is-light {
    background-color: #fffdf8;
}

.badge-preview__cell.is-dark {
    background-color: #1e1b18;
    border-color: #1e1b18;
}

.style-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
    width: 100%;
}

.style-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    padding: 10px 8px;
    background-color: var(--el-fill-color-blank);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
    cursor: pointer;
    transition:
        border-color 0.2s ease,
        background-color 0.2s ease;
}

.style-card:hover {
    border-color: var(--el-color-primary-light-5);
}

.style-card.is-active {
    border-color: var(--el-color-primary);
    background-color: var(--el-color-primary-light-9);
}

.style-card:focus-visible,
.icon-chip:focus-visible {
    outline: 2px solid var(--el-color-primary);
    outline-offset: 2px;
}

.style-card__name {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.icon-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.icon-chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 5px 9px;
    font-size: 12px;
    color: var(--el-text-color-regular);
    background-color: var(--el-fill-color-blank);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 999px;
    cursor: pointer;
    transition:
        border-color 0.2s ease,
        background-color 0.2s ease;
}

.icon-chip:hover {
    border-color: var(--el-color-primary-light-5);
}

.icon-chip.is-active {
    border-color: var(--el-color-primary);
    background-color: var(--el-color-primary-light-9);
}
</style>
