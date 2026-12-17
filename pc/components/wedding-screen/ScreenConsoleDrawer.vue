<template>
    <aside class="drawer" aria-label="导播主控台">
        <div class="drawer__scroll">
            <!-- 控场操作卡 -->
            <section class="panel">
                <div class="panel__head">
                    <h2 class="panel__title">控场操作</h2>
                    <span class="phase-pill" :class="`is-${displayPhase}`">{{ phaseLabel }}</span>
                </div>

                <div class="field-row">
                    <label class="field-row__label" for="active-round-select">活跃轮次</label>
                    <select
                        id="active-round-select"
                        v-model.number="selectedRoundId"
                        class="select"
                        :disabled="!rounds.length || isActivePhase || controlBusy !== ''"
                        @change="onRoundSelectChange"
                    >
                        <option v-for="round in rounds" :key="round.id" :value="Number(round.id)">
                            {{ round.round_no }}. [{{ gameShortLabel(round) }}] {{ round.title }}（{{ roundStatusLabel(round.status) }}）
                        </option>
                    </select>
                </div>

                <div v-if="selectedRound" class="current-round-card">
                    <div class="current-round-card__top">
                        <span class="game-badge" :style="gameBadgeStyle(selectedRound)">
                            {{ gameShortLabel(selectedRound) }}
                        </span>
                        <span v-if="selectedRoundSubTag" class="current-round-card__sub">{{ selectedRoundSubTag }}</span>
                        <span v-if="selectedGameType !== 'light_together'" class="current-round-card__limit">{{ selectedRound.winner_limit }}名</span>
                    </div>
                    <div v-if="selectedGameType === 'heartbeat_stop'" class="current-round-card__metrics">
                        <span>目标 <strong>{{ heartbeatTargetLabel }}</strong></span>
                        <span>· 已定格 <strong>{{ lockedCount }}</strong> 人</span>
                    </div>
                    <div v-else-if="selectedGameType === 'rps_knockout' && rpsSubRoundNo > 0" class="current-round-card__metrics">
                        <span>第 <strong>{{ rpsSubRoundNo }}</strong> 局</span>
                        <span>· {{ rpsSubPhaseLabel }}</span>
                        <span>· 幸存 <strong>{{ rpsSurvivorCount }}</strong> 人</span>
                    </div>
                    <div v-else-if="selectedGameType === 'blessing_wall'" class="current-round-card__metrics">
                        <span>已上墙 <strong>{{ blessingsList.length }}</strong> 条祝福</span>
                    </div>
                    <div v-if="selectedRound.prize_name" class="current-round-card__prize">
                        奖品 · {{ selectedRound.prize_name }}
                    </div>
                </div>

                <!-- 大屏星河抽奖专属控场按钮 -->
                <div v-if="isLuckyDrawSelected" class="btn-grid">
                    <button
                        type="button"
                        class="btn btn--primary btn--start"
                        :disabled="!canDrawStart || luckyDrawZeroPlayersBlocked"
                        :title="luckyDrawZeroPlayersBlocked ? '请先邀请宾客报名本轮抽奖' : undefined"
                        @click="runControl('draw_start')"
                    >
                        {{ controlBusy === 'draw_start' ? '开启滚屏中…' : '开始星河滚屏' }}
                    </button>
                    <button
                        type="button"
                        class="btn btn--pick btn--start"
                        :disabled="!canDrawPick || controlBusy !== ''"
                        @click="runControl('draw_pick')"
                    >
                        {{ controlBusy === 'draw_pick' ? '锁定开奖中…' : '停！锁定开奖' }}
                    </button>
                    <button
                        v-if="showOpenNextBoxBtn"
                        type="button"
                        class="btn btn--primary btn--start"
                        :disabled="nextUnopenedBoxIndex < 0 || controlBusy !== ''"
                        @click="runOpenNextBox"
                    >
                        {{
                            controlBusy === 'draw_open_box'
                                ? '翻开礼盒中…'
                                : nextUnopenedBoxIndex >= 0
                                  ? `翻开下一个盲盒（${openedBoxCount}/${blindBoxCount}）`
                                  : `全部盲盒已揭晓（${blindBoxCount}/${blindBoxCount}）`
                        }}
                    </button>
                    <button
                        type="button"
                        class="btn btn--danger btn--start"
                        :disabled="!canCancelRound || controlBusy !== ''"
                        @click="runControl('cancel')"
                    >
                        作废本轮
                    </button>
                </div>

                <!-- 全场猜拳专属控场按钮 -->
                <div v-else-if="isRpsSelected" class="rps-controls">
                    <div class="btn-grid">
                        <button
                            type="button"
                            class="btn btn--primary btn--start"
                            :disabled="!canRpsStart"
                            @click="runControl('rps_start')"
                        >
                            {{ controlBusy === 'rps_start' ? '开启猜拳…' : '开始猜拳' }}
                        </button>
                        <button
                            type="button"
                            class="btn btn--primary btn--start"
                            :disabled="!canRpsNextSub || controlBusy !== ''"
                            @click="runControl('rps_next_sub')"
                        >
                            {{ controlBusy === 'rps_next_sub' ? '开启下一局…' : `下一小局（当前第 ${Math.max(1, rpsSubRoundNo)} 局）` }}
                        </button>
                    </div>

                    <div
                        v-if="selectedRoundGameConfig.rules_version !== 12 || selectedRoundGameConfig.host_mode !== 'auto_random'"
                        class="rps-move-hint"
                        :class="{ 'is-locked': rpsHostMoveLocked && rpsChoiceRemainingSec > 0 }"
                    >
                        {{ rpsMoveHintText }}
                    </div>

                    <div v-if="selectedRoundGameConfig.rules_version !== 12 || selectedRoundGameConfig.host_mode !== 'auto_random'" class="rps-move-grid">
                        <button
                            type="button"
                            class="btn btn--rps-move"
                            :class="{ 'is-locked': rpsPendingHostMove === 'rock' && rpsChoiceRemainingSec > 0 }"
                            :disabled="!canRpsHostMove || controlBusy !== ''"
                            @click="runControl('rps_host_move', { move: 'rock' })"
                        >
                            ⬡ 石头
                            <span v-if="rpsPendingHostMove === 'rock' && rpsChoiceRemainingSec > 0" class="rps-lock-tag">已暗锁</span>
                        </button>
                        <button
                            type="button"
                            class="btn btn--rps-move"
                            :class="{ 'is-locked': rpsPendingHostMove === 'scissors' && rpsChoiceRemainingSec > 0 }"
                            :disabled="!canRpsHostMove || controlBusy !== ''"
                            @click="runControl('rps_host_move', { move: 'scissors' })"
                        >
                            ✂︎ 剪刀
                            <span v-if="rpsPendingHostMove === 'scissors' && rpsChoiceRemainingSec > 0" class="rps-lock-tag">已暗锁</span>
                        </button>
                        <button
                            type="button"
                            class="btn btn--rps-move"
                            :class="{ 'is-locked': rpsPendingHostMove === 'paper' && rpsChoiceRemainingSec > 0 }"
                            :disabled="!canRpsHostMove || controlBusy !== ''"
                            @click="runControl('rps_host_move', { move: 'paper' })"
                        >
                            ▤ 布
                            <span v-if="rpsPendingHostMove === 'paper' && rpsChoiceRemainingSec > 0" class="rps-lock-tag">已暗锁</span>
                        </button>
                        <button
                            type="button"
                            class="btn btn--rps-move is-random"
                            :class="{ 'is-locked': rpsPendingHostMove === 'random' && rpsChoiceRemainingSec > 0 }"
                            :disabled="!canRpsHostMove || controlBusy !== ''"
                            @click="runControl('rps_host_move', { move: 'random' })"
                        >
                            ◇ 随机出招
                            <span v-if="rpsPendingHostMove === 'random' && rpsChoiceRemainingSec > 0" class="rps-lock-tag">已暗锁</span>
                        </button>
                    </div>

                    <button
                        type="button"
                        class="btn btn--danger btn--full"
                        :disabled="!canCancelRound || controlBusy !== ''"
                        @click="runControl('cancel')"
                    >
                        作废本轮
                    </button>
                </div>

                <!-- 浪漫祝福弹幕墙专属控场按钮 + 速审撤回 -->
                <div v-else-if="selectedGameType === 'light_together'" class="blessing-controls">
                    <p>已送光 {{ activeGameState?.light_count || 0 }} 人　目标 {{ activeGameState?.target || Math.max(1, Math.ceil(selectedRoundJoinedCount * .8)) }} 人</p>
                    <p v-if="Number(activeGameState?.light_count) >= Number(activeGameState?.target)">已达目标，等待音乐到位</p>
                    <button v-if="displayPhase === 'running'" class="btn btn--primary btn--start" :disabled="!!controlBusy" @click="runControl('light_reveal')">点亮此刻</button>
                    <button v-else class="btn btn--primary btn--start" :disabled="!canStart" @click="runControl('start')">邀请全场送光</button>
                    <button v-if="canCancelRound" class="btn btn--danger" @click="runControl('cancel')">作废本轮</button>
                </div>
                <div v-else-if="isBlessingWallSelected" class="blessing-controls">
                    <div class="btn-grid">
                        <button
                            type="button"
                            class="btn btn--primary btn--start"
                            :disabled="!canStart"
                            @click="runControl('start')"
                        >
                            {{ controlBusy === 'start' ? '开启中…' : '开启祝福墙' }}
                        </button>
                        <button
                            type="button"
                            class="btn btn--pick btn--start"
                            :disabled="!canBlessingDraw || controlBusy !== ''"
                            @click="runControl('blessing_draw_winners')"
                        >
                            {{ controlBusy === 'blessing_draw_winners' ? '定格抓锦鲤中…' : '定格弹幕抓锦鲤' }}
                        </button>
                        <button
                            type="button"
                            class="btn btn--danger btn--start"
                            :disabled="!canCancelRound || controlBusy !== ''"
                            @click="runControl('cancel')"
                        >
                            作废本轮
                        </button>
                    </div>

                    <div class="blessing-mod">
                        <div class="blessing-mod__head">
                            <span>最新祝福速审撤回</span>
                            <span>{{ blessingsList.length }} 条</span>
                        </div>
                        <div v-if="!blessingsList.length" class="empty-tip">暂无已上墙祝福</div>
                        <ul v-else class="blessing-mod__list">
                            <li v-for="item in blessingsList.slice(0, 8)" :key="item.id" class="blessing-mod__item">
                                <div class="blessing-mod__copy">
                                    <span class="blessing-mod__author">{{ item.display_nickname }}</span>
                                    <span class="blessing-mod__text">
                                        {{ item.content }}
                                    </span>
                                </div>
                                <button type="button" class="mini-btn" :disabled="!!controlBusy || displayPhase !== 'running'"
                                    @click="runControl('blessing_focus', { blessing_id: activeGameState?.focused_id === item.id ? 0 : item.id })">
                                    {{ activeGameState?.focused_id === item.id ? '恢复滚动' : '定格' }}
                                </button>
                                <button
                                    type="button"
                                    class="mini-btn is-danger"
                                    :disabled="controlBusy !== ''"
                                    @click="onHideBlessing(item.id)"
                                >
                                    撤回
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- 常规竞速 / 红包雨 / 心动卡点控场按钮 -->
                <div v-else class="btn-grid">
                    <button
                        type="button"
                        class="btn btn--primary btn--start"
                        :disabled="!canStart || liveZeroPlayersBlocked"
                        :title="liveZeroPlayersBlocked ? '正式模式需至少 1 位宾客入场后开赛' : undefined"
                        @click="runControl('start')"
                    >
                        {{ controlBusy === 'start' ? '启动中…' : '开始本轮' }}
                    </button>
                    <button
                        type="button"
                        class="btn"
                        :disabled="!canCancelCountdown || controlBusy !== ''"
                        @click="runControl('cancel_countdown')"
                    >
                        取消倒计时
                    </button>
                    <button
                        type="button"
                        class="btn"
                        :disabled="!canEarlyStop || controlBusy !== ''"
                        @click="runControl('early_stop')"
                    >
                        提前结束
                    </button>
                    <button
                        type="button"
                        class="btn"
                        :disabled="!canSettle || controlBusy !== ''"
                        @click="runSettle"
                    >
                        {{ controlBusy === 'settle' ? '结算中…' : '结算发奖' }}
                    </button>
                    <button
                        type="button"
                        class="btn btn--danger"
                        :disabled="!canCancelRound || controlBusy !== ''"
                        @click="runControl('cancel')"
                    >
                        作废本轮
                    </button>
                </div>

                <div class="scene-row">
                    <span class="scene-row__label">场景速切</span>
                    <div class="scene-row__btns">
                        <button
                            v-for="scene in sceneOptions"
                            :key="scene.value"
                            type="button"
                            class="chip"
                            :class="{ 'is-active': activeScene === scene.value }"
                            :disabled="isSceneDisabled(scene.value)"
                            @click="switchScene(scene.value)"
                        >
                            {{ scene.label }}
                        </button>
                    </div>
                </div>
            </section>

            <!-- 模式与快捷工具 -->
            <section class="panel">
                <div class="panel__head">
                    <h2 class="panel__title">模式与工具</h2>
                    <span class="mode-pill" :class="{ 'is-rehearsal': isRehearsal }">
                        {{ isRehearsal ? '彩排模式' : '正式模式' }}
                    </span>
                </div>

                <div class="tool-row">
                    <button
                        type="button"
                        class="btn"
                        :disabled="controlBusy !== '' || !isRehearsal"
                        @click="switchMode('live')"
                    >
                        切换到正式
                    </button>
                    <button
                        type="button"
                        class="btn"
                        :disabled="controlBusy !== '' || isRehearsal"
                        @click="switchMode('rehearsal')"
                    >
                        切换到彩排
                    </button>
                    <button
                        type="button"
                        class="btn btn--danger-ghost"
                        :disabled="controlBusy !== ''"
                        @click="onClearRehearsal"
                    >
                        清空彩排
                    </button>
                </div>

                <div class="tool-grid">
                    <button type="button" class="btn" @click="openPrecheckDialog">开赛自检</button>
                    <button type="button" class="btn" @click="emit('open-stage')">独立舞台窗 ↗</button>
                    <button type="button" class="btn" @click="openLinksDialog">多屏链接分发</button>
                    <button type="button" class="btn" @click="emit('refresh-qrcode')">刷新二维码</button>
                </div>
            </section>

            <!-- 轮次列表 -->
            <section class="panel">
                <div class="panel__head">
                    <h2 class="panel__title">轮次列表</h2>
                    <button type="button" class="btn btn--small" :disabled="roundBusy !== ''" @click="openRoundDialog()">
                        新增轮次
                    </button>
                </div>

                <div v-if="!rounds.length" class="empty-tip">当前模式暂无轮次，请先新增</div>
                <ul v-else class="round-list">
                    <li v-for="(round, idx) in rounds" :key="round.id" class="round-item">
                        <div class="round-item__main">
                            <div class="round-item__title">
                                <span class="round-item__no">NO.{{ round.round_no }}</span>
                                <span class="game-badge game-badge--sm" :style="gameBadgeStyle(round)">
                                    {{ gameShortLabel(round) }}
                                </span>
                                <span class="round-item__name">{{ round.title }}</span>
                            </div>
                            <div class="round-item__meta">
                                <span class="round-status" :class="`is-${round.status}`">{{ roundStatusLabel(round.status) }}</span>
                                <span v-if="round.prize_name">奖品 · {{ round.prize_name }}</span>
                                <span>{{ isRoundUntimed(round) ? '主持人控场' : `${round.duration_sec}秒` }}</span>
                                <span>{{ round.winner_limit }}名</span>
                            </div>
                        </div>
                        <div class="round-item__actions">
                            <button
                                type="button"
                                class="mini-btn mini-btn--icon"
                                title="上移轮次"
                                aria-label="上移轮次"
                                :disabled="idx === 0 || isActivePhase || roundBusy !== ''"
                                @click="onMoveRound(idx, -1)"
                            >
                                ↑
                            </button>
                            <button
                                type="button"
                                class="mini-btn mini-btn--icon"
                                title="下移轮次"
                                aria-label="下移轮次"
                                :disabled="idx === rounds.length - 1 || isActivePhase || roundBusy !== ''"
                                @click="onMoveRound(idx, 1)"
                            >
                                ↓
                            </button>
                            <button
                                type="button"
                                class="mini-btn"
                                :disabled="round.status !== 'waiting' || roundBusy !== ''"
                                @click="openRoundDialog(round)"
                            >
                                编辑
                            </button>
                            <button
                                type="button"
                                class="mini-btn is-danger"
                                :disabled="!canDeleteRound(round) || roundBusy !== ''"
                                @click="onDeleteRound(round)"
                            >
                                删除
                            </button>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- 4 位领奖码核销区 -->
            <section class="panel">
                <div class="panel__head">
                    <h2 class="panel__title">领奖码核销</h2>
                </div>

                <form class="claim-form" @submit.prevent="verifyClaim">
                    <input
                        v-model="claimInput"
                        class="input input--claim"
                        type="text"
                        inputmode="numeric"
                        maxlength="4"
                        autocomplete="off"
                        spellcheck="false"
                        placeholder="输入 4 位数字"
                        aria-label="4 位领奖码"
                        :disabled="verifyBusy"
                        @input="onClaimInput"
                    />
                    <button
                        type="submit"
                        class="btn btn--primary"
                        :disabled="claimInput.length < 4 || verifyBusy"
                    >
                        {{ verifyBusy ? '核销中…' : '核销' }}
                    </button>
                </form>

                <div v-if="verifyResult" class="verify-result" :class="verifyResult.ok ? 'is-ok' : 'is-fail'">
                    <template v-if="verifyResult.ok">
                        <div class="verify-result__title">
                            {{ verifyResult.message || '核销成功' }} · {{ verifyResult.guestName || '幸运宾客' }}
                        </div>
                        <div class="verify-result__meta">
                            <span v-if="verifyResult.roundTitle">{{ verifyResult.roundTitle }}</span>
                            <span v-if="verifyResult.prizeName">{{ verifyResult.prizeName }}</span>
                        </div>
                    </template>
                    <template v-else>
                        <div class="verify-result__title">{{ verifyResult.message }}</div>
                        <div v-if="verifyResult.detail" class="verify-result__meta">
                            <span>{{ verifyResult.detail }}</span>
                        </div>
                    </template>
                </div>

                <div class="records">
                    <div class="records__head">
                        <span>最近中奖记录</span>
                        <button type="button" class="mini-btn" :disabled="recordsLoading" @click="loadRecords(true)">
                            {{ recordsLoading ? '刷新中…' : '刷新' }}
                        </button>
                    </div>
                    <div v-if="!records.length" class="empty-tip">暂无中奖记录</div>
                    <ul v-else class="record-list">
                        <li v-for="rec in records" :key="String(rec.id || `${rec.guest_key || rec.openid || ''}-${rec.round_id}`)" class="record-item">
                            <span class="record-item__name">{{ recGuestName(rec) }}</span>
                            <span class="record-item__prize">{{ rec.prize_name || rec.round_title || `轮次 ${rec.round_id}` }}</span>
                            <span class="record-item__code" :class="{ 'is-claimed': Number(rec.prize_status) === 1 }">
                                {{ rec.claim_code || '—' }}
                            </span>
                            <span class="record-item__state">
                                {{ Number(rec.prize_status) === 1 ? '已核销' : '待核销' }}
                            </span>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- 视觉与入场设置（低频配置，默认收起） -->
            <details class="panel panel--collapsible">
                <summary class="panel__summary">
                    <span class="panel__title">视觉与入场设置</span>
                    <span class="panel__summary-meta">{{ currentThemeLabel }}</span>
                </summary>

                <div class="settings">
                    <div class="theme-section">
                        <div class="field-row__label">大屏皮肤主题</div>
                        <div class="theme-grid" role="radiogroup" aria-label="选择大屏皮肤主题">
                            <button
                                v-for="item in SCREEN_THEME_OPTIONS"
                                :key="item.value"
                                type="button"
                                role="radio"
                                class="theme-card"
                                :class="{ 'is-active': skinTheme === item.value, 'is-light': item.isLight }"
                                :aria-checked="skinTheme === item.value"
                                :disabled="configBusy === 'upload_bg'"
                                @click="onConfigSelect('skin_theme', item.value)"
                            >
                                <span class="theme-card__swatch" :style="{ background: item.previewBg }">
                                    <span class="theme-card__dot" :style="{ background: item.accent }" />
                                </span>
                                <span class="theme-card__info">
                                    <span class="theme-card__name">{{ item.label }}</span>
                                    <span class="theme-card__sub">{{ item.subtitle }}</span>
                                </span>
                            </button>
                        </div>
                    </div>

                    <div class="bg-section">
                        <div class="bg-section__head">
                            <span class="field-row__label">自定义背景图</span>
                            <span class="bg-section__hint">JPG / PNG / WEBP · ≤ 8MB</span>
                        </div>

                        <div
                            class="bg-dropzone"
                            :class="{ 'has-bg': Boolean(bgImageUrl), 'is-dragging': bgDragging }"
                            @dragover.prevent="bgDragging = true"
                            @dragleave.prevent="bgDragging = false"
                            @drop.prevent="onBgDrop"
                        >
                            <div v-if="bgImageUrl && !bgPreviewBroken" class="bg-preview">
                                <img
                                    :src="bgImageUrl"
                                    class="bg-preview__img"
                                    alt="当前自定义大屏背景"
                                    @error="bgPreviewBroken = true"
                                />
                                <div
                                    class="bg-preview__scrim"
                                    :class="{ 'is-light': skinTheme === 'ivory_pearl' }"
                                    :style="{ opacity: Math.min(0.85, bgOpacityDraft / 100) }"
                                />
                                <span
                                    class="bg-preview__badge"
                                    :class="{ 'is-light': skinTheme === 'ivory_pearl' }"
                                >
                                    实时生效
                                </span>
                            </div>
                            <div v-else class="bg-empty">
                                <span class="bg-empty__title">
                                    {{ bgImageUrl ? '背景图预览加载失败' : '拖拽或点击上传背景图' }}
                                </span>
                            </div>

                            <input
                                ref="bgFileInputRef"
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                class="bg-file-input"
                                @change="onBgFileChange"
                            />

                            <div class="bg-actions">
                                <button
                                    type="button"
                                    class="btn btn--primary btn--small"
                                    :disabled="configBusy === 'upload_bg'"
                                    @click="triggerBgPicker"
                                >
                                    {{ configBusy === 'upload_bg' ? '上传中…' : bgImageUrl ? '更换背景图' : '上传背景图' }}
                                </button>
                                <button
                                    v-if="bgImageUrl"
                                    type="button"
                                    class="btn btn--small btn--danger-ghost"
                                    :disabled="configBusy === 'upload_bg'"
                                    @click="onClearBg"
                                >
                                    恢复默认
                                </button>
                            </div>
                        </div>

                        <div v-if="bgImageUrl" class="opacity-row">
                            <label class="field-row__label" for="cfg-bg-opacity">背景遮罩浓度</label>
                            <span class="opacity-row__val">{{ bgOpacityDraft }}%</span>
                            <input
                                id="cfg-bg-opacity"
                                v-model.number="bgOpacityDraft"
                                type="range"
                                min="0"
                                max="85"
                                step="5"
                                class="opacity-slider"
                                :disabled="configBusy === 'upload_bg'"
                                @input="onBgOpacityInput"
                                @change="onBgOpacityCommit"
                            />
                        </div>
                    </div>

                    <div class="field-row">
                        <label class="field-row__label" for="cfg-margin">LED 安全边距</label>
                        <select
                            id="cfg-margin"
                            class="select"
                            :value="String(safeMarginPct)"
                            :disabled="configBusy === 'upload_bg'"
                            @change="onConfigSelect('led_safe_margin_pct', Number(($event.target as HTMLSelectElement).value))"
                        >
                            <option value="0">0%（铺满）</option>
                            <option value="3">3%</option>
                            <option value="5">5%</option>
                        </select>
                    </div>
                    <div class="field-row">
                        <label class="field-row__label" for="cfg-join">入场审核模式</label>
                        <select
                            id="cfg-join"
                            class="select"
                            :value="joinMode"
                            :disabled="configBusy === 'upload_bg'"
                            @change="onConfigSelect('join_mode', ($event.target as HTMLSelectElement).value)"
                        >
                            <option value="profile_first">标准资料审核</option>
                            <option value="quick_join">快速入场</option>
                        </select>
                    </div>
                    <div class="field-row">
                        <label class="field-row__label" for="cfg-max">单场人数上限</label>
                        <div class="inline-input">
                            <input
                                id="cfg-max"
                                v-model.number="maxPlayersDraft"
                                type="number"
                                min="10"
                                max="2000"
                                class="input input--num"
                                :disabled="configBusy === 'upload_bg'"
                                @change="onMaxPlayersCommit"
                            />
                            <span class="inline-input__suffix">
                                人{{ globalMaxPlayers ? ` / 全服 ${globalMaxPlayers}` : '' }}
                            </span>
                        </div>
                    </div>
                </div>
            </details>
        </div>

        <!-- 弹窗 1：6 项开赛自检 -->
        <dialog ref="precheckDialogRef" closedby="any" class="modal" aria-labelledby="precheck-title" @close="onPrecheckClosed">
            <div class="modal__head">
                <h1 id="precheck-title" class="modal__title">开赛前 6 项自检</h1>
                <button type="button" class="modal__close" aria-label="关闭" @click="closeDialog(precheckDialogRef)">✕</button>
            </div>
            <div class="modal__body">
                <div v-if="precheckLoading" class="empty-tip">正在检查现场环境…</div>
                <div v-else-if="precheckError" class="modal__error">{{ precheckError }}</div>
                <template v-else-if="precheckResult">
                    <div class="precheck-summary" :class="precheckResult.ready ? 'is-ok' : 'is-warn'">
                        {{ precheckResult.ready ? '全部关键项就绪，可以开赛' : '存在未就绪项，请核对' }}
                    </div>
                    <ul class="precheck-list">
                        <li v-for="item in precheckResult.items" :key="item.key" class="precheck-item">
                            <span class="precheck-item__flag" :class="{ 'is-ok': item.ok }">{{ item.ok ? '✓' : '✕' }}</span>
                            <div class="precheck-item__text">
                                <div class="precheck-item__label">{{ item.label }}</div>
                                <div class="precheck-item__detail">{{ item.detail }}</div>
                            </div>
                        </li>
                    </ul>
                </template>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn" :disabled="precheckLoading" @click="loadPrecheck()">重新检查</button>
                <button type="button" class="btn btn--primary" @click="closeDialog(precheckDialogRef)">完成</button>
            </div>
        </dialog>

        <!-- 弹窗 2：新增 / 编辑轮次 -->
        <dialog ref="roundDialogRef" closedby="any" class="modal modal--wide" aria-labelledby="round-title" @close="onRoundDialogClosed">
            <form class="modal__form" @submit.prevent="submitRound">
                <div class="modal__head">
                    <h1 id="round-title" class="modal__title">{{ roundForm.id > 0 ? '编辑轮次' : '新增轮次' }}</h1>
                    <button type="button" class="modal__close" aria-label="关闭" @click="closeDialog(roundDialogRef)">✕</button>
                </div>
                <div class="modal__body">
                    <!-- 游戏类型卡片选择 -->
                    <div class="form-field">
                        <div class="form-field__head">
                            <span class="form-field__label">互动游戏类型</span>
                            <span v-if="isRoundGameTypeLocked" class="form-field__lock-tip">仅待开赛轮次允许切换游戏</span>
                        </div>
                        <div class="game-picker" role="radiogroup" aria-label="选择互动游戏类型">
                            <button
                                v-for="opt in INTERACT_GAME_OPTIONS"
                                :key="opt.type"
                                type="button"
                                role="radio"
                                class="game-card"
                                :class="{ 'is-active': roundForm.game_type === opt.type }"
                                :aria-checked="roundForm.game_type === opt.type"
                                :disabled="isRoundGameTypeLocked"
                                @click="selectRoundGameType(opt.type)"
                            >
                                <div class="game-card__head">
                                    <span class="game-card__name">{{ opt.shortLabel }}</span>
                                    <span class="game-card__tag">{{ opt.sceneTag }}</span>
                                </div>
                                <div class="game-card__sub">{{ opt.subtitle }}</div>
                            </button>
                        </div>
                    </div>

                    <label class="form-field">
                        <span class="form-field__label">轮次标题</span>
                        <input v-model.trim="roundForm.title" type="text" maxlength="80" class="input" placeholder="例如：第一轮 · 幸福开奖" />
                    </label>

                    <div class="form-grid">
                        <label v-if="!selectedFormGameOption.isUntimed" class="form-field">
                            <span class="form-field__label">
                                时长（秒，{{ selectedFormGameOption.minDurationSec }}~{{ selectedFormGameOption.maxDurationSec }}）
                            </span>
                            <input
                                v-model.number="roundForm.duration_sec"
                                type="number"
                                :min="selectedFormGameOption.minDurationSec"
                                :max="selectedFormGameOption.maxDurationSec"
                                class="input"
                            />
                        </label>
                        <label v-if="roundForm.game_type !== 'light_together'" class="form-field">
                            <span class="form-field__label">
                                {{
                                    roundForm.game_type === 'lucky_draw' && roundForm.draw_mode === 'table_no'
                                        ? '中奖桌数（1~20）'
                                        : '中奖名额（1~20）'
                                }}
                            </span>
                            <input v-model.number="roundForm.winner_limit" type="number" min="1" max="20" class="input" />
                        </label>
                    </div>

                    <!-- 专属参数：大屏星河抽奖 -->
                    <div v-if="roundForm.game_type === 'lucky_draw'" class="game-config-box">
                        <div class="form-field">
                            <span class="form-field__label">抽奖方式</span>
                            <div class="pill-radios" role="radiogroup" aria-label="抽奖方式">
                                <button
                                    v-for="modeOpt in LUCKY_DRAW_MODES"
                                    :key="modeOpt.value"
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.draw_mode === modeOpt.value }"
                                    :aria-checked="roundForm.draw_mode === modeOpt.value"
                                    @click="roundForm.draw_mode = modeOpt.value"
                                >
                                    {{ modeOpt.label }}
                                </button>
                            </div>
                        </div>

                        <div v-if="roundForm.draw_mode === 'table_no'" class="form-grid">
                            <label class="form-field">
                                <span class="form-field__label">总桌数（2~200）</span>
                                <input v-model.number="roundForm.table_count" type="number" min="2" max="200" class="input" />
                            </label>
                            <label class="form-field">
                                <span class="form-field__label">排除桌号（逗号分隔）</span>
                                <input
                                    v-model.trim="roundForm.exclude_table_nos_text"
                                    type="text"
                                    class="input"
                                    placeholder="例如：4, 14"
                                />
                            </label>
                        </div>

                        <label v-else-if="roundForm.draw_mode === 'blind_box'" class="form-field">
                            <span class="form-field__label">盲盒数量（3~16）</span>
                            <input v-model.number="roundForm.box_count" type="number" min="3" max="16" class="input" />
                        </label>
                    </div>

                    <!-- 专属参数：红包雨 / 喜糖雨 -->
                    <div v-else-if="roundForm.game_type === 'red_packet_rain'" class="game-config-box">
                        <div class="form-field">
                            <span class="form-field__label">视觉主题</span>
                            <div class="pill-radios" role="radiogroup" aria-label="红包雨视觉主题">
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.rain_theme === 'red_packet' }"
                                    :aria-checked="roundForm.rain_theme === 'red_packet'"
                                    @click="roundForm.rain_theme = 'red_packet'"
                                >
                                    红包雨
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.rain_theme === 'wedding_candy' }"
                                    :aria-checked="roundForm.rain_theme === 'wedding_candy'"
                                    @click="roundForm.rain_theme = 'wedding_candy'"
                                >
                                    喜糖雨
                                </button>
                            </div>
                        </div>

                        <div class="form-grid">
                            <label class="form-field">
                                <span class="form-field__label">连击双倍阈值（3~20）</span>
                                <input v-model.number="roundForm.combo_threshold" type="number" min="3" max="20" class="input" />
                            </label>
                            <label class="form-check form-check--box">
                                <input v-model="roundForm.enable_bomb" type="checkbox" />
                                <span>酸柠檬中断连击</span>
                            </label>
                        </div>
                    </div>

                    <!-- 专属参数：13.14秒心动卡点 -->
                    <div v-else-if="roundForm.game_type === 'heartbeat_stop'" class="game-config-box">
                        <div class="form-field">
                            <span class="form-field__label">快捷目标秒数</span>
                            <div class="pill-radios">
                                <button
                                    v-for="preset in HEARTBEAT_PRESETS"
                                    :key="preset.ms"
                                    type="button"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.target_ms === preset.ms }"
                                    @click="applyHeartbeatTargetMs(preset.ms)"
                                >
                                    {{ preset.label }}
                                </button>
                            </div>
                        </div>
                        <div class="form-grid">
                            <label class="form-field">
                                <span class="form-field__label">目标毫秒（3000~60000）</span>
                                <input
                                    v-model.number="roundForm.target_ms"
                                    type="number"
                                    min="3000"
                                    max="60000"
                                    class="input"
                                    @change="syncHeartbeatDerivedFields"
                                />
                            </label>
                            <label class="form-field">
                                <span class="form-field__label">盲数起点毫秒（≥1000）</span>
                                <input
                                    v-model.number="roundForm.blind_after_ms"
                                    type="number"
                                    min="1000"
                                    :max="Math.max(1000, roundForm.target_ms - 1000)"
                                    class="input"
                                />
                            </label>
                        </div>
                        <div class="form-field__hint">
                            最大窗口自动设为 {{ formatHeartbeatMs(roundForm.max_window_ms) }}，赛程时长 {{ roundForm.duration_sec }} 秒
                        </div>
                    </div>

                    <!-- 专属参数：全场猜拳 -->
                    <div v-else-if="roundForm.game_type === 'rps_knockout'" class="game-config-box">
                        <div class="form-grid">
                            <label class="form-field">
                                <span class="form-field__label">每小局倒计时（5~15秒）</span>
                                <input v-model.number="roundForm.choice_sec" type="number" min="5" max="15" class="input" />
                            </label>
                            <label class="form-field">
                                <span class="form-field__label">最大局数（2~15局）</span>
                                <input v-model.number="roundForm.max_sub_rounds" type="number" min="2" max="15" class="input" />
                            </label>
                        </div>
                        <div class="form-field">
                            <span class="form-field__label">晋级规则</span>
                            <div class="pill-radios" role="radiogroup" aria-label="猜拳晋级规则">
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.advance_rule === 'win_or_draw' }"
                                    :aria-checked="roundForm.advance_rule === 'win_or_draw'"
                                    @click="roundForm.advance_rule = 'win_or_draw'"
                                >
                                    赢或平晋级
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.advance_rule === 'win_only' }"
                                    :aria-checked="roundForm.advance_rule === 'win_only'"
                                    @click="roundForm.advance_rule = 'win_only'"
                                >
                                    仅赢晋级
                                </button>
                            </div>
                        </div>
                        <div class="form-field">
                            <span class="form-field__label">出招方式</span>
                            <div class="pill-radios" role="radiogroup" aria-label="猜拳出招方式">
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.host_mode === 'manual' }"
                                    :aria-checked="roundForm.host_mode === 'manual'"
                                    @click="roundForm.host_mode = 'manual'"
                                >
                                    主持人手动出招
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.host_mode === 'auto_random' }"
                                    :aria-checked="roundForm.host_mode === 'auto_random'"
                                    @click="roundForm.host_mode = 'auto_random'"
                                >
                                    系统随机出招
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- 专属参数：浪漫祝福弹幕墙 -->
                    <div v-else-if="roundForm.game_type === 'blessing_wall'" class="game-config-box">
                        <div class="form-field">
                            <span class="form-field__label">展示模式</span>
                            <div class="pill-radios" role="radiogroup" aria-label="祝福墙展示模式">
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.display_mode === 'mixed' }"
                                    :aria-checked="roundForm.display_mode === 'mixed'"
                                    @click="roundForm.display_mode = 'mixed'"
                                >
                                    弹幕 + 卡片混合
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.display_mode === 'danmaku' }"
                                    :aria-checked="roundForm.display_mode === 'danmaku'"
                                    @click="roundForm.display_mode = 'danmaku'"
                                >
                                    纯横向弹幕
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    class="pill-radio"
                                    :class="{ 'is-active': roundForm.display_mode === 'card_wall' }"
                                    :aria-checked="roundForm.display_mode === 'card_wall'"
                                    @click="roundForm.display_mode = 'card_wall'"
                                >
                                    精选卡片墙
                                </button>
                            </div>
                        </div>
                        <div class="form-grid">
                            <label class="form-field">
                                <span class="form-field__label">发言冷却（2~30秒）</span>
                                <input v-model.number="roundForm.cooldown_sec" type="number" min="2" max="30" class="input" />
                            </label>
                        </div>
                    </div>

                    <label v-if="roundForm.game_type !== 'light_together'" class="form-field">
                        <span class="form-field__label">奖品名称</span>
                        <input v-model.trim="roundForm.prize_name" type="text" maxlength="120" class="input" placeholder="例如：伴手礼一份" />
                    </label>
                    <label v-if="roundForm.game_type !== 'light_together'" class="form-check">
                        <input v-model="roundForm.allow_repeat" type="checkbox" />
                        <span>允许已中奖宾客再次中奖</span>
                    </label>
                    <div v-if="roundFormError" class="modal__error">{{ roundFormError }}</div>
                </div>
                <div class="modal__foot">
                    <button type="button" class="btn" @click="closeDialog(roundDialogRef)">取消</button>
                    <button type="submit" class="btn btn--primary" :disabled="roundBusy === 'save-round'">
                        {{ roundBusy === 'save-round' ? '保存中…' : '保存轮次' }}
                    </button>
                </div>
            </form>
        </dialog>

        <!-- 弹窗 3：多屏副屏链接分发 -->
        <dialog ref="linksDialogRef" closedby="any" class="modal modal--wide" aria-labelledby="links-title" @close="onLinksClosed">
            <div class="modal__head">
                <h1 id="links-title" class="modal__title">多屏链接分发</h1>
                <button type="button" class="modal__close" aria-label="关闭" @click="closeDialog(linksDialogRef)">✕</button>
            </div>
            <div class="modal__body">
                <p class="links-tip">只读链接，可在任意大屏浏览器直接打开。</p>
                <div v-for="link in linkItems" :key="link.key" class="link-row">
                    <div class="link-row__info">
                        <div class="link-row__label">{{ link.label }}</div>
                        <div class="link-row__url">{{ link.url }}</div>
                    </div>
                    <button type="button" class="btn btn--small" @click="copyLink(link)">
                        {{ copiedKey === link.key ? '已复制' : '复制' }}
                    </button>
                </div>
                <div v-if="linkItems.length === 0" class="empty-tip">当前为只读副屏，无法获取分发链接</div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn" @click="emit('refresh-qrcode')">刷新二维码</button>
                <button type="button" class="btn btn--primary" @click="closeDialog(linksDialogRef)">完成</button>
            </div>
        </dialog>

        <!-- 弹窗 4：高危操作二次确认 -->
        <dialog
            ref="confirmDialogRef"
            closedby="any"
            class="confirm-dialog"
            aria-labelledby="confirm-dialog-title"
            @close="onConfirmDialogClosed"
        >
            <div class="modal__head">
                <h1 id="confirm-dialog-title" class="modal__title">{{ confirmState.title }}</h1>
                <button type="button" class="modal__close" aria-label="关闭" @click="finishConfirm(false)">✕</button>
            </div>
            <div class="modal__body">
                <p class="confirm-dialog__msg">{{ confirmState.message }}</p>
            </div>
            <div class="modal__foot">
                <button
                    ref="confirmCancelBtnRef"
                    type="button"
                    class="btn"
                    autofocus
                    @click="finishConfirm(false)"
                >
                    取消
                </button>
                <button
                    type="button"
                    class="btn"
                    :class="confirmState.danger ? 'btn--danger-solid' : 'btn--primary'"
                    @click="finishConfirm(true)"
                >
                    {{ confirmState.confirmText }}
                </button>
            </div>
        </dialog>
    </aside>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import {
    buildSlaveScreenUrl,
    formatHeartbeatMs,
    getDefaultGameConfig,
    getInteractGameOption,
    INTERACT_GAME_OPTIONS,
    normalizeInteractGameType,
    normalizeScreenSkinTheme,
    resolveRoundGameType,
    SCREEN_THEME_OPTIONS,
    shouldRefreshConsoleRecords,
    type BlessingDisplayMode,
    type BlessingItem,
    type ConsoleRecordsKey,
    type InteractGameType,
    type InteractRound,
    type LuckyDrawMode,
    type RedPacketRainTheme,
    type RpsAdvanceRule,
    type RpsHostMode,
    type ScreenConfig,
    type ScreenQrcodeData,
    type ScreenStateData
} from '~/utils/wedding-screen-protocol'

