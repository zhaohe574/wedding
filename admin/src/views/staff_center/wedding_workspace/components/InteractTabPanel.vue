<template>
    <div v-loading="loading" class="interact">
        <!-- 状态与模式操作条 -->
        <div class="interact__bar">
            <div class="interact__bar-group">
                <el-tag size="small" effect="plain" :type="config.current_mode === 'rehearsal' ? 'warning' : 'success'">
                    {{ config.current_mode === 'rehearsal' ? '彩排模式' : '正式模式' }}
                </el-tag>
                <span class="interact__switch-label">开启互动</span>
                <el-switch
                    :model-value="config.enabled === 1"
                    size="small"
                    :loading="savingConfig"
                    :disabled="!canWrite || savingConfig"
                    @change="handleToggleEnabled"
                />
                <el-radio-group
                    :model-value="config.current_mode"
                    size="small"
                    :disabled="!canWrite || switchingMode"
                    @change="handleSwitchMode"
                >
                    <el-radio-button label="live">正式模式</el-radio-button>
                    <el-radio-button label="rehearsal">彩排模式</el-radio-button>
                </el-radio-group>
            </div>
            <div class="interact__bar-group">
                <el-button
                    size="small"
                    type="danger"
                    plain
                    :loading="clearingRehearsal"
                    :disabled="!canWrite || clearingRehearsal"
                    @click="handleClearRehearsal"
                >
                    清空彩排
                </el-button>
                <el-button size="small" plain @click="openBlessingsDrawer()">祝福弹幕记录</el-button>
                <el-button size="small" plain @click="openPrecheck">开赛前自检</el-button>
                <el-button size="small" :loading="loading" @click="reloadAll">刷新</el-button>
            </div>
        </div>

        <el-tabs v-model="area">
            <el-tab-pane v-for="name in areas" :key="name" :label="name" :name="name" />
        </el-tabs>
        <section v-if="area === '互动概览'" class="v12-summary">
            <div><small>本场宾客</small><b>{{ currentGuestCount }} 人</b></div>
            <div><small>待开场</small><b>{{ currentRounds.filter(r => r.status === 'waiting').length }} 轮</b></div>
            <div><small>已开奖</small><b>{{ currentRounds.reduce((sum, r) => sum + Number(r.winner_count || 0), 0) }} 份</b></div>
            <div><small>当前主题</small><b>{{ skinNames[config.skin_theme] }}</b></div>
        </section>
        <div v-if="area === '舞台设计' || area === '互动概览'" class="interact__dual v12-dual">
            <el-card v-if="area === '舞台设计'" shadow="never" class="interact__card">
                <template #header>
                    <span class="interact__card-title">视觉与容量</span>
                </template>
                <el-form label-position="top" size="small" class="interact__form">
                    <div class="v12-photo">
                        <img v-if="photo" :src="photo" alt="新人合影" />
                        <div>
                            <b>新人合影</b>
                            <p>迎宾、宾客入场与点亮此刻共用。更换后立即同步大屏。</p>
                            <input type="file" accept="image/jpeg,image/png,image/webp" :disabled="!canWrite || savingConfig" @change="uploadPhoto" />
                            <el-button v-if="photo" link :disabled="!canWrite || savingConfig" @click="resetPhoto">恢复主题背景</el-button>
                        </div>
                    </div>
                    <el-form-item label="背景遮罩">
                        <el-slider v-model="config.bg_opacity" :max="85" :disabled="!canWrite" show-input />
                    </el-form-item>
                    <div class="interact__form-row">
                        <el-form-item label="皮肤主题">
                            <el-select v-model="config.skin_theme" :disabled="!canWrite">
                                <el-option label="红金盛典（中式喜宴）" value="red_gold" />
                                <el-option label="香槟鎏金（轻奢晚宴）" value="champagne_gold" />
                                <el-option label="象牙珍珠（法式白宴）" value="ivory_pearl" />
                                <el-option label="星夜深蓝（梦幻星空）" value="starry_navy" />
                                <el-option label="翡翠宫殿（复古庄园）" value="emerald_palace" />
                                <el-option label="玫瑰丝绒（浪漫花艺）" value="rose_velvet" />
                            </el-select>
                        </el-form-item>
                        <el-form-item label="LED 安全边距">
                            <el-select v-model="config.led_safe_margin_pct" :disabled="!canWrite">
                                <el-option label="0%" :value="0" />
                                <el-option label="3%" :value="3" />
                                <el-option label="5%" :value="5" />
                            </el-select>
                        </el-form-item>
                    </div>
                    <el-form-item label="宾客入场模式">
                        <el-radio-group v-model="config.join_mode" :disabled="!canWrite">
                            <el-radio label="profile_first">标准（600ms 审核）</el-radio>
                            <el-radio label="quick_join">快速入场</el-radio>
                        </el-radio-group>
                    </el-form-item>
                    <el-form-item label="单场人数上限">
                        <div class="interact__inline">
                            <el-input-number
                                v-model="config.max_players"
                                :min="10"
                                :max="2000"
                                :step="10"
                                size="small"
                                :disabled="!canWrite"
                            />
                            <span class="interact__hint">全服上限 {{ globalMaxPlayers }} 人</span>
                        </div>
                    </el-form-item>
                    <el-form-item>
                        <el-button
                            type="primary"
                            size="small"
                            :loading="savingConfig"
                            :disabled="!canWrite || savingConfig"
                            @click="handleSaveConfig"
                        >
                            保存配置
                        </el-button>
                    </el-form-item>
                </el-form>
            </el-card>

            <el-card v-else shadow="never" class="interact__card">
                <template #header>
                    <span class="interact__card-title">宾客小程序码与多屏链接</span>
                </template>
                <div class="interact__qr-wrap">
                    <div class="interact__qr-box">
                        <el-image
                            v-if="qrcode?.ok && qrcode?.url"
                            :src="qrcode.url"
                            :preview-src-list="[qrcode.url]"
                            fit="contain"
                            preview-teleported
                            class="interact__qr-img"
                        />
                        <div v-else class="interact__qr-empty">
                            <span>小程序码不可用</span>
                            <span v-if="qrcode?.scene" class="interact__qr-scene">
                                场景值：{{ qrcode.scene }}
                            </span>
                            <span v-if="qrcode?.reason" class="interact__qr-reason">
                                {{ qrcode.reason }}
                            </span>
                        </div>
                    </div>
                    <div class="interact__qr-side">
                        <div class="interact__qr-meta">
                            <span v-if="qrcode?.env_version">版本：{{ qrcode.env_version }}</span>
                            <span v-if="qrcode?.ok">宾客微信扫码即可入场</span>
                            <span v-else>可点击重新生成尝试恢复</span>
                        </div>
                        <div class="interact__qr-actions">
                            <el-button
                                size="small"
                                :loading="qrcodeRefreshing"
                                :disabled="!canWrite || qrcodeRefreshing"
                                @click="refreshQrcode"
                            >
                                重新生成
                            </el-button>
                            <el-button
                                type="primary"
                                size="small"
                                plain
                                @click="openConsole"
                            >
                                打开导播主控台 ↗
                            </el-button>
                            <el-tag
                                v-if="padConsoleActive"
                                size="small"
                                type="success"
                                effect="plain"
                                :title="
                                    padConsoleExpireAt
                                        ? `场控码有效期至 ${formatTime(padConsoleExpireAt)}`
                                        : '场控码有效'
                                "
                            >
                                场控码 {{ padConsoleCode }}
                            </el-tag>
                            <el-tag v-else size="small" type="warning" effect="plain">
                                {{ padConsoleCode ? '场控码已过期' : '场控码未生成' }}
                            </el-tag>
                        </div>
                        <div v-if="!padConsoleActive" class="interact__console-hint">
                            请先在顶部「交付与工具 → 现场执行授权码」生成 8 位场控码后登录导播台
                        </div>
                        <div class="interact__links">
                            <el-button size="small" link type="primary" @click="copyConsoleLink">
                                复制导播主控台链接
                            </el-button>
                            <el-button
                                size="small"
                                link
                                type="primary"
                                :disabled="!hasScreenLink('main')"
                                @click="copyScreenLink('main', '主投屏链接已复制')"
                            >
                                主投屏 (main)
                            </el-button>
                            <el-button
                                size="small"
                                link
                                type="primary"
                                :disabled="!hasScreenLink('mirror')"
                                @click="copyScreenLink('mirror', '同步副屏链接已复制')"
                            >
                                同步副屏 (mirror)
                            </el-button>
                            <el-button
                                size="small"
                                link
                                type="primary"
                                :disabled="!hasScreenLink('qr')"
                                @click="copyScreenLink('qr', '扫码专屏链接已复制')"
                            >
                                扫码专屏 (qr)
                            </el-button>
                        </div>
                    </div>
                </div>
            </el-card>
        </div>

        <!-- 轮次配置表 -->
        <el-card v-if="area === '节目编排'" shadow="never" class="interact__card">
            <template #header>
                <div class="interact__card-head">
                    <span class="interact__card-title">
                        轮次配置
                        <span class="interact__card-sub">
                            {{ config.current_mode === 'rehearsal' ? '彩排场' : '正式场' }} ·
                            已入场宾客 {{ currentGuestCount }} 人
                        </span>
                    </span>
                    <el-button
                        type="primary"
                        size="small"
                        :disabled="!canWrite"
                        @click="openRoundDialog()"
                    >
                        新增轮次
                    </el-button>
                </div>
            </template>
            <div class="v12-sets">
                <button v-for="pack in programs" :key="pack.name" :disabled="!canWrite || savingRound" @click="addProgram(pack)">
                    <b>{{ pack.name }}　＋{{ pack.games.length }} 轮</b>
                    <span>{{ pack.games.map(t => getInteractGameMeta(t).shortLabel).join(' → ') }}</span>
                </button>
            </div>
            <el-table :data="currentRounds" size="small" border>
                <el-table-column label="轮次" width="84">
                    <template #default="{ row, $index }">
                        <div :draggable="canWrite && row.status === 'waiting'" @dragstart="dragIndex = $index"
                            @dragend="dragIndex = -1" @dragover.prevent @drop.prevent="dropRound($index)">
                            {{ row.status === 'waiting' ? '⠿　' : '' }}{{ row.round_no }}
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="互动游戏" width="148">
                    <template #default="{ row }">
                        <el-tag
                            size="small"
                            effect="plain"
                            class="interact__game-tag"
                            :style="gameTagStyle(row.game_type)"
                        >
                            {{ getInteractGameMeta(row.game_type).label }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="标题" prop="title" min-width="150" show-overflow-tooltip />
                <el-table-column label="时长" width="92">
                    <template #default="{ row }">
                        <span :class="{ 'interact__cell-muted': isRoundUntimed(row) }">
                            {{ formatRoundDuration(row) }}
                        </span>
                    </template>
                </el-table-column>
                <el-table-column label="名额" width="64" prop="winner_limit" />
                <el-table-column label="重复中奖" width="86">
                    <template #default="{ row }">
                        {{ row.allow_repeat_winner === 1 ? '允许' : '不允许' }}
                    </template>
                </el-table-column>
                <el-table-column label="奖品" prop="prize_name" min-width="130" show-overflow-tooltip />
                <el-table-column label="状态" width="96">
                    <template #default="{ row }">
                        <el-tag size="small" effect="plain" :type="roundStatusTagType(row.status)">
                            {{ roundStatusText(row.status) }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="实况统计" min-width="172">
                    <template #default="{ row }">
                        <span v-if="row.status === 'waiting'" class="interact__cell-muted">—</span>
                        <span v-else class="interact__round-stats">
                            入场 {{ Number(row.joined_count || 0) }} ·
                            {{ normalizeInteractGameType(row.game_type) === 'shake' ? '摇动' : '参与' }}
                            {{ Number(row.active_shaker_count || 0) }} · 中奖
                            {{ Number(row.winner_count || 0) }}
                        </span>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="240" fixed="right">
                    <template #default="{ row, $index }">
                        <el-button link type="primary" size="small" :disabled="!canWrite || savingRound" @click="copyRound(row)">复制</el-button>
                        <el-button
                            link
                            size="small"
                            :disabled="!canMoveRound($index, -1)"
                            @click="handleMoveRound($index, -1)"
                        >
                            上移
                        </el-button>
                        <el-button
                            link
                            size="small"
                            :disabled="!canMoveRound($index, 1)"
                            @click="handleMoveRound($index, 1)"
                        >
                            下移
                        </el-button>
                        <el-button
                            link
                            type="primary"
                            size="small"
                            :disabled="!canWrite || row.status !== 'waiting'"
                            @click="openRoundDialog(row)"
                        >
                            编辑
                        </el-button>
                        <el-button
                            link
                            type="danger"
                            size="small"
                            :disabled="!canWrite || !['waiting', 'cancelled'].includes(row.status)"
                            @click="handleDeleteRound(row)"
                        >
                            删除
                        </el-button>
                    </template>
                </el-table-column>
            </el-table>
        </el-card>

        <!-- 领奖码核销与成绩记录 -->
        <el-card v-if="area === '奖品与核销'" shadow="never" class="interact__card">
            <template #header>
                <span class="interact__card-title">领奖码核销与成绩记录</span>
            </template>
            <div class="interact__verify">
                <el-input
                    v-model="claimCode"
                    size="small"
                    class="interact__verify-input"
                    maxlength="4"
                    inputmode="numeric"
                    clearable
                    placeholder="输入 4 位领奖码"
                    @input="handleClaimCodeInput"
                    @keyup.enter="() => handleVerifyPrize()"
                />
                <el-button
                    type="primary"
                    size="small"
                    :loading="verifying"
                    :disabled="!canWrite || verifying || !claimCode.trim()"
                    @click="() => handleVerifyPrize()"
                >
                    原子核销
                </el-button>
                <div v-if="verifyResult" class="interact__verify-result" :class="{ 'is-fail': !verifyResult.ok }">
                    <template v-if="verifyResult.ok">
                        核销成功：{{ verifyResult.guest?.display_nickname || '宾客' }}
                        · {{ verifyResult.round_title || '轮次' }}
                        · {{ verifyResult.prize_name || '奖品' }}
                    </template>
                    <template v-else>
                        核销失败：{{ formatVerifyFailMessage(verifyResult) }}
                    </template>
                </div>
            </div>

            <div class="interact__filter">
                <el-select
                    v-model="recordFilter.roundId"
                    size="small"
                    clearable
                    placeholder="全部轮次"
                    class="interact__filter-round"
                    @change="handleRecordFilter"
                    @clear="handleRoundFilterClear"
                >
                    <el-option
                        v-for="round in currentRounds"
                        :key="round.id"
                        :label="`第${round.round_no}轮 · ${round.title}`"
                        :value="round.id"
                    />
                </el-select>
                <el-switch
                    v-model="recordFilter.onlyWinner"
                    size="small"
                    inline-prompt
                    active-text="仅中奖"
                    inactive-text="全部"
                    @change="handleRecordFilter"
                />
                <el-input
                    v-model="recordFilter.claimCode"
                    size="small"
                    clearable
                    class="interact__filter-code"
                    placeholder="领奖码搜索"
                    @keyup.enter="handleRecordFilter"
                    @clear="handleRecordFilter"
                />
                <el-button size="small" @click="handleRecordFilter">查询</el-button>
            </div>

            <el-table v-loading="recordsLoading" :data="records.lists" size="small" border>
                <el-table-column label="轮次" min-width="140" show-overflow-tooltip>
                    <template #default="{ row }">
                        {{ formatRecordRound(row) }}
                    </template>
                </el-table-column>
                <el-table-column label="游戏 / 明细" min-width="220">
                    <template #default="{ row }">
                        <div class="interact__record-game">
                            <el-tag
                                size="small"
                                effect="plain"
                                class="interact__game-tag"
                                :style="gameTagStyle(resolveRecordGameType(row))"
                            >
                                {{ getInteractGameMeta(resolveRecordGameType(row)).shortLabel }}
                            </el-tag>
                            <span
                                v-if="formatRecordDetail(row)"
                                class="interact__record-detail"
                                :title="formatRecordDetail(row)"
                            >
                                {{ formatRecordDetail(row) }}
                            </span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="宾客" min-width="130">
                    <template #default="{ row }">
                        {{ row.guest?.display_nickname || `宾客#${row.guest?.seq_no || row.guest_key || ''}` }}
                    </template>
                </el-table-column>
                <el-table-column label="成绩" width="80">
                    <template #default="{ row }">{{ row.final_count ?? row.score ?? 0 }}</template>
                </el-table-column>
                <el-table-column label="名次" width="70" prop="raw_rank_no" />
                <el-table-column label="中奖" width="80">
                    <template #default="{ row }">
                        <el-tag size="small" effect="plain" :type="row.is_winner === 1 ? 'success' : 'info'">
                            {{ row.is_winner === 1 ? '中奖' : '未中奖' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="领奖码" width="90">
                    <template #default="{ row }">
                        <span v-if="row.claim_code" class="interact__claim-code">{{ row.claim_code }}</span>
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
                <el-table-column label="核销信息" min-width="196">
                    <template #default="{ row }">
                        <div
                            v-if="Number(row.prize_status || 0) === 1 || row.prize_verified_at"
                            class="interact__verified-cell"
                        >
                            <span>{{ row.prize_verified_at ? formatTime(row.prize_verified_at) : '已核销' }}</span>
                            <el-tag
                                v-if="row.prize_verified_by_type"
                                size="small"
                                effect="plain"
                                type="info"
                            >
                                {{ formatVerifierType(row.prize_verified_by_type) }}
                            </el-tag>
                        </div>
                        <span v-else-if="row.is_winner === 1" class="interact__cell-muted">未核销</span>
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="84" fixed="right">
                    <template #default="{ row }">
                        <el-button
                            v-if="
                                !props.writeDisabled &&
                                row.is_winner === 1 &&
                                Number(row.prize_status || 0) === 0 &&
                                !row.prize_verified_at &&
                                row.claim_code
                            "
                            link
                            type="primary"
                            size="small"
                            :loading="verifying && verifyingCode === row.claim_code"
                            :disabled="!canWrite || verifying"
                            @click="handleInlineVerifyPrize(row)"
                        >
                            核销
                        </el-button>
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
            </el-table>
            <div class="interact__pager">
                <el-pagination
                    v-model:current-page="records.page"
                    :page-size="records.limit"
                    :total="records.total"
                    size="small"
                    layout="total, prev, pager, next"
                    @current-change="loadRecords"
                />
            </div>
        </el-card>

        <el-table v-if="area === '现场数据'" :data="currentRounds" stripe>
            <el-table-column prop="title" label="节目" min-width="180" />
            <el-table-column prop="joined_count" label="报名人数" />
            <el-table-column prop="active_shaker_count" label="实际参与" />
            <el-table-column label="参与率">
                <template #default="{ row }">{{ row.joined_count && row.status === 'finished' ? Math.round(100 * row.active_shaker_count / row.joined_count) + '%' : '—' }}</template>
            </el-table-column>
            <el-table-column prop="winner_count" label="中奖数" />
            <el-table-column prop="verified_count" label="已核销" />
        </el-table>
        <el-card v-if="area === '现场数据' && !isRehearsal" shadow="never" class="interact__card">
            <template #header>
                <span class="interact__card-title">互动获客漏斗（正式模式）</span>
            </template>
            <div class="funnel">
                <div v-for="item in funnelItems" :key="item.key" class="funnel__cell">
                    <span class="funnel__label">{{ item.label }}</span>
                    <span class="funnel__value">{{ item.value }}</span>
                    <span class="funnel__rate" :title="item.rateTitle || undefined">{{ item.rate }}</span>
                </div>
            </div>
        </el-card>

        <!-- 开赛前自检弹窗 -->
        <el-dialog v-model="precheckVisible" title="开赛前 6 项自检" width="520px" append-to-body>
            <div class="precheck">
                <el-alert
                    v-if="precheck"
                    :type="precheck.ready ? 'success' : 'warning'"
                    :title="precheck.ready ? '核心项全部就绪' : '存在未就绪项，请检查'"
                    :closable="false"
                    show-icon
                />
                <div v-if="precheck" class="precheck__list">
                    <div v-for="item in precheck.items" :key="item.key" class="precheck__item">
                        <el-tag size="small" effect="plain" :type="item.ok ? 'success' : 'danger'">
                            {{ item.label }}
                        </el-tag>
                        <span class="precheck__detail">{{ item.detail }}</span>
                    </div>
                </div>
                <div v-if="precheck" class="precheck__time">
                    检查时间：{{ formatTime(precheck.checked_at) }}
                </div>
            </div>
            <template #footer>
                <el-button size="small" :loading="precheckLoading" @click="loadPrecheck">
                    重新检查
                </el-button>
                <el-button type="primary" size="small" @click="precheckVisible = false">关闭</el-button>
            </template>
        </el-dialog>

        <!-- 轮次编辑弹窗 -->
        <el-dialog
            v-model="roundDialogVisible"
            :title="roundForm.id ? '编辑轮次' : '新增轮次'"
            width="560px"
            append-to-body
        >
            <el-form label-position="top" size="small">
                <el-form-item label="互动游戏">
                    <el-select
                        :model-value="roundForm.game_type"
                        :disabled="!canChangeGameType"
                        style="width: 100%"
                        @change="handleGameTypeChange"
                    >
                        <el-option
                            v-for="item in INTERACT_GAME_LIST"
                            :key="item.type"
                            :label="item.label"
                            :value="item.type"
                        >
                            <div class="interact__game-option">
                                <span class="interact__game-option-name">{{ item.label }}</span>
                                <span class="interact__game-option-tag">{{ item.sceneTag }}</span>
                            </div>
                        </el-option>
                    </el-select>
                    <div class="interact__hint interact__hint--block">
                        {{ currentRoundGameMeta.subtitle }}
                    </div>
                </el-form-item>

                <el-form-item label="轮次标题">
                    <el-input
                        v-model="roundForm.title"
                        maxlength="80"
                        show-word-limit
                        placeholder="例如：第一轮 · 换敬酒服热身赛"
                    />
                </el-form-item>

                <div class="interact__form-row">
                    <el-form-item
                        v-if="showDurationInput"
                        :label="`时长（秒，${currentRoundGameMeta.minDurationSec}~${currentRoundGameMeta.maxDurationSec}）`"
                    >
                        <el-input-number
                            v-model="roundForm.duration_sec"
                            :min="currentRoundGameMeta.minDurationSec"
                            :max="currentRoundGameMeta.maxDurationSec"
                            size="small"
                        />
                    </el-form-item>
                    <el-form-item v-if="roundForm.game_type !== 'light_together'" label="中奖名额（1~20）">
                        <el-input-number v-model="roundForm.winner_limit" :min="1" :max="20" size="small" />
                    </el-form-item>
                </div>

                <!-- 游戏专属参数区 -->
                <el-alert v-if="roundForm.game_type === 'light_together'" title="按报名人数的八成提示主持人，可随时手动揭晓合影，不计名次。" :closable="false" />
                <div v-else-if="roundForm.game_type !== 'shake'" class="interact__game-config">
                    <div class="interact__game-config-title">
                        {{ currentRoundGameMeta.shortLabel }}参数设置
                    </div>

                    <!-- 大屏星河抽奖 -->
                    <template v-if="roundForm.game_type === 'lucky_draw'">
                        <el-form-item label="抽奖模式">
                            <el-radio-group v-model="roundForm.lucky_draw_mode">
                                <el-radio-button value="avatar_galaxy">头像星河</el-radio-button>
                                <el-radio-button value="table_no">幸运桌号</el-radio-button>
                                <el-radio-button value="blind_box">烫金盲盒</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <template v-if="roundForm.lucky_draw_mode === 'table_no'">
                            <div class="interact__form-row">
                                <el-form-item label="总桌数（2~200）">
                                    <el-input-number
                                        v-model="roundForm.lucky_table_count"
                                        :min="2"
                                        :max="200"
                                        size="small"
                                    />
                                </el-form-item>
                                <el-form-item label="排除桌号（逗号分隔）">
                                    <el-input
                                        v-model="roundForm.lucky_exclude_tables_text"
                                        placeholder="例如：4, 14"
                                        clearable
                                    />
                                </el-form-item>
                            </div>
                        </template>
                        <el-form-item
                            v-else-if="roundForm.lucky_draw_mode === 'blind_box'"
                            label="盲盒数量（3~16）"
                        >
                            <el-input-number
                                v-model="roundForm.lucky_box_count"
                                :min="3"
                                :max="16"
                                size="small"
                            />
                        </el-form-item>
                    </template>

                    <!-- 红包雨 / 喜糖雨 -->
                    <template v-else-if="roundForm.game_type === 'red_packet_rain'">
                        <el-form-item label="掉落主题">
                            <el-radio-group v-model="roundForm.rain_theme">
                                <el-radio-button value="red_packet">红包雨</el-radio-button>
                                <el-radio-button value="wedding_candy">喜糖雨</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <div class="interact__form-row">
                            <el-form-item label="酸柠檬中断连击">
                                <el-switch v-model="roundForm.rain_enable_bomb" />
                            </el-form-item>
                            <el-form-item label="连击双倍阈值（3~20）">
                                <el-input-number
                                    v-model="roundForm.rain_combo_threshold"
                                    :min="3"
                                    :max="20"
                                    size="small"
                                />
                            </el-form-item>
                        </div>
                    </template>

                    <!-- 13.14秒心动卡点 -->
                    <template v-else-if="roundForm.game_type === 'heartbeat_stop'">
                        <el-form-item label="目标秒数（毫秒，3000~60000）">
                            <div class="interact__preset-row">
                                <el-button
                                    v-for="preset in HEARTBEAT_PRESETS"
                                    :key="preset.ms"
                                    size="small"
                                    :type="roundForm.heartbeat_target_ms === preset.ms ? 'primary' : 'default'"
                                    plain
                                    @click="applyHeartbeatPreset(preset.ms)"
                                >
                                    {{ preset.label }}
                                </el-button>
                            </div>
                            <div class="interact__inline">
                                <el-input-number
                                    v-model="roundForm.heartbeat_target_ms"
                                    :min="3000"
                                    :max="60000"
                                    :step="100"
                                    size="small"
                                />
                                <span class="interact__hint">
                                    = {{ (roundForm.heartbeat_target_ms / 1000).toFixed(2) }} 秒 · 总窗口
                                    {{ heartbeatAutoDurationSec }} 秒
                                </span>
                            </div>
                        </el-form-item>
                        <el-form-item label="开场显示计时的时长（毫秒）">
                            <el-input-number v-model="roundForm.heartbeat_blind_after_ms" :min="1000"
                                :max="Math.max(1000, roundForm.heartbeat_target_ms - 1000)" :step="100" size="small" />
                        </el-form-item>
                    </template>

                    <!-- 全场猜拳 -->
                    <template v-else-if="roundForm.game_type === 'rps_knockout'">
                        <div class="interact__form-row">
                            <el-form-item label="每局倒计时（5~15 秒）">
                                <el-input-number
                                    v-model="roundForm.rps_choice_sec"
                                    :min="5"
                                    :max="15"
                                    size="small"
                                />
                            </el-form-item>
                            <el-form-item label="最大局数（2~15）">
                                <el-input-number
                                    v-model="roundForm.rps_max_sub_rounds"
                                    :min="2"
                                    :max="15"
                                    size="small"
                                />
                            </el-form-item>
                        </div>
                        <div class="interact__form-row">
                            <el-form-item label="晋级规则">
                                <el-radio-group v-model="roundForm.rps_advance_rule">
                                    <el-radio-button value="win_or_draw">赢和平晋级</el-radio-button>
                                    <el-radio-button value="win_only">仅赢晋级</el-radio-button>
                                </el-radio-group>
                            </el-form-item>
                            <el-form-item label="出招方式">
                                <el-radio-group v-model="roundForm.rps_host_mode">
                                    <el-radio-button value="manual">主持手动</el-radio-button>
                                    <el-radio-button value="auto_random">系统随机</el-radio-button>
                                </el-radio-group>
                            </el-form-item>
                        </div>
                    </template>

                    <!-- 浪漫祝福弹幕墙 -->
                    <template v-else-if="roundForm.game_type === 'blessing_wall'">
                        <el-form-item label="展示模式">
                            <el-radio-group v-model="roundForm.blessing_display_mode">
                                <el-radio-button value="danmaku">弹幕</el-radio-button>
                                <el-radio-button value="card_wall">卡片</el-radio-button>
                                <el-radio-button value="mixed">混合</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                        <div class="interact__form-row">
                            <el-form-item label="允许照片上墙">
                                <el-switch v-model="roundForm.blessing_allow_photo" />
                            </el-form-item>
                            <el-form-item label="发送冷却（2~30 秒）">
                                <el-input-number
                                    v-model="roundForm.blessing_cooldown_sec"
                                    :min="2"
                                    :max="30"
                                    size="small"
                                />
                            </el-form-item>
                        </div>
                    </template>
                </div>

                <el-form-item v-if="roundForm.game_type !== 'light_together'" label="奖品名称">
                    <el-input
                        v-model="roundForm.prize_name"
                        maxlength="120"
                        show-word-limit
                        placeholder="例如：伴手礼一份"
                    />
                </el-form-item>
                <el-form-item v-if="roundForm.game_type !== 'light_together'" label="允许重复中奖">
                    <el-switch v-model="roundForm.allow_repeat_winner" :active-value="1" :inactive-value="0" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button size="small" @click="roundDialogVisible = false">取消</el-button>
                <el-button
                    type="primary"
                    size="small"
                    :loading="savingRound"
                    :disabled="!canWrite || savingRound"
                    @click="handleSaveRound"
                >
                    保存轮次
                </el-button>
            </template>
        </el-dialog>

        <!-- 祝福弹幕记录抽屉 -->
        <el-drawer
            v-model="blessingsDrawerVisible"
            size="min(860px, 94vw)"
            append-to-body
        >
            <template #header>
                <div class="interact__blessing-head">
                    <span class="interact__card-title">祝福弹幕记录</span>
                    <el-tag
                        size="small"
                        effect="plain"
                        :type="config.current_mode === 'rehearsal' ? 'warning' : 'success'"
                    >
                        {{ config.current_mode === 'rehearsal' ? '彩排场' : '正式场' }}
                    </el-tag>
                    <span class="interact__hint">共 {{ blessingsTotal }} 条</span>
                </div>
            </template>

            <div class="interact__filter">
                <el-select
                    v-model="blessingsFilter.roundId"
                    size="small"
                    clearable
                    placeholder="全部轮次"
                    class="interact__filter-round"
                    @change="loadBlessings"
                    @clear="handleBlessingsRoundClear"
                >
                    <el-option
                        v-for="round in blessingFilterRounds"
                        :key="round.id"
                        :label="`第${round.round_no}轮 · ${round.title}`"
                        :value="round.id"
                    />
                </el-select>
                <el-select
                    v-model="blessingsFilter.auditStatus"
                    size="small"
                    clearable
                    placeholder="全部状态"
                    class="interact__filter-status"
                >
                    <el-option label="通过" value="approved" />
                    <el-option label="待审" value="pending" />
                    <el-option label="已拒" value="rejected" />
                    <el-option label="已隐藏" value="hidden" />
                </el-select>
                <el-button size="small" :loading="blessingsLoading" @click="loadBlessings">
                    刷新
                </el-button>
            </div>

            <el-table
                v-loading="blessingsLoading"
                :data="filteredBlessings"
                size="small"
                border
                empty-text="暂无祝福弹幕记录"
            >
                <el-table-column label="宾客" width="144">
                    <template #default="{ row }">
                        <div class="interact__blessing-guest">
                            <el-avatar
                                v-if="row.display_avatar"
                                :src="row.display_avatar"
                                :size="24"
                                class="interact__blessing-avatar"
                            />
                            <div class="interact__blessing-guest-info">
                                <span
                                    class="interact__blessing-nick"
                                    :title="row.display_nickname || `宾客#${row.seq_no || ''}`"
                                >
                                    {{ row.display_nickname || `宾客#${row.seq_no || ''}` }}
                                </span>
                                <span v-if="row.round_id" class="interact__blessing-round">
                                    {{ formatBlessingRound(row.round_id) }}
                                </span>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="祝福内容" min-width="200">
                    <template #default="{ row }">
                        <span v-if="row.content" class="interact__blessing-content">
                            {{ row.content }}
                        </span>
                        <span v-else class="interact__cell-muted">（纯图片祝福）</span>
                    </template>
                </el-table-column>
                <el-table-column label="合影" width="76" align="center">
                    <template #default="{ row }">
                        <el-image
                            v-if="row.image_url"
                            :src="row.image_url"
                            :preview-src-list="[row.image_url]"
                            fit="cover"
                            preview-teleported
                            class="interact__blessing-thumb"
                        />
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
                <el-table-column label="审核状态" width="84" align="center">
                    <template #default="{ row }">
                        <el-tag
                            size="small"
                            effect="plain"
                            :type="blessingAuditTagType(row.audit_status)"
                        >
                            {{ blessingAuditText(row.audit_status) }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="锦鲤" width="88" align="center">
                    <template #default="{ row }">
                        <el-tag
                            v-if="Number(row.is_drawn_winner) === 1"
                            size="small"
                            effect="plain"
                            type="warning"
                        >
                            中奖锦鲤
                        </el-tag>
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
                <el-table-column label="发送时间" width="148">
                    <template #default="{ row }">
                        <span class="interact__round-stats">{{ formatTime(row.create_time) || '—' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="90" fixed="right" align="center">
                    <template #default="{ row }">
                        <el-button
                            v-if="!props.writeDisabled && row.audit_status !== 'hidden'"
                            link
                            type="danger"
                            size="small"
                            :loading="hidingBlessingId === row.id"
                            :disabled="!canWrite || hidingBlessingId > 0"
                            @click="handleHideBlessing(row)"
                        >
                            隐藏撤回
                        </el-button>
                        <span v-else class="interact__cell-muted">—</span>
                    </template>
                </el-table-column>
            </el-table>
        </el-drawer>
    </div>
</template>

<script setup lang="ts">
import {
    getDefaultInteractGameConfig,
    getInteractGameMeta,
    INTERACT_GAME_LIST,
    type InteractGameType,
    normalizeInteractGameType
} from '@shared/contracts/wedding-interact'
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed, reactive, ref, watch } from 'vue'
import useClipboard from 'vue-clipboard3'

import type {
    WeddingInteractBlessingItem,
    WeddingInteractConfigDto,
    WeddingInteractDetailResult,
    WeddingInteractFunnelDto,
    WeddingInteractPrecheckResult,
    WeddingInteractQrcodeResult,
    WeddingInteractRecordItem,
    WeddingInteractRecordsResult,
    WeddingInteractRoundDto,
    WeddingInteractVerifyPrizeResult
} from '@/api/wedding-interact'
import {
    weddingInteractBlessings,
    weddingInteractClearRehearsal,
    weddingInteractDeleteRound,
    weddingInteractDetail,
    weddingInteractHideBlessing,
    weddingInteractPrecheck,
    weddingInteractQrcode,
    weddingInteractRecords,
    weddingInteractReorderRounds,
    weddingInteractSaveConfig,
    weddingInteractUploadPhoto,
    weddingInteractSaveRound,
    weddingInteractSwitchMode,
    weddingInteractVerifyPrize
} from '@/api/wedding-interact'

const props = withDefaults(
    defineProps<{
        orderId: number
        writeDisabled?: boolean
        active?: boolean
    }>(),
    {
        writeDisabled: false,
        active: true
    }
)

const { toClipboard } = useClipboard()

const loading = ref(false)
const recordsLoading = ref(false)
const savingConfig = ref(false)
const switchingMode = ref(false)
const clearingRehearsal = ref(false)
const savingRound = ref(false)
const reorderingRounds = ref(false)
const verifying = ref(false)
const verifyingCode = ref('')
const qrcodeRefreshing = ref(false)
const precheckLoading = ref(false)

const loadedOrderId = ref(0)
let loadSeq = 0
let recordsSeq = 0
let syncingFromServer = false

const detail = ref<WeddingInteractDetailResult | null>(null)
const cleanConfigSnapshot = ref('')

const areas = ['互动概览', '节目编排', '舞台设计', '奖品与核销', '现场数据']
const area = ref('互动概览')
const skinNames: Record<string, string> = {
    red_gold: '红金盛典', champagne_gold: '香槟鎏金', ivory_pearl: '象牙珍珠',
    starry_navy: '星夜深蓝', emerald_palace: '翡翠宫殿', rose_velvet: '玫瑰丝绒'
}
const photo = ref('')
const config = reactive({
    bg_opacity: 42,
    enabled: 0 as 0 | 1,
    skin_theme: 'red_gold',
    led_safe_margin_pct: 3,
    join_mode: 'profile_first',
    max_players: 500,
    current_mode: 'live'
})

const liveRounds = ref<WeddingInteractRoundDto[]>([])
const rehearsalRounds = ref<WeddingInteractRoundDto[]>([])
const guestCountLive = ref(0)
const guestCountRehearsal = ref(0)
const globalMaxPlayers = ref(1500)
const tokens = reactive({ main: '', mirror: '', qr: '' })
const qrcode = ref<WeddingInteractQrcodeResult | null>(null)
const funnel = ref<WeddingInteractFunnelDto>({
    scan_count: 0,
    joined_count: 0,
    played_count: 0,
    card_click_count: 0,
    staff_view_count: 0,
    schedule_query_count: 0,
    registered_count: 0,
    booked_count: 0
})

const recordFilter = reactive<{
    roundId: number | undefined
    onlyWinner: boolean
    claimCode: string
}>({
    roundId: undefined,
    onlyWinner: false,
    claimCode: ''
})
const records = reactive<WeddingInteractRecordsResult>({
    total: 0,
    page: 1,
    limit: 20,
    lists: []
})

const claimCode = ref('')
const verifyResult = ref<WeddingInteractVerifyPrizeResult | null>(null)

const precheckVisible = ref(false)
const precheck = ref<WeddingInteractPrecheckResult | null>(null)

const blessingsDrawerVisible = ref(false)
const blessingsLoading = ref(false)
const hidingBlessingId = ref(0)
const blessingsTotal = ref(0)
const blessingsList = ref<WeddingInteractBlessingItem[]>([])
const blessingsFilter = reactive<{
    roundId: number | undefined
    auditStatus: string
}>({
    roundId: undefined,
    auditStatus: ''
})
let blessingsSeq = 0

const HEARTBEAT_PRESETS = [
    { label: '5.20s', ms: 5200 },
    { label: '9.99s', ms: 9990 },
    { label: '13.14s', ms: 13140 }
] as const

const roundDialogVisible = ref(false)
const roundForm = reactive({
    id: 0,
    status: 'waiting',
    game_type: 'shake' as InteractGameType,
    title: '',
    duration_sec: 30,
    winner_limit: 6,
    allow_repeat_winner: 0 as 0 | 1,
    prize_name: '',
    // lucky_draw
    lucky_draw_mode: 'avatar_galaxy' as 'avatar_galaxy' | 'table_no' | 'blind_box',
    lucky_table_count: 30,
    lucky_exclude_tables_text: '',
    lucky_box_count: 9,
    // red_packet_rain
    rain_theme: 'red_packet' as 'red_packet' | 'wedding_candy',
    rain_enable_bomb: true,
    rain_combo_threshold: 8,
    // heartbeat_stop
    heartbeat_target_ms: 13140,
    heartbeat_blind_after_ms: 3000,
    // rps_knockout
    rps_choice_sec: 8,
    rps_advance_rule: 'win_or_draw' as 'win_only' | 'win_or_draw',
    rps_max_sub_rounds: 8,
    rps_host_mode: 'manual' as 'manual' | 'auto_random',
    // blessing_wall
    blessing_allow_photo: true,
    blessing_display_mode: 'mixed' as 'danmaku' | 'card_wall' | 'mixed',
    blessing_cooldown_sec: 5,
    blessing_preset_blessings: [] as string[]
})

const currentRoundGameMeta = computed(() => getInteractGameMeta(roundForm.game_type))
const canChangeGameType = computed(() => !roundForm.id || roundForm.status === 'waiting')
const showDurationInput = computed(
    () => !currentRoundGameMeta.value.isUntimed && roundForm.game_type !== 'heartbeat_stop'
)
const heartbeatAutoDurationSec = computed(() => {
    const targetMs = Math.max(3000, Math.min(60000, Math.round(Number(roundForm.heartbeat_target_ms) || 13140)))
    const maxWindowMs = Math.min(70000, targetMs + 8000)
    return Math.max(8, Math.min(70, Math.ceil(maxWindowMs / 1000)))
})

const VERIFY_ERROR_MAP: Record<string, string> = {
    EMPTY_CLAIM_CODE: '请输入 4 位领奖码',
    CLAIM_CODE_NOT_FOUND: '未找到该领奖码，请核对当前模式（正式/彩排）或数字',
    ALREADY_VERIFIED: '该领奖码已核销，请勿重复发奖',
    VERIFY_FAILED: '核销失败，请稍后重试'
}

const VERIFIER_TYPE_MAP: Record<string, string> = {
    admin: '后台',
    staff: '移动端',
    console: '导播台'
}

const canWrite = computed(
    () => !props.writeDisabled && loadedOrderId.value > 0 && loadedOrderId.value === Number(props.orderId)
)

const isRehearsal = computed(() => config.current_mode === 'rehearsal')
const currentRounds = computed(() => (isRehearsal.value ? rehearsalRounds.value : liveRounds.value))
const currentGuestCount = computed(() =>
    isRehearsal.value ? guestCountRehearsal.value : guestCountLive.value
)

const padConsoleCode = computed(() =>
    String(detail.value?.workspace_summary?.pad_console_code || '').trim()
)
const padConsoleExpireAt = computed(
    () => Number(detail.value?.workspace_summary?.pad_console_expire_at || 0)
)
const padConsoleActive = computed(
    () => Boolean(detail.value?.workspace_summary?.pad_console_active) && Boolean(padConsoleCode.value)
)

const roundMap = computed(() => {
    const map = new Map<number, WeddingInteractRoundDto>()
    for (const r of [...liveRounds.value, ...rehearsalRounds.value]) {
        map.set(Number(r.id), r)
    }
    return map
})

const roundLabelMap = computed(() => {
    const map = new Map<number, string>()
    for (const r of [...liveRounds.value, ...rehearsalRounds.value]) {
        const title = String(r.title || '').trim()
        map.set(Number(r.id), title ? `第${r.round_no}轮 · ${title}` : `第${r.round_no}轮`)
    }
    return map
})

const gameTagStyle = (gameType?: string) => {
    const color = getInteractGameMeta(gameType).badgeColor
    return {
        color,
        borderColor: `${color}44`,
        backgroundColor: `${color}12`
    }
}

const isRoundUntimed = (row: WeddingInteractRoundDto): boolean => {
    const meta = getInteractGameMeta(row.game_type)
    const sec = Number(row.duration_sec || 0)
    return (meta.isUntimed && sec <= 0) || sec <= 0
}

const formatRoundDuration = (row: WeddingInteractRoundDto): string => {
    if (isRoundUntimed(row)) return '主持控场'
    return `${Number(row.duration_sec || 0)} 秒`
}

const formatRecordRound = (row: WeddingInteractRecordItem): string => {
    const id = Number(row.round_id || 0)
    if (id && roundLabelMap.value.has(id)) {
        return roundLabelMap.value.get(id) as string
    }
    if (row.round_title) {
        return String(row.round_title)
    }
    return id ? `轮次#${id}` : '—'
}

const resolveRecordGameType = (row: WeddingInteractRecordItem): InteractGameType => {
    if (row.game_type) {
        return normalizeInteractGameType(row.game_type)
    }
    const id = Number(row.round_id || 0)
    if (id) {
        const found = roundMap.value.get(id)
        if (found?.game_type) {
            return normalizeInteractGameType(found.game_type)
        }
    }
    return 'shake'
}

const toFiniteNum = (val: unknown): number | null => {
    if (val === null || val === undefined || val === '') return null
    const num = Number(val)
    return Number.isFinite(num) ? num : null
}

const RPS_MOVE_LABEL_MAP: Record<string, string> = {
    rock: '石头',
    paper: '布',
    scissors: '剪刀'
}

const formatRecordDetail = (row: WeddingInteractRecordItem): string => {
    const gameType = resolveRecordGameType(row)
    const d = row.detail && typeof row.detail === 'object' ? row.detail : null

    switch (gameType) {
        case 'red_packet_rain': {
            if (!d) return ''
            const hits = toFiniteNum(d.hit_count ?? d.hits)
            const jackpot = toFiniteNum(d.jackpot_count ?? d.gold_count)
            const bomb = toFiniteNum(d.bomb_count)
            const combo = toFiniteNum(d.max_combo ?? d.combo)
            const parts: string[] = []
            if (hits !== null) parts.push(`命中 ${hits} 次`)
            if (jackpot !== null && jackpot > 0) parts.push(`金蛋 ${jackpot}`)
            if (bomb !== null && bomb > 0) parts.push(`柠檬 ${bomb}`)
            if (combo !== null && combo > 0) parts.push(`连击 ${combo}`)
            return parts.join(' · ')
        }
        case 'lucky_draw': {
            if (!d) return ''
            const mode = String(d.draw_mode || '').trim()
            const boxNo = toFiniteNum(d.box_no)
            const boxIdx = toFiniteNum(d.box_index)
            const tableNo = toFiniteNum(d.table_no)
            if (mode === 'blind_box') {
                if (boxNo !== null) return `盲盒 #${boxNo}`
                if (boxIdx !== null) return `盲盒 #${boxIdx + 1}`
                return '烫金盲盒'
            }
            if (mode === 'table_no') {
                return tableNo !== null ? `幸运桌号 · ${tableNo}号桌` : '幸运桌号'
            }
            if (mode === 'avatar_galaxy') {
                return '头像星河'
            }
            if (boxNo !== null) return `盲盒 #${boxNo}`
            if (boxIdx !== null) return `盲盒 #${boxIdx + 1}`
            return ''
        }
        case 'heartbeat_stop': {
            if (!d) return ''
            const stoppedMs = toFiniteNum(d.stopped_ms ?? d.elapsed_ms ?? d.stop_ms)
            const diffMs = toFiniteNum(d.diff_ms ?? d.error_ms ?? d.abs_error_ms)
            if (stoppedMs !== null && diffMs !== null) {
                return `${(stoppedMs / 1000).toFixed(3)}s (误差 ${(Math.abs(diffMs) / 1000).toFixed(3)}s)`
            }
            if (stoppedMs !== null) return `${(stoppedMs / 1000).toFixed(3)}s`
            if (diffMs !== null) return `误差 ${(Math.abs(diffMs) / 1000).toFixed(3)}s`
            return ''
        }
        case 'rps_knockout': {
            if (!d) return ''
            const survived = toFiniteNum(d.survived_rounds ?? d.rounds_won ?? d.sub_rounds)
            const eliminated = toFiniteNum(d.eliminated_round)
            const lastMove = RPS_MOVE_LABEL_MAP[String(d.last_move ?? d.move ?? '')] || ''
            const parts: string[] = []
            if (survived !== null) parts.push(`存活 ${survived} 局`)
            if (eliminated !== null && eliminated > 0) parts.push(`第 ${eliminated} 局淘汰`)
            if (lastMove) parts.push(`末招 ${lastMove}`)
            return parts.join(' · ')
        }
        case 'blessing_wall': {
            if (!d) return ''
            const text = String(d.content ?? d.text ?? d.blessing_text ?? '').trim()
            const sendCount = toFiniteNum(d.blessing_count ?? d.send_count)
            const hasPhoto = Boolean(d.has_photo || d.photo_url)
            const parts: string[] = []
            if (text) {
                parts.push(`「${text.length > 16 ? `${text.slice(0, 16)}…` : text}」`)
            } else if (sendCount !== null) {
                parts.push(`发送 ${sendCount} 条祝福`)
            }
            if (hasPhoto) parts.push('含照片')
            return parts.join(' · ')
        }
        case 'shake':
        default: {
            if (!d) return ''
            const peakCps = toFiniteNum(d.peak_cps)
            return peakCps !== null && peakCps > 0 ? `峰值 ${peakCps} 次/秒` : ''
        }
    }
}

const formatVerifierType = (type?: string): string => {
    const key = String(type || '').trim()
    if (!key) return ''
    return VERIFIER_TYPE_MAP[key] || key
}

const formatVerifyFailMessage = (res: WeddingInteractVerifyPrizeResult): string => {
    const base =
        res.message ||
        VERIFY_ERROR_MAP[String(res.code || '')] ||
        '核销失败，请检查领奖码'
    if (res.code === 'ALREADY_VERIFIED') {
        const verifiedAt = Number(res.verified_at || res.record?.prize_verified_at || 0)
        const verifiedBy = formatVerifierType(
            res.verified_by_type || res.record?.prize_verified_by_type
        )
        const parts: string[] = []
        if (verifiedBy) parts.push(`由${verifiedBy}`)
        if (verifiedAt > 0) parts.push(`于 ${formatTime(verifiedAt)}`)
        if (parts.length > 0) {
            return `${base}（${parts.join('')} 核销）`
        }
    }
    return base
}

const buildConfigSnapshot = () =>
    JSON.stringify({
        enabled: Number(config.enabled) === 1 ? 1 : 0,
        bg_opacity: config.bg_opacity,
        skin_theme: String(config.skin_theme || 'red_gold'),
        led_safe_margin_pct: Number(config.led_safe_margin_pct ?? 3),
        join_mode: String(config.join_mode || 'profile_first'),
        max_players: Number(config.max_players) || 500
    })

const syncCleanConfigSnapshot = () => {
    cleanConfigSnapshot.value = buildConfigSnapshot()
}

const isDirty = (): boolean => {
    if (!loadedOrderId.value || !cleanConfigSnapshot.value) return false
    return buildConfigSnapshot() !== cleanConfigSnapshot.value
}

defineExpose({
    isDirty
})

const funnelItems = computed(() => {
    const scan = Math.max(0, Number(funnel.value.scan_count) || 0)
    const rateInfo = (value: number): { rate: string; rateTitle: string } => {
        if (scan <= 0) return { rate: '—', rateTitle: '' }
        const num = Math.max(0, Number(value || 0))
        const rawPct = (num / scan) * 100
        if (rawPct > 100) {
            return {
                rate: '100%（超扫码）',
                rateTitle: `数值 ${num} 大于扫码基准 ${scan}（存在非扫码直入或跨轮复玩）`
            }
        }
        const clamped = Math.min(100, Math.max(0, rawPct))
        return {
            rate: `${Math.round(clamped * 10) / 10}%`,
            rateTitle: ''
        }
    }
    const defs: Array<{ key: keyof WeddingInteractFunnelDto; label: string }> = [
        { key: 'scan_count', label: '扫码' },
        { key: 'joined_count', label: '入场' },
        { key: 'played_count', label: '参玩' },
        { key: 'card_click_count', label: '听纪念卡' },
        { key: 'staff_view_count', label: '看人员' },
        { key: 'schedule_query_count', label: '查档期' },
        { key: 'registered_count', label: '注册' },
        { key: 'booked_count', label: '30天归因成单' }
    ]
    return defs.map((def) => {
        const value = Math.max(0, Number(funnel.value[def.key]) || 0)
        if (def.key === 'scan_count') {
            return {
                key: def.key,
                label: def.label,
                value,
                rate: '基准',
                rateTitle: ''
            }
        }
        const info = rateInfo(value)
        return {
            key: def.key,
            label: def.label,
            value,
            rate: info.rate,
            rateTitle: info.rateTitle
        }
    })
})

const canMoveRound = (index: number, delta: -1 | 1): boolean => {
    if (!canWrite.value || reorderingRounds.value) return false
    const list = currentRounds.value
    const targetIdx = index + delta
    if (index < 0 || targetIdx < 0 || targetIdx >= list.length) return false
    return list[index]?.status === 'waiting' && list[targetIdx]?.status === 'waiting'
}

const roundStatusText = (status: string): string => {
    const map: Record<string, string> = {
        waiting: '待开赛',
        initializing: '初始化',
        preparing: '准备中',
        countdown: '倒计时',
        running: '进行中',
        draining: '收尾中',
        settling: '结算中',
        finished: '已结束',
        anomaly: '异常',
        cancelled: '已作废'
    }
    return map[status] || status
}

const roundStatusTagType = (status: string): 'success' | 'warning' | 'danger' | 'info' | 'primary' => {
    if (status === 'waiting') return 'info'
    if (status === 'finished') return 'success'
    if (status === 'cancelled' || status === 'anomaly') return 'danger'
    return 'warning'
}

const formatTime = (timestamp: number) => {
    if (!timestamp) return ''
    return new Date(timestamp * 1000).toLocaleString('zh-CN', { hour12: false })
}

const resetData = () => {
    syncingFromServer = true
    try {
        config.enabled = 0
        config.skin_theme = 'red_gold'
        config.led_safe_margin_pct = 3
        config.join_mode = 'profile_first'
        config.max_players = 500
        config.current_mode = 'live'
    } finally {
        syncingFromServer = false
    }
    detail.value = null
    cleanConfigSnapshot.value = ''
    liveRounds.value = []
    rehearsalRounds.value = []
    guestCountLive.value = 0
    guestCountRehearsal.value = 0
    tokens.main = ''
    tokens.mirror = ''
    tokens.qr = ''
    qrcode.value = null
    funnel.value = {
        scan_count: 0,
        joined_count: 0,
        played_count: 0,
        card_click_count: 0,
        staff_view_count: 0,
        schedule_query_count: 0,
        registered_count: 0,
        booked_count: 0
    }
    records.total = 0
    records.page = 1
    records.lists = []
    recordsLoading.value = false
    claimCode.value = ''
    verifyingCode.value = ''
    verifyResult.value = null
    precheckVisible.value = false
    precheck.value = null
    blessingsSeq += 1
    blessingsDrawerVisible.value = false
    blessingsLoading.value = false
    hidingBlessingId.value = 0
    blessingsTotal.value = 0
    blessingsList.value = []
    blessingsFilter.roundId = undefined
    blessingsFilter.auditStatus = ''
    roundDialogVisible.value = false
    recordFilter.roundId = undefined
    recordFilter.onlyWinner = false
    recordFilter.claimCode = ''
}

const applyDetail = (result: WeddingInteractDetailResult) => {
    detail.value = result
    const cfg: Partial<WeddingInteractConfigDto> = result.config || {}
    syncingFromServer = true
    try {
        config.enabled = Number(cfg.enabled) === 1 ? 1 : 0
        photo.value = String(cfg.bg_image_url || '')
        config.bg_opacity = Number(cfg.bg_opacity ?? 42)
        config.skin_theme = cfg.skin_theme || 'red_gold'
        config.led_safe_margin_pct = Number(cfg.led_safe_margin_pct ?? 3)
        config.join_mode = cfg.join_mode || 'profile_first'
        config.max_players = Number(cfg.max_players) || 500
        config.current_mode = cfg.current_mode || 'live'
    } finally {
        syncingFromServer = false
    }
    syncCleanConfigSnapshot()
    liveRounds.value = result.live_rounds || []
    rehearsalRounds.value = result.rehearsal_rounds || []
    guestCountLive.value = Number(result.guest_count_live) || 0
    guestCountRehearsal.value = Number(result.guest_count_rehearsal) || 0
    globalMaxPlayers.value = Number(result.global_max_active_players) || 1500
    tokens.main = result.slave_screen_tokens?.main || ''
    tokens.mirror = result.slave_screen_tokens?.mirror || ''
    tokens.qr = result.slave_screen_tokens?.qr || ''
    funnel.value = {
        scan_count: Number(result.funnel?.scan_count) || 0,
        joined_count: Number(result.funnel?.joined_count) || 0,
        played_count: Number(result.funnel?.played_count) || 0,
        card_click_count: Number(result.funnel?.card_click_count) || 0,
        staff_view_count: Number(result.funnel?.staff_view_count) || 0,
        schedule_query_count: Number(result.funnel?.schedule_query_count) || 0,
        registered_count: Number(result.funnel?.registered_count) || 0,
        booked_count: Number(result.funnel?.booked_count) || 0
    }
}

const loadQrcode = async (orderId: number, seq: number, refresh = false) => {
    try {
        const res = await weddingInteractQrcode({
            order_id: orderId,
            refresh: refresh ? 1 : 0
        })
        if (seq === loadSeq && loadedOrderId.value === orderId) {
            qrcode.value = res
        }
    } catch {
        if (seq === loadSeq && loadedOrderId.value === orderId) {
            qrcode.value = null
        }
    }
}

const loadRecords = async () => {
    const orderId = Number(props.orderId) || 0
    if (!orderId || loadedOrderId.value !== orderId) return
    const seq = ++recordsSeq
    recordsLoading.value = true
    try {
        const res = await weddingInteractRecords({
            order_id: orderId,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            round_id: recordFilter.roundId || undefined,
            is_winner: recordFilter.onlyWinner ? 1 : undefined,
            claim_code: recordFilter.claimCode.trim() || undefined,
            page: records.page,
            limit: records.limit
        })
        if (seq !== recordsSeq || loadedOrderId.value !== orderId) return
        records.total = Number(res.total) || 0
        records.page = Number(res.page) || records.page
        records.limit = Number(res.limit) || records.limit
        records.lists = res.lists || []
    } catch {
        if (seq === recordsSeq && loadedOrderId.value === orderId) {
            records.total = 0
            records.lists = []
        }
    } finally {
        if (seq === recordsSeq) {
            recordsLoading.value = false
        }
    }
}

const loadAll = async () => {
    const orderId = Number(props.orderId) || 0
    if (!orderId) {
        loadSeq += 1
        recordsSeq += 1
        loadedOrderId.value = 0
        resetData()
        return
    }
    const seq = ++loadSeq
    loadedOrderId.value = 0
    loading.value = true
    try {
        const res = await weddingInteractDetail({ order_id: orderId })
        if (seq !== loadSeq) return
        applyDetail(res)
        loadedOrderId.value = orderId
        await Promise.all([loadRecords(), loadQrcode(orderId, seq)])
    } catch {
        if (seq === loadSeq) {
            loadedOrderId.value = 0
            resetData()
        }
    } finally {
        if (seq === loadSeq) {
            loading.value = false
        }
    }
}

const reloadAll = () => {
    void loadAll()
}

watch(
    () => props.orderId,
    (nextOrderId) => {
        loadSeq += 1
        recordsSeq += 1
        loadedOrderId.value = 0
        resetData()
        if (props.active && Number(nextOrderId) > 0) {
            void loadAll()
        }
    },
    { immediate: true }
)

watch(
    () => props.active,
    (isActive) => {
        const orderId = Number(props.orderId) || 0
        if (isActive && orderId > 0 && loadedOrderId.value !== orderId && !loading.value) {
            void loadAll()
        }
    }
)

watch(
    () => config.current_mode,
    () => {
        if (syncingFromServer) return
        recordFilter.roundId = undefined
        records.page = 1
        void loadRecords()
    },
    { flush: 'sync' }
)

const warnNotReady = () => {
    ElMessage.warning('互动数据未就绪或正在切换订单，请稍后重试')
}

const handleToggleEnabled = async (value: boolean | string | number) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    const targetOrderId = Number(props.orderId)
    const enabled: 0 | 1 = value ? 1 : 0
    savingConfig.value = true
    try {
        await weddingInteractSaveConfig({ order_id: targetOrderId, enabled })
        if (loadedOrderId.value !== targetOrderId) return
        config.enabled = enabled
        if (cleanConfigSnapshot.value) {
            try {
                const parsed = JSON.parse(cleanConfigSnapshot.value)
                parsed.enabled = enabled
                cleanConfigSnapshot.value = JSON.stringify(parsed)
            } catch {
                syncCleanConfigSnapshot()
            }
        }
        ElMessage.success(enabled ? '互动已开启' : '互动已关闭')
    } catch {
        // 请求层已提示错误
    } finally {
        savingConfig.value = false
    }
}

const handleSwitchMode = async (value: string | number | boolean | undefined) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    const mode = value === 'rehearsal' ? 'rehearsal' : 'live'
    if (mode === config.current_mode) return
    const targetOrderId = Number(props.orderId)
    switchingMode.value = true
    try {
        const res = await weddingInteractSwitchMode({ order_id: targetOrderId, mode })
        if (loadedOrderId.value !== targetOrderId) return
        syncingFromServer = true
        try {
            config.current_mode = res?.current_mode || mode
        } finally {
            syncingFromServer = false
        }
        recordFilter.roundId = undefined
        records.page = 1
        blessingsFilter.roundId = undefined
        verifyResult.value = null
        ElMessage.success(mode === 'rehearsal' ? '已切换至彩排模式' : '已切换至正式模式')
        await loadAll()
        if (blessingsDrawerVisible.value) {
            await loadBlessings()
        }
    } catch {
        // 请求层已提示错误
    } finally {
        switchingMode.value = false
    }
}

const handleClearRehearsal = async () => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    try {
        await ElMessageBox.confirm('将清空全部彩排成绩、宾客与轮次数据并重置为默认彩排轮次，确认继续？', '清空彩排数据', {
            type: 'warning',
            confirmButtonText: '确认清空',
            cancelButtonText: '取消'
        })
    } catch {
        return
    }
    const targetOrderId = Number(props.orderId)
    clearingRehearsal.value = true
    try {
        await weddingInteractClearRehearsal({ order_id: targetOrderId })
        if (loadedOrderId.value !== targetOrderId) return
        ElMessage.success('彩排数据已清空')
        await loadAll()
        if (blessingsDrawerVisible.value && isRehearsal.value) {
            await loadBlessings()
        }
    } catch {
        // 请求层已提示错误
    } finally {
        clearingRehearsal.value = false
    }
}

async function uploadPhoto(event: Event) {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file || !canWrite.value) return
    if (file.size > 8 * 1024 * 1024) return ElMessage.warning('合影需小于 8 MB')
    const orderId = Number(props.orderId)
    savingConfig.value = true
    try {
        const result = await weddingInteractUploadPhoto(orderId, file)
        if (orderId === loadedOrderId.value) photo.value = result.bg_image_url
    } finally { savingConfig.value = false }
}
async function resetPhoto() {
    const orderId = Number(props.orderId)
    if (!canWrite.value || !await ElMessageBox.confirm('恢复主题背景将同步到大屏。', '恢复背景').catch(() => false)) return
    await weddingInteractSaveConfig({ order_id: orderId, bg_image: '' })
    if (orderId === loadedOrderId.value) photo.value = ''
}
type Program = { name: string; games: InteractGameType[] }
const programs: Program[] = [
    { name: '轻松暖场', games: ['blessing_wall', 'red_packet_rain', 'lucky_draw'] },
    { name: '热闹派对', games: ['shake', 'red_packet_rain', 'rps_knockout', 'lucky_draw'] },
    { name: '完整婚礼秀', games: ['blessing_wall', 'red_packet_rain', 'shake', 'heartbeat_stop', 'rps_knockout', 'lucky_draw', 'light_together'] }
]
async function addProgram(pack: Program) {
    if (savingRound.value || !canWrite.value) return
    const order = Number(props.orderId)
    const rehearsal = isRehearsal.value
    const names = pack.games.map(t => getInteractGameMeta(t).shortLabel).join(' → ')
    if (!await ElMessageBox.confirm('保留当前节目，末尾依次添加 ' + names, pack.name, { confirmButtonText: '追加节目' }).catch(() => false)) return
    savingRound.value = true
    let done = 0
    try {
        for (const type of pack.games) {
            if (loadedOrderId.value !== order || rehearsal !== isRehearsal.value) return
            const m = getInteractGameMeta(type)
            const cfg = getDefaultInteractGameConfig(type)
            if (type === 'red_packet_rain') cfg.rain_theme = 'wedding_candy'
            await weddingInteractSaveRound({ order_id: order, is_rehearsal: rehearsal ? 1 : 0,
                game_type: type, title: type === 'red_packet_rain' ? '喜糖雨' : m.label,
                duration_sec: m.defaultDurationSec, winner_limit: m.defaultWinnerLimit,
                game_config: { ...cfg, rules_version: 12 }, allow_repeat_winner: 0, prize_name: '' })
            done++
        }
        ElMessage.success('已追加 ' + done + ' 轮，奖品可在各轮编辑')
    } catch { ElMessage.warning('已添加 ' + done + ' 轮，请核对节目单') }
    finally {
        savingRound.value = false
        if (loadedOrderId.value === order) await loadAll()
    }
}
function copyRound(row: WeddingInteractRoundDto) {
    openRoundDialog(row)
    roundForm.id = 0
    roundForm.status = 'waiting'
    roundForm.title = row.title + ' · 加场'
}
const dragIndex = ref(-1)
async function dropRound(index: number) {
    const start = dragIndex.value
    dragIndex.value = -1
    if (!canWrite.value || reorderingRounds.value || start < 0 || start === index) return
    const list = currentRounds.value
    if (list.slice(Math.min(start, index), Math.max(start, index) + 1).some(r => r.status !== 'waiting')) return
    const ids = list.map(r => r.id)
    ids.splice(index, 0, ...ids.splice(start, 1))
    reorderingRounds.value = true
    try {
        await weddingInteractReorderRounds({ order_id: Number(props.orderId), is_rehearsal: isRehearsal.value ? 1 : 0, round_ids: ids })
        await loadAll()
    } finally { reorderingRounds.value = false }
}
const handleSaveConfig = async () => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    const targetOrderId = Number(props.orderId)
    savingConfig.value = true
    try {
        await weddingInteractSaveConfig({
            order_id: targetOrderId,
            bg_opacity: config.bg_opacity,
            skin_theme: config.skin_theme,
            led_safe_margin_pct: config.led_safe_margin_pct,
            join_mode: config.join_mode,
            max_players: config.max_players
        })
        if (loadedOrderId.value !== targetOrderId) return
        syncCleanConfigSnapshot()
        ElMessage.success('配置已保存')
    } catch {
        // 请求层已提示错误
    } finally {
        savingConfig.value = false
    }
}

const refreshQrcode = async () => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    const orderId = Number(props.orderId) || 0
    if (!orderId) return
    qrcodeRefreshing.value = true
    try {
        const res = await weddingInteractQrcode({ order_id: orderId, refresh: 1 })
        if (loadedOrderId.value !== orderId) return
        qrcode.value = res
        if (res.ok) {
            ElMessage.success('小程序码已重新生成')
        } else {
            ElMessage.warning(res.reason || '小程序码暂不可用')
        }
    } catch {
        // 请求层已提示错误
    } finally {
        qrcodeRefreshing.value = false
    }
}

