<template>
    <page-shell
        title="现场互动"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
    >
        <view class="nav-backdrop" :style="{ height: navPx + 'px' }" />
        <view class="stage" :style="{ paddingTop: navPx + 'px' }">
            <view v-if="loading" class="state">
                <view class="sk sk--head" />
                <view class="sk sk--card" />
                <view class="sk sk--card" />
            </view>

            <view v-else-if="loadError && !boot" class="state state--center">
                <text class="state__title">控制台暂时打不开</text>
                <text class="state__desc">{{ loadError }}</text>
                <view v-if="orderId > 0" class="state__btn press-spring" @tap="bootstrap">
                    <text class="state__btn-text">重新加载</text>
                </view>
                <text v-else class="state__hint">请从订单或现场作战舱进入</text>
            </view>

            <template v-else-if="boot">
                <!-- 顶眉：场次 + 连接态 + 常亮 -->
                <view class="head">
                    <view class="head__left">
                        <text class="head__title ellipsis">{{ coupleNames }}</text>
                        <view class="head__meta">
                            <text v-if="serviceDate" class="head__meta-t t-num">{{ serviceDate }}</text>
                            <text v-if="serviceVenue" class="head__meta-t ellipsis">{{ serviceVenue }}</text>
                        </view>
                    </view>
                    <view class="head__badges">
                        <view
                            class="pill-status"
                            :class="`is-${connStatus}`"
                            @tap="manualRefresh"
                        >
                            <view class="pill-status__dot" />
                            <text class="pill-status__text">{{ connLabel }}</text>
                        </view>
                        <view
                            class="pill-status"
                            :class="{ 'is-keep': screenKeep.keepOn.value }"
                            @tap="toggleKeepScreen"
                        >
                            <text class="pill-status__text">{{ screenKeep.keepOn.value ? '常亮' : '息屏' }}</text>
                        </view>
                    </view>
                </view>

                <!-- 吸顶三段 Tab -->
                <view class="dock-top" :style="{ top: navPx + 'px' }">
                    <view class="seg">
                        <view
                            v-for="tab in TABS"
                            :key="tab.key"
                            class="seg__item"
                            :class="{ 'is-on': activeTab === tab.key }"
                            @tap="switchTab(tab.key)"
                        >
                            <text class="seg__text">{{ tab.label }}</text>
                        </view>
                    </view>
                </view>

                <view class="body">
                    <!-- 连续失败暂停轮询时的手动重连提示 -->
                    <view v-if="pollPaused" class="reconnect-banner">
                        <view class="reconnect-banner__main">
                            <text class="reconnect-banner__title">实时连接已中断</text>
                            <text class="reconnect-banner__sub">已暂停自动刷新</text>
                        </view>
                        <view class="mini-btn mini-btn--gold press-spring" @tap="retryConnection">
                            <text class="mini-btn__text mini-btn__text--dark">重新连接</text>
                        </view>
                    </view>

                    <view v-if="activeTab === 'control'" class="pane v12-live">
                        <!-- 当前舞台状态卡 -->
                        <view class="card stage-card">
                            <view class="stage-card__head">
                                <view class="stage-card__badges">
                                    <view class="phase-badge" :class="`is-${phase}`">
                                        <text class="phase-badge__text">{{ phaseLabel }}</text>
                                    </view>
                                    <text class="game-badge">{{ activeStageGameMeta.shortLabel }}</text>
                                </view>
                                <text class="tag" :class="{ 'is-reh': isRehearsal }">{{ modeLabel }}</text>
                            </view>
                            <text class="stage-card__round ellipsis">{{
                                currentStageRound ? `第${currentStageRound.round_no}轮 · ${currentStageRound.title}` : '暂无轮次'
                            }}</text>
                            <text v-if="currentStageRound?.prize_name" class="stage-card__prize ellipsis"
                                >奖品 · {{ currentStageRound.prize_name }}</text
                            >

                            <view class="stage-clock">
                                <template v-if="clock.valueText !== ''">
                                    <text class="stage-clock__label">{{ clock.label }}</text>
                                    <view class="stage-clock__num-wrap">
                                        <text class="stage-clock__num t-num">{{ clock.valueText }}</text>
                                        <text class="stage-clock__unit">秒</text>
                                    </view>
                                </template>
                                <text v-else class="stage-clock__idle">{{ phaseLabel }}</text>
                            </view>

                            <view class="metrics">
                                <view class="metric">
                                    <text class="metric__num t-num">{{ joinedCount }}</text>
                                    <text class="metric__label">本轮报名</text>
                                </view>
                                <view class="metric">
                                    <text class="metric__num t-num">{{ onlineGuests }}</text>
                                    <text class="metric__label">在线人数</text>
                                </view>
                            </view>
                        </view>

                        <HostCue :scene="sceneLabel" :status="phaseLabel" :speech="speech" />
                        <view v-if="controlGameType === 'light_together'" class="card">
                            <text class="card__title">已送光 {{ gameState?.light_count || 0 }} 人 · 目标 {{ gameState?.target || Math.max(1, Math.ceil(joinedCount * .8)) }} 人</text>
                            <text class="card__sub">{{ gameState?.light_count >= gameState?.target ? '已达目标，等待音乐到位' : '可随时揭晓，未达标也能收尾' }}</text>
                        </view>
                        <view class="v12-actions">
                            <button class="v12-more" @tap="moreOps = !moreOps">{{ moreOps ? '收起' : '更多' }}</button>
                            <button class="v12-main" :disabled="!!busyAction || !primary.run" @tap="executePrimary">{{ busyAction ? '执行中…' : primary.label }}</button>
                        </view>

                        <!-- 控场操作网格 -->
                        <view v-if="moreOps || (isRpsControl && canRpsHostMove && !autoRps)" class="card">
                            <view class="sec-head">
                                <text class="card__title">控场操作</text>
                                <text v-if="busyAction" class="card__sub">执行中…</text>
                                <text v-else-if="isLuckyDrawControl" class="card__sub">{{
                                    luckyDrawModeLabel(controlDrawMode)
                                }}</text>
                                <text v-else-if="isRpsControl" class="card__sub">{{ rpsStageSubSummary }}</text>
                                <text v-else-if="isBlessingWallControl" class="card__sub">实时上墙 · 随时抓锦鲤</text>
                            </view>
                            <text v-if="isLuckyDrawControl && isDrawRolling && gameState?.candidate_count === 0" class="quiet">本轮没有符合条件的报名，请作废本轮后重新开放。</text>
                            <view v-if="isLuckyDrawControl" class="ops-grid">
                                <view
                                    class="op-btn op-btn--gold op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canDrawStart || Boolean(busyAction) }"
                                    @tap="handleDrawStart"
                                >
                                    <text class="op-btn__text op-btn__text--dark">{{
                                        isDrawRolling ? '名单已锁定' : '开始星河滚屏'
                                    }}</text>
                                </view>
                                <view
                                    class="op-btn op-btn--pick op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canDrawPick || Boolean(busyAction) }"
                                    @tap="handleDrawPick"
                                >
                                    <text class="op-btn__text op-btn__text--pick">停！锁定开奖</text>
                                </view>
                                <view
                                    v-if="controlDrawMode === 'blind_box' && phase === 'finished'"
                                    class="op-btn op-btn--gold op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canOpenNextBox || Boolean(busyAction) }"
                                    @tap="handleDrawOpenNextBox"
                                >
                                    <text class="op-btn__text op-btn__text--dark">{{
                                        canOpenNextBox
                                            ? `翻开下个盲盒（${openedBoxes.length}/${controlBoxCount}）`
                                            : `盲盒已全部翻开（${openedBoxes.length}/${controlBoxCount}）`
                                    }}</text>
                                </view>
                                <view
                                    class="op-btn op-btn--danger op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canCancelRound || Boolean(busyAction) }"
                                    @tap="handleCancelRound"
                                >
                                    <text class="op-btn__text op-btn__text--danger">作废本轮</text>
                                </view>
                            </view>

                            <!-- 猜拳专属控场 -->
                            <view v-else-if="isRpsControl" class="rps-console">
                                <view class="rps-status-bar">
                                    <view class="rps-stat">
                                        <text class="rps-stat__num t-num">第 {{ rpsSubRoundNo || 0 }} 局</text>
                                        <text class="rps-stat__label">{{ rpsSubPhaseLabel }}</text>
                                    </view>
                                    <view class="rps-stat">
                                        <text class="rps-stat__num t-num">{{
                                            rpsSubPhase === 'choosing' && rpsChoiceRemainingSec > 0
                                                ? `${rpsChoiceRemainingSec}s`
                                                : rpsSurvivorCount
                                        }}</text>
                                        <text class="rps-stat__label">{{
                                            rpsSubPhase === 'choosing' && rpsChoiceRemainingSec > 0
                                                ? '盲选剩余'
                                                : '当前幸存'
                                        }}</text>
                                    </view>
                                    <view class="rps-stat">
                                        <text class="rps-stat__num t-num">{{ rpsChoiceCount }}/{{ rpsSurvivorCount }}</text>
                                        <text class="rps-stat__label">本局已出招</text>
                                    </view>
                                </view>

                                <view class="ops-grid">
                                    <view
                                        class="op-btn op-btn--gold op-btn--primary press-spring"
                                        :class="{ 'is-disabled': !canRpsStart || Boolean(busyAction) }"
                                        @tap="handleRpsStart"
                                    >
                                        <text class="op-btn__text op-btn__text--dark">开始猜拳</text>
                                    </view>
                                    <view
                                        class="op-btn op-btn--gold op-btn--primary press-spring"
                                        :class="{ 'is-disabled': !canRpsNextSub || Boolean(busyAction) }"
                                        @tap="handleRpsNextSub"
                                    >
                                        <text class="op-btn__text op-btn__text--dark">开启下一小局</text>
                                    </view>
                                </view>

                                <text class="rps-move-title" :class="{ 'is-locked-tip': rpsHostMoveLocked && rpsChoiceRemainingSec > 0 }">{{ rpsMoveHintText }}</text>
                                <view v-if="!autoRps" class="rps-move-grid">
                                    <view
                                        v-for="mv in RPS_HOST_MOVE_BUTTONS"
                                        :key="mv.key"
                                        class="rps-move-btn press-spring"
                                        :class="{
                                            'is-random': mv.key === 'random',
                                            'is-locked': rpsPendingHostMove === mv.key && rpsChoiceRemainingSec > 0,
                                            'is-disabled': !canRpsHostMove || Boolean(busyAction)
                                        }"
                                        @tap="handleRpsHostMove(mv.key)"
                                    >
                                        <text v-if="rpsPendingHostMove === mv.key && rpsChoiceRemainingSec > 0" class="rps-move-btn__badge">已暗锁</text>
                                        <text class="rps-move-btn__icon">{{ mv.icon }}</text>
                                        <text class="rps-move-btn__label">{{ mv.label }}</text>
                                    </view>
                                </view>

                                <view
                                    class="op-btn op-btn--danger op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canCancelRound || Boolean(busyAction) }"
                                    @tap="handleCancelRound"
                                >
                                    <text class="op-btn__text op-btn__text--danger">作废本轮</text>
                                </view>
                            </view>

                            <!-- 浪漫祝福弹幕墙专属控场 -->
                            <view v-else-if="isBlessingWallControl" class="ops-grid">
                                <view
                                    class="op-btn op-btn--gold op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canBlessingStart || Boolean(busyAction) }"
                                    @tap="handleBlessingStart"
                                >
                                    <text class="op-btn__text op-btn__text--dark">开启祝福墙</text>
                                </view>
                                <view
                                    class="op-btn op-btn--pick op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canBlessingDraw || Boolean(busyAction) }"
                                    @tap="handleBlessingDrawWinners"
                                >
                                    <text class="op-btn__text op-btn__text--pick">定格弹幕抓锦鲤</text>
                                </view>
                                <view
                                    class="op-btn op-btn--danger op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canCancelRound || Boolean(busyAction) }"
                                    @tap="handleCancelRound"
                                >
                                    <text class="op-btn__text op-btn__text--danger">作废本轮</text>
                                </view>
                            </view>

                            <view v-else-if="controlGameType === 'light_together'" class="ops-grid">
                                <view v-if="canCancelRound" class="op-btn op-btn--danger" @tap="handleCancelRound">作废本轮</view>
                            </view>
                            <view v-else class="ops-grid">
                                <view
                                    class="op-btn op-btn--gold op-btn--primary press-spring"
                                    :class="{ 'is-disabled': !canStart || Boolean(busyAction) }"
                                    @tap="handleStart"
                                >
                                    <text class="op-btn__text op-btn__text--dark">开始本轮</text>
                                </view>
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': !canCancelCountdown || Boolean(busyAction) }"
                                    @tap="handleCancelCountdown"
                                >
                                    <text class="op-btn__text">取消倒计时</text>
                                </view>
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': !canEarlyStop || Boolean(busyAction) }"
                                    @tap="handleEarlyStop"
                                >
                                    <text class="op-btn__text">提前结束</text>
                                </view>
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': !canSettle || Boolean(busyAction) }"
                                    @tap="handleSettle"
                                >
                                    <text class="op-btn__text">立即结算</text>
                                </view>
                                <view
                                    class="op-btn op-btn--danger press-spring"
                                    :class="{ 'is-disabled': !canCancelRound || Boolean(busyAction) }"
                                    @tap="handleCancelRound"
                                >
                                    <text class="op-btn__text op-btn__text--danger">作废本轮</text>
                                </view>
                            </view>
                        </view>

                        <!-- 祝福弹幕实时管控列表（仅祝福墙轮次展示） -->
                        <view v-if="isBlessingWallControl" class="card">
                            <view class="sec-head">
                                <text class="card__title">祝福弹幕管控（{{ blessingTotal }}）</text>
                                <view class="filter-ops">
                                    <view class="mini-btn press-spring" @tap="loadBlessings">
                                        <text class="mini-btn__text">{{
                                            blessingsLoading ? '刷新中' : '刷新'
                                        }}</text>
                                    </view>
                                    <view
                                        class="mini-btn press-spring"
                                        @tap="blessingsExpanded = !blessingsExpanded"
                                    >
                                        <text class="mini-btn__text">{{
                                            blessingsExpanded ? '收起' : '展开'
                                        }}</text>
                                    </view>
                                </view>
                            </view>
                            <template v-if="blessingsExpanded">
                                <view v-if="blessingsList.length" class="blessing-admin-list">
                                    <view
                                        v-for="item in blessingsList"
                                        :key="item.id"
                                        class="blessing-admin-row"
                                        :class="{ 'is-hidden': item.audit_status === 'hidden' }"
                                    >
                                        <view v-if="item.audit_status === 'approved' && phase === 'running'" class="mini-btn" @tap="focusBlessing(item.id)">
                                            {{ gameState?.focused_id === item.id ? '恢复滚动' : '定格' }}
                                        </view>
                                        <view class="blessing-admin-row__main">
                                            <view class="blessing-admin-row__head">
                                                <text class="blessing-admin-row__nick ellipsis">{{
                                                    item.display_nickname || '幸运宾客'
                                                }}</text>
                                                <text
                                                    class="blessing-admin-row__status"
                                                    :class="`is-${item.audit_status}`"
                                                    >{{ blessingAuditLabel(item.audit_status) }}</text
                                                >
                                            </view>
                                            <text class="blessing-admin-row__content">{{ item.content }}</text>
                                        </view>
                                        <view
                                            v-if="item.audit_status !== 'hidden'"
                                            class="mini-btn mini-btn--danger press-spring"
                                            :class="{
                                                'is-disabled':
                                                    hidingBlessingId === item.id || Boolean(busyAction)
                                            }"
                                            @tap="confirmHideBlessing(item)"
                                        >
                                            <text class="mini-btn__text mini-btn__text--danger">{{
                                                hidingBlessingId === item.id ? '撤回中' : '撤回'
                                            }}</text>
                                        </view>
                                    </view>
                                </view>
                                <text v-else class="quiet">{{
                                    blessingsLoading ? '加载祝福中…' : '暂无宾客发送祝福'
                                }}</text>
                            </template>
                        </view>

                        <!-- 大屏场景速切 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">大屏场景速切</text>
                            </view>
                            <view class="scene-row">
                                <view
                                    v-for="scene in SCENES"
                                    :key="scene.key"
                                    class="scene-pill press-spring"
                                    :class="{ 'is-on': activeSceneKey === scene.key }"
                                    @tap="switchScene(scene.key)"
                                >
                                    <text class="scene-pill__text">{{ scene.label }}</text>
                                </view>
                            </view>
                        </view>

                        <!-- 实时排行榜 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">{{ rankTitle }}</text>
                                <text class="card__sub">{{
                                    isFinishedZeroWinners ? '0 人中奖' : `Top ${displayTop.length || 10}`
                                }}</text>
                            </view>
                            <view v-if="tieBreakNotice" class="tie-notice">
                                <text class="tie-notice__text">{{ tieBreakNotice }}</text>
                            </view>
                            <view v-if="winningTables.length && phase === 'finished'" class="table-win-list">
                                <view v-for="tNo in winningTables" :key="tNo" class="table-win-pill">
                                    <text class="table-win-pill__text t-num">第 {{ tNo }} 桌</text>
                                </view>
                            </view>
                            <view v-else-if="displayTop.length" class="rank-list">
                                <view
                                    v-for="(item, idx) in displayTop"
                                    :key="item.guest_key || item.openid || idx"
                                    class="rank-row"
                                >
                                    <text class="rank-row__no t-num">{{ item.rank || idx + 1 }}</text>
                                    <image
                                        v-if="item.display_avatar"
                                        class="rank-row__avatar"
                                        :src="assetUrl(item.display_avatar)"
                                        mode="aspectFill"
                                    />
                                    <view v-else class="rank-row__avatar rank-row__avatar--fallback">
                                        <text class="rank-row__avatar-t">{{ nicknameInitial(item.display_nickname) }}</text>
                                    </view>
                                    <view class="rank-row__info">
                                        <text class="rank-row__name ellipsis">{{
                                            item.display_nickname || '幸运宾客'
                                        }}</text>
                                        <text v-if="Number(item.is_tie_break_won) === 1" class="rank-row__tie-tag"
                                            >同分抽签胜出</text
                                        >
                                    </view>
                                    <text class="rank-row__score t-num">{{ item.score }}</text>
                                </view>
                            </view>
                            <view v-else-if="isFinishedZeroWinners" class="rank-empty">
                                <text class="rank-empty__title">本轮无人中奖</text>
                            </view>
                            <text v-else class="quiet">暂无榜单数据</text>
                        </view>

                        <!-- 开场检查 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">开赛前自检</text>
                                <view class="mini-btn press-spring" @tap="togglePrecheck">
                                    <text class="mini-btn__text">{{
                                        precheckLoading ? '自检中' : precheckVisible ? '收起' : '开始自检'
                                    }}</text>
                                </view>
                            </view>
                            <template v-if="precheckVisible && precheckData">
                                <view class="precheck-summary" :class="precheckData.ready ? 'is-ok' : 'is-warn'">
                                    <text class="precheck-summary__text">{{
                                        precheckData.ready ? '全部检查通过，可开赛' : '请确认下方提示项'
                                    }}</text>
                                </view>
                                <view class="precheck-list">
                                    <view
                                        v-for="item in precheckData.items"
                                        :key="item.key"
                                        class="precheck-row"
                                    >
                                        <view class="precheck-row__dot" :class="item.ok ? 'is-ok' : 'is-bad'" />
                                        <view class="precheck-row__main">
                                            <text class="precheck-row__label">{{ item.label }}</text>
                                            <text class="precheck-row__detail">{{ item.detail }}</text>
                                        </view>
                                        <text class="precheck-row__state" :class="item.ok ? 'is-ok' : 'is-bad'">{{
                                            item.ok ? '通过' : '异常'
                                        }}</text>
                                    </view>
                                </view>
                            </template>
                            <text v-else class="quiet">开赛前一键检查场次状态与连接</text>
                        </view>
                    </view>

                    <view v-else-if="activeTab === 'program'" class="pane v12-program">
                        <!-- 轮次选择器 -->
                        <view class="card">
                            <view class="sec-head">
                                <view class="mini-btn" @tap="openRoundSheet()"><text class="mini-btn__text">＋ 新建轮次</text></view>
                                <text class="card__sub">共 {{ rounds.length }} 轮</text>
                            </view>
                            <scroll-view class="chips-scroll" scroll-x :show-scrollbar="false">
                                <view class="chips-row">
                                    <view
                                        v-for="round in rounds"
                                        :key="round.id"
                                        class="round-chip"
                                        :class="{ 'is-on': selectedRoundId === round.id }"
                                        @tap="onTapRoundChip(round)"
                                    >
                                        <text class="round-chip__title"
                                            >第{{ round.round_no }}轮 · {{ round.title }}</text
                                        >
                                        <view class="round-chip__sub-row">
                                            <text class="round-chip__game">{{ roundGameLabel(round) }}</text>
                                            <text class="round-chip__status">{{ roundStatusLabel(round.status) }}</text>
                                        </view>
                                    </view>
                                    <view class="round-chip round-chip--add press-spring" @tap="openRoundSheet()">
                                        <text class="round-chip__add">+ 新建轮次</text>
                                    </view>
                                </view>
                            </scroll-view>
                            <view v-if="selectedRound" class="round-bar">
                                <text class="round-bar__spec ellipsis t-num">{{
                                    formatRoundSpecText(selectedRound)
                                }}</text>
                                <view class="round-bar__ops">
                                    <view
                                        v-if="selectedRound.status === 'waiting'"
                                        class="mini-btn press-spring"
                                        @tap="openEditRoundSheet(selectedRound)"
                                    >
                                        <text class="mini-btn__text">编辑</text>
                                    </view>
                                    <view
                                        v-if="selectedRound.status === 'waiting' || selectedRound.status === 'cancelled'"
                                        class="mini-btn mini-btn--danger press-spring"
                                        @tap="confirmDeleteRound(selectedRound)"
                                    >
                                        <text class="mini-btn__text mini-btn__text--danger">删除</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                        <view v-for="item in rounds" :key="item.id" class="card" @tap="onTapRoundChip(item)">
                            <view class="sec-head">
                                <text class="card__title">{{ item.round_no }}　{{ item.title }}</text>
                                <text class="card__sub">{{ item.id === activeRoundId ? '当前大屏' : roundStatusLabel(item.status) }}</text>
                            </view>
                            <text class="quiet">{{ roundGameLabel(item) }}　{{ item.prize_name || '' }}</text>
                        </view>
                        <button class="v12-main" @tap="switchTab('control')">返回现场</button>
                    </view>
                    <view v-else-if="activeTab === 'links'" class="pane">
                        <!-- 总开关 + 模式 -->
                        <view class="card">
                            <view class="switch-row">
                                <view class="switch-row__main">
                                    <text class="card__title">互动总开关</text>
                                    <text class="card__sub">{{ enabled ? '宾客可扫码入场' : '宾客暂不可入场' }}</text>
                                </view>
                                <view class="toggle-hit" @tap="toggleEnabled">
                                    <view class="toggle press-spring" :class="{ 'is-on': enabled }">
                                        <view class="toggle__knob" />
                                    </view>
                                </view>
                            </view>

                            <view class="mode-row">
                                <view class="mode-seg">
                                    <view
                                        class="mode-seg__item"
                                        :class="{ 'is-on': !isRehearsal }"
                                        @tap="switchMode('live')"
                                    >
                                        <text class="mode-seg__text">正式模式</text>
                                    </view>
                                    <view
                                        class="mode-seg__item"
                                        :class="{ 'is-on': isRehearsal }"
                                        @tap="switchMode('rehearsal')"
                                    >
                                        <text class="mode-seg__text">彩排模式</text>
                                    </view>
                                </view>
                                <view
                                    v-if="isRehearsal"
                                    class="ghost-btn press-spring"
                                    @tap="confirmClearRehearsal"
                                >
                                    <text class="ghost-btn__text">清空彩排</text>
                                </view>
                            </view>
                        </view>
                        <!-- 8 位场控码 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">8 位场控码</text>
                                <text class="pad-state" :class="padActive ? 'is-ok' : 'is-bad'">{{ padStatusLabel }}</text>
                            </view>
                            <view v-if="padCode" class="pad-digits">
                                <view
                                    v-for="(ch, idx) in padCode.split('')"
                                    :key="idx"
                                    class="pad-digit"
                                    :class="{ 'is-expired': !padActive }"
                                >
                                    <text class="pad-digit__ch t-num">{{ ch }}</text>
                                </view>
                            </view>
                            <text v-else class="pad-empty">暂无场控码</text>
                            <text v-if="padExpireText" class="pad-expire t-num">有效至 {{ padExpireText }}</text>

                            <view class="btn-row">
                                <view
                                    class="op-btn op-btn--gold press-spring"
                                    :class="{ 'is-disabled': generatingPad }"
                                    @tap="generatePadCode"
                                >
                                    <text class="op-btn__text op-btn__text--dark">{{
                                        generatingPad ? '生成中…' : padCode ? '刷新口令' : '生成口令'
                                    }}</text>
                                </view>
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': !padActive }"
                                    @tap="copyPadCode"
                                >
                                    <text class="op-btn__text">复制口令</text>
                                </view>
                            </view>
                        </view>

                        <!-- 导播主控台 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">导播主控台</text>
                                <text class="card__sub">PC / Pad</text>
                            </view>
                            <view class="link-box">
                                <text class="link-box__url">{{ consoleUrl }}</text>
                            </view>
                            <view class="btn-row">
                                <view class="op-btn press-spring" @tap="copyConsoleLink">
                                    <text class="op-btn__text">复制链接</text>
                                </view>
                                <view
                                    class="op-btn op-btn--gold press-spring"
                                    :class="{ 'is-disabled': !padActive, 'is-highlight': padNeedsGenerate }"
                                    @tap="copyConsoleWithCode"
                                >
                                    <text class="op-btn__text op-btn__text--dark">复制链接+口令</text>
                                </view>
                            </view>
                            <text v-if="!padActive" class="hint">需先生成 8 位场控码</text>
                        </view>

                        <!-- 多屏只读投屏链接 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">多屏只读投屏链接</text>
                                <text class="card__sub">免口令</text>
                            </view>
                            <view v-for="item in slaveLinks" :key="item.key" class="slave-row">
                                <view class="slave-row__main">
                                    <text class="slave-row__label">{{ item.label }}</text>
                                    <text class="slave-row__url ellipsis">{{ item.url || '暂不可用' }}</text>
                                </view>
                                <view
                                    class="mini-btn press-spring"
                                    :class="{ 'is-disabled': !item.url }"
                                    @tap="copySlaveLink(item)"
                                >
                                    <text class="mini-btn__text">复制</text>
                                </view>
                            </view>
                        </view>

                        <!-- 宾客入场分享与小程序码 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">宾客入场分享</text>
                                <text class="card__sub">宾客入口</text>
                            </view>
                            <button
                                class="share-btn"
                                open-type="share"
                                data-share-kind="interact_guest"
                            >
                                <tn-icon name="share" :size="30" />
                                <text class="share-btn__text">转发「婚礼现场互动」小程序卡片</text>
                            </button>

                            <view class="qr-area">
                                <view v-if="qrcodeLoading" class="qr-placeholder">
                                    <text class="qr-placeholder__text">小程序码加载中…</text>
                                </view>
                                <view v-else-if="qrcodeUrl" class="qr-frame" @tap="previewQrcode">
                                    <image
                                        class="qr-img"
                                        :src="qrcodeUrl"
                                        mode="aspectFit"
                                    />
                                </view>
                                <view v-else class="qr-placeholder">
                                    <text class="qr-placeholder__title">小程序码暂不可用</text>
                                    <text class="qr-placeholder__text">{{ qrcodeReason || '重新生成后重试' }}</text>
                                </view>
                            </view>
                            <view class="btn-row">
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': qrcodeLoading }"
                                    @tap="reloadQrcode"
                                >
                                    <text class="op-btn__text">{{ qrcodeLoading ? '生成中…' : '重新生成' }}</text>
                                </view>
                                <view
                                    class="op-btn press-spring"
                                    :class="{ 'is-disabled': !qrcodeUrl }"
                                    @tap="saveQrcode"
                                >
                                    <text class="op-btn__text">保存相册</text>
                                </view>
                            </view>
                        </view>

                        <!-- 房间快捷配置（折叠卡） -->
                        <view class="card">
                            <view class="sec-head">
                                <view class="config-head__main">
                                    <text class="card__title">房间配置</text>
                                    <text class="card__sub ellipsis">{{ configSummaryText }}</text>
                                </view>
                                <view class="mini-btn press-spring" @tap="configExpanded = !configExpanded">
                                    <text class="mini-btn__text">{{ configExpanded ? '收起' : '展开' }}</text>
                                </view>
                            </view>

                            <view v-if="configExpanded" class="config-body">
                                <view class="config-block">
                                    <text class="config-block__label">入场模式</text>
                                    <view class="config-pills">
                                        <view
                                            v-for="mode in INTERACT_JOIN_MODES"
                                            :key="mode.key"
                                            class="config-pill press-spring"
                                            :class="{
                                                'is-on': activeJoinMode === mode.key,
                                                'is-disabled': savingConfig
                                            }"
                                            @tap="saveQuickJoinMode(mode.key)"
                                        >
                                            <text class="config-pill__text">{{ mode.label }}</text>
                                        </view>
                                    </view>
                                </view>

                                <view class="config-block">
                                    <text class="config-block__label">主题皮肤</text>
                                    <view class="theme-grid">
                                        <view
                                            v-for="theme in INTERACT_SKIN_THEMES"
                                            :key="theme.key"
                                            class="theme-pill press-spring"
                                            :class="{
                                                'is-on': activeSkinTheme === theme.key,
                                                'is-disabled': savingConfig
                                            }"
                                            @tap="saveQuickSkinTheme(theme.key)"
                                        >
                                            <view
                                                class="theme-pill__dot"
                                                :style="{ backgroundColor: theme.swatch }"
                                            />
                                            <text class="theme-pill__text">{{ theme.label }}</text>
                                        </view>
                                    </view>
                                </view>

                                <view class="config-block">
                                    <text class="config-block__label">最大参与人数（10–2000）</text>
                                    <view class="verify-row">
                                        <input
                                            v-model="maxPlayersInput"
                                            class="verify-input t-num"
                                            type="number"
                                            maxlength="4"
                                            placeholder="10–2000"
                                            placeholder-class="ph"
                                            confirm-type="done"
                                            @confirm="saveQuickMaxPlayers"
                                        />
                                        <view
                                            class="op-btn op-btn--gold press-spring verify-btn"
                                            :class="{ 'is-disabled': savingConfig }"
                                            @tap="saveQuickMaxPlayers"
                                        >
                                            <text class="op-btn__text op-btn__text--dark">{{
                                                savingConfig ? '保存中' : '保存'
                                            }}</text>
                                        </view>
                                    </view>
                                </view>
                            </view>
                        </view>
                    </view>

                    <!-- Tab 3：中奖核销 -->
                    <view v-else class="pane">
                        <!-- 4 位领奖码快速核销 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">4 位领奖码核销</text>
                                <text class="card__sub">{{ modeLabel }}</text>
                            </view>
                            <view class="verify-row">
                                <input
                                    :value="claimCodeInput"
                                    class="verify-input t-num"
                                    type="number"
                                    maxlength="4"
                                    placeholder="输入 4 位数字领奖码"
                                    placeholder-class="ph"
                                    confirm-type="done"
                                    @input="onClaimCodeInput"
                                    @confirm="verifyClaim()"
                                />
                                <view
                                    class="op-btn op-btn--gold press-spring verify-btn"
                                    :class="{ 'is-disabled': verifying || claimCodeInput.length !== 4 }"
                                    @tap="verifyClaim()"
                                >
                                    <text class="op-btn__text op-btn__text--dark">{{
                                        verifying ? '核销中' : '核销'
                                    }}</text>
                                </view>
                            </view>
                            <view v-if="verifyResult && verifyResult.ok" class="receipt">
                                <view class="receipt__head">
                                    <tn-icon name="success" :size="28" />
                                    <text class="receipt__title">{{ verifyResult.message || '核销成功' }}</text>
                                </view>
                                <text class="receipt__name">{{ verifyResult.guest?.display_nickname || '中奖宾客' }}</text>
                                <text class="receipt__meta"
                                    >{{ verifyResult.round_title || '轮次' }} · {{ verifyResult.prize_name || '奖品' }}</text
                                >
                                <text class="receipt__status">已核销 · 领奖码 {{ verifyResult.record?.claim_code || '' }}</text>
                            </view>
                            <view v-else-if="verifyNotice" class="receipt receipt--warn">
                                <text class="receipt__warn-title">{{ verifyNotice.title }}</text>
                                <text v-if="verifyNotice.detail" class="receipt__meta">{{ verifyNotice.detail }}</text>
                            </view>
                        </view>

                        <!-- 筛选与操作条 -->
                        <view class="card">
                            <scroll-view class="chips-scroll" scroll-x :show-scrollbar="false">
                                <view class="chips-row">
                                    <view
                                        class="filter-chip"
                                        :class="{ 'is-on': filterRoundId === 0 }"
                                        @tap="selectFilterRound(0)"
                                    >
                                        <text class="filter-chip__text">全部轮次</text>
                                    </view>
                                    <view
                                        v-for="round in rounds"
                                        :key="round.id"
                                        class="filter-chip"
                                        :class="{ 'is-on': filterRoundId === round.id }"
                                        @tap="selectFilterRound(round.id)"
                                    >
                                        <text class="filter-chip__text">第{{ round.round_no }}轮 · {{ round.title }}</text>
                                    </view>
                                </view>
                            </scroll-view>

                            <view class="filter-row">
                                <view class="scope-seg">
                                    <view
                                        class="scope-seg__item"
                                        :class="{ 'is-on': onlyWinner }"
                                        @tap="setOnlyWinner(true)"
                                    >
                                        <text class="scope-seg__text">仅中奖</text>
                                    </view>
                                    <view
                                        class="scope-seg__item"
                                        :class="{ 'is-on': !onlyWinner }"
                                        @tap="setOnlyWinner(false)"
                                    >
                                        <text class="scope-seg__text">全部成绩</text>
                                    </view>
                                </view>
                                <view class="filter-ops">
                                    <view class="mini-btn press-spring" @tap="loadRecords(false)">
                                        <text class="mini-btn__text">{{ recordsLoading ? '刷新中' : '刷新' }}</text>
                                    </view>
                                    <view class="mini-btn press-spring" @tap="copyWinnersSummary">
                                        <text class="mini-btn__text">复制名单</text>
                                    </view>
                                </view>
                            </view>
                        </view>

                        <!-- 名单列表 -->
                        <view class="card">
                            <view class="sec-head">
                                <text class="card__title">名单记录</text>
                                <text class="card__sub t-num">共 {{ records.total }} 条</text>
                            </view>
                            <view v-if="records.lists.length" class="record-list">
                                <view
                                    v-for="row in records.lists"
                                    :key="row.id"
                                    class="record-row"
                                >
                                    <view class="record-row__head">
                                        <text class="record-row__rank t-num">#{{ row.raw_rank_no || '-' }}</text>
                                        <image
                                            v-if="row.guest?.display_avatar"
                                            class="record-row__avatar"
                                            :src="assetUrl(row.guest?.display_avatar || '')"
                                            mode="aspectFill"
                                        />
                                        <view v-else class="record-row__avatar record-row__avatar--fallback">
                                            <text class="record-row__avatar-t">{{ nicknameInitial(recordNickname(row)) }}</text>
                                        </view>
                                        <text class="record-row__name ellipsis">{{ recordNickname(row) }}</text>
                                        <text class="record-row__score t-num">{{ recordScoreText(row) }}</text>
                                    </view>
                                    <view class="record-row__meta">
                                        <text class="record-row__game-tag">{{ recordGameLabel(row) }}</text>
                                        <text class="record-row__meta-t ellipsis">{{
                                            row.round_title || roundTitleOf(row.round_id) || '轮次'
                                        }}</text>
                                        <text v-if="recordPrize(row)" class="record-row__meta-t ellipsis"
                                            >奖品 · {{ recordPrize(row) }}</text
                                        >
                                    </view>
                                    <view class="record-row__foot">
                                        <view class="record-row__code-wrap">
                                            <text v-if="row.is_winner === 1 && row.claim_code" class="record-row__code t-num">{{
                                                row.claim_code
                                            }}</text>
                                            <text
                                                class="record-row__tag"
                                                :class="recordStatusClass(row)"
                                                >{{ recordStatusLabel(row) }}</text
                                            >
                                        </view>
                                        <view
                                            v-if="
                                                row.is_winner === 1 &&
                                                row.prize_status !== 1 &&
                                                row.claim_code
                                            "
                                            class="mini-btn mini-btn--gold press-spring"
                                            :class="{ 'is-disabled': Boolean(verifyingRowId) || verifying }"
                                            @tap="confirmVerifyRow(row)"
                                        >
                                            <text class="mini-btn__text mini-btn__text--dark">{{
                                                verifyingRowId === row.id ? '核销中' : '核销'
                                            }}</text>
                                        </view>
                                    </view>
                                </view>

                                <view
                                    v-if="hasMoreRecords"
                                    class="op-btn press-spring load-more-btn"
                                    :class="{ 'is-disabled': recordsLoadingMore }"
                                    @tap="loadRecords(true)"
                                >
                                    <text class="op-btn__text">{{
                                        recordsLoadingMore
                                            ? '加载中…'
                                            : `加载更多（${records.lists.length}/${records.total}）`
                                    }}</text>
                                </view>
                                <text v-else class="list-end t-num">已显示全部 {{ records.total }} 条</text>
                            </view>
                            <text v-else class="quiet">{{
                                recordsLoading ? '名单加载中…' : '暂无记录'
                            }}</text>
                        </view>
                    </view>
                </view>

                <view class="foot-space" />
            </template>
        </view>

        <!-- 新建 / 编辑轮次抽屉 -->
        <view class="scheme-dark">
            <snap-sheet
                v-model="roundSheetVisible"
                :title="roundForm.id > 0 ? '编辑轮次' : '新建轮次'"
                initial-snap="full"
                :enable-full="true"
                :has-foot="true"
            >
                <view class="round-sheet">
                    <view class="field">
                        <text class="field__label">选择互动游戏</text>
                        <view class="game-picker-grid">
                            <view
                                v-for="game in INTERACT_GAME_LIST"
                                :key="game.type"
                                class="game-picker-chip press-spring"
                                :class="{ 'is-on': roundForm.game_type === game.type }"
                                @tap="selectFormGameType(game.type)"
                            >
                                <text class="game-picker-chip__name">{{ game.shortLabel }}</text>
                                <text class="game-picker-chip__tag">{{ game.sceneTag }}</text>
                            </view>
                        </view>
                    </view>
                    <view class="field">
                        <text class="field__label">轮次名称</text>
                        <input
                            v-model="roundForm.title"
                            class="field__input"
                            maxlength="40"
                            cursor-spacing="24"
                            placeholder="如：第一轮 · 热身赛"
                            placeholder-class="ph"
                        />
                    </view>
                    <view v-if="roundForm.game_type !== 'light_together'" class="field">
                        <text class="field__label">奖品名称</text>
                        <input
                            v-model="roundForm.prize_name"
                            class="field__input"
                            maxlength="60"
                            cursor-spacing="24"
                            placeholder="如：伴手礼一份"
                            placeholder-class="ph"
                        />
                    </view>

                    <!-- 星河抽奖专属参数 -->
                    <template v-if="roundForm.game_type === 'lucky_draw'">
                        <view class="field">
                            <text class="field__label">抽奖模式</text>
                            <view class="mode-seg">
                                <view
                                    v-for="m in LUCKY_DRAW_MODES"
                                    :key="m.key"
                                    class="mode-seg__item press-spring"
                                    :class="{ 'is-on': roundForm.draw_mode === m.key }"
                                    @tap="roundForm.draw_mode = m.key"
                                >
                                    <text class="mode-seg__text">{{ m.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field-row">
                            <view class="field field--half">
                                <text class="field__label">{{
                                    roundForm.draw_mode === 'table_no' ? '抽取桌数（1–20）' : '中奖名额（1–20）'
                                }}</text>
                                <input
                                    v-model="roundForm.winner_limit"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="3"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view v-if="roundForm.draw_mode === 'table_no'" class="field field--half">
                                <text class="field__label">宴席总桌数（2–200）</text>
                                <input
                                    v-model="roundForm.table_count"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="3"
                                    cursor-spacing="24"
                                    placeholder="30"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view v-else-if="roundForm.draw_mode === 'blind_box'" class="field field--half">
                                <text class="field__label">盲盒数量（3–16）</text>
                                <input
                                    v-model="roundForm.box_count"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="9"
                                    placeholder-class="ph"
                                />
                            </view>
                        </view>
                        <view v-if="roundForm.draw_mode === 'table_no'" class="field">
                            <text class="field__label">排除桌号（可选，逗号分隔如 4,14）</text>
                            <input
                                v-model="roundForm.exclude_table_nos"
                                class="field__input t-num"
                                maxlength="60"
                                cursor-spacing="24"
                                placeholder="留空表示全部桌号参与"
                                placeholder-class="ph"
                            />
                        </view>
                    </template>

                    <!-- 红包雨 / 喜糖雨专属参数 -->
                    <template v-else-if="roundForm.game_type === 'red_packet_rain'">
                        <view class="field">
                            <text class="field__label">掉落主题</text>
                            <view class="mode-seg">
                                <view
                                    v-for="t in RED_PACKET_RAIN_THEMES"
                                    :key="t.key"
                                    class="mode-seg__item press-spring"
                                    :class="{ 'is-on': roundForm.rain_theme === t.key }"
                                    @tap="roundForm.rain_theme = t.key"
                                >
                                    <text class="mode-seg__text">{{ t.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field-row">
                            <view class="field field--half">
                                <text class="field__label">时长（10–120 秒）</text>
                                <input
                                    v-model="roundForm.duration_sec"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="3"
                                    cursor-spacing="24"
                                    placeholder="30"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view class="field field--half">
                                <text class="field__label">中奖名额（1–20）</text>
                                <input
                                    v-model="roundForm.winner_limit"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="6"
                                    placeholder-class="ph"
                                />
                            </view>
                        </view>
                        <view class="field">
                            <text class="field__label">双倍起始连击数（3–20）</text>
                            <input
                                v-model="roundForm.combo_threshold"
                                class="field__input t-num"
                                type="number"
                                maxlength="2"
                                cursor-spacing="24"
                                placeholder="8"
                                placeholder-class="ph"
                            />
                        </view>
                        <view class="sheet-switch">
                            <text class="field__label">酸柠檬 · 中断连击</text>
                            <view class="toggle-hit" @tap="roundForm.enable_bomb = !roundForm.enable_bomb">
                                <view class="toggle press-spring" :class="{ 'is-on': roundForm.enable_bomb }">
                                    <view class="toggle__knob" />
                                </view>
                            </view>
                        </view>
                    </template>

                    <!-- 13.14秒心动卡点专属参数 -->
                    <template v-else-if="roundForm.game_type === 'heartbeat_stop'">
                        <view class="field">
                            <text class="field__label">快捷目标秒数</text>
                            <view class="mode-seg">
                                <view
                                    v-for="preset in HEARTBEAT_TARGET_PRESETS"
                                    :key="preset.sec"
                                    class="mode-seg__item press-spring"
                                    :class="{ 'is-on': roundForm.target_sec === preset.sec }"
                                    @tap="selectHeartbeatPreset(preset.sec)"
                                >
                                    <text class="mode-seg__text t-num">{{ preset.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field-row">
                            <view class="field field--half">
                                <text class="field__label">目标秒数（3.00–60.00）</text>
                                <input
                                    v-model="roundForm.target_sec"
                                    class="field__input t-num"
                                    type="digit"
                                    maxlength="6"
                                    cursor-spacing="24"
                                    placeholder="13.14"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view class="field field--half">
                                <text class="field__label">中奖名额（1–20）</text>
                                <input
                                    v-model="roundForm.winner_limit"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="5"
                                    placeholder-class="ph"
                                />
                            </view>
                        </view>
                        <view class="field">
                            <text class="field__label">开场显示计时的秒数</text>
                            <input v-model="roundForm.blind_after_sec" class="field__input t-num" type="digit"
                                maxlength="6" cursor-spacing="24" placeholder="3" placeholder-class="ph" />
                        </view>
                        <text v-if="heartbeatTimingSummary" class="field__hint">{{
                            heartbeatTimingSummary
                        }}</text>
                    </template>

                    <!-- 全场猜拳专属参数 -->
                    <template v-else-if="roundForm.game_type === 'rps_knockout'">
                        <view class="field">
                            <text class="field__label">新人出拳</text>
                            <view class="mode-seg">
                                <view class="mode-seg__item" :class="{ 'is-on': roundForm.host_mode === 'manual' }" @tap="roundForm.host_mode = 'manual'">主持人代出</view>
                                <view class="mode-seg__item" :class="{ 'is-on': roundForm.host_mode === 'auto_random' }" @tap="roundForm.host_mode = 'auto_random'">到时随机</view>
                            </view>
                            <text class="field__label">晋级规则</text>
                            <view class="mode-seg">
                                <view
                                    v-for="rule in RPS_ADVANCE_RULES"
                                    :key="rule.key"
                                    class="mode-seg__item press-spring"
                                    :class="{ 'is-on': roundForm.advance_rule === rule.key }"
                                    @tap="roundForm.advance_rule = rule.key"
                                >
                                    <text class="mode-seg__text">{{ rule.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field-row">
                            <view class="field field--half">
                                <text class="field__label">每局秒数（5–15）</text>
                                <input
                                    v-model="roundForm.choice_sec"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="8"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view class="field field--half">
                                <text class="field__label">最大局数（2–15）</text>
                                <input
                                    v-model="roundForm.max_sub_rounds"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="8"
                                    placeholder-class="ph"
                                />
                            </view>
                        </view>
                        <view class="field">
                            <text class="field__label">中奖名额（1–20）</text>
                            <input
                                v-model="roundForm.winner_limit"
                                class="field__input t-num"
                                type="number"
                                maxlength="2"
                                cursor-spacing="24"
                                placeholder="3"
                                placeholder-class="ph"
                            />
                        </view>
                    </template>

                    <!-- 浪漫祝福弹幕墙专属参数 -->
                    <template v-else-if="roundForm.game_type === 'blessing_wall'">
                        <view class="field">
                            <text class="field__label">大屏展示模式</text>
                            <view class="mode-seg">
                                <view
                                    v-for="dm in BLESSING_DISPLAY_MODES"
                                    :key="dm.key"
                                    class="mode-seg__item press-spring"
                                    :class="{ 'is-on': roundForm.display_mode === dm.key }"
                                    @tap="roundForm.display_mode = dm.key"
                                >
                                    <text class="mode-seg__text">{{ dm.label }}</text>
                                </view>
                            </view>
                        </view>
                        <view class="field-row">
                            <view class="field field--half">
                                <text class="field__label">发言冷却（2–30 秒）</text>
                                <input
                                    v-model="roundForm.cooldown_sec"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="5"
                                    placeholder-class="ph"
                                />
                            </view>
                            <view class="field field--half">
                                <text class="field__label">抓锦鲤名额（1–20）</text>
                                <input
                                    v-model="roundForm.winner_limit"
                                    class="field__input t-num"
                                    type="number"
                                    maxlength="2"
                                    cursor-spacing="24"
                                    placeholder="3"
                                    placeholder-class="ph"
                                />
                            </view>
                        </view>
                    </template>

                    <text v-else-if="roundForm.game_type === 'light_together'" class="quiet">每人一束光，八成报名宾客送光后提示揭晓。无需奖品。</text>
                    <view v-else class="field-row">
                        <view v-if="!roundFormGameMeta.isUntimed" class="field field--half">
                            <text class="field__label"
                                >时长（{{ roundFormGameMeta.minDurationSec }}–{{
                                    roundFormGameMeta.maxDurationSec
                                }}
                                秒）</text
                            >
                            <input
                                v-model="roundForm.duration_sec"
                                class="field__input t-num"
                                type="number"
                                maxlength="3"
                                cursor-spacing="24"
                                :placeholder="String(roundFormGameMeta.defaultDurationSec || 30)"
                                placeholder-class="ph"
                            />
                        </view>
                        <view class="field field--half">
                            <text class="field__label">中奖名额（1–20）</text>
                            <input
                                v-model="roundForm.winner_limit"
                                class="field__input t-num"
                                type="number"
                                maxlength="2"
                                cursor-spacing="24"
                                placeholder="6"
                                placeholder-class="ph"
                            />
                        </view>
                    </view>

                    <view
                        v-if="roundForm.game_type !== 'light_together' && !(roundForm.game_type === 'lucky_draw' && roundForm.draw_mode === 'table_no')"
                        class="sheet-switch"
                    >
                        <text class="field__label">允许重复中奖</text>
                        <view class="toggle-hit" @tap="toggleRepeatWinner">
                            <view
                                class="toggle press-spring"
                                :class="{ 'is-on': roundForm.allow_repeat_winner === 1 }"
                            >
                                <view class="toggle__knob" />
                            </view>
                        </view>
                    </view>
                </view>
                <template #foot>
                    <view class="sheet-foot">
                        <view
                            v-if="roundForm.id > 0"
                            class="op-btn op-btn--danger press-spring sheet-foot__del"
                            :class="{ 'is-disabled': savingRound || Boolean(busyAction) }"
                            @tap="deleteEditingRound"
                        >
                            <text class="op-btn__text op-btn__text--danger">删除</text>
                        </view>
                        <view
                            class="op-btn op-btn--gold press-spring sheet-foot__submit"
                            :class="{ 'is-disabled': savingRound }"
                            @tap="submitRound"
                        >
                            <text class="op-btn__text op-btn__text--dark">{{
                                savingRound
                                    ? roundForm.id > 0
                                        ? '保存中…'
                                        : '创建中…'
                                    : roundForm.id > 0
                                      ? '保存修改'
                                      : '创建轮次'
                            }}</text>
                        </view>
                    </view>
                </template>
            </snap-sheet>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { onHide, onLoad, onShareAppMessage, onShow, onUnload } from '@dcloudio/uni-app'
import { formatDate } from '@shared/utils/format'
import appConfig from '@/config'
import { useAppStore } from '@/stores/app'
import { toast } from '@/composables/useToast'
import { getNavBarHeight } from '@/platform/device'
import { haptic } from '@/utils/haptics'
import { generateWeddingPadCode } from '@/api/wedding-live'
import {
    INTERACT_GAME_LIST,
    getDefaultInteractGameConfig,
    getInteractGameMeta,
    interactStaffBlessings,
    interactStaffBoot,
    interactStaffClearRehearsal,
    interactStaffControl,
    interactStaffDeleteRound,
    interactStaffPrecheck,
    interactStaffQrcode,
    interactStaffRecords,
    interactStaffSaveConfig,
    interactStaffSaveRound,
    interactStaffSettle,
    interactStaffState,
    interactStaffSwitchMode,
    interactStaffVerifyPrize,
    normalizeInteractGameType
} from '@/api/wedding-interact'
import type {
    BlessingDisplayMode,
    InteractBlessingItemDto,
    InteractConfigDto,
    InteractGameType,
    InteractJoinMode,
    InteractPrecheckResult,
    InteractQrcodeResult,
    InteractRecordItemDto,
    InteractRecordsResult,
    InteractRoundDto,
    InteractSkinTheme,
    InteractStaffBootResult,
    InteractStaffStateResult,
    InteractTopItemDto,
    InteractVerifyPrizeResult,
    LuckyDrawMode,
    RedPacketRainTheme,
    RpsAdvanceRule,
    RpsMove
} from '@/api/wedding-interact'
import { useKeepScreenOn } from '../../composables/useKeepScreenOn'
import { useShakeSocket } from '../../composables/useShakeSocket'
import type { ShakeRoomFrame } from '../../composables/useShakeSocket'
import {
    BLESSING_DISPLAY_MODES,
    buildConsoleShareText,
    buildWinnersSummaryText,
    computeConsolePhaseClock,
    computeHeartbeatTiming,
    consolePhaseLabel,
    consoleRoundStatusLabel,
    formatGameScoreText,
    formatRoundSpecText,
    HEARTBEAT_TARGET_PRESETS,
    INTERACT_JOIN_MODES,
    INTERACT_SKIN_THEMES,
    joinModeLabel,
    LUCKY_DRAW_MODES,
    luckyDrawModeLabel,
    nextPollBackoffDelay,
    parseRoundGameConfig,
    POLL_PAUSE_FAIL_THRESHOLD,
    RED_PACKET_RAIN_THEMES,
    resolveInteractPublicUrl,
    resolveInteractScreenUrl,
    RPS_ADVANCE_RULES,
    sanitizeClaimCode,
    shouldAcceptStateUpdate,
    skinThemeLabel,
    validateRoundForm,
    verifierTypeLabel
} from './interact-console-helpers'

import HostCue from './HostCue.vue'
type ConsoleTab = 'control' | 'program' | 'links' | 'winners'

interface DisplayTopItem extends InteractTopItemDto {
    is_tie_break_won?: number
}

interface CachedGuestProfile {
    display_nickname?: string
    display_avatar?: string
}

const RECORDS_PAGE_LIMIT = 20
const RECENT_STATE_DEDUPE_MS = 800
const HIDE_DISCONNECT_GRACE_MS = 5000
const HIDE_SUPPRESSED_GRACE_MS = 15000

const BLOCK_START_PHASES = [
    'initializing',
    'preparing',
    'countdown',
    'running',
    'draining',
    'settling',
    'locked'
]
const CANCEL_COUNTDOWN_PHASES = ['preparing', 'countdown']
const CANCEL_ROUND_PHASES = ['preparing', 'countdown', 'running', 'draining', 'settling', 'locked']
const SETTLE_PHASES = ['settling', 'locked']

const TABS: Array<{ key: ConsoleTab; label: string }> = [
    { key: 'control', label: '现场' },
    { key: 'program', label: '节目单' },
    { key: 'winners', label: '领奖' },
    { key: 'links', label: '设置' }
]

const SCENES: Array<{ key: 'welcome' | 'waiting' | 'race' | 'result'; label: string }> = [
    { key: 'welcome', label: '迎宾扫码' },
    { key: 'waiting', label: '准备入场' },
    { key: 'race', label: '实时排行' },
    { key: 'result', label: '中奖榜单' }
]

const RPS_HOST_MOVE_BUTTONS: ReadonlyArray<{
    key: RpsMove | 'random'
    icon: string
    label: string
}> = [
    { key: 'rock', icon: '⬡', label: '石头' },
    { key: 'scissors', icon: '✂︎', label: '剪刀' },
    { key: 'paper', icon: '▤', label: '布' },
    { key: 'random', icon: '◇', label: '随机' }
]

const CONTROL_OK_TEXT: Record<string, string> = {
    start: '本轮已开始',
    cancel_countdown: '已取消倒计时',
    early_stop: '已提前结束本轮',
    settle: '已触发结算',
    cancel: '本轮已作废',
    switch_scene: '大屏场景已切换',
    switch_round: '已切换当前轮次',
    draw_start: '星河滚屏已开始',
    draw_pick: '已锁定开奖结果',
    draw_open_box: '已翻开盲盒',
    rps_start: '猜拳已开启',
    rps_next_sub: '下一小局已开启',
    rps_host_move: '新人已出招开牌',
    blessing_hide: '祝福已撤回',
    blessing_draw_winners: '已抽取弹幕锦鲤'
}

const CONTROL_ERROR_TEXT: Record<string, string> = {
    REV_CONFLICT: '现场状态已变化，已刷新，请重新操作',
    CONTROL_BUSY: '操作太频繁，请稍后再试',
    DRAW_PICK_BUSY: '正在开奖中，请稍候',
    RPS_MOVE_BUSY: '正在开牌结算，请稍候',
    STILL_CHOOSING: '盲选倒计时尚未结束，请等待倒计时完成',
    AWAITING_HOST_MOVE: '盲选已截止，请点击出拳开牌',
    STALE_INSTANCE: '小局状态已更新，请稍后重试',
    BLESSING_DRAW_BUSY: '正在抽取锦鲤，请稍候',
    ROUND_NOT_ACTIVE: '当前没有进行中的轮次',
    NOT_RUNNING: '当前不在摇动阶段',
    ALREADY_FINISHED: '本轮已结算',
    ROUND_CANCELLED: '本轮已作废',
    SETTLE_WINDOW_NOT_REACHED: '倒计时尚未结束，暂不能结算',
    SETTLE_IN_PROGRESS: '正在结算中，请稍候',
    EMPTY_CLAIM_CODE: '请输入 4 位数字领奖码',
    ALREADY_VERIFIED: '该领奖码已核销，请勿重复发奖',
    CLAIM_CODE_NOT_FOUND: '领奖码不存在或已失效',
    VERIFY_FAILED: '核销失败，请重试',
    NO_PARTICIPANTS: '至少需要 1 位宾客报名本轮',
    WAITING_ROSTER_INCOMPLETE: '等待厅名单已重置，请提醒宾客重新扫码入场后再开赛'
}

const navPx = getNavBarHeight()
const screenKeep = useKeepScreenOn()
const appStore = useAppStore()

const orderId = ref(0)
const activeTab = ref<ConsoleTab>('control')
const loading = ref(true)
const loadError = ref('')
const boot = ref<InteractStaffBootResult | null>(null)
const pageVisible = ref(true)

// 实时状态
const phase = ref('waiting')
const stateRev = ref(0)
const activeRoundId = ref(0)
const stateMeta = ref<Record<string, any> | null>(null)
const gameState = ref<Record<string, any> | null>(null)
const topRaw = ref<DisplayTopItem[]>([])
const joinedCount = ref(0)
const onlineGuests = ref(0)
const finalSnapshot = ref<any>(null)
const serverOffsetMs = ref(0)
const nowMs = ref(Date.now())
const lastHttpStateAt = ref(0)
const stateRefreshBusy = ref(false)
const pollingActive = ref(false)
const lastPollFailed = ref(false)
const pollFailCount = ref(0)
const pollPaused = ref(false)

const guestProfileCache = new Map<string, CachedGuestProfile>()

let tickTimer: ReturnType<typeof setInterval> | null = null
let pollTimer: ReturnType<typeof setTimeout> | null = null
let hideDisconnectTimer: ReturnType<typeof setTimeout> | null = null
let suppressNextHideDisconnect = false
let bootReloadBusy = false
let recordsSeq = 0
let firstShow = true

const busyAction = ref('')
const switchingMode = ref(false)
const savingRound = ref(false)
const roundSheetVisible = ref(false)
const roundForm = ref({
    id: 0,
    title: '',
    prize_name: '',
    game_type: 'shake' as InteractGameType,
    duration_sec: '30',
    winner_limit: '6',
    allow_repeat_winner: 0 as 0 | 1,
    draw_mode: 'avatar_galaxy' as LuckyDrawMode,
    table_count: '30',
    exclude_table_nos: '',
    box_count: '9',
    rain_theme: 'red_packet' as RedPacketRainTheme,
    enable_bomb: true,
    combo_threshold: '8',
    target_sec: '13.14',
    blind_after_sec: '3',
    host_mode: 'manual',
    choice_sec: '8',
    advance_rule: 'win_or_draw' as RpsAdvanceRule,
    max_sub_rounds: '8',
    display_mode: 'mixed' as BlessingDisplayMode,
    allow_photo: true,
    cooldown_sec: '5'
})
const roundFormGameMeta = computed(() => getInteractGameMeta(roundForm.value.game_type))
const heartbeatTimingSummary = computed(() => {
    const t = computeHeartbeatTiming(roundForm.value.target_sec)
    if (!t) return '请输入 3.00 至 60.00 秒之间的目标时长'
    const seconds = Number(roundForm.value.blind_after_sec)
    if (seconds < 1 || seconds > t.target_ms / 1000 - 1) return '显示时长至少 1 秒，并为盲数留出至少 1 秒'
    return `前 ${seconds} 秒显示计时，随后进入盲数 · 共 ${t.duration_sec} 秒`
})

// 祝福弹幕实时管控状态
const blessingsExpanded = ref(true)
const blessingsLoading = ref(false)
const blessingTotal = ref(0)
const blessingsList = ref<InteractBlessingItemDto[]>([])
const hidingBlessingId = ref(0)

const selectedRoundId = ref(0)
const precheckVisible = ref(false)
const precheckLoading = ref(false)
const precheckData = ref<InteractPrecheckResult | null>(null)

// 投屏链接 & 快捷配置
const padCodeOverride = ref('')
const padExpireOverride = ref(0)
const generatingPad = ref(false)
const padNeedsGenerate = ref(false)
const qrcode = ref<InteractQrcodeResult | null>(null)
const qrcodeLoading = ref(false)
const qrcodeLoaded = ref(false)
const configExpanded = ref(false)
const savingConfig = ref(false)
const maxPlayersInput = ref('300')

// 中奖核销
const records = ref<InteractRecordsResult>({
    total: 0,
    page: 1,
    limit: RECORDS_PAGE_LIMIT,
    lists: []
})
const recordsPage = ref(1)
const recordsLoading = ref(false)
const recordsLoadingMore = ref(false)
const filterRoundId = ref(0)
const onlyWinner = ref(true)
const claimCodeInput = ref('')
const verifyResult = ref<InteractVerifyPrizeResult | null>(null)
const verifyNotice = ref<{ title: string; detail: string } | null>(null)
const verifying = ref(false)
const verifyingRowId = ref(0)

const socket = useShakeSocket({
    onFrame: (frame) => handleWsFrame(frame),
    onOpen: () => {
        stopPolling()
        pollFailCount.value = 0
        pollPaused.value = false
        lastPollFailed.value = false
    },
    onClose: () => {
        if (!pageVisible.value || !boot.value) return
        startPolling()
    },
    onAuthExpired: async () => {
        if (!orderId.value) return null
        try {
            const data = await interactStaffBoot({ order_id: orderId.value })
            const nextTicket = String(data?.screen_ws_ticket || '').trim()
            if (boot.value && nextTicket) {
                boot.value = { ...boot.value, screen_ws_ticket: nextTicket }
            }
            return nextTicket || null
        } catch {
            return null
        }
    }
})

const config = computed<InteractConfigDto | null>(() => boot.value?.config || null)
const summary = computed(() => boot.value?.workspace_summary || null)
const enabled = computed(() => Number(config.value?.enabled || 0) === 1)
const isRehearsal = computed(() => String(config.value?.current_mode || 'live') === 'rehearsal')
const modeLabel = computed(() => (isRehearsal.value ? '彩排模式' : '正式模式'))

const activeJoinMode = computed<InteractJoinMode>(() =>
    String(config.value?.join_mode || '') === 'quick_join' ? 'quick_join' : 'profile_first'
)
const activeSkinTheme = computed<InteractSkinTheme>(() => {
    const raw = String(config.value?.skin_theme || 'red_gold')
    return INTERACT_SKIN_THEMES.some((item) => item.key === raw)
        ? (raw as InteractSkinTheme)
        : 'red_gold'
})
const configSummaryText = computed(
    () =>
        `${skinThemeLabel(activeSkinTheme.value)} · ${joinModeLabel(activeJoinMode.value)} · ${Number(config.value?.max_players || 300)}人`
)

const coupleNames = computed(() => {
    const names = [summary.value?.groom_name, summary.value?.bride_name]
        .map((n) => String(n || '').trim())
        .filter(Boolean)
    return names.join(' & ') || summary.value?.order_sn || '婚礼现场'
})
const serviceDate = computed(() => String(summary.value?.service_date || ''))
const serviceVenue = computed(() => String(summary.value?.service_address || ''))

const rounds = computed<InteractRoundDto[]>(() => {
    const list = isRehearsal.value ? boot.value?.rehearsal_rounds : boot.value?.live_rounds
    return Array.isArray(list) ? list : []
})
const roundMap = computed<Record<number, InteractRoundDto>>(() => {
    const map: Record<number, InteractRoundDto> = {}
    const all = [...(boot.value?.live_rounds || []), ...(boot.value?.rehearsal_rounds || [])]
    for (const r of all) map[Number(r.id)] = r
    return map
})
const selectedRound = computed<InteractRoundDto | null>(
    () => rounds.value.find((r) => Number(r.id) === selectedRoundId.value) || null
)
const currentStageRound = computed<InteractRoundDto | null>(
    () => roundMap.value[activeRoundId.value] || selectedRound.value
)

const activeStageGameType = computed<InteractGameType>(() =>
    normalizeInteractGameType(stateMeta.value?.game_type || currentStageRound.value?.game_type)
)
const activeStageGameMeta = computed(() => getInteractGameMeta(activeStageGameType.value))

const controlTargetRound = computed<InteractRoundDto | null>(() =>
    BLOCK_START_PHASES.includes(phase.value)
        ? currentStageRound.value
        : selectedRound.value || currentStageRound.value
)
const controlGameType = computed<InteractGameType>(() =>
    normalizeInteractGameType(controlTargetRound.value?.game_type || stateMeta.value?.game_type)
)
const controlGameConfig = computed<Record<string, any>>(() => {
    const round = controlTargetRound.value
    if (round) return parseRoundGameConfig(round)
    const metaCfg =
        stateMeta.value?.game_config && typeof stateMeta.value.game_config === 'object'
            ? (stateMeta.value.game_config as Record<string, any>)
            : {}
    return { ...getDefaultInteractGameConfig(controlGameType.value), ...metaCfg }
})
const isLuckyDrawControl = computed(() => controlGameType.value === 'lucky_draw')
const isRpsControl = computed(() => controlGameType.value === 'rps_knockout')
const isBlessingWallControl = computed(() => controlGameType.value === 'blessing_wall')

const rpsSubRoundNo = computed(() => Number(gameState.value?.sub_round_no || 0))
const rpsSubPhase = computed(() => String(gameState.value?.sub_phase || 'waiting'))
const rpsSurvivorCount = computed(() => Number(gameState.value?.survivor_count || 0))
const rpsChoiceCount = computed(() => Number(gameState.value?.choice_count || 0))
const rpsChoiceEndMs = computed(() => Number(gameState.value?.choice_end_ms || 0))
const rpsPendingHostMove = ref<string>('')
const rpsChoiceRemainingSec = computed(() => {
    if (rpsSubPhase.value !== 'choosing' || rpsChoiceEndMs.value <= 0) return 0
    const rem = rpsChoiceEndMs.value - nowMs.value
    return rem > 0 ? Math.ceil(rem / 1000) : 0
})
const rpsHostMoveLocked = computed(
    () => Boolean(gameState.value?.host_move_locked) || Boolean(rpsPendingHostMove.value)
)
function rpsMoveLabel(move: string): string {
    const m = String(move || '').toLowerCase()
    if (m === 'rock') return '石头'
    if (m === 'scissors') return '剪刀'
    if (m === 'paper') return '布'
    if (m === 'random') return '随机出拳'
    return ''
}
const rpsSubPhaseLabel = computed(() => {
    const sp = rpsSubPhase.value
    if (phase.value === 'finished' || sp === 'finished') return '已决出王者'
    if (sp === 'choosing') {
        if (rpsChoiceEndMs.value > 0 && rpsChoiceRemainingSec.value <= 0) {
            return rpsHostMoveLocked.value ? '自动开牌中' : '待新人出招'
        }
        return rpsHostMoveLocked.value ? '已暗锁·盲选中' : '宾客盲选中'
    }
    if (sp === 'awaiting_host') return '待新人出招'
    if (sp === 'revealing') return '本局已揭晓'
    return '待开启猜拳'
})
const rpsMoveHintText = computed(() => {
    if (autoRps.value) return '倒计时结束后自动随机出拳'
    if (rpsSubPhase.value === 'choosing' && rpsChoiceRemainingSec.value > 0) {
        if (rpsPendingHostMove.value) {
            return `已暗锁「${rpsMoveLabel(rpsPendingHostMove.value)}」· ${rpsChoiceRemainingSec.value}s 后自动开牌（可改选）`
        }
        if (rpsHostMoveLocked.value) {
            return `新人已暗锁出招 · ${rpsChoiceRemainingSec.value}s 后自动开牌`
        }
        return `盲选倒计时 ${rpsChoiceRemainingSec.value}s · 可提前暗锁，时间到自动开牌`
    }
    if (canRpsHostMove.value) return '盲选已截止 · 点击立即代新人出拳开牌'
    return '代新人出拳'
})
watch(
    () => [activeRoundId.value, rpsSubRoundNo.value, rpsSubPhase.value],
    ([, , sp]) => {
        if (sp !== 'choosing') {
            rpsPendingHostMove.value = ''
        }
    }
)
const rpsStageSubSummary = computed(() =>
    rpsSubRoundNo.value > 0
        ? `第${rpsSubRoundNo.value}局 · 幸存${rpsSurvivorCount.value}人`
        : '准备开启猜拳'
)
const canRpsStart = computed(
    () =>
        enabled.value &&
        isRpsControl.value &&
        Boolean(controlTargetRound.value) &&
        controlTargetRound.value?.status === 'waiting' &&
        !BLOCK_START_PHASES.includes(phase.value)
)
const canRpsNextSub = computed(
    () =>
        enabled.value &&
        isRpsControl.value &&
        phase.value === 'running' &&
        rpsSubPhase.value === 'revealing'
)
const canRpsHostMove = computed(
    () =>
        enabled.value &&
        isRpsControl.value &&
        phase.value === 'running' &&
        (rpsSubPhase.value === 'choosing' || rpsSubPhase.value === 'awaiting_host')
)
const canBlessingStart = computed(
    () =>
        enabled.value &&
        isBlessingWallControl.value &&
        controlTargetRound.value?.status === 'waiting' &&
        !BLOCK_START_PHASES.includes(phase.value)
)
const canBlessingDraw = computed(
    () =>
        enabled.value &&
        isBlessingWallControl.value &&
        Boolean(controlTargetRound.value) &&
        controlTargetRound.value?.status !== 'finished' &&
        controlTargetRound.value?.status !== 'cancelled' &&
        phase.value !== 'finished'
)

watch(
    () => [isBlessingWallControl.value, Number(controlTargetRound.value?.id || 0), isRehearsal.value],
    ([isWall, rid]) => {
        if (isWall && Number(rid) > 0 && orderId.value > 0) {
            void loadBlessings()
        }
    }
)
const controlDrawMode = computed<LuckyDrawMode>(() => {
    const raw = String(gameState.value?.draw_mode || controlGameConfig.value?.draw_mode || 'avatar_galaxy')
    return raw === 'table_no' || raw === 'blind_box' ? raw : 'avatar_galaxy'
})
const controlBoxCount = computed(() =>
    Math.max(3, Math.min(16, Number(gameState.value?.box_count || controlGameConfig.value?.box_count || 9)))
)
const openedBoxes = computed<number[]>(() => {
    const raw = Array.isArray(gameState.value?.opened_boxes)
        ? gameState.value!.opened_boxes
        : Array.isArray(finalSnapshot.value?.opened_boxes)
          ? finalSnapshot.value.opened_boxes
          : []
    return raw.map((n: unknown) => Number(n)).filter((n: number) => Number.isInteger(n) && n >= 0)
})
const nextUnopenedBoxIndex = computed(() => {
    const openedSet = new Set(openedBoxes.value)
    for (let i = 0; i < controlBoxCount.value; i += 1) {
        if (!openedSet.has(i)) return i
    }
    return -1
})
const isDrawRolling = computed(() => phase.value === 'running' || Boolean(gameState.value?.rolling))
const canDrawStart = computed(
    () =>
        enabled.value &&
        isLuckyDrawControl.value &&
        Boolean(controlTargetRound.value) &&
        controlTargetRound.value?.status === 'waiting' && !isDrawRolling.value
)
const canDrawPick = computed(
    () =>
        enabled.value &&
        isLuckyDrawControl.value &&
        Boolean(controlTargetRound.value) &&
        Number(controlTargetRound.value?.id) === activeRoundId.value &&
        phase.value === 'running' && Number(gameState.value?.candidate_count ?? 1) > 0
)
const canOpenNextBox = computed(
    () =>
        enabled.value &&
        isLuckyDrawControl.value &&
        controlDrawMode.value === 'blind_box' &&
        phase.value === 'finished' &&
        nextUnopenedBoxIndex.value >= 0
)
const winningTables = computed<number[]>(() => {
    const list = Array.isArray(finalSnapshot.value?.winning_tables)
        ? finalSnapshot.value.winning_tables
        : Array.isArray(gameState.value?.winning_tables)
          ? gameState.value!.winning_tables
          : []
    return list.map((n: unknown) => Number(n)).filter((n: number) => Number.isInteger(n) && n > 0)
})

const phaseLabel = computed(() => consolePhaseLabel(phase.value, activeStageGameType.value))
const clock = computed(() =>
    activeStageGameMeta.value.isUntimed
        ? { label: '', seconds: 0, valueText: '' }
        : computeConsolePhaseClock(phase.value, stateMeta.value, nowMs.value)
)

const activeSceneKey = computed(() => {
    const raw = String(
        isRehearsal.value ? config.value?.rehearsal_screen_scene : config.value?.live_screen_scene
    )
    return SCENES.some((s) => s.key === raw) ? raw : 'welcome'
})

const isFinishedZeroWinners = computed(
    () =>
        phase.value === 'finished' &&
        winningTables.value.length === 0 &&
        finalSnapshot.value != null &&
        Array.isArray(finalSnapshot.value.winners) &&
        finalSnapshot.value.winners.length === 0
)

const tieBreakNotice = computed(() => {
    if (phase.value !== 'finished') return ''
    const tb = finalSnapshot.value?.tie_break
    if (!tb || !tb.triggered) return ''
    const tied = Number(tb.tied_count || 0)
    const selected = Number(tb.selected_count || 0)
    if (tied > 0 && selected > 0) {
        return `本轮触发同分抽签：从 ${tied} 位同分宾客中随机抽选 ${selected} 位胜出`
    }
    return '本轮出现同分，已通过随机抽签决定胜出名单'
})

const displayTop = computed<DisplayTopItem[]>(() => {
    if (
        phase.value === 'finished' &&
        finalSnapshot.value != null &&
        Array.isArray(finalSnapshot.value.winners)
    ) {
        return finalSnapshot.value.winners.map((w: any, idx: number) =>
            enrichTopItem({
                guest_key: String(w?.guest_key || w?.openid || ''),
                openid: String(w?.openid || ''),
                score: Number(w?.score ?? w?.final_count ?? 0),
                rank: Number(w?.winner_rank_no || w?.raw_rank_no || w?.rank || idx + 1),
                display_nickname: String(w?.display_nickname || ''),
                display_avatar: String(w?.display_avatar || ''),
                is_tie_break_won: Number(w?.is_tie_break_won || 0)
            })
        )
    }
    return topRaw.value
})
const rankTitle = computed(() => (phase.value === 'finished' ? '最终榜单' : '实时排行榜'))

const canStart = computed(
    () =>
        enabled.value &&
        selectedRound.value?.status === 'waiting' &&
        !BLOCK_START_PHASES.includes(phase.value)
)
const canCancelCountdown = computed(() => CANCEL_COUNTDOWN_PHASES.includes(phase.value))
const canEarlyStop = computed(() => phase.value === 'running')
const canSettle = computed(() => SETTLE_PHASES.includes(phase.value))
const canCancelRound = computed(() => CANCEL_ROUND_PHASES.includes(phase.value))

const connStatus = computed(() => {
    if (socket.connected.value) return 'ws'
    if (pollingActive.value && !lastPollFailed.value && !pollPaused.value) return 'poll'
    return 'offline'
})
const connLabel = computed(() => {
    if (connStatus.value === 'ws') return '实时'
    if (connStatus.value === 'poll') return '轮询'
    return '离线'
})

const domainFallback = computed(() => {
    const domain = String(appStore.config?.domain || '').trim()
    if (/^https?:\/\//i.test(domain)) return domain
    const base = String(appConfig.baseUrl || '').trim()
    if (/^https?:\/\//i.test(base)) return base
    return ''
})

const screenUrls = computed(() => {
    const raw = boot.value?.screen_urls
    const tokens = boot.value?.slave_screen_tokens
    const fallback = (token?: string) =>
        token ? `/pc/wedding-screen/?screen_token=${encodeURIComponent(token)}` : ''
    const fb = domainFallback.value
    return {
        console: resolveInteractScreenUrl(
            raw?.console || '/pc/wedding-screen/?mode=console',
            fb
        ),
        main: resolveInteractScreenUrl(raw?.main || fallback(tokens?.main), fb),
        mirror: resolveInteractScreenUrl(raw?.mirror || fallback(tokens?.mirror), fb),
        qr: resolveInteractScreenUrl(raw?.qr || fallback(tokens?.qr), fb)
    }
})
const consoleUrl = computed(() => screenUrls.value.console)
const slaveLinks = computed(() => [
    { key: 'main' as const, label: '主投屏 (main)', url: screenUrls.value.main },
    { key: 'mirror' as const, label: '同步副屏 (mirror)', url: screenUrls.value.mirror },
    { key: 'qr' as const, label: '扫码专屏 (qr)', url: screenUrls.value.qr }
])

const padCode = computed(
    () => padCodeOverride.value || String(summary.value?.pad_console_code || '').trim()
)
const padExpireAt = computed(
    () => padExpireOverride.value || Number(summary.value?.pad_console_expire_at || 0)
)
const padActive = computed(() => {
    if (!padCode.value) return false
    const nowSec = Math.floor(nowMs.value / 1000)
    if (padExpireAt.value > 0) return padExpireAt.value > nowSec
    return Boolean(summary.value?.pad_console_active)
})
const padStatusLabel = computed(() => {
    if (!padCode.value) return '未生成'
    return padActive.value ? '有效' : '已过期'
})
const padExpireText = computed(() =>
    padExpireAt.value > 0 ? formatDate(padExpireAt.value, 'MM.DD HH:mm') : ''
)

const qrcodeUrl = computed(() => {
    if (!qrcode.value?.ok) return ''
    return resolveInteractPublicUrl(String(qrcode.value.url || ''), domainFallback.value)
})
const qrcodeReason = computed(() => String(qrcode.value?.reason || '').trim())

const currentFilterRoundTitle = computed(() => {
    if (filterRoundId.value <= 0) return '全部轮次'
    const r = roundMap.value[filterRoundId.value]
    return r ? `第${r.round_no}轮 · ${r.title}` : '全部轮次'
})

const hasMoreRecords = computed(
    () => records.value.lists.length < Number(records.value.total || 0)
)

function assetUrl(url?: string): string {
    return resolveInteractPublicUrl(String(url || ''), domainFallback.value)
}

function nicknameInitial(name?: string): string {
    const text = String(name || '').trim()
    return text ? text.slice(0, 1) : '宾'
}

function roundStatusLabel(status: string): string {
    return consoleRoundStatusLabel(status)
}

function roundGameLabel(round?: InteractRoundDto | null): string {
    return getInteractGameMeta(round?.game_type).shortLabel
}

function recordGameLabel(row: InteractRecordItemDto): string {
    const round = roundById(row.round_id)
    return getInteractGameMeta(row.game_type || round?.game_type).shortLabel
}

function recordScoreText(row: InteractRecordItemDto): string {
    const round = roundById(row.round_id)
    const gt = row.game_type || round?.game_type
    return formatGameScoreText(recordScore(row), gt, row.detail)
}

function blessingAuditLabel(status?: string): string {
    const s = String(status || '').toLowerCase()
    if (s === 'approved') return '已上墙'
    if (s === 'pending') return '照片待审'
    if (s === 'hidden') return '已撤回'
    if (s === 'rejected') return '已拦截'
    return s || '未知'
}

async function loadBlessings(): Promise<void> {
    if (!orderId.value || blessingsLoading.value) return
    const roundId = Number(controlTargetRound.value?.id || activeRoundId.value || 0)
    blessingsLoading.value = true
    try {
        const res = await interactStaffBlessings({
            order_id: orderId.value,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            ...(roundId > 0 ? { round_id: roundId } : {}),
            include_all: 1,
            limit: 40
        })
        blessingTotal.value = Number(res?.total || 0)
        blessingsList.value = Array.isArray(res?.lists) ? res.lists : []
    } catch {
        // 静默忽略
    } finally {
        blessingsLoading.value = false
    }
}

function confirmHideBlessing(item: InteractBlessingItemDto): void {
    if (!item?.id || hidingBlessingId.value || busyAction.value) return
    uni.showModal({
        title: '撤回祝福',
        content: `确认撤回「${item.display_nickname || '宾客'}」的祝福并立即从大屏移除？`,
        confirmText: '立即撤回',
        success: (res) => {
            if (res.confirm) void doHideBlessing(item.id)
        }
    })
}

async function doHideBlessing(blessingId: number): Promise<void> {
    hidingBlessingId.value = blessingId
    try {
        const ok = await doControl('blessing_hide', {
            round_id: Number(controlTargetRound.value?.id || activeRoundId.value || 0),
            blessing_id: blessingId
        })
        if (ok) {
            blessingsList.value = blessingsList.value.map((row) =>
                row.id === blessingId ? { ...row, audit_status: 'hidden' } : row
            )
        }
    } finally {
        hidingBlessingId.value = 0
    }
}

function roundById(id: number): InteractRoundDto | null {
    return roundMap.value[Number(id)] || null
}

function roundTitleOf(id: number): string {
    const r = roundById(id)
    return r ? `第${r.round_no}轮 · ${r.title}` : ''
}

function recordNickname(row: InteractRecordItemDto): string {
    return String(row.guest?.display_nickname || '').trim() || '幸运宾客'
}

function recordScore(row: InteractRecordItemDto): number {
    const raw: any = row as any
    return Number(raw.final_count ?? raw.score ?? 0) || 0
}

function recordPrize(row: InteractRecordItemDto): string {
    const raw: any = row as any
    return String(raw.prize_name || roundById(row.round_id)?.prize_name || '')
}

function recordStatusLabel(row: InteractRecordItemDto): string {
    if (Number(row.is_winner) !== 1) return '未中奖'
    return Number(row.prize_status) === 1 ? '已核销' : '待核销'
}

function recordStatusClass(row: InteractRecordItemDto): string {
    if (Number(row.is_winner) !== 1) return 'is-muted'
    return Number(row.prize_status) === 1 ? 'is-ok' : 'is-warn'
}

function controlErrorText(code: string): string {
    if (!code) return '操作失败，请重试'
    if (CONTROL_ERROR_TEXT[code]) return CONTROL_ERROR_TEXT[code]
    if (code.startsWith('CANNOT_CANCEL_PHASE')) return '当前阶段无法取消倒计时'
    return `操作失败（${code}）`
}

function applyServerClock(serverNowMs?: number): void {
    if (typeof serverNowMs === 'number' && serverNowMs > 0) {
        const offset = serverNowMs - Date.now()
        if (Math.abs(offset - serverOffsetMs.value) > 300) {
            serverOffsetMs.value = offset
        }
        nowMs.value = Date.now() + serverOffsetMs.value
    }
}

function rememberGuestProfile(
    guest: {
        guest_key?: string
        openid?: string
        display_nickname?: string
        display_avatar?: string
        avatar_audit_status?: string
    } | null | undefined,
    forceAvatarOverride = false
): void {
    if (!guest || typeof guest !== 'object') return
    const key = String(guest.guest_key || '').trim()
    const openid = String(guest.openid || '').trim()
    if (!key && !openid) return
    const existing = (key ? guestProfileCache.get(key) : undefined) || (openid ? guestProfileCache.get(openid) : undefined) || {}
    const nextNick = String(guest.display_nickname || '').trim() || existing.display_nickname || ''
    const rejected = String(guest.avatar_audit_status || '') === 'rejected'
    const rawAvatar = String(guest.display_avatar || '').trim()
    const nextAvatar = forceAvatarOverride
        ? rejected
            ? ''
            : rawAvatar || existing.display_avatar || ''
        : rawAvatar || existing.display_avatar || ''
    const merged: CachedGuestProfile = {
        display_nickname: nextNick,
        display_avatar: nextAvatar
    }
    if (key) guestProfileCache.set(key, merged)
    if (openid) guestProfileCache.set(openid, merged)
}

function enrichTopItem<T extends InteractTopItemDto>(item: T): T {
    rememberGuestProfile(item)
    const key = String(item.guest_key || '').trim()
    const openid = String(item.openid || '').trim()
    const cached = (key ? guestProfileCache.get(key) : undefined) || (openid ? guestProfileCache.get(openid) : undefined)
    if (!cached) return item
    return {
        ...item,
        display_nickname: item.display_nickname || cached.display_nickname || '',
        display_avatar: item.display_avatar || cached.display_avatar || ''
    }
}

function normalizeTop(list: any[]): DisplayTopItem[] {
    return (Array.isArray(list) ? list : []).slice(0, 10).map((item, idx) =>
        enrichTopItem({
            guest_key: String(item?.guest_key || item?.openid || ''),
            openid: String(item?.openid || ''),
            score: Number(item?.score ?? item?.final_count ?? 0),
            rank: Number(item?.rank || item?.winner_rank_no || item?.raw_rank_no || idx + 1),
            display_nickname: String(item?.display_nickname || ''),
            display_avatar: String(item?.display_avatar || ''),
            is_tie_break_won: Number(item?.is_tie_break_won || 0)
        })
    )
}

function rememberSnapshotProfiles(snapshot: any): void {
    if (!snapshot || typeof snapshot !== 'object') return
    if (Array.isArray(snapshot.winners)) {
        snapshot.winners.forEach((item: any) => rememberGuestProfile(item))
    }
    if (Array.isArray(snapshot.top10)) {
        snapshot.top10.forEach((item: any) => rememberGuestProfile(item))
    }
}

function patchGuestAvatarInPlace(guest: any): void {
    if (!guest || typeof guest !== 'object') return
    rememberGuestProfile(guest, true)
    const key = String(guest.guest_key || '').trim()
    const openid = String(guest.openid || '').trim()
    if (!key && !openid) return
    const rejected = String(guest.avatar_audit_status || '') === 'rejected'
    const nextAvatar = rejected ? '' : String(guest.display_avatar || '').trim()
    const nextNick = String(guest.display_nickname || '').trim()
    const matches = (item: any) =>
        (key && String(item?.guest_key || '') === key) ||
        (openid && String(item?.openid || '') === openid)

    if (topRaw.value.some(matches)) {
        topRaw.value = topRaw.value.map((item) =>
            matches(item)
                ? {
                      ...item,
                      display_avatar: nextAvatar,
                      display_nickname: nextNick || item.display_nickname
                  }
                : item
        )
    }
    if (finalSnapshot.value && Array.isArray(finalSnapshot.value.winners)) {
        if (finalSnapshot.value.winners.some(matches)) {
            finalSnapshot.value = {
                ...finalSnapshot.value,
                winners: finalSnapshot.value.winners.map((item: any) =>
                    matches(item)
                        ? {
                              ...item,
                              display_avatar: nextAvatar,
                              display_nickname: nextNick || item.display_nickname
                          }
                        : item
                )
            }
        }
    }
}

function clearRoundLeaderboardState(): void {
    finalSnapshot.value = null
    topRaw.value = []
    gameState.value = null
}

function applyState(res: InteractStaffStateResult, allowReset = false): void {
    applyServerClock(res.server_now_ms)
    if (!shouldAcceptStateUpdate(res.state_rev, stateRev.value, allowReset)) {
        return
    }
    const p = String(res.phase || res.status || 'waiting').toLowerCase()
    if (p) phase.value = p
    if (res.state_rev != null) stateRev.value = Number(res.state_rev) || 0
    if (res.active_round_id != null) activeRoundId.value = Number(res.active_round_id) || 0
    if (res.joined_count != null) joinedCount.value = Number(res.joined_count) || 0
    if (res.online_guests != null) onlineGuests.value = Number(res.online_guests) || 0
    if (res.meta && typeof res.meta === 'object') {
        stateMeta.value = {
            ...res.meta,
            ...(res.game_type ? { game_type: res.game_type } : {}),
            ...(res.game_config ? { game_config: res.game_config } : {})
        }
    } else {
        const raw: any = res as any
        stateMeta.value = {
            prepare_start_ms: raw.prepare_start_ms,
            countdown_start_ms: raw.countdown_start_ms,
            round_start_ms: raw.round_start_ms,
            round_end_ms: raw.round_end_ms,
            settle_at_ms: raw.settle_at_ms,
            duration_sec: raw.duration_sec,
            active_round_id: raw.active_round_id,
            active_run_instance_id: raw.active_run_instance_id || raw.run_instance_id,
            status: raw.status,
            state_rev: raw.state_rev,
            game_type: raw.game_type,
            game_config: raw.game_config
        }
    }
    if (res.game_state && typeof res.game_state === 'object') {
        gameState.value = { ...(res.game_state as Record<string, any>) }
    } else if (p === 'waiting') {
        gameState.value = null
    }
    if (p === 'waiting') {
        clearRoundLeaderboardState()
    } else {
        if (Array.isArray(res.top)) topRaw.value = normalizeTop(res.top)
        if (res.final_snapshot && typeof res.final_snapshot === 'object') {
            rememberSnapshotProfiles(res.final_snapshot)
            finalSnapshot.value = res.final_snapshot
        }
    }
    if (joinedCount.value === 0 && stateMeta.value?.joined_count != null) {
        joinedCount.value = Number(stateMeta.value.joined_count) || 0
    }
    ensureSelectedRound()
}

function ensureSelectedRound(): void {
    const list = rounds.value
    if (!list.length) {
        selectedRoundId.value = 0
        return
    }
    if (list.some((r) => Number(r.id) === selectedRoundId.value)) return
    const activeInList = list.find((r) => Number(r.id) === activeRoundId.value)
    if (activeInList) {
        selectedRoundId.value = Number(activeInList.id)
        return
    }
    const waiting = list.find((r) => r.status === 'waiting')
    selectedRoundId.value = Number((waiting || list[0]).id)
}

function applyBoot(data: InteractStaffBootResult): void {
    const prevMode = String(boot.value?.config?.current_mode || '')
    boot.value = data
    padCodeOverride.value = ''
    padExpireOverride.value = 0
    maxPlayersInput.value = String(Number(data.config?.max_players || 300))
    if (prevMode && prevMode !== String(data.config?.current_mode || '')) {
        stateRev.value = 0
        selectedRoundId.value = 0
        filterRoundId.value = 0
        recordsPage.value = 1
        clearRoundLeaderboardState()
        guestProfileCache.clear()
        verifyResult.value = null
        verifyNotice.value = null
    }
    ensureSelectedRound()
}

async function fetchBoot(): Promise<void> {
    const data = await interactStaffBoot({ order_id: orderId.value })
    applyBoot(data)
}

async function refreshStateNow(allowReset = false): Promise<boolean> {
    if (!orderId.value || !boot.value || stateRefreshBusy.value) return false
    stateRefreshBusy.value = true
    try {
        const res = await interactStaffState({ order_id: orderId.value, limit: 10 })
        lastHttpStateAt.value = Date.now()
        lastPollFailed.value = false
        pollFailCount.value = 0
        pollPaused.value = false
        applyState(res, allowReset)
        return true
    } catch {
        lastPollFailed.value = true
        pollFailCount.value += 1
        if (pollFailCount.value >= POLL_PAUSE_FAIL_THRESHOLD) {
            pollPaused.value = true
        }
        return false
    } finally {
        stateRefreshBusy.value = false
    }
}

async function reloadBoot(reconnect = true, forceState = false): Promise<void> {
    if (!orderId.value || bootReloadBusy) return
    bootReloadBusy = true
    try {
        await fetchBoot()
        const stateRecent = Date.now() - lastHttpStateAt.value < RECENT_STATE_DEDUPE_MS
        if (forceState || (!socket.connected.value && !stateRecent)) {
            await refreshStateNow(forceState)
        }
        if (reconnect && pageVisible.value) connectRealtime()
        ensureSelectedRound()
    } catch (err: any) {
        if (!boot.value) loadError.value = String(err?.message || '加载失败，请重试')
        toast.error(String(err?.message || '刷新失败'))
    } finally {
        bootReloadBusy = false
    }
}

function connectRealtime(): void {
    const url = String(boot.value?.ws_url || '').trim()
    const ticket = String(boot.value?.screen_ws_ticket || '').trim()
    if (!url || !ticket) {
        startPolling()
        return
    }
    socket.connect(url, ticket)
}

function scheduleNextPoll(): void {
    if (pollTimer) {
        clearTimeout(pollTimer)
        pollTimer = null
    }
    if (
        !pollingActive.value ||
        pollPaused.value ||
        !pageVisible.value ||
        socket.connected.value ||
        !boot.value
    ) {
        return
    }
    const delay = nextPollBackoffDelay(pollFailCount.value)
    pollTimer = setTimeout(() => {
        pollTimer = null
        if (
            !pollingActive.value ||
            pollPaused.value ||
            !pageVisible.value ||
            socket.connected.value
        ) {
            return
        }
        void refreshStateNow().then(() => {
            if (!pollPaused.value) {
                scheduleNextPoll()
            }
        })
    }, delay)
}

function startPolling(): void {
    if (pollingActive.value) return
    pollingActive.value = true
    if (pollPaused.value) return
    if (Date.now() - lastHttpStateAt.value >= RECENT_STATE_DEDUPE_MS) {
        void refreshStateNow().then(() => {
            if (!pollPaused.value) {
                scheduleNextPoll()
            }
        })
    } else {
        scheduleNextPoll()
    }
}

function stopPolling(): void {
    if (pollTimer) {
        clearTimeout(pollTimer)
        pollTimer = null
    }
    pollingActive.value = false
}

async function retryConnection(): Promise<void> {
    pollFailCount.value = 0
    pollPaused.value = false
    lastPollFailed.value = false
    stopPolling()
    const ok = await refreshStateNow()
    connectRealtime()
    if (ok) {
        toast.success('已重新连接')
    } else {
        toast.error('重连失败，请检查网络')
    }
}

let randomMoveSentAt = 0
const autoRps = computed(() => controlGameConfig.value.rules_version === 12 && controlGameConfig.value.host_mode === 'auto_random')
function startTick(): void {
    if (tickTimer) return
    tickTimer = setInterval(() => {
        nowMs.value = Date.now() + serverOffsetMs.value
        const end = Number(gameState.value?.choice_end_ms)
        if (
            canRpsHostMove.value &&
            !busyAction.value &&
            end > 0 &&
            nowMs.value >= end &&
            nowMs.value - randomMoveSentAt > 1500
        ) {
            if (autoRps.value) {
                randomMoveSentAt = nowMs.value
                handleRpsHostMove('random', true)
            } else if (rpsHostMoveLocked.value) {
                randomMoveSentAt = nowMs.value
                handleRpsHostMove((rpsPendingHostMove.value as RpsMove | 'random') || 'random', true)
            }
        }
    }, 250)
}

function stopTick(): void {
    if (tickTimer) {
        clearInterval(tickTimer)
        tickTimer = null
    }
}

function clearHideDisconnectTimer(): void {
    if (hideDisconnectTimer) {
        clearTimeout(hideDisconnectTimer)
        hideDisconnectTimer = null
    }
}

function handleWsFrame(frame: ShakeRoomFrame): void {
    if (!frame || typeof frame !== 'object') return
    const type = String(frame.type || '')

    if (type === 'hello' || type === 'room_state') {
        applyServerClock(frame.server_now_ms)
        if (!shouldAcceptStateUpdate(frame.state_rev, stateRev.value)) return
        if (type === 'hello') {
            lastHttpStateAt.value = Date.now()
            pollFailCount.value = 0
            pollPaused.value = false
            lastPollFailed.value = false
        }
        const p = String(frame.phase || frame.status || '').toLowerCase()
        if (p) phase.value = p
        if (frame.state_rev != null) stateRev.value = Number(frame.state_rev) || 0
        if (frame.active_round_id != null) activeRoundId.value = Number(frame.active_round_id) || 0
        if (frame.meta && typeof frame.meta === 'object') {
            stateMeta.value = {
                ...frame.meta,
                ...(frame.game_type ? { game_type: frame.game_type } : {}),
                ...(frame.game_config ? { game_config: frame.game_config } : {})
            }
        }
        if (frame.game_state && typeof frame.game_state === 'object') {
            gameState.value = { ...frame.game_state }
        } else if (p === 'waiting') {
            gameState.value = null
        }
        if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
        if (frame.online_guests != null) onlineGuests.value = Number(frame.online_guests) || 0
        if (p === 'waiting') {
            clearRoundLeaderboardState()
        } else {
            if (frame.final_snapshot && typeof frame.final_snapshot === 'object') {
                rememberSnapshotProfiles(frame.final_snapshot)
                finalSnapshot.value = frame.final_snapshot
            }
            if (Array.isArray(frame.top)) topRaw.value = normalizeTop(frame.top)
        }
        ensureSelectedRound()
        return
    }

    if (type === 'screen_rank') {
        applyServerClock(frame.server_now_ms)
        if (!shouldAcceptStateUpdate(frame.state_rev, stateRev.value)) return
        const p = String(frame.phase || '').toLowerCase()
        if (p) phase.value = p
        if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
        if (frame.online_guests != null) onlineGuests.value = Number(frame.online_guests) || 0
        if (frame.state_rev != null) stateRev.value = Number(frame.state_rev) || 0
        if (frame.active_round_id != null) activeRoundId.value = Number(frame.active_round_id) || 0
        if (Array.isArray(frame.top)) {
            topRaw.value = normalizeTop(frame.top)
        }
        return
    }

    if (type === 'screen_finished') {
        applyServerClock(frame.server_now_ms)
        if (!shouldAcceptStateUpdate(frame.state_rev, stateRev.value)) return
        phase.value = 'finished'
        if (frame.final_snapshot && typeof frame.final_snapshot === 'object') {
            rememberSnapshotProfiles(frame.final_snapshot)
            finalSnapshot.value = frame.final_snapshot
        }
        if (frame.state_rev != null) stateRev.value = Number(frame.state_rev) || 0
        void fetchBoot().catch(() => undefined)
        if (activeTab.value === 'winners') void loadRecords(false)
        return
    }

    if (type === 'game_event') {
        applyServerClock(frame.server_now_ms)
        if (frame.game_state && typeof frame.game_state === 'object') {
            gameState.value = { ...frame.game_state }
        }
        if (Array.isArray(frame.opened_boxes)) {
            gameState.value = { ...(gameState.value || {}), opened_boxes: frame.opened_boxes }
        }
        applyBlessingLiveEvent(frame)
        return
    }

    if (type === 'room_event') {
        applyServerClock(frame.server_now_ms)
        const eventName = String(frame.event || '')

        if (eventName === 'mode_switched') {
            stateRev.value = 0
            phase.value = 'waiting'
            clearRoundLeaderboardState()
            guestProfileCache.clear()
            void reloadBoot(true, true)
            return
        }

        if (eventName === 'rehearsal_cleared') {
            stateRev.value = 0
            phase.value = 'waiting'
            activeRoundId.value = 0
            stateMeta.value = null
            joinedCount.value = 0
            selectedRoundId.value = 0
            filterRoundId.value = 0
            recordsPage.value = 1
            verifyResult.value = null
            verifyNotice.value = null
            clearRoundLeaderboardState()
            guestProfileCache.clear()
            void reloadBoot(false, true)
            if (activeTab.value === 'winners') void loadRecords(false)
            return
        }

        if (eventName === 'rounds_updated') {
            void fetchBoot().catch(() => undefined)
            return
        }

        if (eventName === 'guest_joined') {
            if (frame.guest && typeof frame.guest === 'object') {
                rememberGuestProfile(frame.guest)
            }
            if (frame.joined_count != null) {
                joinedCount.value = Number(frame.joined_count) || 0
            }
            return
        }

        if (eventName === 'guest_avatar_updated') {
            if (frame.guest && typeof frame.guest === 'object') {
                patchGuestAvatarInPlace(frame.guest)
            }
            return
        }

        if (eventName === 'config_updated') {
            if (boot.value) {
                const nextCfg = { ...boot.value.config }
                if (frame.enabled != null) nextCfg.enabled = Number(frame.enabled) ? 1 : 0
                if (frame.max_players != null) {
                    const mp = Number(frame.max_players)
                    if (Number.isFinite(mp) && mp > 0) {
                        nextCfg.max_players = mp
                        maxPlayersInput.value = String(mp)
                    }
                }
                if (frame.skin_theme) nextCfg.skin_theme = String(frame.skin_theme)
                if (frame.join_mode) nextCfg.join_mode = String(frame.join_mode)
                if (frame.screen_scene) {
                    if (isRehearsal.value) nextCfg.rehearsal_screen_scene = String(frame.screen_scene)
                    else nextCfg.live_screen_scene = String(frame.screen_scene)
                }
                boot.value = { ...boot.value, config: nextCfg }
            }
            return
        }

        if (!shouldAcceptStateUpdate(frame.state_rev, stateRev.value)) return
        const p = String(frame.phase || frame.status || '').toLowerCase()
        if (p) phase.value = p
        if (frame.state_rev != null) stateRev.value = Number(frame.state_rev) || 0
        if (frame.active_round_id != null) activeRoundId.value = Number(frame.active_round_id) || 0
        if (frame.meta && typeof frame.meta === 'object') {
            stateMeta.value = {
                ...frame.meta,
                ...(frame.game_type ? { game_type: frame.game_type } : {}),
                ...(frame.game_config ? { game_config: frame.game_config } : {})
            }
        }
        if (frame.game_state && typeof frame.game_state === 'object') {
            gameState.value = { ...frame.game_state }
        } else if (Array.isArray(frame.opened_boxes)) {
            gameState.value = { ...(gameState.value || {}), opened_boxes: frame.opened_boxes }
        }
        applyBlessingLiveEvent(frame)
        if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
        if (frame.final_snapshot && typeof frame.final_snapshot === 'object') {
            rememberSnapshotProfiles(frame.final_snapshot)
            finalSnapshot.value = frame.final_snapshot
        }

        if (
            p === 'waiting' ||
            eventName === 'round_started' ||
            eventName === 'countdown_cancelled' ||
            eventName === 'round_cancelled'
        ) {
            clearRoundLeaderboardState()
        }

        if (eventName === 'round_finished' || eventName === 'round_cancelled') {
            void fetchBoot().catch(() => undefined)
            if (activeTab.value === 'winners') void loadRecords(false)
            return
        }
        ensureSelectedRound()
    }
}

async function bootstrap(): Promise<void> {
    if (orderId.value <= 0) {
        loading.value = false
        loadError.value = '缺少订单参数'
        return
    }
    loading.value = true
    loadError.value = ''
    if (!appStore.config?.domain) {
        void appStore.getConfig().catch(() => undefined)
    }
    try {
        await fetchBoot()
        startTick()
        await refreshStateNow(true)
        connectRealtime()
        if (activeTab.value === 'winners') void loadRecords(false)
        if (activeTab.value === 'links') void loadQrcode(false)
    } catch (err: any) {
        boot.value = null
        loadError.value = String(err?.message || '加载失败，请重试')
    } finally {
        loading.value = false
    }
}

function switchTab(tab: ConsoleTab): void {
    if (activeTab.value === tab) return
    activeTab.value = tab
    if (tab === 'links' && !qrcodeLoaded.value) void loadQrcode(false)
    if (tab === 'winners') void loadRecords(false)
    if (tab === 'control' && Date.now() - lastHttpStateAt.value >= RECENT_STATE_DEDUPE_MS) {
        void refreshStateNow()
    }
}

function toggleKeepScreen(): void {
    screenKeep.toggle()
    haptic('light', 'interact-console-screen')
    toast.info(screenKeep.keepOn.value ? '已开启常亮' : '已关闭常亮')
}

async function manualRefresh(): Promise<void> {
    if (stateRefreshBusy.value) return
    pollFailCount.value = 0
    pollPaused.value = false
    const ok = await refreshStateNow()
    if (!socket.connected.value && boot.value) {
        connectRealtime()
    }
    if (ok) {
        toast.success('已刷新')
    } else {
        toast.error('刷新失败，请稍后重试')
    }
}

async function commitToggleEnabled(next: 0 | 1): Promise<void> {
    if (!config.value || busyAction.value) return
    busyAction.value = 'toggle_enabled'
    try {
        const cfg = await interactStaffSaveConfig({ order_id: orderId.value, enabled: next })
        if (boot.value && cfg) {
            boot.value = { ...boot.value, config: { ...boot.value.config, ...cfg } }
        }
        haptic('light')
        toast.success(next === 1 ? '互动已开启' : '互动已关闭')
    } catch (err: any) {
        toast.error(String(err?.message || '开关更新失败'))
    } finally {
        busyAction.value = ''
    }
}

function toggleEnabled(): void {
    if (!config.value || busyAction.value) return
    if (enabled.value) {
        uni.showModal({
            title: '关闭现场互动',
            content: '关闭后宾客将无法扫码入场，确认关闭？',
            confirmText: '确认关闭',
            success: (res) => {
                if (res.confirm) void commitToggleEnabled(0)
            }
        })
        return
    }
    void commitToggleEnabled(1)
}

function switchMode(target: 'live' | 'rehearsal'): void {
    if (busyAction.value || switchingMode.value) return
    if ((isRehearsal.value ? 'rehearsal' : 'live') === target) return
    const targetLabel = target === 'rehearsal' ? '彩排模式' : '正式模式'
    uni.showModal({
        title: `切换至${targetLabel}`,
        content:
            target === 'rehearsal'
                ? '彩排模式与正式场数据完全隔离，确认切换？'
                : '切回正式模式将使用正式场轮次与榜单，确认切换？',
        success: (res) => {
            if (res.confirm) void doSwitchMode(target)
        }
    })
}

async function doSwitchMode(target: 'live' | 'rehearsal'): Promise<void> {
    switchingMode.value = true
    try {
        const res = await interactStaffSwitchMode({ order_id: orderId.value, mode: target })
        haptic('medium')
        toast.success(`已切换至${target === 'rehearsal' ? '彩排模式' : '正式模式'}`)
        stateRev.value = 0
        phase.value = 'waiting'
        filterRoundId.value = 0
        recordsPage.value = 1
        onlyWinner.value = true
        selectedRoundId.value = 0
        verifyResult.value = null
        verifyNotice.value = null
        clearRoundLeaderboardState()
        guestProfileCache.clear()
        qrcodeLoaded.value = false
        qrcode.value = null
        if (res && res.config && boot.value) {
            boot.value = { ...boot.value, config: { ...boot.value.config, ...res.config } }
        }
        await reloadBoot(true, true)
        if (activeTab.value === 'winners') void loadRecords(false)
        if (activeTab.value === 'links') void loadQrcode(false)
    } catch (err: any) {
        toast.error(String(err?.message || '模式切换失败'))
    } finally {
        switchingMode.value = false
    }
}

function confirmClearRehearsal(): void {
    if (busyAction.value) return
    uni.showModal({
        title: '清空彩排数据',
        content: '将删除彩排场全部轮次、宾客与成绩，并重建默认彩排轮次，确认继续？',
        confirmText: '清空',
        success: (res) => {
            if (res.confirm) void doClearRehearsal()
        }
    })
}

async function doClearRehearsal(): Promise<void> {
    busyAction.value = 'clear_rehearsal'
    try {
        await interactStaffClearRehearsal({ order_id: orderId.value })
        haptic('medium')
        toast.success('彩排数据已清空')
        stateRev.value = 0
        phase.value = 'waiting'
        activeRoundId.value = 0
        stateMeta.value = null
        joinedCount.value = 0
        filterRoundId.value = 0
        recordsPage.value = 1
        selectedRoundId.value = 0
        verifyResult.value = null
        verifyNotice.value = null
        clearRoundLeaderboardState()
        guestProfileCache.clear()
        await reloadBoot(false, true)
        if (activeTab.value === 'winners') void loadRecords(false)
    } catch (err: any) {
        toast.error(String(err?.message || '清空失败'))
    } finally {
        busyAction.value = ''
    }
}

function onTapRoundChip(round: InteractRoundDto): void {
    const id = Number(round.id) || 0
    if (id <= 0) return
    if (selectedRoundId.value === id && round.status === 'waiting') {
        openEditRoundSheet(round)
        return
    }
    void selectRound(id)
}

async function selectRound(id: number): Promise<void> {
    const nextId = Number(id) || 0
    const prevId = selectedRoundId.value
    selectedRoundId.value = nextId
    if (
        nextId > 0 &&
        nextId !== activeRoundId.value &&
        !busyAction.value &&
        !CANCEL_ROUND_PHASES.includes(phase.value)
    ) {
        const ok = await doControl('switch_round', { round_id: nextId })
        if (!ok) {
            selectedRoundId.value = prevId
        }
    }
}

function applyBlessingLiveEvent(frame: ShakeRoomFrame): void {
    const ge = String(frame.game_event || frame.event || '')
    if (ge === 'blessing_published' && frame.blessing && typeof frame.blessing === 'object') {
        const item = frame.blessing as InteractBlessingItemDto
        if (!blessingsList.value.some((b) => Number(b.id) === Number(item.id))) {
            blessingsList.value = [item, ...blessingsList.value].slice(0, 40)
            blessingTotal.value += 1
        }
    } else if (ge === 'blessing_hidden' && frame.blessing_id) {
        const bid = Number(frame.blessing_id)
        blessingsList.value = blessingsList.value.map((b) =>
            Number(b.id) === bid ? { ...b, audit_status: 'hidden' } : b
        )
    }
}

function selectHeartbeatPreset(sec: string): void {
    roundForm.value.target_sec = sec
    roundForm.value.blind_after_sec = String(Math.min(3, Number(sec) - 1))
    const t = computeHeartbeatTiming(sec)
    if (t) roundForm.value.duration_sec = String(t.duration_sec)
}

function selectFormGameType(type: InteractGameType): void {
    const prevType = roundForm.value.game_type
    roundForm.value.game_type = type
    if (prevType === type) return
    const meta = getInteractGameMeta(type)
    const defaults = getDefaultInteractGameConfig(type)
    roundForm.value.duration_sec = String(meta.defaultDurationSec)
    roundForm.value.winner_limit = String(meta.defaultWinnerLimit)
    if (type === 'lucky_draw') {
        roundForm.value.draw_mode = (defaults.draw_mode as LuckyDrawMode) || 'avatar_galaxy'
        roundForm.value.table_count = String(defaults.table_count ?? 30)
        roundForm.value.exclude_table_nos = ''
        roundForm.value.box_count = String(defaults.box_count ?? 9)
    } else if (type === 'red_packet_rain') {
        roundForm.value.rain_theme = (defaults.rain_theme as RedPacketRainTheme) || 'red_packet'
        roundForm.value.enable_bomb = Boolean(defaults.enable_bomb ?? true)
        roundForm.value.combo_threshold = String(defaults.combo_threshold ?? 8)
    } else if (type === 'heartbeat_stop') {
        roundForm.value.target_sec = (Number(defaults.target_ms || 13140) / 1000).toFixed(2)
        roundForm.value.blind_after_sec = String(Number(defaults.blind_after_ms || 3000) / 1000)
    } else if (type === 'rps_knockout') {
        roundForm.value.host_mode = 'manual'
        roundForm.value.choice_sec = String(defaults.choice_sec ?? 8)
        roundForm.value.advance_rule = (defaults.advance_rule as RpsAdvanceRule) || 'win_or_draw'
        roundForm.value.max_sub_rounds = String(defaults.max_sub_rounds ?? 8)
    } else if (type === 'blessing_wall') {
        roundForm.value.display_mode = (defaults.display_mode as BlessingDisplayMode) || 'mixed'
        roundForm.value.allow_photo = false
        roundForm.value.cooldown_sec = String(defaults.cooldown_sec ?? 5)
    }
}

function openRoundSheet(): void {
    roundForm.value = {
        id: 0,
        title: '',
        prize_name: '',
        game_type: 'shake',
        duration_sec: '30',
        winner_limit: '6',
        allow_repeat_winner: 0,
        draw_mode: 'avatar_galaxy',
        table_count: '30',
        exclude_table_nos: '',
        box_count: '9',
        rain_theme: 'red_packet',
        enable_bomb: true,
        combo_threshold: '8',
        target_sec: '13.14',
        blind_after_sec: '3',
        host_mode: 'manual',
        choice_sec: '8',
        advance_rule: 'win_or_draw',
        max_sub_rounds: '8',
        display_mode: 'mixed',
        allow_photo: false,
        cooldown_sec: '5'
    }
    roundSheetVisible.value = true
}

function openEditRoundSheet(round: InteractRoundDto): void {
    if (round.status !== 'waiting') {
        toast.info('仅待开赛轮次可编辑')
        return
    }
    const gameType = normalizeInteractGameType(round.game_type)
    const meta = getInteractGameMeta(gameType)
    const cfg = parseRoundGameConfig(round)
    const excludeList = Array.isArray(cfg.exclude_table_nos) ? cfg.exclude_table_nos : []
    roundForm.value = {
        id: Number(round.id) || 0,
        title: String(round.title || ''),
        prize_name: String(round.prize_name || ''),
        game_type: gameType,
        duration_sec: String(
            meta.isUntimed ? 0 : Number(round.duration_sec || meta.defaultDurationSec || 30)
        ),
        winner_limit: String(Number(round.winner_limit || meta.defaultWinnerLimit || 6)),
        allow_repeat_winner: Number(round.allow_repeat_winner) === 1 ? 1 : 0,
        draw_mode:
            cfg.draw_mode === 'table_no' || cfg.draw_mode === 'blind_box'
                ? cfg.draw_mode
                : 'avatar_galaxy',
        table_count: String(Number(cfg.table_count || 30)),
        exclude_table_nos: excludeList.join(','),
        box_count: String(Number(cfg.box_count || 9)),
        rain_theme: cfg.rain_theme === 'wedding_candy' ? 'wedding_candy' : 'red_packet',
        enable_bomb: Boolean(cfg.enable_bomb ?? true),
        combo_threshold: String(Number(cfg.combo_threshold || 8)),
        target_sec: (Number(cfg.target_ms || 13140) / 1000).toFixed(2),
        blind_after_sec: String(Number(cfg.blind_after_ms || 3000) / 1000),
        host_mode: String(cfg.host_mode || 'manual'),
        choice_sec: String(Number(cfg.choice_sec || 8)),
        advance_rule: cfg.advance_rule === 'win_only' ? 'win_only' : 'win_or_draw',
        max_sub_rounds: String(Number(cfg.max_sub_rounds || 8)),
        display_mode:
            cfg.display_mode === 'danmaku' || cfg.display_mode === 'card_wall'
                ? cfg.display_mode
                : 'mixed',
        allow_photo: false,
        cooldown_sec: String(Number(cfg.cooldown_sec || 5))
    }
    roundSheetVisible.value = true
}

function toggleRepeatWinner(): void {
    roundForm.value.allow_repeat_winner = roundForm.value.allow_repeat_winner === 1 ? 0 : 1
}

async function submitRound(): Promise<void> {
    if (savingRound.value) return
    const check = validateRoundForm({
        title: roundForm.value.title,
        prize_name: roundForm.value.prize_name,
        game_type: roundForm.value.game_type,
        duration_sec: roundForm.value.duration_sec,
        winner_limit: roundForm.value.winner_limit,
        draw_mode: roundForm.value.draw_mode,
        table_count: roundForm.value.table_count,
        exclude_table_nos: roundForm.value.exclude_table_nos,
        box_count: roundForm.value.box_count,
        rain_theme: roundForm.value.rain_theme,
        enable_bomb: roundForm.value.enable_bomb,
        combo_threshold: roundForm.value.combo_threshold,
        target_sec: roundForm.value.target_sec,
        blind_after_sec: roundForm.value.blind_after_sec,
        host_mode: roundForm.value.host_mode,
        choice_sec: roundForm.value.choice_sec,
        advance_rule: roundForm.value.advance_rule,
        max_sub_rounds: roundForm.value.max_sub_rounds,
        display_mode: roundForm.value.display_mode,
        allow_photo: roundForm.value.allow_photo,
        cooldown_sec: roundForm.value.cooldown_sec
    })
    if (!check.ok) {
        toast.info(check.message)
        return
    }
    const isEdit = roundForm.value.id > 0
    savingRound.value = true
    try {
        const res = await interactStaffSaveRound({
            order_id: orderId.value,
            ...(isEdit ? { id: roundForm.value.id } : {}),
            is_rehearsal: isRehearsal.value ? 1 : 0,
            title: check.value.title,
            prize_name: check.value.prize_name,
            game_type: check.value.game_type,
            game_config: check.value.game_config,
            duration_sec: check.value.duration_sec,
            winner_limit: check.value.winner_limit,
            allow_repeat_winner: roundForm.value.allow_repeat_winner === 1 ? 1 : 0
        })
        roundSheetVisible.value = false
        haptic('medium')
        toast.success(isEdit ? '轮次已更新' : '轮次已创建')
        await fetchBoot()
        if (res && res.id) selectedRoundId.value = Number(res.id)
    } catch (err: any) {
        toast.error(String(err?.message || (isEdit ? '保存失败' : '创建失败')))
    } finally {
        savingRound.value = false
    }
}

function deleteEditingRound(): void {
    const target = roundById(roundForm.value.id)
    if (!target) return
    confirmDeleteRound(target)
}

function confirmDeleteRound(round: InteractRoundDto): void {
    if (busyAction.value) return
    if (round.status !== 'waiting' && round.status !== 'cancelled') {
        toast.info('仅待开赛或已作废轮次可删除')
        return
    }
    uni.showModal({
        title: '删除轮次',
        content: `确认删除「第${round.round_no}轮 · ${round.title}」？删除后不可恢复。`,
        confirmText: '删除',
        success: (res) => {
            if (res.confirm) void doDeleteRound(Number(round.id))
        }
    })
}

async function doDeleteRound(roundId: number): Promise<void> {
    if (!roundId || busyAction.value) return
    busyAction.value = 'delete_round'
    try {
        await interactStaffDeleteRound({
            order_id: orderId.value,
            round_id: roundId
        })
        if (roundSheetVisible.value && roundForm.value.id === roundId) {
            roundSheetVisible.value = false
        }
        if (selectedRoundId.value === roundId) {
            selectedRoundId.value = 0
        }
        if (filterRoundId.value === roundId) {
            filterRoundId.value = 0
        }
        haptic('medium')
        toast.success('轮次已删除')
        await fetchBoot()
        ensureSelectedRound()
    } catch (err: any) {
        toast.error(String(err?.message || '删除失败'))
    } finally {
        busyAction.value = ''
    }
}

const moreOps = ref(false)
const sceneLabel = computed(() => SCENES.find(s => s.key === activeSceneKey.value)?.label || '等待入场')
const speech = computed(() => {
    if (!enabled.value) return '开启互动后，邀请宾客扫描大屏二维码。'
    if (phase.value === 'finished') return controlGameType.value === 'light_together' ? '谢谢你们，点亮了他们的今天。' : '掌声送给所有参与的朋友！'
    if (phase.value === 'waiting') return '请大家扫大屏上的二维码，轻点「报名参与本轮」。'
    return ({
        light_together: '请把手中的光送给新人。我们一起，点亮这一刻。',
        shake: '握稳手机，轻快摇动。看看谁能率先冲到第一！',
        heartbeat_stop: '数字消失后，请在心里默数，凭感觉定格。',
        red_packet_rain: '点中好礼，躲开柠檬。最后八秒还有黄金雨！',
        lucky_draw: '幸运名单已锁定，看看今天的好运会落在谁身上。',
        rps_knockout: '请大家选好手势，新人准备好了吗？',
        blessing_wall: '把最想对新人说的话，送上大屏。'
    })[controlGameType.value]
})
function focusBlessing(id: number) {
    void doControl('blessing_focus', { round_id: activeRoundId.value, blessing_id: gameState.value?.focused_id === id ? 0 : id })
}
const primary = computed<{ label: string; run?: () => void }>(() => {
    if (!enabled.value) return { label: '开启互动', run: toggleEnabled }
    if (canOpenNextBox.value) return { label: '翻开下一只礼盒', run: handleDrawOpenNextBox }
    if (['finished', 'cancelled', 'anomaly'].includes(phase.value) || !controlTargetRound.value) {
        const next = rounds.value.find(r => r.status === 'waiting' && r.id !== activeRoundId.value)
        return next ? { label: '开放报名 · ' + next.title, run: () => void selectRound(next.id) }
            : { label: '编排下一轮', run: () => switchTab('program') }
    }
    if (phase.value === 'waiting' && activeRoundId.value !== controlTargetRound.value.id) {
        const id = controlTargetRound.value.id
        return { label: '开放本轮报名', run: () => void selectRound(id) }
    }
    if (canCancelCountdown.value) return { label: '倒计时中' }
    if (canSettle.value) return { label: '揭晓成绩', run: handleSettle }
    if (phase.value === 'running') {
        if (controlGameType.value === 'light_together') return { label: '点亮此刻', run: () => void doControl('light_reveal', { round_id: activeRoundId.value }) }
        if (isLuckyDrawControl.value) return canDrawPick.value ? { label: '锁定开奖', run: handleDrawPick }
            : { label: '暂无有效候选 · 查看选项', run: () => { moreOps.value = true } }
        if (isBlessingWallControl.value) return { label: '抽取祝福锦鲤', run: handleBlessingDrawWinners }
        if (canRpsNextSub.value) return { label: '开启下一局', run: handleRpsNextSub }
        if (canRpsHostMove.value && autoRps.value) return { label: '倒计时结束后随机出拳' }
        if (canRpsHostMove.value) return { label: '新人出拳', run: () => { moreOps.value = true } }
        return { label: '比赛进行中' }
    }
    if (canDrawStart.value) return { label: '开始滚动', run: handleDrawStart }
    if (canRpsStart.value) return { label: '开始猜拳', run: handleRpsStart }
    if (canBlessingStart.value) return { label: '开启祝福墙', run: handleBlessingStart }
    return { label: controlGameType.value === 'light_together' ? '邀请全场送光' : '开始倒计时', run: handleStart }
})
function executePrimary() {
    if (!busyAction.value) primary.value.run?.()
}

async function doControl(
    action:
        | 'start'
        | 'cancel_countdown'
        | 'early_stop'
        | 'cancel'
        | 'switch_scene'
        | 'switch_round'
        | 'draw_start'
        | 'draw_pick'
        | 'draw_open_box'
        | 'rps_start'
        | 'rps_next_sub'
        | 'rps_host_move'
        | 'light_reveal'
        | 'blessing_focus'
        | 'blessing_hide'
        | 'blessing_draw_winners',
    extra: Record<string, any> = {}
): Promise<boolean> {
    if (busyAction.value) return false
    busyAction.value = action
    try {
        const res = await interactStaffControl({
            order_id: orderId.value,
            action,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            ...(stateRev.value > 0 ? { expected_state_rev: stateRev.value } : {}),
            ...extra
        })
        if (res && (res as any).ok === false) {
            toast.error(controlErrorText(String((res as any).code || '')))
            if (!socket.connected.value || Date.now() - lastHttpStateAt.value >= RECENT_STATE_DEDUPE_MS) {
                void refreshStateNow()
            }
            return false
        }
        haptic('medium')
        if (action === 'rps_host_move' && ((res as any)?.deferred || (res as any)?.code === 'HOST_MOVE_LOCKED')) {
            const locked = String((res as any)?.pending_host_move || extra.move || '')
            rpsPendingHostMove.value = locked
            if (res && typeof (res as any).game_state === 'object' && (res as any).game_state) {
                gameState.value = { ...((res as any).game_state as Record<string, any>) }
            }
            toast.success(`已暗锁「${rpsMoveLabel(locked) || '出招'}」，倒计时结束自动开牌`)
            return true
        }
        if (action === 'rps_host_move' && (res as any)?.code === 'ALREADY_REVEALED') {
            rpsPendingHostMove.value = ''
            if (res && typeof (res as any).game_state === 'object' && (res as any).game_state) {
                gameState.value = { ...((res as any).game_state as Record<string, any>) }
            }
            return true
        }
        if (action === 'rps_host_move') {
            rpsPendingHostMove.value = ''
        }
        if (action === 'rps_host_move' && (res as any)?.revived) {
            toast.success('全员复活！请开启下一小局')
        } else {
            toast.success(CONTROL_OK_TEXT[action] || '操作成功')
        }
        if (action === 'start' || action === 'cancel_countdown' || action === 'cancel') {
            clearRoundLeaderboardState()
        }
        if (res && typeof (res as any).game_state === 'object' && (res as any).game_state) {
            gameState.value = { ...((res as any).game_state as Record<string, any>) }
        }
        if (
            (action === 'draw_pick' || action === 'blessing_draw_winners' || action === 'rps_host_move') &&
            res &&
            typeof (res as any).top_snapshot === 'object' &&
            String((res as any).status || '') === 'finished'
        ) {
            rememberSnapshotProfiles((res as any).top_snapshot)
            finalSnapshot.value = (res as any).top_snapshot
            phase.value = 'finished'
        } else if (action === 'draw_start' || action === 'rps_start' || action === 'rps_next_sub') {
            phase.value = 'running'
        }
        if (action !== 'switch_round' && action !== 'draw_open_box' && action !== 'blessing_hide') {
            await fetchBoot().catch(() => undefined)
        } else if (action === 'switch_round' && extra.round_id) {
            activeRoundId.value = Number(extra.round_id) || activeRoundId.value
        }
        if (!socket.connected.value && Date.now() - lastHttpStateAt.value >= RECENT_STATE_DEDUPE_MS) {
            await refreshStateNow()
        }
        if (activeTab.value === 'winners') void loadRecords(false)
        return true
    } catch (err: any) {
        toast.error(String(err?.message || '操作失败'))
        if (!socket.connected.value) {
            void refreshStateNow()
        }
        return false
    } finally {
        busyAction.value = ''
    }
}

function handleRpsStart(): void {
    if (!canRpsStart.value || busyAction.value) return
    const round = controlTargetRound.value
    if (!round) return
    void doControl('rps_start', { round_id: Number(round.id) })
}

function handleRpsNextSub(): void {
    if (!canRpsNextSub.value || busyAction.value) return
    const round = controlTargetRound.value || currentStageRound.value
    if (!round) return
    void doControl('rps_next_sub', { round_id: Number(round.id) })
}

function handleRpsHostMove(move: RpsMove | 'random', autoReveal = false): void {
    if (!canRpsHostMove.value || busyAction.value) return
    const round = controlTargetRound.value || currentStageRound.value
    if (!round) return
    void doControl('rps_host_move', {
        round_id: Number(round.id),
        sub_round_no: rpsSubRoundNo.value,
        ...(autoReveal ? { auto_reveal: 1 } : { move })
    })
}

function handleBlessingStart(): void {
    if (!canBlessingStart.value || busyAction.value) return
    const round = controlTargetRound.value
    if (!round) return
    void doControl('start', { round_id: Number(round.id) })
}

function handleBlessingDrawWinners(): void {
    if (!canBlessingDraw.value || busyAction.value) return
    const round = controlTargetRound.value || currentStageRound.value
    if (!round) return
    void doControl('blessing_draw_winners', { round_id: Number(round.id) })
}

function handleDrawStart(): void {
    if (!canDrawStart.value || busyAction.value) return
    const round = controlTargetRound.value
    if (!round) {
        toast.info('请先选择或新建抽奖轮次')
        return
    }
    void doControl('draw_start', { round_id: Number(round.id) })
}

function handleDrawPick(): void {
    if (!canDrawPick.value || busyAction.value) return
    const round = controlTargetRound.value
    if (!round) {
        toast.info('请先选择或新建抽奖轮次')
        return
    }
    void doControl('draw_pick', { round_id: Number(round.id) })
}

function handleDrawOpenNextBox(): void {
    if (!canOpenNextBox.value || busyAction.value) return
    const round = controlTargetRound.value || currentStageRound.value
    const nextIdx = nextUnopenedBoxIndex.value
    if (!round || nextIdx < 0) return
    void doControl('draw_open_box', { round_id: Number(round.id), box_index: nextIdx })
}

function handleStart(): void {
    if (!canStart.value || busyAction.value) return
    const round = selectedRound.value
    if (!round) {
        toast.info('请先选择或新建轮次')
        return
    }
    if (!isRehearsal.value) {
        const waitingJoined =
            (Number(activeRoundId.value) <= 0 || Number(activeRoundId.value) === Number(round.id)) &&
            phase.value === 'waiting'
                ? Number(joinedCount.value || 0)
                : Number((round as any)?.joined_count ?? (round as any)?.participant_count ?? 0)
        if (waitingJoined <= 0) {
            toast.warning('正式模式至少需要 1 位宾客扫码入场后才能开赛')
            return
        }
    }
    void doControl('start', { round_id: Number(round.id) })
}

function handleCancelCountdown(): void {
    if (!canCancelCountdown.value || busyAction.value) return
    void doControl('cancel_countdown', { round_id: activeRoundId.value || selectedRoundId.value })
}

function handleEarlyStop(): void {
    if (!canEarlyStop.value || busyAction.value) return
    uni.showModal({
        title: '提前结束本轮',
        content: '将立即停止计分并进入结算，确认提前结束？',
        confirmText: '提前结束',
        success: (res) => {
            if (res.confirm) {
                void doControl('early_stop', {
                    round_id: activeRoundId.value || selectedRoundId.value
                })
            }
        }
    })
}

function handleSettle(): void {
    if (!canSettle.value || busyAction.value) return
    busyAction.value = 'settle'
    const run = async () => {
        try {
            const res = await interactStaffSettle({
                order_id: orderId.value,
                round_id: activeRoundId.value || selectedRoundId.value || undefined,
                is_rehearsal: isRehearsal.value ? 1 : 0
            })
            if (res && (res as any).ok === false) {
                toast.error(controlErrorText(String((res as any).code || '')))
                if (!socket.connected.value) void refreshStateNow()
                return
            }
            haptic('medium')
            toast.success('已触发结算')
            await fetchBoot().catch(() => undefined)
            if (!socket.connected.value && Date.now() - lastHttpStateAt.value >= RECENT_STATE_DEDUPE_MS) {
                await refreshStateNow()
            }
            if (activeTab.value === 'winners') void loadRecords(false)
        } catch (err: any) {
            toast.error(String(err?.message || '结算失败'))
            if (!socket.connected.value) void refreshStateNow()
        } finally {
            busyAction.value = ''
        }
    }
    void run()
}

function handleCancelRound(): void {
    if (!canCancelRound.value || busyAction.value) return
    uni.showModal({
        title: '作废本轮',
        content: '作废后本轮成绩不生效且不可恢复，确认作废？',
        confirmText: '作废',
        success: (res) => {
            if (res.confirm) {
                void doControl('cancel', {
                    round_id: activeRoundId.value || selectedRoundId.value,
                    reason: '服务人员作废本轮'
                })
            }
        }
    })
}

async function switchScene(scene: string): Promise<void> {
    if (busyAction.value) return
    if (activeSceneKey.value === scene) return
    busyAction.value = 'switch_scene'
    try {
        const res = await interactStaffControl({
            order_id: orderId.value,
            action: 'switch_scene',
            screen_scene: scene,
            is_rehearsal: isRehearsal.value ? 1 : 0
        })
        if (res && (res as any).ok === false) {
            toast.error(controlErrorText(String((res as any).code || '')))
            return
        }
        haptic('light')
        const label = SCENES.find((s) => s.key === scene)?.label || scene
        toast.success(`大屏已切至「${label}」`)
        if (boot.value) {
            const nextCfg = { ...boot.value.config }
            if (isRehearsal.value) nextCfg.rehearsal_screen_scene = scene
            else nextCfg.live_screen_scene = scene
            boot.value = { ...boot.value, config: nextCfg }
        }
    } catch (err: any) {
        toast.error(String(err?.message || '场景切换失败'))
    } finally {
        busyAction.value = ''
    }
}

function togglePrecheck(): void {
    if (precheckVisible.value) {
        precheckVisible.value = false
        return
    }
    void loadPrecheck()
}

async function loadPrecheck(): Promise<void> {
    if (precheckLoading.value) return
    precheckLoading.value = true
    try {
        precheckData.value = await interactStaffPrecheck({ order_id: orderId.value })
        precheckVisible.value = true
    } catch (err: any) {
        toast.error(String(err?.message || '自检失败'))
    } finally {
        precheckLoading.value = false
    }
}

// ---------------- 投屏链接 & 房间快捷配置 ----------------

async function saveQuickConfig(
    patch: { join_mode?: InteractJoinMode; skin_theme?: InteractSkinTheme; max_players?: number },
    okText: string
): Promise<void> {
    if (savingConfig.value || !boot.value) return
    savingConfig.value = true
    try {
        const cfg = await interactStaffSaveConfig({
            order_id: orderId.value,
            ...patch
        })
        if (boot.value && cfg) {
            boot.value = { ...boot.value, config: { ...boot.value.config, ...cfg } }
            maxPlayersInput.value = String(Number(boot.value.config.max_players || 300))
        }
        haptic('light')
        toast.success(okText)
    } catch (err: any) {
        toast.error(String(err?.message || '配置保存失败'))
    } finally {
        savingConfig.value = false
    }
}

function saveQuickJoinMode(mode: InteractJoinMode): void {
    if (activeJoinMode.value === mode) return
    void saveQuickConfig({ join_mode: mode }, `已切换为${joinModeLabel(mode)}`)
}

function saveQuickSkinTheme(theme: InteractSkinTheme): void {
    if (activeSkinTheme.value === theme) return
    void saveQuickConfig({ skin_theme: theme }, `已切换为${skinThemeLabel(theme)}`)
}

function saveQuickMaxPlayers(): void {
    const num = Number(maxPlayersInput.value)
    if (!Number.isInteger(num) || num < 10 || num > 2000) {
        toast.info('最大人数需为 10 至 2000 的整数')
        return
    }
    void saveQuickConfig({ max_players: num }, `最大人数已设为 ${num}`)
}

async function generatePadCode(): Promise<void> {
    if (generatingPad.value) return
    generatingPad.value = true
    try {
        const res = await generateWeddingPadCode({ order_id: orderId.value })
        padCodeOverride.value = String(res.pad_console_code || '')
        padExpireOverride.value = Number(res.pad_console_expire_at || 0)
        padNeedsGenerate.value = false
        if (boot.value) {
            boot.value = {
                ...boot.value,
                workspace_summary: {
                    ...boot.value.workspace_summary,
                    pad_console_code: padCodeOverride.value,
                    pad_console_expire_at: padExpireOverride.value,
                    pad_console_active: true
                }
            }
        }
        haptic('medium')
        toast.success('场控码已生成')
    } catch (err: any) {
        toast.error(String(err?.message || '生成失败'))
    } finally {
        generatingPad.value = false
    }
}

function copyText(text: string, successText: string): void {
    if (!text) return
    uni.setClipboardData({
        data: text,
        success: () => {
            haptic('light')
            toast.success(successText)
        }
    })
}

function copyPadCode(): void {
    if (!padActive.value) {
        padNeedsGenerate.value = true
        toast.error('请先生成 8 位场控码')
        return
    }
    copyText(padCode.value, '场控码已复制')
}

function copyConsoleLink(): void {
    if (!consoleUrl.value) return
    copyText(consoleUrl.value, '导播主控台链接已复制')
}

function copyConsoleWithCode(): void {
    if (!padActive.value) {
        padNeedsGenerate.value = true
        toast.error('请先生成 8 位场控码')
        return
    }
    const text = buildConsoleShareText({
        coupleNames: coupleNames.value,
        serviceDate: serviceDate.value,
        consoleUrl: consoleUrl.value,
        padCode: padCode.value,
        padExpireText: padExpireText.value
    })
    copyText(text, '链接与场控码已复制')
}

function copySlaveLink(item: { key: string; label: string; url: string }): void {
    if (!item.url) return
    copyText(item.url, `${item.label}链接已复制`)
}

async function loadQrcode(refresh: boolean): Promise<void> {
    if (qrcodeLoading.value) return
    qrcodeLoading.value = true
    try {
        const res = await interactStaffQrcode({
            order_id: orderId.value,
            ...(refresh ? { refresh: 1 as const } : {})
        })
        qrcode.value = res
        qrcodeLoaded.value = true
    } catch (err: any) {
        qrcode.value = {
            ok: false,
            url: '',
            reason: String(err?.message || '小程序码加载失败')
        }
        qrcodeLoaded.value = true
    } finally {
        qrcodeLoading.value = false
    }
}

function reloadQrcode(): void {
    void loadQrcode(true)
}

function previewQrcode(): void {
    const url = qrcodeUrl.value
    if (!url) return
    suppressNextHideDisconnect = true
    uni.previewImage({ urls: [url], current: url })
}

function saveQrcode(): void {
    const url = qrcodeUrl.value
    if (!url) {
        toast.info('小程序码暂不可用')
        return
    }
    uni.downloadFile({
        url,
        success: (res) => {
            if (res.statusCode !== 200 || !res.tempFilePath) {
                toast.error('下载小程序码失败')
                return
            }
            uni.saveImageToPhotosAlbum({
                filePath: res.tempFilePath,
                success: () => toast.success('已保存到相册'),
                fail: (err: any) => {
                    const msg = String(err?.errMsg || '')
                    if (/auth|deny|denied/i.test(msg)) {
                        uni.showModal({
                            title: '需要相册权限',
                            content: '请在设置中允许保存图片到相册',
                            confirmText: '去设置',
                            success: (modalRes) => {
                                if (modalRes.confirm) {
                                    suppressNextHideDisconnect = true
                                    uni.openSetting({})
                                }
                            }
                        })
                    } else if (!/cancel/i.test(msg)) {
                        toast.error('保存到相册失败')
                    }
                }
            })
        },
        fail: () => toast.error('下载小程序码失败')
    })
}

// ---------------- 中奖核销 ----------------

function onClaimCodeInput(e: any): void {
    const raw = String(e?.detail?.value ?? '')
    claimCodeInput.value = sanitizeClaimCode(raw)
}

async function loadRecords(append = false): Promise<void> {
    if (!orderId.value || !boot.value) return
    if (append) {
        if (!hasMoreRecords.value || recordsLoading.value || recordsLoadingMore.value) return
        recordsLoadingMore.value = true
    } else {
        recordsPage.value = 1
        recordsLoading.value = true
    }
    const targetPage = append ? recordsPage.value + 1 : 1
    const seq = ++recordsSeq
    try {
        const res = await interactStaffRecords({
            order_id: orderId.value,
            is_rehearsal: isRehearsal.value ? 1 : 0,
            ...(filterRoundId.value > 0 ? { round_id: filterRoundId.value } : {}),
            ...(onlyWinner.value ? { is_winner: 1 as const } : {}),
            page: targetPage,
            limit: RECORDS_PAGE_LIMIT
        })
        if (seq !== recordsSeq) return
        const incoming = Array.isArray(res.lists) ? res.lists : []
        if (append) {
            const seen = new Set(records.value.lists.map((item) => item.id))
            const merged = [...records.value.lists, ...incoming.filter((item) => !seen.has(item.id))]
            records.value = {
                total: Number(res.total || merged.length),
                page: targetPage,
                limit: Number(res.limit || RECORDS_PAGE_LIMIT),
                lists: merged
            }
            recordsPage.value = targetPage
        } else {
            records.value = {
                total: Number(res.total || incoming.length),
                page: 1,
                limit: Number(res.limit || RECORDS_PAGE_LIMIT),
                lists: incoming
            }
            recordsPage.value = 1
        }
    } catch (err: any) {
        if (seq === recordsSeq) {
            if (!append) {
                records.value = { total: 0, page: 1, limit: RECORDS_PAGE_LIMIT, lists: [] }
            }
            toast.error(String(err?.message || '名单加载失败'))
        }
    } finally {
        if (seq === recordsSeq) {
            recordsLoading.value = false
            recordsLoadingMore.value = false
        }
    }
}

function selectFilterRound(id: number): void {
    if (filterRoundId.value === id) return
    filterRoundId.value = Number(id) || 0
    recordsPage.value = 1
    void loadRecords(false)
}

function setOnlyWinner(value: boolean): void {
    if (onlyWinner.value === value) return
    onlyWinner.value = value
    recordsPage.value = 1
    void loadRecords(false)
}

async function verifyClaim(codeInput?: string, rowId = 0): Promise<void> {
    if (verifying.value || verifyingRowId.value) return
    const code = sanitizeClaimCode(String(codeInput ?? claimCodeInput.value ?? ''))
    if (code.length !== 4) {
        toast.info('请输入 4 位数字领奖码')
        return
    }
    if (rowId > 0) verifyingRowId.value = rowId
    else verifying.value = true
    verifyNotice.value = null
    try {
        const res = await interactStaffVerifyPrize({
            order_id: orderId.value,
            claim_code: code
        })
        if (res && res.ok) {
            verifyResult.value = res
            if (rowId <= 0) claimCodeInput.value = ''
            haptic('medium')
            toast.success(String(res.message || '核销成功'))
            await loadRecords(false)
        } else {
            const errCode = String(res?.code || '')
            const friendlyMsg = String(res?.message || controlErrorText(errCode || 'VERIFY_FAILED'))
            if (errCode === 'ALREADY_VERIFIED') {
                const rawRes: any = res || {}
                const rec: any = res?.record || {}
                const verifiedAt = Number(rawRes.verified_at || rec.prize_verified_at || rec.verified_at || 0)
                const verifier = verifierTypeLabel(
                    String(rawRes.verified_by_type || rec.prize_verified_by_type || '')
                )
                const parts: string[] = []
                if (res?.guest?.display_nickname) parts.push(String(res.guest.display_nickname))
                if (verifier) parts.push(`${verifier}核销`)
                if (verifiedAt > 0) parts.push(formatDate(verifiedAt, 'MM.DD HH:mm'))
                verifyResult.value = null
                verifyNotice.value = {
                    title: friendlyMsg,
                    detail: parts.join(' · ')
                }
            }
            toast.error(friendlyMsg)
            if (rowId <= 0) {
                await loadRecords(false)
            }
        }
    } catch (err: any) {
        toast.error(String(err?.message || '核销失败'))
    } finally {
        verifying.value = false
        verifyingRowId.value = 0
    }
}

function confirmVerifyRow(row: InteractRecordItemDto): void {
    if (!row.claim_code) return
    uni.showModal({
        title: '确认核销',
        content: `确认核销 ${recordNickname(row)} 的领奖码 ${row.claim_code}？`,
        confirmText: '核销',
        success: (res) => {
            if (res.confirm) void verifyClaim(row.claim_code, row.id)
        }
    })
}

function copyWinnersSummary(): void {
    const text = buildWinnersSummaryText({
        coupleNames: coupleNames.value,
        modeLabel: modeLabel.value,
        roundTitle: currentFilterRoundTitle.value,
        records: records.value.lists || [],
        roundMap: roundMap.value
    })
    copyText(text, '中奖名单已复制')
}

watch(rounds, () => {
    ensureSelectedRound()
})

onShareAppMessage((res: any) => {
    suppressNextHideDisconnect = true
    const dataset = res?.from === 'button' ? res?.target?.dataset || {} : {}
    const configId = Number(config.value?.id || 0)
    if (dataset.shareKind === 'interact_guest' && configId > 0) {
        return {
            title: `${coupleNames.value} 邀请你参与婚礼现场互动`,
            path: `/packages/pkg-wedding/pages/interact-shake/index?config_id=${configId}`
        }
    }
    return {
        title: `${coupleNames.value} 现场互动`,
        path: `/packages/pkg-wedding/pages/interact-console/interact-console?order_id=${orderId.value}`
    }
})

onLoad((options: any) => {
    orderId.value = Number(options?.order_id || 0)
    const tab = String(options?.tab || '')
    activeTab.value = tab === 'links' || tab === 'winners' ? (tab as ConsoleTab) : 'control'
    pageVisible.value = true
    screenKeep.enable()
    void bootstrap()
})

onShow(() => {
    pageVisible.value = true
    clearHideDisconnectTimer()
    screenKeep.enable()
    if (firstShow) {
        firstShow = false
        return
    }
    if (boot.value) {
        startTick()
        if (!socket.connected.value) {
            pollFailCount.value = 0
            pollPaused.value = false
            void reloadBoot(true)
        }
    } else if (orderId.value > 0 && !loading.value) {
        void bootstrap()
    }
})

onHide(() => {
    pageVisible.value = false
    stopTick()
    screenKeep.disable()
    const graceMs = suppressNextHideDisconnect ? HIDE_SUPPRESSED_GRACE_MS : HIDE_DISCONNECT_GRACE_MS
    suppressNextHideDisconnect = false
    clearHideDisconnectTimer()
    hideDisconnectTimer = setTimeout(() => {
        hideDisconnectTimer = null
        if (pageVisible.value) return
        socket.disconnect()
        stopPolling()
    }, graceMs)
})

onUnload(() => {
    pageVisible.value = false
    clearHideDisconnectTimer()
    socket.destroy()
    stopPolling()
    stopTick()
    screenKeep.disable()
})
</script>

<style lang="scss" scoped>
.nav-backdrop {
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    z-index: 90;
    background: var(--c-stage-bg-top);
    border-bottom: 1rpx solid var(--c-stage-line);
}

.stage {
    min-height: 100vh;
    background: linear-gradient(180deg, var(--c-stage-bg-top) 0%, var(--c-stage-bg) 32%, var(--c-stage-bg) 100%);
    color: var(--c-stage-ink);
}

.state {
    padding: var(--sp-4);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.state--center {
    padding-top: var(--sp-7);
    align-items: center;
    text-align: center;
}

.state__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.state__desc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.state__hint {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.state__btn {
    margin-top: var(--sp-2);
    min-height: 80rpx;
    padding: 0 var(--sp-5);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.state__btn-text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}

.sk {
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
}

.sk--head {
    height: 96rpx;
}

.sk--card {
    height: 280rpx;
}

.head {
    padding: var(--sp-2) var(--page-gutter) var(--sp-3);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.head__left {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.head__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.head__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.head__meta-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.head__badges {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.pill-status {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8rpx;
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.pill-status__dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success);
}

.pill-status.is-poll .pill-status__dot {
    background: var(--c-stage-gold);
}

.pill-status.is-offline .pill-status__dot {
    background: var(--c-stage-danger);
}

.pill-status.is-keep {
    border-color: var(--c-stage-gold-border);
    background: var(--c-stage-gold-bg);
}

.pill-status__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.pill-status.is-keep .pill-status__text {
    color: var(--c-stage-gold-soft);
}

.dock-top {
    position: sticky;
    z-index: 25;
    padding: var(--sp-2) var(--page-gutter);
    background: var(--c-stage-dock-bg);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
}

.seg {
    display: flex;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}

.seg__item {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}

.seg__item.is-on {
    background: var(--c-stage-gold-grad);
}

.seg__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.seg__item.is-on .seg__text {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.body {
    padding: var(--sp-3) var(--page-gutter) 0;
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.reconnect-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-danger-bg);
    border: 1rpx solid var(--c-stage-danger-border);
}

.reconnect-banner__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.reconnect-banner__title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-danger);
}

.reconnect-banner__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.pane {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.card {
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    border-radius: var(--r-lg);
    padding: var(--sp-4);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.sec-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.card__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.card__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.quiet {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.hint {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
}

.switch-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-3);
}

.switch-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.toggle-hit {
    min-height: 72rpx;
    min-width: 104rpx;
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-shrink: 0;
}

.toggle {
    width: 96rpx;
    height: 52rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    padding: 4rpx;
    display: flex;
    align-items: center;
    flex-shrink: 0;
}

.toggle__knob {
    width: 40rpx;
    height: 40rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-ink-2);
    transition: transform var(--dur-base) var(--ease-out);
}

.toggle.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
    justify-content: flex-end;
}

.toggle.is-on .toggle__knob {
    background: var(--c-stage-gold-soft);
}

.mode-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.mode-seg {
    display: flex;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    flex: 1;
}

.mode-seg__item {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}

.mode-seg__item.is-on {
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
}

.mode-seg__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.mode-seg__item.is-on .mode-seg__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.ghost-btn {
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-danger-bg);
    border: 1rpx solid var(--c-stage-danger-border);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.ghost-btn__text {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-danger);
}

.stage-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.phase-badge {
    padding: 8rpx var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
}

.phase-badge__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-2);
}

.phase-badge.is-countdown,
.phase-badge.is-preparing {
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}

.phase-badge.is-countdown .phase-badge__text,
.phase-badge.is-preparing .phase-badge__text {
    color: var(--c-stage-warning);
}

.phase-badge.is-running {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}

.phase-badge.is-running .phase-badge__text {
    color: var(--c-stage-gold-soft);
}

.phase-badge.is-settling,
.phase-badge.is-draining,
.phase-badge.is-locked {
    background: var(--c-stage-info-bg);
    border-color: var(--c-stage-info-border);
}

.phase-badge.is-settling .phase-badge__text,
.phase-badge.is-draining .phase-badge__text,
.phase-badge.is-locked .phase-badge__text {
    color: var(--c-stage-info);
}

.phase-badge.is-finished {
    background: var(--c-stage-success-bg);
    border-color: var(--c-stage-success-border);
}

.phase-badge.is-finished .phase-badge__text {
    color: var(--c-stage-success);
}

.phase-badge.is-cancelled,
.phase-badge.is-anomaly {
    background: var(--c-stage-danger-bg);
    border-color: var(--c-stage-danger-border);
}

.phase-badge.is-cancelled .phase-badge__text,
.phase-badge.is-anomaly .phase-badge__text {
    color: var(--c-stage-danger);
}

.tag {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}

.tag.is-reh {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}

.stage-card__round {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.stage-card__prize {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.stage-clock {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6rpx;
    padding: var(--sp-3) 0;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.stage-clock__label {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.stage-clock__num-wrap {
    display: flex;
    align-items: baseline;
    gap: var(--sp-1);
}

.stage-clock__num {
    font-size: var(--fs-number);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    line-height: 1;
}

.stage-clock__unit {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
}

.stage-clock__idle {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-2);
}

.metrics {
    display: flex;
    gap: var(--sp-2);
}

.metric {
    flex: 1;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6rpx;
}

.metric__num {
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.metric__label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.chips-scroll {
    width: 100%;
    white-space: nowrap;
}

.chips-row {
    display: inline-flex;
    align-items: stretch;
    gap: var(--sp-2);
}

.round-chip {
    display: inline-flex;
    flex-direction: column;
    justify-content: center;
    gap: 4rpx;
    min-width: 240rpx;
    max-width: 340rpx;
    min-height: 88rpx;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.round-chip.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.round-chip__title {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.round-chip__status {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.round-chip.is-on .round-chip__title {
    color: var(--c-stage-gold-soft);
}

.round-chip--add {
    align-items: center;
    min-width: 180rpx;
    border-style: dashed;
}

.round-chip__add {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}

.round-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.round-bar__spec {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.round-bar__ops {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    flex-shrink: 0;
}

.ops-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--sp-2);
}

.op-btn {
    min-height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.op-btn--primary {
    grid-column: 1 / -1;
    min-height: 92rpx;
}

.op-btn--gold {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
    box-shadow: var(--shadow-stage-gold);
}

.op-btn--danger {
    background: var(--c-stage-danger-bg);
    border-color: var(--c-stage-danger-border);
}

.op-btn.is-highlight {
    box-shadow: var(--shadow-stage-gold);
    border-color: var(--c-stage-gold-border);
}

.op-btn__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.op-btn__text--dark {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.op-btn__text--danger {
    color: var(--c-stage-danger);
    font-weight: var(--fw-semibold);
}

.is-disabled {
    opacity: 0.42;
}

.scene-row {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.scene-pill {
    flex: 1;
    min-width: 140rpx;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.scene-pill.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.scene-pill__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.scene-pill.is-on .scene-pill__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.tie-notice {
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.tie-notice__text {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
    line-height: 1.5;
}

.rank-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.rank-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.rank-row__no {
    width: 44rpx;
    text-align: center;
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    flex-shrink: 0;
}

.rank-row__avatar {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    flex-shrink: 0;
}

.rank-row__avatar--fallback {
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1rpx solid var(--c-stage-gold-border);
}

.rank-row__avatar-t {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rank-row__info {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.rank-row__name {
    min-width: 0;
    flex-shrink: 1;
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
}

.rank-row__tie-tag {
    flex-shrink: 0;
    padding: 4rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.rank-row__score {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    flex-shrink: 0;
}

.rank-empty {
    padding: var(--sp-4) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    display: flex;
    align-items: center;
    justify-content: center;
}

.rank-empty__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.mini-btn {
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}

.mini-btn--gold {
    background: var(--c-stage-gold-grad);
    border-color: transparent;
}

.mini-btn--danger {
    background: var(--c-stage-danger-bg);
    border-color: var(--c-stage-danger-border);
}

.mini-btn__text {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.mini-btn__text--dark {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.mini-btn__text--danger {
    color: var(--c-stage-danger);
    font-weight: var(--fw-semibold);
}

.precheck-summary {
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
}

.precheck-summary.is-ok {
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}

.precheck-summary.is-warn {
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
}

.precheck-summary__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.precheck-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.precheck-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.precheck-row__dot {
    width: 14rpx;
    height: 14rpx;
    border-radius: var(--r-pill);
    flex-shrink: 0;
}

.precheck-row__dot.is-ok {
    background: var(--c-stage-success);
}

.precheck-row__dot.is-bad {
    background: var(--c-stage-danger);
}

.precheck-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2rpx;
}

.precheck-row__label {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.precheck-row__detail {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.precheck-row__state {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    flex-shrink: 0;
}

.precheck-row__state.is-ok {
    color: var(--c-stage-success);
}

.precheck-row__state.is-bad {
    color: var(--c-stage-danger);
}

.pad-state {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
}

.pad-state.is-ok {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}

.pad-state.is-bad {
    color: var(--c-stage-danger);
    background: var(--c-stage-danger-bg);
    border: 1rpx solid var(--c-stage-danger-border);
}

.pad-digits {
    display: grid;
    grid-template-columns: repeat(8, minmax(0, 1fr));
    gap: var(--sp-1);
}

.pad-digit {
    height: 76rpx;
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    display: flex;
    align-items: center;
    justify-content: center;
}

.pad-digit.is-expired {
    opacity: 0.45;
}

.pad-digit__ch {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.pad-empty {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.pad-expire {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.btn-row {
    display: flex;
    gap: var(--sp-2);
}

.btn-row > .op-btn {
    flex: 1;
}

.link-box {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.link-box__url {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
    word-break: break-all;
    line-height: 1.5;
}

.slave-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
}

.slave-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.slave-row__label {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.slave-row__url {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.share-btn {
    margin: 0;
    min-height: 84rpx;
    padding: 0 var(--sp-4);
    border-radius: var(--r-md);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-2);
    line-height: 1.2;
    color: var(--c-stage-gold-soft);
}

.share-btn::after {
    border: none;
}

.share-btn__text {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.qr-area {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    min-height: 280rpx;
}

.qr-frame {
    padding: 20rpx;
    border-radius: var(--r-md);
    background: #ffffff;
    display: flex;
    align-items: center;
    justify-content: center;
}

.qr-img {
    width: 320rpx;
    height: 320rpx;
    display: block;
    background: #ffffff;
}

.qr-placeholder {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-3);
    text-align: center;
}

.qr-placeholder__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-2);
}

.qr-placeholder__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.config-head__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}

.config-body {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    padding-top: var(--sp-1);
}

.config-block {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.config-block__label {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.config-pills {
    display: flex;
    gap: var(--sp-2);
}

.config-pill {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: center;
}

.config-pill.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.config-pill__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.config-pill.is-on .config-pill__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.theme-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--sp-2);
}

.theme-pill {
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.theme-pill.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.theme-pill__dot {
    width: 24rpx;
    height: 24rpx;
    border-radius: var(--r-pill);
    border: 1rpx solid rgba(255, 255, 255, 0.35);
    flex-shrink: 0;
}

.theme-pill__text {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.theme-pill.is-on .theme-pill__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.verify-row {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.verify-input {
    flex: 1;
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    letter-spacing: 4rpx;
}

.verify-btn {
    min-width: 180rpx;
}

.receipt {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
    display: flex;
    flex-direction: column;
    gap: 6rpx;
}

.receipt--warn {
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}

.receipt__head {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    color: var(--c-stage-success);
}

.receipt__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-success);
}

.receipt__warn-title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-warning);
}

.receipt__name {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.receipt__meta {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.receipt__status {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-success);
}

.filter-chip {
    display: inline-flex;
    align-items: center;
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.filter-chip.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.filter-chip__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
    white-space: nowrap;
}

.filter-chip.is-on .filter-chip__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.filter-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    flex-wrap: wrap;
}

.scope-seg {
    display: flex;
    padding: 4rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.scope-seg__item {
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}

.scope-seg__item.is-on {
    background: var(--c-stage-gold-bg-strong);
}

.scope-seg__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.scope-seg__item.is-on .scope-seg__text {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.filter-ops {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.record-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.record-row {
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.record-row__head {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.record-row__rank {
    width: 56rpx;
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    flex-shrink: 0;
}

.record-row__avatar {
    width: 52rpx;
    height: 52rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    flex-shrink: 0;
}

.record-row__avatar--fallback {
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1rpx solid var(--c-stage-gold-border);
}

.record-row__avatar-t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.record-row__name {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}

.record-row__score {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    flex-shrink: 0;
}

.record-row__meta {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.record-row__meta-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.record-row__foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}

.record-row__code-wrap {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    min-width: 0;
}

.record-row__code {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    letter-spacing: 2rpx;
}

.record-row__tag {
    padding: 6rpx var(--sp-2);
    border-radius: var(--r-pill);
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
}

.record-row__tag.is-ok {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
}

.record-row__tag.is-warn {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
}

.record-row__tag.is-muted {
    color: var(--c-stage-ink-2);
    background: var(--c-stage-surface);
}

.load-more-btn {
    margin-top: var(--sp-1);
    width: 100%;
}

.list-end {
    text-align: center;
    padding: var(--sp-2) 0 0;
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.round-sheet {
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    max-height: 68vh;
    overflow-y: auto;
    padding-bottom: 120rpx;
}

.field {
    display: flex;
    flex-direction: column;
    gap: var(--sp-1);
}

.field-row {
    display: flex;
    gap: var(--sp-2);
}

.field--half {
    flex: 1;
    min-width: 0;
}

.field__label {
    font-size: var(--fs-xs);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}

.field__input {
    height: 84rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
}

.sheet-switch {
    display: flex;
    align-items: center;
    justify-content: space-between;
    min-height: 84rpx;
    padding: var(--sp-1) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.sheet-foot {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}

.sheet-foot__del {
    min-width: 168rpx;
}

.sheet-foot__submit {
    flex: 1;
}

.stage-card__badges {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    flex-wrap: wrap;
}

.game-badge {
    display: inline-flex;
    align-items: center;
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.round-chip__sub-row {
    display: flex;
    align-items: center;
    gap: 10rpx;
}

.round-chip__game {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
}

.op-btn--pick {
    background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
    border-color: rgba(251, 113, 133, 0.55);
}

.op-btn__text--pick {
    color: #fff;
    font-weight: var(--fw-semibold);
}

.table-win-list {
    display: flex;
    flex-wrap: wrap;
    gap: var(--sp-2);
}

.table-win-pill {
    padding: 14rpx 28rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
}

.table-win-pill__text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.record-row__game-tag {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.game-picker-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--sp-2);
}

.game-picker-chip {
    padding: 16rpx 12rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4rpx;
}

.game-picker-chip.is-on {
    background: var(--c-stage-gold-bg-strong);
    border-color: var(--c-stage-gold-border);
}

.game-picker-chip__name {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.game-picker-chip.is-on .game-picker-chip__name {
    color: var(--c-stage-gold-soft);
}

.game-picker-chip__tag {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.mode-seg {
    display: flex;
    gap: var(--sp-1);
    padding: 6rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.mode-seg__item {
    flex: 1;
    min-height: 72rpx;
    border-radius: var(--r-sm);
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 8rpx;
}

.mode-seg__item.is-on {
    background: var(--c-stage-gold-grad);
}

.mode-seg__text {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
    text-align: center;
}

.mode-seg__item.is-on .mode-seg__text {
    color: var(--c-stage-on-gold);
    font-weight: var(--fw-semibold);
}

.field__hint {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}

.rps-console {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}

.rps-status-bar {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.rps-stat {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4rpx;
}

.rps-stat__num {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}

.rps-stat__label {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}

.rps-move-title {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
    margin-top: 4rpx;
}

.rps-move-title.is-locked-tip {
    color: var(--c-stage-gold-soft);
    font-weight: var(--fw-semibold);
}

.rps-move-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: var(--sp-2);
}

.rps-move-btn {
    position: relative;
    min-height: 112rpx;
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4rpx;
}

.rps-move-btn.is-random {
    background: var(--c-stage-gold-bg-strong);
}

.rps-move-btn.is-locked {
    background: linear-gradient(155deg, rgba(234, 209, 157, 0.32) 0%, rgba(200, 160, 86, 0.2) 100%);
    border: 2rpx solid var(--c-stage-gold-soft);
    box-shadow: 0 0 22rpx rgba(219, 185, 119, 0.36);
}

.rps-move-btn__badge {
    position: absolute;
    top: -12rpx;
    right: -6rpx;
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    font-size: 18rpx;
    font-weight: var(--fw-semibold);
    line-height: 1.3;
}

.rps-move-btn.is-disabled {
    opacity: 0.4;
}

.rps-move-btn__icon {
    font-size: 38rpx;
    line-height: 1;
}

.rps-move-btn__label {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}

.blessing-admin-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    max-height: 520rpx;
    overflow-y: auto;
}

.blessing-admin-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}

.blessing-admin-row.is-hidden {
    opacity: 0.48;
}

.blessing-admin-row__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 8rpx;
}

.blessing-admin-row__head {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}

.blessing-admin-row__nick {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    max-width: 240rpx;
}

.blessing-admin-row__status {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
    background: var(--c-stage-surface);
}

.blessing-admin-row__status.is-approved {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
}

.blessing-admin-row__status.is-pending {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
}

.blessing-admin-row__content {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink);
    line-height: 1.45;
    word-break: break-all;
}

.blessing-admin-row__img {
    width: 120rpx;
    height: 120rpx;
    border-radius: var(--r-sm);
    background: var(--c-stage-surface);
}

.foot-space {
    height: calc(var(--sp-6) + var(--safe-bottom));
}
.v12-live { padding-bottom:calc(144rpx + var(--safe-bottom)); }
.v12-program .chips-scroll { display:none; }
.v12-actions { position:fixed; z-index:34; left:0; right:0; bottom:0; display:flex; gap:16rpx; background:var(--c-stage-dock-bg); padding:18rpx var(--page-gutter) calc(18rpx + var(--safe-bottom)); box-shadow:var(--shadow-stage-dock); }
.v12-main,.v12-more { border-radius:24rpx; line-height:var(--interact-action); font-size:30rpx; font-weight:600; }
.v12-main { flex:1; width:100%; background:var(--c-stage-gold-grad); color:var(--c-stage-on-gold); }
.v12-more { background:var(--c-stage-surface-2); color:var(--c-stage-ink); }
.v12-main[disabled] { color:var(--c-stage-ink-2); background:var(--c-stage-surface-2); }
</style>