type Tone = 'info' | 'success' | 'error'

interface VerifyView {
    ok: boolean
    guestName: string
    roundTitle: string
    prizeName: string
    message: string
    detail?: string
}

interface ConfirmOptions {
    title: string
    message: string
    confirmText?: string
    danger?: boolean
}

interface PrecheckResult {
    ready: boolean
    current_mode: string
    items: Array<{ key: string; label: string; ok: boolean; detail: string }>
    checked_at: number
}

interface LinkItem {
    key: 'main' | 'mirror' | 'qr'
    label: string
    url: string
}

const props = defineProps<{
    padCode: string
    clockOffset?: number
    config: ScreenConfig
    rounds: InteractRound[]
    state: ScreenStateData
    qrcode: ScreenQrcodeData | null
    slaveTokens: { main?: string; mirror?: string; qr?: string } | null
    globalMaxPlayers: number
    origin: string
    baseUrl: string
    activeGameType?: InteractGameType | string
    activeGameConfig?: Record<string, unknown> | null
    activeGameState?: Record<string, unknown> | null
    lockedCount?: number
    blessings?: BlessingItem[]
    request: <T>(action: string, payload: Record<string, unknown>) => Promise<T>
    upload: <T>(action: string, formData: FormData) => Promise<T>
}>()

