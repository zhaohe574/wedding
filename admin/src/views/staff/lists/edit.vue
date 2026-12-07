<template>
    <admin-page-shell class="staff-edit admin-edit-page">
        <el-card class="admin-edit-head staff-edit-summary !border-none" shadow="never">
            <div class="staff-edit-summary__top">
                <div class="staff-edit-summary__identity">
                    <el-avatar :src="formData.avatar" :size="64">
                        {{ nameInitial }}
                    </el-avatar>
                    <div class="staff-edit-summary__main">
                        <div class="staff-edit-summary__title-row">
                            <h1 class="admin-edit-title">
                                {{ isEditing ? formData.name || '未命名人员' : '新建服务人员' }}
                            </h1>
                            <el-tag v-if="isEditing && Number(formData.is_top) === 1" type="danger" effect="dark" class="staff-top-tag">
                                置顶
                            </el-tag>
                            <el-tag v-if="isEditing && Number(formData.is_recommend) === 1" type="warning" effect="plain">
                                推荐
                            </el-tag>
                        </div>
                        <div class="staff-edit-summary__meta">
                            <span>工号 {{ staffSn || (isEditing ? '未分配' : '保存后生成') }}</span>
                            <span class="staff-edit-summary__dot" />
                            <span>{{ categoryLabel }}</span>
                            <span class="staff-edit-summary__dot" />
                            <span>{{ displayPriceText || '价格待配置' }}</span>
                        </div>
                    </div>
                </div>
                <div class="staff-edit-summary__actions">
                    <el-button @click="router.back()">返回上一页</el-button>
                </div>
            </div>

            <div class="staff-edit-summary__bottom">
                <div class="staff-edit-summary__account">
                    <span class="admin-edit-muted">后台账号</span>
                    <span class="staff-edit-summary__account-name">
                        {{ adminInfo.account || '保存后自动生成' }}
                    </span>
                    <el-tag v-if="adminInfo.account" :type="adminInfo.disable ? 'danger' : 'success'" effect="plain">
                        {{ adminInfo.disable ? '禁用' : '启用' }}
                    </el-tag>
                    <el-tag v-else type="info" effect="plain">未生成</el-tag>
                    <el-button v-if="adminInfo.account" type="primary" link @click="handleResetAdminPassword">
                        重置密码
                    </el-button>
                </div>
                <div class="staff-edit-summary__completeness">
                    <span class="admin-edit-muted">资料完整度</span>
                    <span
                        v-for="item in completenessItems"
                        :key="item.key"
                        class="staff-edit-summary__pill"
                        :class="{ 'is-done': item.done }"
                    >
                        {{ item.label }}
                    </span>
                </div>
            </div>
        </el-card>
        <AccountBinding v-if="route.query.id && formData.admin_id" :admin-id="Number(formData.admin_id)" :staff-id="Number(route.query.id)" @changed="(id) => { formData.user_id = id; if (!id) formData.status = 0 }" />
        <el-card class="!border-none admin-edit-main" shadow="never">
            <el-form
                ref="formRef"
                class="ls-form"
                :model="formData"
                label-width="100px"
                :rules="rules"
            >
                <el-tabs v-model="activeTab" class="staff-edit-tabs">
                    <el-tab-pane label="基本信息" name="basic">
                        <div class="admin-edit-section">
                            <div class="admin-edit-section__header">
                                <div class="admin-edit-section__title">身份信息</div>
                            </div>
                            <div class="grid staff-edit-grid gap-x-8">
                                <el-form-item label="姓名" prop="name">
                                    <el-input v-model="formData.name" placeholder="请输入姓名" maxlength="50" />
                                </el-form-item>
                                <el-form-item label="绑定用户" prop="user_id">
                                    <el-select
                                        v-model="formData.user_id"
                                        :disabled="!!route.query.id"
                                        filterable
                                        remote
                                        reserve-keyword
                                        :remote-method="remoteUserSearch"
                                        :loading="userLoading"
                                        placeholder="输入昵称/账号/手机号搜索"
                                        class="w-full"
                                    >
                                        <el-option
                                            v-for="item in userOptions"
                                            :key="item.id"
                                            :label="item.label"
                                            :value="item.id"
                                        />
                                    </el-select>
                                </el-form-item>
                                <el-form-item label="手机号" prop="mobile">
                                    <el-input v-model="formData.mobile" placeholder="请输入手机号" maxlength="11" />
                                </el-form-item>
                                
                                <el-form-item label="头像" prop="avatar">
                                    <material-picker v-model="formData.avatar" :limit="1" />
                                </el-form-item>
                                <el-form-item label="后台账号">
                                    <el-select v-if="!route.query.id" v-model="formData.admin_id" clearable placeholder="新建后台账号，或显式选择已有账号" @visible-change="loadAdminOptions">
                                        <el-option v-for="item in bindingAdminOptions" :key="item.id" :value="item.id" :label="item.name + '（' + item.account + '）'" />
                                    </el-select>
                                    <div class="flex items-center gap-2">
                                        <span v-if="adminInfo.account">{{ adminInfo.account }}</span>
                                        <span v-else class="admin-edit-muted">保存后自动生成</span>
                                        <el-tag v-if="adminInfo.account" :type="adminInfo.disable ? 'danger' : 'success'">
                                            {{ adminInfo.disable ? '禁用' : '启用' }}
                                        </el-tag>
                                    </div>
                                </el-form-item>
                            </div>
                        </div>

                        <div class="admin-edit-section mt-4">
                            <div class="admin-edit-section__header">
                                <div class="admin-edit-section__title">业务信息</div>
                            </div>
                            <div class="grid staff-edit-grid gap-x-8">
                                <el-form-item label="服务分类" prop="category_id">
                                    <el-cascader
                                        v-model="formData.category_id"
                                        :options="optionsData.categories"
                                        :props="{ value: 'id', label: 'name', checkStrictly: true, emitPath: false }"
                                        placeholder="选择服务分类"
                                        class="w-full"
                                    />
                                </el-form-item>
                                <el-form-item>
                                    <template #label>
                                        <span class="form-label">
                                            服务起价
                                            <el-tooltip
                                                content="价格由专属套餐最低价自动计算，请在「服务套餐」页签维护。"
                                                placement="top"
                                                :popper-style="labelTipStyle"
                                            >
                                                <el-icon class="label-tip-icon"><QuestionFilled /></el-icon>
                                            </el-tooltip>
                                        </span>
                                    </template>
                                    <el-input
                                        :model-value="displayPriceText || '暂未配置'"
                                        disabled
                                        class="w-full"
                                    />
                                </el-form-item>
                                <el-form-item label="从业年限" prop="experience_years">
                                    <el-input-number v-model="formData.experience_years" :min="0" :max="50" class="w-full" />
                                </el-form-item>
                                <el-form-item label="排序" prop="sort">
                                    <el-input-number v-model="formData.sort" :min="0" :max="9999" class="w-full" />
                                </el-form-item>
                                <el-form-item label="是否置顶" prop="is_top">
                                    <el-radio-group v-model="formData.is_top">
                                        <el-radio :value="1">是</el-radio>
                                        <el-radio :value="0">否</el-radio>
                                    </el-radio-group>
                                </el-form-item>
                                <el-form-item v-if="Number(formData.is_top) === 1" label="置顶权重" prop="top_sort">
                                    <el-input-number v-model="formData.top_sort" :min="0" :max="9999" class="w-full" />
                                </el-form-item>
                                <el-form-item label="是否推荐" prop="is_recommend">
                                    <el-radio-group v-model="formData.is_recommend">
                                        <el-radio :value="1">是</el-radio>
                                        <el-radio :value="0">否</el-radio>
                                    </el-radio-group>
                                </el-form-item>
                                <el-form-item label="状态" prop="status">
                                    <el-radio-group v-model="formData.status">
                                        <el-radio :value="1">启用</el-radio>
                                        <el-radio :value="0">禁用</el-radio>
                                    </el-radio-group>
                                </el-form-item>
                            </div>
                        </div>

                        <div class="admin-edit-section mt-4">
                            <div class="admin-edit-section__header">
                                <div class="admin-edit-section__title">补充说明</div>
                            </div>
                            <el-form-item label="列表页简介" prop="list_intro">
                                <div class="w-full">
                                    <el-input
                                        v-model="formData.list_intro"
                                        type="textarea"
                                        :rows="2"
                                        maxlength="36"
                                        show-word-limit
                                        placeholder="15~36 字，展示在小程序列表卡片"
                                    />
                                    <div class="staff-list-intro-preview">
                                        <el-avatar :src="formData.avatar" :size="36">
                                            {{ nameInitial }}
                                        </el-avatar>
                                        <div class="staff-list-intro-preview__main">
                                            <div class="staff-list-intro-preview__name">
                                                {{ formData.name || '服务人员姓名' }}
                                                <el-tag
                                                    v-if="Number(formData.is_top) === 1"
                                                    size="small"
                                                    type="danger"
                                                    effect="dark"
                                                    class="staff-top-tag"
                                                >
                                                    置顶
                                                </el-tag>
                                                <el-tag
                                                    v-if="Number(formData.is_recommend) === 1"
                                                    size="small"
                                                    type="warning"
                                                    effect="plain"
                                                >
                                                    推荐
                                                </el-tag>
                                            </div>
                                            <div
                                                class="staff-list-intro-preview__intro"
                                                :class="{ 'is-empty': !formData.list_intro }"
                                            >
                                                {{ formData.list_intro || '填写后将展示在小程序人员列表卡片中' }}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </el-form-item>
                            <el-form-item label="个人简介" prop="profile">
                                <el-input
                                    v-model="formData.profile"
                                    type="textarea"
                                    :rows="3"
                                    placeholder="请输入个人简介"
                                    maxlength="500"
                                    show-word-limit
                                />
                            </el-form-item>
                            <el-form-item class="!mb-0" label="服务说明" prop="service_desc">
                                <el-input
                                    v-model="formData.service_desc"
                                    type="textarea"
                                    :rows="3"
                                    placeholder="请输入服务说明"
                                    maxlength="1000"
                                    show-word-limit
                                />
                            </el-form-item>

                            <el-form-item class="mt-4 !mb-0" label="长图详情" prop="long_detail">
                                <long-detail-editor v-model="formData.long_detail" />
                            </el-form-item>
                        </div>

                        <div class="admin-edit-section mt-4">
                            <div class="admin-edit-section__header">
                                <div>
                                    <div class="admin-edit-section__title">月报素材</div>
                                    <div class="admin-edit-muted mt-1">执行榜使用头像素材，单王使用半身素材。</div>
                                </div>
                            </div>
                            <div class="grid staff-edit-grid gap-x-8">
                                <el-form-item label="头像素材">
                                    <material-picker v-model="formData.monthly_report_material.avatar_photo" :limit="1" />
                                </el-form-item>
                                <el-form-item label="半身素材">
                                    <material-picker v-model="formData.monthly_report_material.half_body_photo" :limit="1" />
                                </el-form-item>
                                <el-form-item label="英文名/拼音">
                                    <el-input
                                        v-model="formData.monthly_report_material.english_name"
                                        placeholder="用于月报英文名展示"
                                        maxlength="80"
                                    />
                                </el-form-item>
                                <el-form-item label="素材状态">
                                    <el-radio-group v-model="formData.monthly_report_material.status">
                                        <el-radio :value="1">启用</el-radio>
                                        <el-radio :value="0">停用</el-radio>
                                    </el-radio-group>
                                </el-form-item>
                            </div>
                        </div>

                    </el-tab-pane>

                    <el-tab-pane label="标签设置" name="tags">
                        <div class="admin-edit-section mb-4">
                            <div class="admin-edit-section__header flex items-center justify-between gap-2">
                                <div class="admin-edit-section__title">官方头衔标签</div>
                                <el-button
                                    v-if="canAssignAdminBadges && formData.badge_ids.length"
                                    type="primary"
                                    link
                                    @click="clearFormBadges"
                                >
                                    清空
                                </el-button>
                            </div>
                            <div v-if="canAssignAdminBadges" class="staff-badge-options">
                                <button
                                    v-for="badge in availableBadges"
                                    :key="badge.id"
                                    type="button"
                                    class="staff-badge-option"
                                    :class="{ 'is-active': formData.badge_ids.includes(badge.id) }"
                                    :aria-pressed="formData.badge_ids.includes(badge.id)"
                                    @click="toggleFormBadge(badge.id)"
                                >
                                    <StaffBadgePill
                                        :label="badge.name"
                                        :style-key="badge.style_key"
                                        :icon-key="badge.icon_key"
                                        size="md"
                                    />
                                </button>
                                <span v-if="!availableBadges.length" class="admin-edit-muted">暂无可选头衔</span>
                            </div>
                            <div v-else class="staff-badge-options">
                                <StaffBadgePill
                                    v-for="badge in detailAdminBadges"
                                    :key="badge.id"
                                    :label="badge.name"
                                    :style-key="badge.style_key"
                                    :icon-key="badge.icon_key"
                                    size="md"
                                />
                                <span v-if="!detailAdminBadges.length" class="admin-edit-muted">暂无官方头衔</span>
                            </div>
                        </div>

                        <div v-if="isEditing" class="admin-edit-section mb-4">
                            <div class="admin-edit-section__header flex items-center justify-between gap-2">
                                <div class="admin-edit-section__title">服务团队身份</div>
                                <el-button
                                    v-perms="['ops.staffTeam/lists']"
                                    type="primary"
                                    link
                                    @click="router.push({ path: staffTeamPath })"
                                >
                                    管理团队
                                </el-button>
                            </div>
                            <div class="staff-team-badge-row">
                                <StaffBadgePill
                                    v-if="detailTeamBadge"
                                    kind="team"
                                    :team-role="detailTeamBadge.role"
                                    :label="detailTeamBadge.label"
                                    size="md"
                                />
                                <span v-else class="admin-edit-muted">未加入服务团队</span>
                            </div>
                        </div>

                        <div class="admin-edit-section">
                            <div class="admin-edit-section__header">
                                <div class="admin-edit-section__title">风格特长标签</div>
                            </div>
                            <el-form-item class="staff-tag-form-item !mb-0" label="风格标签">
                                <el-checkbox-group v-model="formData.tag_ids" class="staff-tag-groups">
                                    <template v-if="Object.keys(groupedTags).length">
                                        <div v-for="(tags, type) in groupedTags" :key="type" class="staff-tag-block">
                                            <div class="staff-tag-block__title">{{ tagTypeLabelMap[Number(type)] || type }}</div>
                                            <div class="staff-tag-block__items">
                                                <el-checkbox
                                                    v-for="tag in tags"
                                                    :key="tag.id"
                                                    :value="tag.id"
                                                    :label="tag.name"
                                                />
                                            </div>
                                        </div>
                                    </template>
                                    <div v-else class="admin-edit-muted">请选择服务分类后再配置标签。</div>
                                </el-checkbox-group>
                            </el-form-item>
                        </div>
                    </el-tab-pane>

                    <el-tab-pane label="服务套餐" name="packages">
                        <div class="admin-edit-section">
                            <div class="admin-edit-toolbar">
                                <div>
                                    <div class="admin-edit-section__title">人员套餐</div>
                                </div>
                                <el-button type="primary" @click="openCreateStaffPackage">创建专属套餐</el-button>
                            </div>
                            <div class="staff-table-card mt-4">
                                <el-table :data="staffPackages" border>
                                    <el-table-column label="套餐名称" min-width="180">
                                        <template #default="{ row }">
                                            <div class="staff-entity">
                                                <span class="staff-entity__name">{{ row.name }}</span>
                                                <el-tag
                                                    v-if="Number(row.is_recommend) === 1"
                                                    type="warning"
                                                    size="small"
                                                    effect="plain"
                                                >
                                                    推荐
                                                </el-tag>
                                                <el-tag
                                                    v-if="Number(row.duration) > 0"
                                                    size="small"
                                                    effect="plain"
                                                >
                                                    {{ row.duration }}小时
                                                </el-tag>
                                            </div>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="地区价" min-width="150">
                                        <template #default="{ row }">
                                            <package-region-price-summary
                                                :region-prices="row.region_prices"
                                                empty-text="未配置"
                                                empty-class="text-warning text-xs"
                                            />
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="价格" width="150">
                                        <template #default="{ row }">
                                            <span class="staff-price">¥{{ formatMoney(row.price) }}</span>
                                            <span
                                                v-if="Number(row.original_price) > Number(row.price)"
                                                class="staff-price-original"
                                            >
                                                ¥{{ formatMoney(row.original_price) }}
                                            </span>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="附加项" width="100">
                                        <template #default="{ row }">
                                            <span v-if="row.addon_ids?.length">{{ row.addon_ids.length }} 项</span>
                                            <span v-else class="admin-edit-muted">未关联</span>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="状态" width="95">
                                        <template #default="{ row }">
                                            <el-switch
                                                :model-value="Number(row.is_show) === 1"
                                                :loading="packageStatusLoadingId === row.id"
                                                @change="toggleStaffPackageStatus(row)"
                                            />
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="操作" width="140">
                                        <template #default="{ row }">
                                            <el-button type="primary" link @click="openEditStaffPackage(row)">编辑</el-button>
                                            <el-button class="staff-secondary-action" type="danger" link @click="deleteStaffPackage(row)">
                                                删除
                                            </el-button>
                                        </template>
                                    </el-table-column>
                                </el-table>
                            </div>
                        </div>

                        <div class="admin-edit-section mt-6">
                            <div class="admin-edit-toolbar">
                                <div>
                                    <div class="admin-edit-section__title">预约附加项</div>
                                </div>
                                <el-button type="primary" @click="openCreateStaffAddon">新增附加项</el-button>
                            </div>
                            <div class="staff-table-card mt-4">
                                <el-table :data="staffAddons" border>
                                    <el-table-column label="展示图" width="80">
                                        <template #default="{ row }">
                                            <div class="staff-addon-thumb">
                                                <el-image
                                                    v-if="row.image"
                                                    :src="row.image"
                                                    fit="cover"
                                                    :preview-src-list="[row.image]"
                                                    preview-teleported
                                                />
                                                <div v-else class="staff-addon-thumb__placeholder">
                                                    <icon name="el-icon-Picture" size="14px" />
                                                </div>
                                            </div>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="附加项名称" min-width="200">
                                        <template #default="{ row }">
                                            <div class="staff-entity__title">
                                                <span class="staff-entity__name">{{ row.name }}</span>
                                                <el-tag
                                                    v-if="Number(row.is_recommend) === 1"
                                                    type="warning"
                                                    size="small"
                                                    effect="plain"
                                                >
                                                    推荐
                                                </el-tag>
                                            </div>
                                            <div v-if="row.description" class="staff-entity__desc">
                                                {{ row.description }}
                                            </div>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="价格" width="150">
                                        <template #default="{ row }">
                                            <span class="staff-price">¥{{ formatMoney(row.price) }}</span>
                                            <span
                                                v-if="Number(row.original_price) > Number(row.price)"
                                                class="staff-price-original"
                                            >
                                                ¥{{ formatMoney(row.original_price) }}
                                            </span>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="适用套餐" width="110">
                                        <template #default="{ row }">
                                            <span v-if="row.package_ids?.length">{{ row.package_ids.length }} 个</span>
                                            <span v-else class="admin-edit-muted">未关联</span>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="排序" prop="sort" width="80" />
                                    <el-table-column label="状态" width="95">
                                        <template #default="{ row }">
                                            <el-switch
                                                :model-value="Number(row.is_show) === 1"
                                                :loading="addonStatusLoadingId === row.id"
                                                @change="toggleStaffAddonStatus(row)"
                                            />
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="操作" width="140">
                                        <template #default="{ row }">
                                            <el-button type="primary" link @click="openEditStaffAddon(row)">编辑</el-button>
                                            <el-button class="staff-secondary-action" type="danger" link @click="deleteStaffAddon(row)">
                                                删除
                                            </el-button>
                                        </template>
                                    </el-table-column>
                                </el-table>
                            </div>
                        </div>
                    </el-tab-pane>

                    <el-tab-pane label="轮播图配置" name="banner">
                        <div class="admin-edit-section">
                            <div class="admin-edit-toolbar">
                                <div>
                                    <div class="admin-edit-section__title">轮播基础配置</div>
                                </div>
                                <el-button type="primary" @click="saveBannerConfig">保存配置</el-button>
                            </div>
                            <div class="grid staff-edit-grid gap-x-8 mt-4">
                                <el-form-item label="展示模式">
                                    <el-radio-group v-model="bannerConfig.banner_mode">
                                        <el-radio :value="1">小图模式</el-radio>
                                        <el-radio :value="2">大图模式</el-radio>
                                    </el-radio-group>
                                </el-form-item>
                                <el-form-item label="指示器样式">
                                    <el-select v-model="bannerConfig.banner_indicator_style" class="w-full">
                                        <el-option label="圆点" :value="1" />
                                        <el-option label="数字" :value="2" />
                                        <el-option label="进度条" :value="3" />
                                        <el-option label="长条形" :value="4" />
                                        <el-option label="无" :value="0" />
                                    </el-select>
                                </el-form-item>
                                <el-form-item v-if="bannerConfig.banner_mode === 1" label="小图初始高度">
                                    <el-input-number
                                        v-model="bannerConfig.banner_small_height"
                                        :min="200"
                                        :max="800"
                                        class="w-full"
                                    >
                                        <template #append>rpx</template>
                                    </el-input-number>
                                </el-form-item>
                                <el-form-item :label="bannerConfig.banner_mode === 1 ? '展开后高度' : '固定高度'">
                                    <el-input-number
                                        v-model="bannerConfig.banner_large_height"
                                        :min="300"
                                        :max="1600"
                                        class="w-full"
                                    >
                                        <template #append>rpx</template>
                                    </el-input-number>
                                </el-form-item>
                                <el-form-item label="自动轮播">
                                    <el-switch v-model="bannerConfig.banner_autoplay" :active-value="1" :inactive-value="0" />
                                </el-form-item>
                                <el-form-item v-if="bannerConfig.banner_autoplay === 1" label="轮播间隔">
                                    <el-input-number
                                        v-model="bannerConfig.banner_interval"
                                        :min="1000"
                                        :max="10000"
                                        :step="500"
                                        class="w-full"
                                    >
                                        <template #append>毫秒</template>
                                    </el-input-number>
                                </el-form-item>
                            </div>
                        </div>

                        <div class="admin-edit-section mt-4">
                            <div class="admin-edit-toolbar">
                                <div>
                                    <div class="admin-edit-section__title">轮播图列表</div>
                                </div>
                                <el-button type="primary" @click="openAddBanner">添加轮播图</el-button>
                            </div>
                            <div class="staff-table-card mt-4">
                                <el-table :data="bannerList" border row-key="id">
                                    <el-table-column label="排序" width="60">
                                        <template #default="{ $index }">{{ $index + 1 }}</template>
                                    </el-table-column>
                                    <el-table-column label="预览" width="120">
                                        <template #default="{ row }">
                                            <el-image
                                                v-if="row.type === 1"
                                                :src="row.file_url"
                                                fit="cover"
                                                style="width: 80px; height: 60px"
                                                :preview-src-list="[row.file_url]"
                                            />
                                            <div v-else class="relative">
                                                <el-image
                                                    :src="row.cover_url"
                                                    fit="cover"
                                                    style="width: 80px; height: 60px"
                                                />
                                                <el-icon class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 text-white text-2xl">
                                                    <VideoPlay />
                                                </el-icon>
                                            </div>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="类型" width="100">
                                        <template #default="{ row }">
                                            <el-tag :type="row.type === 1 ? 'success' : 'warning'">
                                                {{ row.type === 1 ? '图片' : '视频' }}
                                            </el-tag>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="视频自动播放" width="120">
                                        <template #default="{ row }">
                                            <span v-if="row.type === 2">
                                                <el-tag :type="row.is_autoplay ? 'success' : 'info'">
                                                    {{ row.is_autoplay ? '是' : '否' }}
                                                </el-tag>
                                            </span>
                                            <span v-else class="admin-edit-muted">-</span>
                                        </template>
                                    </el-table-column>
                                    <el-table-column label="操作" width="200">
                                        <template #default="{ row, $index }">
                                            <el-button type="primary" link @click="openEditBanner(row)">编辑</el-button>
                                            <el-button class="staff-secondary-action" type="danger" link @click="deleteBanner(row)">
                                                删除
                                            </el-button>
                                            <el-button
                                                v-if="$index > 0"
                                                type="primary"
                                                link
                                                @click="moveBanner($index, 'up')"
                                            >
                                                上移
                                            </el-button>
                                            <el-button
                                                v-if="$index < bannerList.length - 1"
                                                type="primary"
                                                link
                                                @click="moveBanner($index, 'down')"
                                            >
                                                下移
                                            </el-button>
                                        </template>
                                    </el-table-column>
                                </el-table>
                            </div>
                        </div>
                    </el-tab-pane>

                    <el-tab-pane label="档期确认函" name="schedule-letter">
                        <div v-if="!route.query.id" class="admin-edit-section">
                            <el-empty description="请先保存服务人员基础信息" :image-size="88" />
                        </div>
                        <div v-else class="schedule-letter-layout">
                            <div class="admin-edit-section schedule-letter-sidebar">
                                <div class="schedule-letter-sidebar__head">
                                    <div>
                                        <div class="admin-edit-section__title">模板版本</div>
                                        <div class="admin-edit-muted">{{ scheduleLetterActiveVersions.length }} 个启用模板</div>
                                    </div>
                                    <el-switch
                                        v-model="scheduleLetterShowDisabled"
                                        size="small"
                                        active-text="含停用"
                                        @change="loadScheduleConfirmLetterConfig(scheduleLetterForm.config_id)"
                                    />
                                </div>
                                <div class="schedule-letter-template-list">
                                    <button
                                        v-for="item in scheduleLetterVisibleVersions"
                                        :key="item.config_id"
                                        type="button"
                                        :class="[
                                            'schedule-letter-template',
                                            {
                                                'schedule-letter-template--active': Number(item.config_id) === Number(scheduleLetterForm.config_id),
                                                'schedule-letter-template--disabled': Number(item.status) !== 1,
                                            },
                                        ]"
                                        @click="loadScheduleConfirmLetterConfig(Number(item.config_id))"
                                    >
                                        <span class="schedule-letter-template__main">
                                            <span class="schedule-letter-template__name">{{ item.template_name || '未命名模板' }}</span>
                                            <span class="schedule-letter-template__desc">
                                                模板 v{{ item.template_version || 1 }} · 排序 {{ item.sort || 0 }}
                                            </span>
                                        </span>
                                        <span class="schedule-letter-template__tags">
                                            <el-tag v-if="Number(item.is_default) === 1" size="small" type="warning">默认</el-tag>
                                            <el-tag v-if="Number(item.status) !== 1" size="small" type="info">停用</el-tag>
                                        </span>
                                    </button>
                                </div>
                                <div class="schedule-letter-sidebar__actions">
                                    <el-button class="w-full" @click="createScheduleConfirmLetterTemplate">新增模板</el-button>
                                    <el-button class="w-full" :disabled="!scheduleLetterForm.config_id" @click="copyScheduleConfirmLetterTemplate">
                                        复制当前
                                    </el-button>
                                </div>
                            </div>

                            <div class="admin-edit-section schedule-letter-form schedule-letter-form--wide">
                                <el-alert
                                    v-if="scheduleLetterForm.config_id && Number(scheduleLetterForm.status) !== 1"
                                    class="mb-4"
                                    type="warning"
                                    :closable="false"
                                    show-icon
                                    title="当前模板已停用"
                                >
                                    <template #default>
                                        <el-button type="primary" link @click="enableScheduleConfirmLetterTemplate">
                                            重新启用
                                        </el-button>
                                    </template>
                                </el-alert>
                                <div class="admin-edit-toolbar">
                                    <div>
                                        <div class="admin-edit-section__title">档期确认函设计</div>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <el-button :loading="scheduleLetterLoading" @click="loadScheduleConfirmLetterConfig(scheduleLetterForm.config_id)">
                                            刷新
                                        </el-button>
                                        <el-button
                                            :disabled="!scheduleLetterForm.config_id || Number(scheduleLetterForm.is_default) === 1"
                                            @click="setDefaultScheduleConfirmLetterTemplate"
                                        >
                                            设为默认
                                        </el-button>
                                        <el-button
                                            type="danger"
                                            plain
                                            :disabled="!scheduleLetterForm.config_id || scheduleLetterActiveVersions.length <= 1"
                                            @click="disableScheduleConfirmLetterTemplate"
                                        >
                                            停用
                                        </el-button>
                                        <el-button type="primary" :loading="scheduleLetterSaving" @click="saveScheduleConfirmLetter">
                                            保存配置
                                        </el-button>
                                    </div>
                                </div>
                                <el-form class="schedule-letter-meta mt-4" label-width="76px">
                                    <el-form-item label="模板名称">
                                        <el-input
                                            v-model="scheduleLetterForm.template_name"
                                            maxlength="40"
                                            placeholder="请输入模板名称"
                                        />
                                    </el-form-item>
                                    <el-form-item label="排序">
                                        <el-input-number v-model="scheduleLetterForm.sort" :min="0" :max="9999" />
                                    </el-form-item>
                                </el-form>
                                <div class="schedule-letter-preview">
                                    <div class="schedule-letter-preview__head">
                                        <div>
                                            <div class="admin-edit-section__title">服务端导出预览</div>
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            <el-button
                                                :loading="scheduleLetterPreviewLoading"
                                                @click="refreshScheduleConfirmLetterPreview"
                                            >
                                                生成服务端导出预览
                                            </el-button>
                                            <el-button
                                                v-if="scheduleLetterPreviewImage"
                                                type="primary"
                                                link
                                                @click="scheduleLetterPreviewVisible = true"
                                            >
                                                放大查看
                                            </el-button>
                                            <el-button
                                                v-if="scheduleLetterPreviewImage"
                                                type="primary"
                                                link
                                                @click="downloadScheduleLetterPreview"
                                            >
                                                下载图片
                                            </el-button>
                                        </div>
                                    </div>
                                    <div v-if="scheduleLetterPreviewImage" class="schedule-letter-preview__body">
                                        <el-image
                                            :src="scheduleLetterPreviewImage"
                                            fit="contain"
                                            class="schedule-letter-preview__image"
                                            :preview-src-list="[scheduleLetterPreviewImage]"
                                            preview-teleported
                                            alt="服务端导出预览"
                                        />
                                    </div>
                                    <el-empty
                                        v-else
                                        description="点击「生成服务端导出预览」查看真机出图效果"
                                        :image-size="72"
                                    />
                                </div>
                                <schedule-confirm-letter-designer
                                    v-model="scheduleLetterForm.design_config"
                                    class="mt-4"
                                    :preview-snapshot="scheduleLetterPreviewSnapshot"
                                />
                            </div>
                        </div>
                    </el-tab-pane>
                </el-tabs>
            </el-form>
        </el-card>
        <footer-btns class="staff-edit-footer">
            <el-button
                v-if="activeTab === 'schedule-letter'"
                type="primary"
                :loading="scheduleLetterSaving"
                @click="saveScheduleConfirmLetter"
            >
                保存确认函配置
            </el-button>
            <el-button v-else type="primary" @click="handleSave">保存</el-button>
        </footer-btns>

        <package-form-drawer
            v-model="showPackageDrawer"
            mode="staff"
            options-api-scene="service"
            :addons="staffAddons"
            :initial-data="editingPackage"
            :saving="packageSaving"
            @submit="submitStaffPackage"
        />
        <addon-form-drawer
            v-model="showAddonDrawer"
            mode="staff"
            :packages="staffPackages"
            :initial-data="editingAddon"
            :saving="addonSaving"
            @submit="submitStaffAddon"
        />

        <!-- 轮播图添加/编辑弹窗 -->
        <el-dialog
            v-model="showBannerDialog"
            :title="isEditingBanner ? '编辑轮播图' : '添加轮播图'"
            width="600px"
            class="staff-edit-dialog"
            @closed="resetBannerForm"
        >
            <el-form
                ref="bannerFormRef"
                :model="bannerForm"
                :rules="bannerRules"
                label-width="100px"
            >
                <el-form-item label="类型" prop="type">
                    <el-radio-group v-model="bannerForm.type">
                        <el-radio :value="1">图片</el-radio>
                        <el-radio :value="2">视频</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="文件" prop="file_url">
                    <material-picker
                        v-model="bannerForm.file_url"
                        :limit="1"
                        :type="bannerForm.type === 1 ? 'image' : 'video'"
                    />
                </el-form-item>
                <el-form-item v-if="bannerForm.type === 2" label="封面图" prop="cover_url">
                    <material-picker v-model="bannerForm.cover_url" :limit="1" type="image" />
                </el-form-item>
                <el-form-item v-if="bannerForm.type === 2" label="自动播放">
                    <el-switch v-model="bannerForm.is_autoplay" :active-value="1" :inactive-value="0" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="showBannerDialog = false">取消</el-button>
                <el-button type="primary" @click="submitBanner">确定</el-button>
            </template>
        </el-dialog>

        <!-- 后台账号凭证弹窗 -->
        <el-dialog
            v-model="credentialDialogVisible"
            title="后台账号信息"
            width="420px"
            class="staff-edit-dialog"
            @close="handleCredentialClose"
        >
            <div class="admin-edit-tip-block">
                <div class="admin-edit-tip-block__title">安全提示</div>
                <div class="admin-edit-muted">请及时保存账号与密码。</div>
            </div>
            <div class="space-y-3 mt-4">
                <el-alert type="warning" show-icon :closable="false">
                    <template #title>请及时保存账号与密码</template>
                    <template #default>关闭后密码不会再次展示，可通过“重置密码”重新生成。</template>
                </el-alert>
                <el-descriptions :column="1" border>
                    <el-descriptions-item label="账号">{{ credentialData.account }}</el-descriptions-item>
                    <el-descriptions-item label="密码">{{ credentialData.password }}</el-descriptions-item>
                </el-descriptions>
            </div>
            <template #footer>
                <el-button type="primary" @click="handleCredentialClose">我已记录</el-button>
            </template>
        </el-dialog>

        <!-- 服务端导出预览弹窗 -->
        <el-dialog
            v-model="scheduleLetterPreviewVisible"
            title="服务端导出预览"
            width="560px"
            class="staff-edit-dialog"
            destroy-on-close
        >
            <div class="flex justify-center">
                <el-image
                    v-if="scheduleLetterPreviewImage"
                    :src="scheduleLetterPreviewImage"
                    fit="contain"
                    class="schedule-letter-preview__dialog-image"
                    :preview-src-list="[scheduleLetterPreviewImage]"
                    preview-teleported
                />
                <el-empty v-else description="暂无预览图" :image-size="72" />
            </div>
            <template #footer>
                <el-button @click="scheduleLetterPreviewVisible = false">关闭</el-button>
                <el-button v-if="scheduleLetterPreviewImage" type="primary" @click="downloadScheduleLetterPreview">
                    下载图片
                </el-button>
            </template>
        </el-dialog>
    </admin-page-shell>