const copyText = async (text: string, message: string) => {
    if (!text) return
    try {
        await toClipboard(text)
        ElMessage.success(message)
    } catch {
        ElMessage.warning('复制失败，请手动复制链接')
    }
}

const normalizeUrl = (raw?: string): string => {
    const val = String(raw || '').trim()
    if (!val) return ''
    if (/^https?:\/\//i.test(val)) return val
    return `${window.location.origin}${val.startsWith('/') ? val : `/${val}`}`
}

const resolveScreenUrl = (role: 'main' | 'mirror' | 'qr'): string => {
    const backendUrl = normalizeUrl(detail.value?.screen_urls?.[role])
    if (backendUrl) return backendUrl
    const token = tokens[role]
    if (!token) return ''
    return `${window.location.origin}/pc/wedding-screen/?screen_token=${encodeURIComponent(token)}`
}

const hasScreenLink = (role: 'main' | 'mirror' | 'qr'): boolean =>
    Boolean(detail.value?.screen_urls?.[role] || tokens[role])

const copyScreenLink = async (role: 'main' | 'mirror' | 'qr', message: string) => {
    const url = resolveScreenUrl(role)
    if (!url) {
        ElMessage.warning('投屏令牌尚未就绪')
        return
    }
    await copyText(url, message)
}

const consoleUrl = () =>
    normalizeUrl(detail.value?.screen_urls?.console) ||
    `${window.location.origin}/pc/wedding-screen/?mode=console`

const copyConsoleLink = async () => {
    await copyText(consoleUrl(), '导播主控台链接已复制')
}

const openConsole = () => {
    window.open(consoleUrl(), '_blank', 'noopener,noreferrer')
}

// ---------------- 开赛前自检 ----------------

const loadPrecheck = async () => {
    const orderId = Number(props.orderId) || 0
    if (!orderId) return
    precheckLoading.value = true
    try {
        const res = await weddingInteractPrecheck({ order_id: orderId })
        if (loadedOrderId.value !== orderId) return
        precheck.value = res
    } catch {
        // 请求层已提示错误
    } finally {
        precheckLoading.value = false
    }
}

const openPrecheck = () => {
    precheckVisible.value = true
    void loadPrecheck()
}

// ---------------- 轮次 ----------------

const parseExcludeTableNos = (raw: string, maxTable: number): number[] => {
    const set = new Set<number>()
    for (const part of String(raw || '').split(/[,，、\s]+/)) {
        const n = Number.parseInt(part.trim(), 10)
        if (Number.isFinite(n) && n >= 1 && n <= maxTable) {
            set.add(n)
        }
    }
    return Array.from(set).sort((a, b) => a - b)
}

const applyGameConfigToForm = (gameType: InteractGameType, rawConfig?: Record<string, any>) => {
    const merged: Record<string, any> = {
        ...getDefaultInteractGameConfig(gameType),
        ...(rawConfig && typeof rawConfig === 'object' ? rawConfig : {})
    }
    switch (gameType) {
        case 'lucky_draw': {
            const drawMode = String(merged.draw_mode || 'avatar_galaxy')
            roundForm.lucky_draw_mode =
                drawMode === 'table_no' || drawMode === 'blind_box' ? drawMode : 'avatar_galaxy'
            roundForm.lucky_table_count = Math.max(2, Math.min(200, Number(merged.table_count) || 30))
            const excludes = Array.isArray(merged.exclude_table_nos)
                ? merged.exclude_table_nos
                      .map((v: unknown) => Number(v))
                      .filter((v: number) => Number.isFinite(v) && v >= 1)
                : []
            roundForm.lucky_exclude_tables_text = excludes.join(', ')
            roundForm.lucky_box_count = Math.max(3, Math.min(16, Number(merged.box_count) || 9))
            break
        }
        case 'red_packet_rain': {
            roundForm.rain_theme =
                merged.rain_theme === 'wedding_candy' ? 'wedding_candy' : 'red_packet'
            roundForm.rain_enable_bomb = merged.enable_bomb !== undefined ? Boolean(merged.enable_bomb) : true
            roundForm.rain_combo_threshold = Math.max(3, Math.min(20, Number(merged.combo_threshold) || 8))
            break
        }
        case 'heartbeat_stop': {
            const targetMs = Math.max(3000, Math.min(60000, Number(merged.target_ms) || 13140))
            roundForm.heartbeat_target_ms = targetMs
            roundForm.heartbeat_blind_after_ms = Math.max(
                1000,
                Math.min(targetMs - 1000, Number(merged.blind_after_ms) || 3000)
            )
            break
        }
        case 'rps_knockout': {
            roundForm.rps_choice_sec = Math.max(5, Math.min(15, Number(merged.choice_sec) || 8))
            roundForm.rps_advance_rule =
                merged.advance_rule === 'win_only' ? 'win_only' : 'win_or_draw'
            roundForm.rps_max_sub_rounds = Math.max(2, Math.min(15, Number(merged.max_sub_rounds) || 8))
            roundForm.rps_host_mode = merged.host_mode === 'auto_random' ? 'auto_random' : 'manual'
            break
        }
        case 'blessing_wall': {
            roundForm.blessing_allow_photo =
                merged.allow_photo !== undefined ? Boolean(merged.allow_photo) : true
            const displayMode = String(merged.display_mode || 'mixed')
            roundForm.blessing_display_mode =
                displayMode === 'danmaku' || displayMode === 'card_wall' ? displayMode : 'mixed'
            roundForm.blessing_cooldown_sec = Math.max(2, Math.min(30, Number(merged.cooldown_sec) || 5))
            roundForm.blessing_preset_blessings = Array.isArray(merged.preset_blessings)
                ? merged.preset_blessings.map((v: unknown) => String(v)).filter(Boolean)
                : []
            break
        }
        case 'shake':
        default:
            break
    }
}

const buildGameConfigPayload = (): Record<string, any> => {
    switch (roundForm.game_type) {
        case 'lucky_draw': {
            const tableCount = Math.max(2, Math.min(200, Math.round(Number(roundForm.lucky_table_count) || 30)))
            return {
                draw_mode: roundForm.lucky_draw_mode,
                table_count: tableCount,
                exclude_table_nos: parseExcludeTableNos(roundForm.lucky_exclude_tables_text, tableCount),
                box_count: Math.max(3, Math.min(16, Math.round(Number(roundForm.lucky_box_count) || 9)))
            }
        }
        case 'red_packet_rain':
            return {
                rain_theme: roundForm.rain_theme,
                enable_bomb: Boolean(roundForm.rain_enable_bomb),
                combo_threshold: Math.max(3, Math.min(20, Math.round(Number(roundForm.rain_combo_threshold) || 8)))
            }
        case 'heartbeat_stop': {
            const targetMs = Math.max(3000, Math.min(60000, Math.round(Number(roundForm.heartbeat_target_ms) || 13140)))
            const blindAfterMs = Math.max(
                1000,
                Math.min(targetMs - 1000, Math.round(Number(roundForm.heartbeat_blind_after_ms) || 3000))
            )
            const maxWindowMs = Math.max(targetMs + 3000, Math.min(70000, targetMs + 8000))
            return {
                target_ms: targetMs,
                blind_after_ms: blindAfterMs,
                max_window_ms: maxWindowMs
            }
        }
        case 'rps_knockout':
            return {
                choice_sec: Math.max(5, Math.min(15, Math.round(Number(roundForm.rps_choice_sec) || 8))),
                advance_rule: roundForm.rps_advance_rule,
                max_sub_rounds: Math.max(2, Math.min(15, Math.round(Number(roundForm.rps_max_sub_rounds) || 8))),
                host_mode: roundForm.rps_host_mode
            }
        case 'blessing_wall':
            return {
                allow_photo: Boolean(roundForm.blessing_allow_photo),
                display_mode: roundForm.blessing_display_mode,
                cooldown_sec: Math.max(2, Math.min(30, Math.round(Number(roundForm.blessing_cooldown_sec) || 5))),
                preset_blessings: roundForm.blessing_preset_blessings.length
                    ? [...roundForm.blessing_preset_blessings]
                    : (getDefaultInteractGameConfig('blessing_wall').preset_blessings as string[])
            }
        case 'shake':
        default:
            return {}
    }
}

const applyHeartbeatPreset = (ms: number) => {
    roundForm.heartbeat_target_ms = ms
    roundForm.heartbeat_blind_after_ms = Math.min(roundForm.heartbeat_blind_after_ms, ms - 1000)
}

const handleGameTypeChange = (val: string) => {
    const nextType = normalizeInteractGameType(val)
    const meta = getInteractGameMeta(nextType)
    roundForm.game_type = nextType
    roundForm.duration_sec = meta.defaultDurationSec
    if (!roundForm.id) {
        roundForm.winner_limit = meta.defaultWinnerLimit
    }
    applyGameConfigToForm(nextType, getDefaultInteractGameConfig(nextType))
}

const openRoundDialog = (row?: WeddingInteractRoundDto) => {
    const gameType = normalizeInteractGameType(row?.game_type)
    const meta = getInteractGameMeta(gameType)
    roundForm.id = row?.id || 0
    roundForm.status = row?.status || 'waiting'
    roundForm.game_type = gameType
    roundForm.title = row?.title || ''
    roundForm.duration_sec = row
        ? Number(row.duration_sec ?? meta.defaultDurationSec)
        : meta.defaultDurationSec
    roundForm.winner_limit = Number(row?.winner_limit) || meta.defaultWinnerLimit
    roundForm.allow_repeat_winner = row?.allow_repeat_winner === 1 ? 1 : 0
    roundForm.prize_name = row?.prize_name || ''
    applyGameConfigToForm(gameType, row?.game_config)
    roundDialogVisible.value = true
}

const handleSaveRound = async () => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    if (!roundForm.title.trim()) {
        ElMessage.warning('请填写轮次标题')
        return
    }
    const meta = currentRoundGameMeta.value
    const durationSec = meta.isUntimed
        ? 0
        : roundForm.game_type === 'heartbeat_stop'
          ? heartbeatAutoDurationSec.value
          : Math.max(
                meta.minDurationSec,
                Math.min(meta.maxDurationSec, Number(roundForm.duration_sec) || meta.defaultDurationSec)
            )
    const targetOrderId = Number(props.orderId)
    savingRound.value = true
    try {
        await weddingInteractSaveRound({
            order_id: targetOrderId,
            id: roundForm.id || undefined,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            title: roundForm.title.trim(),
            game_type: roundForm.game_type,
            game_config: { ...buildGameConfigPayload(), rules_version: 12 },
            duration_sec: durationSec,
            winner_limit: roundForm.winner_limit,
            allow_repeat_winner: roundForm.allow_repeat_winner,
            prize_name: roundForm.prize_name.trim()
        })
        if (loadedOrderId.value !== targetOrderId) return
        roundDialogVisible.value = false
        ElMessage.success(roundForm.id ? '轮次已更新' : '轮次已新增')
        await loadAll()
    } catch {
        // 请求层已提示错误
    } finally {
        savingRound.value = false
    }
}

