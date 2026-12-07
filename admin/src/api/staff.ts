import request from '@/utils/request'

// 服务端出图（Imagick 栅格化）耗时较长，统一放宽到 60s，避免默认超时被中断
const CONFIRM_LETTER_RENDER_TIMEOUT = 60000

// 工作人员列表
export function staffLists(params?: any) {
    return request.get({ url: '/ops.staff/lists', params })
}

// 工作人员详情
export function staffDetail(params: any) {
    return request.get({ url: '/ops.staff/detail', params })
}

// 添加工作人员
export function staffAdd(params: any) {
    return request.post({ url: '/ops.staff/add', params })
}

// 编辑工作人员
export function staffEdit(params: any) {
    return request.post({ url: '/ops.staff/edit', params })
}

// 删除工作人员
export function staffDelete(params: any) {
    return request.post({ url: '/ops.staff/delete', params })
}

// 修改工作人员状态
export function staffChangeStatus(params: any) {
    return request.post({ url: '/ops.staff/changeStatus', params })
}

// 获取所有工作人员(下拉)
export function staffAll(params?: any) {
    return request.get({ url: '/ops.staff/all', params })
}

// 批量设置工作人员官方头衔
export function staffBatchAssignBadges(params: {
    staff_ids: number[]
    badge_ids: number[]
    mode: 'replace' | 'append' | 'clear'
}) {
    return request.post({ url: '/ops.staff/batchAssignBadges', params })
}

// ==================== 人员置顶 / 推荐 / 推荐排序 ====================

export type StaffRankPreset = 'balanced' | 'reputation' | 'popularity' | 'manual'
export type StaffRankRotationWindowHours = 1 | 2 | 4 | 12 | 24

export interface StaffRankConfigPayload {
    preset?: StaffRankPreset
    rotation_enabled?: 0 | 1
    rotation_window_hours?: StaffRankRotationWindowHours
    rotation_bucket_size?: number
    recommend_bonus?: number
    newcomer_boost_enabled?: 0 | 1
    manual_sort_cap?: number
    price_bonus_cap?: number
}

export interface StaffRankPreviewParams extends StaffRankConfigPayload {
    category_id?: number
    date?: string
    limit?: number
    rank_seed?: string
}

// 设置人员置顶（仅平台管理员）
export function staffChangeTop(params: { id: number; is_top: 0 | 1; top_sort?: number }) {
    return request.post({ url: '/ops.staff/changeTop', params })
}

// 设置人员推荐（仅平台管理员）
export function staffChangeRecommend(params: { id: number; is_recommend: 0 | 1 }) {
    return request.post({ url: '/ops.staff/changeRecommend', params })
}

// 推荐排序配置
export function staffRankConfig() {
    return request.get({ url: '/ops.staff/rankConfig' })
}

// 保存推荐排序配置
export function staffSaveRankConfig(params: StaffRankConfigPayload) {
    return request.post({ url: '/ops.staff/saveRankConfig', params })
}

// 榜单预览
export function staffRankPreview(params?: StaffRankPreviewParams) {
    return request.get({ url: '/ops.staff/rankPreview', params })
}

// ==================== 官方头衔标签管理 ====================

export function staffBadgeLists(params?: any) {
    return request.get({ url: '/ops.staffBadge/lists', params })
}

export function staffBadgeDetail(params: { id: number }) {
    return request.get({ url: '/ops.staffBadge/detail', params })
}

export function staffBadgeAdd(params: any) {
    return request.post({ url: '/ops.staffBadge/add', params })
}

export function staffBadgeEdit(params: any) {
    return request.post({ url: '/ops.staffBadge/edit', params })
}

export function staffBadgeDelete(params: { id: number }) {
    return request.post({ url: '/ops.staffBadge/delete', params })
}

export function staffBadgeChangeStatus(params: { id: number; status?: number; is_filterable?: number }) {
    return request.post({ url: '/ops.staffBadge/changeStatus', params })
}