</template>

<script lang="ts" setup name="staffListsEdit">
import type { FormInstance } from 'element-plus'

import { getUserDetail,getUserList } from '@/api/consumer'
import {
    staffAdd,
    staffBadgeAll,
    staffBannerAdd,
    staffBannerDelete,
    staffBannerEdit,
    staffBannerList,
    staffBannerSort,
    staffBannerUpdateConfig,
    staffCreateAddon,
    staffCreatePackage,
    staffDeleteAddon,
    staffDeletePackage,
    staffDetail,
    staffEdit,
    staffGetAddonConfig,
    staffGetPackageConfig,
    staffResetAdminPassword,
    staffScheduleConfirmLetterConfig,
    staffScheduleConfirmLetterCopy,
    staffScheduleConfirmLetterDisable,
    staffScheduleConfirmLetterEnable,
    staffScheduleConfirmLetterPreview,
    staffScheduleConfirmLetterSave,
    staffScheduleConfirmLetterSetDefault,
    staffUpdateAddon,
    staffUpdatePackageConfig,
    staffUpdateStaffPackage} from '@/api/staff'
import AccountBinding from '@/components/account-binding/index.vue'
import bindingRequest from '@/utils/request'
const bindingAdminOptions = ref<any[]>([])
const loadAdminOptions = async (visible: boolean) => {
    if (visible) bindingAdminOptions.value = await bindingRequest.get({ url: '/auth.admin/all' })
}
import { QuestionFilled, VideoPlay } from '@element-plus/icons-vue'
import { ElMessage } from 'element-plus'