const handleMoveRound = async (index: number, delta: -1 | 1) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    if (!canMoveRound(index, delta)) return
    const list = currentRounds.value
    const targetIdx = index + delta
    const ids = list.map((r) => Number(r.id))
    const tmp = ids[index]
    ids[index] = ids[targetIdx]
    ids[targetIdx] = tmp
    const targetOrderId = Number(props.orderId)
    reorderingRounds.value = true
    try {
        await weddingInteractReorderRounds({
            order_id: targetOrderId,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            round_ids: ids
        })
        if (loadedOrderId.value !== targetOrderId) return
        ElMessage.success('轮次顺序已更新')
        await loadAll()
    } catch {
        // 请求层已提示错误
    } finally {
        reorderingRounds.value = false
    }
}

const handleDeleteRound = async (row: WeddingInteractRoundDto) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    try {
        await ElMessageBox.confirm(`确认删除轮次「${row.title || `第${row.round_no}轮`}」？`, '删除轮次', {
            type: 'warning',
            confirmButtonText: '确认删除',
            cancelButtonText: '取消'
        })
    } catch {
        return
    }
    const targetOrderId = Number(props.orderId)
    try {
        await weddingInteractDeleteRound({ order_id: targetOrderId, round_id: row.id })
        if (loadedOrderId.value !== targetOrderId) return
        ElMessage.success('轮次已删除')
        await loadAll()
    } catch {
        // 请求层已提示错误
    }
}