export function staffBadgeAll(params?: { category_id?: number | string; include_disabled?: number }) {
    return request.get({ url: '/ops.staffBadge/all', params })
}

export function staffBadgeStyleOptions() {
    return request.get({ url: '/ops.staffBadge/styleOptions' })
}

// ==================== 服务团队管理 ====================

export function staffTeamLists(params?: any) {
    return request.get({ url: '/ops.staffTeam/lists', params })
}

export function staffTeamDetail(params: any) {
    return request.get({ url: '/ops.staffTeam/detail', params })
}

export function staffTeamAdd(params: any) {
    return request.post({ url: '/ops.staffTeam/add', params })
}

export function staffTeamEdit(params: any) {
    return request.post({ url: '/ops.staffTeam/edit', params })
}

export function staffTeamDelete(params: any) {
    return request.post({ url: '/ops.staffTeam/delete', params })
}

export function staffTeamChangeStatus(params: any) {
    return request.post({ url: '/ops.staffTeam/changeStatus', params })
}

export function staffTeamOptions() {
    return request.get({ url: '/ops.staffTeam/options' })
}

// 工作人员统计
export function staffStatistics() {
    return request.get({ url: '/ops.staff/statistics' })
}

// 重置工作人员后台账号密码
export function staffResetAdminPassword(params: { id: number }) {
    return request.post({ url: '/ops.staff/resetAdminPassword', params })
}

// ==================== 套餐配置管理 ====================

// 配置员工套餐关联
export function staffConfigurePackages(params: any) {
    return request.post({ url: '/ops.staff/configurePackages', params })
}

// 获取员工套餐配置
export function staffGetPackageConfig(params: any) {
    return request.get({ url: '/ops.staff/getPackageConfig', params })
}

// 创建员工专属套餐
export function staffCreatePackage(params: any) {
    return request.post({ url: '/ops.staff/createStaffPackage', params })
}

// 编辑员工专属套餐
export function staffUpdateStaffPackage(params: any) {
    return request.post({ url: '/ops.staff/updateStaffPackage', params })
}

// 更新单个套餐配置
export function staffUpdatePackageConfig(params: any) {
    return request.post({ url: '/ops.staff/updatePackageConfig', params })
}

// 删除员工专属套餐
export function staffDeletePackage(params: any) {
    return request.post({ url: '/ops.staff/deleteStaffPackage', params })
}

// 获取员工附加项配置
export function staffGetAddonConfig(params: any) {
    return request.get({ url: '/ops.staff/getAddonConfig', params })
}

// 创建员工附加项
export function staffCreateAddon(params: any) {
    return request.post({ url: '/ops.staff/createStaffAddon', params })
}

// 编辑员工附加项
export function staffUpdateAddon(params: any) {
    return request.post({ url: '/ops.staff/updateStaffAddon', params })
}

// 删除员工附加项
export function staffDeleteAddon(params: any) {
    return request.post({ url: '/ops.staff/deleteStaffAddon', params })
}

// ==================== 作品管理 ====================

// 作品列表
export function staffWorkLists(params?: any) {
    return request.get({ url: '/ops.staffWork/lists', params })
}

// 作品详情
export function staffWorkDetail(params: any) {
    return request.get({ url: '/ops.staffWork/detail', params })
}

// 添加作品
export function staffWorkAdd(params: any) {
    return request.post({ url: '/ops.staffWork/add', params })
}

// 编辑作品
export function staffWorkEdit(params: any) {
    return request.post({ url: '/ops.staffWork/edit', params })
}

// 删除作品
export function staffWorkDelete(params: any) {
    return request.post({ url: '/ops.staffWork/delete', params })
}

// 批量删除作品
export function staffWorkBatchDelete(params: any) {
    return request.post({ url: '/ops.staffWork/batchDelete', params })
}

// 作品状态
export function staffWorkChangeStatus(params: any) {
    return request.post({ url: '/ops.staffWork/changeStatus', params })
}