import { formatMoney } from '@shared/utils/format'
import { categoryTree, styleTagAll } from '@/api/service'
import AddonFormDrawer from '@/components/service/addon-form-drawer.vue'
import PackageFormDrawer from '@/components/service/package-form-drawer.vue'
import PackageRegionPriceSummary from '@/components/service/package-region-price-summary.vue'
import StaffBadgePill from '@/components/staff-badge-pill/index.vue'
import LongDetailEditor from '@/components/staff/long-detail-editor.vue'
import ScheduleConfirmLetterDesigner from '@/components/staff/schedule-confirm-letter-designer.vue'
import { useDictOptions } from '@/hooks/useDictOptions'
import useMultipleTabs from '@/hooks/useMultipleTabs'
import { getRoutePath } from '@/router'
import useUserStore from '@/stores/modules/user'
import feedback from '@/utils/feedback'

const route = useRoute()
const router = useRouter()
const { removeTab } = useMultipleTabs()
const isEditing = computed(() => Boolean(route.query.id))
const labelTipStyle = { maxWidth: '320px', lineHeight: '1.6' }
const formRef = shallowRef<FormInstance>()
const bannerFormRef = shallowRef<FormInstance>()
const activeTab = ref('basic')
const showPackageDrawer = ref(false)
const showAddonDrawer = ref(false)
const showBannerDialog = ref(false)
const credentialDialogVisible = ref(false)
const pendingBack = ref(false)
const isEditingBanner = ref(false)
const packageSaving = ref(false)
const addonSaving = ref(false)
const packageStatusLoadingId = ref<number | null>(null)
const addonStatusLoadingId = ref<number | null>(null)
const editingPackage = ref<Record<string, any> | null>(null)
const editingAddon = ref<Record<string, any> | null>(null)
const staffSn = ref('')
const displayPriceText = ref('')
const groupedTags = ref<Record<string, any[]>>({})
const availableBadges = ref<any[]>([])
const detailAdminBadges = ref<any[]>([])
const detailTeamBadge = ref<any>(null)
const userStore = useUserStore()
const staffTeamPath = computed(() => getRoutePath('ops.staffTeam/lists') || '/service/team')
const canAssignAdminBadges = computed(() => {
    const perms = userStore.perms || []
    const permitted =
        perms.includes('*') ||
        perms.includes('ops.staff/batchAssignBadges') ||
        perms.includes('ops.staffBadge/edit')
    const isStaffAccount = Number(userStore.userInfo?.staff_id || 0) > 0
    return permitted && !isStaffAccount
})
const staffPackages = ref<any[]>([])  // 专属套餐列表
const staffAddons = ref<any[]>([])  // 附加项列表
const bannerList = ref<any[]>([])  // 轮播图列表
const scheduleLetterLoading = ref(false)
const scheduleLetterSaving = ref(false)
const scheduleLetterShowDisabled = ref(true)
const scheduleLetterVersions = ref<any[]>([])
const userOptions = ref<{ id: number; label: string; raw: any }[]>([])
const userLoading = ref(false)
let userSearchTimer: number | undefined
const adminInfo = reactive({
    account: '',
    disable: 0
})
const credentialData = reactive({
    account: '',
    password: ''
})