// ---------------- 核销与筛选 ----------------

const handleClaimCodeInput = (val: string) => {
    claimCode.value = String(val || '').replace(/\D/g, '').slice(0, 4)
}

const handleVerifyPrize = async (overrideCode?: string) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    const rawCode = typeof overrideCode === 'string' ? overrideCode : claimCode.value
    const code = String(rawCode || '').replace(/\D/g, '').slice(0, 4)
    if (!code) {
        ElMessage.warning('请输入 4 位领奖码')
        return
    }
    const targetOrderId = Number(props.orderId)
    verifying.value = true
    verifyingCode.value = code
    try {
        const res = await weddingInteractVerifyPrize({
            order_id: targetOrderId,
            claim_code: code,
            is_rehearsal: isRehearsal.value ? 1 : 0
        })
        if (loadedOrderId.value !== targetOrderId) return
        verifyResult.value = res
        if (res?.ok) {
            ElMessage.success('核销成功')
            claimCode.value = ''
            await loadRecords()
            return
        }
        ElMessage.warning(
            formatVerifyFailMessage(res || { ok: false, code: 'VERIFY_FAILED' })
        )
    } catch (err: any) {
        if (loadedOrderId.value === targetOrderId) {
            if (err && typeof err === 'object' && ('ok' in err || 'code' in err)) {
                verifyResult.value = {
                    ok: false,
                    code: String(err.code || 'VERIFY_FAILED'),
                    message: typeof err.message === 'string' ? err.message : undefined,
                    record: err.record,
                    verified_at: err.verified_at,
                    verified_by_type: err.verified_by_type
                }
            }
        }
    } finally {
        verifying.value = false
        verifyingCode.value = ''
    }
}

