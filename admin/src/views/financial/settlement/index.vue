<template>
    <div class="settlement-management">
        <!-- 标签页 -->
        <el-tabs v-model="activeTab" class="mb-4">
            <el-tab-pane label="结算记录" name="records" />
            <el-tab-pane label="待审收款凭证" name="vouchers" />
            <el-tab-pane label="结算批次" name="batch" />
            <el-tab-pane label="结算配置" name="config" />
        </el-tabs>

        <!-- 结算记录 -->
        <template v-if="activeTab === 'records'">
            <el-card class="!border-none mb-4" shadow="never">
                <el-form :model="queryParams" inline>
                    <el-form-item class="w-[200px]" label="服务人员">
                        <el-input v-model="queryParams.staff_name" placeholder="人员姓名" clearable />
                    </el-form-item>
                    <el-form-item class="w-[200px]" label="订单编号">
                        <el-input v-model="queryParams.order_sn" placeholder="订单编号" clearable />
                    </el-form-item>
                    <el-form-item class="w-[180px]" label="状态">
                        <el-select v-model="queryParams.status" placeholder="全部" clearable>
                            <el-option label="待结算" :value="0" />
                            <el-option label="已结算" :value="1" />
                            <el-option label="已取消" :value="2" />
                            <el-option label="结算失败" :value="3" />
                            <el-option label="转账处理中" :value="4" />
                            <el-option label="无需打款" :value="5" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[180px]" label="补收状态">
                        <el-select v-model="queryParams.staff_due_collect_status" placeholder="全部" clearable>
                            <el-option label="无需补收" :value="0" />
                            <el-option label="待补收" :value="1" />
                            <el-option label="部分补收" :value="2" />
                            <el-option label="已补收" :value="3" />
                        </el-select>
                    </el-form-item>
                    <el-form-item class="w-[320px]" label="服务日期">
                        <el-date-picker
                            v-model="dateRange"
                            type="daterange"
                            range-separator="至"
                            start-placeholder="开始"
                            end-placeholder="结束"
                            value-format="YYYY-MM-DD"
                            @change="handleDateChange"
                        />
                    </el-form-item>
                    <el-form-item>
                        <el-button type="primary" @click="resetPage">查询</el-button>
                        <el-button @click="resetSearch">重置</el-button>
                    </el-form-item>
                </el-form>
            </el-card>

            <!-- 统计卡片 -->
            <el-row :gutter="16" class="mb-4">
                <el-col :span="4">
                    <el-card
                        class="stat-card stat-card--clickable"
                        :class="{ 'is-active': isStatActive('status', 0) }"
                        shadow="never"
                        @click="toggleStatFilter('status', 0)"
                    >
                        <div class="stat-label">待结算</div>
                        <div class="stat-value text-warning">¥{{ formatMoney(recordStats.pending_amount) }}</div>
                        <div class="stat-sub">{{ recordStats.pending_count || 0 }} 笔</div>
                    </el-card>
                </el-col>
                <el-col :span="4">
                    <el-card
                        class="stat-card stat-card--clickable"
                        :class="{ 'is-active': isStatActive('status', 4) }"
                        shadow="never"
                        @click="toggleStatFilter('status', 4)"
                    >
                        <div class="stat-label">转账处理中</div>
                        <div class="stat-value text-primary">¥{{ formatMoney(recordStats.transfer_processing_amount) }}</div>
                        <div class="stat-sub">{{ recordStats.transfer_processing_count || 0 }} 笔</div>
                    </el-card>
                </el-col>
                <el-col :span="4">
                    <el-card
                        class="stat-card stat-card--clickable"
                        :class="{ 'is-active': isStatActive('status', 1) }"
                        shadow="never"
                        @click="toggleStatFilter('status', 1)"
                    >
                        <div class="stat-label">已结算</div>
                        <div class="stat-value text-success">¥{{ formatMoney(recordStats.settled_amount) }}</div>
                        <div class="stat-sub">{{ recordStats.settled_count || 0 }} 笔</div>
                    </el-card>
                </el-col>
                <el-col :span="4">
                    <el-card
                        class="stat-card stat-card--clickable"
                        :class="{ 'is-active': isStatActive('status', 3) }"
                        shadow="never"
                        @click="toggleStatFilter('status', 3)"
                    >
                        <div class="stat-label">结算失败</div>
                        <div class="stat-value text-danger">¥{{ formatMoney(recordStats.failed_amount) }}</div>
                        <div class="stat-sub">{{ recordStats.failed_count || 0 }} 笔</div>
                    </el-card>
                </el-col>
                <el-col :span="4">
                    <el-card class="stat-card" shadow="never">
                        <div class="stat-label">平台抽成</div>
                        <div class="stat-value text-primary">¥{{ formatMoney(recordStats.platform_commission_amount) }}</div>
                    </el-card>
                </el-col>
                <el-col :span="4">
                    <el-card
                        class="stat-card stat-card--clickable"
                        :class="{ 'is-active': isStatActive('staff_due_collect_status', 1) }"
                        shadow="never"
                        @click="toggleStatFilter('staff_due_collect_status', 1)"
                    >
                        <div class="stat-label">待补平台</div>
                        <div class="stat-value text-danger">¥{{ formatMoney(recordStats.staff_due_left_amount) }}</div>
                    </el-card>
                </el-col>
            </el-row>

            <el-card class="!border-none" shadow="never">
                <template #header>
                    <div class="flex justify-between">
                        <span>结算记录</span>
                        <div class="flex gap-2">
                            <el-button
                                :loading="submittingKey === 'generate'"
                                :disabled="Boolean(submittingKey)"
                                @click="handleGenerateSettlements"
                            >生成结算记录</el-button>
                            <el-button
                                :loading="submittingKey === 'sync-all'"
                                :disabled="Boolean(submittingKey)"
                                @click="handleSyncTransfer()"
                            >同步转账状态</el-button>
                            <el-button
                                type="primary"
                                :loading="submittingKey === 'batch-settle'"
                                :disabled="!selectedIds.length || Boolean(submittingKey)"
                                @click="handleBatchSettle"
                            >
                                批量发起转账 ({{ selectedIds.length }})
                            </el-button>
                        </div>
                    </div>
                </template>

                <div v-if="queryParams.batch_id" class="mb-3">
                    <el-tag closable type="primary" @close="clearBatchFilter">
                        批次筛选：{{ batchFilterName || '#' + queryParams.batch_id }}
                    </el-tag>
                </div>

                <el-table :data="tableData" v-loading="loading" @selection-change="handleSelectionChange">
                    <el-table-column type="selection" width="50" :selectable="isTransferSelectable" />
                    <el-table-column prop="settlement_sn" label="结算编号" min-width="150" />
                    <el-table-column label="服务人员" width="120">
                        <template #default="{ row }">
                            <div class="flex items-center" v-if="row.staff">
                                <el-avatar :src="row.staff.avatar" :size="28" class="mr-2" />
                                {{ row.staff.name }}
                            </div>
                        </template>
                    </el-table-column>
                    <el-table-column label="订单编号" width="140">
                        <template #default="{ row }">{{ row.order?.order_sn || '-' }}</template>
                    </el-table-column>
                    <el-table-column prop="service_date" label="服务日期" width="110" />
                    <el-table-column prop="order_amount" label="订单金额" width="100" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.order_amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="settlement_mode_text" label="模式" width="90" />
                    <el-table-column label="平台抽成" width="100" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.platform_commission_amount ?? row.platform_amount ?? row.company_amount) }}</template>
                    </el-table-column>
                    <el-table-column label="平台实收分摊" width="120" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.platform_paid_share_amount) }}</template>
                    </el-table-column>
                    <el-table-column label="应补平台" width="120" align="right">
                        <template #default="{ row }">
                            <span :class="{ 'text-danger font-bold': Number(row.staff_due_left_amount || 0) > 0 }">
                                ¥{{ formatMoney(row.staff_due_left_amount ?? row.staff_due_platform_amount) }}
                            </span>
                            <div v-if="Number(row.staff_due_collected_amount || 0) > 0" class="helper-line">
                                已补 ¥{{ formatMoney(row.staff_due_collected_amount) }}
                            </div>
                        </template>
                    </el-table-column>
                    <el-table-column label="队长抽成" width="100" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.leader_amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="actual_amount" label="结算金额" width="100" align="right">
                        <template #default="{ row }">
                            <span class="text-primary font-bold">¥{{ formatMoney(row.actual_amount) }}</span>
                        </template>
                    </el-table-column>
                    <el-table-column prop="settle_way_text" label="方式" width="90" />
                    <el-table-column prop="status" label="状态" width="120">
                        <template #default="{ row }">
                            <el-tag :type="getStatusType(row.status)">{{ row.status_text }}</el-tag>
                            <el-tooltip v-if="row.is_refund_blocked" :content="row.refund_block_reason || '关联订单存在待处理退款申请，结算已阻断'" placement="top">
                                <el-tag type="danger" size="small" class="ml-1">退款阻断</el-tag>
                            </el-tooltip>
                        </template>
                    </el-table-column>
                    <el-table-column label="转账状态" min-width="140">
                        <template #default="{ row }">
                            <span>{{ row.transfer_status_text || '-' }}</span>
                            <div v-if="row.transfer_summary?.wait_confirm_count" class="helper-line">
                                待确认 {{ row.transfer_summary.wait_confirm_count }}/{{ row.transfer_summary.count }}
                            </div>
                        </template>
                    </el-table-column>
                    <el-table-column label="微信转账单号" min-width="180" show-overflow-tooltip>
                        <template #default="{ row }">
                            {{ row.transfer_bill_no || row.transfer_out_bill_no || '-' }}
                        </template>
                    </el-table-column>
                    <el-table-column label="失败原因" min-width="180" show-overflow-tooltip>
                        <template #default="{ row }">
                            {{ row.transfer_fail_reason || row.fail_reason || '-' }}
                        </template>
                    </el-table-column>
                    <el-table-column label="操作" width="280" fixed="right">
                        <template #default="{ row }">
                            <el-button type="primary" link @click="showDetail(row)">详情</el-button>
                            <el-button
                                v-if="canTransfer(row)"
                                type="success"
                                link
                                :loading="submittingKey === `settle-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleSettle(row)"
                            >发起转账</el-button>
                            <el-button
                                v-if="canRetryTransfer(row)"
                                type="warning"
                                link
                                :loading="submittingKey === `retry-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleRetryTransfer(row)"
                            >重试</el-button>
                            <el-button
                                v-if="Number(row?.status) === 0 && !isNoPayout(row) && !Number(row?.batch_id || 0)"
                                type="danger"
                                link
                                :loading="submittingKey === `cancel-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleCancelSettlement(row)"
                            >取消</el-button>
                            <el-button
                                v-if="row.status === 4"
                                type="primary"
                                link
                                :loading="submittingKey === `sync-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleSyncTransfer(row)"
                            >同步</el-button>
                            <el-button link @click="showTransferDetail(row)">转账明细</el-button>
                        </template>
                    </el-table-column>
                </el-table>

                <div class="flex justify-end mt-4">
                    <el-pagination
                        v-model:current-page="queryParams.page_no"
                        v-model:page-size="queryParams.page_size"
                        :total="total"
                        :page-sizes="[15, 30, 50]"
                        layout="total, sizes, prev, pager, next"
                        @size-change="resetPage"
                        @current-change="fetchList"
                    />
                </div>
            </el-card>
        </template>

        <!-- 待审收款凭证专区 -->
        <template v-if="activeTab === 'vouchers'">
            <el-card class="!border-none mb-4" shadow="never">
                <div class="flex items-center justify-between">
                    <div>
                        <div class="text-base font-semibold text-tx-primary">线下收款凭证审核专区</div>
                        <div class="text-xs text-tx-secondary mt-1">
                            汇聚所有服务人员提交的线下代收凭证及客户上传的付款截图。审核通过后自动推进订单支付状态并同步录入对账流水。
                        </div>
                    </div>
                    <el-button type="primary" :loading="voucherLoading" @click="fetchVouchers">刷新待办</el-button>
                </div>
            </el-card>

            <el-card class="!border-none" shadow="never">
                <el-table :data="voucherList" v-loading="voucherLoading" stripe>
                    <el-table-column prop="order_sn" label="订单编号" min-width="170" />
                    <el-table-column label="客户信息" min-width="140">
                        <template #default="{ row }">
                            <div>{{ row.contact_name || row.user?.nickname || '-' }}</div>
                            <div class="text-xs text-gray-400">{{ row.contact_mobile || row.user?.mobile || '-' }}</div>
                        </template>
                    </el-table-column>
                    <el-table-column label="付款阶段" width="100" align="center">
                        <template #default="{ row }">
                            <el-tag size="small" type="warning">
                                {{ row.pending_receipt?.phase_desc || row.need_pay_desc || '线下付款' }}
                            </el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="待审金额" width="120" align="right">
                        <template #default="{ row }">
                            <span class="text-red-500 font-bold">
                                ¥{{ formatMoney(row.pending_receipt?.amount || row.need_pay_amount || row.pay_amount || 0) }}
                            </span>
                        </template>
                    </el-table-column>
                    <el-table-column label="收款归属" width="130">
                        <template #default="{ row }">
                            <el-tag size="small" :type="(row.pending_receipt?.collection_owner || row.collection_owner) === 2 ? 'warning' : 'success'">
                                {{ (row.pending_receipt?.collection_owner || row.collection_owner) === 2 ? '服务人员代收' : '平台收款' }}
                            </el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="支付凭证" width="110" align="center">
                        <template #default="{ row }">
                            <el-image
                                v-if="row.pending_receipt?.pay_voucher || row.pay_voucher"
                                :src="row.pending_receipt?.pay_voucher || row.pay_voucher"
                                :preview-src-list="[row.pending_receipt?.pay_voucher || row.pay_voucher]"
                                preview-teleported
                                style="width: 48px; height: 48px; border-radius: 4px;"
                                fit="cover"
                            />
                            <span v-else class="text-muted text-xs">无凭证图</span>
                        </template>
                    </el-table-column>
                    <el-table-column prop="service_date" label="婚期/服务日" width="120" align="center" />
                    <el-table-column prop="create_time" label="下单时间" width="160" />
                    <el-table-column label="操作" width="120" fixed="right">
                        <template #default="{ row }">
                            <el-button type="primary" link @click="openVoucherAudit(row)">审核凭证</el-button>
                        </template>
                    </el-table-column>
                </el-table>

                <div class="flex justify-end mt-4">
                    <el-pagination
                        v-model:current-page="voucherQueryParams.page_no"
                        v-model:page-size="voucherQueryParams.page_size"
                        :total="voucherTotal"
                        :page-sizes="[10, 20, 50]"
                        layout="total, sizes, prev, pager, next"
                        @size-change="fetchVouchers"
                        @current-change="fetchVouchers"
                    />
                </div>
            </el-card>
        </template>

        <!-- 结算批次 -->
        <template v-if="activeTab === 'batch'">
            <el-card class="!border-none" shadow="never">
                <template #header>
                    <div class="flex justify-between">
                        <span>结算批次</span>
                        <el-button type="primary" @click="showCreateBatch">创建批次</el-button>
                    </div>
                </template>

                <div class="panel-tip">批次执行完成仅代表已发起处理，微信转账以到账同步结果为准。</div>

                <el-table :data="batchList" v-loading="batchLoading">
                    <el-table-column prop="batch_sn" label="批次编号" width="160" />
                    <el-table-column prop="batch_name" label="批次名称" min-width="150" />
                    <el-table-column label="结算周期" width="200">
                        <template #default="{ row }">{{ row.settle_start_date }} ~ {{ row.settle_end_date }}</template>
                    </el-table-column>
                    <el-table-column prop="total_count" label="总笔数" width="80" align="center" />
                    <el-table-column prop="total_amount" label="总金额" width="120" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.total_amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="success_count" label="成功/失败" width="100" align="center">
                        <template #default="{ row }">
                            <span class="text-success">{{ row.success_count }}</span> / 
                            <span class="text-danger">{{ row.fail_count }}</span>
                        </template>
                    </el-table-column>
                    <el-table-column prop="status" label="状态" width="90">
                        <template #default="{ row }">
                            <el-tag :type="getBatchStatusType(row.status)">{{ row.status_text }}</el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column label="明细进度" min-width="230">
                        <template #default="{ row }">
                            已到账 {{ row.settled_count ?? 0 }} · 处理中 {{ row.processing_count ?? 0 }} · 失败 {{ row.failed_count ?? 0 }}
                        </template>
                    </el-table-column>
                    <el-table-column prop="create_time" label="创建时间" width="170" />
                    <el-table-column label="操作" width="240" fixed="right">
                        <template #default="{ row }">
                            <el-button v-if="row.status === 0" type="success" link
                                :loading="submittingKey === `audit-${row.id}-1`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleAuditBatch(row, 1)">通过</el-button>
                            <el-button v-if="row.status === 0" type="danger" link
                                :loading="submittingKey === `audit-${row.id}-2`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleAuditBatch(row, 2)">拒绝</el-button>
                            <el-button v-if="row.status === 1" type="primary" link
                                :loading="submittingKey === `execute-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleExecuteBatch(row)">执行</el-button>
                            <el-button v-if="[0, 1].includes(row.status)" type="warning" link
                                :loading="submittingKey === `batch-cancel-${row.id}`"
                                :disabled="Boolean(submittingKey)"
                                @click="handleCancelBatch(row)">取消</el-button>
                            <el-button type="primary" link @click="viewBatchRecords(row)">查看明细</el-button>
                        </template>
                    </el-table-column>
                </el-table>

                <div class="flex justify-end mt-4">
                    <el-pagination
                        v-model:current-page="batchQueryParams.page_no"
                        v-model:page-size="batchQueryParams.page_size"
                        :total="batchTotal"
                        :page-sizes="[15, 30, 50]"
                        layout="total, sizes, prev, pager, next"
                        @size-change="fetchBatchList"
                        @current-change="fetchBatchList"
                    />
                </div>
            </el-card>
        </template>

        <!-- 结算配置 -->
        <template v-if="activeTab === 'config'">
            <el-card class="!border-none mb-4" shadow="never">
                <template #header>
                    <div class="flex justify-between">
                        <span>微信商家转账</span>
                        <el-button type="primary" @click="handleSaveTransferConfig">保存配置</el-button>
                    </div>
                </template>

                <el-form :model="transferConfig" label-width="140px" class="transfer-config">
                    <el-form-item label="启用商家转账">
                        <el-switch v-model="transferConfig.enabled" :active-value="1" :inactive-value="0" />
                    </el-form-item>
                    <el-form-item label="自动发起转账">
                        <el-switch v-model="transferConfig.auto_send" :active-value="1" :inactive-value="0" />
                    </el-form-item>
                    <el-form-item label="转账场景ID">
                        <el-input v-model="transferConfig.transfer_scene_id" maxlength="64" placeholder="商户平台配置的场景ID" />
                    </el-form-item>
                    <el-form-item label="转账备注">
                        <el-input v-model="transferConfig.transfer_remark" maxlength="32" />
                    </el-form-item>
                    <el-form-item label="到账感知文案">
                        <el-input v-model="transferConfig.user_recv_perception" maxlength="32" />
                    </el-form-item>
                    <el-form-item label="人工兜底">
                        <el-switch v-model="transferConfig.manual_fallback" :active-value="1" :inactive-value="0" />
                    </el-form-item>
                    <el-form-item label="实名校验阈值">
                        <el-input-number v-model="transferConfig.amount_name_threshold" :min="0.01" :precision="2" />
                        <span class="ml-2">元</span>
                    </el-form-item>
                    <el-form-item label="微信支付公钥ID">
                        <el-input v-model="transferConfig.wechatpay_serial" maxlength="128" placeholder="用于收款实名加密" />
                    </el-form-item>
                    <el-form-item label="微信支付公钥">
                        <el-input
                            v-model="transferConfig.wechatpay_public_key"
                            type="textarea"
                            :rows="4"
                            maxlength="4096"
                            placeholder="金额达到实名校验阈值时，用于加密 user_name"
                        />
                    </el-form-item>
                    <el-form-item label="场景报备信息">
                        <el-input
                            v-model="transferConfig.transfer_scene_report_infos"
                            type="textarea"
                            :rows="3"
                            maxlength="2000"
                            placeholder='必填，JSON数组，如 [{"info_type":"岗位","info_content":"摄影师"}]'
                        />
                    </el-form-item>
                    <el-form-item label="额度提示">
                        <el-input v-model="transferConfig.quota_hint" type="textarea" :rows="2" maxlength="255" />
                    </el-form-item>
                    <div class="panel-tip">
                        启用后，后台结算按钮和定时任务会发起微信商家转账；查询或回调确认已到账后，系统才标记结算完成并写资金流水。
                    </div>
                </el-form>
            </el-card>

            <el-card class="!border-none" shadow="never">
                <template #header>
                    <div class="flex justify-between">
                        <span>结算配置</span>
                        <el-button type="primary" @click="showAddConfig">添加配置</el-button>
                    </div>
                </template>

                <el-table :data="configList" v-loading="configLoading">
                    <el-table-column label="适用范围" min-width="180">
                        <template #default="{ row }">
                            <span>{{ getScopeDisplay(row) }}</span>
                        </template>
                    </el-table-column>
                    <el-table-column prop="settlement_mode_text" label="结算模式" width="110" />
                    <el-table-column label="公司抽成" width="100" align="center">
                        <template #default="{ row }">{{ row.settlement_mode === 1 ? `${row.company_rate}%` : '-' }}</template>
                    </el-table-column>
                    <el-table-column label="队长抽成" width="100" align="center">
                        <template #default="{ row }">{{ row.settlement_mode === 1 ? `${row.leader_rate}%` : '-' }}</template>
                    </el-table-column>
                    <el-table-column label="队员比例" width="100" align="center">
                        <template #default="{ row }">{{ row.settlement_mode === 1 ? `${row.settlement_rate}%` : '-' }}</template>
                    </el-table-column>
                    <el-table-column label="包月金额" width="110" align="right">
                        <template #default="{ row }">{{ row.settlement_mode === 2 ? `¥${formatMoney(row.monthly_fee)}` : '-' }}</template>
                    </el-table-column>
                    <el-table-column prop="min_amount" label="最低金额" width="100" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.min_amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="cycle_text" label="结算周期" width="90" />
                    <el-table-column prop="settle_delay_days" label="延迟天数" width="90" align="center">
                        <template #default="{ row }">{{ row.settle_delay_days }} 天</template>
                    </el-table-column>
                    <el-table-column prop="is_default" label="默认配置" width="90" align="center">
                        <template #default="{ row }">
                            <el-tag v-if="isDefaultConfig(row)" type="success">是</el-tag>
                            <span v-else class="text-muted">否</span>
                        </template>
                    </el-table-column>
                    <el-table-column prop="status_text" label="状态" width="80" />
                    <el-table-column prop="remark" label="备注" min-width="150" show-overflow-tooltip />
                    <el-table-column label="操作" width="120" fixed="right">
                        <template #default="{ row }">
                            <el-button type="primary" link @click="showEditConfig(row)">编辑</el-button>
                            <el-button v-if="!isDefaultConfig(row)" type="danger" link @click="handleDeleteConfig(row)">删除</el-button>
                        </template>
                    </el-table-column>
                </el-table>
            </el-card>
        </template>

        <!-- 创建批次弹窗 -->
        <el-dialog v-model="batchDialogVisible" title="创建结算批次" width="500px">
            <el-form :model="batchForm" label-width="100px">
                <el-form-item label="批次名称">
                    <el-input v-model="batchForm.batch_name" placeholder="可选，默认自动生成" />
                </el-form-item>
                <el-form-item label="结算周期" required>
                    <el-date-picker
                        v-model="batchDateRange"
                        type="daterange"
                        range-separator="至"
                        start-placeholder="开始日期"
                        end-placeholder="结束日期"
                        value-format="YYYY-MM-DD"
                    />
                </el-form-item>
                <el-form-item label="备注">
                    <el-input v-model="batchForm.remark" type="textarea" :rows="3" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="batchDialogVisible = false">取消</el-button>
                <el-button type="primary" @click="handleCreateBatch">确定</el-button>
            </template>
        </el-dialog>

        <!-- 配置编辑弹窗 -->
        <el-dialog v-model="configDialogVisible" :title="configForm.id ? '编辑配置' : '添加配置'" width="620px">
            <el-form :model="configForm" label-width="110px">
                <el-form-item label="适用范围" required>
                    <el-radio-group v-model="configForm.scope_type" @change="handleScopeChange">
                        <el-radio-button :value="1">全员默认</el-radio-button>
                        <el-radio-button :value="2">队伍</el-radio-button>
                        <el-radio-button :value="3">人员</el-radio-button>
                    </el-radio-group>
                </el-form-item>
                <el-form-item v-if="configForm.scope_type === 2" label="服务队伍" required>
                    <el-select v-model="configForm.team_id" filterable placeholder="请选择服务队伍" class="w-full">
                        <el-option v-for="item in teamOptions" :key="item.id" :label="item.name" :value="item.id" />
                    </el-select>
                </el-form-item>
                <el-form-item v-if="configForm.scope_type === 3" label="服务人员" required>
                    <el-select v-model="configForm.staff_id" filterable placeholder="请选择服务人员" class="w-full">
                        <el-option v-for="item in staffOptions" :key="item.id" :label="item.name" :value="item.id" />
                    </el-select>
                </el-form-item>
                <el-form-item label="结算模式" required>
                    <el-radio-group v-model="configForm.settlement_mode" @change="handleModeChange">
                        <el-radio-button :value="1">比例抽成</el-radio-button>
                        <el-radio-button :value="2">包月金额</el-radio-button>
                    </el-radio-group>
                </el-form-item>
                <template v-if="configForm.settlement_mode === 1">
                    <el-form-item label="公司抽成">
                        <el-input-number v-model="configForm.company_rate" :min="0" :max="100" :precision="2" />
                        <span class="ml-2">%</span>
                    </el-form-item>
                    <el-form-item label="队长抽成">
                        <el-input-number v-model="configForm.leader_rate" :min="0" :max="100" :precision="2" />
                        <span class="ml-2">%</span>
                    </el-form-item>
                    <el-form-item label="队员比例">
                        <el-input-number v-model="configSettlementRate" :min="0" :max="100" :precision="2" disabled />
                        <span class="ml-2">%</span>
                    </el-form-item>
                </template>
                <el-form-item v-else label="包月金额" required>
                    <el-input-number v-model="configForm.monthly_fee" :min="0" :precision="2" />
                    <span class="ml-2">元 / 自然月</span>
                </el-form-item>
                <el-form-item label="最低金额">
                    <el-input-number v-model="configForm.min_amount" :min="0" :precision="2" />
                </el-form-item>
                <el-form-item label="结算周期">
                    <el-select v-model="configForm.settle_cycle">
                        <el-option label="月结" :value="1" />
                        <el-option label="周结" :value="2" />
                        <el-option label="单笔结" :value="3" />
                    </el-select>
                </el-form-item>
                <el-form-item label="延迟天数">
                    <el-input-number v-model="configForm.settle_delay_days" :min="0" />
                    <span class="ml-2">天</span>
                </el-form-item>
                <el-form-item label="备注">
                    <el-input v-model="configForm.remark" type="textarea" :rows="2" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="configDialogVisible = false">取消</el-button>
                <el-button type="primary" @click="handleSaveConfig">保存</el-button>
            </template>
        </el-dialog>

        <!-- 结算详情弹窗 -->
        <el-dialog v-model="detailVisible" title="结算详情" width="860px" class="settlement-detail-dialog">
            <template v-if="currentSettlementDetail">
                <div class="detail-section-title">基础信息</div>
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="结算编号">{{ displayText(currentSettlementDetail.settlement_sn) }}</el-descriptions-item>
                    <el-descriptions-item label="状态">
                        <el-tag :type="getStatusType(Number(currentSettlementDetail.status))">
                            {{ displayText(currentSettlementDetail.status_text) }}
                        </el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="服务人员">
                        <div class="detail-staff">
                            <el-avatar
                                v-if="currentSettlementDetail.staff?.avatar"
                                :src="currentSettlementDetail.staff.avatar"
                                :size="28"
                            />
                            <div class="detail-staff-info">
                                <span>{{ displayText(currentSettlementDetail.staff?.name) }}</span>
                                <span class="helper-line">{{ displayText(currentSettlementDetail.staff?.mobile) }}</span>
                            </div>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="订单编号">{{ displayText(currentSettlementDetail.order?.order_sn) }}</el-descriptions-item>
                    <el-descriptions-item label="服务日期">{{ displayText(currentSettlementDetail.service_date) }}</el-descriptions-item>
                    <el-descriptions-item label="套餐">{{ displayText(currentSettlementDetail.order_item?.package_name) }}</el-descriptions-item>
                    <el-descriptions-item label="订单项人员">{{ displayText(currentSettlementDetail.order_item?.staff_name) }}</el-descriptions-item>
                    <el-descriptions-item label="结算类型">{{ displayText(currentSettlementDetail.type_text) }}</el-descriptions-item>
                    <el-descriptions-item label="服务队伍">{{ displayText(currentSettlementDetail.team?.name) }}</el-descriptions-item>
                    <el-descriptions-item label="队长">{{ displayText(currentSettlementDetail.leader?.name) }}</el-descriptions-item>
                </el-descriptions>

                <div class="detail-section-title">金额信息</div>
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="订单金额">¥{{ formatMoney(currentSettlementDetail.order_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="结算模式">{{ displayText(currentSettlementDetail.settlement_mode_text) }}</el-descriptions-item>
                    <el-descriptions-item label="平台抽成">¥{{ formatMoney(currentSettlementDetail.platform_commission_amount ?? currentSettlementDetail.platform_amount ?? currentSettlementDetail.company_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="平台实收分摊">¥{{ formatMoney(currentSettlementDetail.platform_paid_share_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="应补平台">¥{{ formatMoney(currentSettlementDetail.staff_due_platform_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="已补平台">¥{{ formatMoney(currentSettlementDetail.staff_due_collected_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="剩余应补">¥{{ formatMoney(currentSettlementDetail.staff_due_left_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="补收状态">{{ displayText(currentSettlementDetail.staff_due_collect_status_text) }}</el-descriptions-item>
                    <el-descriptions-item label="队长抽成">¥{{ formatMoney(currentSettlementDetail.leader_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="包月金额">¥{{ formatMoney(currentSettlementDetail.monthly_fee_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="本单月费抵扣">¥{{ formatMoney(currentSettlementDetail.monthly_fee_deduct_amount) }}</el-descriptions-item>
                    <el-descriptions-item v-if="Number(currentSettlementDetail.cost_amount || 0) > 0" label="扣除成本">¥{{ formatMoney(currentSettlementDetail.cost_amount) }}</el-descriptions-item>
                    <el-descriptions-item label="结算金额">
                        <span class="detail-amount">¥{{ formatMoney(currentSettlementDetail.actual_amount) }}</span>
                    </el-descriptions-item>
                    <el-descriptions-item label="结算方式">{{ displayText(currentSettlementDetail.settle_way_text) }}</el-descriptions-item>
                    <el-descriptions-item label="结算时间">{{ displayText(formatTime(currentSettlementDetail.settle_time)) }}</el-descriptions-item>
                    <el-descriptions-item label="交易号">{{ displayText(currentSettlementDetail.transaction_id) }}</el-descriptions-item>
                </el-descriptions>

                <div class="detail-section-title">转账摘要</div>
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="转账状态">
                        {{ displayText(currentSettlementDetail.transfer_summary?.status_text) }}
                    </el-descriptions-item>
                    <el-descriptions-item label="待确认">
                        {{ getWaitConfirmText(currentSettlementDetail.transfer_summary) }}
                    </el-descriptions-item>
                    <el-descriptions-item label="商户转账单号">
                        {{ displayText(currentSettlementDetail.transfer_summary?.out_bill_no) }}
                    </el-descriptions-item>
                    <el-descriptions-item label="微信转账单号">
                        {{ displayText(currentSettlementDetail.transfer_summary?.transfer_bill_no) }}
                    </el-descriptions-item>
                    <el-descriptions-item label="失败原因" :span="2">
                        {{ displayText(currentSettlementDetail.transfer_summary?.fail_reason || currentSettlementDetail.fail_reason) }}
                    </el-descriptions-item>
                    <el-descriptions-item label="备注" :span="2">{{ displayText(currentSettlementDetail.remark) }}</el-descriptions-item>
                </el-descriptions>

                <div class="detail-section-title">补收记录</div>
                <el-table
                    :data="currentSettlementDetail.repays || []"
                    border
                    empty-text="暂无补收记录"
                >
                    <el-table-column prop="repay_sn" label="补收编号" min-width="150" show-overflow-tooltip />
                    <el-table-column prop="amount" label="金额" width="110" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="collect_way_text" label="方式" width="110" />
                    <el-table-column prop="pay_status_text" label="状态" width="110" />
                    <el-table-column prop="transaction_id" label="交易号" min-width="160" show-overflow-tooltip>
                        <template #default="{ row }">{{ displayText(row.transaction_id) }}</template>
                    </el-table-column>
                    <el-table-column prop="remark" label="备注" min-width="160" show-overflow-tooltip>
                        <template #default="{ row }">{{ displayText(row.remark) }}</template>
                    </el-table-column>
                    <el-table-column prop="pay_time" label="补收时间" width="160">
                        <template #default="{ row }">{{ displayText(formatTime(row.pay_time)) }}</template>
                    </el-table-column>
                </el-table>
            </template>
        </el-dialog>

        <!-- 转账明细弹窗 -->
        <el-dialog v-model="transferDetailVisible" title="转账明细" width="980px" class="settlement-detail-dialog">
            <template v-if="currentTransferDetail">
                <el-descriptions :column="3" border>
                    <el-descriptions-item label="结算编号">{{ displayText(currentTransferDetail.settlement_sn) }}</el-descriptions-item>
                    <el-descriptions-item label="结算状态">{{ displayText(currentTransferDetail.status_text) }}</el-descriptions-item>
                    <el-descriptions-item label="转账状态">
                        {{ displayText(currentTransferDetail.transfer_summary?.status_text) }}
                    </el-descriptions-item>
                </el-descriptions>

                <el-table
                    class="transfer-detail-table"
                    :data="currentTransferDetail.transfers || []"
                    border
                    empty-text="暂无转账记录"
                >
                    <el-table-column prop="out_bill_no" label="商户转账单号" min-width="160" show-overflow-tooltip />
                    <el-table-column prop="transfer_bill_no" label="微信转账单号" min-width="160" show-overflow-tooltip>
                        <template #default="{ row }">{{ displayText(row.transfer_bill_no) }}</template>
                    </el-table-column>
                    <el-table-column prop="amount" label="金额" width="110" align="right">
                        <template #default="{ row }">¥{{ formatMoney(row.amount) }}</template>
                    </el-table-column>
                    <el-table-column prop="status" label="状态" width="120">
                        <template #default="{ row }">
                            <el-tag :type="getTransferStatusType(Number(row.status))">
                                {{ displayText(row.status_text || row.wx_state) }}
                            </el-tag>
                        </template>
                    </el-table-column>
                    <el-table-column prop="openid" label="收款openid" min-width="160" show-overflow-tooltip />
                    <el-table-column prop="package_info" label="确认参数" min-width="160" show-overflow-tooltip>
                        <template #default="{ row }">{{ displayText(row.package_info) }}</template>
                    </el-table-column>
                    <el-table-column prop="fail_reason" label="失败原因" min-width="160" show-overflow-tooltip>
                        <template #default="{ row }">{{ displayText(row.fail_reason) }}</template>
                    </el-table-column>
                    <el-table-column prop="send_time" label="发起时间" width="160">
                        <template #default="{ row }">{{ displayText(formatTime(row.send_time)) }}</template>
                    </el-table-column>
                    <el-table-column prop="success_time" label="到账时间" width="160">
                        <template #default="{ row }">{{ displayText(formatTime(row.success_time)) }}</template>
                    </el-table-column>
                </el-table>
            </template>
        </el-dialog>

        <!-- 线下凭证审核弹窗 -->
        <voucher-audit-modal
            v-model="voucherAuditModalVisible"
            :order-data="voucherAuditData"
            @success="handleVoucherAuditSuccess"
        />
    </div>
</template>

<script setup lang="ts">
import { useRouteFilters } from '@/hooks/useRouteFilters'
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed,onMounted, reactive, ref, watch } from 'vue'

import {
addSettlementConfig, auditBatch, batchSettle, cancelBatch, cancelSettlement,
createBatch, deleteSettlementConfig,
doSettle, editSettlementConfig, executeBatch, generateSettlements,
    getBatchList,     getSettlementConfigList, getSettlementDetail,     getSettlementList, getSettlementStatistics,
    getSettlementTransferConfig, getSettlementTransferDetail,
    retrySettlementTransfer, saveSettlementTransferConfig, syncSettlementTransfer, } from '@/api/financial'
import { orderLists } from '@/api/order'
import { staffAll, staffTeamOptions } from '@/api/staff'
import VoucherAuditModal from '@/views/order/lists/components/dialogs/VoucherAuditModal.vue'

type ElTagType = 'success' | 'warning' | 'info' | 'primary' | 'danger' | undefined

const activeTab = ref('records')
const loading = ref(false)
const tableData = ref<any[]>([])
const total = ref(0)
const dateRange = ref<string[]>([])
const selectedIds = ref<number[]>([])
const recordStats = ref<any>({})
const detailVisible = ref(false)
const currentSettlementDetail = ref<any>(null)
const transferDetailVisible = ref(false)
const currentTransferDetail = ref<any>(null)

const batchLoading = ref(false)
const batchList = ref<any[]>([])
const batchTotal = ref(0)
const batchQueryParams = reactive({ page_no: 1, page_size: 15 })
const batchDialogVisible = ref(false)
const batchDateRange = ref<string[]>([])
const batchForm = reactive({ batch_name: '', remark: '' })

const configLoading = ref(false)
const configList = ref<any[]>([])
const configDialogVisible = ref(false)
const staffOptions = ref<any[]>([])
const teamOptions = ref<any[]>([])
const transferConfig = reactive<any>({
    enabled: 0,
    auto_send: 1,
    transfer_scene_id: '',
    transfer_remark: '服务人员结算',
    user_recv_perception: '服务结算',
    manual_fallback: 1,
    amount_name_threshold: 2000,
    wechatpay_serial: '',
    wechatpay_public_key: '',
    transfer_scene_report_infos: '',
    quota_hint: '单笔转账额度以微信商户平台配置为准，金额达到实名校验阈值时必须配置收款实名。'
})
const configForm = reactive<any>({
    id: 0,
    scope_type: 1,
    staff_id: 0,
    team_id: 0,
    settlement_mode: 1,
    settlement_rate: 70,
    company_rate: 30,
    leader_rate: 0,
    monthly_fee: 0,
    min_amount: 0,
    settle_cycle: 1,
    settle_delay_days: 7,
    is_default: 0,
    remark: ''
})

const queryParams = reactive({
    page_no: 1,
    page_size: 15,
    staff_name: '',
    order_sn: '',
    status: '' as any,
    staff_due_collect_status: '' as any,
    batch_id: '' as any,
    start_date: '',
    end_date: ''
})

const batchFilterName = ref('')
const submittingKey = ref('')

const formatMoney = (val: number | string) => {
    const num = Number(val) || 0
    return num.toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

const getStatusType = (status: number): ElTagType => {
    const map: Record<number, ElTagType> = { 0: 'warning', 1: 'success', 2: 'info', 3: 'danger', 4: 'primary', 5: 'info' }
    return map[status]
}

const getBatchStatusType = (status: number): ElTagType => {
    const map: Record<number, ElTagType> = { 0: 'warning', 1: 'primary', 2: 'info', 3: 'success', 4: 'danger' }
    return map[status]
}

const getTransferStatusType = (status: number): ElTagType => {
    const map: Record<number, ElTagType> = { 0: 'info', 1: 'primary', 2: 'warning', 3: 'success', 4: 'danger', 5: 'info' }
    return map[status]
}

const displayText = (val: any) => {
    if (val === null || val === undefined || val === '') {
        return '-'
    }
    return String(val)
}

const formatTime = (val: number | string) => {
    if (!val) return ''
    const num = Number(val)
    const date = Number.isFinite(num) && num > 0
        ? new Date(num < 1e12 ? num * 1000 : num)
        : new Date(String(val).replace(/-/g, '/'))
    if (Number.isNaN(date.getTime())) return String(val)
    const pad = (value: number) => String(value).padStart(2, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}`
}

const getWaitConfirmText = (summary: any) => {
    if (!summary?.count) {
        return '-'
    }
    return `${summary.wait_confirm_count || 0}/${summary.count}`
}

const configSettlementRate = computed(() => {
    const rate = 100 - Number(configForm.company_rate || 0) - Number(configForm.leader_rate || 0)
    return Math.max(Number(rate.toFixed(2)), 0)
})

const getScopeDisplay = (row: any) => {
    if (Number(row.scope_type) === 3) {
        return row.staff?.name ? `人员：${row.staff.name}` : '人员：-'
    }
    if (Number(row.scope_type) === 2) {
        return row.team?.name ? `队伍：${row.team.name}` : '队伍：-'
    }
    return '全员默认'
}

const isDefaultConfig = (row: any) => {
    return Number(row?.is_default || 0) === 1
}

const isNoPayout = (row: any) => {
    return Number(row?.is_no_payout || 0) === 1 || Number(row?.status) === 5 || Number(row?.settle_way) === 5
}

const isTransferSelectable = (row: any) => {
    return [0, 3].includes(Number(row?.status)) && !isNoPayout(row) && !row?.is_refund_blocked
}

const canTransfer = (row: any) => {
    return Number(row?.status) === 0 && !isNoPayout(row) && !row?.is_refund_blocked
}

const canRetryTransfer = (row: any) => {
    return Number(row?.status) === 3 && !isNoPayout(row) && !row?.is_refund_blocked
}

// 待审凭证专区
const voucherLoading = ref(false)
const voucherList = ref<any[]>([])
const voucherTotal = ref(0)
const voucherQueryParams = reactive({ page_no: 1, page_size: 15 })
const voucherAuditModalVisible = ref(false)
const voucherAuditData = ref<any>({})

const fetchVouchers = async () => {
    voucherLoading.value = true
    try {
        const res: any = await orderLists({
            has_voucher_pending: 1,
            page_no: voucherQueryParams.page_no,
            page_size: voucherQueryParams.page_size
        })
        voucherList.value = res.lists || []
        voucherTotal.value = res.count || 0
    } catch (e) {
        console.error('获取待审凭证失败', e)
    } finally {
        voucherLoading.value = false
    }
}

const openVoucherAudit = (row: any) => {
    const pendingReceipt = row.pending_receipt || null
    voucherAuditData.value = {
        id: Number(row.id || 0),
        order_sn: row.order_sn || '',
        pay_amount: Number(pendingReceipt?.amount || row.need_pay_amount || row.pay_amount || 0),
        voucher: pendingReceipt?.pay_voucher || row.pay_voucher || '',
        phase_desc: pendingReceipt?.phase_desc || '',
        collection_owner: pendingReceipt?.collection_owner || (row.collection_owner ? Number(row.collection_owner) : 1),
        receipt_id: Number(pendingReceipt?.id || 0),
        remark: ''
    }
    voucherAuditModalVisible.value = true
}

const handleVoucherAuditSuccess = () => {
    fetchVouchers()
    fetchList()
    fetchStats()
}


const handleDateChange = (val: string[] | null) => {
    queryParams.start_date = val?.[0] || ''
    queryParams.end_date = val?.[1] || ''
}

const handleSelectionChange = (rows: any[]) => {
    selectedIds.value = rows.filter(isTransferSelectable).map(r => r.id)
}

const resetPage = () => {
    queryParams.page_no = 1
    fetchList()
    fetchStats()
}

const resetSearch = () => {
    Object.assign(queryParams, {
        staff_name: '',
        order_sn: '',
        status: '',
        staff_due_collect_status: '',
        batch_id: '',
        start_date: '',
        end_date: ''
    })
    batchFilterName.value = ''
    dateRange.value = []
    resetPage()
}

const isStatActive = (field: 'status' | 'staff_due_collect_status', value: number) => {
    return String(queryParams[field]) === String(value)
}

const toggleStatFilter = (field: 'status' | 'staff_due_collect_status', value: number) => {
    if (isStatActive(field, value)) {
        queryParams[field] = ''
    } else {
        queryParams[field] = value
        if (field === 'status') {
            queryParams.staff_due_collect_status = ''
        } else {
            queryParams.status = ''
        }
    }
    resetPage()
}

const clearBatchFilter = () => {
    queryParams.batch_id = ''
    batchFilterName.value = ''
    resetPage()
}

const viewBatchRecords = (row: any) => {
    queryParams.batch_id = row.id
    batchFilterName.value = row.batch_sn || row.batch_name || ''
    queryParams.page_no = 1
    const alreadyRecords = activeTab.value === 'records'
    activeTab.value = 'records'
    if (alreadyRecords) {
        fetchList()
        fetchStats()
    }
}

const fetchList = async () => {
    loading.value = true
    try {
        const res = await getSettlementList(queryParams)
        tableData.value = res.lists || []
        total.value = res.count || 0
    } finally {
        loading.value = false
    }
}

const fetchStats = async () => {
    const res = await getSettlementStatistics({
        start_date: queryParams.start_date,
        end_date: queryParams.end_date
    })
    recordStats.value = res || {}
}

const showDetail = async (row: any) => {
    const res = await getSettlementDetail({ id: row.id })
    currentSettlementDetail.value = res || null
    detailVisible.value = true
}

const handleSettle = async (row: any) => {
    if (!canTransfer(row)) {
        ElMessage.warning('平台实收不足或无可打款金额，无需向服务人员打款')
        return
    }
    const confirmed = await ElMessageBox.confirm(`确定给 ${row.staff?.name} 发起 ¥${formatMoney(row.actual_amount)} 微信商家转账？`, '确认转账').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `settle-${row.id}`
    try {
        await doSettle({ id: row.id })
        ElMessage.success('操作成功')
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}

const handleBatchSettle = async () => {
    if (!selectedIds.value.length) {
        ElMessage.warning('请选择需要发起转账的结算记录')
        return
    }
    const confirmed = await ElMessageBox.confirm(`确定批量处理选中的 ${selectedIds.value.length} 条结算记录？`, '批量转账').catch(() => false)
    if (!confirmed) return
    submittingKey.value = 'batch-settle'
    try {
        const res: any = await batchSettle({ ids: selectedIds.value })
        ElMessage.success(
            `已发起 ${res.success_count || 0} 条，跳过 ${res.skip_count || 0} 条，失败 ${res.fail_count || 0} 条`
        )
        if (Array.isArray(res?.errors) && res.errors.length) {
            const first = res.errors[0]
            const reason = typeof first === 'string' ? first : first?.message || first?.reason || first?.msg || ''
            ElMessage.warning(reason ? `首条失败原因：${reason}` : `存在 ${res.errors.length} 条失败，请查看明细`)
        }
        selectedIds.value = []
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}

const handleGenerateSettlements = async () => {
    submittingKey.value = 'generate'
    try {
        const res = await generateSettlements({
            start_date: queryParams.start_date,
            end_date: queryParams.end_date
        })
        ElMessage.success(`已生成 ${res.count || 0} 条结算记录`)
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}

const handleRetryTransfer = async (row: any) => {
    if (!canRetryTransfer(row)) {
        ElMessage.warning('平台实收不足或无可打款金额，无需向服务人员打款')
        return
    }
    const confirmed = await ElMessageBox.confirm('确定重新发起微信商家转账？', '重试确认').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `retry-${row.id}`
    try {
        await retrySettlementTransfer({ id: row.id })
        ElMessage.success('重试成功')
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}

const handleSyncTransfer = async (row?: any) => {
    submittingKey.value = row?.id ? `sync-${row.id}` : 'sync-all'
    try {
        const res = await syncSettlementTransfer(row?.id ? { id: row.id } : {})
        ElMessage.success(
            `同步完成：查询 ${res.query_count || 0} 条，已到账 ${res.success_count || 0} 条，待确认 ${res.wait_confirm_count || 0} 条`
        )
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}

const handleCancelSettlement = async (row: any) => {
    const confirmed = await ElMessageBox.confirm('确定取消该笔待结算记录？取消后将回冲关联包月额度', '取消确认').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `cancel-${row.id}`
    try {
        await cancelSettlement({ id: row.id })
        ElMessage.success('取消成功')
        fetchList()
        fetchStats()
    } finally {
        submittingKey.value = ''
    }
}



const showTransferDetail = async (row: any) => {
    const res = await getSettlementTransferDetail({ id: row.id })
    currentTransferDetail.value = res || null
    transferDetailVisible.value = true
}

// 批次相关
const fetchBatchList = async () => {
    batchLoading.value = true
    try {
        const res = await getBatchList(batchQueryParams)
        batchList.value = res.lists || []
        batchTotal.value = res.count || 0
    } finally {
        batchLoading.value = false
    }
}

const showCreateBatch = () => {
    batchForm.batch_name = ''
    batchForm.remark = ''
    batchDateRange.value = []
    batchDialogVisible.value = true
}

const handleCreateBatch = async () => {
    if (!batchDateRange.value?.length) {
        ElMessage.warning('请选择结算周期')
        return
    }
    await createBatch({
        batch_name: batchForm.batch_name,
        settle_start_date: batchDateRange.value[0],
        settle_end_date: batchDateRange.value[1],
        remark: batchForm.remark
    })
    ElMessage.success('创建成功')
    batchDialogVisible.value = false
    fetchBatchList()
}

const handleAuditBatch = async (row: any, status: number) => {
    const action = status === 1 ? '通过' : '拒绝'
    const confirmed = await ElMessageBox.confirm(`确定${action}该批次？`, '审核确认').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `audit-${row.id}-${status}`
    try {
        await auditBatch({ batch_id: row.id, status })
        ElMessage.success('操作成功')
        fetchBatchList()
    } finally {
        submittingKey.value = ''
    }
}

const handleExecuteBatch = async (row: any) => {
    const confirmed = await ElMessageBox.confirm('确定执行该批次结算？', '执行确认').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `execute-${row.id}`
    try {
        const res = await executeBatch({ id: row.id })
        ElMessage.success(
            `执行完成：已发起 ${res.sent_count ?? res.success_count} 条，已到账 ${res.settled_count ?? 0} 条，待确认 ${res.wait_confirm_count ?? 0} 条，失败 ${res.fail_count} 条`
        )
        fetchBatchList()
    } finally {
        submittingKey.value = ''
    }
}

const handleCancelBatch = async (row: any) => {
    const confirmed = await ElMessageBox.confirm('确定取消该批次？', '取消确认').catch(() => false)
    if (!confirmed) return
    submittingKey.value = `batch-cancel-${row.id}`
    try {
        await cancelBatch({ id: row.id })
        ElMessage.success('取消成功')
        fetchBatchList()
    } finally {
        submittingKey.value = ''
    }
}

// 配置相关
const fetchConfigList = async () => {
    configLoading.value = true
    try {
        const [configRes, transferRes, staffRes, teamRes] = await Promise.all([
            getSettlementConfigList(),
            getSettlementTransferConfig(),
            staffAll(),
            staffTeamOptions()
        ])
        configList.value = configRes || []
        Object.assign(transferConfig, transferRes || {})
        staffOptions.value = staffRes || []
        teamOptions.value = teamRes || []
    } finally {
        configLoading.value = false
    }
}

const handleSaveTransferConfig = async () => {
    const res = await saveSettlementTransferConfig(transferConfig)
    Object.assign(transferConfig, res || {})
    ElMessage.success('转账配置已保存')
}

const showAddConfig = () => {
    Object.assign(configForm, {
        id: 0,
        scope_type: 1,
        staff_id: 0,
        team_id: 0,
        settlement_mode: 1,
        settlement_rate: 70,
        company_rate: 30,
        leader_rate: 0,
        monthly_fee: 0,
        min_amount: 0,
        settle_cycle: 1,
        settle_delay_days: 7,
        is_default: 0,
        remark: ''
    })
    configDialogVisible.value = true
}

const showEditConfig = (row: any) => {
    Object.assign(configForm, {
        id: row.id,
        scope_type: Number(row.scope_type || 1),
        staff_id: Number(row.staff_id || 0),
        team_id: Number(row.team_id || 0),
        settlement_mode: Number(row.settlement_mode || 1),
        settlement_rate: Number(row.settlement_rate || 0),
        company_rate: Number(row.company_rate || 0),
        leader_rate: Number(row.leader_rate || 0),
        monthly_fee: Number(row.monthly_fee || 0),
        min_amount: Number(row.min_amount || 0),
        settle_cycle: Number(row.settle_cycle || 1),
        settle_delay_days: Number(row.settle_delay_days || 7),
        is_default: Number(row.is_default || 0),
        status: Number(row.status ?? 1),
        remark: row.remark || ''
    })
    configDialogVisible.value = true
}

const handleSaveConfig = async () => {
    if (configForm.scope_type === 2 && !configForm.team_id) {
        ElMessage.warning('请选择服务队伍')
        return
    }
    if (configForm.scope_type === 3 && !configForm.staff_id) {
        ElMessage.warning('请选择服务人员')
        return
    }
    if (configForm.settlement_mode === 2 && Number(configForm.monthly_fee || 0) <= 0) {
        ElMessage.warning('请填写包月金额')
        return
    }
    if (configForm.settlement_mode === 1 && Number(configForm.company_rate || 0) + Number(configForm.leader_rate || 0) > 100) {
        ElMessage.warning('公司抽成和队长抽成合计不能超过100%')
        return
    }
    configForm.settlement_rate = configForm.settlement_mode === 1 ? configSettlementRate.value : 0
    if (configForm.settlement_mode === 2) {
        configForm.company_rate = 0
        configForm.leader_rate = 0
    } else {
        configForm.monthly_fee = 0
    }
    if (configForm.id) {
        await editSettlementConfig(configForm)
    } else {
        await addSettlementConfig(configForm)
    }
    ElMessage.success('保存成功')
    configDialogVisible.value = false
    fetchConfigList()
}

const handleScopeChange = () => {
    if (configForm.scope_type !== 2) configForm.team_id = 0
    if (configForm.scope_type !== 3) configForm.staff_id = 0
}

const handleModeChange = () => {
    if (configForm.settlement_mode === 1) {
        configForm.monthly_fee = 0
    } else {
        configForm.company_rate = 0
        configForm.leader_rate = 0
        configForm.settlement_rate = 0
    }
}

const handleDeleteConfig = async (row: any) => {
    await ElMessageBox.confirm('确定删除该配置？', '删除确认')
    await deleteSettlementConfig({ id: row.id })
    ElMessage.success('删除成功')
    fetchConfigList()
}

watch(activeTab, (val) => {
    if (val === 'records') {
        fetchList()
        fetchStats()
    }
    else if (val === 'vouchers') fetchVouchers()
    else if (val === 'batch') fetchBatchList()
    else if (val === 'config') fetchConfigList()
})

useRouteFilters(queryParams, ['status'], () => {
    if (activeTab.value === 'records') resetPage()
    else {
        queryParams.page_no = 1
        activeTab.value = 'records'
    }
})

onMounted(() => {
    fetchList()
    fetchStats()
})
</script>

<style scoped>
.stat-card { text-align: center; }
.stat-card--clickable { cursor: pointer; transition: border-color 0.2s, box-shadow 0.2s; }
.stat-card--clickable:hover { border-color: #409EFF; }
.stat-card.is-active { border-color: #409EFF; box-shadow: inset 0 0 0 1px #409EFF; }
.stat-label { font-size: 14px; color: #909399; margin-bottom: 8px; }
.stat-value { font-size: 24px; font-weight: bold; }
.stat-sub { margin-top: 4px; font-size: 12px; color: #909399; }
.text-primary { color: #409EFF; }
.text-success { color: #67C23A; }
.text-warning { color: #E6A23C; }
.text-danger { color: #F56C6C; }
.text-muted { color: #909399; }
.panel-tip { margin-bottom: 16px; font-size: 13px; line-height: 1.7; color: #606266; }
.helper-line { margin-top: 2px; font-size: 12px; color: #909399; }
.transfer-config { max-width: 760px; }
.detail-section-title { margin: 18px 0 10px; font-size: 14px; font-weight: 600; color: #303133; }
.detail-section-title:first-child { margin-top: 0; }
.detail-staff { display: flex; align-items: center; gap: 8px; min-height: 28px; }
.detail-staff-info { display: flex; flex-direction: column; line-height: 1.4; }
.detail-amount { color: #409EFF; font-weight: 600; }
.transfer-detail-table { margin-top: 16px; }
.settlement-detail-dialog :deep(.el-descriptions__label) { width: 120px; color: #606266; }
</style>