const formData = reactive({
    id: '',
    user_id: 0,
    admin_id: 0,
    name: '',
    avatar: '',
    mobile: '',
    category_id: '',
    experience_years: 0,
    list_intro: '',
    profile: '',
    service_desc: '',
    long_detail: '',
    sort: 0,
    is_top: 0,
    top_sort: 0,
    is_recommend: 0,
    status: 1,
    tag_ids: [] as number[],
    badge_ids: [] as number[],
    packages: [] as any[],
    monthly_report_material: {
        id: 0,
        avatar_photo: '',
        half_body_photo: '',
        english_name: '',
        status: 1
    }
})

const showCredentials = (payload: any, backAfter = false) => {
    if (!payload?.admin_account || !payload?.admin_password) {
        return
    }
    credentialData.account = payload.admin_account
    credentialData.password = payload.admin_password
    credentialDialogVisible.value = true
    pendingBack.value = backAfter
}

const handleCredentialClose = () => {
    credentialDialogVisible.value = false
    if (pendingBack.value) {
        pendingBack.value = false
        removeTab()
        router.back()
    }
}

const validateUserId = (_rule: any, value: any, callback: (error?: Error) => void) => {
    if (route.query.id) {
        callback()
        return
    }
    const userId = Number(value)
    if (!userId || userId <= 0) {
        callback(new Error('请选择系统用户'))
        return
    }
    callback()
}