const emit = defineEmits<{
    (e: 'notice', text: string, tone: Tone): void
    (e: 'reload-boot'): void
    (e: 'config-updated', config: ScreenConfig): void
    (e: 'records-refresh'): void
    (e: 'open-stage'): void
    (e: 'refresh-qrcode'): void
    (e: 'game-control-result', action: string, res: Record<string, unknown>): void
    (e: 'hide-blessing', blessingId: number): void
}>()

const isRehearsal = computed(() => String(props.config?.current_mode || 'live') === 'rehearsal')
const displayPhase = computed(() => {
    const raw = String(props.state?.phase || props.state?.status || 'waiting').toLowerCase()
    return raw || 'waiting'
})

const phaseLabel = computed(() => {
    const map: Record<string, string> = {
        waiting: '等待开赛',
        initializing: '初始化中',
        preparing: '准备中',
        countdown: '倒计时',
        running: '进行中',
        draining: '统计中',
        settling: '结算中',
        finished: '已结算',
        cancelled: '已作废',
        anomaly: '异常'
    }
    return map[displayPhase.value] || displayPhase.value
})

const activeRoundId = computed(() => Number(props.state?.active_round_id || props.state?.meta?.active_round_id || 0))
const stateRev = computed(() => Number(props.state?.state_rev || props.state?.meta?.state_rev || 0))

const selectedRoundId = ref<number>(0)
const controlBusy = ref('')
const configBusy = ref('')
const roundBusy = ref('')
const verifyBusy = ref(false)
const isActivePhase = computed(() =>
    ['initializing', 'preparing', 'countdown', 'running', 'draining', 'settling'].includes(displayPhase.value)
)

watch(
    () => props.rounds,
    (list) => {
        const ids = (list || []).map((r) => Number(r.id))
        if (selectedRoundId.value && ids.includes(selectedRoundId.value)) return
        const active = activeRoundId.value
        if (active && ids.includes(active)) {
            selectedRoundId.value = active
            return
        }
        const firstWaiting = (list || []).find((r) => r.status === 'waiting')
        selectedRoundId.value = firstWaiting ? Number(firstWaiting.id) : ids[0] || 0
    },
    { immediate: true }
)

watch(activeRoundId, (active) => {
    if (controlBusy.value === 'switch_round') return
    if (active && props.rounds.some((r) => Number(r.id) === active)) {
        selectedRoundId.value = active
    }
})

