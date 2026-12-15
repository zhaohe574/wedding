<template>
    <div class="wedding-360" v-loading="loading">
        <!-- 顶栏 -->
        <el-card shadow="never" class="!border-none mb-4">
            <div class="w360-header">
                <div class="w360-header__left">
                    <el-button @click="goBack">返回列表</el-button>
                    <div>
                        <div class="w360-header__title-row">
                            <span class="w360-header__title">
                                {{ wedding?.title || '婚礼 360° 档案' }}
                            </span>
                            <el-tag v-if="wedding?.wedding_no" size="small" type="info">
                                {{ wedding.wedding_no }}
                            </el-tag>
                            <el-tag
                                v-if="wedding?.binding_stage_label"
                                size="small"
                                :type="wedding.binding_stage === 'dual' ? 'success' : 'warning'"
                            >
                                {{ wedding.binding_stage_label }}
                            </el-tag>
                            <el-tag v-if="Number(wedding?.dispute_status) === 1" size="small" type="danger">
                                关系争议冻结中
                            </el-tag>
                        </div>
                        <div class="w360-header__meta">
                            <span>婚期：{{ wedding?.event_date || '待定' }}</span>
                            <span>场地：{{ profile?.venue_name || wedding?.venue_name || '未填' }}</span>
                            <span>新郎：{{ profile?.groom_name || '待补' }}</span>
                            <span>新娘：{{ profile?.bride_name || '待补' }}</span>
                        </div>
                    </div>
                </div>
                <div class="w360-header__actions">
                    <el-button @click="load">刷新档案</el-button>
                </div>
            </div>
        </el-card>

        <el-empty v-if="!loading && !wedding" description="未找到对应婚礼档案（商单与企业活动单不纳入婚礼主体）" />

        <!-- 主区 + 右侧常驻决策栏 -->
        <div v-else-if="wedding" class="w360-grid">
            <div class="w360-main">
                <el-card shadow="never" class="!border-none">
                    <el-tabs v-model="activeTab">
                        <!-- 1. 概览 -->
                        <el-tab-pane label="1. 概览" name="overview">
                            <div class="w360-kpis">
                                <div class="w360-kpi">
                                    <div class="w360-kpi__label">关联订单数</div>
                                    <div class="w360-kpi__val">{{ orders.length }} 笔</div>
                                </div>
                                <div class="w360-kpi">
                                    <div class="w360-kpi__label">合同总额</div>
                                    <div class="w360-kpi__val">¥{{ formatMoney(totalOrderAmount) }}</div>
                                </div>
                                <div class="w360-kpi">
                                    <div class="w360-kpi__label">实际已收</div>
                                    <div class="w360-kpi__val is-ok">¥{{ formatMoney(totalPaidAmount) }}</div>
                                </div>
                                <div class="w360-kpi">
                                    <div class="w360-kpi__label">风险与阻塞</div>
                                    <div class="w360-kpi__val" :class="{ 'is-danger': risks.length > 0 }">
                                        {{ risks.length }} 项
                                    </div>
                                </div>
                            </div>

                            <el-descriptions :column="2" border size="small" class="mt-4" title="婚礼档案核心信息（SSOT）">
                                <el-descriptions-item label="婚礼编号">{{ wedding.wedding_no || '-' }}</el-descriptions-item>
                                <el-descriptions-item label="婚期">{{ wedding.event_date || '待定' }}</el-descriptions-item>
                                <el-descriptions-item label="新郎姓名 / 注音">
                                    {{ profile?.groom_name || '-' }}
                                    <span v-if="profile?.groom_pinyin" class="text-tx-secondary ml-1">({{ profile.groom_pinyin }})</span>
                                </el-descriptions-item>
                                <el-descriptions-item label="新娘姓名 / 注音">
                                    {{ profile?.bride_name || '-' }}
                                    <span v-if="profile?.bride_pinyin" class="text-tx-secondary ml-1">({{ profile.bride_pinyin }})</span>
                                </el-descriptions-item>
                                <el-descriptions-item label="男方父母">{{ profile?.groom_parents || '-' }}</el-descriptions-item>
                                <el-descriptions-item label="女方父母">{{ profile?.bride_parents || '-' }}</el-descriptions-item>
                                <el-descriptions-item label="场地 / 宴会厅" :span="2">
                                    {{ profile?.venue_name || wedding.venue_name || '-' }}
                                    <span v-if="profile?.venue_hall"> · {{ profile.venue_hall }}</span>
                                    <span v-if="profile?.venue_address" class="text-tx-secondary ml-2">{{ profile.venue_address }}</span>
                                </el-descriptions-item>
                                <el-descriptions-item label="婚礼避讳" :span="2">
                                    <el-tag
                                        v-for="(t, i) in profile?.taboo_alerts || []"
                                        :key="i"
                                        size="small"
                                        type="warning"
                                        class="mr-1 mb-1"
                                    >{{ t }}</el-tag>
                                    <span v-if="!(profile?.taboo_alerts || []).length" class="text-tx-secondary">暂无登记</span>
                                </el-descriptions-item>
                            </el-descriptions>
                        </el-tab-pane>

                        <!-- 2. 新人与绑定 -->
                        <el-tab-pane :label="`2. 新人与绑定 (${members.length})`" name="members">
                            <div class="flex items-center justify-between mb-3">
                                <span class="font-medium text-sm">婚礼成员与席位</span>
                                <div class="flex gap-2">
                                    <el-button
                                        v-perms="['ops.wedding/createInvite']"
                                        type="primary"
                                        size="small"
                                        @click="inviteDialogVisible = true"
                                    >
                                        代发绑定 / 认领邀请
                                    </el-button>
                                    <el-button
                                        v-perms="['ops.wedding/correctRelation']"
                                        type="warning"
                                        plain
                                        size="small"
                                        @click="openCorrectDialog()"
                                    >
                                        审计纠偏
                                    </el-button>
                                </div>
                            </div>
                            <el-table :data="members" size="small" border>
                                <el-table-column prop="role" label="身份" width="100">
                                    <template #default="{ row }">{{ roleLabel(row.role) }}</template>
                                </el-table-column>
                                <el-table-column prop="display_name" label="展示名" min-width="110" />
                                <el-table-column prop="user_id" label="账号ID" width="90">
                                    <template #default="{ row }">{{ row.user_id || '未认领' }}</template>
                                </el-table-column>
                                <el-table-column prop="contact_mobile" label="联系电话" width="130" />
                                <el-table-column label="成员状态" width="110">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="row.member_status === 'joined' ? 'success' : 'warning'">
                                            {{ memberStatusLabel(row.member_status) }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column label="主联系人" width="90">
                                    <template #default="{ row }">
                                        <el-tag v-if="Number(row.is_primary_contact) === 1" size="small" type="primary">主联系</el-tag>
                                        <span v-else class="text-tx-secondary">—</span>
                                    </template>
                                </el-table-column>
                                <el-table-column label="操作" width="110">
                                    <template #default="{ row }">
                                        <el-button
                                            v-if="row.member_status === 'joined'"
                                            v-perms="['ops.wedding/correctRelation']"
                                            link
                                            type="danger"
                                            size="small"
                                            @click="openCorrectDialog('force_unbind', row.id)"
                                        >
                                            强制解绑
                                        </el-button>
                                    </template>
                                </el-table-column>
                            </el-table>

                            <div class="font-medium text-sm mt-5 mb-2">邀请与认领记录</div>
                            <el-table :data="invitations" size="small" border>
                                <el-table-column prop="invite_code" label="邀请码" width="140" />
                                <el-table-column prop="invite_kind" label="类型" width="110" />
                                <el-table-column prop="target_role" label="目标席位" width="95">
                                    <template #default="{ row }">{{ roleLabel(row.target_role) }}</template>
                                </el-table-column>
                                <el-table-column prop="expected_name" label="预期姓名" min-width="100" />
                                <el-table-column prop="status" label="状态" width="110">
                                    <template #default="{ row }">
                                        <el-tag
                                            size="small"
                                            :type="row.status === 'accepted' ? 'success' : row.status === 'conflict' ? 'danger' : 'info'"
                                        >
                                            {{ row.status }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="conflict_reason" label="冲突说明" min-width="160" show-overflow-tooltip />
                            </el-table>
                        </el-tab-pane>

                        <!-- 3. 订单与财务 -->
                        <el-tab-pane :label="`3. 订单与财务 (${orders.length})`" name="finance">
                            <div class="font-medium text-sm mb-2">关联订单（履约 / 款项双轨独立）</div>
                            <el-table :data="orders" size="small" border>
                                <el-table-column prop="order_sn" label="订单号" min-width="165" />
                                <el-table-column prop="service_date" label="服务日期" width="110" />
                                <el-table-column label="履约状态" width="105">
                                    <template #default="{ row }">
                                        <el-tag size="small">{{ orderStatusLabel(row.order_status) }}</el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column label="应付 / 已付" width="160" align="right">
                                    <template #default="{ row }">
                                        ¥{{ formatMoney(row.pay_amount) }} /
                                        <span class="text-emerald-600">¥{{ formatMoney(row.paid_amount) }}</span>
                                    </template>
                                </el-table-column>
                                <el-table-column label="定金 / 尾款" width="125">
                                    <template #default="{ row }">
                                        <span>定:{{ Number(row.deposit_paid) === 1 ? '已付' : '未付' }}</span>
                                        <span class="ml-2">尾:{{ Number(row.balance_paid) === 1 ? '已付' : '未付' }}</span>
                                    </template>
                                </el-table-column>
                            </el-table>

                            <div class="font-medium text-sm mt-5 mb-2">实际付款人资金流水</div>
                            <el-table :data="payments" size="small" border>
                                <el-table-column prop="payment_sn" label="支付单号" min-width="165" />
                                <el-table-column prop="pay_type" label="款项" width="85">
                                    <template #default="{ row }">{{ payTypeLabel(row.pay_type) }}</template>
                                </el-table-column>
                                <el-table-column label="实际付款人" min-width="140">
                                    <template #default="{ row }">
                                        {{ row.payer_name || (row.payer_user_id ? `账号 #${row.payer_user_id}` : `下单人 #${row.user_id}`) }}
                                    </template>
                                </el-table-column>
                                <el-table-column prop="pay_amount" label="金额" width="110" align="right">
                                    <template #default="{ row }">¥{{ formatMoney(row.pay_amount) }}</template>
                                </el-table-column>
                                <el-table-column label="状态" width="90">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="Number(row.pay_status) === 1 ? 'success' : 'info'">
                                            {{ Number(row.pay_status) === 1 ? '已支付' : '未支付' }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                            </el-table>

                            <div class="font-medium text-sm mt-5 mb-2">退款单与异议核实</div>
                            <el-table v-if="objections.length" :data="objections" size="small" border class="mb-3">
                                <el-table-column prop="objection_sn" label="异议单号" width="160" />
                                <el-table-column prop="status_desc" label="异议状态" width="115">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="row.status === 'escalated' ? 'danger' : 'warning'">
                                            {{ row.status_desc || row.status }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="reason" label="异议说明" min-width="180" show-overflow-tooltip />
                                <el-table-column prop="verify_deadline_text" label="核实SLA截止" width="165" />
                            </el-table>
                            <el-table :data="refunds" size="small" border>
                                <el-table-column prop="refund_sn" label="退款单号" min-width="165" />
                                <el-table-column label="退款金额" width="110" align="right">
                                    <template #default="{ row }">¥{{ formatMoney(row.refund_amount) }}</template>
                                </el-table-column>
                                <el-table-column label="暂停状态" width="110">
                                    <template #default="{ row }">
                                        <el-tag v-if="Number(row.is_paused_by_objection) === 1" size="small" type="danger">异议暂停打款</el-tag>
                                        <span v-else class="text-tx-secondary">正常</span>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="refund_reason" label="退款原因" min-width="160" show-overflow-tooltip />
                            </el-table>
                        </el-tab-pane>

                        <!-- 4. 婚礼筹备与团队 -->
                        <el-tab-pane label="4. 筹备与回执" name="prep">
                            <div class="w360-subbox mb-4">
                                <div class="flex items-center justify-between mb-2">
                                    <span class="font-medium text-sm">仪式终版双签回执</span>
                                    <el-button
                                        v-if="workspace && workspacePath"
                                        type="primary"
                                        link
                                        size="small"
                                        @click="openWorkspace"
                                    >
                                        前往婚礼方案编辑 ›
                                    </el-button>
                                </div>
                                <template v-if="workspace">
                                    <div class="flex flex-wrap items-center gap-2 text-xs mb-2">
                                        <el-tag size="small" type="info">当前版本 V{{ workspace.program_version }}</el-tag>
                                        <el-tag
                                            size="small"
                                            :type="workspace.dual_receipt?.is_locked ? 'success' : workspace.emergency_execute ? 'warning' : 'info'"
                                        >
                                            {{
                                                workspace.emergency_execute
                                                    ? '应急执行·待补确认'
                                                    : workspace.dual_receipt?.is_locked
                                                      ? '已锁版'
                                                      : '待确认'
                                            }}
                                        </el-tag>
                                        <span v-if="workspace.dual_receipt?.needs_supplemental_confirm" class="text-amber-600">
                                            先锁版后绑定：待后加入方补确认
                                        </span>
                                    </div>
                                    <div class="flex flex-wrap gap-3 text-xs text-tx-regular">
                                        <span v-for="s in workspace.dual_receipt?.seats || []" :key="s.seat_role">
                                            {{ s.seat_label }}（{{ s.signer_name || '未填' }}）：
                                            <b>{{ s.receipt_status_label || s.receipt_status }}</b>
                                        </span>
                                    </div>
                                </template>
                                <span v-else class="text-xs text-tx-secondary">尚未创建婚礼方案执行工作台</span>
                            </div>

                            <el-alert
                                v-if="openMergeConflicts.length"
                                type="warning"
                                show-icon
                                :closable="false"
                                class="mb-4"
                                :title="`存在 ${openMergeConflicts.length} 笔多单合并双锁版冲突，请前往「婚礼方案编辑」选定唯一主方案`"
                            />

                            <div class="font-medium text-sm mb-2">档期确认函双签回执 ({{ confirmLetters.length }})</div>
                            <el-table :data="confirmLetters" size="small" border class="mb-4">
                                <el-table-column prop="config_name" label="确认函模板" min-width="140" />
                                <el-table-column prop="version" label="版本" width="70">
                                    <template #default="{ row }">V{{ row.version }}</template>
                                </el-table-column>
                                <el-table-column prop="confirm_date" label="确认日期" width="110" />
                                <el-table-column label="双方回执进度" min-width="200">
                                    <template #default="{ row }">
                                        <span
                                            v-for="s in row.dual_receipt?.seats || []"
                                            :key="s.seat_role"
                                            class="mr-3 text-xs"
                                        >
                                            {{ s.seat_label }}：{{ s.receipt_status_label || s.receipt_status }}
                                        </span>
                                    </template>
                                </el-table-column>
                            </el-table>

                            <div class="font-medium text-sm mb-2">三合一统一任务 ({{ tasks.length }})</div>
                            <el-table :data="tasks" size="small" border>
                                <el-table-column prop="task_group" label="分组" width="100">
                                    <template #default="{ row }">{{ taskGroupLabel(row.task_group) }}</template>
                                </el-table-column>
                                <el-table-column prop="title" label="任务内容" min-width="200" />
                                <el-table-column prop="assignee_role" label="责任方" width="90" />
                                <el-table-column prop="status" label="状态" width="90">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="row.status === 'done' ? 'success' : 'info'">
                                            {{ row.status === 'done' ? '已完成' : '待办' }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                            </el-table>
                        </el-tab-pane>

                        <!-- 5. 沟通与记录 -->
                        <el-tab-pane :label="`5. 沟通与记录 (${auditLogs.length})`" name="comms">
                            <div class="font-medium text-sm mb-2">CRM 客户跟进记录</div>
                            <el-descriptions v-if="crmCustomer" :column="3" border size="small" class="mb-3">
                                <el-descriptions-item label="客户姓名">{{ crmCustomer.customer_name }}</el-descriptions-item>
                                <el-descriptions-item label="手机号">{{ crmCustomer.customer_mobile }}</el-descriptions-item>
                                <el-descriptions-item label="意向等级">{{ crmCustomer.intention_level || '-' }}</el-descriptions-item>
                            </el-descriptions>
                            <el-table v-if="followRecords.length" :data="followRecords" size="small" border class="mb-5">
                                <el-table-column prop="follow_content" label="跟进内容" min-width="240" />
                                <el-table-column prop="next_follow_content" label="下次计划" min-width="160" />
                                <el-table-column label="时间" width="160">
                                    <template #default="{ row }">{{ formatTs(row.create_time) }}</template>
                                </el-table-column>
                            </el-table>
                            <div v-else class="text-xs text-tx-secondary mb-5">暂无关联 CRM 跟进记录</div>

                            <div class="font-medium text-sm mb-2">不可篡改业务审计日志</div>
                            <el-timeline>
                                <el-timeline-item
                                    v-for="log in auditLogs"
                                    :key="log.id"
                                    :timestamp="formatTs(log.create_time)"
                                    placement="top"
                                >
                                    <div class="text-sm font-medium">
                                        {{ log.action }}
                                        <span class="text-xs text-tx-secondary ml-2">
                                            操作人：{{ log.operator_type }} #{{ log.operator_id }}
                                        </span>
                                    </div>
                                    <div v-if="log.reason" class="text-xs text-tx-regular mt-1">{{ log.reason }}</div>
                                </el-timeline-item>
                            </el-timeline>
                        </el-tab-pane>

                        <!-- 6. 售后与评价 -->
                        <el-tab-pane
                            :label="`6. 售后与评价 (${tickets.length + complaints.length + reviews.length})`"
                            name="aftersale"
                        >
                            <el-alert
                                v-if="maskedPrivateComplaintCount > 0"
                                type="info"
                                show-icon
                                :closable="false"
                                class="mb-3"
                                :title="`当前账号非售后专岗，已按 V11 隐私隔离规则对 ${maskedPrivateComplaintCount} 条私密投诉进行脱敏保护`"
                            />

                            <div class="font-medium text-sm mb-2">售后工单 ({{ tickets.length }})</div>
                            <el-table :data="tickets" size="small" border class="mb-4">
                                <el-table-column prop="ticket_sn" label="工单号" width="150" />
                                <el-table-column prop="title" label="标题" min-width="180" />
                                <el-table-column prop="status" label="状态" width="90" />
                                <el-table-column label="创建时间" width="155">
                                    <template #default="{ row }">{{ formatTs(row.create_time) }}</template>
                                </el-table-column>
                            </el-table>

                            <div class="font-medium text-sm mb-2">投诉记录 ({{ complaints.length }})</div>
                            <el-table :data="complaints" size="small" border class="mb-4">
                                <el-table-column prop="complaint_sn" label="投诉编号" width="150" />
                                <el-table-column label="隐私属性" width="100">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="Number(row.is_private) === 1 ? 'warning' : 'info'">
                                            {{ Number(row.is_private) === 1 ? '私密投诉' : '普通投诉' }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="title" label="标题" min-width="160" />
                                <el-table-column prop="content" label="内容" min-width="200" show-overflow-tooltip />
                            </el-table>

                            <div class="font-medium text-sm mb-2">双人评价（最先过审计唯一主评分）({{ reviews.length }})</div>
                            <el-table :data="reviews" size="small" border>
                                <el-table-column label="评分身份" width="105">
                                    <template #default="{ row }">
                                        <el-tag size="small" :type="Number(row.is_primary) === 1 ? 'primary' : 'info'">
                                            {{ row.role_label || (Number(row.is_primary) === 1 ? '主评分' : '补充印象') }}
                                        </el-tag>
                                    </template>
                                </el-table-column>
                                <el-table-column prop="score" label="综合星级" width="95" />
                                <el-table-column prop="content" label="评价内容" min-width="220" show-overflow-tooltip />
                                <el-table-column label="审核状态" width="95">
                                    <template #default="{ row }">
                                        {{ Number(row.status) === 1 ? '已通过' : Number(row.status) === 2 ? '已拒绝' : '待审核' }}
                                    </template>
                                </el-table-column>
                            </el-table>
                        </el-tab-pane>
                    </el-tabs>
                </el-card>
            </div>

            <!-- 右侧常驻决策栏 -->
            <aside class="w360-rail">
                <el-card shadow="never" class="!border-none mb-4">
                    <template #header>
                        <div class="flex items-center justify-between">
                            <span class="font-bold text-sm">风险与阻塞决策栏</span>
                            <el-tag size="small" :type="risks.length ? 'danger' : 'success'">
                                {{ risks.length ? `${risks.length} 项待关注` : '状态健康' }}
                            </el-tag>
                        </div>
                    </template>
                    <div v-if="risks.length" class="w360-risk-list">
                        <div
                            v-for="r in risks"
                            :key="r.code"
                            class="w360-risk"
                            :class="`w360-risk--${r.level}`"
                        >
                            <div class="w360-risk__title">{{ r.title }}</div>
                            <div class="w360-risk__desc">{{ r.desc }}</div>
                        </div>
                    </div>
                    <div v-else class="text-xs text-tx-secondary py-2">
                        当前婚礼无关系争议、无退款异议暂停、无合并冲突。
                    </div>
                </el-card>

                <el-card shadow="never" class="!border-none mb-4">
                    <template #header>
                        <span class="font-bold text-sm">岗位快捷动作</span>
                    </template>
                    <div class="flex flex-col gap-2">
                        <el-button
                            v-perms="['ops.wedding/createInvite']"
                            type="primary"
                            plain
                            @click="inviteDialogVisible = true"
                        >
                            代发绑定 / 认领邀请
                        </el-button>
                        <el-button
                            v-if="workspace && workspacePath"
                            plain
                            @click="openWorkspace"
                        >
                            进入婚礼方案编辑
                        </el-button>
                        <el-button
                            v-if="refundPath"
                            plain
                            @click="router.push({ path: refundPath, query: objections.length ? { tab: 'objection' } : {} })"
                        >
                            前往退款与异议核实
                        </el-button>
                        <el-button
                            v-perms="['ops.wedding/correctRelation']"
                            type="warning"
                            plain
                            @click="openCorrectDialog()"
                        >
                            关系争议冻结 / 审计纠偏
                        </el-button>
                    </div>
                </el-card>

                <el-card shadow="never" class="!border-none">
                    <template #header>
                        <span class="font-bold text-sm">主联系与归属摘要</span>
                    </template>
                    <div class="text-xs leading-6 text-tx-regular">
                        <div>当前岗位视角：<b>{{ roleTitleMap[viewerCaps?.primary_role || 'ops'] || '综合运营' }}</b></div>
                        <div>绑定阶段：{{ wedding.binding_stage_label || '-' }}</div>
                        <div>关联订单：{{ orders.length }} 笔</div>
                        <div>有效席位：{{ members.filter((m: any) => m.member_status === 'joined').length }} / 2</div>
                    </div>
                </el-card>
            </aside>
        </div>

        <!-- 代发邀请弹窗 -->
        <el-dialog v-model="inviteDialogVisible" title="代发双人绑定 / 认领邀请" width="460px">
            <el-form :model="inviteForm" label-width="96px">
                <el-form-item label="邀请类型">
                    <el-radio-group v-model="inviteForm.invite_kind">
                        <el-radio label="admin_invite">顾问代发</el-radio>
                        <el-radio label="dual_claim">双人认领</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="目标席位">
                    <el-select v-model="inviteForm.target_role" class="w-full">
                        <el-option label="由认领人自选" value="any" />
                        <el-option label="新郎席位" value="groom" />
                        <el-option label="新娘席位" value="bride" />
                    </el-select>
                </el-form-item>
                <el-form-item label="预期姓名">
                    <el-input v-model="inviteForm.expected_name" placeholder="选填，便于核对身份" />
                </el-form-item>
                <el-form-item label="预留手机号">
                    <el-input v-model="inviteForm.expected_mobile" placeholder="选填，校验首位认领归属" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="inviteDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="submitting" @click="submitInvite">生成邀请</el-button>
            </template>
        </el-dialog>

        <!-- 审计纠偏弹窗 -->
        <el-dialog v-model="correctDialogVisible" title="可审计关系纠偏" width="480px">
            <el-alert
                type="warning"
                show-icon
                :closable="false"
                class="mb-3"
                title="纠偏仅调整后续协作授权，不回写任何历史支付、退款与已签署文件快照，全程写入不可篡改审计日志。"
            />
            <el-form :model="correctForm" label-width="92px">
                <el-form-item label="纠偏动作">
                    <el-select v-model="correctForm.action" class="w-full">
                        <el-option label="争议冻结" value="freeze" />
                        <el-option label="解除争议冻结" value="unfreeze" />
                        <el-option label="强制移除指定成员" value="force_unbind" />
                        <el-option label="解决席位认领冲突" value="resolve_conflict" />
                    </el-select>
                </el-form-item>
                <el-form-item label="审计原因" required>
                    <el-input
                        v-model="correctForm.reason"
                        type="textarea"
                        :rows="3"
                        placeholder="请填写核实依据与处理说明（必填）"
                    />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="correctDialogVisible = false">取消</el-button>
                <el-button type="primary" :loading="submitting" @click="submitCorrect">确认提交</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup name="wedding360Detail">
import { ElMessage } from 'element-plus'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import { weddingCorrectRelation, weddingCreateInvite, weddingDetail } from '@/api/wedding'
import { getMenuPath, getRoutePath } from '@/router'

const route = useRoute()
const router = useRouter()

const loading = ref(false)
const submitting = ref(false)
const activeTab = ref('overview')
const detail = ref<any>(null)

const inviteDialogVisible = ref(false)
const inviteForm = reactive({
    invite_kind: 'admin_invite' as 'admin_invite' | 'dual_claim',
    target_role: 'any' as 'groom' | 'bride' | 'any',
    expected_name: '',
    expected_mobile: '',
})

const correctDialogVisible = ref(false)
const correctForm = reactive({
    action: 'freeze' as 'freeze' | 'unfreeze' | 'force_unbind' | 'resolve_conflict',
    member_id: 0,
    reason: '',
})

const wedding = computed(() => detail.value?.wedding || null)
const profile = computed(() => detail.value?.profile || null)
const members = computed<any[]>(() => wedding.value?.members || [])
const orders = computed<any[]>(() => detail.value?.orders || [])
const payments = computed<any[]>(() => detail.value?.payments || [])
const refunds = computed<any[]>(() => detail.value?.refunds || [])
const invitations = computed<any[]>(() => detail.value?.invitations || [])
const objections = computed<any[]>(() => detail.value?.objections || [])
const workspace = computed(() => detail.value?.workspace || null)
const mergeConflicts = computed<any[]>(() => detail.value?.merge_conflicts || [])
const openMergeConflicts = computed(() => mergeConflicts.value.filter((m) => m.status === 'conflict_deferred'))
const tasks = computed<any[]>(() => detail.value?.tasks || [])
const confirmLetters = computed<any[]>(() => detail.value?.confirm_letters || [])
const crmCustomer = computed(() => detail.value?.crm?.customer || null)
const followRecords = computed<any[]>(() => detail.value?.crm?.follow_records || [])
const tickets = computed<any[]>(() => detail.value?.tickets || [])
const complaints = computed<any[]>(() => detail.value?.complaints || [])
const maskedPrivateComplaintCount = computed(() => Number(detail.value?.masked_private_complaint_count || 0))
const reviews = computed<any[]>(() => detail.value?.reviews || [])
const risks = computed<any[]>(() => detail.value?.risks || [])
const viewerCaps = computed(() => detail.value?.viewer_caps || {})
const auditLogs = computed<any[]>(() => detail.value?.audit_logs || [])

const totalOrderAmount = computed(() => orders.value.reduce((s, o) => s + Number(o.pay_amount || 0), 0))
const totalPaidAmount = computed(() => orders.value.reduce((s, o) => s + Number(o.paid_amount || 0), 0))

const workspacePath = computed(() => getRoutePath('ops.weddingWorkspace/orderLists'))
const refundPath = computed(() => getMenuPath('page.order.refund') || getRoutePath('ops.refund/lists'))

const roleTitleMap: Record<string, string> = {
    admin: '平台管理员',
    finance: '财务专岗',
    cs: '售后客服',
    planner: '策划负责人',
    advisor: '销售顾问',
    ops: '订单运营',
}

const formatMoney = (v: any) => Number(v || 0).toFixed(2)
const formatTs = (ts: any) => {
    const n = Number(ts || 0)
    if (!n) return '-'
    const d = new Date(n * 1000)
    const pad = (x: number) => String(x).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const roleLabel = (r: string) => ({ groom: '新郎', bride: '新娘', proxy: '代办人', any: '双方自选' }[r] || r || '-')
const memberStatusLabel = (s: string) => ({
    joined: '已加入',
    invited: '已邀请',
    placeholder: '已占位',
    frozen: '争议冻结',
    exited: '已退出',
}[s] || s)
const orderStatusLabel = (s: number) => ({
    0: '待确认',
    1: '待支付',
    2: '待服务',
    3: '服务中',
    4: '已完成',
    5: '已评价',
    6: '已取消',
    7: '已暂停',
    8: '已退款',
}[Number(s)] || String(s))
const payTypeLabel = (t: number) => ({ 1: '全款', 2: '定金', 3: '尾款' }[Number(t)] || '收款')
const taskGroupLabel = (g: string) => ({ prep: '备婚筹备', staff_check: '团队自检', material: '物资交接' }[g] || g)

const load = async () => {
    const weddingId = Number(route.query.wedding_id || route.query.id || 0)
    const orderId = Number(route.query.order_id || 0)
    if (weddingId <= 0 && orderId <= 0) {
        detail.value = null
        return
    }
    loading.value = true
    try {
        detail.value = await weddingDetail({
            ...(weddingId > 0 ? { wedding_id: weddingId } : {}),
            ...(orderId > 0 ? { order_id: orderId } : {}),
        })
    } finally {
        loading.value = false
    }
}

const goBack = () => {
    if (window.history.length > 1) {
        router.back()
        return
    }
    const orderPath = getMenuPath('page.order.lists') || getRoutePath('ops.order/lists') || '/order/lists'
    router.push(orderPath)
}

const openWorkspace = () => {
    if (!workspacePath.value || !workspace.value?.order_id) return
    router.push({ path: workspacePath.value, query: { order_id: workspace.value.order_id } })
}

const openCorrectDialog = (action: 'freeze' | 'unfreeze' | 'force_unbind' | 'resolve_conflict' = 'freeze', memberId = 0) => {
    correctForm.action = action
    correctForm.member_id = memberId
    correctForm.reason = ''
    correctDialogVisible.value = true
}

const submitInvite = async () => {
    if (!wedding.value?.id) return
    submitting.value = true
    try {
        const res: any = await weddingCreateInvite({
            wedding_id: wedding.value.id,
            invite_kind: inviteForm.invite_kind,
            target_role: inviteForm.target_role,
            expected_name: inviteForm.expected_name.trim() || undefined,
            expected_mobile: inviteForm.expected_mobile.trim() || undefined,
            force_new: true,
        })
        ElMessage.success(`邀请已生成，邀请码：${res?.invite_code || '已创建'}`)
        inviteDialogVisible.value = false
        await load()
    } finally {
        submitting.value = false
    }
}

const submitCorrect = async () => {
    if (!wedding.value?.id) return
    if (!correctForm.reason.trim()) {
        ElMessage.warning('请填写审计原因')
        return
    }
    submitting.value = true
    try {
        await weddingCorrectRelation({
            wedding_id: wedding.value.id,
            action: correctForm.action,
            member_id: correctForm.member_id || undefined,
            reason: correctForm.reason.trim(),
        })
        ElMessage.success('已完成纠偏并写入审计日志')
        correctDialogVisible.value = false
        await load()
    } finally {
        submitting.value = false
    }
}

watch(() => [route.query.wedding_id, route.query.order_id, route.query.id], () => {
    load()
})

onMounted(() => {
    load()
})
</script>

<style lang="scss" scoped>
.wedding-360 {
    width: 100%;
}
.w360-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}
.w360-header__left {
    display: flex;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
}
.w360-header__title-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.w360-header__title {
    font-size: 17px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}
.w360-header__meta {
    display: flex;
    gap: 16px;
    flex-wrap: wrap;
    margin-top: 4px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
}
.w360-grid {
    display: flex;
    align-items: flex-start;
    gap: 16px;
}
.w360-main {
    flex: 1;
    min-width: 0;
}
.w360-rail {
    width: 316px;
    flex-shrink: 0;
}
@media (max-width: 1380px) {
    .w360-rail {
        width: 272px;
    }
}
@media (max-width: 1024px) {
    .w360-grid {
        flex-direction: column;
    }
    .w360-rail {
        width: 100%;
    }
}
.w360-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}
.w360-kpi {
    padding: 12px 14px;
    border-radius: 6px;
    background: var(--el-fill-color-light);
    border: 1px solid var(--el-border-color-lighter);
}
.w360-kpi__label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}
.w360-kpi__val {
    margin-top: 6px;
    font-size: 18px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    &.is-ok {
        color: var(--el-color-success);
    }
    &.is-danger {
        color: var(--el-color-danger);
    }
}
.w360-subbox {
    padding: 12px 14px;
    border-radius: 6px;
    background: var(--el-fill-color-lighter);
    border: 1px solid var(--el-border-color-lighter);
}
.w360-risk-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.w360-risk {
    padding: 10px 12px;
    border-radius: 6px;
    border-left: 3px solid var(--el-color-info);
    background: var(--el-fill-color-light);
    &--danger {
        border-left-color: var(--el-color-danger);
    }
    &--warning {
        border-left-color: var(--el-color-warning);
    }
}
.w360-risk__title {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}
.w360-risk__desc {
    margin-top: 4px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
    line-height: 1.5;
}
</style>