const buildUserLabel = (user: any) => {
    const name = user.nickname || user.account || `用户${user.id}`
    const mobile = user.mobile || user.account || '-'
    return `${name}（${mobile} / ID:${user.id}）`
}

const toUserOptions = (list: any[]) => {
    return list
        .filter((item) => item && item.id)
        .map((item) => ({
            id: item.id,
            label: buildUserLabel(item),
            raw: item
        }))
}

const ensureUserOption = (user: any) => {
    if (!user?.id) {
        return
    }
    if (!userOptions.value.some((item) => item.id === user.id)) {
        userOptions.value.unshift({
            id: user.id,
            label: buildUserLabel(user),
            raw: user
        })
    }
}

const fetchUserOptions = async (query: string) => {
    const keyword = query.trim()
    if (!keyword) {
        userOptions.value = []
        return
    }
    userLoading.value = true
    try {
        const res = await getUserList({ keyword, page_no: 1, page_size: 20 })
        const lists = res?.lists ?? res?.data?.lists ?? res?.data ?? res ?? []
        userOptions.value = Array.isArray(lists) ? toUserOptions(lists) : []
    } catch (e) {
        userOptions.value = []
    } finally {
        userLoading.value = false
    }
}

const remoteUserSearch = (query: string) => {
    if (userSearchTimer) {
        window.clearTimeout(userSearchTimer)
    }
    const keyword = query.trim()
    if (!keyword) {
        userOptions.value = []
        return
    }
    userSearchTimer = window.setTimeout(() => {
        fetchUserOptions(keyword)
    }, 300)
}

const loadCurrentUserOption = async () => {
    const userId = Number(formData.user_id)
    if (!userId) {
        return
    }
    try {
        const res = await getUserDetail({ id: userId })
        const user = res?.data ?? res
        ensureUserOption(user)
    } catch (e) {
        // 忽略加载失败，避免阻断编辑
    }
}

const normalizeMonthlyReportMaterial = (material: any = {}) => ({
    id: Number(material?.id || 0),
    avatar_photo: material?.avatar_photo || '',
    half_body_photo: material?.half_body_photo || '',
    english_name: material?.english_name || '',
    status: Number(material?.status ?? 1)
})

// 轮播图配置
const bannerConfig = reactive({
    banner_mode: 1,
    banner_small_height: 400,
    banner_large_height: 600,
    banner_indicator_style: 1,
    banner_autoplay: 1,
    banner_interval: 3000
})

// 轮播图表单
const bannerForm = reactive({
    id: 0,
    type: 1,
    file_url: '',
    cover_url: '',
    is_autoplay: 0
})

const scheduleLetterPreviewImage = ref('')
const scheduleLetterPreviewLoading = ref(false)
const scheduleLetterPreviewVisible = ref(false)
const scheduleLetterPreviewSnapshot = ref<any>({
    service_date_label: '2026年08月18日',
    customer_alias: '张姓新人',
    service_name: '婚礼跟拍',
    city_label: '杭州 西湖区',
    staff_name: '服务人员',
    variables: {
        service_date_label: '2026年08月18日',
        customer_alias: '张姓新人',
        service_name: '婚礼跟拍',
        city_label: '杭州 西湖区',
        staff_name: '服务人员'
    }
})

const scheduleLetterForm = reactive<any>({
    config_id: 0,
    template_name: '默认海报',
    template_version: 1,
    is_default: 1,
    status: 1,
    sort: 0,
    design_version: 'staff-schedule-designer-v2',
    design_config: {
        canvas: { width: 1080, height: 1920 },
        background: { type: 'color', color: '#191713', image: '', opacity: 1 },
        layers: []
    }
})

const scheduleLetterVisibleVersions = computed(() =>
    scheduleLetterVersions.value.filter((item) => scheduleLetterShowDisabled.value || Number(item.status) === 1)
)

const scheduleLetterActiveVersions = computed(() =>
    scheduleLetterVersions.value.filter((item) => Number(item.status) === 1)
)

const rules = reactive({
    user_id: [{ validator: validateUserId, trigger: 'blur' }],
    name: [{ required: true, message: '请输入姓名', trigger: 'blur' }],
    category_id: [{ required: true, message: '请选择服务分类', trigger: 'change' }]
})

const bannerRules = reactive({
    type: [{ required: true, message: '请选择类型', trigger: 'change' }],
    file_url: [{ required: true, message: '请上传文件', trigger: 'change' }],
    cover_url: [
        {
            validator: (_rule: any, value: any, callback: (error?: Error) => void) => {
                if (bannerForm.type === 2 && !value) {
                    callback(new Error('视频需要上传封面图'))
                } else {
                    callback()
                }
            },
            trigger: 'change'
        }
    ]
})

const tagTypeLabelMap: Record<number, string> = {
    1: '风格',
    2: '特长',
    3: '其他'
}

const { optionsData } = useDictOptions<{
    categories: any[]
}>({
    categories: {
        api: categoryTree
    }
})

const findCategoryLabel = (options: any[], targetId: number): string => {
    for (const item of options) {
        if (Number(item.id) === targetId) {
            return String(item.name || '')
        }
        const children = Array.isArray(item.children) ? item.children : []
        if (children.length) {
            const childLabel = findCategoryLabel(children, targetId)
            if (childLabel) {
                return childLabel
            }
        }
    }
    return ''
}