defineExpose({
    selectProgram(id: number) {
        selectedRoundId.value = id
        return onRoundSelectChange()
    }
})
async function onRoundSelectChange() {
    const targetId = Number(selectedRoundId.value || 0)
    if (!targetId) return
    if (isActivePhase.value) {
        selectedRoundId.value = activeRoundId.value || targetId
        emit('notice', '当前轮次正在进行中，无法切换轮次', 'error')
        return
    }
    if (targetId === activeRoundId.value) return
    if (controlBusy.value) {
        selectedRoundId.value = activeRoundId.value || targetId
        return
    }
    const prevId = activeRoundId.value
    controlBusy.value = 'switch_round'
    try {
        const res = await props.request<{ ok?: boolean; code?: string; screen_scene?: string }>('screenControl', {
            pad_code: props.padCode,
            action: 'switch_round',
            round_id: targetId,
            expected_state_rev: stateRev.value || 0
        })
        if (res && res.ok === false) {
            if (prevId > 0) selectedRoundId.value = prevId
            emit('notice', controlErrorMessage(String(res.code || '切换轮次失败')), 'error')
            return
        }
        if (res?.screen_scene) {
            saveLocalConfig({ screen_scene: res.screen_scene })
        }
        emit('records-refresh')
        const target = props.rounds.find((r) => Number(r.id) === targetId)
        emit(
            'notice',
            target ? `已切换至「第 ${target.round_no} 轮 · ${target.title}」` : '已切换当前轮次',
            'success'
        )
    } catch (error) {
        if (prevId > 0) selectedRoundId.value = prevId
        emit('notice', error instanceof Error ? error.message : '切换轮次失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

const activeScene = computed(() => {
    const cfg = props.config || ({} as ScreenConfig)
    const raw = isRehearsal.value ? cfg.rehearsal_screen_scene : cfg.live_screen_scene
    return String(raw || 'welcome')
})

const sceneOptions = [
    { value: 'welcome', label: '迎宾' },
    { value: 'waiting', label: '等待' },
    { value: 'race', label: '竞速' },
    { value: 'result', label: '结果' }
]

function isSceneDisabled(scene: string) {
    if (controlBusy.value !== '' || isActivePhase.value) return true
    if (scene === 'race' && !isActivePhase.value) return true
    return false
}

const selectedRound = computed(() => props.rounds.find((r) => Number(r.id) === selectedRoundId.value) || null)

function gameShortLabel(round: InteractRound | null | undefined): string {
    return getInteractGameOption(resolveRoundGameType(round)).shortLabel
}

function gameBadgeStyle(round: InteractRound | null | undefined) {
    const color = getInteractGameOption(resolveRoundGameType(round)).badgeColor
    return { '--game-accent': color }
}

function isRoundUntimed(round: InteractRound | null | undefined): boolean {
    return getInteractGameOption(resolveRoundGameType(round)).isUntimed
}

const selectedGameType = computed<InteractGameType>(() =>
    resolveRoundGameType(selectedRound.value, props.activeGameType || props.state?.game_type)
)

const isLuckyDrawSelected = computed(() => selectedGameType.value === 'lucky_draw')
const isRpsSelected = computed(() => selectedGameType.value === 'rps_knockout')
const isBlessingWallSelected = computed(() => selectedGameType.value === 'blessing_wall')
const lockedCount = computed(() => Math.max(0, Number(props.lockedCount ?? props.state?.locked_count ?? 0)))
const blessingsList = computed<BlessingItem[]>(() => (Array.isArray(props.blessings) ? props.blessings : []))

const selectedRoundGameConfig = computed<Record<string, unknown>>(() => {
    const roundCfg =
        selectedRound.value?.game_config && typeof selectedRound.value.game_config === 'object'
            ? selectedRound.value.game_config
            : null
    const propCfg =
        props.activeGameConfig && typeof props.activeGameConfig === 'object' ? props.activeGameConfig : null
    return {
        ...getDefaultGameConfig(selectedGameType.value),
        ...(roundCfg || propCfg || {})
    }
})

const heartbeatTargetLabel = computed(() =>
    formatHeartbeatMs(Number(selectedRoundGameConfig.value?.target_ms ?? 13140))
)

const rpsGameState = computed<Record<string, any>>(() => {
    const gs = props.activeGameState || props.state?.game_state
    return gs && typeof gs === 'object' ? (gs as Record<string, any>) : {}
})
const rpsSubRoundNo = computed(() => Math.max(0, Number(rpsGameState.value.sub_round_no || 0)))
const rpsSubPhase = computed(() => String(rpsGameState.value.sub_phase || '').toLowerCase())
const rpsSurvivorCount = computed(() => Math.max(0, Number(rpsGameState.value.survivor_count || 0)))
const drawerNowMs = ref(Date.now())
const rpsPendingHostMove = ref('')
const rpsChoiceEndMs = computed(() => Math.max(0, Number(rpsGameState.value.choice_end_ms || 0)))
const rpsChoiceRemainingSec = computed(() => {
    if (rpsSubPhase.value !== 'choosing' || rpsChoiceEndMs.value <= 0) return 0
    const rem = rpsChoiceEndMs.value - drawerNowMs.value
    return rem > 0 ? Math.ceil(rem / 1000) : 0
})
const rpsHostMoveLocked = computed(
    () => Boolean(rpsGameState.value.host_move_locked) || Boolean(rpsPendingHostMove.value)
)
function rpsMoveLabel(move: string): string {
    const m = String(move || '').toLowerCase()
    if (m === 'rock') return '石头'
    if (m === 'scissors') return '剪刀'
    if (m === 'paper') return '布'
    if (m === 'random') return '随机出招'
    return ''
}
const rpsSubPhaseLabel = computed(() => {
    if (rpsSubPhase.value === 'choosing') {
        if (rpsChoiceEndMs.value > 0 && rpsChoiceRemainingSec.value <= 0) {
            return rpsHostMoveLocked.value ? '自动开牌中' : '等新人出招'
        }
        return rpsHostMoveLocked.value ? `已暗锁 · 剩 ${rpsChoiceRemainingSec.value}s` : `盲选倒计时 ${rpsChoiceRemainingSec.value}s`
    }
    const map: Record<string, string> = {
        awaiting_host: '等新人出招',
        revealing: '开牌揭晓',
        finished: '已决出王者'
    }
    return map[rpsSubPhase.value] || '待开局'
})
const rpsMoveHintText = computed(() => {
    if (rpsSubPhase.value === 'choosing' && rpsChoiceRemainingSec.value > 0) {
        if (rpsPendingHostMove.value) {
            return `已暗锁「${rpsMoveLabel(rpsPendingHostMove.value)}」· ${rpsChoiceRemainingSec.value} 秒后自动开牌（可改选）`
        }
        if (rpsHostMoveLocked.value) {
            return `新人已暗锁出招 · ${rpsChoiceRemainingSec.value} 秒后自动开牌`
        }
        return `宾客盲选倒计时 ${rpsChoiceRemainingSec.value}s · 提前点击仅暗锁，时间到自动开牌`
    }
    if (canRpsHostMove.value) return '盲选已截止 · 点击立即出拳开牌'
    return '开始猜拳后可在此代新人出招'
})
watch(
    () => [activeRoundId.value, rpsSubRoundNo.value, rpsSubPhase.value],
    ([, , sp]) => {
        if (sp !== 'choosing') {
            rpsPendingHostMove.value = ''
        }
    }
)

const canRpsStart = computed(() => {
    if (isActivePhase.value || controlBusy.value !== '') return false
    return isRpsSelected.value && selectedRound.value?.status === 'waiting'
})
const canRpsNextSub = computed(
    () =>
        isRpsSelected.value &&
        displayPhase.value === 'running' &&
        activeRoundId.value > 0 &&
        rpsSubPhase.value === 'revealing'
)
const canRpsHostMove = computed(
    () =>
        isRpsSelected.value &&
        displayPhase.value === 'running' &&
        activeRoundId.value > 0 &&
        ['choosing', 'awaiting_host'].includes(rpsSubPhase.value)
)

const canBlessingDraw = computed(() => {
    if (!isBlessingWallSelected.value) return false
    const st = selectedRound.value?.status || ''
    return (displayPhase.value === 'running' || st === 'running' || st === 'waiting') && st !== 'finished' && st !== 'cancelled'
})

function onHideBlessing(blessingId: number) {
    if (blessingId <= 0 || controlBusy.value) return
    emit('hide-blessing', blessingId)
}

const selectedDrawMode = computed<LuckyDrawMode>(() => {
    const raw = String(
        props.activeGameState?.draw_mode ||
            props.state?.game_state?.draw_mode ||
            selectedRoundGameConfig.value?.draw_mode ||
            'avatar_galaxy'
    )
        .trim()
        .toLowerCase()
    if (raw === 'table_no' || raw === 'blind_box') return raw
    return 'avatar_galaxy'
})

const selectedRoundSubTag = computed(() => {
    if (selectedGameType.value === 'lucky_draw') {
        if (selectedDrawMode.value === 'table_no') return '幸运桌号'
        if (selectedDrawMode.value === 'blind_box') return '烫金盲盒'
        return '头像星河'
    }
    if (selectedGameType.value === 'red_packet_rain') {
        return String(selectedRoundGameConfig.value?.rain_theme || '') === 'wedding_candy' ? '喜糖雨' : '红包雨'
    }
    if (selectedGameType.value === 'heartbeat_stop') {
        return `目标 ${heartbeatTargetLabel.value}`
    }
    if (selectedGameType.value === 'rps_knockout') {
        return String(selectedRoundGameConfig.value?.advance_rule || '') === 'win_only' ? '仅赢晋级' : '赢或平晋级'
    }
    if (selectedGameType.value === 'blessing_wall') {
        const dm = String(selectedRoundGameConfig.value?.display_mode || 'mixed')
        if (dm === 'danmaku') return '纯弹幕'
        if (dm === 'card_wall') return '卡片墙'
        return '弹幕+卡片'
    }
    return ''
})

const canStart = computed(() => {
    if (isActivePhase.value || controlBusy.value !== '') return false
    return selectedRound.value?.status === 'waiting'
})
const selectedRoundJoinedCount = computed(() => {
    if (
        displayPhase.value === 'waiting' &&
        (activeRoundId.value <= 0 || selectedRoundId.value === activeRoundId.value)
    ) {
        return Math.max(
            0,
            Number(props.state?.joined_count ?? selectedRound.value?.joined_count ?? 0)
        )
    }
    return Math.max(
        0,
        Number(selectedRound.value?.joined_count ?? selectedRound.value?.participant_count ?? 0)
    )
})
const liveZeroPlayersBlocked = computed(() => !isRehearsal.value && selectedRoundJoinedCount.value <= 0)
const luckyDrawZeroPlayersBlocked = computed(
    () => (Number(selectedRound.value?.game_config?.rules_version) === 12 || (!isRehearsal.value && selectedDrawMode.value !== 'table_no')) && selectedRoundJoinedCount.value <= 0
)

const canDrawStart = computed(() => {
    if (isActivePhase.value || controlBusy.value !== '') return false
    return isLuckyDrawSelected.value && selectedRound.value?.status === 'waiting'
})

const canDrawPick = computed(
    () => isLuckyDrawSelected.value && displayPhase.value === 'running' && activeRoundId.value > 0 &&
        Number(selectedRound.value?.id) === activeRoundId.value
)

const blindBoxCount = computed(() => {
    const raw = Number(
        props.activeGameState?.box_count ??
            props.state?.game_state?.box_count ??
            props.state?.final_snapshot?.box_count ??
            selectedRoundGameConfig.value?.box_count ??
            9
    )
    return Number.isFinite(raw) ? Math.max(3, Math.min(16, Math.round(raw))) : 9
})

const openedBoxesList = computed<number[]>(() => {
    const raw =
        props.activeGameState?.opened_boxes ??
        props.state?.game_state?.opened_boxes ??
        props.state?.final_snapshot?.opened_boxes ??
        []
    if (!Array.isArray(raw)) return []
    const set = new Set<number>()
    for (const item of raw) {
        const n = Math.round(Number(item))
        if (Number.isFinite(n) && n >= 0 && n < blindBoxCount.value) set.add(n)
    }
    return Array.from(set)
})

const openedBoxCount = computed(() => openedBoxesList.value.length)

const nextUnopenedBoxIndex = computed(() => {
    const opened = new Set(openedBoxesList.value)
    for (let i = 0; i < blindBoxCount.value; i += 1) {
        if (!opened.has(i)) return i
    }
    return -1
})

const showOpenNextBoxBtn = computed(
    () =>
        isLuckyDrawSelected.value &&
        selectedDrawMode.value === 'blind_box' &&
        (displayPhase.value === 'finished' || selectedRound.value?.status === 'finished')
)

async function runOpenNextBox() {
    if (nextUnopenedBoxIndex.value < 0) return
    await runControl('draw_open_box', { box_index: nextUnopenedBoxIndex.value })
}

const canCancelCountdown = computed(() => ['preparing', 'countdown'].includes(displayPhase.value) && activeRoundId.value > 0)
const canEarlyStop = computed(() => displayPhase.value === 'running' && activeRoundId.value > 0)
const canSettle = computed(() => ['draining', 'settling'].includes(displayPhase.value) && activeRoundId.value > 0)
const canCancelRound = computed(
    () => ['preparing', 'countdown', 'running', 'draining', 'settling'].includes(displayPhase.value) && activeRoundId.value > 0
)

async function runControl(action: string, extra: Record<string, unknown> = {}) {
    if (action === 'start') {
        if (!canStart.value) return
        if (!isBlessingWallSelected.value && liveZeroPlayersBlocked.value) {
            emit('notice', '正式模式至少需要 1 位宾客扫码入场后才能开赛', 'error')
            return
        }
    } else if (action === 'draw_start') {
        if (!canDrawStart.value) return
        if (luckyDrawZeroPlayersBlocked.value) {
            emit('notice', '请先邀请宾客报名本轮抽奖', 'error')
            return
        }
    } else if (action === 'draw_pick') {
        if (!canDrawPick.value) return
    } else if (action === 'rps_start') {
        if (!canRpsStart.value) return
    } else if (action === 'rps_next_sub') {
        if (!canRpsNextSub.value) return
    } else if (action === 'rps_host_move') {
        if (!canRpsHostMove.value) return
    } else if (action === 'blessing_draw_winners') {
        if (!canBlessingDraw.value) return
    }
    if (controlBusy.value) return
    if (action === 'early_stop') {
        if (!canEarlyStop.value) return
        const ok = await requestConfirm({
            title: '确认提前结束本轮',
            message: '将立即结束当前互动计分并进入结算阶段，是否继续？',
            confirmText: '提前结束',
            danger: true
        })
        if (!ok || !canEarlyStop.value || controlBusy.value) return
    } else if (action === 'cancel') {
        if (!canCancelRound.value) return
        const ok = await requestConfirm({
            title: '确认作废本轮',
            message: '作废后当前轮次将立即中止，本轮已产生得分不予结算，是否确认作废？',
            confirmText: '确认作废',
            danger: true
        })
        if (!ok || !canCancelRound.value || controlBusy.value) return
    }
    controlBusy.value = action
    try {
        const res = await props.request<Record<string, unknown>>('screenControl', {
            pad_code: props.padCode,
            action,
            round_id: selectedRoundId.value || activeRoundId.value || 0,
            expected_state_rev: stateRev.value || 0,
            ...(action === 'rps_host_move' ? { sub_round_no: rpsSubRoundNo.value } : {}),
            ...extra
        })
        if (res && res.ok === false) {
            emit('notice', controlErrorMessage(String(res.code || '操作失败')), 'error')
        } else {
            if (res && typeof res === 'object') {
                emit('game-control-result', action, res)
            }
            if (action === 'rps_host_move' && (res?.deferred || res?.code === 'HOST_MOVE_LOCKED')) {
                const locked = String(res?.pending_host_move || extra.move || '')
                rpsPendingHostMove.value = locked
                emit('notice', `已暗锁「${rpsMoveLabel(locked) || '出招'}」，倒计时结束自动开牌`, 'success')
            } else if (action === 'rps_host_move' && res?.code === 'ALREADY_REVEALED') {
                rpsPendingHostMove.value = ''
            } else {
                if (action === 'rps_host_move') rpsPendingHostMove.value = ''
                emit('notice', controlSuccessMessage(action), 'success')
            }
        }
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '控场操作失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

function controlSuccessMessage(action: string) {
    const map: Record<string, string> = {
        light_reveal: '已点亮全场',
        blessing_focus: '展示已更新',
        start: isBlessingWallSelected.value ? '祝福弹幕墙已开启' : '已启动本轮',
        cancel_countdown: '已取消倒计时',
        early_stop: '已提前结束',
        cancel: '已作废本轮',
        draw_start: '已开启大屏星河滚屏',
        draw_pick: '已锁定开奖结果',
        draw_open_box: '已翻开烫金盲盒',
        rps_start: '已开启猜拳第 1 局',
        rps_next_sub: '已开启下一小局盲选',
        rps_host_move: '新人已亮招开牌',
        blessing_draw_winners: '已定格弹幕抽出锦鲤',
        blessing_hide: '已撤回该条祝福'
    }
    return map[action] || '操作成功'
}

function controlErrorMessage(code: string) {
    const map: Record<string, string> = {
        REV_CONFLICT: '状态已更新，请稍后重试',
        CONTROL_BUSY: '操作繁忙，请稍后重试',
        ROUND_ALREADY_ACTIVE: '当前已有进行中的轮次',
        ROUND_NOT_ACTIVE: '轮次已不在活跃状态',
        STILL_CHOOSING: '盲选倒计时尚未结束，请等待倒计时结束',
        AWAITING_HOST_MOVE: '盲选已截止，请点击出拳开牌',
        STALE_INSTANCE: '小局状态已同步，请重试',
        NOT_RUNNING: '当前不在比赛中',
        ALREADY_FINISHED: '本轮已完成开奖',
        SETTLE_WINDOW_NOT_REACHED: '尚未到达结算时间窗口',
        SETTLE_IN_PROGRESS: '结算正在进行中',
        NO_PARTICIPANTS: '正式模式至少需要 1 位宾客扫码入场后才能开赛',
        WAITING_ROSTER_INCOMPLETE: '等待厅名单已重置，请提醒宾客重新扫码入场后再开赛'
    }
    if (map[code]) return map[code]
    if (code.startsWith('CANNOT_CANCEL_PHASE_')) return '当前阶段无法取消倒计时'
    return code
}

async function runSettle() {
    if (controlBusy.value || !canSettle.value) return
    controlBusy.value = 'settle'
    try {
        const res = await props.request<{ ok?: boolean; code?: string }>('screenSettle', {
            pad_code: props.padCode,
            round_id: activeRoundId.value || selectedRoundId.value || 0
        })
        if (res && res.ok === false) {
            emit('notice', controlErrorMessage(String(res.code || '结算失败')), 'error')
        } else {
            emit('notice', '已触发结算', 'success')
        }
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '触发结算失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

async function switchScene(scene: string) {
    if (isSceneDisabled(scene)) return
    controlBusy.value = 'switch_scene'
    try {
        await props.request<{ ok?: boolean }>('screenControl', {
            pad_code: props.padCode,
            action: 'switch_scene',
            screen_scene: scene
        })
        saveLocalConfig({ screen_scene: scene })
        emit('notice', `场景已切换为「${sceneOptions.find((s) => s.value === scene)?.label || scene}」`, 'success')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '场景切换失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

async function switchMode(mode: 'live' | 'rehearsal') {
    if (controlBusy.value) return
    const targetIsRehearsal = mode === 'rehearsal'
    if (targetIsRehearsal === isRehearsal.value) return
    if (mode === 'rehearsal') {
        const ok = await requestConfirm({
            title: '确认切换到彩排模式',
            message: '切换后大屏将切入彩排演练数据，当前正式模式画面会暂停展示。',
            confirmText: '切至彩排',
            danger: true
        })
        if (!ok || controlBusy.value || isRehearsal.value) return
    }
    controlBusy.value = 'switch_mode'
    try {
        await props.request('screenSwitchMode', { pad_code: props.padCode, mode })
        emit('notice', targetIsRehearsal ? '已切换到彩排模式' : '已切换到正式模式', 'success')
        emit('reload-boot')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '模式切换失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

async function onClearRehearsal() {
    if (controlBusy.value) return
    const ok = await requestConfirm({
        title: '确认清空彩排数据',
        message: '将清空全部彩排宾客、记录与彩排轮次，正式模式数据不受影响。',
        confirmText: '清空彩排',
        danger: true
    })
    if (!ok || controlBusy.value) return
    controlBusy.value = 'clear_rehearsal'
    try {
        await props.request('screenClearRehearsal', { pad_code: props.padCode })
        emit('notice', '已清空彩排数据', 'success')
        emit('reload-boot')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '清空彩排失败', 'error')
    } finally {
        controlBusy.value = ''
    }
}

// ---------------- 视觉与入场设置 ----------------

const skinTheme = computed(() => normalizeScreenSkinTheme(props.config?.skin_theme))
const currentThemeLabel = computed(
    () => SCREEN_THEME_OPTIONS.find((item) => item.value === skinTheme.value)?.label || '绯红描金'
)
const bgImageUrl = computed(() => String(props.config?.bg_image_url || '').trim())
const bgPreviewBroken = ref(false)
const bgOpacityDraft = ref<number>(
    Number.isFinite(Number(props.config?.bg_opacity)) ? Number(props.config?.bg_opacity) : 45
)
const bgFileInputRef = ref<HTMLInputElement | null>(null)
const bgDragging = ref(false)
const safeMarginPct = computed(() => Number(props.config?.led_safe_margin_pct ?? 0))
const joinMode = computed(() => String(props.config?.join_mode || 'profile_first'))
const maxPlayersDraft = ref(Number(props.config?.max_players || 200))

watch(bgImageUrl, () => {
    bgPreviewBroken.value = false
})

watch(
    () => props.config?.max_players,
    (val) => {
        maxPlayersDraft.value = Number(val || 200)
    }
)

watch(
    () => props.config?.bg_opacity,
    (val) => {
        if (val != null && Number.isFinite(Number(val))) {
            bgOpacityDraft.value = Math.min(85, Math.max(0, Math.round(Number(val))))
        }
    }
)

function triggerBgPicker() {
    bgFileInputRef.value?.click()
}

function onBgFileChange(event: Event) {
    const input = event.target as HTMLInputElement | null
    const file = input?.files?.[0]
    if (input) input.value = ''
    if (file) void uploadBackgroundFile(file)
}

function onBgDrop(event: DragEvent) {
    bgDragging.value = false
    const file = event.dataTransfer?.files?.[0]
    if (file) void uploadBackgroundFile(file)
}

async function uploadBackgroundFile(file: File) {
    if (configBusy.value === 'upload_bg') return
    const allowed = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp']
    if (file.type && !allowed.includes(file.type.toLowerCase())) {
        emit('notice', '仅支持 JPG / PNG / WEBP 背景图片', 'error')
        return
    }
    if (file.size <= 0 || file.size > 8 * 1024 * 1024) {
        emit('notice', '背景图片请控制在 8MB 以内', 'error')
        return
    }
    configBusy.value = 'upload_bg'
    try {
        const formData = new FormData()
        formData.append('pad_code', props.padCode)
        formData.append('file', file)
        const res = await props.upload<{
            bg_image_url?: string
            bg_opacity?: number
            config?: ScreenConfig
        }>('screenUploadBg', formData)
        bgPreviewBroken.value = false
        if (res?.config && typeof res.config === 'object') {
            emit('config-updated', { ...props.config, ...res.config } as ScreenConfig)
        } else if (res?.bg_image_url) {
            saveLocalConfig({
                bg_image_url: res.bg_image_url,
                ...(res.bg_opacity != null ? { bg_opacity: res.bg_opacity } : {})
            })
        }
        emit('notice', '背景图已更新并同步至全部大屏', 'success')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '背景图上传失败', 'error')
    } finally {
        configBusy.value = ''
    }
}

async function onClearBg() {
    if (configBusy.value === 'upload_bg' || !bgImageUrl.value) return
    const ok = await requestConfirm({
        title: '确认恢复默认背景',
        message: '将清除当前自定义大屏背景图，恢复为所选皮肤主题默认背景。',
        confirmText: '恢复默认',
        danger: true
    })
    if (!ok || configBusy.value === 'upload_bg' || !bgImageUrl.value) return
    void persistConfig({ bg_image: '', bg_image_url: '' }, '已恢复当前主题默认背景')
}

function onBgOpacityInput() {
    saveLocalConfig({ bg_opacity: bgOpacityDraft.value })
}

function onBgOpacityCommit() {
    const clamped = Math.min(85, Math.max(0, Math.round(Number(bgOpacityDraft.value) || 0)))
    bgOpacityDraft.value = clamped
    void persistConfig({ bg_opacity: clamped }, `背景遮罩浓度已调整为 ${clamped}%`)
}

function saveLocalConfig(patch: Record<string, unknown>) {
    if (!props.config) return
    const next = { ...props.config, ...patch } as ScreenConfig
    if (patch.screen_scene) {
        const scene = String(patch.screen_scene)
        if (isRehearsal.value) next.rehearsal_screen_scene = scene
        else next.live_screen_scene = scene
    }
    emit('config-updated', next)
}

let pendingConfigPatch: Record<string, unknown> | null = null
let pendingConfigOkText = ''

async function persistConfig(patch: Record<string, unknown>, okText: string) {
    if (configBusy.value === 'upload_bg') return
    if (configBusy.value === 'save_config') {
        pendingConfigPatch = { ...(pendingConfigPatch || {}), ...patch }
        pendingConfigOkText = okText
        return
    }
    configBusy.value = 'save_config'
    try {
        const updated = await props.request<ScreenConfig>('screenSaveConfig', {
            pad_code: props.padCode,
            ...patch
        })
        saveLocalConfig(patch)
        if (updated && typeof updated === 'object') {
            emit('config-updated', { ...props.config, ...updated, ...patch } as ScreenConfig)
        }
        emit('notice', okText, 'success')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '保存设置失败', 'error')
        emit('reload-boot')
    } finally {
        configBusy.value = ''
        if (pendingConfigPatch) {
            const nextPatch = pendingConfigPatch
            const nextOkText = pendingConfigOkText
            pendingConfigPatch = null
            pendingConfigOkText = ''
            void persistConfig(nextPatch, nextOkText)
        }
    }
}

function onConfigSelect(field: string, rawValue: string | number) {
    if (field === 'led_safe_margin_pct') {
        const margin = Number(rawValue)
        if (margin === safeMarginPct.value) return
        void persistConfig({ led_safe_margin_pct: margin }, `LED 安全边距已设为 ${margin}%`)
        return
    }
    const value = String(rawValue)
    if (field === 'skin_theme' && value === skinTheme.value) return
    if (field === 'join_mode' && value === joinMode.value) return
    if (field === 'skin_theme') {
        const found = SCREEN_THEME_OPTIONS.find((item) => item.value === value)
        void persistConfig({ skin_theme: value }, `已切换为「${found?.label || value}」主题`)
        return
    }
    if (field === 'join_mode') {
        void persistConfig({ join_mode: value }, value === 'quick_join' ? '已开启快速入场' : '已开启标准资料审核')
    }
}

function onMaxPlayersCommit() {
    const raw = Math.round(Number(maxPlayersDraft.value) || 0)
    const clamped = Math.max(10, Math.min(2000, raw))
    maxPlayersDraft.value = clamped
    if (clamped === Number(props.config?.max_players || 200)) return
    void persistConfig({ max_players: clamped }, `单场人数上限已设为 ${clamped} 人`)
}

// ---------------- 轮次管理 ----------------

function roundStatusLabel(status: string) {
    const map: Record<string, string> = {
        waiting: '待开赛',
        preparing: '准备中',
        countdown: '倒计时',
        running: '进行中',
        draining: '统计中',
        settling: '结算中',
        finished: '已结算',
        cancelled: '已作废',
        anomaly: '异常'
    }
    return map[String(status || '')] || String(status || '—')
}

function canDeleteRound(round: InteractRound) {
    return ['waiting', 'cancelled'].includes(String(round.status || ''))
}

const LUCKY_DRAW_MODES: Array<{ value: LuckyDrawMode; label: string }> = [
    { value: 'avatar_galaxy', label: '头像星河' },
    { value: 'table_no', label: '幸运桌号' },
    { value: 'blind_box', label: '烫金盲盒' }
]

const HEARTBEAT_PRESETS: Array<{ label: string; ms: number }> = [
    { label: '5.20s', ms: 5200 },
    { label: '9.99s', ms: 9990 },
    { label: '13.14s', ms: 13140 }
]

const roundDialogRef = ref<HTMLDialogElement | null>(null)
const roundFormError = ref('')
const roundForm = reactive({
    id: 0,
    status: 'waiting',
    game_type: 'shake' as InteractGameType,
    title: '',
    duration_sec: 30,
    winner_limit: 6,
    prize_name: '',
    allow_repeat: false,
    // lucky_draw
    draw_mode: 'avatar_galaxy' as LuckyDrawMode,
    table_count: 30,
    exclude_table_nos_text: '',
    box_count: 9,
    // red_packet_rain
    rain_theme: 'red_packet' as RedPacketRainTheme,
    enable_bomb: true,
    combo_threshold: 8,
    // heartbeat_stop
    target_ms: 13140,
    blind_after_ms: 3000,
    max_window_ms: 21140,
    // rps_knockout
    choice_sec: 8,
    advance_rule: 'win_or_draw' as RpsAdvanceRule,
    max_sub_rounds: 8,
    host_mode: 'manual' as RpsHostMode,
    // blessing_wall
    display_mode: 'mixed' as BlessingDisplayMode,
    cooldown_sec: 5,
    allow_photo: false
})

const selectedFormGameOption = computed(() => getInteractGameOption(roundForm.game_type))
const isRoundGameTypeLocked = computed(() => roundForm.id > 0 && roundForm.status !== 'waiting')

function syncHeartbeatDerivedFields() {
    const targetMs = Math.max(3000, Math.min(60000, Math.round(Number(roundForm.target_ms) || 13140)))
    roundForm.target_ms = targetMs
    const maxBlind = Math.max(1000, targetMs - 1000)
    const suggestedBlind = Math.min(3000, maxBlind)
    if (!Number.isFinite(Number(roundForm.blind_after_ms)) || roundForm.blind_after_ms < 1000 || roundForm.blind_after_ms > maxBlind) {
        roundForm.blind_after_ms = suggestedBlind
    }
    const maxWindowMs = Math.max(targetMs + 3000, Math.min(70000, targetMs + 8000))
    roundForm.max_window_ms = maxWindowMs
    roundForm.duration_sec = Math.max(8, Math.min(70, Math.ceil(maxWindowMs / 1000)))
}

function applyHeartbeatTargetMs(ms: number) {
    roundForm.target_ms = ms
    roundForm.blind_after_ms = Math.min(3000, Math.max(1000, ms - 1000))
    syncHeartbeatDerivedFields()
}

function applyGameConfigToForm(gameType: InteractGameType, rawConfig?: Record<string, unknown> | null) {
    const merged = { ...getDefaultGameConfig(gameType), ...(rawConfig && typeof rawConfig === 'object' ? rawConfig : {}) }
    if (gameType === 'lucky_draw') {
        const dm = String(merged.draw_mode || 'avatar_galaxy')
        roundForm.draw_mode = dm === 'table_no' || dm === 'blind_box' ? dm : 'avatar_galaxy'
        roundForm.table_count = Math.max(2, Math.min(200, Math.round(Number(merged.table_count) || 30)))
        const excludes = Array.isArray(merged.exclude_table_nos) ? merged.exclude_table_nos : []
        roundForm.exclude_table_nos_text = excludes
            .map((n) => Math.round(Number(n)))
            .filter((n) => Number.isFinite(n) && n > 0)
            .join(', ')
        roundForm.box_count = Math.max(3, Math.min(16, Math.round(Number(merged.box_count) || 9)))
    } else if (gameType === 'red_packet_rain') {
        roundForm.rain_theme = String(merged.rain_theme || '') === 'wedding_candy' ? 'wedding_candy' : 'red_packet'
        roundForm.enable_bomb = merged.enable_bomb !== undefined ? Boolean(merged.enable_bomb) : true
        roundForm.combo_threshold = Math.max(3, Math.min(20, Math.round(Number(merged.combo_threshold) || 8)))
    } else if (gameType === 'heartbeat_stop') {
        const targetMs = Math.max(3000, Math.min(60000, Math.round(Number(merged.target_ms) || 13140)))
        roundForm.target_ms = targetMs
        roundForm.blind_after_ms = Math.max(1000, Math.min(targetMs - 1000, Math.round(Number(merged.blind_after_ms) || 3000)))
        roundForm.max_window_ms = Math.max(
            targetMs + 3000,
            Math.min(70000, Math.round(Number(merged.max_window_ms) || targetMs + 8000))
        )
    } else if (gameType === 'rps_knockout') {
        roundForm.choice_sec = Math.max(5, Math.min(15, Math.round(Number(merged.choice_sec) || 8)))
        roundForm.advance_rule = String(merged.advance_rule || '') === 'win_only' ? 'win_only' : 'win_or_draw'
        roundForm.max_sub_rounds = Math.max(2, Math.min(15, Math.round(Number(merged.max_sub_rounds) || 8)))
        roundForm.host_mode = String(merged.host_mode || '') === 'auto_random' ? 'auto_random' : 'manual'
    } else if (gameType === 'blessing_wall') {
        const dm = String(merged.display_mode || 'mixed')
        roundForm.display_mode = dm === 'danmaku' || dm === 'card_wall' ? dm : 'mixed'
        roundForm.cooldown_sec = Math.max(2, Math.min(30, Math.round(Number(merged.cooldown_sec) || 5)))
        roundForm.allow_photo = false
    }
}

function selectRoundGameType(nextType: InteractGameType) {
    if (isRoundGameTypeLocked.value) return
    if (roundForm.game_type === nextType) return
    const opt = getInteractGameOption(nextType)
    roundForm.game_type = nextType
    roundForm.duration_sec = opt.defaultDurationSec
    if (roundForm.id <= 0) {
        roundForm.winner_limit = opt.defaultWinnerLimit
    }
    applyGameConfigToForm(nextType, null)
    if (nextType === 'heartbeat_stop') {
        syncHeartbeatDerivedFields()
    }
}

function parseExcludeTableNos(text: string, maxTable: number): number[] {
    const parts = String(text || '')
        .split(/[,，\s]+/)
        .map((s) => s.trim())
        .filter(Boolean)
    const set = new Set<number>()
    for (const part of parts) {
        const n = Math.round(Number(part))
        if (Number.isFinite(n) && n >= 1 && n <= maxTable) {
            set.add(n)
        }
    }
    return Array.from(set).sort((a, b) => a - b)
}

function buildRoundGameConfigPayload(): Record<string, unknown> {
    const base = getDefaultGameConfig(roundForm.game_type)
    switch (roundForm.game_type) {
        case 'lucky_draw': {
            const tableCount = Math.max(2, Math.min(200, Math.round(Number(roundForm.table_count) || 30)))
            return {
                ...base,
                draw_mode: roundForm.draw_mode,
                table_count: tableCount,
                exclude_table_nos: parseExcludeTableNos(roundForm.exclude_table_nos_text, tableCount),
                box_count: Math.max(3, Math.min(16, Math.round(Number(roundForm.box_count) || 9)))
            }
        }
        case 'red_packet_rain':
            return {
                ...base,
                rain_theme: roundForm.rain_theme,
                enable_bomb: Boolean(roundForm.enable_bomb),
                combo_threshold: Math.max(3, Math.min(20, Math.round(Number(roundForm.combo_threshold) || 8)))
            }
        case 'heartbeat_stop': {
            const targetMs = Math.max(3000, Math.min(60000, Math.round(Number(roundForm.target_ms) || 13140)))
            const blindAfterMs = Math.max(1000, Math.min(targetMs - 1000, Math.round(Number(roundForm.blind_after_ms) || 3000)))
            const maxWindowMs = Math.max(targetMs + 3000, Math.min(70000, Math.round(Number(roundForm.max_window_ms) || targetMs + 8000)))
            return {
                ...base,
                target_ms: targetMs,
                blind_after_ms: blindAfterMs,
                max_window_ms: maxWindowMs
            }
        }
        case 'rps_knockout':
            return {
                ...base,
                choice_sec: Math.max(5, Math.min(15, Math.round(Number(roundForm.choice_sec) || 8))),
                advance_rule: roundForm.advance_rule,
                max_sub_rounds: Math.max(2, Math.min(15, Math.round(Number(roundForm.max_sub_rounds) || 8))),
                host_mode: roundForm.host_mode
            }
        case 'blessing_wall':
            return {
                ...base,
                display_mode: roundForm.display_mode,
                cooldown_sec: Math.max(2, Math.min(30, Math.round(Number(roundForm.cooldown_sec) || 5))),
                allow_photo: false
            }
        case 'shake':
        default:
            return {}
    }
}

function openRoundDialog(round?: InteractRound) {
    roundFormError.value = ''
    if (round) {
        const gType = normalizeInteractGameType(round.game_type)
        const opt = getInteractGameOption(gType)
        roundForm.id = Number(round.id) || 0
        roundForm.status = String(round.status || 'waiting')
        roundForm.game_type = gType
        roundForm.title = String(round.title || '')
        roundForm.duration_sec = opt.isUntimed ? 0 : Number(round.duration_sec) || opt.defaultDurationSec
        roundForm.winner_limit = Number(round.winner_limit) || opt.defaultWinnerLimit
        roundForm.prize_name = String(round.prize_name || '')
        roundForm.allow_repeat = Number(round.allow_repeat_winner) === 1
        applyGameConfigToForm(gType, round.game_config || null)
    } else {
        roundForm.id = 0
        roundForm.status = 'waiting'
        roundForm.game_type = 'shake'
        roundForm.title = ''
        roundForm.duration_sec = 30
        roundForm.winner_limit = 6
        roundForm.prize_name = ''
        roundForm.allow_repeat = false
        applyGameConfigToForm('shake', null)
    }
    showDialog(roundDialogRef.value)
}

function onRoundDialogClosed() {
    roundFormError.value = ''
}

async function submitRound() {
    if (roundBusy.value) return
    if (!roundForm.title.trim()) {
        roundFormError.value = '请填写轮次标题'
        return
    }
    roundFormError.value = ''
    roundBusy.value = 'save-round'
    try {
        const opt = selectedFormGameOption.value
        const durationSec = opt.isUntimed
            ? 0
            : Math.max(
                  opt.minDurationSec,
                  Math.min(opt.maxDurationSec, Math.round(Number(roundForm.duration_sec) || opt.defaultDurationSec))
              )
        const gameConfig = buildRoundGameConfigPayload()
        await props.request('screenSaveRound', {
            pad_code: props.padCode,
            id: roundForm.id || undefined,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            game_type: roundForm.game_type,
            game_config: { ...gameConfig, rules_version: 12 },
            title: roundForm.title.trim(),
            duration_sec: durationSec,
            winner_limit: Math.max(1, Math.min(20, Math.round(Number(roundForm.winner_limit) || opt.defaultWinnerLimit))),
            allow_repeat_winner: roundForm.allow_repeat ? 1 : 0,
            prize_name: roundForm.prize_name.trim()
        })
        closeDialog(roundDialogRef.value)
        emit('notice', roundForm.id > 0 ? '轮次已更新' : '轮次已新增', 'success')
        emit('reload-boot')
    } catch (error) {
        roundFormError.value = error instanceof Error ? error.message : '保存轮次失败'
    } finally {
        roundBusy.value = ''
    }
}

async function onDeleteRound(round: InteractRound) {
    if (roundBusy.value) return
    const ok = await requestConfirm({
        title: '确认删除轮次',
        message: `确认删除轮次「${round.title}」？删除后其余轮次编号将自动前调。`,
        confirmText: '确认删除',
        danger: true
    })
    if (!ok || roundBusy.value) return
    roundBusy.value = 'delete-round'
    try {
        await props.request('screenDeleteRound', { pad_code: props.padCode, round_id: round.id })
        emit('notice', '轮次已删除，编号已自动前调', 'success')
        emit('reload-boot')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '删除轮次失败', 'error')
    } finally {
        roundBusy.value = ''
    }
}

async function onMoveRound(index: number, delta: -1 | 1) {
    if (roundBusy.value || isActivePhase.value) return
    const targetIdx = index + delta
    if (index < 0 || targetIdx < 0 || targetIdx >= props.rounds.length) return
    const ids = props.rounds.map((r) => Number(r.id))
    const tmp = ids[index]
    ids[index] = ids[targetIdx]
    ids[targetIdx] = tmp
    roundBusy.value = 'reorder-rounds'
    try {
        await props.request('screenReorderRounds', {
            pad_code: props.padCode,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            round_ids: ids
        })
        emit('notice', '轮次顺序已更新', 'success')
        emit('reload-boot')
    } catch (error) {
        emit('notice', error instanceof Error ? error.message : '调整顺序失败', 'error')
    } finally {
        roundBusy.value = ''
    }
}

// ---------------- 领奖码核销 ----------------

const claimInput = ref('')
const verifyResult = ref<VerifyView | null>(null)

function onClaimInput(event: Event) {
    const input = event.target as HTMLInputElement
    const val = input.value.replace(/\D/g, '').slice(0, 4)
    claimInput.value = val
    if (input.value !== val) input.value = val
}

const verifyErrorText: Record<string, string> = {
    EMPTY_CLAIM_CODE: '请输入 4 位领奖码',
    CLAIM_CODE_NOT_FOUND: '未找到对应领奖记录',
    ALREADY_VERIFIED: '该领奖码已核销，请勿重复发放',
    VERIFY_FAILED: '核销失败，请重试'
}

function verifierTypeLabel(type: string) {
    const map: Record<string, string> = {
        pad_console: '场控台',
        staff: '工作人员',
        admin: '运营后台'
    }
    return map[type] || type
}

function formatVerifyTime(ts: number) {
    if (!Number.isFinite(ts) || ts <= 0) return ''
    const ms = ts < 1e12 ? ts * 1000 : ts
    const d = new Date(ms)
    if (Number.isNaN(d.getTime())) return ''
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}

async function verifyClaim() {
    const code = claimInput.value.trim()
    if (!code || verifyBusy.value) return
    verifyBusy.value = true
    try {
        const res = await props.request<{
            ok?: boolean
            code?: string
            message?: string
            guest?: { display_nickname?: string; guest_key?: string; seq_no?: number } | null
            prize_name?: string
            round_title?: string
            verified_at?: number
            verified_by_type?: string
            record?: any
        }>('screenVerifyPrize', { pad_code: props.padCode, claim_code: code })
        const ok = Boolean(res?.ok)
        if (ok) {
            verifyResult.value = {
                ok: true,
                guestName: String(res?.guest?.display_nickname || '幸运宾客'),
                roundTitle: String(res?.round_title || ''),
                prizeName: String(res?.prize_name || ''),
                message: String(res?.message || '核销成功')
            }
            claimInput.value = ''
            emit('notice', `${verifyResult.value.message} · ${verifyResult.value.guestName}`, 'success')
            emit('records-refresh')
            void loadRecords(true)
        } else {
            const errCode = String(res?.code || 'VERIFY_FAILED')
            const detailParts: string[] = []
            const guestName = String(res?.guest?.display_nickname || '').trim()
            if (guestName) detailParts.push(guestName)
            const prizeLabel = String(res?.prize_name || res?.round_title || '').trim()
            if (prizeLabel) detailParts.push(prizeLabel)
            const verifiedBy = verifierTypeLabel(
                String(res?.verified_by_type || res?.record?.prize_verified_by_type || '').trim()
            )
            if (verifiedBy) detailParts.push(`核销方：${verifiedBy}`)
            const verifiedTime = formatVerifyTime(
                Number(res?.verified_at || res?.record?.prize_verified_at || 0)
            )
            if (verifiedTime) detailParts.push(`时间：${verifiedTime}`)
            verifyResult.value = {
                ok: false,
                guestName: '',
                roundTitle: '',
                prizeName: '',
                message: String(res?.message || verifyErrorText[errCode] || errCode),
                detail: detailParts.join(' · ')
            }
        }
    } catch (error) {
        verifyResult.value = {
            ok: false,
            guestName: '',
            roundTitle: '',
            prizeName: '',
            message: error instanceof Error ? error.message : '核销失败，请重试'
        }
    } finally {
        verifyBusy.value = false
    }
}

// ---------------- 最近中奖记录 ----------------

const records = ref<any[]>([])
const recordsLoading = ref(false)
const RECORDS_COOLDOWN_MS = 1500
let lastRecordsFetchAt = 0
let pendingRecordsTimer: number | null = null
let lastRecordsKey: ConsoleRecordsKey | null = null

function recGuestName(rec: any) {
    return String(rec?.guest?.display_nickname || rec?.display_nickname || '').trim() || '幸运宾客'
}

async function loadRecords(manual = false) {
    if (!manual) {
        const elapsed = Date.now() - lastRecordsFetchAt
        if (elapsed < RECORDS_COOLDOWN_MS) {
            if (pendingRecordsTimer !== null) window.clearTimeout(pendingRecordsTimer)
            pendingRecordsTimer = window.setTimeout(() => {
                pendingRecordsTimer = null
                void loadRecords(false)
            }, Math.max(50, RECORDS_COOLDOWN_MS - elapsed))
            return
        }
    } else if (pendingRecordsTimer !== null) {
        window.clearTimeout(pendingRecordsTimer)
        pendingRecordsTimer = null
    }
    if (recordsLoading.value) return
    recordsLoading.value = true
    lastRecordsFetchAt = Date.now()
    try {
        const res = await props.request<{ lists?: any[] }>('screenRecords', {
            pad_code: props.padCode,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            is_winner: 1,
            page: 1,
            limit: 12
        })
        records.value = Array.isArray(res?.lists) ? res.lists : []
    } catch {
        // 记录拉取失败不打断控场
    } finally {
        recordsLoading.value = false
    }
}

watch(
    [() => isRehearsal.value, () => displayPhase.value, () => activeRoundId.value],
    ([nextReh, nextPhase, nextRoundId]) => {
        const nextKey: ConsoleRecordsKey = {
            isRehearsal: nextReh,
            phase: nextPhase,
            activeRoundId: nextPhase === 'finished' ? nextRoundId : 0
        }
        const shouldFetch = shouldRefreshConsoleRecords(lastRecordsKey, nextKey)
        lastRecordsKey = nextKey
        if (!shouldFetch) return
        void loadRecords(false)
    },
    { immediate: true }
)

// ---------------- 原生 dialog 通用逻辑 ----------------

type DialogRef = HTMLDialogElement | null

function showDialog(dialog: DialogRef) {
    if (!dialog || dialog.open) return
    try {
        dialog.showModal()
    } catch {
        dialog.setAttribute('open', '')
    }
}

function closeDialog(dialog: DialogRef) {
    if (!dialog) return
    if (dialog.open) {
        try {
            dialog.close()
        } catch {
            dialog.removeAttribute('open')
        }
    }
    dialog.returnValue = ''
}

// 不支持 closedby 的浏览器按指针几何坐标判定外侧点击（避免把 dialog padding/gap 误判为遮罩）
const pointerDownOnBackdrop = new WeakMap<HTMLDialogElement, boolean>()

function isPointerOutsideDialog(event: PointerEvent, dialog: HTMLDialogElement): boolean {
    const r = dialog.getBoundingClientRect()
    return event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom
}

function onDialogPointerDown(event: PointerEvent) {
    const dialog = event.currentTarget as HTMLDialogElement
    pointerDownOnBackdrop.set(dialog, isPointerOutsideDialog(event, dialog))
}

function onDialogPointerUp(event: PointerEvent) {
    const dialog = event.currentTarget as HTMLDialogElement
    const startedOnBackdrop = pointerDownOnBackdrop.get(dialog) === true
    pointerDownOnBackdrop.delete(dialog)
    if (startedOnBackdrop && isPointerOutsideDialog(event, dialog)) {
        closeDialog(dialog)
    }
}

function onDialogClose(event: Event) {
    const dialog = event.target as HTMLDialogElement | null
    if (dialog) dialog.returnValue = ''
}

// ---------------- 高危操作二次确认弹窗 ----------------

const confirmDialogRef = ref<HTMLDialogElement | null>(null)
const confirmCancelBtnRef = ref<HTMLButtonElement | null>(null)
const confirmState = reactive({
    title: '',
    message: '',
    confirmText: '确认',
    danger: true
})
let confirmResolver: ((ok: boolean) => void) | null = null

function requestConfirm(options: ConfirmOptions): Promise<boolean> {
    if (confirmResolver) {
        const prev = confirmResolver
        confirmResolver = null
        prev(false)
    }
    confirmState.title = options.title
    confirmState.message = options.message
    confirmState.confirmText = options.confirmText || '确认'
    confirmState.danger = options.danger !== false
    return new Promise<boolean>((resolve) => {
        confirmResolver = resolve
        const dialog = confirmDialogRef.value
        if (!dialog) {
            confirmResolver = null
            resolve(false)
            return
        }
        dialog.returnValue = ''
        showDialog(dialog)
        void nextTick(() => {
            confirmCancelBtnRef.value?.focus()
        })
    })
}

function finishConfirm(confirmed: boolean) {
    const dialog = confirmDialogRef.value
    if (!dialog) {
        if (confirmResolver) {
            const resolve = confirmResolver
            confirmResolver = null
            resolve(confirmed)
        }
        return
    }
    if (dialog.open) {
        try {
            dialog.close(confirmed ? 'confirm' : 'cancel')
        } catch {
            dialog.removeAttribute('open')
            dialog.returnValue = ''
            const resolve = confirmResolver
            confirmResolver = null
            resolve?.(confirmed)
        }
    } else {
        dialog.returnValue = ''
        const resolve = confirmResolver
        confirmResolver = null
        resolve?.(confirmed)
    }
}

function onConfirmDialogClosed() {
    const dialog = confirmDialogRef.value
    const confirmed = dialog?.returnValue === 'confirm'
    if (dialog) dialog.returnValue = ''
    if (confirmResolver) {
        const resolve = confirmResolver
        confirmResolver = null
        resolve(confirmed)
    }
}

const linksDialogRef = ref<HTMLDialogElement | null>(null)

// ---------------- 6 项自检 ----------------

const precheckDialogRef = ref<HTMLDialogElement | null>(null)

const precheckLoading = ref(false)
const precheckError = ref('')
const precheckResult = ref<PrecheckResult | null>(null)

async function loadPrecheck() {
    if (precheckLoading.value) return
    precheckLoading.value = true
    precheckError.value = ''
    try {
        const res = await props.request<PrecheckResult>('screenPrecheck', { pad_code: props.padCode })
        precheckResult.value = res
    } catch (error) {
        precheckError.value = error instanceof Error ? error.message : '自检失败'
    } finally {
        precheckLoading.value = false
    }
}

function openPrecheckDialog() {
    precheckResult.value = null
    precheckError.value = ''
    showDialog(precheckDialogRef.value)
    void loadPrecheck()
}

function onPrecheckClosed() {
    // 读取并清空 returnValue，避免旧值影响下一次判定
    const ref = precheckDialogRef.value
    if (ref) ref.returnValue = ''
}

// ---------------- 多屏链接分发 ----------------

const copiedKey = ref('')
let copyTimer: number | null = null

const linkItems = computed<LinkItem[]>(() => {
    const tokens = props.slaveTokens || {}
    const items: LinkItem[] = []
    if (tokens.main) {
        items.push({
            key: 'main',
            label: '主屏（含全部赛事画面 · 可开音效）',
            url: buildSlaveScreenUrl(props.origin, props.baseUrl, tokens.main)
        })
    }
    if (tokens.mirror) {
        items.push({
            key: 'mirror',
            label: '同步副屏（静音镜像）',
            url: buildSlaveScreenUrl(props.origin, props.baseUrl, tokens.mirror)
        })
    }
    if (tokens.qr) {
        items.push({
            key: 'qr',
            label: '扫码入口专屏（超大二维码）',
            url: buildSlaveScreenUrl(props.origin, props.baseUrl, tokens.qr)
        })
    }
    return items
})

function openLinksDialog() {
    copiedKey.value = ''
    showDialog(linksDialogRef.value)
}

function onLinksClosed() {
    copiedKey.value = ''
    if (linksDialogRef.value) linksDialogRef.value.returnValue = ''
}

async function copyLink(link: LinkItem) {
    let ok = false
    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(link.url)
            ok = true
        }
    } catch {
        ok = false
    }
    if (!ok) {
        try {
            const ta = document.createElement('textarea')
            ta.value = link.url
            ta.setAttribute('readonly', '')
            ta.style.position = 'fixed'
            ta.style.opacity = '0'
            document.body.appendChild(ta)
            ta.select()
            ok = document.execCommand('copy')
            document.body.removeChild(ta)
        } catch {
            ok = false
        }
    }
    if (ok) {
        copiedKey.value = link.key
        emit('notice', '链接已复制到剪贴板', 'success')
        if (copyTimer !== null) window.clearTimeout(copyTimer)
        copyTimer = window.setTimeout(() => {
            copiedKey.value = ''
        }, 2000)
    } else {
        emit('notice', '复制失败，请手动选中链接复制', 'error')
    }
}

function bindDialog(dialog: DialogRef, skipDefaultClose = false) {
    if (!dialog) return
    if (typeof HTMLDialogElement !== 'undefined' && !('closedBy' in HTMLDialogElement.prototype)) {
        dialog.addEventListener('pointerdown', onDialogPointerDown)
        dialog.addEventListener('pointerup', onDialogPointerUp)
    }
    if (!skipDefaultClose) {
        dialog.addEventListener('close', onDialogClose)
    }
}

function unbindDialog(dialog: DialogRef, skipDefaultClose = false) {
    if (!dialog) return
    dialog.removeEventListener('pointerdown', onDialogPointerDown)
    dialog.removeEventListener('pointerup', onDialogPointerUp)
    if (!skipDefaultClose) {
        dialog.removeEventListener('close', onDialogClose)
    }
}

let rpsTimer: number | undefined
let lastRandomMove = 0
onMounted(() => {
    rpsTimer = window.setInterval(() => {
        const now = Date.now() + Number(props.clockOffset || 0)
        drawerNowMs.value = now
        if (!canRpsHostMove.value || controlBusy.value || selectedRoundId.value !== activeRoundId.value) return
        const cfg = selectedRoundGameConfig.value
        const end = Number(rpsGameState.value.choice_end_ms)
        if (end <= 0 || now < end + 200 || now - lastRandomMove <= 1500) return
        if (cfg.rules_version === 12 && cfg.host_mode === 'auto_random') {
            lastRandomMove = now
            void runControl('rps_host_move', { move: 'random', auto_reveal: 1 })
        } else if (rpsHostMoveLocked.value) {
            lastRandomMove = now
            void runControl('rps_host_move', { auto_reveal: 1 })
        }
    }, 250)
    bindDialog(precheckDialogRef.value)
    bindDialog(roundDialogRef.value)
    bindDialog(linksDialogRef.value)
    bindDialog(confirmDialogRef.value, true)
})

onUnmounted(() => {
    window.clearInterval(rpsTimer)
    unbindDialog(precheckDialogRef.value)
    unbindDialog(roundDialogRef.value)
    unbindDialog(linksDialogRef.value)
    unbindDialog(confirmDialogRef.value, true)
    if (copyTimer !== null) window.clearTimeout(copyTimer)
    if (pendingRecordsTimer !== null) window.clearTimeout(pendingRecordsTimer)
    if (confirmResolver) {
        const resolve = confirmResolver
        confirmResolver = null
        resolve(false)
    }
})
</script>

<style scoped>
.drawer {
    color-scheme: dark;
    accent-color: #dbb977;
    display: flex;
    flex-direction: column;
    min-height: 0;
    height: 100%;
    background: linear-gradient(180deg, #1b1714 0%, #120f0d 100%);
    border-left: 1px solid rgba(219, 185, 119, 0.22);
    color: #f3ede3;
    font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif;
}

.drawer__scroll {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    padding: 14px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    scrollbar-color: #4b433a #181512;
}

.panel {
    border-radius: 14px;
    background: #1c1916;
    border: 1px solid rgba(243, 237, 227, 0.1);
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.panel__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.panel__title {
    margin: 0;
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.04em;
    color: #f3ede3;
}

.phase-pill,
.mode-pill {
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    background: rgba(243, 237, 227, 0.08);
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.8);
    white-space: nowrap;
}

.phase-pill.is-running,
.phase-pill.is-draining {
    background: rgba(143, 194, 148, 0.16);
    border-color: rgba(143, 194, 148, 0.4);
    color: #8fc294;
}

.phase-pill.is-countdown,
.phase-pill.is-preparing {
    background: rgba(219, 185, 119, 0.16);
    border-color: rgba(219, 185, 119, 0.42);
    color: #ead19d;
}

.phase-pill.is-finished {
    background: rgba(219, 185, 119, 0.22);
    color: #ead19d;
}

.phase-pill.is-cancelled,
.phase-pill.is-anomaly {
    background: rgba(240, 139, 125, 0.14);
    border-color: rgba(240, 139, 125, 0.4);
    color: #f08b7d;
}

.mode-pill.is-rehearsal {
    background: rgba(240, 139, 125, 0.14);
    border-color: rgba(240, 139, 125, 0.4);
    color: #f08b7d;
}

.field-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.field-row__label {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.66);
    white-space: nowrap;
}

.select,
.input {
    min-width: 0;
    flex: 1;
    height: 32px;
    padding: 0 10px;
    border-radius: 8px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: #f3ede3;
    font-size: 12px;
    outline: none;
}

.select:focus-visible,
.input:focus-visible {
    border-color: rgba(219, 185, 119, 0.6);
    box-shadow: 0 0 0 2px rgba(219, 185, 119, 0.2);
}

.select:disabled,
.input:disabled {
    opacity: 0.5;
}

.btn-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
}

.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    height: 32px;
    padding: 0 10px;
    border-radius: 999px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.9);
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
    white-space: nowrap;
    transition: border-color 0.15s ease, background 0.15s ease, opacity 0.15s ease;
}

.btn:hover:not(:disabled) {
    border-color: rgba(219, 185, 119, 0.46);
}

.btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
}

.btn--primary {
    background: linear-gradient(135deg, #ead19d 0%, #c8a056 100%);
    border-color: transparent;
    color: #181410;
    font-weight: 600;
}

.btn--start {
    grid-column: 1 / -1;
    height: 38px;
    font-size: 13px;
}

.btn--pick {
    background: linear-gradient(135deg, #e11d48 0%, #9f1239 100%);
    border-color: rgba(255, 224, 150, 0.52);
    color: #fff8ea;
    font-weight: 700;
    box-shadow: 0 6px 18px rgba(225, 29, 72, 0.28);
}

.btn--pick:hover:not(:disabled) {
    border-color: #ffe18f;
}

.current-round-card {
    display: flex;
    flex-direction: column;
    gap: 5px;
    padding: 8px 10px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid rgba(243, 237, 227, 0.09);
}

.current-round-card__top {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}

.current-round-card__sub {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.72);
    padding: 2px 7px;
    border-radius: 999px;
    background: rgba(243, 237, 227, 0.06);
}

.current-round-card__limit {
    margin-left: auto;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.56);
}

.current-round-card__prize {
    font-size: 11px;
    color: #ead19d;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.current-round-card__metrics {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.74);
}

.current-round-card__metrics strong {
    color: #ead19d;
    font-variant-numeric: tabular-nums;
}

.rps-controls,
.blessing-controls {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.rps-move-hint {
    font-size: 12px;
    line-height: 1.45;
    color: rgba(243, 237, 227, 0.72);
    padding: 6px 10px;
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.04);
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.rps-move-hint.is-locked {
    color: #ffe4a1;
    background: rgba(219, 185, 119, 0.14);
    border-color: rgba(219, 185, 119, 0.42);
}

.rps-move-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
}

.btn--rps-move {
    position: relative;
    height: 40px;
    border-radius: 10px;
    font-size: 13px;
    font-weight: 700;
    background: linear-gradient(145deg, #2d261f 0%, #211c17 100%);
    border-color: rgba(219, 185, 119, 0.34);
    color: #fff4df;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
}

.btn--rps-move.is-random {
    background: linear-gradient(135deg, rgba(124, 58, 237, 0.28) 0%, rgba(76, 29, 149, 0.36) 100%);
    border-color: rgba(196, 181, 253, 0.42);
}

.btn--rps-move.is-locked {
    background: linear-gradient(135deg, rgba(234, 209, 157, 0.34) 0%, rgba(196, 146, 56, 0.32) 100%);
    border-color: #ffe18f;
    box-shadow: 0 0 18px rgba(243, 212, 138, 0.35);
    color: #fff8e6;
}

.rps-lock-tag {
    padding: 1px 6px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    background: linear-gradient(135deg, #ffe59e 0%, #dca43b 100%);
    color: #2b1600;
}

.btn--full {
    width: 100%;
}

.blessing-mod {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding-top: 8px;
    border-top: 1px dashed rgba(243, 237, 227, 0.1);
}

.blessing-mod__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.62);
}

.blessing-mod__list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    max-height: 180px;
    overflow-y: auto;
}