const handleInlineVerifyPrize = (row: WeddingInteractRecordItem) => {
    const code = String(row.claim_code || '').replace(/\D/g, '').slice(0, 4)
    if (!code) return
    claimCode.value = code
    void handleVerifyPrize(code)
}

const handleRoundFilterClear = () => {
    recordFilter.roundId = undefined
}

const handleRecordFilter = () => {
    if (!recordFilter.roundId) {
        recordFilter.roundId = undefined
    }
    records.page = 1
    void loadRecords()
}

// ---------------- 祝福弹幕记录 ----------------

const blessingFilterRounds = computed(() => {
    const matched = currentRounds.value.filter(
        (r) => normalizeInteractGameType(r.game_type) === 'blessing_wall'
    )
    return matched.length > 0 ? matched : currentRounds.value
})

const filteredBlessings = computed(() => {
    const status = String(blessingsFilter.auditStatus || '').trim()
    if (!status) return blessingsList.value
    return blessingsList.value.filter((item) => item.audit_status === status)
})

const blessingAuditText = (status?: string): string => {
    const map: Record<string, string> = {
        approved: '通过',
        pending: '待审',
        rejected: '已拒',
        hidden: '已隐藏'
    }
    return map[String(status || '')] || String(status || '未知')
}

const blessingAuditTagType = (
    status?: string
): 'success' | 'warning' | 'danger' | 'info' | 'primary' => {
    if (status === 'approved') return 'success'
    if (status === 'pending') return 'warning'
    if (status === 'rejected') return 'danger'
    return 'info'
}