const categoryLabel = computed(() => {
    const categoryId = Number(formData.category_id)
    if (!categoryId) {
        return '未设置服务分类'
    }
    return findCategoryLabel(optionsData.categories || [], categoryId) || '未设置服务分类'
})

const nameInitial = computed(() => String(formData.name || '人').slice(0, 1))

const completenessItems = computed(() => [
    { key: 'list_intro', label: '列表简介', done: Boolean(formData.list_intro.trim()) },
    { key: 'profile', label: '个人简介', done: Boolean(formData.profile.trim()) },
    { key: 'tags', label: '风格标签', done: formData.tag_ids.length > 0 },
    { key: 'packages', label: '专属套餐', done: staffPackages.value.length > 0 },
    { key: 'banner', label: '主页轮播', done: bannerList.value.length > 0 }
])

const syncSelectedTags = (tagsByType: Record<string, any[]>) => {
    const availableIds = new Set<number>()
    Object.values(tagsByType).forEach((list) => {
        list.forEach((tag) => {
            if (tag?.id) {
                availableIds.add(Number(tag.id))
            }
        })
    })
    if (formData.tag_ids.length) {
        formData.tag_ids = formData.tag_ids.filter((id) => availableIds.has(Number(id)))
    }
}

// 获取标签列表（分组）
const getTags = async () => {
    const categoryId = Number(formData.category_id)
    if (!categoryId) {
        groupedTags.value = {}
        formData.tag_ids = []
        return
    }
    const res = await styleTagAll({ group_by_type: 1, category_id: categoryId })
    groupedTags.value = res || {}
    syncSelectedTags(groupedTags.value)
}

// 获取官方头衔列表
const loadBadges = async () => {
    if (!canAssignAdminBadges.value) {
        availableBadges.value = []
        return
    }
    try {
        const res = await staffBadgeAll({ category_id: Number(formData.category_id) || 0 })
        availableBadges.value = Array.isArray(res) ? res : []
    } catch {
        availableBadges.value = []
    }
    const allowedIds = new Set(availableBadges.value.map((item) => Number(item.id)))
    if (formData.badge_ids.length) {
        formData.badge_ids = formData.badge_ids.filter((id) => allowedIds.has(Number(id)))
    }
}

const toggleFormBadge = (id: number) => {
    const index = formData.badge_ids.indexOf(id)
    if (index > -1) {
        formData.badge_ids.splice(index, 1)
    } else {
        formData.badge_ids.push(id)
    }
}

const clearFormBadges = () => {
    formData.badge_ids = []
}

// 获取轮播图列表
const getBannerList = async () => {
    if (!route.query.id) return
    try {
        const res = await staffBannerList({ staff_id: route.query.id })
        bannerList.value = res || []
    } catch (e) {
        console.error('获取轮播图列表失败', e)
    }
}

// 加载轮播图配置
const loadBannerConfig = (data: any) => {
    if (data.banner_mode !== undefined) {
        bannerConfig.banner_mode = data.banner_mode
    }
    if (data.banner_small_height !== undefined) {
        bannerConfig.banner_small_height = data.banner_small_height
    }
    if (data.banner_large_height !== undefined) {
        bannerConfig.banner_large_height = data.banner_large_height
    }
    if (data.banner_indicator_style !== undefined) {
        bannerConfig.banner_indicator_style = data.banner_indicator_style
    }
    if (data.banner_autoplay !== undefined) {
        bannerConfig.banner_autoplay = data.banner_autoplay
    }
    if (data.banner_interval !== undefined) {
        bannerConfig.banner_interval = data.banner_interval
    }
}

const assignScheduleConfirmLetterConfig = (data: any) => {
    Object.assign(scheduleLetterForm, {
        config_id: Number(data?.config_id || 0),
        template_name: data?.template_name || '默认海报',
        template_version: Number(data?.template_version || 1),
        is_default: Number(data?.is_default ?? 1),
        status: Number(data?.status ?? 1),
        sort: Number(data?.sort || 0),
        design_version: data?.design_version || 'staff-schedule-designer-v2',
        design_config: data?.design_config || scheduleLetterForm.design_config
    })
    if (Array.isArray(data?.versions)) {
        scheduleLetterVersions.value = data.versions
    }
}

const buildScheduleConfirmLetterPayload = () => ({
    config_id: scheduleLetterForm.config_id,
    template_name: scheduleLetterForm.template_name,
    sort: scheduleLetterForm.sort,
    is_default: scheduleLetterForm.is_default,
    design_version: scheduleLetterForm.design_version,
    design_config: scheduleLetterForm.design_config,
    staff_id: Number(route.query.id || 0)
})

const refreshScheduleConfirmLetterPreview = async () => {
    if (!route.query.id) {
        return
    }
    scheduleLetterPreviewLoading.value = true
    try {
        const data = await staffScheduleConfirmLetterPreview(buildScheduleConfirmLetterPayload())
        scheduleLetterPreviewSnapshot.value = data?.preview?.rendered_snapshot || scheduleLetterPreviewSnapshot.value
        scheduleLetterPreviewImage.value = data?.preview?.image_data_url || ''
    } catch (e: any) {
        ElMessage.error(e.message || '预览失败')
    } finally {
        scheduleLetterPreviewLoading.value = false
    }
}

const downloadScheduleLetterPreview = () => {
    if (!scheduleLetterPreviewImage.value) {
        return
    }
    const link = document.createElement('a')
    link.href = scheduleLetterPreviewImage.value
    link.download = `档期确认函-${scheduleLetterForm.template_name || '模板'}.png`
    link.click()
}

const enableScheduleConfirmLetterTemplate = async () => {
    if (!route.query.id || !scheduleLetterForm.config_id) {
        return
    }
    try {
        const data = await staffScheduleConfirmLetterEnable({
            staff_id: Number(route.query.id || 0),
            config_id: scheduleLetterForm.config_id
        })
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
        ElMessage.success('模板已重新启用')
    } catch (e: any) {
        ElMessage.error(e.message || '启用失败')
    }
}

const loadScheduleConfirmLetterConfig = async (configId = Number(scheduleLetterForm.config_id || 0)) => {
    if (!route.query.id) {
        return
    }
    scheduleLetterLoading.value = true
    try {
        const data = await staffScheduleConfirmLetterConfig({
            staff_id: route.query.id,
            config_id: configId,
            include_disabled: scheduleLetterShowDisabled.value ? 1 : 0
        })
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
    } catch (e: any) {
        ElMessage.error(e.message || '档期确认函配置加载失败')
    } finally {
        scheduleLetterLoading.value = false
    }
}

const createScheduleConfirmLetterTemplate = async () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    scheduleLetterSaving.value = true
    try {
        const data = await staffScheduleConfirmLetterSave({
            staff_id: Number(route.query.id || 0),
            config_id: 0,
            template_name: '新海报模板',
            design_version: 'staff-schedule-designer-v2'
        })
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
        ElMessage.success('模板已创建')
    } catch (e: any) {
        ElMessage.error(e.message || '创建失败')
    } finally {
        scheduleLetterSaving.value = false
    }
}

const copyScheduleConfirmLetterTemplate = async () => {
    if (!route.query.id || !scheduleLetterForm.config_id) {
        return
    }
    try {
        const { value } = await feedback.prompt('请输入新模板名称', '复制模板', {
            inputValue: `${scheduleLetterForm.template_name || '海报模板'} 副本`,
            inputValidator: (val: string) => Boolean(String(val || '').trim()),
            inputErrorMessage: '请输入模板名称'
        })
        const data = await staffScheduleConfirmLetterCopy({
            staff_id: Number(route.query.id || 0),
            config_id: scheduleLetterForm.config_id,
            template_name: value
        })
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
        ElMessage.success('模板已复制')
    } catch (e: any) {
        if (e === 'cancel' || e === 'close') {
            return
        }
        ElMessage.error(e.message || '复制失败')
    }
}

const setDefaultScheduleConfirmLetterTemplate = async () => {
    if (!route.query.id || !scheduleLetterForm.config_id) {
        return
    }
    try {
        const data = await staffScheduleConfirmLetterSetDefault({
            staff_id: Number(route.query.id || 0),
            config_id: scheduleLetterForm.config_id
        })
        assignScheduleConfirmLetterConfig(data || {})
        ElMessage.success('已设为默认模板')
    } catch (e: any) {
        ElMessage.error(e.message || '设置失败')
    }
}

const disableScheduleConfirmLetterTemplate = async () => {
    if (!route.query.id || !scheduleLetterForm.config_id) {
        return
    }
    await feedback.confirm(`确定停用「${scheduleLetterForm.template_name || '当前模板'}」吗？`)
    try {
        const data = await staffScheduleConfirmLetterDisable({
            staff_id: Number(route.query.id || 0),
            config_id: scheduleLetterForm.config_id
        })
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
        ElMessage.success('模板已停用')
    } catch (e: any) {
        ElMessage.error(e.message || '停用失败')
    }
}

const saveScheduleConfirmLetter = async () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    scheduleLetterSaving.value = true
    try {
        const data = await staffScheduleConfirmLetterSave(buildScheduleConfirmLetterPayload())
        assignScheduleConfirmLetterConfig(data || {})
        await refreshScheduleConfirmLetterPreview()
        ElMessage.success('档期确认函配置已保存')
    } catch (e: any) {
        ElMessage.error(e.message || '保存失败')
    } finally {
        scheduleLetterSaving.value = false
    }
}