.blessing-mod__item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 6px 8px;
    border-radius: 8px;
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.blessing-mod__copy {
    min-width: 0;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.blessing-mod__author {
    font-size: 10px;
    font-weight: 600;
    color: #ead19d;
}

.blessing-mod__text {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.84);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.blessing-mod__photo-tag {
    color: #8fc294;
    margin-right: 3px;
}

.form-field__hint {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.56);
}

.game-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    background: color-mix(in srgb, var(--game-accent, #d97706) 20%, transparent);
    border: 1px solid color-mix(in srgb, var(--game-accent, #d97706) 52%, transparent);
    color: #fff4df;
    white-space: nowrap;
    flex-shrink: 0;
}

.game-badge--sm {
    padding: 1px 6px;
    font-size: 10px;
}

.form-field__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.form-field__lock-tip {
    font-size: 10px;
    color: #ead19d;
}

.game-picker {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px;
}

.game-card {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 9px 10px;
    border-radius: 10px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.12);
    color: #f3ede3;
    text-align: left;
    cursor: pointer;
    transition: border-color 0.15s ease, background 0.15s ease;
}

.game-card:hover:not(:disabled) {
    border-color: rgba(219, 185, 119, 0.5);
    background: rgba(219, 185, 119, 0.08);
}

.game-card.is-active {
    border-color: #ead19d;
    background: rgba(219, 185, 119, 0.16);
    box-shadow: 0 0 0 1px rgba(234, 209, 157, 0.32);
}

.game-card:disabled {
    opacity: 0.55;
    cursor: not-allowed;
}

.game-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}

.game-card__name {
    font-size: 12px;
    font-weight: 700;
    color: #f8f2e6;
}

.game-card__tag {
    padding: 1px 6px;
    border-radius: 999px;
    font-size: 10px;
    color: #ead19d;
    background: rgba(219, 185, 119, 0.14);
}

.game-card__sub {
    font-size: 11px;
    line-height: 1.38;
    color: rgba(243, 237, 227, 0.62);
}

.game-card__soon {
    align-self: flex-start;
    margin-top: 2px;
    padding: 1px 6px;
    border-radius: 4px;
    font-size: 10px;
    color: rgba(243, 237, 227, 0.72);
    background: rgba(243, 237, 227, 0.08);
}

.game-config-box {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 10px 12px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid rgba(219, 185, 119, 0.22);
}

.game-config-soon {
    font-size: 11px;
    color: #ead19d;
}

.pill-radios {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.pill-radio {
    height: 30px;
    padding: 0 12px;
    border-radius: 999px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.8);
    font-size: 12px;
    font-weight: 500;
    cursor: pointer;
    transition: border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.pill-radio:hover {
    border-color: rgba(219, 185, 119, 0.5);
}

.pill-radio.is-active {
    background: rgba(219, 185, 119, 0.2);
    border-color: #ead19d;
    color: #fff6e0;
    font-weight: 700;
}

.form-check--box {
    align-self: end;
    height: 36px;
}

.btn--danger {
    border-color: rgba(240, 139, 125, 0.42);
    color: #f08b7d;
}

.btn--danger-solid {
    background: linear-gradient(135deg, #e05a47 0%, #b83324 100%);
    border-color: transparent;
    color: #fff6f4;
    font-weight: 600;
}

.btn--danger-ghost {
    color: rgba(240, 139, 125, 0.86);
    border-color: rgba(240, 139, 125, 0.28);
}

.panel--collapsible {
    gap: 0;
}

.panel__summary {
    list-style: none;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    cursor: pointer;
    user-select: none;
}

.panel__summary::-webkit-details-marker {
    display: none;
}

.panel__summary-meta {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.62);
}

.panel__summary-meta::after {
    content: '▾';
    font-size: 11px;
    color: #dbb977;
    transition: transform 0.16s ease;
}

.panel--collapsible[open] .panel__summary-meta::after {
    transform: rotate(180deg);
}

.panel--collapsible[open] .settings {
    margin-top: 10px;
}

.btn--small {
    height: 26px;
    padding: 0 10px;
    font-size: 11px;
}

.theme-section,
.bg-section {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding-bottom: 10px;
    border-bottom: 1px dashed rgba(243, 237, 227, 0.1);
}

.theme-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
}

.theme-card {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.03);
    border: 1px solid rgba(243, 237, 227, 0.12);
    color: #f3ede3;
    text-align: left;
    cursor: pointer;
    transition: border-color 0.16s ease, background 0.16s ease, transform 0.16s ease;
}