const formatBlessingRound = (roundId?: number): string => {
    const id = Number(roundId || 0)
    if (!id) return ''
    return roundLabelMap.value.get(id) || `轮次#${id}`
}

const loadBlessings = async () => {
    const targetOrderId = Number(props.orderId)
    if (!targetOrderId) return
    const seq = ++blessingsSeq
    blessingsLoading.value = true
    try {
        const res = await weddingInteractBlessings({
            order_id: targetOrderId,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            round_id: blessingsFilter.roundId || undefined,
            include_all: 1,
            limit: 200
        })
        if (seq !== blessingsSeq || Number(props.orderId) !== targetOrderId) return
        blessingsTotal.value = Number(res?.total || 0)
        blessingsList.value = Array.isArray(res?.lists) ? res.lists : []
    } catch {
        // 请求层已提示错误
    } finally {
        if (seq === blessingsSeq) {
            blessingsLoading.value = false
        }
    }
}

const openBlessingsDrawer = (roundId?: number) => {
    blessingsFilter.roundId = roundId || undefined
    blessingsFilter.auditStatus = ''
    blessingsDrawerVisible.value = true
    void loadBlessings()
}

const handleBlessingsRoundClear = () => {
    blessingsFilter.roundId = undefined
}

const handleHideBlessing = async (row: WeddingInteractBlessingItem) => {
    if (!canWrite.value) {
        warnNotReady()
        return
    }
    try {
        await ElMessageBox.confirm('确认将该条祝福从大屏立即隐藏撤回？', '隐藏撤回', {
            type: 'warning',
            confirmButtonText: '确认撤回',
            cancelButtonText: '取消'
        })
    } catch {
        return
    }
    const targetOrderId = Number(props.orderId)
    hidingBlessingId.value = row.id
    try {
        await weddingInteractHideBlessing({
            order_id: targetOrderId,
            blessing_id: row.id,
            round_id: row.round_id || undefined,
            is_rehearsal: row.is_rehearsal
        })
        if (loadedOrderId.value !== targetOrderId) return
        row.audit_status = 'hidden'
        ElMessage.success('已从大屏隐藏撤回')
    } catch {
        // 请求层已提示错误
    } finally {
        hidingBlessingId.value = 0
    }
}
</script>