// 作品审核
export function staffWorkAudit(params: any) {
    return request.post({ url: '/ops.staffWork/audit', params })
}

// 批量审核作品
export function staffWorkBatchAudit(params: any) {
    return request.post({ url: '/ops.staffWork/batchAudit', params })
}

// 设为封面
export function staffWorkSetCover(params: any) {
    return request.post({ url: '/ops.staffWork/setCover', params })
}

// ==================== 证书管理 ====================

// 证书列表
export function staffCertificateLists(params?: any) {
    return request.get({ url: '/ops.staffCertificate/lists', params })
}

// 证书详情
export function staffCertificateDetail(params: any) {
    return request.get({ url: '/ops.staffCertificate/detail', params })
}

// 添加证书
export function staffCertificateAdd(params: any) {
    return request.post({ url: '/ops.staffCertificate/add', params })
}

// 编辑证书
export function staffCertificateEdit(params: any) {
    return request.post({ url: '/ops.staffCertificate/edit', params })
}

// 删除证书
export function staffCertificateDelete(params: any) {
    return request.post({ url: '/ops.staffCertificate/delete', params })
}

// 批量删除证书
export function staffCertificateBatchDelete(params: any) {
    return request.post({ url: '/ops.staffCertificate/batchDelete', params })
}

// 审核证书
export function staffCertificateAudit(params: any) {
    return request.post({ url: '/ops.staffCertificate/audit', params })
}

// 批量审核证书
export function staffCertificateBatchAudit(params: any) {
    return request.post({ url: '/ops.staffCertificate/batchAudit', params })
}

// ==================== 轮播图管理 ====================

// 获取轮播图列表
export function staffBannerList(params: any) {
    return request.get({ url: '/ops.staff/getBannerList', params })
}

// 添加轮播图
export function staffBannerAdd(params: any) {
    return request.post({ url: '/ops.staff/addBanner', params })
}

// 编辑轮播图
export function staffBannerEdit(params: any) {
    return request.post({ url: '/ops.staff/editBanner', params })
}

// 删除轮播图
export function staffBannerDelete(params: any) {
    return request.post({ url: '/ops.staff/deleteBanner', params })
}

// 更新轮播图排序
export function staffBannerSort(params: any) {
    return request.post({ url: '/ops.staff/sortBanner', params })
}

// 更新轮播图配置
export function staffBannerUpdateConfig(params: any) {
    return request.post({ url: '/ops.staff/updateBannerConfig', params })
}

// ==================== 档期确认函配置 ====================

export function staffScheduleConfirmLetterConfig(params: any) {
    return request.get({ url: '/ops.staff/scheduleConfirmLetterConfig', params })
}

export function staffScheduleConfirmLetterSave(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterSave', params })
}

export function staffScheduleConfirmLetterPreview(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterPreview', params, timeout: CONFIRM_LETTER_RENDER_TIMEOUT })
}

export function staffScheduleConfirmLetterCopy(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterCopy', params })
}

export function staffScheduleConfirmLetterSetDefault(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterSetDefault', params })
}

export function staffScheduleConfirmLetterDisable(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterDisable', params })
}

// 重新启用已停用的模板
export function staffScheduleConfirmLetterEnable(params: any) {
    return request.post({ url: '/ops.staff/scheduleConfirmLetterEnable', params })
}

// ==================== 档期确认函运营总览 ====================

// 运营总览：模板配置率、有效确认函数量、渲染链路健康度等
export function staffScheduleConfirmLetterOverview() {
    return request.get({ url: '/ops.staff/scheduleConfirmLetterOverview' })
}

// 人员模板配置列表（分页，返回 overview）
export function staffScheduleConfirmLetterStaffLists(params?: any) {
    return request.get({ url: '/ops.staff/scheduleConfirmLetterStaffLists', params })
}

// 出图记录审计列表（分页，返回 summary）
export function staffScheduleConfirmLetterRecordLists(params?: any) {
    return request.get({ url: '/ops.staff/scheduleConfirmLetterRecordLists', params })
}