.theme-card:hover:not(:disabled) {
    border-color: rgba(219, 185, 119, 0.5);
    background: rgba(219, 185, 119, 0.08);
}

.theme-card.is-active {
    border-color: #ead19d;
    background: rgba(219, 185, 119, 0.16);
    box-shadow: 0 0 0 1px rgba(234, 209, 157, 0.35);
}

.theme-card:disabled {
    opacity: 0.48;
    cursor: not-allowed;
}

.theme-card__swatch {
    width: 30px;
    height: 30px;
    border-radius: 8px;
    border: 1px solid rgba(255, 255, 255, 0.22);
    flex-shrink: 0;
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
}

.theme-card__dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    box-shadow: 0 0 8px rgba(0, 0, 0, 0.35);
}

.theme-card__info {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.theme-card__name {
    font-size: 12px;
    font-weight: 600;
    line-height: 1.25;
    color: #f8f2e6;
}

.theme-card__sub {
    font-size: 10px;
    color: rgba(243, 237, 227, 0.58);
}

.bg-section__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.bg-section__hint {
    font-size: 10px;
    color: rgba(243, 237, 227, 0.48);
}

.bg-dropzone {
    border-radius: 10px;
    border: 1px dashed rgba(219, 185, 119, 0.32);
    background: rgba(255, 255, 255, 0.025);
    padding: 10px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    transition: border-color 0.16s ease, background 0.16s ease;
}

.bg-dropzone.is-dragging {
    border-color: #ead19d;
    background: rgba(219, 185, 119, 0.12);
}

.bg-preview {
    position: relative;
    height: 92px;
    border-radius: 8px;
    overflow: hidden;
    border: 1px solid rgba(243, 237, 227, 0.16);
}

.bg-preview__img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.bg-preview__scrim {
    position: absolute;
    inset: 0;
    background: #0c090a;
    pointer-events: none;
}

.bg-preview__scrim.is-light {
    background: #faf4e8;
}

.bg-preview__badge {
    position: absolute;
    right: 6px;
    bottom: 6px;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(0, 0, 0, 0.68);
    border: 1px solid rgba(234, 209, 157, 0.45);
    color: #ead19d;
    font-size: 10px;
    font-weight: 600;
}

.bg-preview__badge.is-light {
    background: rgba(255, 252, 245, 0.92);
    border-color: rgba(154, 111, 42, 0.45);
    color: #764f16;
}

.bg-empty {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 6px 2px;
}

.bg-empty__title {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.82);
}