<style scoped lang="scss">
.interact {
    container-type: inline-size;
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.interact__bar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
}

.interact__bar-group {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.interact__switch-label {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.interact__dual {
    display: grid;
    grid-template-columns: 1fr;
    gap: 12px;
    align-items: stretch;
}

.interact__card {
    border: 1px solid var(--el-border-color-lighter);
}

.interact__card-head {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
}

.interact__card-title {
    font-size: 13px;
    font-weight: 600;
}

.interact__card-sub {
    margin-left: 8px;
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
}

.interact__form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
}

.interact__form :deep(.el-form-item) {
    margin-bottom: 10px;
}

.interact__inline {
    display: flex;
    gap: 8px;
    align-items: center;
}

.interact__hint {
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.interact__qr-wrap {
    display: flex;
    gap: 12px;
    align-items: flex-start;
}

.interact__qr-box {
    flex: none;
    display: flex;
    align-items: center;
    justify-content: center;
    width: 132px;
    height: 132px;
    background: var(--el-fill-color-lighter);
    border: 1px dashed var(--el-border-color);
    border-radius: 8px;
    overflow: hidden;
}

.interact__qr-img {
    width: 128px;
    height: 128px;
    cursor: zoom-in;
}

.interact__qr-empty {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 8px;
    font-size: 11px;
    color: var(--el-text-color-secondary);
    text-align: center;
}

.interact__qr-scene {
    color: var(--el-color-primary);
}

.interact__qr-reason {
    color: var(--el-color-warning);
    word-break: break-all;
}

.interact__qr-side {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
}

.interact__qr-meta {
    display: flex;
    flex-direction: column;
    gap: 2px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
}

.interact__qr-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
}

.interact__console-hint {
    font-size: 11px;
    line-height: 1.4;
    color: var(--el-color-warning-dark-2);
}

.interact__links {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 8px;
}

.interact__cell-muted {
    color: var(--el-text-color-placeholder);
}

.interact__round-stats {
    font-size: 12px;
    color: var(--el-text-color-regular);
    font-variant-numeric: tabular-nums;
}

.interact__game-tag {
    font-weight: 500;
}

.interact__record-game {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
}

.interact__record-detail {
    font-size: 12px;
    color: var(--el-text-color-regular);
    font-variant-numeric: tabular-nums;
}

.interact__game-option {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}

.interact__game-option-name {
    font-weight: 500;
}

.interact__game-option-tag {
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.interact__hint--block {
    margin-top: 4px;
    line-height: 1.4;
}

.interact__game-config {
    padding: 10px 12px 2px;
    margin-bottom: 12px;
    background: var(--el-fill-color-lighter);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 6px;
}

.interact__game-config-title {
    margin-bottom: 8px;
    font-size: 12px;
    font-weight: 600;
    color: var(--el-text-color-primary);
}

.interact__preset-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 8px;
}

.interact__claim-code {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    letter-spacing: 0.04em;
}

.interact__verified-cell {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    align-items: center;
    font-variant-numeric: tabular-nums;
}

.interact__verify {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-bottom: 10px;
}

.interact__verify-input {
    width: 180px;
}

.interact__verify-result {
    font-size: 12px;
    color: var(--el-color-success);

    &.is-fail {
        color: var(--el-color-danger);
    }
}

.interact__filter {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-bottom: 10px;
}

.interact__filter-round {
    width: 220px;
}

.interact__filter-code {
    width: 150px;
}

.interact__pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 8px;
}