// 获取详情
const getDetails = async () => {
    const data = await staffDetail({ id: route.query.id })
    Object.keys(formData).forEach((key) => {
        if (data[key] !== undefined) {
            (formData as any)[key] = data[key]
        }
    })
    formData.monthly_report_material = normalizeMonthlyReportMaterial(data.monthly_report_material)
    formData.is_top = Number(data?.is_top || 0)
    formData.top_sort = Number(data?.top_sort || 0)
    formData.badge_ids = Array.isArray(data.badge_ids) ? data.badge_ids.map(Number) : []
    detailAdminBadges.value = Array.isArray(data.admin_badges) ? data.admin_badges : []
    detailTeamBadge.value = data.team_badge || null
    staffSn.value = String(data.sn || '')
    displayPriceText.value = String(data.price_text || '')
    adminInfo.account = data.admin_account || ''
    adminInfo.disable = Number(data.admin_disable || 0)
    await loadCurrentUserOption()
    await getTags()
    await loadBadges()
    formData.packages = []
    // 获取专属套餐
    await getStaffPackages()
    // 获取附加项
    await getStaffAddons()
    // 加载轮播图配置
    loadBannerConfig(data)
    // 获取轮播图列表
    await getBannerList()
    // 获取档期确认函配置
    await loadScheduleConfirmLetterConfig()
}

// 获取专属套餐列表
const getStaffPackages = async () => {
    if (!route.query.id) return
    try {
        const res = await staffGetPackageConfig({
            staff_id: route.query.id
        })
        staffPackages.value = Array.isArray(res) ? res : []
    } catch (e) {
        console.error('获取专属套餐失败', e)
    }
}

const getStaffAddons = async () => {
    if (!route.query.id) return
    try {
        const res = await staffGetAddonConfig({
            staff_id: route.query.id
        })
        staffAddons.value = Array.isArray(res) ? res : []
    } catch (e) {
        console.error('获取附加项失败', e)
    }
}

const openCreateStaffPackage = () => {
    editingPackage.value = null
    showPackageDrawer.value = true
}

const openCreateStaffAddon = () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    editingAddon.value = null
    showAddonDrawer.value = true
}

const openEditStaffPackage = (row: any) => {
    editingPackage.value = { ...row }
    showPackageDrawer.value = true
}

const openEditStaffAddon = (row: any) => {
    editingAddon.value = { ...row }
    showAddonDrawer.value = true
}

const refreshStaffPackageResources = async () => {
    await Promise.all([getStaffPackages(), getStaffAddons()])
}

const toggleStaffPackageStatus = async (row: any) => {
    if (!route.query.id) return
    const next = Number(row.is_show) === 1 ? 0 : 1
    packageStatusLoadingId.value = row.id
    try {
        await staffUpdatePackageConfig({
            staff_id: route.query.id,
            package_id: row.id,
            is_show: next
        })
        row.is_show = next
        ElMessage.success('操作成功')
    } catch {
        // 失败保持原状态，开关按 model-value 自动回位
    } finally {
        packageStatusLoadingId.value = null
    }
}

const toggleStaffAddonStatus = async (row: any) => {
    if (!route.query.id) return
    const next = Number(row.is_show) === 1 ? 0 : 1
    addonStatusLoadingId.value = row.id
    try {
        await staffUpdateAddon({
            staff_id: route.query.id,
            addon_id: row.id,
            is_show: next
        })
        row.is_show = next
        ElMessage.success('操作成功')
    } catch {
        // 失败保持原状态，开关按 model-value 自动回位
    } finally {
        addonStatusLoadingId.value = null
    }
}

const deleteStaffPackage = async (row: any) => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    try {
        await feedback.confirm(`确定要删除专属套餐「${row.name || ''}」吗？`)
    } catch {
        return
    }
    try {
        await staffDeletePackage({ staff_id: route.query.id, package_id: row.id })
        ElMessage.success('删除成功')
        await refreshStaffPackageResources()
    } catch (e: any) {
        ElMessage.error(e.message || '删除失败')
    }
}

const deleteStaffAddon = async (row: any) => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    try {
        await feedback.confirm(`确定要删除附加项「${row.name || ''}」吗？`)
    } catch {
        return
    }
    try {
        await staffDeleteAddon({
            staff_id: route.query.id,
            addon_id: row.id
        })
        ElMessage.success('删除成功')
        await refreshStaffPackageResources()
    } catch (e: any) {
        ElMessage.error(e.message || '删除失败')
    }
}

// 创建/编辑专属套餐
const submitStaffPackage = async (payload: Record<string, any>) => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    packageSaving.value = true
    try {
        const body = { ...payload, staff_id: route.query.id }
        if (payload.id) {
            await staffUpdateStaffPackage({ ...body, package_id: payload.id })
            ElMessage.success('更新成功')
        } else {
            await staffCreatePackage(body)
            ElMessage.success('创建成功')
        }
        showPackageDrawer.value = false
        await refreshStaffPackageResources()
    } catch (e: any) {
        ElMessage.error(e.message || (payload.id ? '更新失败' : '创建失败'))
    } finally {
        packageSaving.value = false
    }
}

const submitStaffAddon = async (payload: Record<string, any>) => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    addonSaving.value = true
    try {
        const body = { ...payload, staff_id: route.query.id, addon_id: payload.id }
        if (payload.id) {
            await staffUpdateAddon(body)
            ElMessage.success('更新成功')
        } else {
            await staffCreateAddon(body)
            ElMessage.success('创建成功')
        }
        showAddonDrawer.value = false
        await refreshStaffPackageResources()
    } catch (e: any) {
        ElMessage.error(e.message || (payload.id ? '更新失败' : '创建失败'))
    } finally {
        addonSaving.value = false
    }
}

const handleSave = async () => {
    await formRef.value?.validate()
    const params = {
        ...formData,
        packages: []
    }
    if (!canAssignAdminBadges.value) {
        delete (params as any).badge_ids
    }
    if (route.query.id) {
        await staffEdit(params)
        removeTab()
        router.back()
        return
    }

    const res = await staffAdd(params)
    if (res?.admin_account && res?.admin_password) {
        adminInfo.account = res.admin_account
        adminInfo.disable = 0
        showCredentials(res, true)
        return
    }
    removeTab()
    router.back()
}

const handleResetAdminPassword = async () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    await feedback.confirm('确定要重置后台账号密码？')
    const res = await staffResetAdminPassword({ id: Number(route.query.id) })
    if (res?.admin_account && res?.admin_password) {
        adminInfo.account = res.admin_account
        adminInfo.disable = 0
        showCredentials(res)
    }
}

if (route.query.id) {
    getDetails()
} else {
    loadBadges()
}

watch(
    () => formData.category_id,
    () => {
        getTags()
        loadBadges()
    }
)

// ==================== 轮播图相关方法 ====================

// 打开添加轮播图弹窗
const openAddBanner = () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }
    resetBannerForm()
    showBannerDialog.value = true
}

// 打开编辑轮播图弹窗
const openEditBanner = (row: any) => {
    resetBannerForm()
    isEditingBanner.value = true
    bannerForm.id = row.id
    bannerForm.type = row.type
    bannerForm.file_url = row.file_url
    bannerForm.cover_url = row.cover_url || ''
    bannerForm.is_autoplay = row.is_autoplay || 0
    showBannerDialog.value = true
}

// 重置轮播图表单
const resetBannerForm = () => {
    Object.assign(bannerForm, {
        id: 0,
        type: 1,
        file_url: '',
        cover_url: '',
        is_autoplay: 0
    })
    isEditingBanner.value = false
}

// 提交轮播图
const submitBanner = async () => {
    await bannerFormRef.value?.validate()
    
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }

    try {
        const params = {
            ...bannerForm,
            staff_id: route.query.id
        }

        if (isEditingBanner.value) {
            await staffBannerEdit(params)
            ElMessage.success('编辑成功')
        } else {
            await staffBannerAdd(params)
            ElMessage.success('添加成功')
        }

        showBannerDialog.value = false
        await getBannerList()
    } catch (e: any) {
        ElMessage.error(e.message || (isEditingBanner.value ? '编辑失败' : '添加失败'))
    }
}

// 删除轮播图
const deleteBanner = async (row: any) => {
    await feedback.confirm(`确定要删除该轮播图吗？`)
    try {
        await staffBannerDelete({ id: row.id })
        ElMessage.success('删除成功')
        await getBannerList()
    } catch (e: any) {
        ElMessage.error(e.message || '删除失败')
    }
}

// 移动轮播图
const moveBanner = async (index: number, direction: 'up' | 'down') => {
    const list = [...bannerList.value]
    const targetIndex = direction === 'up' ? index - 1 : index + 1

    if (targetIndex < 0 || targetIndex >= list.length) {
        return
    }

    // 交换位置
    ;[list[index], list[targetIndex]] = [list[targetIndex], list[index]]

    // 更新排序
    const sortData = list.map((item, idx) => ({
        id: item.id,
        sort: idx
    }))

    try {
        await staffBannerSort({
            staff_id: route.query.id,
            sort_data: sortData
        })
        ElMessage.success('排序成功')
        await getBannerList()
    } catch (e: any) {
        ElMessage.error(e.message || '排序失败')
    }
}

// 保存轮播图配置
const saveBannerConfig = async () => {
    if (!route.query.id) {
        ElMessage.error('请先保存人员基本信息')
        return
    }

    try {
        await staffBannerUpdateConfig({
            staff_id: route.query.id,
            ...bannerConfig
        })
        ElMessage.success('配置保存成功')
    } catch (e: any) {
        ElMessage.error(e.message || '配置保存失败')
    }
}