.bg-empty__sub {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.5);
}

.bg-file-input {
    display: none;
}

.bg-actions {
    display: flex;
    align-items: center;
    gap: 8px;
}

.opacity-row {
    display: grid;
    grid-template-columns: 1fr auto;
    align-items: center;
    gap: 6px 10px;
}

.opacity-row__val {
    font-size: 11px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    color: #ead19d;
    font-weight: 600;
}

.opacity-slider {
    grid-column: 1 / -1;
    width: 100%;
    height: 20px;
    cursor: pointer;
}

.scene-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    flex-wrap: wrap;
}

.scene-row__label {
    font-size: 12px;
    color: rgba(243, 237, 227, 0.66);
}

.scene-row__btns {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.chip {
    height: 26px;
    padding: 0 12px;
    border-radius: 999px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.14);
    color: rgba(243, 237, 227, 0.78);
    font-size: 11px;
    cursor: pointer;
}

.chip.is-active {
    background: rgba(219, 185, 119, 0.18);
    border-color: rgba(219, 185, 119, 0.55);
    color: #ead19d;
}

.chip:disabled {
    opacity: 0.42;
    cursor: not-allowed;
}

.tool-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.tool-row .btn {
    flex: 1 1 auto;
}

.tool-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
}

.settings {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding-top: 8px;
    border-top: 1px dashed rgba(243, 237, 227, 0.12);
}