.funnel {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    gap: 10px;
}

.funnel__cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 8px;
    background: var(--el-fill-color-lighter);
    border-radius: 6px;
}

.funnel__label {
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.funnel__value {
    font-size: 16px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    font-variant-numeric: tabular-nums;
}

.funnel__rate {
    font-size: 11px;
    color: var(--el-color-primary);
}

.precheck {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.precheck__list {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.precheck__item {
    display: flex;
    gap: 8px;
    align-items: center;
    font-size: 12px;
}

.precheck__detail {
    color: var(--el-text-color-regular);
}

.precheck__time {
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.interact__blessing-head {
    display: flex;
    gap: 8px;
    align-items: center;
}

.interact__filter-status {
    width: 120px;
}

.interact__blessing-guest {
    display: flex;
    gap: 6px;
    align-items: center;
    min-width: 0;
}

.interact__blessing-avatar {
    flex: none;
}

.interact__blessing-guest-info {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.interact__blessing-nick {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 12px;
    color: var(--el-text-color-primary);
}

.interact__blessing-round {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 11px;
    color: var(--el-text-color-secondary);
}

.interact__blessing-content {
    word-break: break-word;
    line-height: 1.45;
}

.interact__blessing-thumb {
    width: 44px;
    height: 44px;
    border-radius: 4px;
    cursor: zoom-in;
}

@container (min-width: 780px) {
    .interact__dual {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    }
}

@container (max-width: 480px) {
    .interact__form-row {
        grid-template-columns: 1fr;
    }

    .interact__qr-wrap {
        flex-direction: column;
    }
}
.interact .v12-dual { grid-template-columns:1fr; }
.v12-summary,.v12-sets,.v12-photo { display:flex; flex-wrap:wrap; gap:16px; margin-bottom:18px; }
.v12-summary div,.v12-sets button { flex:1 1 160px; text-align:left; padding:20px; background:#f3f7fb; border:1px solid #e1ebf5; border-radius:12px; color:#1f4d7a; }
.v12-summary b { display:block; margin-top:8px; font-size:24px; }
.v12-sets button { cursor:pointer; background:white; }
.v12-sets button:hover { border-color:#1f4d7a; }
.v12-sets span,.v12-photo p { display:block; color:#60758b; margin:8px 0; font-size:13px; line-height:1.7; }
.v12-photo img { width:260px; aspect-ratio:16/9; object-fit:cover; border-radius:12px; }
</style>