</script>

<style lang="scss" scoped>
.staff-top-tag {
    --el-tag-bg-color: #8a5a12;
    --el-tag-border-color: #8a5a12;
    --el-tag-text-color: #fff7e6;
}

.staff-edit {
    .form-label {
        display: inline-flex;
        align-items: center;
    }

    .label-tip-icon {
        margin-left: 4px;
        font-size: 13px;
        color: var(--el-text-color-placeholder);
        cursor: help;
    }

    .staff-edit-summary {
        display: flex;
        flex-direction: column;
        gap: 16px;

        :deep(.el-card__body) {
            display: flex;
            flex-direction: column;
            gap: 16px;
            padding: 20px;
        }
    }

    .staff-edit-summary__top {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }

    .staff-edit-summary__identity {
        display: flex;
        align-items: center;
        gap: 16px;
        min-width: 0;
    }

    .staff-edit-summary__main {
        min-width: 0;
    }

    .staff-edit-summary__title-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .staff-edit-summary__meta {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin-top: 10px;
        font-size: 13px;
        line-height: 1.6;
        color: var(--admin-color-muted);
    }

    .staff-edit-summary__dot {
        width: 4px;
        height: 4px;
        border-radius: 50%;
        background: var(--admin-color-border);
    }

    .staff-edit-summary__actions {
        flex-shrink: 0;
    }

    .staff-edit-summary__bottom {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding-top: 14px;
        border-top: 1px dashed var(--admin-color-border);
    }

    .staff-edit-summary__account {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 13px;
        color: var(--admin-color-title);
    }

    .staff-edit-summary__account-name {
        font-weight: 500;
    }

    .staff-edit-summary__completeness {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .staff-edit-summary__pill {
        padding: 3px 10px;
        border: 1px dashed var(--admin-color-border);
        border-radius: 999px;
        background: var(--admin-surface-soft);
        font-size: 12px;
        line-height: 1.6;
        color: var(--admin-color-muted);

        &.is-done {
            border-style: solid;
            border-color: var(--el-color-success-light-5);
            background: var(--el-color-success-light-9);
            color: var(--el-color-success);
        }
    }

    .staff-list-intro-preview {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-top: 10px;
        padding: 12px 14px;
        border: 1px solid var(--admin-color-border);
        border-radius: var(--admin-radius-sm);
        background: var(--admin-surface-soft);
    }

    .staff-list-intro-preview__main {
        min-width: 0;
    }

    .staff-list-intro-preview__name {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 14px;
        font-weight: 600;
        line-height: 1.5;
        color: var(--admin-color-title);
    }

    .staff-list-intro-preview__intro {
        margin-top: 2px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 12px;
        line-height: 1.6;
        color: var(--admin-color-muted);

        &.is-empty {
            color: var(--el-text-color-placeholder);
        }
    }

    .staff-edit-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        row-gap: 18px;
    }

    .staff-table-card {
        @apply rounded-lg border border-[#E8ECF3] overflow-hidden;
    }

    .staff-badge-options {
        @apply flex flex-wrap items-center gap-2;
    }

    .staff-badge-option {
        display: inline-flex;
        align-items: center;
        padding: 5px 8px;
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

        &.is-active {
            border-color: var(--el-color-primary);
            background: var(--el-color-primary-light-9);
        }

        &:focus-visible {
            outline: 2px solid var(--el-color-primary);
            outline-offset: 2px;
        }
    }

    .staff-team-badge-row {
        @apply flex flex-wrap items-center gap-2;
    }

    .staff-tag-groups {
        @apply w-full;
    }

    .staff-tag-block {
        @apply rounded-lg border border-[#E8ECF3] bg-white px-4 py-3 mb-4;
    }

    .staff-tag-block__title {
        @apply text-sm font-medium text-tx-primary mb-3;
    }

    .staff-tag-block__items {
        @apply flex flex-wrap gap-x-4 gap-y-2;
    }

    .slot-price-list {
        max-height: 360px;
        overflow-y: auto;
        padding-right: 4px;
    }

    .schedule-letter-layout {
        display: grid;
        grid-template-columns: 280px minmax(0, 1fr);
        gap: 16px;
        align-items: start;
    }

    .schedule-letter-form {
        min-width: 0;
    }

    .schedule-letter-sidebar {
        position: sticky;
        top: 76px;
    }

    .schedule-letter-sidebar__head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 14px;
    }

    .schedule-letter-template-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .schedule-letter-template {
        width: 100%;
        min-height: 74px;
        padding: 12px;
        border: 1px solid #e8ecf3;
        border-radius: 8px;
        background: #fff;
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        text-align: left;
        cursor: pointer;
    }

    .schedule-letter-template--active {
        border-color: var(--el-color-primary);
        background: #f6f8ff;
    }

    .schedule-letter-template--disabled {
        opacity: 0.62;
    }

    .schedule-letter-template__main {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .schedule-letter-template__name {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 14px;
        font-weight: 600;
        color: #1f2933;
    }

    .schedule-letter-template__desc {
        font-size: 12px;
        color: #7b8794;
    }

    .schedule-letter-template__tags {
        flex-shrink: 0;
        display: flex;
        flex-direction: column;
        gap: 6px;
        align-items: flex-end;
    }

    .schedule-letter-sidebar__actions {
        display: flex;
        flex-direction: column;
        gap: 10px;
        margin-top: 14px;

        :deep(.el-button + .el-button) {
            margin-left: 0;
        }
    }

    .schedule-letter-meta {
        display: grid;
        grid-template-columns: minmax(280px, 420px) 180px;
        gap: 12px;

        :deep(.el-form-item) {
            margin-bottom: 0;
        }
    }

    .schedule-letter-preview {
        margin-top: 16px;
        padding: 14px;
        border: 1px solid var(--el-border-color-light);
        border-radius: 8px;
        background: var(--el-bg-color);
    }

    .schedule-letter-preview__head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 12px;
    }

    .schedule-letter-preview__body {
        display: flex;
        justify-content: center;
    }

    .schedule-letter-preview__image {
        max-width: 100%;
        max-height: 420px;
        border-radius: 6px;
        border: 1px solid var(--el-border-color-light);
    }

    .schedule-letter-preview__dialog-image {
        max-width: 100%;
        max-height: 640px;
        border-radius: 6px;
        border: 1px solid var(--el-border-color-light);
    }

    .staff-entity {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
    }

    .staff-entity__title {
        display: flex;
        align-items: center;
        gap: 6px;
        min-width: 0;
    }

    .staff-entity__name {
        overflow: hidden;
        min-width: 0;
        font-size: 14px;
        font-weight: 500;
        color: var(--admin-color-title);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .staff-entity__desc {
        overflow: hidden;
        margin-top: 2px;
        font-size: 12px;
        color: var(--admin-color-muted);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .staff-price {
        font-weight: 600;
        color: var(--el-color-danger);
    }

    .staff-price-original {
        margin-left: 6px;
        font-size: 12px;
        color: var(--admin-color-muted);
        text-decoration: line-through;
    }

    .staff-addon-thumb {
        width: 40px;
        height: 40px;
        overflow: hidden;
        border-radius: var(--admin-radius-sm);
        background: var(--admin-surface-soft);

        :deep(.el-image) {
            width: 100%;
            height: 100%;
        }
    }

    .staff-addon-thumb__placeholder {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
        color: var(--admin-color-muted);
    }

    :deep(.staff-edit-tabs .el-tabs__header) {
        margin-bottom: 20px;
    }

    :deep(.staff-edit-tabs .el-tabs__nav-wrap::after) {
        background-color: #e8ecf3;
    }

    :deep(.staff-edit-tabs .el-tabs__item) {
        padding: 0 18px;
        font-size: 14px;
        color: #5f6472;
    }

    :deep(.staff-edit-tabs .el-tabs__item.is-active) {
        color: var(--el-color-primary);
        font-weight: 600;
    }

    :deep(.staff-edit-tabs .el-form-item) {
        margin-bottom: 16px;
    }

    :deep(.staff-table-card .el-table th.el-table__cell) {
        background: #f4f7fc;
        color: #3f4654;
    }

    :deep(.staff-table-card .el-table td.el-table__cell) {
        vertical-align: top;
    }

    :deep(.staff-secondary-action) {
        opacity: 0.8;
    }

    :deep(.staff-edit-dialog .el-dialog__header) {
        border-bottom: 1px solid #eceff5;
        margin-right: 0;
        padding: 16px 20px 14px;
    }

    :deep(.staff-edit-dialog .el-dialog__body) {
        padding: 18px 20px;
    }

    :deep(.staff-edit-dialog .el-dialog__footer) {
        border-top: 1px solid #eceff5;
        padding: 12px 20px 16px;
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    :deep(.staff-edit-footer .footer-btns__content) {
        border-top: 1px solid #e8ecf3;
        background: rgba(255, 255, 255, 0.92);
        backdrop-filter: blur(8px);
    }
}

@media (max-width: 1200px) {
    .staff-edit {
        .staff-edit-grid {
            grid-template-columns: minmax(0, 1fr);
        }

        .schedule-letter-layout {
            grid-template-columns: minmax(0, 1fr);
        }

        .schedule-letter-sidebar {
            position: static;
        }

        .schedule-letter-meta {
            grid-template-columns: minmax(0, 1fr);
        }
    }
}
</style>