.inline-input {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 1;
    min-width: 0;
}

.input--num {
    width: 84px;
    flex: 0 0 84px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
}

.inline-input__suffix {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.5);
    white-space: nowrap;
}

.round-list,
.record-list,
.precheck-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.round-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 10px;
    border-radius: 10px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.round-item__main {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.round-item__title {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    font-size: 12px;
    font-weight: 600;
}

.round-item__no {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 11px;
    color: #dbb977;
    flex-shrink: 0;
}

.round-item__name {
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.round-item__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.56);
}

.round-status {
    font-weight: 600;
    color: rgba(243, 237, 227, 0.78);
}

.round-status.is-waiting {
    color: #8fc294;
}

.round-status.is-running,
.round-status.is-draining,
.round-status.is-settling {
    color: #ead19d;
}

.round-status.is-cancelled,
.round-status.is-anomaly {
    color: #f08b7d;
}

.round-item__actions {
    display: flex;
    gap: 5px;
    flex-shrink: 0;
}

.mini-btn {
    height: 26px;
    padding: 0 9px;
    border-radius: 999px;
    background: transparent;
    border: 1px solid rgba(243, 237, 227, 0.16);
    color: rgba(243, 237, 227, 0.78);
    font-size: 11px;
    cursor: pointer;
    white-space: nowrap;
}

.mini-btn--icon {
    width: 24px;
    padding: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 700;
}

.mini-btn:hover:not(:disabled) {
    border-color: rgba(219, 185, 119, 0.48);
    color: #ead19d;
}

.mini-btn:disabled {
    opacity: 0.36;
    cursor: not-allowed;
}

.mini-btn.is-danger:hover:not(:disabled) {
    border-color: rgba(240, 139, 125, 0.55);
    color: #f08b7d;
}

.empty-tip {
    padding: 10px;
    text-align: center;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.46);
}

.claim-form {
    display: flex;
    gap: 8px;
}

.input--claim {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: 15px;
    letter-spacing: 0.28em;
    height: 36px;
}

.verify-result {
    padding: 10px 12px;
    border-radius: 10px;
    font-size: 12px;
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.verify-result.is-ok {
    background: rgba(143, 194, 148, 0.14);
    border: 1px solid rgba(143, 194, 148, 0.4);
    color: #8fc294;
}

.verify-result.is-fail {
    background: rgba(240, 139, 125, 0.12);
    border: 1px solid rgba(240, 139, 125, 0.38);
    color: #f08b7d;
}

.verify-result__title {
    font-weight: 600;
}

.verify-result__meta {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    color: rgba(243, 237, 227, 0.72);
}

.records {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding-top: 8px;
    border-top: 1px dashed rgba(243, 237, 227, 0.12);
}

.records__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.66);
}

.record-item {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 6px;
    padding: 6px 8px;
    border-radius: 8px;
    background: #25211d;
    font-size: 11px;
}

.record-item__name {
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.record-item__prize {
    color: rgba(243, 237, 227, 0.62);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.record-item__code {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    letter-spacing: 0.08em;
    color: #ead19d;
}

.record-item__code.is-claimed {
    color: rgba(243, 237, 227, 0.38);
    text-decoration: line-through;
}

.record-item__state {
    font-size: 10px;
    color: rgba(243, 237, 227, 0.56);
    white-space: nowrap;
}

/* ---------------- 原生 dialog 弹窗 ---------------- */

.modal {
    width: min(520px, calc(100dvw - 32px));
    max-height: min(80dvh, 720px);
    padding: 0;
    border-radius: 16px;
    border: 1px solid rgba(219, 185, 119, 0.32);
    background: #1c1916;
    color: #f3ede3;
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.62);
    overflow: hidden;
}

.modal--wide {
    width: min(620px, calc(100dvw - 32px));
}

.modal[open] {
    display: flex;
    flex-direction: column;
}

.modal:modal {
    overscroll-behavior: contain;
}

.modal::backdrop {
    background: rgba(8, 7, 6, 0.72);
    overflow: hidden;
    overscroll-behavior: contain;
}

.confirm-dialog {
    width: min(420px, calc(100dvw - 32px));
    max-height: min(80dvh, 520px);
    padding: 0;
    border-radius: 16px;
    border: 1px solid rgba(240, 139, 125, 0.42);
    background: #1c1916;
    color: #f3ede3;
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.68);
    overflow: hidden;
}

.confirm-dialog[open] {
    display: flex;
    flex-direction: column;
}

.confirm-dialog:modal {
    overscroll-behavior: contain;
}

.confirm-dialog::backdrop {
    background: rgba(8, 7, 6, 0.72);
    overflow: hidden;
    overscroll-behavior: contain;
}

.confirm-dialog__msg {
    margin: 0;
    font-size: 13px;
    line-height: 1.6;
    color: rgba(243, 237, 227, 0.86);
}

.modal__form {
    display: flex;
    flex-direction: column;
    min-height: 0;
    max-height: inherit;
}

.modal__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 14px 16px;
    border-bottom: 1px solid rgba(243, 237, 227, 0.1);
    flex-shrink: 0;
}

.modal__title {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
    color: #f3ede3;
}

.modal__close {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    border: 1px solid rgba(243, 237, 227, 0.14);
    background: #25211d;
    color: rgba(243, 237, 227, 0.74);
    font-size: 12px;
    cursor: pointer;
}

.modal__close:hover {
    border-color: rgba(219, 185, 119, 0.5);
    color: #ead19d;
}

.modal__body {
    padding: 14px 16px;
    overflow-y: auto;
    overscroll-behavior: contain;
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-height: 0;
}

.modal__foot {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    padding: 12px 16px;
    border-top: 1px solid rgba(243, 237, 227, 0.1);
    flex-shrink: 0;
}

.modal__error {
    padding: 8px 10px;
    border-radius: 8px;
    background: rgba(240, 139, 125, 0.12);
    border: 1px solid rgba(240, 139, 125, 0.36);
    color: #f08b7d;
    font-size: 12px;
}

.precheck-summary {
    padding: 8px 12px;
    border-radius: 10px;
    font-size: 12px;
    font-weight: 600;
}

.precheck-summary.is-ok {
    background: rgba(143, 194, 148, 0.14);
    border: 1px solid rgba(143, 194, 148, 0.4);
    color: #8fc294;
}

.precheck-summary.is-warn {
    background: rgba(219, 185, 119, 0.14);
    border: 1px solid rgba(219, 185, 119, 0.4);
    color: #ead19d;
}

.precheck-item {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 8px 10px;
    border-radius: 10px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.precheck-item__flag {
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
    font-weight: 700;
    background: rgba(240, 139, 125, 0.16);
    color: #f08b7d;
    flex-shrink: 0;
    margin-top: 1px;
}

.precheck-item__flag.is-ok {
    background: rgba(143, 194, 148, 0.16);
    color: #8fc294;
}

.precheck-item__label {
    font-size: 12px;
    font-weight: 600;
}

.precheck-item__detail {
    margin-top: 2px;
    font-size: 11px;
    color: rgba(243, 237, 227, 0.58);
}

.form-field {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.form-field__label {
    font-size: 11px;
    color: rgba(243, 237, 227, 0.62);
}

.form-field .input {
    height: 36px;
    flex: none;
    width: 100%;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.form-check {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.8);
    cursor: pointer;
}

.form-check input {
    accent-color: #dbb977;
    width: 15px;
    height: 15px;
}

.links-tip {
    margin: 0;
    font-size: 12px;
    color: rgba(243, 237, 227, 0.58);
    line-height: 1.5;
}

.link-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 9px 10px;
    border-radius: 10px;
    background: #25211d;
    border: 1px solid rgba(243, 237, 227, 0.08);
}

.link-row__info {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 3px;
}

.link-row__label {
    font-size: 11px;
    font-weight: 600;
    color: #ead19d;
}

.link-row__url {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    color: rgba(243, 237, 227, 0.56);
    word-break: break-all;
    line-height: 1.4;
}

@media (prefers-reduced-motion: reduce) {
    .btn,
    .chip,
    .mini-btn,
    .modal__close {
        transition: none;
    }
}
</style>
