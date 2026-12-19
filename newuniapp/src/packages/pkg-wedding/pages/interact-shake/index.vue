<template>
    <page-shell
        title="婚礼现场互动"
        bg="transparent"
        :show-back="true"
        nav-variant="transparent"
        nav-tone="light"
        :nav-capsule-avoid="true"
    >
        <view class="stage" :class="`theme-${skinTheme}`" :style="{ paddingTop: navPx + 'px' }">
            <view class="stage-glow" />
            <view class="stage-glow stage-glow--bottom" />

            <!-- 致命错误：非微信端 / 鉴权失败 -->
            <view v-if="fatalError" class="panel panel--center">
                <text class="panel__eyebrow">LIVE INTERACT</text>
                <text class="panel__title">{{ fatalTitle }}</text>
                <text class="panel__desc">{{ fatalError }}</text>
                <view v-if="canRetry" class="cta press-spring" @tap="bootstrap">
                    <text class="cta__text">重新加载</text>
                </view>
            </view>

            <view v-else-if="loading" class="panel panel--center">
                <text class="panel__eyebrow">LIVE INTERACT</text>
                <text class="panel__title">正在进入互动现场</text>
                <view class="sk sk--line" />
                <view class="sk sk--btn" />
            </view>

            <!-- 无参入场大厅：扫码入场 + 我的/最近现场 -->
            <view v-else-if="entryHubMode" class="hub">
                <view class="panel panel--hero hub-hero">
                    <text class="panel__eyebrow">LIVE INTERACT</text>
                    <text class="panel__title">婚礼现场互动</text>
                    <view class="cta hub-scan-btn press-spring" @tap="handleScanInteractCode">
                        <tn-icon name="scan" :size="30" />
                        <text class="cta__text">扫描大屏二维码加入</text>
                    </view>
                </view>

                <view v-if="myRoomsLoading && myRooms.length === 0" class="panel hub-sk">
                    <view class="sk sk--line" />
                    <view class="sk sk--line" />
                </view>

                <view v-else-if="myRooms.length > 0" class="hub-rooms">
                    <view class="hub-rooms__head">
                        <text class="hub-rooms__title">我的婚礼与最近现场</text>
                    </view>
                    <view class="hub-rooms__list">
                        <view
                            v-for="room in myRooms"
                            :key="room.config_id"
                            class="hub-room press-spring"
                            @tap="enterRoomFromHub(room.config_id, room.order_id)"
                        >
                            <view class="hub-room__top">
                                <text class="hub-room__title ellipsis">{{
                                    room.title || `互动现场 #${room.config_id}`
                                }}</text>
                                <view class="hub-room__tags">
                                    <text v-if="room.is_my_wedding" class="tag tag--game">我的婚礼</text>
                                    <text v-if="room.is_rehearsal" class="tag tag--warn">彩排中</text>
                                </view>
                            </view>
                            <view v-if="room.wedding_date || room.venue" class="hub-room__meta">
                                <text v-if="room.wedding_date" class="hub-room__meta-t">{{
                                    room.wedding_date
                                }}</text>
                                <text v-if="room.venue" class="hub-room__meta-t ellipsis">{{
                                    room.venue
                                }}</text>
                            </view>
                            <view class="hub-room__foot">
                                <view class="hub-room__badges">
                                    <text v-if="room.won_count > 0" class="hub-room__won t-num"
                                        >已中奖 {{ room.won_count }} 次</text
                                    >
                                    <text v-else-if="room.round_count > 0" class="hub-room__rounds t-num"
                                        >共 {{ room.round_count }} 轮互动</text
                                    >
                                </view>
                                <view class="hub-room__enter">
                                    <text class="hub-room__enter-t">进入现场</text>
                                    <tn-icon name="right" :size="20" />
                                </view>
                            </view>
                        </view>
                    </view>
                </view>

                <view v-else class="panel hub-empty">
                    <template v-if="myRoomsError">
                        <text class="panel__title hub-empty__title">互动现场记录暂未拉取到</text>
                        <text class="panel__desc hub-empty__desc"
                            >可先扫描现场大屏二维码直接入场，或点击下方重新加载</text
                        >
                        <view class="cta press-spring" @tap="loadEntryHubRooms">
                            <text class="cta__text">重新加载</text>
                        </view>
                    </template>
                    <template v-else>
                        <text class="panel__title hub-empty__title">还没有参与过的互动现场</text>
                        <text class="panel__desc hub-empty__desc"
                            >到达婚礼现场后点击上方扫码加入，参与记录与中奖领奖码会自动保存在这里</text
                        >
                    </template>
                </view>
            </view>

            <template v-else>
                <!-- 顶部状态条 -->
                <view v-if="phase !== 'running' || activeGameType !== 'heartbeat_stop'" class="head">
                    <view class="head__left">
                        <view v-if="roundHeaderTitle || isRehearsal || activeGameType !== 'shake'" class="head__title-row">
                            <text v-if="roundHeaderTitle" class="head__title ellipsis">{{ roundHeaderTitle }}</text>
                            <text v-if="activeGameType !== 'shake'" class="tag tag--game">{{
                                activeGameMeta.shortLabel
                            }}</text>
                            <text v-if="isRehearsal" class="tag tag--warn">彩排</text>
                        </view>
                        <view v-if="nicknameLabel || joinedCount > 0" class="head__meta">
                            <text v-if="nicknameLabel" class="head__nick ellipsis">{{ nicknameLabel }}</text>
                            <text v-if="joinedCount > 0" class="head__count t-num">本轮已报名 {{ joinedCount }} 人</text>
                        </view>
                    </view>
                    <view class="head__status" :class="{ 'is-live': phase === 'running' }">
                        <view class="dot" :class="{ 'is-on': socketConnected }" />
                        <text class="head__status-t">{{ phaseLabel }}</text>
                    </view>
                </view>

                <!-- 全部轮次与我的领奖码快捷入口栏 -->
                <view
                    v-if="authResult && !awaitingSpotlight && (phase === 'waiting' || phase === 'finished') && (myVouchers.length || finishedRoundCount)"
                    class="history-bar press-spring"
                    :class="{ 'is-won': myVouchers.length > 0 }"
                    @tap="openHistorySheet(myVouchers.length > 0 ? 'vouchers' : 'rounds')"
                >
                    <view class="history-bar__left">
                        <template v-if="myVouchers.length > 0">
                            <view class="history-bar__badge">
                                <text class="history-bar__badge-t">我的领奖码 ({{ myVouchers.length }})</text>
                            </view>
                            <text class="history-bar__code t-num">· {{ myVouchers[0].claim_code }}</text>
                        </template>
                        <template v-else>
                            <text class="history-bar__title">全部轮次获奖</text>
                            <text v-if="finishedRoundCount > 0" class="history-bar__sub t-num"
                                >已开奖 {{ finishedRoundCount }} 轮</text
                            >
                        </template>
                    </view>
                    <view class="history-bar__right">
                        <text class="history-bar__action">查看</text>
                        <tn-icon name="right" :size="20" />
                    </view>
                </view>

                <!-- 等待厅 / 入场资料 -->
                <view v-if="waitingForOpening" class="panel panel--center">
                    <text class="panel__title">等待下一轮开放</text>
                    <text class="panel__desc">主持人开放报名后，可在这里选择参加。</text>
                    <view class="cta press-spring" @tap="syncStateFromHttp">刷新现场</view>
                </view>
                <template v-else-if="phase === 'waiting' || phase === 'idle'">
                    <GuestInvitation v-if="!joinedRoundId" :photo="authResult?.bg_image_url" :names="authResult?.couple_names" :date="authResult?.service_date" />
                    <view class="panel panel--hero">
                        <view class="panel__head-row">
                            <text class="panel__eyebrow">{{ activeGameMeta.sceneTag }}</text>
                            <view v-if="joinedRoundId > 0" class="ready-pill">
                                <view class="ready-pill__dot" />
                                <text class="ready-pill__text">已报名</text>
                            </view>
                        </view>

                        <text class="panel__title">{{ waitingTitle }}</text>
                        <text v-if="roundPrizeName && activeGameType !== 'light_together'" class="v12-prize">本轮礼物 · {{ roundPrizeName }}</text>
                        <text class="panel__desc">{{ waitingDesc }}</text>
                        <picker v-if="!joinedRoundId && tableOptions.length" :range="tableOptions" @change="onTableSelect">
                            <view class="v12-picker">{{ tableNo ? '我的桌号 · ' + tableNo + ' 桌' : '请选择所在桌号' }}　⌄</view>
                        </picker>

                        <!-- 入场资料表单（仅未加入时） -->
                        <view v-if="joinedRoundId <= 0" class="join-form">
                            <template v-if="joinMode !== 'quick_join' && !hasJoinedOnce">
                                <button
                                    class="avatar-btn"
                                    open-type="chooseAvatar"
                                    @chooseavatar="onChooseAvatar"
                                >
                                    <image
                                        v-if="avatarPreview"
                                        class="avatar-btn__img"
                                        :class="{ 'is-pending': avatarAuditPending }"
                                        :src="avatarPreview"
                                        mode="aspectFill"
                                    />
                                    <view v-else class="avatar-btn__placeholder">
                                        <tn-icon name="camera-fill" :size="40" />
                                    </view>
                                    <view v-if="avatarAuditPending" class="avatar-btn__pending">
                                        <text class="avatar-btn__pending-t">审核中</text>
                                    </view>
                                    <view v-else class="avatar-btn__badge">
                                        <tn-icon name="camera-fill" :size="20" />
                                    </view>
                                </button>
                                <text v-if="avatarAuditPending" class="join-form__hint">
                                    头像审核中 · 通过后自动展示在大屏
                                </text>

                                <input
                                    v-model="nicknameInput"
                                    class="nick-input"
                                    type="nickname"
                                    maxlength="24"
                                    placeholder="输入昵称（留空自动分配）"
                                    placeholder-class="nick-input__ph"
                                />
                            </template>

                            <view
                                class="cta press-spring"
                                :class="{ 'is-busy': joining }"
                                @tap="handleJoin"
                            >
                                <text class="cta__text">{{ joinButtonText }}</text>
                            </view>
                        </view>

                        <!-- 已入场身份徽章条 -->
                        <view v-else class="joined-card">
                            <view class="joined-card__profile">
                                <view class="joined-card__avatar-wrap">
                                    <image
                                        v-if="avatarPreview"
                                        class="joined-card__avatar"
                                        :class="{ 'is-pending': avatarAuditPending }"
                                        :src="avatarPreview"
                                        mode="aspectFill"
                                    />
                                    <view v-else class="joined-card__avatar joined-card__avatar--init">
                                        <text class="joined-card__init">{{ guestInitial }}</text>
                                    </view>
                                    <text v-if="avatarAuditPending" class="joined-card__pending">审核中</text>
                                </view>
                                <view class="joined-card__info">
                                    <text class="joined-card__name ellipsis">{{
                                        guestProfile?.display_nickname || '已入场宾客'
                                    }}</text>
                                    <text class="joined-card__sub">{{ joinedSubText }}</text>
                                </view>
                            </view>
                        </view>

                        <!-- 我的领奖码快捷卡 -->
                        <view
                            v-if="myVouchers.length > 0 && phase === 'waiting'"
                            class="voucher-inline press-spring"
                            @tap="openHistorySheet('vouchers')"
                        >
                            <view class="voucher-inline__left">
                                <view class="voucher-inline__title-row">
                                    <text class="voucher-inline__label">我的领奖码</text>
                                    <text v-if="myVouchers.length > 1" class="voucher-inline__count t-num"
                                        >共 {{ myVouchers.length }} 项</text
                                    >
                                </view>
                                <text v-if="myVouchers[0].prize_name" class="voucher-inline__prize ellipsis">{{
                                    myVouchers[0].prize_name
                                }}</text>
                            </view>
                            <view class="voucher-inline__right">
                                <text class="voucher-inline__code t-num">{{ myVouchers[0].claim_code }}</text>
                                <tn-icon name="right" :size="20" />
                            </view>
                        </view>
                    </view>

                    <!-- 大屏星河抽奖 · 候奖集福气互动卡 -->
                    <GuestLuckyDraw
                        v-if="activeGameType === 'lucky_draw'"
                        phase="waiting"
                        :game-config="activeGameConfig"
                        :game-state="activeGameState"
                        :round-title="roundHeaderTitle"
                        :prize-name="roundPrizeName"
                        :guest-nickname="guestProfile?.display_nickname"
                        :guest-avatar="avatarPreview"
                        :joined="joinedRoundId > 0"
                        @bless-tap="handleLuckyBlessTap"
                    />

                    <GuestPractice v-if="joinedRoundId && activeGameType !== 'shake' && activeGameType !== 'lucky_draw'"
                        :key="joinedRoundId" :game="activeGameType" :config="activeGameConfig" />
                    <!-- 提前练手卡片（仅摇一摇玩法，本地热身不计入正式成绩） -->
                    <view
                        v-if="activeGameType === 'shake'"
                        class="warmup-card"
                        :class="{ 'is-active': warmupActive, 'is-pulse': warmupPulse }"
                    >
                        <view class="warmup-card__head" @tap="toggleWarmup">
                            <view class="warmup-card__title-wrap">
                                <view class="warmup-card__title-row">
                                    <text class="warmup-card__title">提前练手</text>
                                    <text class="warmup-card__badge">本地热身</text>
                                </view>
                                <text v-if="warmupActive" class="warmup-card__sub">
                                    正在检测摇动 · 开赛时自动清零切换
                                </text>
                            </view>
                            <view
                                class="warmup-toggle press-spring"
                                :class="{ 'is-on': warmupActive }"
                                @tap.stop="toggleWarmup"
                            >
                                <text class="warmup-toggle__text">{{ warmupActive ? '停止' : '开启' }}</text>
                            </view>
                        </view>

                        <view v-if="warmupActive" class="warmup-stage">
                            <view class="warmup-orb" :class="{ 'is-pulse': warmupPulse }">
                                <view class="warmup-orb__ring" />
                                <view class="warmup-orb__core">
                                    <text class="warmup-orb__num t-num">{{ warmupCount }}</text>
                                    <text class="warmup-orb__unit">次</text>
                                </view>
                            </view>

                            <view class="warmup-stage__meta">
                                <text class="warmup-stage__tier">{{ warmupTierLabel }}</text>
                                <view class="warmup-stage__actions">
                                    <text v-if="warmupBest > 0" class="warmup-stage__best t-num">最高 {{ warmupBest }}</text>
                                    <view
                                        v-if="warmupCount > 0"
                                        class="warmup-reset press-spring"
                                        @tap="resetWarmup"
                                    >
                                        <text class="warmup-reset__t">清零</text>
                                    </view>
                                </view>
                            </view>

                            <view v-if="sensorError" class="sensor-alert">
                                <text class="sensor-alert__t">{{ sensorError }}</text>
                                <view class="sensor-alert__btn press-spring" @tap="retrySensors">
                                    <text class="sensor-alert__btn-t">重试启用传感器</text>
                                </view>
                            </view>
                        </view>
                    </view>
                </template>

                <!-- 准备 / 倒计时全屏大字 -->
                <view v-else-if="phase === 'preparing' || phase === 'countdown'" class="countdown-layer">
                    <text class="countdown-layer__eyebrow">{{
                        isPreparingStage ? 'GET READY' : 'COUNTDOWN'
                    }}</text>
                    <view class="countdown-orb">
                        <view class="countdown-orb__halo countdown-orb__halo--outer" />
                        <view class="countdown-orb__halo countdown-orb__halo--inner" />
                        <text v-if="isPreparingStage" class="countdown-layer__ready">准备</text>
                        <text v-else class="countdown-layer__num t-num">{{ countdownLabel }}</text>
                    </view>
                    <text class="countdown-layer__hint">{{ countdownHint }}</text>
                    <view
                        v-if="joinedRoundId <= 0"
                        class="cta countdown-layer__cta press-spring"
                        :class="{ 'is-busy': joining }"
                        @tap="handleJoin"
                    >
                        <text class="cta__text">{{ joinButtonText }}</text>
                    </view>
                </view>

                <GuestLightTogether
                    v-else-if="activeGameType === 'light_together' && (phase === 'running' || phase === 'finished')"
                    :key="activeTuple?.run_instance_id"
                    :run-id="activeTuple?.run_instance_id || ''" :round-id="Number(activeTuple?.round_id || 0)"
                    :ticket="ticket" :joined="joinedRoundId > 0" :finished="phase === 'finished'" :state="activeGameState"
                    :names="authResult?.couple_names" :photo="authResult?.bg_image_url" :date="authResult?.service_date"
                    @next="handleNextRound"
                />
                <view v-else-if="phase === 'running' && !joinedRoundId && activeGameType !== 'rps_knockout'" class="panel panel--center">
                    <text class="panel__eyebrow">观战中</text>
                    <text class="panel__title">本轮已截止</text>
                    <text class="panel__desc">请看向大屏，下一轮开放时可在这里报名。</text>
                </view>
                <GuestLuckyDraw
                    :key="activeTuple?.run_instance_id"
                    v-else-if="phase === 'running' && activeGameType === 'lucky_draw'"
                    phase="running"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :round-title="roundHeaderTitle"
                    :prize-name="roundPrizeName"
                    :guest-nickname="guestProfile?.display_nickname"
                    :guest-avatar="avatarPreview"
                    :joined="joinedRoundId > 0"
                    @bless-tap="handleLuckyBlessTap"
                />

                <GuestRedPacketRain
                    v-else-if="phase === 'running' && activeGameType === 'red_packet_rain'"
                    :key="`rain_${activeTuple?.round_id || 0}_${activeTuple?.run_instance_id || ''}`"
                    :round-id="Number(activeTuple?.round_id || stateMeta?.active_round_id || 0)"
                    :run-instance-id="String(activeTuple?.run_instance_id || stateMeta?.active_run_instance_id || '')"
                    :remaining-sec="raceRemainingSec"
                    :progress="raceProgress"
                    :game-config="activeGameConfig"
                    :round-start-ms="Number(stateMeta?.round_start_ms || 0)"
                    :server-offset-ms="serverOffsetMs"
                    :initial-snapshot="rainSnapshot"
                    :initial-score="liveCount"
                    :ticket="ticket"
                    :ws-connected="socketConnected"
                    :send-game-action="socket.sendGameAction"
                    @score-change="handleRainScoreChange"
                />

                <GuestHeartbeatStop
                    v-else-if="phase === 'running' && activeGameType === 'heartbeat_stop'"
                    :key="`hb_${activeTuple?.round_id || 0}_${activeTuple?.run_instance_id || ''}`"
                    :round-id="Number(activeTuple?.round_id || stateMeta?.active_round_id || 0)"
                    :run-instance-id="String(activeTuple?.run_instance_id || stateMeta?.active_run_instance_id || '')"
                    :round-start-ms="Number(stateMeta?.round_start_ms || 0)"
                    :server-offset-ms="serverOffsetMs"
                    :remaining-sec="raceRemainingSec"
                    :game-config="activeGameConfig"
                    :ticket="ticket"
                    :initial-locked="heartbeatLockedDetail"
                    @locked="handleHeartbeatLocked"
                />

                <GuestRpsKnockout
                    v-else-if="phase === 'running' && activeGameType === 'rps_knockout'"
                    :key="`rps_${activeTuple?.round_id || 0}_${activeTuple?.run_instance_id || ''}`"
                    :round-id="Number(activeTuple?.round_id || stateMeta?.active_round_id || 0)"
                    :run-instance-id="String(activeTuple?.run_instance_id || stateMeta?.active_run_instance_id || '')"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :server-offset-ms="serverOffsetMs"
                    :ticket="ticket"
                />

                <GuestBlessingWall
                    v-else-if="phase === 'running' && activeGameType === 'blessing_wall'"
                    :key="`bw_${activeTuple?.round_id || stateMeta?.active_round_id || 0}`"
                    :round-id="Number(activeTuple?.round_id || stateMeta?.active_round_id || 0)"
                    :game-config="activeGameConfig"
                    :ticket="ticket"
                    :latest-published-blessing="latestPublishedBlessing"
                    :latest-hidden-blessing-id="latestHiddenBlessingId"
                    @blessing-sent="handleBlessingSent"
                />

                <view v-else-if="phase === 'running'" class="race-stage">
                    <view class="race-timer-pill" :class="{ 'is-urgent': raceRemainingSec <= 5 && raceRemainingSec > 0 }">
                        <text class="race-timer-pill__label">剩余时间</text>
                        <text class="race-timer-pill__val t-num">{{ raceRemainingSec }}s</text>
                    </view>

                    <view class="race-orb" :class="{ 'is-pulse': racePulse }">
                        <view class="race-orb__ring race-orb__ring--outer"
                            :style="{ background: 'conic-gradient(var(--c-stage-gold) ' + Math.min(100, Math.round(currentRate * 100 / 16)) + '%, transparent 0)' }" />
                        <view class="race-orb__ring race-orb__ring--mid" />
                        <view class="race-orb__core">
                            <text class="panel__eyebrow">{{ raceRemainingSec <= 5 ? '最后冲刺' : raceProgress < .2 ? '起跑' : '追赶中' }}</text>
                            <text class="race-count t-num">{{ liveCount }}</text>
                            <text class="race-label">已摇动 · {{ currentRate }} 次／秒</text>
                        </view>
                    </view>

                    <view class="v12-chase">
                        <text>{{ rawRank > 0 ? '实时第 ' + rawRank + ' 名' : '排名同步中' }}</text>
                        <text>{{ rawRank === 1 ? '保持领先' : rawRank > 1 ? '再摇 ' + (rankGap + 1) + ' 次超越前一名' : '轻快摇动' }}</text>
                    </view>
                    <view class="race-meter">
                        <view class="race-meter__head">
                            <text class="race-meter__hint">{{ raceEncouragement }}</text>
                            <text class="race-meter__pct t-num">{{ Math.round(raceProgress * 100) }}%</text>
                        </view>
                        <view class="race-progress">
                            <view class="race-progress__bar" :style="{ width: Math.round(raceProgress * 100) + '%' }" />
                        </view>
                    </view>

                    <view v-if="sensorError" class="sensor-alert">
                        <text class="sensor-alert__t">{{ sensorError }}</text>
                        <view class="sensor-alert__btn press-spring" @tap="retrySensors">
                            <text class="sensor-alert__btn-t">重试启用传感器</text>
                        </view>
                    </view>
                </view>

                <!-- 统计中 / 结算中 -->
                <view v-else-if="phase === 'draining' || phase === 'settling'" class="panel panel--center panel--settling">
                    <view class="settling-ring" />
                    <text class="panel__eyebrow">CALCULATING</text>
                    <text class="panel__title">正在汇总全场成绩</text>
                    <text v-if="activeGameType === 'heartbeat_stop'" class="settling-count">{{ heartbeatLockedDetail ? '已定格' : '等待结算' }}</text>
                    <text v-else class="settling-count t-num">{{ frozenCount }} {{ scoreUnit }}</text>
                    <text class="panel__desc">{{ settlingDescText }}</text>
                </view>

                <!-- 作废 / 异常终止页 -->
                <view v-else-if="phase === 'cancelled' || phase === 'anomaly'" class="panel panel--center">
                    <text class="panel__eyebrow">{{
                        phase === 'cancelled' ? 'ROUND VOIDED' : 'ROUND INTERRUPTED'
                    }}</text>
                    <text class="panel__title">{{
                        phase === 'cancelled' ? '本轮已作废' : '本轮异常终止'
                    }}</text>
                    <text class="panel__desc">{{
                        phase === 'cancelled'
                            ? '本轮已作废，成绩不生效'
                            : '本轮异常终止，请等待重新开赛'
                    }}</text>
                    <view class="cta press-spring" @tap="handleReturnWaiting">
                        <text class="cta__text">返回等待厅</text>
                    </view>
                </view>

                <!-- 结束结果页 -->
                <template v-else-if="phase === 'finished'">
                    <view v-if="!resultState || cacheMissing" class="panel panel--center">
                        <text class="panel__title">正在同步本轮结果</text>
                        <view class="cta press-spring" @tap="syncStateFromHttp">重新同步</view>
                    </view>
                    <view v-else-if="awaitingSpotlight" class="panel panel--center">
                        <text class="panel__title">请看向大屏</text>
                        <text class="panel__desc">今夜幸运星正在揭晓</text>
                    </view>
                    <GuestLuckyDraw
                        v-else-if="activeGameType === 'lucky_draw'"
                        phase="finished"
                        :game-config="activeGameConfig"
                        :game-state="activeGameState"
                        :round-title="roundHeaderTitle"
                        :prize-name="resultState?.prize_name || roundPrizeName"
                        :guest-nickname="guestProfile?.display_nickname"
                        :guest-avatar="avatarPreview"
                        :joined="joinedRoundId > 0"
                        :is-winner="isWinner"
                        :claim-code="resultState?.claim_code || ''"
                        :prize-verified="Boolean(resultState?.prize_verified)"
                        :already-won-before="alreadyWonBefore"
                        :has-voucher="myVouchers.length > 0"
                        @open-voucher="openHistorySheet('vouchers')"
                        @next-round="handleNextRound"
                    />

                    <view v-else-if="!joinedRoundId && !isWinner" class="panel panel--center">
                        <text class="panel__title">本轮观战结束</text>
                        <view class="cta press-spring" @tap="handleNextRound">等待下一轮</view>
                    </view>
                    <view v-else class="panel panel--result">
                        <GuestPrizeTicket v-if="isWinner && resultState?.claim_code" :code="resultState.claim_code"
                            :prize="resultState.prize_name" :verified="Boolean(resultState.prize_verified)" @show="openHistorySheet('vouchers')" />
                        <text v-if="activeGameType === 'shake' && peakRate" class="v12-prize">净超越 {{ Math.max(0, firstRank - Number(resultState?.raw_rank || displayRank)) }} 人 · 峰值 {{ peakRate }} 次／秒</text>
                        <!-- 心动卡点结果头部 -->
                        <view v-if="activeGameType === 'heartbeat_stop'" class="result-head">
                            <text class="panel__eyebrow">心动卡点</text>
                            <view v-if="resolvedHeartbeatSummary?.isPerfect" class="perfect-gold-badge">
                                <text class="perfect-gold-badge__t">分秒不差</text>
                            </view>
                            <text class="result-count t-num">{{
                                resolvedHeartbeatSummary ? resolvedHeartbeatSummary.primaryText : '—'
                            }}</text>
                            <text class="race-label">{{
                                resolvedHeartbeatSummary
                                    ? resolvedHeartbeatSummary.subText
                                    : '本轮未完成定格'
                            }}</text>
                            <view v-if="displayRank > 0 && resolvedHeartbeatSummary" class="result-rank-pill">
                                <text class="result-rank">本轮第 {{ displayRank }} 名</text>
                            </view>
                        </view>

                        <!-- 猜拳大逃杀结果头部 -->
                        <view v-else-if="activeGameType === 'rps_knockout'" class="result-head">
                            <text class="panel__eyebrow">挑战新人</text>
                            <view v-if="isWinner" class="perfect-gold-badge">
                                <text class="perfect-gold-badge__t">猜拳冠军</text>
                            </view>
                            <text class="result-count t-num">存活 {{ rpsSurvivedRounds }} 局</text>
                            <text class="race-label">{{
                                isWinner ? '恭喜笑傲全场，赢得终极大奖！' : '感谢你与新人过招'
                            }}</text>
                            <view v-if="displayRank > 0" class="result-rank-pill">
                                <text class="result-rank">本轮第 {{ displayRank }} 名</text>
                            </view>
                        </view>

                        <!-- 浪漫祝福弹幕墙结果头部 -->
                        <view v-else-if="activeGameType === 'blessing_wall'" class="result-head">
                            <text class="panel__eyebrow">写给你们</text>
                            <view v-if="isWinner" class="perfect-gold-badge">
                                <text class="perfect-gold-badge__t">本轮幸运宾客</text>
                            </view>
                            <text class="panel__title">{{
                                isWinner ? '恭喜成为本轮弹幕锦鲤！' : '感谢你的真挚祝福'
                            }}</text>
                            <view v-if="winningBlessingQuote" class="blessing-quote-box">
                                <text class="blessing-quote-box__t">「{{ winningBlessingQuote }}」</text>
                            </view>
                            <text v-else class="race-label">愿这份美好祝福伴随新人白头偕老</text>
                        </view>

                        <!-- 摇一摇 / 红包雨结果头部 -->
                        <view v-else class="result-head">
                            <text class="panel__eyebrow">本轮成绩</text>
                            <text class="result-count t-num">{{ frozenCount }}</text>
                            <text class="race-label">{{ resultScoreLabel }}</text>
                            <view v-if="displayRank > 0 && frozenCount > 0" class="result-rank-pill">
                                <text class="result-rank">本轮第 {{ displayRank }} 名</text>
                            </view>
                            <text v-else-if="frozenCount <= 0 && !isWinner" class="result-zero-tip">
                                {{ resultZeroTip }}
                            </text>
                            <view
                                v-if="activeGameType === 'red_packet_rain' && rainSnapshot.hit_count > 0"
                                class="rain-result-stats"
                            >
                                <text class="rain-result-stat t-num">命中 {{ rainSnapshot.hit_count }}</text>
                                <text v-if="rainSnapshot.jackpot_count > 0" class="rain-result-stat t-num"
                                    >金喜蛋 {{ rainSnapshot.jackpot_count }}</text
                                >
                                <text v-if="rainSnapshot.max_combo >= 2" class="rain-result-stat t-num"
                                    >最高连击 {{ rainSnapshot.max_combo }}</text
                                >
                            </view>
                        </view>

                        <view v-if="alreadyWonBefore && !isWinner" class="claim-card claim-card--muted">
                            <text class="panel__title"
                                >已获过奖 · 本轮娱乐成绩 {{ frozenCount }} {{ scoreUnit }}</text
                            >
                            <view
                                v-if="myVouchers.length > 0"
                                class="cta cta--ghost press-spring"
                                @tap="openHistorySheet('vouchers')"
                            >
                                <text class="cta__text">查看我的领奖码</text>
                            </view>
                        </view>


                        <view class="cta press-spring" @tap="handleNextRound">
                            <text class="cta__text">准备下一轮</text>
                        </view>
                    </view>

                    <!-- 婚礼团队名片 -->
                    <view v-if="teamCard && teamCard.staff_list.length" class="team">
                        <view class="team__head">
                            <text class="team__title">本场婚礼团队</text>
                            <text class="team__sub">轻触查看档期</text>
                        </view>
                        <view class="team__list">
                            <view
                                v-for="item in teamCard.staff_list"
                                :key="item.staff_id"
                                class="staff press-spring"
                                @tap="openStaff(item)"
                            >
                                <image
                                    v-if="item.avatar"
                                    class="staff__avatar"
                                    :src="item.avatar"
                                    mode="aspectFill"
                                />
                                <view v-else class="staff__avatar staff__avatar--init">
                                    <text class="staff__init">{{ item.name.slice(0, 1) }}</text>
                                </view>
                                <view class="staff__main">
                                    <text class="staff__name">{{ item.name }}</text>
                                    <text class="staff__role ellipsis">{{ item.category_name }}</text>
                                    <text v-if="item.list_intro" class="staff__intro ellipsis">{{ item.list_intro }}</text>
                                </view>
                                <tn-icon name="right" :size="20" />
                            </view>
                        </view>

                        <view
                            v-if="teamCard.memorial_available && teamCard.memorial_share_token"
                            class="memorial-btn press-spring"
                            @tap="openMemorial"
                        >
                            <tn-icon name="play-fill" :size="22" />
                            <text class="memorial-btn__t">聆听婚礼声音纪念卡</text>
                        </view>
                    </view>
                </template>
            </template>
        </view>

        <!-- 全部轮次获奖与我的领奖码抽屉 -->
        <view v-if="historyVisible" class="history-mask" @tap="historyVisible = false">
            <view class="history-sheet" @tap.stop>
                <view class="history-sheet__head">
                    <view class="history-tabs">
                        <view
                            class="history-tab"
                            :class="{ 'is-active': historyTab === 'rounds' }"
                            @tap="historyTab = 'rounds'"
                        >
                            <text class="history-tab__t t-num">全部轮次 ({{ historyRounds.length }})</text>
                        </view>
                        <view
                            class="history-tab"
                            :class="{ 'is-active': historyTab === 'vouchers' }"
                            @tap="historyTab = 'vouchers'"
                        >
                            <text class="history-tab__t t-num">我的领奖码 ({{ myVouchers.length }})</text>
                        </view>
                    </view>
                    <view class="history-sheet__close press-spring" @tap="historyVisible = false">
                        <tn-icon name="close" :size="28" />
                    </view>
                </view>

                <scroll-view scroll-y class="history-sheet__scroll">
                    <view v-if="historyLoading && !historyData" class="history-empty">
                        <text class="history-empty__t">正在加载记录…</text>
                    </view>

                    <!-- Tab 1: 全部轮次 -->
                    <view v-else-if="historyTab === 'rounds'" class="history-list">
                        <view v-if="historyRounds.length === 0" class="history-empty">
                            <text class="history-empty__t">暂无轮次记录</text>
                        </view>
                        <view
                            v-for="round in historyRounds"
                            :key="round.round_id"
                            class="round-card"
                        >
                            <view class="round-card__head">
                                <view class="round-card__title-wrap">
                                    <text class="round-card__title ellipsis">{{
                                        formatRoundTitle(round)
                                    }}</text>
                                    <text class="tag tag--game">{{
                                        getGameShortLabel(round.game_type)
                                    }}</text>
                                </view>
                                <text class="round-status" :class="roundStatusTone(round.status)">{{
                                    formatRoundStatus(round.status)
                                }}</text>
                            </view>

                            <view v-if="round.prize_name" class="round-card__prize-row">
                                <text class="round-card__prize ellipsis">奖品 · {{ round.prize_name }}</text>
                                <text v-if="round.winner_limit > 0" class="round-card__limit t-num"
                                    >{{ round.winner_count }}/{{ round.winner_limit }} 名</text
                                >
                            </view>

                            <view v-if="round.winners && round.winners.length > 0" class="winner-list">
                                <view
                                    v-for="(w, wIdx) in round.winners"
                                    :key="`${round.round_id}_${w.guest_key}_${wIdx}`"
                                    class="winner-row"
                                    :class="{ 'is-me': w.is_me }"
                                >
                                    <text
                                        class="winner-row__rank t-num"
                                        :class="{ 'is-top': (w.winner_rank_no || wIdx + 1) <= 3 }"
                                        >{{ w.winner_rank_no || wIdx + 1 }}</text
                                    >
                                    <image
                                        v-if="w.display_avatar"
                                        class="winner-row__avatar"
                                        :src="w.display_avatar"
                                        mode="aspectFill"
                                    />
                                    <view v-else class="winner-row__avatar winner-row__avatar--init">
                                        <text class="winner-row__init">{{
                                            (w.display_nickname || '宾').slice(0, 1)
                                        }}</text>
                                    </view>
                                    <view class="winner-row__name-wrap">
                                        <text class="winner-row__name ellipsis">{{
                                            w.display_nickname || '幸运宾客'
                                        }}</text>
                                        <text v-if="w.is_me" class="winner-row__me">我</text>
                                    </view>
                                    <text v-if="w.prize_name" class="winner-row__prize ellipsis">{{
                                        w.prize_name
                                    }}</text>
                                </view>
                            </view>
                            <view v-else class="round-card__empty">
                                <text class="round-card__empty-t">{{
                                    round.status === 'finished'
                                        ? '本轮暂无中奖记录'
                                        : round.status === 'cancelled' || round.status === 'anomaly'
                                          ? '本轮已作废'
                                          : '等待开奖'
                                }}</text>
                            </view>

                            <view v-if="round.my_won && round.my_claim_code" class="round-my-code">
                                <text class="round-my-code__label">我的领奖码</text>
                                <text class="round-my-code__val t-num">{{ round.my_claim_code }}</text>
                                <text
                                    class="round-my-code__status"
                                    :class="round.my_prize_verified ? 'is-done' : 'is-pending'"
                                    >{{ round.my_prize_verified ? '已核销' : '待核销' }}</text
                                >
                            </view>
                        </view>
                    </view>

                    <!-- Tab 2: 我的领奖码 -->
                    <view v-else class="history-list">
                        <view v-if="myVouchers.length === 0" class="history-empty">
                            <text class="history-empty__t">暂未中奖，加油参与下一轮</text>
                        </view>
                        <view
                            v-for="(v, vIdx) in myVouchers"
                            :key="`${v.record_id}_${v.claim_code}_${vIdx}`"
                            class="voucher-card"
                        >
                            <view class="voucher-card__head">
                                <view class="voucher-card__title-wrap">
                                    <text class="voucher-card__round ellipsis">{{
                                        formatVoucherRoundTitle(v)
                                    }}</text>
                                    <text class="tag tag--game">{{
                                        getGameShortLabel(v.game_type)
                                    }}</text>
                                </view>
                                <text
                                    class="voucher-card__badge"
                                    :class="v.prize_verified ? 'is-done' : 'is-pending'"
                                    >{{ v.prize_verified ? '已核销' : '待核销' }}</text
                                >
                            </view>
                            <text v-if="v.prize_name" class="voucher-card__prize">{{
                                v.prize_name
                            }}</text>
                            <text class="voucher-card__code t-num">{{ v.claim_code }}</text>
                            <text class="voucher-card__tip">{{
                                v.prize_verified ? '已核销' : '待核销 · 请凭此码找现场工作人员领奖'
                            }}</text>
                        </view>
                    </view>
                </scroll-view>
            </view>
        </view>
    </page-shell>
    <app-toast />
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { drawRevealOffsetMs } from '@shared/contracts'
import { onHide, onLoad, onShow, onUnload } from '@dcloudio/uni-app'
import {
    getDefaultInteractGameConfig,
    getInteractGameMeta,
    interactGuestAuth,
    interactGuestFunnel,
    interactGuestGameAction,
    interactGuestHistory,
    interactGuestJoin,
    interactGuestMyRooms,
    interactGuestReport,
    interactGuestState,
    interactGuestTeamCard,
    interactGuestUploadAvatar,
    normalizeInteractGameType,
    rememberInteractFunnelContext
} from '@/api/wedding-interact'
import type {
    InteractBlessingItemDto,
    InteractGameType,
    InteractGuestAuthResult,
    InteractGuestHistoryResult,
    InteractGuestMyRoomItem,
    InteractGuestProfile,
    InteractGuestRoundHistoryItem,
    InteractGuestStateResult,
    InteractGuestVoucherItem,
    InteractTeamCardResult,
    InteractTeamStaffItem
} from '@/api/wedding-interact'
import { toast } from '@/composables/useToast'
import { isPrivacyError, privacyVisible } from '@/composables/usePrivacyGuard'
import { getNavBarHeight } from '@/platform/device'
import {
    buildCountdownCheckRequestConfig,
    buildScoreReportRequestConfig,
    buildStartConfirmRequestConfig,
    createShakeClientStateGuard,
    createShakeCounter,
    sendFinalWsWithHttpFallback
} from '../../composables/shake-sync'
import type { ShakeFinalReportResponse, ShakePhase, ShakeRunTuple } from '../../composables/shake-sync'
import { useShakeSocket } from '../../composables/useShakeSocket'
import type { ShakeRoomFrame } from '../../composables/useShakeSocket'
import { useKeepScreenOn } from '../../composables/useKeepScreenOn'
import GuestLuckyDraw from './components/GuestLuckyDraw.vue'
import GuestLightTogether from './components/GuestLightTogether.vue'
import GuestPrizeTicket from './components/GuestPrizeTicket.vue'
import GuestPractice from './components/GuestPractice.vue'
import GuestInvitation from './components/GuestInvitation.vue'
import GuestRedPacketRain from './components/GuestRedPacketRain.vue'
import type { RainScoreSnapshot } from './components/GuestRedPacketRain.vue'
import GuestHeartbeatStop from './components/GuestHeartbeatStop.vue'
import type { HeartbeatLockedDetail } from './components/GuestHeartbeatStop.vue'
import GuestRpsKnockout from './components/GuestRpsKnockout.vue'
import GuestBlessingWall from './components/GuestBlessingWall.vue'

interface WonVoucher {
    claim_code: string
    prize_verified: boolean
    prize_name?: string
    saved_at?: number
}

interface StoredRecentRoom {
    config_id: number
    order_id?: number
    title?: string
    wedding_date?: string
    venue?: string
    is_rehearsal?: number
    updated_at: number
}

const VOUCHER_TTL_MS = 24 * 60 * 60 * 1000
const RECENT_ROOMS_STORAGE_KEY = 'interact_recent_rooms'
const SENSOR_INTERVAL_TIERS = ['game', 'ui', 'normal'] as const
type SensorInterval = (typeof SENSOR_INTERVAL_TIERS)[number]
const VALID_SKIN_THEMES = new Set([
    'red_gold',
    'champagne_gold',
    'ivory_pearl',
    'starry_navy',
    'emerald_palace',
    'rose_velvet'
])
const SENSOR_SILENT_ERROR_MSG = '未收到手机晃动传感信号，请点击重试或检查微信传感器权限'

function normalizeSkinTheme(theme?: string): string {
    const clean = String(theme || '').trim()
    return VALID_SKIN_THEMES.has(clean) ? clean : 'red_gold'
}

const navPx = getNavBarHeight()
const screenKeep = useKeepScreenOn()
let guard = createShakeClientStateGuard()
const counter = createShakeCounter()
const warmupCounter = createShakeCounter()

const loading = ref(true)
const entryHubMode = ref(false)
const myRoomsLoading = ref(false)
const myRoomsError = ref(false)
const myRooms = ref<InteractGuestMyRoomItem[]>([])
let hubFirstShowHandled = false
const fatalError = ref('')
const fatalTitle = ref('暂时无法进入互动')
const canRetry = ref(false)

const routeConfigId = ref(0)
const routeOrderId = ref(0)

const authResult = ref<InteractGuestAuthResult | null>(null)
const ticket = ref('')
const skinTheme = ref<string>('red_gold')
const joinMode = ref<string>('profile_first')
const isRehearsal = ref(false)
const guestProfile = ref<InteractGuestProfile | null>(null)

const phase = ref<ShakePhase | 'idle'>('idle')
const isPreparingStage = ref(false)
const activeTuple = ref<ShakeRunTuple | null>(null)
const serverOffsetMs = ref(0)
const stateMeta = ref<Record<string, any> | null>(null)
const activeGameState = ref<Record<string, any> | null>(null)
const rainSnapshot = ref<RainScoreSnapshot>({
    score: 0,
    hit_count: 0,
    jackpot_count: 0,
    bomb_count: 0,
    max_combo: 0
})
const heartbeatLockedDetail = ref<HeartbeatLockedDetail | null>(null)
const latestPublishedBlessing = ref<InteractBlessingItemDto | null>(null)
const latestHiddenBlessingId = ref(0)
const myLastBlessingContent = ref('')
const latestFinalSnapshot = ref<Record<string, any> | null>(null)
const joinedRoundId = ref(0)
const waitingForRoundId = ref(0)
const lastFinishedRoundId = ref(0)
const waitingForOpening = ref(false)

function prepareIncomingRound(roundId: number, runId: string, status: string) {
    if (roundId && (roundId !== Number(stateMeta.value?.active_round_id || activeTuple.value?.round_id) ||
        (runId && runId !== activeTuple.value?.run_instance_id))) {
        activeGameState.value = null
        latestFinalSnapshot.value = null
        resultState.value = null
        if (!runId) activeTuple.value = null
    }
    if (roundId && (roundId !== lastFinishedRoundId.value || status === 'waiting')) waitingForOpening.value = false
}
const hasJoinedOnce = ref(false)
const joinedCount = ref(0)
const liveCount = ref(0)
const frozenCount = ref(0)
const rawRank = ref(0)
const raceRemainingSec = ref(0)
const raceProgress = ref(0)
const countdownLabel = ref('3')

const resultState = ref<InteractGuestStateResult | null>(null)
const lastWonVoucher = ref<WonVoucher | null>(null)
const historyVisible = ref(false)
const historyLoading = ref(false)
const historyData = ref<InteractGuestHistoryResult | null>(null)
const historyTab = ref<'rounds' | 'vouchers'>('rounds')
const teamCard = ref<InteractTeamCardResult | null>(null)

const nicknameInput = ref('')
const joining = ref(false)
const avatarPreview = ref('')
const avatarAuditPending = ref(false)
const uploadingAvatar = ref(false)

const socketConnected = ref(false)
const warmupActive = ref(false)
const warmupCount = ref(0)
const warmupBest = ref(0)
const warmupPulse = ref(false)
const racePulse = ref(false)
const sensorError = ref('')

let accelActive = false
let accelSampleReceived = false
let accelErrorTimer: ReturnType<typeof setTimeout> | null = null
let gyroActive = false
let gyroSampleReceived = false
let raceSensorWatchdog: ReturnType<typeof setTimeout> | null = null
let restartSensorWatchdog: ReturnType<typeof setTimeout> | null = null
let lastSensorSampleAt = 0
let receivedRunningSampleForRun = ''
let uiFlushTimer: ReturnType<typeof setInterval> | null = null
let pendingRacePulse = false
let pendingWarmupPulse = false
let lastRacePulseAt = 0
let lastWarmupPulseAt = 0
let pageVisible = true
let tickTimer: ReturnType<typeof setInterval> | null = null
let reportTimer: ReturnType<typeof setInterval> | null = null
let fallbackPollTimer: ReturnType<typeof setInterval> | null = null
let racePulseTimer: ReturnType<typeof setTimeout> | null = null
let warmupPulseTimer: ReturnType<typeof setTimeout> | null = null
let countdownTimers: Array<ReturnType<typeof setTimeout>> = []
let finalSubmittedForRun = ''
let countdownCheckDone = false
let startConfirmDone = false
let finalInFlight = false
let finalizeInFlight = false
let modeSwitching = false
let lastAckResyncAt = 0
let pageAlive = true
let lastHttpReportAt = 0
let lastWsReportAt = 0
let lastCountdownSec = -1
let lastVibrateAt = 0
let lastRoundGameSig = ''
let vibratedWinRoundId = 0

const socket = useShakeSocket({
    onFrame: (frame) => handleSocketFrame(frame),
    onOpen: () => {
        socketConnected.value = true
    },
    onClose: () => {
        socketConnected.value = false
    },
    onAuthExpired: () => refreshGuestTicket()
})

watch(
    () => socket.connected.value,
    (v) => {
        socketConnected.value = v
    }
)

watch(privacyVisible, (next, prev) => {
    if (!prev || next || !pageAlive || !pageVisible) return
    const rebindAfterAgree = () => {
        if (!pageAlive || !pageVisible) return
        sensorError.value = ''
        syncSensorBinding()
        if (phase.value === 'running') {
            armRaceSensorWatchdog()
        }
    }
    const w = (globalThis as any)?.wx
    if (w && typeof w.getPrivacySetting === 'function') {
        try {
            w.getPrivacySetting({
                success: (res: any) => {
                    if (res && res.needAuthorization === false) {
                        rebindAfterAgree()
                    }
                },
                fail: () => {
                    if (!accelActive && sensorError.value) {
                        rebindAfterAgree()
                    }
                }
            })
            return
        } catch {
            // fall through
        }
    }
    if (!accelActive && sensorError.value) {
        rebindAfterAgree()
    }
})

const activeGameType = computed<InteractGameType>(() =>
    normalizeInteractGameType(stateMeta.value?.game_type)
)
const activeGameMeta = computed(() => getInteractGameMeta(activeGameType.value))
const activeGameConfig = computed<Record<string, any>>(() => {
    const defaults = getDefaultInteractGameConfig(activeGameType.value)
    const raw = stateMeta.value?.game_config
    return raw && typeof raw === 'object' ? { ...defaults, ...raw } : defaults
})

const roundHeaderTitle = computed(() => String(stateMeta.value?.round_title || '').trim())
const roundPrizeName = computed(() => String(stateMeta.value?.prize_name || '').trim())

const myVouchers = computed<InteractGuestVoucherItem[]>(() => {
    if (historyData.value) {
        return Array.isArray(historyData.value.my_vouchers) ? historyData.value.my_vouchers : []
    }
    if (lastWonVoucher.value && lastWonVoucher.value.claim_code) {
        return [
            {
                record_id: 0,
                round_id: 0,
                round_no: 0,
                round_title: '中奖记录',
                game_type: activeGameType.value,
                prize_name: lastWonVoucher.value.prize_name || '',
                winner_rank_no: 0,
                claim_code: lastWonVoucher.value.claim_code,
                prize_verified: Boolean(lastWonVoucher.value.prize_verified),
                prize_verified_at: 0,
                created_at: Number(lastWonVoucher.value.saved_at || 0)
            }
        ]
    }
    return []
})

const historyRounds = computed<InteractGuestRoundHistoryItem[]>(() =>
    Array.isArray(historyData.value?.rounds) ? historyData.value!.rounds : []
)

const finishedRoundCount = computed(
    () => historyRounds.value.filter((r) => r.status === 'finished').length
)

function isDefaultRandomNickname(nick: string): boolean {
    const trimmed = String(nick || '').trim()
    return !trimmed || /^(幸运宾客|宾客)\d+$/.test(trimmed)
}

function getGameShortLabel(gameType?: string): string {
    return getInteractGameMeta(normalizeInteractGameType(gameType)).shortLabel
}

function formatRoundStatus(status?: string): string {
    if (status === 'finished') return '已开奖'
    if (
        status === 'running' ||
        status === 'countdown' ||
        status === 'preparing' ||
        status === 'draining' ||
        status === 'settling'
    ) {
        return '进行中'
    }
    if (status === 'cancelled' || status === 'anomaly') return '已作废'
    return '等待中'
}

function roundStatusTone(status?: string): string {
    if (status === 'finished') return 'is-finished'
    if (
        status === 'running' ||
        status === 'countdown' ||
        status === 'preparing' ||
        status === 'draining' ||
        status === 'settling'
    ) {
        return 'is-live'
    }
    if (status === 'cancelled' || status === 'anomaly') return 'is-void'
    return 'is-wait'
}

function formatRoundTitle(round: InteractGuestRoundHistoryItem): string {
    const title = String(round.title || '').trim()
    if (round.round_no > 0) {
        if (!title) return `第 ${round.round_no} 轮`
        return /^第\s*\d+\s*轮/.test(title) ? title : `第 ${round.round_no} 轮 · ${title}`
    }
    return title || '互动轮次'
}

function formatVoucherRoundTitle(v: InteractGuestVoucherItem): string {
    const title = String(v.round_title || '').trim()
    if (v.round_no > 0) {
        if (!title) return `第 ${v.round_no} 轮`
        return /^第\s*\d+\s*轮/.test(title) ? title : `第 ${v.round_no} 轮 · ${title}`
    }
    return title || '中奖轮次'
}
const scoreUnit = computed(() => (activeGameType.value === 'red_packet_rain' ? '福气' : '次'))
const resultScoreLabel = computed(() =>
    activeGameType.value === 'red_packet_rain' ? '本轮最终福气值' : '本轮最终摇动次数'
)
const resultZeroTip = computed(() =>
    activeGameType.value === 'red_packet_rain' ? '本轮未记录有效福气值' : '本轮未记录有效摇动'
)
const settlingDescText = computed(() => {
    if (activeGameType.value === 'red_packet_rain') return '已锁定本轮福气值，请稍候揭晓排名'
    if (activeGameType.value === 'heartbeat_stop') return '正在核算全场卡点误差，请稍候揭晓排名'
    return '已锁定本轮摇动次数，请稍候揭晓排名'
})
const joinedSubText = computed(() => {
    if (activeGameType.value === 'light_together') return '等主持人邀请，一起送光'
    if (activeGameType.value === 'lucky_draw') return '已报名，请留意大屏开奖'
    if (activeGameType.value === 'red_packet_rain') return '开赛后单手点击掉落好礼赢福气'
    if (activeGameType.value === 'heartbeat_stop') return '开赛后盲数默念，定格最接近目标的瞬间'
    if (activeGameType.value === 'rps_knockout') return '开赛后与新人猜拳对决，赢到最后赢大奖'
    if (activeGameType.value === 'blessing_wall') return '祝福墙开启后即可发弹幕、晒合影赢锦鲤'
    return '开赛后将自动进入摇动计分'
})
const countdownHint = computed(() => {
    if (activeGameType.value === 'red_packet_rain') {
        return isPreparingStage.value ? '准备就绪 · 单手迎福' : '伸出手指 · 好礼即将落下'
    }
    if (activeGameType.value === 'heartbeat_stop') {
        return isPreparingStage.value ? '屏息凝神 · 准备盲数卡点' : '准备计时 · 默念目标秒数'
    }
    return isPreparingStage.value ? '准备就绪 · 握紧手机' : '握紧手机 · 准备开摇'
})

const resolvedHeartbeatSummary = computed(() => {
    const rawDetail =
        (resultState.value as any)?.detail && typeof (resultState.value as any).detail === 'object'
            ? ((resultState.value as any).detail as Record<string, any>)
            : heartbeatLockedDetail.value
    if (rawDetail && rawDetail.elapsed_ms != null) {
        const elapsed = Number(rawDetail.elapsed_ms || 0)
        const diff = Number(rawDetail.diff_ms ?? 0)
        return {
            primaryText: `${(elapsed / 1000).toFixed(3)}s`,
            subText: `与目标误差 ${(diff / 1000).toFixed(3)}s`,
            isPerfect: Boolean(rawDetail.is_perfect) || diff <= 20
        }
    }
    if (frozenCount.value > 0 && frozenCount.value <= 1000000) {
        const diff = Math.max(0, 1000000 - frozenCount.value)
        return {
            primaryText: `误差 ${(diff / 1000).toFixed(3)}s`,
            subText: '本轮心跳卡点最终成绩',
            isPerfect: diff <= 20
        }
    }
    return null
})

const rpsSurvivedRounds = computed(() => {
    const detail = (resultState.value as any)?.detail
    if (detail && detail.survived_rounds != null) {
        return Math.max(0, Number(detail.survived_rounds || 0))
    }
    const gs = activeGameState.value
    if (gs) {
        const subNo = Number(gs.sub_round_no || 0)
        if (isWinner.value || gs.my_status === 'champion') return Math.max(1, subNo)
        const elimAt = Number(gs.my_eliminated_at || 0)
        if (elimAt > 0) return Math.max(0, elimAt - 1)
    }
    if (frozenCount.value > 0) return Math.max(0, Math.floor(frozenCount.value / 100) - (isWinner.value ? 1 : 0))
    return 0
})

const winningBlessingQuote = computed(() => {
    const detail = (resultState.value as any)?.detail
    if (detail && typeof detail.blessing_content === 'string' && detail.blessing_content.trim()) {
        return detail.blessing_content.trim()
    }
    const gk = String(guestProfile.value?.guest_key || '').trim()
    const winners = Array.isArray(latestFinalSnapshot.value?.winners)
        ? latestFinalSnapshot.value!.winners
        : []
    if (gk && winners.length) {
        const hit = winners.find((w: any) => String(w?.guest_key || '') === gk)
        const quote = String(hit?.detail?.blessing_content || '').trim()
        if (quote) return quote
    }
    return myLastBlessingContent.value
})

const waitingTitle = computed(() => activeGameType.value === 'red_packet_rain' && activeGameConfig.value.rain_theme === 'wedding_candy'
    ? '喜糖雨' : activeGameMeta.value.label)
const waitingDesc = computed(() => {
    if (activeGameType.value === 'heartbeat_stop') return '记住节奏，在 ' + Number(activeGameConfig.value.target_ms) / 1000 + ' 秒时轻触定格。'
    if (activeGameType.value === 'lucky_draw') return '本轮报名后等待开奖，集福不改变中奖机会。'
    if (activeGameType.value === 'red_packet_rain') return '连续点中 ' + activeGameConfig.value.combo_threshold + ' 个好礼，开启双倍积分。'
    return activeGameMeta.value.subtitle
})
const tableNo = ref(0)
const tableOptions = computed(() => {
    const cfg = activeGameConfig.value
    if (cfg.draw_mode !== 'table_no' || cfg.rules_version !== 12) return []
    return Array.from({ length: Number(cfg.table_count) }, (_, i) => i + 1)
        .filter(n => !(cfg.exclude_table_nos || []).includes(n))
})
function onTableSelect(e: any) {
    tableNo.value = tableOptions.value[Number(e.detail.value)] || 0
}
const rankGap = ref(0)
const firstRank = ref(0)
const peakRate = ref(0)
const currentRate = ref(0)
let sampledAt = 0
let sampledCount = 0
watch(rawRank, rank => {
    if (rank > 0 && liveCount.value > 0 && !firstRank.value) firstRank.value = rank
})

const displayRank = computed(() => {
    const r = resultState.value
    if (!r) return 0
    return Number(r.winner_rank || r.winner_rank_no || r.raw_rank || 0)
})
const isWinner = computed(() => Number(resultState.value?.is_winner || 0) === 1)
const awaitingSpotlight = ref(false)
const spotlightTime = computed(() => {
    const game = activeGameState.value
    if (phase.value !== 'finished' || activeGameType.value !== 'lucky_draw' ||
        !game?.finished_at_ms || game.draw_mode === 'blind_box' || !game.reveal_count) return 0
    const order = Number(resultState.value?.winner_rank || resultState.value?.winner_rank_no || game.reveal_count)
    return Number(game.finished_at_ms) + drawRevealOffsetMs(order - 1)
})
watch(spotlightTime, (time, _, onCleanup) => {
    const delay = Math.min(6500, time - nowServerMs())
    awaitingSpotlight.value = delay > 0
    if (delay <= 0) return
    const timer = setTimeout(() => {
        awaitingSpotlight.value = false
        triggerWinVibrationIfNeeded(Number(activeTuple.value?.round_id || 0))
    }, delay)
    onCleanup(() => clearTimeout(timer))
}, { flush: 'sync' })
const alreadyWonBefore = computed(() => Boolean(resultState.value?.already_won_before))
const cacheMissing = computed(() => Boolean(resultState.value?.cache_missing))
const joinButtonText = computed(() => {
    if (joining.value) return '加入中…'
    return '报名参与本轮'
})
const phaseLabel = computed(() => {
    if (activeGameType.value === 'light_together') return phase.value === 'running' ? '星光汇聚' : phase.value === 'finished' ? '已点亮' : '等待送光'
    if (activeGameType.value === 'lucky_draw') {
        if (phase.value === 'waiting') return '等待开奖'
        if (phase.value === 'running') return '抽奖中'
        if (phase.value === 'finished') return '已开奖'
    }
    if (activeGameType.value === 'red_packet_rain' && phase.value === 'running') {
        return '抢福中'
    }
    if (activeGameType.value === 'heartbeat_stop' && phase.value === 'running') {
        return '盲数卡点中'
    }
    if (activeGameType.value === 'rps_knockout') {
        if (phase.value === 'waiting') return '等待开战'
        if (phase.value === 'running') return '猜拳对决中'
        if (phase.value === 'finished') return '王者诞生'
    }
    if (activeGameType.value === 'blessing_wall') {
        if (phase.value === 'waiting') return '等待开墙'
        if (phase.value === 'running') return '祝福上墙中'
        if (phase.value === 'finished') return '锦鲤揭晓'
    }
    switch (phase.value) {
        case 'waiting':
            return '等待开赛'
        case 'preparing':
            return '准备中'
        case 'countdown':
            return '倒计时'
        case 'running':
            return '摇动中'
        case 'draining':
        case 'settling':
            return '统计中'
        case 'finished':
            return '已结束'
        case 'anomaly':
            return '成绩异常'
        case 'cancelled':
            return '已取消'
        default:
            return '未加入'
    }
})

watch(
    () => `${Number(stateMeta.value?.active_round_id || activeTuple.value?.round_id || 0)}:${activeGameType.value}`,
    (sig) => {
        if (!lastRoundGameSig) {
            lastRoundGameSig = sig
            return
        }
        if (sig === lastRoundGameSig) return
        lastRoundGameSig = sig
        tableNo.value = 0
        firstRank.value = peakRate.value = rankGap.value = currentRate.value = 0
        sampledAt = sampledCount = 0
        resultState.value = null
        heartbeatLockedDetail.value = null
        latestPublishedBlessing.value = null
        latestHiddenBlessingId.value = 0
        myLastBlessingContent.value = ''
        latestFinalSnapshot.value = null
        rainSnapshot.value = {
            score: 0,
            hit_count: 0,
            jackpot_count: 0,
            bomb_count: 0,
            max_combo: 0
        }
        if (activeGameType.value !== 'shake') {
            warmupActive.value = false
            sensorError.value = ''
            unbindSensors()
            stopRaceReporting()
        }
        if (phase.value === 'waiting') {
            liveCount.value = 0
            frozenCount.value = 0
            rawRank.value = 0
            counter.reset(0)
        }
        syncSensorBinding()
    },
    { flush: 'sync' }
)

function triggerWinVibrationIfNeeded(roundId: number) {
    if (
        activeGameType.value !== 'lucky_draw' &&
        activeGameType.value !== 'rps_knockout' &&
        activeGameType.value !== 'blessing_wall'
    ) {
        return
    }
    if (awaitingSpotlight.value || !isWinner.value || roundId <= 0 || vibratedWinRoundId === roundId) return
    vibratedWinRoundId = roundId
    try {
        if (typeof uni?.vibrateLong === 'function') {
            uni.vibrateLong({})
        }
    } catch {
        // ignore
    }
}

function handleHeartbeatLocked(detail: HeartbeatLockedDetail) {
    heartbeatLockedDetail.value = { ...detail }
}

function handleBlessingSent(item: InteractBlessingItemDto) {
    if (item && item.content) {
        myLastBlessingContent.value = String(item.content)
    }
}

function mergeIncomingGameState(
    incoming: Record<string, any> | null | undefined,
    fromRoomBroadcast = false
) {
    if (!incoming || typeof incoming !== 'object') return
    const prev = activeGameState.value
    if (activeGameType.value === 'light_together') {
        activeGameState.value = { ...incoming, sent: Boolean(incoming.sent || prev?.sent),
            light_count: Math.max(Number(prev?.light_count || 0), Number(incoming.light_count || 0)) }
        return
    }
    if (fromRoomBroadcast && activeGameType.value === 'rps_knockout' &&
        guestProfile.value?.guest_key && Array.isArray(incoming.survivor_keys)) {
        const alive = incoming.survivor_keys.includes(guestProfile.value.guest_key)
        const eliminated = prev?.my_status === 'eliminated' || prev?.my_status === 'survivor' || joinedRoundId.value > 0
        activeGameState.value = {
            ...incoming, my_status: alive ? 'survivor' : eliminated ? 'eliminated' : 'spectator',
            my_eliminated_at: !alive && eliminated ? (prev?.my_eliminated_at || incoming.sub_round_no) : 0,
            my_move: prev?.sub_round_no === incoming.sub_round_no ? prev?.my_move : ''
        }
        return
    }
    if (fromRoomBroadcast && prev && activeGameType.value === 'rps_knockout') {
        const sameSub = Number(prev.sub_round_no || 0) === Number(incoming.sub_round_no || 0)
        activeGameState.value = {
            ...incoming,
            ...(incoming.my_status === undefined && prev.my_status !== undefined
                ? { my_status: prev.my_status }
                : {}),
            ...(incoming.my_eliminated_at === undefined && prev.my_eliminated_at !== undefined
                ? { my_eliminated_at: prev.my_eliminated_at }
                : {}),
            ...(incoming.my_move === undefined && sameSub && prev.my_move !== undefined
                ? { my_move: prev.my_move }
                : {})
        }
        return
    }
    activeGameState.value = { ...incoming }
}

function handleRainScoreChange(snap: RainScoreSnapshot) {
    rainSnapshot.value = { ...snap }
    liveCount.value = Math.max(0, Number(snap.score || 0))
}

function handleLuckyBlessTap() {
    if (!ticket.value) return
    const roundId = Number(stateMeta.value?.active_round_id || activeTuple.value?.round_id || 0)
    void interactGuestGameAction(ticket.value, {
        game_type: 'lucky_draw',
        action: 'bless_tap',
        ...(roundId > 0 ? { round_id: roundId } : {})
    }).catch(() => undefined)
}
const nicknameLabel = computed(() => {
    const n = String(guestProfile.value?.display_nickname || '').trim()
    return n ? `你好，${n}` : ''
})
const guestInitial = computed(() => {
    const n = String(guestProfile.value?.display_nickname || '').trim()
    return n ? n.slice(0, 1) : '宾'
})
const warmupTierLabel = computed(() => {
    const c = warmupCount.value
    if (c <= 0) return '握紧手机上下摇动，试试灵敏度'
    if (c < 10) return '手感热身中，继续加速'
    if (c < 25) return '节奏很稳，开赛稳居前列'
    return '手速起飞！大奖非你莫属'
})
const raceEncouragement = computed(() => {
    if (raceRemainingSec.value > 0 && raceRemainingSec.value <= 5) return '最后冲刺 · 握稳手机'
    if (liveCount.value <= 0) return '握稳手机，轻快摇动'
    if (liveCount.value < 20) return '保持节奏 · 越快越靠前'
    return '稳住节奏 · 冲向榜首'
})

function nowServerMs() {
    return Date.now() + serverOffsetMs.value
}

function getVoucherStorageKey(configId?: number, rehearsal?: boolean): string {
    const cid = Number(configId ?? authResult.value?.config_id ?? routeConfigId.value ?? 0)
    const reh = (rehearsal ?? isRehearsal.value) ? 1 : 0
    return cid > 0 ? `interact_voucher:${cid}:${reh}` : ''
}

function persistVoucher(voucher: WonVoucher) {
    const key = getVoucherStorageKey()
    if (!key || !voucher.claim_code) return
    try {
        if (typeof uni?.setStorageSync === 'function') {
            uni.setStorageSync(key, {
                claim_code: voucher.claim_code,
                prize_verified: Boolean(voucher.prize_verified),
                prize_name: String(voucher.prize_name || ''),
                saved_at: Date.now()
            })
        }
    } catch {
        // ignore storage errors
    }
}

function restoreVoucherFromStorage() {
    const key = getVoucherStorageKey()
    if (!key) {
        lastWonVoucher.value = null
        return
    }
    try {
        if (typeof uni?.getStorageSync !== 'function') return
        const raw = uni.getStorageSync(key) as WonVoucher | null
        if (!raw || !raw.claim_code) {
            lastWonVoucher.value = null
            return
        }
        const savedAt = Number(raw.saved_at || 0)
        if (savedAt > 0 && Date.now() - savedAt > VOUCHER_TTL_MS) {
            try {
                uni.removeStorageSync?.(key)
            } catch {
                // ignore
            }
            lastWonVoucher.value = null
            return
        }
        lastWonVoucher.value = {
            claim_code: String(raw.claim_code),
            prize_verified: Boolean(raw.prize_verified),
            prize_name: String(raw.prize_name || ''),
            saved_at: savedAt || Date.now()
        }
    } catch {
        lastWonVoucher.value = null
    }
}

function clearVoucherStorage(configId?: number, rehearsal?: boolean) {
    const key = getVoucherStorageKey(configId, rehearsal)
    if (!key) return
    try {
        uni.removeStorageSync?.(key)
    } catch {
        // ignore
    }
}

function readRecentRoomsFromStorage(): StoredRecentRoom[] {
    try {
        if (typeof uni?.getStorageSync !== 'function') return []
        const raw = uni.getStorageSync(RECENT_ROOMS_STORAGE_KEY)
        if (!Array.isArray(raw)) return []
        return raw
            .filter((item: any) => item && Number(item.config_id) > 0)
            .map((item: any) => ({
                config_id: Number(item.config_id),
                order_id: Number(item.order_id || 0),
                title: String(item.title || ''),
                wedding_date: String(item.wedding_date || ''),
                venue: String(item.venue || ''),
                is_rehearsal: Number(item.is_rehearsal || 0),
                updated_at: Number(item.updated_at || 0)
            }))
            .slice(0, 5)
    } catch {
        return []
    }
}

function recordRecentRoom(configId: number, rehearsal?: number) {
    const cid = Number(configId || 0)
    if (cid <= 0) return
    try {
        if (typeof uni?.setStorageSync !== 'function') return
        const existing = readRecentRoomsFromStorage()
        const prev = existing.find((item) => item.config_id === cid)
        const nextItem: StoredRecentRoom = {
            config_id: cid,
            order_id: prev?.order_id || routeOrderId.value || 0,
            title: prev?.title || '',
            wedding_date: prev?.wedding_date || '',
            venue: prev?.venue || '',
            is_rehearsal: rehearsal != null ? (rehearsal ? 1 : 0) : (prev?.is_rehearsal ?? 0),
            updated_at: Date.now()
        }
        const merged = [nextItem, ...existing.filter((item) => item.config_id !== cid)].slice(0, 5)
        uni.setStorageSync(RECENT_ROOMS_STORAGE_KEY, merged)
    } catch {
        // ignore storage errors
    }
}

function parseInteractScanString(raw: string): { configId: number; orderId: number } {
    const str = String(raw || '').trim()
    if (!str) return { configId: 0, orderId: 0 }
    let configId = 0
    let orderId = 0

    const tryExtractParams = (queryLike: string) => {
        const cleaned = queryLike.replace(/^[?#]+/, '')
        for (const seg of cleaned.split('&')) {
            if (!seg) continue
            const eqIdx = seg.indexOf('=')
            if (eqIdx <= 0) continue
            const k = seg.slice(0, eqIdx).trim()
            const rawVal = seg.slice(eqIdx + 1).trim()
            let val = rawVal
            try {
                val = decodeURIComponent(rawVal)
                if (val !== rawVal && /%[0-9A-Fa-f]{2}/.test(val)) {
                    val = decodeURIComponent(val)
                }
            } catch {
                val = rawVal
            }
            if (k === 'scene' && val) {
                tryExtractParams(val)
            } else if ((k === 'config_id' || k === 'c') && Number(val) > 0) {
                configId = Number(val)
            } else if ((k === 'order_id' || k === 'o') && Number(val) > 0) {
                orderId = Number(val)
            }
        }
    }

    const qIdx = str.indexOf('?')
    if (qIdx >= 0) {
        tryExtractParams(str.slice(qIdx + 1))
    } else {
        tryExtractParams(str)
    }

    return {
        configId: Number.isFinite(configId) && configId > 0 ? configId : 0,
        orderId: Number.isFinite(orderId) && orderId > 0 ? orderId : 0
    }
}

async function loadEntryHubRooms() {
    if (myRoomsLoading.value) return
    myRoomsLoading.value = true
    myRoomsError.value = false
    const localRooms = readRecentRoomsFromStorage()
    let serverRooms: InteractGuestMyRoomItem[] = []
    try {
        const res = await interactGuestMyRooms()
        if (res && Array.isArray(res.rooms)) {
            serverRooms = res.rooms
        }
    } catch {
        // 未登录或接口异常时降级使用本地最近场次缓存
        myRoomsError.value = true
    } finally {
        myRoomsLoading.value = false
    }

    const seen = new Set<number>()
    const merged: InteractGuestMyRoomItem[] = []
    for (const room of serverRooms) {
        const cid = Number(room?.config_id || 0)
        if (cid <= 0 || seen.has(cid)) continue
        seen.add(cid)
        merged.push(room)
    }
    for (const local of localRooms) {
        if (local.config_id <= 0 || seen.has(local.config_id)) continue
        seen.add(local.config_id)
        merged.push({
            config_id: local.config_id,
            order_id: Number(local.order_id || 0),
            title: local.title || `互动现场 #${local.config_id}`,
            wedding_date: local.wedding_date || '',
            venue: local.venue || '',
            current_mode: local.is_rehearsal ? 'rehearsal' : 'live',
            is_rehearsal: Number(local.is_rehearsal || 0),
            is_my_wedding: false,
            won_count: 0,
            round_count: 0,
            last_active_time: Math.floor((local.updated_at || 0) / 1000)
        })
    }
    myRooms.value = merged
}

function enterRoomFromHub(configId: number, orderId = 0) {
    routeConfigId.value = configId > 0 ? configId : 0
    routeOrderId.value = orderId > 0 ? orderId : 0
    entryHubMode.value = false
    historyData.value = null
    void bootstrap()
}

function handleScanInteractCode() {
    if (typeof uni?.scanCode !== 'function') {
        toast.info('当前环境暂不支持扫码，请使用微信扫一扫')
        return
    }
    uni.scanCode({
        onlyFromCamera: false,
        scanType: ['qrCode', 'wxCode'],
        success: (res: any) => {
            const fromPath = parseInteractScanString(res?.path || '')
            const fromResult = parseInteractScanString(res?.result || '')
            const configId = fromPath.configId || fromResult.configId
            const orderId = fromPath.orderId || fromResult.orderId
            if (configId > 0 || orderId > 0) {
                enterRoomFromHub(configId, orderId)
                return
            }
            toast.info('未识别到婚礼互动二维码，请扫描现场大屏二维码')
        },
        fail: (err: any) => {
            const msg = String(err?.errMsg || '')
            if (msg.includes('cancel')) return
            toast.info('扫码未完成，请重试')
        }
    })
}

async function loadGuestHistory(silent = true) {
    if (!ticket.value) return
    if (!silent) historyLoading.value = true
    try {
        const res = await interactGuestHistory(ticket.value)
        if (!res) return
        const curCfgId = Number(authResult.value?.config_id || routeConfigId.value || 0)
        const curReh = isRehearsal.value ? 1 : 0
        if (curCfgId > 0 && Number(res.config_id || 0) !== curCfgId) return
        if (Number(res.is_rehearsal ?? curReh) !== curReh) return

        const vouchers = Array.isArray(res.my_vouchers) ? res.my_vouchers : []
        const rounds = Array.isArray(res.rounds) ? res.rounds : []
        historyData.value = {
            config_id: Number(res.config_id || curCfgId),
            is_rehearsal: Number(res.is_rehearsal ?? curReh),
            my_vouchers: vouchers,
            rounds
        }
        if (vouchers.length > 0) {
            const latest = vouchers[0]
            if (latest.claim_code) {
                const synced: WonVoucher = {
                    claim_code: String(latest.claim_code),
                    prize_verified: Boolean(latest.prize_verified),
                    prize_name: String(latest.prize_name || '')
                }
                lastWonVoucher.value = synced
                persistVoucher(synced)
            }
        } else {
            lastWonVoucher.value = null
            clearVoucherStorage(curCfgId, curReh === 1)
        }
    } catch {
        if (!silent) {
            toast.info('暂未获取到轮次记录，请稍后重试')
        }
    } finally {
        if (!silent) historyLoading.value = false
    }
}

function openHistorySheet(defaultTab?: 'rounds' | 'vouchers') {
    if (defaultTab) {
        historyTab.value = defaultTab
    } else {
        historyTab.value = myVouchers.value.length > 0 ? 'vouchers' : 'rounds'
    }
    historyVisible.value = true
    void loadGuestHistory(false)
}

function resetModeScopedState() {
    stopRaceSensors(false)
    stopRaceReporting()
    clearCountdownTicks()
    clearRaceSensorWatchdog()
    guard = createShakeClientStateGuard()
    counter.reset(0)
    lastWonVoucher.value = null
    historyVisible.value = false
    historyData.value = null
    resultState.value = null
    teamCard.value = null
    stateMeta.value = null
    activeGameState.value = null
    heartbeatLockedDetail.value = null
    latestPublishedBlessing.value = null
    latestHiddenBlessingId.value = 0
    myLastBlessingContent.value = ''
    latestFinalSnapshot.value = null
    rainSnapshot.value = {
        score: 0,
        hit_count: 0,
        jackpot_count: 0,
        bomb_count: 0,
        max_combo: 0
    }
    lastRoundGameSig = ''
    vibratedWinRoundId = 0
    waitingForRoundId.value = 0
    lastFinishedRoundId.value = 0
    waitingForOpening.value = false
    finalSubmittedForRun = ''
    lastResetRunId = ''
    receivedRunningSampleForRun = ''
    countdownCheckDone = false
    startConfirmDone = false
    finalizeInFlight = false
    liveCount.value = 0
    frozenCount.value = 0
    rawRank.value = 0
    joinedCount.value = 0
    joinedRoundId.value = 0
    hasJoinedOnce.value = false
    activeTuple.value = null
    isPreparingStage.value = false
    phase.value = 'waiting'
}

function syncPersonalJoinState(
    roundId: number,
    status: string,
    personalJoined?: boolean,
    personalJoinedRoundId?: number
) {
    if (typeof personalJoined === 'boolean') {
        if (personalJoined) {
            const resolved =
                personalJoinedRoundId && personalJoinedRoundId > 0 ? personalJoinedRoundId : roundId
            if (resolved > 0) {
                joinedRoundId.value = resolved
                hasJoinedOnce.value = true
            }
        } else {
            joinedRoundId.value = 0
        }
        return
    }
    // 房间级广播不含个人报名态：严禁自动把 active_round_id 当成个人已加入；
    // 仅当等待厅切换到新轮次时重置旧的已加入标记
    if (roundId > 0 && joinedRoundId.value > 0 && roundId !== joinedRoundId.value) {
        joinedRoundId.value = 0
    }
}

function resetError(title: string, message: string, retry = false) {
    loading.value = false
    fatalTitle.value = title
    fatalError.value = message
    canRetry.value = retry
}

function parseRouteParams(options: any) {
    let configId = Number(options?.config_id || 0)
    let orderId = Number(options?.order_id || 0)
    const scene = String(options?.scene || '').trim()
    if (scene) {
        let decoded = scene
        try {
            decoded = decodeURIComponent(scene)
        } catch {
            decoded = scene
        }
        const parts = decoded.split('&')
        for (const part of parts) {
            const [k, v] = part.split('=')
            if (k === 'c') configId = Number(v || 0)
            if (k === 'o') orderId = Number(v || 0)
        }
    }
    routeConfigId.value = Number.isFinite(configId) ? configId : 0
    routeOrderId.value = Number.isFinite(orderId) ? orderId : 0
}

function getWxCode(): Promise<string> {
    return new Promise((resolve, reject) => {
        if (typeof uni?.login !== 'function') {
            reject(new Error('NO_LOGIN_API'))
            return
        }
        try {
            uni.login({
                provider: 'weixin',
                success: (res: any) => {
                    if (res?.code) resolve(String(res.code))
                    else reject(new Error('LOGIN_FAILED'))
                },
                fail: () => reject(new Error('LOGIN_FAILED'))
            })
        } catch {
            reject(new Error('LOGIN_FAILED'))
        }
    })
}

async function bootstrap() {
    loading.value = true
    fatalError.value = ''
    canRetry.value = false
    if (routeConfigId.value <= 0 && routeOrderId.value <= 0) {
        loading.value = false
        entryHubMode.value = true
        void loadEntryHubRooms()
        return
    }
    entryHubMode.value = false
    let code = ''
    try {
        code = await getWxCode()
    } catch {
        resetError('请在微信小程序中打开', '当前环境无法获取微信身份，请使用微信扫码进入婚礼现场互动')
        return
    }
    try {
        const res = await interactGuestAuth({
            ...(routeConfigId.value > 0 ? { config_id: routeConfigId.value } : {}),
            ...(routeOrderId.value > 0 ? { order_id: routeOrderId.value } : {}),
            code
        })
        applyAuthResult(res)
    } catch (err: any) {
        resetError('无法进入互动房间', String(err?.message || '鉴权失败，请重新扫码'), true)
    } finally {
        loading.value = false
    }
}

function applyAuthResult(res: InteractGuestAuthResult) {
    authResult.value = res
    ticket.value = String(res.ws_ticket || '')
    skinTheme.value = normalizeSkinTheme(res.skin_theme)
    joinMode.value = String(res.join_mode || 'profile_first')
    isRehearsal.value = Number(res.is_rehearsal || 0) === 1
    guestProfile.value = res.guest || null
    const dispNick = String(res.guest?.display_nickname || '').trim()
    if ((dispNick && !isDefaultRandomNickname(dispNick)) || res.guest?.display_avatar || res.guest?.avatar_audit_status === 'pending') hasJoinedOnce.value = true
    if (dispNick && !isDefaultRandomNickname(dispNick) && !nicknameInput.value.trim()) {
        nicknameInput.value = dispNick
    }
    if (res.guest?.display_avatar) {
        avatarPreview.value = res.guest.display_avatar
    } else if (res.guest?.avatar_audit_status !== 'pending') {
        avatarPreview.value = ''
    }
    avatarAuditPending.value = res.guest?.avatar_audit_status === 'pending'
    if (typeof res.server_now_ms === 'number' && res.server_now_ms > 0) {
        serverOffsetMs.value = res.server_now_ms - Date.now()
    }
    recordRecentRoom(res.config_id, res.is_rehearsal)
    restoreVoucherFromStorage()
    if (res.ws_url) {
        socket.connect(res.ws_url, ticket.value)
    }
    startTickLoop()
    // 立即拉一次状态校准与轮次历史
    void syncStateFromHttp()
    void loadGuestHistory(true)
}

async function refreshGuestTicket(): Promise<string | null> {
    if (!pageAlive || (routeConfigId.value <= 0 && routeOrderId.value <= 0)) return null
    try {
        const code = await getWxCode()
        const res = await interactGuestAuth({
            ...(routeConfigId.value > 0 ? { config_id: routeConfigId.value } : {}),
            ...(routeOrderId.value > 0 ? { order_id: routeOrderId.value } : {}),
            code
        })
        const freshTicket = String(res?.ws_ticket || '').trim()
        if (!freshTicket) return null
        const prevReh = isRehearsal.value
        const nextReh = Number(res.is_rehearsal || 0) === 1
        authResult.value = res
        ticket.value = freshTicket
        skinTheme.value = normalizeSkinTheme(res.skin_theme || skinTheme.value)
        joinMode.value = String(res.join_mode || joinMode.value || 'profile_first')
        isRehearsal.value = nextReh
        if (prevReh !== nextReh) {
            resetModeScopedState()
            restoreVoucherFromStorage()
            void loadGuestHistory(true)
        }
        if (res.guest) {
            guestProfile.value = res.guest
            const dispNick = String(res.guest.display_nickname || '').trim()
            if ((dispNick && !isDefaultRandomNickname(dispNick)) || res.guest?.display_avatar || res.guest?.avatar_audit_status === 'pending') hasJoinedOnce.value = true
            if (dispNick && !isDefaultRandomNickname(dispNick) && !nicknameInput.value.trim()) {
                nicknameInput.value = dispNick
            }
            if (res.guest.display_avatar) avatarPreview.value = res.guest.display_avatar
            avatarAuditPending.value = res.guest.avatar_audit_status === 'pending'
        }
        applyServerClock(res.server_now_ms)
        return freshTicket
    } catch {
        return null
    }
}

function applyServerClock(serverNowMs?: number) {
    if (typeof serverNowMs === 'number' && serverNowMs > 0) {
        const offset = serverNowMs - Date.now()
        if (Math.abs(offset - serverOffsetMs.value) > 300) {
            serverOffsetMs.value = offset
        }
    }
}

function stopTickLoop() {
    if (tickTimer) {
        clearInterval(tickTimer)
        tickTimer = null
    }
    if (fallbackPollTimer) {
        clearInterval(fallbackPollTimer)
        fallbackPollTimer = null
    }
}

function startTickLoop() {
    stopTickLoop()
    tickTimer = setInterval(() => {
        tickPhaseByClock()
    }, 100)
    fallbackPollTimer = setInterval(() => {
        if (!pageAlive || !pageVisible || !ticket.value) return
        if (socketConnected.value && socket.connected.value) return
        if (
            phase.value === 'idle' ||
            phase.value === 'waiting' ||
            phase.value === 'preparing' ||
            phase.value === 'countdown' ||
            phase.value === 'draining' ||
            phase.value === 'settling'
        ) {
            void syncStateFromHttp()
        }
    }, 2500)
}

function triggerThrottledResync() {
    const now = Date.now()
    if (now - lastAckResyncAt < 2000) return
    lastAckResyncAt = now
    if (socketConnected.value && socket.connected.value) {
        socket.sendSyncState()
    } else {
        void syncStateFromHttp()
    }
}

function handleServerPayload(payload: {
    config_id?: number
    is_rehearsal?: number | boolean
    phase?: string
    status?: string
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    round_id?: number
    run_instance_id?: string
    meta?: Record<string, any> | null
    game_type?: string
    game_config?: Record<string, any>
    game_state?: Record<string, any> | null
    opened_boxes?: number[]
    final_snapshot?: Record<string, any> | null
    from_room_broadcast?: boolean
    player_state?: Record<string, any> | null
    finished_lookup?: Record<string, any> | null
    confirmed_count?: number
    final_ack?: boolean
    raw_rank?: number
    is_winner?: number
    winner_rank?: number
    winner_rank_no?: number
    claim_code?: string
    prize_verified?: boolean
    already_won_before?: boolean
    cache_missing?: boolean
    joined?: boolean
    joined_round_id?: number
    in_roster?: boolean
    server_now_ms?: number
}) {
    applyServerClock(payload.server_now_ms)
    const cfgId = Number(payload.config_id || authResult.value?.config_id || routeConfigId.value || 0)
    const reh = Number(payload.is_rehearsal ?? (isRehearsal.value ? 1 : 0)) === 1 ? 1 : 0
    const roundId = Number(payload.active_round_id ?? payload.round_id ?? payload.meta?.active_round_id ?? 0)
    const runId = String(payload.active_run_instance_id ?? payload.run_instance_id ?? '')
    const prevPhase = phase.value
    const status = String(payload.phase || payload.status || 'waiting') as ShakePhase
    const meta = payload.meta && typeof payload.meta === 'object' ? payload.meta : stateMeta.value

    // 已报名下一轮时，忽略旧轮次 finished 广播/快照，避免把宾客弹回旧结果页
    if (
        status === 'finished' &&
        waitingForRoundId.value > 0 &&
        roundId > 0 &&
        roundId !== waitingForRoundId.value
    ) {
        lastFinishedRoundId.value = roundId
        joinedRoundId.value = waitingForRoundId.value
        phase.value = 'waiting'
        return
    }
    if (
        waitingForRoundId.value > 0 &&
        roundId === waitingForRoundId.value &&
        (status === 'preparing' ||
            status === 'countdown' ||
            status === 'running' ||
            status === 'draining' ||
            status === 'settling' ||
            status === 'finished' ||
            status === 'cancelled' ||
            status === 'anomaly')
    ) {
        waitingForRoundId.value = 0
    }

    const sortedPayload: any = {
        config_id: cfgId,
        is_rehearsal: reh,
        round_id: roundId,
        run_instance_id: runId,
        status,
        state_rev: Number(payload.state_rev || 0),
        confirmed_count:
            payload.confirmed_count != null
                ? Number(payload.confirmed_count)
                : payload.player_state?.confirmed_count != null
                  ? Number(payload.player_state.confirmed_count)
                  : undefined,
        server_now_ms: payload.server_now_ms
    }
    const applied = guard.applyServerState(sortedPayload)
    if (!applied.applied) return

    if (applied.rolledBackFromActive) {
        handleCountdownRollback()
    }

    prepareIncomingRound(roundId, runId, status)
    const mergedMeta: Record<string, any> | null =
        meta || payload.game_type || payload.game_config
            ? {
                  ...(meta || {}),
                  active_round_id: roundId,
                  ...(payload.game_type ? { game_type: payload.game_type } : {}),
                  ...(payload.game_config ? { game_config: payload.game_config } : {})
              }
            : null
    stateMeta.value = mergedMeta
    if (payload.final_snapshot && typeof payload.final_snapshot === 'object') {
        latestFinalSnapshot.value = payload.final_snapshot
    }
    if (payload.game_state && typeof payload.game_state === 'object') {
        mergeIncomingGameState(payload.game_state, Boolean(payload.from_room_broadcast))
    } else if (Array.isArray(payload.opened_boxes)) {
        activeGameState.value = {
            ...(activeGameState.value || {}),
            opened_boxes: payload.opened_boxes
        }
    } else if (status === 'waiting') {
        activeGameState.value = null
    }
    const personalJoined =
        typeof payload.joined === 'boolean'
            ? payload.joined
            : typeof payload.in_roster === 'boolean'
              ? payload.in_roster
              : typeof payload.player_state?.in_roster === 'boolean'
                ? payload.player_state.in_roster
                : undefined
    syncPersonalJoinState(roundId, status, personalJoined, payload.joined_round_id)

    if (runId) {
        activeTuple.value = {
            config_id: cfgId,
            is_rehearsal: reh,
            round_id: roundId,
            run_instance_id: runId
        }
    }

    if (status === 'finished') {
        if (roundId > 0) lastFinishedRoundId.value = roundId
        if (payload.finished_lookup) {
            applyFinishedLookup(payload.finished_lookup)
        }
    }

    updatePhase(status, prevPhase, payload)
}

function updatePhase(status: ShakePhase, prevPhase: ShakePhase | 'idle', payload: any) {
    phase.value = status
    if (status !== 'waiting') {
        warmupActive.value = false
    }
    if (status === 'preparing' || status === 'countdown') {
        isPreparingStage.value = status === 'preparing'
        const nextRunId = String(payload.run_instance_id || payload.active_run_instance_id || '')
        if (counter.isFrozen() || (nextRunId && nextRunId !== lastResetRunId)) {
            counter.reset(0)
            resultState.value = null
            heartbeatLockedDetail.value = null
            liveCount.value = 0
            frozenCount.value = 0
            rawRank.value = 0
            rainSnapshot.value = {
                score: 0,
                hit_count: 0,
                jackpot_count: 0,
                bomb_count: 0,
                max_combo: 0
            }
            countdownCheckDone = false
            startConfirmDone = false
            receivedRunningSampleForRun = ''
            lastResetRunId = nextRunId
        }
        // 摇一摇倒计时阶段提前拉起传感器；其他玩法仅保持屏幕常亮
        syncSensorBinding()
        scheduleCountdownTicks()
        planCountdownProbes()
    } else if (status === 'running') {
        isPreparingStage.value = false
        clearCountdownTicks()
        const nextRunId = String(payload.run_instance_id || payload.active_run_instance_id || '')
        if (counter.isFrozen() || (nextRunId && nextRunId !== lastResetRunId)) {
            counter.reset(0)
            resultState.value = null
            heartbeatLockedDetail.value = null
            liveCount.value = 0
            frozenCount.value = 0
            rawRank.value = 0
            rainSnapshot.value = {
                score: 0,
                hit_count: 0,
                jackpot_count: 0,
                bomb_count: 0,
                max_combo: 0
            }
            countdownCheckDone = false
            startConfirmDone = false
            receivedRunningSampleForRun = ''
            lastResetRunId = nextRunId
        }
        if (joinedRoundId.value > 0) {
            startRaceSensors()
            startRaceReporting()
        }
        const personal = payload.player_state?.detail
        if (activeGameType.value === 'heartbeat_stop' && personal?.elapsed_ms != null) heartbeatLockedDetail.value = personal
        if (activeGameType.value === 'red_packet_rain' && personal?.hits?.length > (rainSnapshot.value.hits?.length || 0)) {
            rainSnapshot.value = personal
        }
        if (payload.player_state?.gap != null) rankGap.value = Number(payload.player_state.gap)
        if (prevPhase !== 'running' && activeGameType.value === 'shake') {
            armRaceSensorWatchdog()
        }
        const cs = Number(payload.confirmed_count ?? payload.player_state?.confirmed_count ?? 0)
        if (cs > 0) {
            if (activeGameType.value === 'shake') {
                counter.syncAtLeast(cs)
                guard.setLocalCount(counter.getCount())
                liveCount.value = counter.getCount()
            } else if (activeGameType.value === 'red_packet_rain') {
                liveCount.value = Math.max(liveCount.value, cs)
                if (rainSnapshot.value.score < cs) {
                    rainSnapshot.value = { ...rainSnapshot.value, score: cs }
                }
            }
        }
    } else if (status === 'draining' || status === 'settling') {
        isPreparingStage.value = false
        clearRaceSensorWatchdog()
        stopRaceSensors(true)
        stopRaceReporting()
        clearCountdownTicks()
        void submitFinalOnce()
    } else if (status === 'finished' || status === 'anomaly' || status === 'cancelled') {
        isPreparingStage.value = false
        clearRaceSensorWatchdog()
        stopRaceSensors(status === 'finished')
        stopRaceReporting()
        clearCountdownTicks()
        if (status === 'finished') {
            void finalizeResult(payload)
        } else {
            resultState.value = null
            frozenCount.value = 0
            liveCount.value = 0
            rawRank.value = 0
            counter.reset(0)
        }
    } else {
        // waiting
        isPreparingStage.value = false
        clearRaceSensorWatchdog()
        stopRaceSensors(false)
        stopRaceReporting()
        clearCountdownTicks()
        if (prevPhase !== 'waiting' && prevPhase !== 'idle') {
            counter.reset(0)
            liveCount.value = 0
            rawRank.value = 0
            countdownCheckDone = false
            startConfirmDone = false
        }
    }
}

function planCountdownProbes() {
    const tuple = activeTuple.value
    if (!tuple) return
    if (!countdownCheckDone) {
        countdownCheckDone = true
        const timer = setTimeout(() => {
            if (!pageAlive || phase.value !== 'countdown') return
            if (socketConnected.value) return
            void probeCountdownState(tuple)
        }, 1500)
        countdownTimers.push(timer)
    }
    if (!startConfirmDone) {
        startConfirmDone = true
        const timer = setTimeout(() => {
            if (!pageAlive) return
            if (socketConnected.value) return
            void probeStartConfirm(tuple)
        }, 2900)
        countdownTimers.push(timer)
    }
}

async function probeCountdownState(tuple: ShakeRunTuple) {
    const cfg = buildCountdownCheckRequestConfig('/wedding_interact/guestState', tuple, ticket.value)
    try {
        const res = await interactGuestReport<InteractGuestStateResult>(cfg)
        if (res) handleHttpStateResult(res)
    } catch {
        // 热路径静默
    }
}

async function probeStartConfirm(tuple: ShakeRunTuple) {
    const cfg = buildStartConfirmRequestConfig('/wedding_interact/guestState', tuple, ticket.value)
    try {
        const res = await interactGuestReport<InteractGuestStateResult>(cfg)
        if (res) handleHttpStateResult(res)
    } catch {
        // 热路径静默
    }
}

function scheduleCountdownTicks() {
    clearCountdownTicks()
    const update = () => {
        if (!pageAlive || !pageVisible) return
        if (phase.value !== 'preparing' && phase.value !== 'countdown') return
        const meta = stateMeta.value || {}
        const countdownStart = Number(meta.countdown_start_ms || 0)
        const roundStart = Number(meta.round_start_ms || 0)
        const now = nowServerMs()
        const effectiveCountdownStart =
            countdownStart > 0 ? countdownStart : roundStart > 0 ? roundStart - 3000 : 0

        if (
            (effectiveCountdownStart > 0 && now < effectiveCountdownStart) ||
            (effectiveCountdownStart <= 0 && phase.value === 'preparing')
        ) {
            isPreparingStage.value = true
            lastCountdownSec = -1
            return
        }

        isPreparingStage.value = false
        if (phase.value === 'preparing') {
            guard.advanceLocalPhase('countdown')
            phase.value = 'countdown'
        }

        let remain = 0
        if (roundStart > 0) remain = Math.max(0, roundStart - now)
        else if (countdownStart > 0) remain = Math.max(0, countdownStart + 3000 - now)
        else remain = 3000

        if (remain <= 0 && roundStart > 0) {
            guard.advanceLocalPhase('running')
            phase.value = 'running'
            clearCountdownTicks()
            startRaceSensors()
            startRaceReporting()
            armRaceSensorWatchdog()
            return
        }

        const sec = Math.min(3, Math.max(1, Math.ceil(remain / 1000)))
        countdownLabel.value = String(sec)
        if (sec !== lastCountdownSec) {
            lastCountdownSec = sec
            try {
                if (typeof uni?.vibrateShort === 'function') uni.vibrateShort({ type: 'light' } as any)
            } catch {
                // ignore
            }
        }
    }
    update()
    if (phase.value === 'preparing' || phase.value === 'countdown') {
        const timer = setInterval(update, 80)
        countdownTimers.push(timer as any)
    }
}

function clearCountdownTicks() {
    countdownTimers.forEach((t) => {
        clearTimeout(t as any)
        clearInterval(t as any)
    })
    countdownTimers = []
    lastCountdownSec = -1
}

function handleCountdownRollback() {
    clearCountdownTicks()
    stopRaceSensors(false)
    stopRaceReporting()
    counter.reset(0)
    liveCount.value = 0
    countdownCheckDone = false
    startConfirmDone = false
    phase.value = 'waiting'
    toast.info('主持人已取消本轮倒计时')
}

function handleSocketFrame(frame: ShakeRoomFrame) {
    const type = String(frame?.type || '')
    if (type === 'hello' || type === 'room_state') {
        applyServerClock(frame.server_now_ms)
        if (frame.skin_theme) skinTheme.value = normalizeSkinTheme(frame.skin_theme)
        if (frame.join_mode) joinMode.value = String(frame.join_mode)
        if (frame.joined_count != null) {
            joinedCount.value = Number(frame.joined_count) || 0
        } else if (frame.meta?.joined_count != null) {
            joinedCount.value = Number(frame.meta.joined_count) || 0
        }
        handleServerPayload({
            config_id: frame.config_id,
            is_rehearsal: frame.is_rehearsal,
            phase: frame.phase,
            status: frame.phase || frame.status,
            state_rev: frame.state_rev,
            active_round_id: frame.active_round_id,
            active_run_instance_id: frame.active_run_instance_id,
            meta: frame.meta,
            game_type: frame.game_type,
            game_config: frame.game_config,
            game_state: frame.game_state,
            opened_boxes: frame.opened_boxes,
            player_state: frame.player_state,
            finished_lookup: frame.finished_lookup,
            joined: frame.joined,
            joined_round_id: frame.joined_round_id,
            in_roster:
                typeof frame.player_state?.in_roster === 'boolean'
                    ? frame.player_state.in_roster
                    : undefined,
            server_now_ms: frame.server_now_ms
        })
        return
    }
    if (type === 'report_ack') {
        applyServerClock(frame.server_now_ms)
        if (frame.is_final) {
            if (frame.accepted) {
                const confirmed = Math.max(0, Number(frame.confirmed_count || 0))
                if (confirmed > 0) {
                    frozenCount.value = Math.max(frozenCount.value, confirmed)
                }
            }
            return
        }
        if (frame.accepted) {
            const confirmed = Math.max(0, Number(frame.confirmed_count || 0))
            if (confirmed > 0) {
                counter.syncAtLeast(confirmed)
                guard.setLocalCount(counter.getCount())
                if (phase.value === 'running' && liveCount.value < confirmed) {
                    liveCount.value = counter.getCount()
                }
            }
            const nextRank = Number(frame.raw_rank || 0)
            if (nextRank > 0) {
                rawRank.value = nextRank
                if (frame.gap != null) rankGap.value = Math.max(0, Number(frame.gap))
            }
        } else {
            const code = String(frame.code || '')
            if (code === 'NOT_IN_ROSTER' || code === 'STALE_INSTANCE') {
                triggerThrottledResync()
            }
        }
        return
    }
    if (type === 'game_action_ack') {
        applyServerClock(frame.server_now_ms)
        if (frame.accepted) {
            const confirmed = Math.max(0, Number(frame.confirmed_count || 0))
            if (frame.is_final) {
                if (confirmed > 0) {
                    frozenCount.value = Math.max(frozenCount.value, confirmed)
                }
            } else {
                const nextRank = Number(frame.raw_rank || 0)
                if (nextRank > 0) rawRank.value = nextRank
            }
        } else {
            const code = String(frame.code || '')
            if (code === 'NOT_IN_ROSTER' || code === 'STALE_INSTANCE') {
                triggerThrottledResync()
            }
        }
        return
    }
    if (type === 'game_event') {
        applyServerClock(frame.server_now_ms)
        if (frame.game_state && typeof frame.game_state === 'object') {
            mergeIncomingGameState(frame.game_state, true)
        }
        if (Array.isArray(frame.opened_boxes)) {
            activeGameState.value = {
                ...(activeGameState.value || {}),
                opened_boxes: frame.opened_boxes
            }
        }
        const ge = String(frame.game_event || frame.event || '')
        if (ge === 'draw_box_opened') void syncStateFromHttp()
        if (ge === 'blessing_published' && frame.blessing && typeof frame.blessing === 'object') {
            latestPublishedBlessing.value = frame.blessing as InteractBlessingItemDto
        } else if (ge === 'blessing_hidden' && frame.blessing_id) {
            latestHiddenBlessingId.value = Number(frame.blessing_id)
        } else if (['rps_sub_started', 'rps_revived', 'rps_sub_revealed'].includes(ge)
            && (!guestProfile.value?.guest_key || !frame.game_state?.survivor_keys)) {
            void syncStateFromHttp()
        }
        return
    }
    if (type === 'room_event') {
        const event = String(frame.event || '')
        if (event === 'mode_switched') {
            void handleModeSwitched(frame.current_mode)
            return
        }
        if (event === 'guest_joined') {
            if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
            if (
                frame.guest &&
                guestProfile.value &&
                frame.guest.guest_key &&
                guestProfile.value.guest_key &&
                frame.guest.guest_key === guestProfile.value.guest_key
            ) {
                guestProfile.value = {
                    ...guestProfile.value,
                    display_nickname:
                        frame.guest.display_nickname || guestProfile.value.display_nickname,
                    display_avatar: frame.guest.display_avatar || guestProfile.value.display_avatar
                }
                if (frame.guest.display_avatar && !avatarAuditPending.value) {
                    avatarPreview.value = String(frame.guest.display_avatar)
                }
            }
            return
        }
        if (event === 'guest_avatar_updated') {
            if (
                frame.guest &&
                guestProfile.value &&
                frame.guest.guest_key &&
                guestProfile.value.guest_key &&
                frame.guest.guest_key === guestProfile.value.guest_key
            ) {
                guestProfile.value = {
                    ...guestProfile.value,
                    ...frame.guest
                }
                const auditStatus = String(frame.guest.avatar_audit_status || '')
                if (auditStatus === 'approved' && frame.guest.display_avatar) {
                    avatarPreview.value = String(frame.guest.display_avatar)
                    avatarAuditPending.value = false
                } else if (auditStatus === 'rejected') {
                    avatarAuditPending.value = false
                    avatarPreview.value = ''
                    toast.info('头像未通过审核，已使用默认头像')
                }
            }
            return
        }
        if (event === 'rehearsal_cleared') {
            clearVoucherStorage(undefined, true)
            resetModeScopedState()
            toast.info('彩排数据已清空')
            return
        }
        if (frame.skin_theme) skinTheme.value = normalizeSkinTheme(frame.skin_theme)
        if (frame.join_mode) joinMode.value = String(frame.join_mode)
        if (frame.joined_count != null) joinedCount.value = Number(frame.joined_count) || 0
        const roomGameEvent = String(frame.game_event || '')
        if (roomGameEvent === 'blessing_published' && frame.blessing && typeof frame.blessing === 'object') {
            latestPublishedBlessing.value = frame.blessing as InteractBlessingItemDto
            return
        }
        if (roomGameEvent === 'blessing_hidden' && frame.blessing_id) {
            latestHiddenBlessingId.value = Number(frame.blessing_id)
            return
        }
        handleServerPayload({
            config_id: frame.config_id,
            is_rehearsal: frame.is_rehearsal,
            phase: frame.phase || frame.status,
            status: frame.phase || frame.status,
            state_rev: frame.state_rev,
            active_round_id: frame.active_round_id,
            active_run_instance_id: frame.active_run_instance_id,
            meta: frame.meta,
            game_type: frame.game_type,
            game_config: frame.game_config,
            game_state: frame.game_state,
            opened_boxes: frame.opened_boxes,
            final_snapshot: frame.final_snapshot,
            from_room_broadcast: true,
            finished_lookup: frame.finished_lookup,
            server_now_ms: frame.server_now_ms
        })
        if (
            (roomGameEvent === 'draw_box_opened' && (!guestProfile.value?.guest_key ||
                !frame.final_snapshot?.winners || frame.final_snapshot.winners.some((w: any) => w.guest_key === guestProfile.value?.guest_key))) ||
            (['rps_sub_started', 'rps_revived', 'rps_sub_revealed'].includes(roomGameEvent) &&
                (!guestProfile.value?.guest_key || !frame.game_state?.survivor_keys))
        ) {
            void syncStateFromHttp()
        }
        return
    }
}

function applyFinishedLookup(lookup: Record<string, any>) {
    const result = lookup?.result && typeof lookup.result === 'object' ? lookup.result : null
    if (!result) {
        resultState.value = {
            confirmed_count: 0,
            raw_rank: 0,
            is_winner: 0,
            cache_missing: !lookup?.cache_ready
        }
        return
    }
    resultState.value = {
        detail: result.detail,
        confirmed_count: Number(result.score ?? result.confirmed_count ?? 0),
        raw_rank: Number(result.raw_rank_no ?? result.raw_rank ?? 0),
        winner_rank: Number(result.winner_rank_no ?? result.winner_rank ?? 0),
        is_winner: Number(result.is_winner ?? 0),
        claim_code: String(result.claim_code ?? ''),
        prize_name: String(result.prize_name ?? ''),
        prize_verified: Boolean(result.prize_verified),
        already_won_before: Boolean(lookup?.already_won_before ?? result.already_won_before),
        cache_missing: lookup?.cache_ready === false
    }
    if (Number(result.is_winner || 0) === 1 && result.claim_code) {
        const voucher: WonVoucher = {
            claim_code: String(result.claim_code),
            prize_verified: Boolean(result.prize_verified),
            prize_name: String(result.prize_name ?? '')
        }
        lastWonVoucher.value = voucher
        persistVoucher(voucher)
    }
    const confirmed = Number(result.score ?? result.confirmed_count ?? 0)
    if (confirmed >= 0 && lookup.cache_ready !== false) frozenCount.value = confirmed
    if (activeGameType.value === 'light_together') mergeIncomingGameState({ ...activeGameState.value, sent: Boolean(result.final_acked) })
}

function handleHttpStateResult(res: InteractGuestStateResult) {
    applyServerClock(res.server_now_ms)
    const phaseStr = String(res.phase || res.status || 'waiting') as ShakePhase
    const roundId = Number(res.active_round_id ?? res.round_id ?? res.meta?.active_round_id ?? 0)
    const runId = String(res.active_run_instance_id ?? res.run_instance_id ?? '')
    const cfgId = Number(res.config_id || authResult.value?.config_id || routeConfigId.value || 0)
    const reh = Number(res.is_rehearsal ?? (isRehearsal.value ? 1 : 0)) === 1 ? 1 : 0
    const prevPhase = phase.value

    if (res.joined_count != null) {
        joinedCount.value = Number(res.joined_count) || 0
    } else if (res.meta?.joined_count != null) {
        joinedCount.value = Number(res.meta.joined_count) || 0
    }

    // 已报名下一轮时，忽略旧轮次 finished 状态，防止界面弹回旧结果页
    if (
        phaseStr === 'finished' &&
        waitingForRoundId.value > 0 &&
        roundId > 0 &&
        roundId !== waitingForRoundId.value
    ) {
        lastFinishedRoundId.value = roundId
        joinedRoundId.value = waitingForRoundId.value
        phase.value = 'waiting'
        return
    }
    if (
        waitingForRoundId.value > 0 &&
        roundId === waitingForRoundId.value &&
        (phaseStr === 'preparing' ||
            phaseStr === 'countdown' ||
            phaseStr === 'running' ||
            phaseStr === 'draining' ||
            phaseStr === 'settling' ||
            phaseStr === 'finished' ||
            phaseStr === 'cancelled' ||
            phaseStr === 'anomaly')
    ) {
        waitingForRoundId.value = 0
    }

    const applied = guard.applyServerState({
        config_id: cfgId,
        is_rehearsal: reh,
        round_id: roundId,
        run_instance_id: runId,
        status: phaseStr,
        state_rev: Number(res.state_rev || 0),
        confirmed_count: res.confirmed_count,
        server_now_ms: res.server_now_ms
    })
    if (!applied.applied) return
    if (applied.rolledBackFromActive) handleCountdownRollback()

    prepareIncomingRound(roundId, runId, phaseStr)
    if (res.meta) {
        stateMeta.value = {
            ...res.meta,
            active_round_id: roundId,
            ...(res.game_type ? { game_type: res.game_type } : {}),
            ...(res.game_config ? { game_config: res.game_config } : {})
        }
    } else if (
        res.round_start_ms ||
        res.round_end_ms ||
        res.settle_at_ms ||
        res.countdown_start_ms ||
        res.duration_sec ||
        res.game_type ||
        res.game_config
    ) {
        stateMeta.value = {
            ...(stateMeta.value || {}),
            active_round_id: roundId,
            prepare_start_ms: Number(res.prepare_start_ms || stateMeta.value?.prepare_start_ms || 0),
            countdown_start_ms: Number(
                res.countdown_start_ms || stateMeta.value?.countdown_start_ms || 0
            ),
            round_start_ms: Number(res.round_start_ms || stateMeta.value?.round_start_ms || 0),
            round_end_ms: Number(res.round_end_ms || stateMeta.value?.round_end_ms || 0),
            settle_at_ms: Number(res.settle_at_ms || stateMeta.value?.settle_at_ms || 0),
            duration_sec: Number(res.duration_sec || stateMeta.value?.duration_sec || 0),
            ...(res.game_type ? { game_type: res.game_type } : {}),
            ...(res.game_config ? { game_config: res.game_config } : {})
        }
    }
    if (res.game_state && typeof res.game_state === 'object') {
        mergeIncomingGameState(res.game_state as Record<string, any>)
    } else if (phaseStr === 'waiting') {
        activeGameState.value = null
    }
    const personalJoined =
        typeof res.joined === 'boolean'
            ? res.joined
            : typeof res.in_roster === 'boolean'
              ? res.in_roster
              : undefined
    syncPersonalJoinState(roundId, phaseStr, personalJoined, res.joined_round_id)
    if (runId) {
        activeTuple.value = {
            config_id: cfgId,
            is_rehearsal: reh,
            round_id: roundId,
            run_instance_id: runId
        }
    }

    // 先写入 resultState 再切 finished，避免 updatePhase -> finalizeResult 重复触发 guestState
    if (phaseStr === 'finished') {
        if (roundId > 0) lastFinishedRoundId.value = roundId
        resultState.value = {
            ...res,
            winner_rank: res.winner_rank ?? res.winner_rank_no,
            cache_missing: Boolean(res.cache_missing || res.result_status === 'cache_missing')
        }
        if (Number(res.is_winner || 0) === 1 && res.claim_code) {
            const voucher: WonVoucher = {
                claim_code: String(res.claim_code),
                prize_verified: Boolean(res.prize_verified),
                prize_name: String(res.prize_name ?? '')
            }
            lastWonVoucher.value = voucher
            persistVoucher(voucher)
        }
        if (typeof res.confirmed_count === 'number') frozenCount.value = res.confirmed_count
    }

    updatePhase(phaseStr, prevPhase, res)
    if (phaseStr === 'running') {
        if (res.gap != null) rankGap.value = Number(res.gap)
        if (res.raw_rank) rawRank.value = Number(res.raw_rank)
        const detail = res.detail as any
        if (activeGameType.value === 'heartbeat_stop' && detail?.elapsed_ms != null) heartbeatLockedDetail.value = detail
        if (activeGameType.value === 'red_packet_rain' && detail?.hits?.length > (rainSnapshot.value.hits?.length || 0)) {
            rainSnapshot.value = detail
        }
    }
}

async function syncStateFromHttp() {
    if (!ticket.value) return
    try {
        const res = await interactGuestState(ticket.value)
        if (res) handleHttpStateResult(res)
    } catch {
        // 热路径静默
    }
}

async function handleJoin() {
    if (joining.value || !ticket.value) return
    if (lastFinishedRoundId.value && !stateMeta.value?.active_round_id && !activeTuple.value?.round_id) {
        void syncStateFromHttp()
        return toast.info('下一轮暂未开放')
    }
    joining.value = true
    try {
        const payload: { round_id?: number; nickname?: string; table_no?: number } = {
            round_id: Number(stateMeta.value?.active_round_id || activeTuple.value?.round_id || 0)
        }
        if (tableOptions.value.length) {
            if (!tableOptions.value.includes(tableNo.value)) return toast.info('请先选择所在桌号')
            payload.table_no = tableNo.value
        }
        const nick = nicknameInput.value.trim()
        const currentNick = String(guestProfile.value?.display_nickname || '').trim()
        const currentApproved = guestProfile.value?.nickname_audit_status === 'approved'
        if (nick && (nick !== currentNick || !currentApproved)) {
            payload.nickname = nick
        }
        const res = await interactGuestJoin(ticket.value, payload)
        if (!res.joined) {
            if (res.code === 'MODE_MISMATCH') {
                void handleModeSwitched(res.current_mode)
            } else if (res.code === 'ROOM_FULL') {
                toast.warning('本轮房间已满，请等待下一轮开启')
            } else if (res.code === 'GLOBAL_CAPACITY_FULL') {
                toast.warning('当前全服互动参与人数较多，请稍后再试')
            } else if (res.code === 'ROUND_ALREADY_STARTED' || res.code === 'OTHER_ROUND_ACTIVE') {
                toast.info('本轮已开赛，请等待下一轮开启')
            } else if (
                res.code === 'ROUND_INITIALIZING_RETRY' ||
                res.code === 'ROOM_STATE_RECOVERING_RETRY'
            ) {
                toast.info('开赛准备中，请 1 秒后重试')
            } else {
                toast.info(res.message || '暂时无法加入本轮，请稍后重试')
            }
            return
        }
        if (res.guest) {
            guestProfile.value = res.guest
            if (res.guest.display_avatar && !avatarAuditPending.value) {
                avatarPreview.value = res.guest.display_avatar
            }
        }
        const joinedId = Number(res.round_id || 0)
        if (joinedId > 0) {
            joinedRoundId.value = joinedId
            waitingForRoundId.value = joinedId
            hasJoinedOnce.value = true
        }
        if (res.joined_count != null) joinedCount.value = Number(res.joined_count) || 0
        counter.reset(0)
        liveCount.value = 0
        frozenCount.value = 0
        rawRank.value = 0
        resultState.value = null
        teamCard.value = null
        finalSubmittedForRun = ''
        if (
            phase.value === 'finished' ||
            phase.value === 'anomaly' ||
            phase.value === 'cancelled' ||
            phase.value === 'idle'
        ) {
            phase.value = 'waiting'
        }
        if (joinedId > 0) {
            activeTuple.value = {
                config_id: Number(authResult.value?.config_id || routeConfigId.value || 0),
                is_rehearsal: isRehearsal.value ? 1 : 0,
                round_id: joinedId,
                run_instance_id:
                    activeTuple.value?.round_id === joinedId ? activeTuple.value.run_instance_id : ''
            }
        }
        toast.success('已加入本轮')
        // WS 已连接时直接等待实时广播，不再重复并发 sync_state + HTTP guestState
        if (!socket.connected.value) {
            void syncStateFromHttp()
        }
    } catch (err: any) {
        toast.error(String(err?.message || '加入失败'))
    } finally {
        joining.value = false
    }
}

async function handleNextRound() {
    waitingForOpening.value = true
    await syncStateFromHttp()
}

function handleReturnWaiting() {
    teamCard.value = null
    resultState.value = null
    frozenCount.value = 0
    rawRank.value = 0
    counter.reset(0)
    liveCount.value = 0
    activeTuple.value = null
    finalSubmittedForRun = ''
    countdownCheckDone = false
    startConfirmDone = false
    joinedRoundId.value = 0
    waitingForRoundId.value = 0
    phase.value = 'waiting'
    if (!socket.connected.value) {
        void syncStateFromHttp()
    }
}

function onChooseAvatar(e: any) {
    const rawPath = String(e?.detail?.avatarUrl || '').trim()
    if (!rawPath) return
    avatarPreview.value = rawPath
    avatarAuditPending.value = true
    void uploadAvatarFlow(rawPath)
}

function compressAvatar(filePath: string): Promise<string> {
    return new Promise((resolve) => {
        try {
            if (typeof (uni as any)?.compressImage !== 'function') {
                resolve(filePath)
                return
            }
            ;(uni as any).compressImage({
                src: filePath,
                quality: 65,
                compressedWidth: 200,
                success: (res: any) => {
                    resolve(String(res?.tempFilePath || filePath))
                },
                fail: () => resolve(filePath)
            })
        } catch {
            resolve(filePath)
        }
    })
}

async function uploadAvatarFlow(rawPath: string) {
    if (uploadingAvatar.value || !ticket.value) return
    uploadingAvatar.value = true
    avatarAuditPending.value = true
    try {
        const compressed = await compressAvatar(rawPath)
        avatarPreview.value = compressed || rawPath
        const res = await interactGuestUploadAvatar(ticket.value, compressed)
        const auditStatus = String(res?.avatar_audit_status || 'pending')
        if (auditStatus === 'approved' && res?.display_avatar) {
            avatarPreview.value = res.display_avatar
            avatarAuditPending.value = false
            if (guestProfile.value) {
                guestProfile.value = {
                    ...guestProfile.value,
                    display_avatar: res.display_avatar,
                    avatar_audit_status: 'approved'
                }
            }
        } else if (auditStatus === 'rejected') {
            avatarPreview.value = ''
            avatarAuditPending.value = false
            if (guestProfile.value) {
                guestProfile.value = {
                    ...guestProfile.value,
                    display_avatar: '',
                    avatar_audit_status: 'rejected'
                }
            }
            toast.info('头像未通过审核，已使用默认头像')
        } else {
            // pending：保留本地预览（半透明 + 审核中角标），不清空预览图
            avatarPreview.value = compressed || rawPath
            avatarAuditPending.value = true
            if (guestProfile.value) {
                guestProfile.value = {
                    ...guestProfile.value,
                    display_avatar: '',
                    avatar_audit_status: auditStatus
                }
            }
        }
    } catch {
        avatarAuditPending.value = false
        avatarPreview.value = String(guestProfile.value?.display_avatar || '')
        toast.info('头像上传失败，已使用默认头像')
    } finally {
        uploadingAvatar.value = false
    }
}

let lastResetRunId = ''
let accelBindToken = 0
let accelListenerBound = false
let accelLastSampleAt = 0
let accelAvgDtMs = 20
let accelDtSamples = 0
let accelSelfHealed = false
let accelGameModeFailed = false
let accelStopPromise: Promise<void> | null = null
let gyroBindToken = 0
let gyroListenerBound = false
let gyroLastSampleAt = 0
let gyroAvgDtMs = 20
let gyroDtSamples = 0
let gyroSelfHealed = false
let gyroGameModeFailed = false
let gyroStopPromise: Promise<void> | null = null

function getGyroApi(): any {
    if (typeof (uni as any)?.startGyroscope === 'function') return uni as any
    const w = (globalThis as any)?.wx
    if (w && typeof w.startGyroscope === 'function') return w
    return null
}

function maybeVibrate(nowMs: number) {
    // 拉长至 >=420ms 轻震节流，减少线性马达回灌加速计与桥接排队开销
    if (nowMs - lastVibrateAt < 420) return
    lastVibrateAt = nowMs
    try {
        if (typeof uni?.vibrateShort === 'function') {
            uni.vibrateShort({ type: 'light' } as any)
        }
    } catch {
        // ignore
    }
}

function triggerPulseVisual(target: 'race' | 'warmup', nowMs: number) {
    if (target === 'race') {
        if (nowMs - lastRacePulseAt < 180) return
        lastRacePulseAt = nowMs
        if (!racePulseTimer) {
            racePulse.value = true
            racePulseTimer = setTimeout(() => {
                racePulse.value = false
                racePulseTimer = null
            }, 90)
        }
    } else {
        if (nowMs - lastWarmupPulseAt < 180) return
        lastWarmupPulseAt = nowMs
        if (!warmupPulseTimer) {
            warmupPulse.value = true
            warmupPulseTimer = setTimeout(() => {
                warmupPulse.value = false
                warmupPulseTimer = null
            }, 90)
        }
    }
}

function flushUiCounters() {
    if (!pageAlive || !pageVisible) return
    const now = Date.now()
    if (phase.value === 'running') {
        const c = counter.getCount()
        if (liveCount.value !== c) {
            liveCount.value = c
        }
        if (pendingRacePulse) {
            pendingRacePulse = false
            triggerPulseVisual('race', now)
        }
        return
    }
    if ((phase.value === 'waiting' || phase.value === 'idle') && warmupActive.value) {
        const c = warmupCounter.getCount()
        if (warmupCount.value !== c) {
            warmupCount.value = c
            if (c > warmupBest.value) warmupBest.value = c
        }
        if (pendingWarmupPulse) {
            pendingWarmupPulse = false
            triggerPulseVisual('warmup', now)
        }
    }
}

function startUiFlushLoop() {
    if (uiFlushTimer) return
    // 独立 80ms 渲染批处理循环：彻底将 50Hz 传感器热路径与 Vue setData 解耦，防止快摇塞满 JSBridge 丢帧
    uiFlushTimer = setInterval(flushUiCounters, 80)
}

function stopUiFlushLoop() {
    if (uiFlushTimer) {
        clearInterval(uiFlushTimer)
        uiFlushTimer = null
    }
    pendingRacePulse = false
    pendingWarmupPulse = false
}

function onStrokeDetected(target: 'race' | 'warmup', nowMs: number) {
    if (target === 'race') {
        guard.setLocalCount(counter.getCount())
        pendingRacePulse = true
    } else {
        pendingWarmupPulse = true
    }
    maybeVibrate(nowMs)
}

function clearRaceSensorWatchdog() {
    if (raceSensorWatchdog) {
        clearTimeout(raceSensorWatchdog)
        raceSensorWatchdog = null
    }
    if (restartSensorWatchdog) {
        clearTimeout(restartSensorWatchdog)
        restartSensorWatchdog = null
    }
}

function armRaceSensorWatchdog(delayMs = 1500) {
    if (activeGameType.value !== 'shake') {
        clearRaceSensorWatchdog()
        return
    }
    if (raceSensorWatchdog) {
        clearTimeout(raceSensorWatchdog)
        raceSensorWatchdog = null
    }
    const armedAt = Date.now()
    raceSensorWatchdog = setTimeout(() => {
        raceSensorWatchdog = null
        if (!pageAlive || !pageVisible || phase.value !== 'running') return
        if ((!accelSampleReceived && !gyroSampleReceived) || lastSensorSampleAt < armedAt) {
            if (!accelSampleReceived || accelLastSampleAt < armedAt) {
                accelActive = false
            }
            if (!gyroSampleReceived || gyroLastSampleAt < armedAt) {
                gyroActive = false
            }
            sensorError.value = SENSOR_SILENT_ERROR_MSG
        }
    }, delayMs)
}

function armRestartAccelWatchdog(token: number, delayMs = 1500) {
    if (restartSensorWatchdog) {
        clearTimeout(restartSensorWatchdog)
        restartSensorWatchdog = null
    }
    restartSensorWatchdog = setTimeout(() => {
        restartSensorWatchdog = null
        if (token !== accelBindToken || !pageAlive || !pageVisible) return
        if (!accelSampleReceived) {
            accelActive = false
            const isWaiting = phase.value === 'waiting' || phase.value === 'idle'
            if (phase.value === 'running' || (isWaiting && warmupActive.value)) {
                sensorError.value = SENSOR_SILENT_ERROR_MSG
            }
        }
    }, delayMs)
}

function stopAccelHardware(): Promise<void> {
    try {
        if (typeof uni?.offAccelerometerChange === 'function') {
            uni.offAccelerometerChange(onAccelChange)
        }
    } catch {
        // ignore
    }
    accelListenerBound = false
    if (typeof uni?.stopAccelerometer !== 'function') {
        return Promise.resolve()
    }
    const p = new Promise<void>((resolve) => {
        let done = false
        const finish = () => {
            if (done) return
            done = true
            resolve()
        }
        setTimeout(finish, 300)
        try {
            uni.stopAccelerometer({
                complete: finish
            })
        } catch {
            finish()
        }
    })
    accelStopPromise = p.finally(() => {
        if (accelStopPromise === p) accelStopPromise = null
    })
    return accelStopPromise
}

function stopGyroHardware(): Promise<void> {
    const api = getGyroApi()
    if (api) {
        try {
            if (typeof api.offGyroscopeChange === 'function') {
                api.offGyroscopeChange(onGyroChange)
            }
        } catch {
            // ignore
        }
    }
    gyroListenerBound = false
    if (!api || typeof api.stopGyroscope !== 'function') {
        return Promise.resolve()
    }
    const p = new Promise<void>((resolve) => {
        let done = false
        const finish = () => {
            if (done) return
            done = true
            resolve()
        }
        setTimeout(finish, 300)
        try {
            api.stopGyroscope({
                complete: finish
            })
        } catch {
            finish()
        }
    })
    gyroStopPromise = p.finally(() => {
        if (gyroStopPromise === p) gyroStopPromise = null
    })
    return gyroStopPromise
}

const onAccelChange = (res: any) => {
    if (!pageAlive || !pageVisible) return
    const now = Date.now()
    accelSampleReceived = true
    lastSensorSampleAt = now
    if (sensorError.value) sensorError.value = ''
    if (accelErrorTimer) {
        clearTimeout(accelErrorTimer)
        accelErrorTimer = null
    }
    if (raceSensorWatchdog) {
        clearTimeout(raceSensorWatchdog)
        raceSensorWatchdog = null
    }
    if (restartSensorWatchdog) {
        clearTimeout(restartSensorWatchdog)
        restartSensorWatchdog = null
    }

    // 观测真实回调间隔：仅当初次 game 档未失败且被系统锁在 normal(200ms=5Hz) 档时，触发一次安全自愈
    if (accelLastSampleAt > 0) {
        const dt = now - accelLastSampleAt
        if (dt > 0 && dt <= 400) {
            accelAvgDtMs = accelDtSamples === 0 ? dt : accelAvgDtMs * 0.75 + dt * 0.25
            accelDtSamples += 1
            if (
                accelDtSamples === 10 &&
                !accelSelfHealed &&
                !accelGameModeFailed &&
                accelAvgDtMs >= 135
            ) {
                accelSelfHealed = true
                restartAccelerometerGameMode()
            }
        }
    }
    accelLastSampleAt = now

    const x = Number(res?.x || 0)
    const y = Number(res?.y || 0)
    const z = Number(res?.z || 0)

    if (phase.value === 'preparing' || phase.value === 'countdown') {
        counter.primeSample(x, y, z, now)
        return
    }

    if (phase.value === 'running') {
        const tuple = activeTuple.value
        if (tuple && tuple.run_instance_id) {
            receivedRunningSampleForRun = `${tuple.round_id}:${tuple.run_instance_id}`
        }
        if (counter.onSample(x, y, z, now)) {
            onStrokeDetected('race', now)
        }
        return
    }

    if ((phase.value === 'waiting' || phase.value === 'idle') && warmupActive.value) {
        if (warmupCounter.onSample(x, y, z, now)) {
            onStrokeDetected('warmup', now)
        }
    }
}

const onGyroChange = (res: any) => {
    if (!pageAlive || !pageVisible) return
    const now = Date.now()
    gyroSampleReceived = true
    lastSensorSampleAt = now
    if (sensorError.value) sensorError.value = ''
    if (accelErrorTimer) {
        clearTimeout(accelErrorTimer)
        accelErrorTimer = null
    }
    if (raceSensorWatchdog) {
        clearTimeout(raceSensorWatchdog)
        raceSensorWatchdog = null
    }

    if (gyroLastSampleAt > 0) {
        const dt = now - gyroLastSampleAt
        if (dt > 0 && dt <= 400) {
            gyroAvgDtMs = gyroDtSamples === 0 ? dt : gyroAvgDtMs * 0.75 + dt * 0.25
            gyroDtSamples += 1
            if (
                gyroDtSamples === 10 &&
                !gyroSelfHealed &&
                !gyroGameModeFailed &&
                gyroAvgDtMs >= 135
            ) {
                gyroSelfHealed = true
                restartGyroscopeGameMode()
            }
        }
    }
    gyroLastSampleAt = now

    const gx = Number(res?.x || 0)
    const gy = Number(res?.y || 0)
    const gz = Number(res?.z || 0)

    if (phase.value === 'preparing' || phase.value === 'countdown') {
        counter.primeGyro(gx, gy, gz, now)
        return
    }

    if (phase.value === 'running') {
        const tuple = activeTuple.value
        if (tuple && tuple.run_instance_id) {
            receivedRunningSampleForRun = `${tuple.round_id}:${tuple.run_instance_id}`
        }
        if (counter.onGyroSample(gx, gy, gz, now)) {
            onStrokeDetected('race', now)
        }
        return
    }

    if ((phase.value === 'waiting' || phase.value === 'idle') && warmupActive.value) {
        if (warmupCounter.onGyroSample(gx, gy, gz, now)) {
            onStrokeDetected('warmup', now)
        }
    }
}

function scheduleSensorErrorIfSilent(msg: string) {
    if (accelSampleReceived || gyroSampleReceived) return
    if (accelErrorTimer) clearTimeout(accelErrorTimer)
    accelErrorTimer = setTimeout(() => {
        accelErrorTimer = null
        if (!pageAlive || !pageVisible || accelSampleReceived || gyroSampleReceived) return
        const isWaiting = phase.value === 'waiting' || phase.value === 'idle'
        if (phase.value === 'running' || (isWaiting && warmupActive.value)) {
            sensorError.value = msg
        }
    }, 550)
}

function restartAccelerometerGameMode() {
    if (!accelActive || !pageAlive || !pageVisible) return
    const token = ++accelBindToken
    accelSampleReceived = false
    accelLastSampleAt = 0
    accelDtSamples = 0
    const tryTier = (tierIdx: number) => {
        if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) return
        const interval: SensorInterval = SENSOR_INTERVAL_TIERS[tierIdx]
        uni.startAccelerometer({
            interval,
            success: () => {
                if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) return
                try {
                    if (typeof uni?.onAccelerometerChange === 'function' && !accelListenerBound) {
                        uni.onAccelerometerChange(onAccelChange)
                        accelListenerBound = true
                    }
                } catch {
                    // ignore
                }
                armRestartAccelWatchdog(token, 1500)
            },
            fail: (err: any) => {
                if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) return
                if (isPrivacyError(err)) {
                    accelActive = false
                    accelListenerBound = false
                    scheduleSensorErrorIfSilent('请先同意隐私政策以启用摇一摇传感器')
                    return
                }
                if (tierIdx === 0) {
                    accelGameModeFailed = true
                    accelSelfHealed = true
                }
                if (tierIdx + 1 < SENSOR_INTERVAL_TIERS.length) {
                    tryTier(tierIdx + 1)
                    return
                }
                // 全部 3 档失败：绝不向已停止的硬件挂载监听，重置 accelActive 允许重试
                accelActive = false
                accelListenerBound = false
                sensorError.value = SENSOR_SILENT_ERROR_MSG
            }
        })
    }
    void stopAccelHardware().then(() => {
        tryTier(0)
    })
}

function restartGyroscopeGameMode() {
    const api = getGyroApi()
    if (!api || !gyroActive || !pageAlive || !pageVisible) return
    const token = ++gyroBindToken
    gyroSampleReceived = false
    gyroLastSampleAt = 0
    gyroDtSamples = 0
    const tryTier = (tierIdx: number) => {
        if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
        const interval: SensorInterval = SENSOR_INTERVAL_TIERS[tierIdx]
        api.startGyroscope({
            interval,
            success: () => {
                if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
                try {
                    if (typeof api.onGyroscopeChange === 'function' && !gyroListenerBound) {
                        api.onGyroscopeChange(onGyroChange)
                        gyroListenerBound = true
                    }
                } catch {
                    // ignore
                }
            },
            fail: (err: any) => {
                if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
                if (isPrivacyError(err)) {
                    gyroActive = false
                    gyroListenerBound = false
                    return
                }
                if (tierIdx === 0) {
                    gyroGameModeFailed = true
                    gyroSelfHealed = true
                }
                if (tierIdx + 1 < SENSOR_INTERVAL_TIERS.length) {
                    tryTier(tierIdx + 1)
                    return
                }
                gyroActive = false
                gyroListenerBound = false
            }
        })
    }
    void stopGyroHardware().then(() => {
        tryTier(0)
    })
}

function bindAccelerometer() {
    if (accelActive) return
    const token = ++accelBindToken
    sensorError.value = ''
    accelSampleReceived = false
    accelLastSampleAt = 0
    accelAvgDtMs = 20
    accelDtSamples = 0
    accelSelfHealed = false
    accelGameModeFailed = false
    if (accelErrorTimer) {
        clearTimeout(accelErrorTimer)
        accelErrorTimer = null
    }
    const ensureAccelListener = () => {
        if (
            token !== accelBindToken ||
            !accelActive ||
            !pageAlive ||
            !pageVisible ||
            accelListenerBound
        ) {
            return
        }
        try {
            if (typeof uni?.offAccelerometerChange === 'function') {
                uni.offAccelerometerChange(onAccelChange)
            }
        } catch {
            // ignore
        }
        try {
            if (typeof uni?.onAccelerometerChange === 'function') {
                uni.onAccelerometerChange(onAccelChange)
                accelListenerBound = true
            }
        } catch {
            // ignore
        }
    }
    try {
        if (typeof uni?.startAccelerometer === 'function') {
            accelActive = true
            let retriedAfterStop = false
            const startWithTier = (tierIdx: number) => {
                if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) return
                const interval: SensorInterval = SENSOR_INTERVAL_TIERS[tierIdx]
                // 严格遵循微信时序：先 startAccelerometer 成功后再挂载 onAccelerometerChange，
                // 并支持 game -> ui -> normal 三级优雅降级。
                uni.startAccelerometer({
                    interval,
                    success: () => {
                        if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) {
                            return
                        }
                        sensorError.value = ''
                        ensureAccelListener()
                    },
                    fail: (err: any) => {
                        if (token !== accelBindToken || !accelActive || !pageAlive || !pageVisible) {
                            return
                        }
                        if (isPrivacyError(err)) {
                            accelActive = false
                            accelListenerBound = false
                            scheduleSensorErrorIfSilent('请先同意隐私政策以启用摇一摇传感器')
                            return
                        }
                        const errMsg = String(err?.errMsg || '').toLowerCase()
                        if (errMsg.includes('already') || errMsg.includes('enable')) {
                            if (!retriedAfterStop && typeof uni?.stopAccelerometer === 'function') {
                                retriedAfterStop = true
                                void stopAccelHardware().then(() => {
                                    if (token === accelBindToken && accelActive && pageAlive && pageVisible) {
                                        startWithTier(tierIdx)
                                    }
                                })
                                return
                            }
                            sensorError.value = ''
                            ensureAccelListener()
                            return
                        }
                        if (tierIdx === 0) {
                            accelGameModeFailed = true
                            accelSelfHealed = true
                        }
                        if (tierIdx + 1 < SENSOR_INTERVAL_TIERS.length) {
                            startWithTier(tierIdx + 1)
                            return
                        }
                        // 全部档位均失败：置 accelActive=false 确保后续可重试，不向未启用的硬件挂监听
                        accelActive = false
                        accelListenerBound = false
                        scheduleSensorErrorIfSilent(SENSOR_SILENT_ERROR_MSG)
                    }
                })
            }
            const pendingStop = accelStopPromise
            if (pendingStop) {
                void pendingStop.then(() => {
                    startWithTier(0)
                })
            } else {
                startWithTier(0)
            }
        } else {
            accelActive = false
            accelListenerBound = false
            sensorError.value = '当前环境不支持摇动传感器，请在微信真机打开'
        }
    } catch {
        accelActive = false
        accelListenerBound = false
        scheduleSensorErrorIfSilent('启动传感器失败，请点击重试或在微信真机打开')
    }
}

function bindGyroscope() {
    if (gyroActive) return
    const api = getGyroApi()
    if (!api) return
    const token = ++gyroBindToken
    gyroSampleReceived = false
    gyroLastSampleAt = 0
    gyroAvgDtMs = 20
    gyroDtSamples = 0
    gyroSelfHealed = false
    gyroGameModeFailed = false
    const ensureGyroListener = () => {
        if (
            token !== gyroBindToken ||
            !gyroActive ||
            !pageAlive ||
            !pageVisible ||
            gyroListenerBound
        ) {
            return
        }
        try {
            if (typeof api.offGyroscopeChange === 'function') {
                api.offGyroscopeChange(onGyroChange)
            }
        } catch {
            // ignore
        }
        try {
            if (typeof api.onGyroscopeChange === 'function') {
                api.onGyroscopeChange(onGyroChange)
                gyroListenerBound = true
            }
        } catch {
            // ignore
        }
    }
    try {
        gyroActive = true
        let retriedAfterStop = false
        const startWithTier = (tierIdx: number) => {
            if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
            const interval: SensorInterval = SENSOR_INTERVAL_TIERS[tierIdx]
            api.startGyroscope({
                interval,
                success: () => {
                    if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
                    ensureGyroListener()
                },
                fail: (err: any) => {
                    if (token !== gyroBindToken || !gyroActive || !pageAlive || !pageVisible) return
                    if (isPrivacyError(err)) {
                        gyroActive = false
                        gyroListenerBound = false
                        return
                    }
                    const errMsg = String(err?.errMsg || '').toLowerCase()
                    if (errMsg.includes('already') || errMsg.includes('enable')) {
                        if (!retriedAfterStop && typeof api.stopGyroscope === 'function') {
                            retriedAfterStop = true
                            void stopGyroHardware().then(() => {
                                if (token === gyroBindToken && gyroActive && pageAlive && pageVisible) {
                                    startWithTier(tierIdx)
                                }
                            })
                            return
                        }
                        ensureGyroListener()
                        return
                    }
                    if (tierIdx === 0) {
                        gyroGameModeFailed = true
                        gyroSelfHealed = true
                    }
                    if (tierIdx + 1 < SENSOR_INTERVAL_TIERS.length) {
                        startWithTier(tierIdx + 1)
                        return
                    }
                    // 无陀螺仪低端安卓机静默降级至新版 9 方向加速度计，不弹红字错误
                    gyroActive = false
                    gyroListenerBound = false
                }
            })
        }
        const pendingStop = gyroStopPromise
        if (pendingStop) {
            void pendingStop.then(() => {
                startWithTier(0)
            })
        } else {
            startWithTier(0)
        }
    } catch {
        gyroActive = false
        gyroListenerBound = false
    }
}

function unbindSensors() {
    accelBindToken += 1
    gyroBindToken += 1
    stopUiFlushLoop()
    clearRaceSensorWatchdog()
    if (accelErrorTimer) {
        clearTimeout(accelErrorTimer)
        accelErrorTimer = null
    }
    void stopAccelHardware()
    void stopGyroHardware()
    accelListenerBound = false
    accelActive = false
    accelSampleReceived = false
    accelLastSampleAt = 0
    accelDtSamples = 0
    accelGameModeFailed = false
    gyroListenerBound = false
    gyroActive = false
    gyroSampleReceived = false
    gyroLastSampleAt = 0
    gyroDtSamples = 0
    gyroGameModeFailed = false
}

function retrySensors() {
    sensorError.value = ''
    unbindSensors()
    syncSensorBinding()
    if (phase.value === 'running') {
        armRaceSensorWatchdog()
    }
}

function syncSensorBinding() {
    const isShake = activeGameType.value === 'shake'
    const isWaiting = phase.value === 'waiting' || phase.value === 'idle'
    const isCountdown = phase.value === 'preparing' || phase.value === 'countdown'
    const needSensor =
        isShake && (isWaiting || joinedRoundId.value > 0) &&
        pageAlive &&
        pageVisible &&
        (phase.value === 'running' || isCountdown || (isWaiting && warmupActive.value))
    const needKeepScreen =
        pageAlive &&
        pageVisible &&
        (phase.value === 'running' ||
            isCountdown ||
            (isShake && isWaiting && warmupActive.value) ||
            (activeGameType.value === 'lucky_draw' && isWaiting && joinedRoundId.value > 0))
    if (needSensor) {
        bindAccelerometer()
        bindGyroscope()
        if (phase.value === 'running' || (isWaiting && warmupActive.value)) {
            startUiFlushLoop()
        } else {
            stopUiFlushLoop()
        }
    } else {
        unbindSensors()
    }
    if (needKeepScreen) {
        screenKeep.enable()
    } else {
        screenKeep.disable()
    }
}

function toggleWarmup() {
    if (activeGameType.value !== 'shake') return
    if (phase.value !== 'waiting' && phase.value !== 'idle') return
    if (warmupActive.value) {
        warmupActive.value = false
        sensorError.value = ''
        syncSensorBinding()
        return
    }
    warmupCounter.reset(warmupCount.value)
    warmupActive.value = true
    syncSensorBinding()
}

function resetWarmup() {
    warmupCounter.reset(0)
    warmupCount.value = 0
    pendingWarmupPulse = false
}

function startRaceSensors() {
    warmupActive.value = false
    syncSensorBinding()
}

function stopRaceSensors(freeze: boolean) {
    if (freeze) {
        if (activeGameType.value === 'red_packet_rain') {
            const frozen = Math.max(0, rainSnapshot.value.score, liveCount.value)
            frozenCount.value = Math.max(frozenCount.value, frozen)
            liveCount.value = frozenCount.value
        } else if (activeGameType.value === 'shake') {
            const frozen = counter.freeze()
            frozenCount.value = frozen
            liveCount.value = frozen
        }
    }
    syncSensorBinding()
}

function startRaceReporting() {
    stopRaceReporting()
    if (activeGameType.value !== 'shake') return
    reportTimer = setInterval(() => {
        if (!pageAlive || phase.value !== 'running') return
        const tuple = activeTuple.value
        if (!tuple || !tuple.run_instance_id) return
        const count = counter.getCount()
        const at = Date.now()
        if (!sampledAt) sampledAt = at
        if (at - sampledAt >= 1000) {
            currentRate.value = Math.max(0, Math.round((count - sampledCount) * 1000 / (at - sampledAt)))
            peakRate.value = Math.max(peakRate.value, currentRate.value)
            sampledAt = at
            sampledCount = count
        }
        if (liveCount.value !== count) liveCount.value = count
        const now = Date.now()
        if (socketConnected.value && socket.connected.value) {
            if (now - lastWsReportAt >= 600) {
                const ok = socket.sendReport({
                    round_id: tuple.round_id,
                    run_instance_id: tuple.run_instance_id,
                    count
                })
                if (ok) {
                    lastWsReportAt = now
                    return
                }
            } else {
                return
            }
        }
        const gap = 1200 + Math.round((Math.random() * 400 - 200))
        if (now - lastHttpReportAt >= gap) {
            lastHttpReportAt = now
            const cfg = buildScoreReportRequestConfig(
                '/wedding_interact/guestReport',
                {
                    config_id: tuple.config_id,
                    is_rehearsal: tuple.is_rehearsal,
                    round_id: tuple.round_id,
                    run_instance_id: tuple.run_instance_id,
                    count,
                    is_final: 0
                },
                ticket.value
            )
            void interactGuestReport(cfg).catch(() => undefined)
        }
    }, 100)
}

function stopRaceReporting() {
    if (reportTimer) {
        clearInterval(reportTimer)
        reportTimer = null
    }
}

function computeSettleAtMs(): number {
    const meta = stateMeta.value || {}
    const now = nowServerMs()
    const settle = Number(meta.settle_at_ms || 0)
    if (settle > now) return settle
    const roundEnd = Number(meta.round_end_ms || 0)
    if (roundEnd > 0) return roundEnd + 2500
    return now + 2000
}

async function submitRainFinalOnce(tuple: ShakeRunTuple) {
    const runKey = `${tuple.round_id}:${tuple.run_instance_id}`
    if (finalSubmittedForRun === runKey || finalInFlight) return
    finalInFlight = true
    finalSubmittedForRun = runKey
    const snap = rainSnapshot.value
    const finalScore = Math.max(0, snap.score, liveCount.value)
    frozenCount.value = finalScore
    let acked = false
    try {
        if (socketConnected.value && socket.connected.value) {
            try {
                const wsRes = await socket.sendGameActionOverWs(
                    {
                        game_type: 'red_packet_rain',
                        action: 'rain_report',
                        round_id: tuple.round_id,
                        run_instance_id: tuple.run_instance_id,
                        payload: {
                            round_id: tuple.round_id,
                            run_instance_id: tuple.run_instance_id,
                            score: finalScore,
                            hits: snap.hits || [],
                            is_final: true,
                            hit_count: snap.hit_count,
                            jackpot_count: snap.jackpot_count,
                            bomb_count: snap.bomb_count,
                            max_combo: snap.max_combo
                        }
                    },
                    700
                )
                if (wsRes?.accepted && wsRes?.final_ack) {
                    acked = true
                    const confirmed = Math.max(0, Number(wsRes.confirmed_count || 0))
                    frozenCount.value = confirmed
                }
            } catch {
                // fallback to HTTP
            }
        }
        if (!acked && ticket.value) {
            for (let attempt = 0; attempt < 2 && !acked; attempt += 1) {
                try {
                    const httpRes = await interactGuestGameAction(
                        ticket.value,
                        {
                            game_type: 'red_packet_rain',
                            action: 'rain_report',
                            round_id: tuple.round_id,
                            run_instance_id: tuple.run_instance_id,
                            score: finalScore,
                            hits: snap.hits || [],
                            is_final: 1,
                            hit_count: snap.hit_count,
                            jackpot_count: snap.jackpot_count,
                            bomb_count: snap.bomb_count,
                            max_combo: snap.max_combo
                        },
                        { timeout: 1100 }
                    )
                    if (httpRes?.accepted) {
                        acked = Boolean(httpRes.final_ack ?? true)
                        const confirmed = Math.max(0, Number(httpRes.confirmed_count || 0))
                        frozenCount.value = confirmed
                    }
                } catch {
                    if (attempt === 0) {
                        await new Promise((resolve) => setTimeout(resolve, 450))
                    }
                }
            }
        }
    } finally {
        finalInFlight = false
    }
    await pollFinishedResult()
}

async function submitFinalOnce() {
    const tuple = activeTuple.value
    if (!tuple || !tuple.run_instance_id) return
    if (
        activeGameType.value === 'lucky_draw' ||
        activeGameType.value === 'rps_knockout' ||
        activeGameType.value === 'blessing_wall'
    ) {
        return
    }
    if (activeGameType.value === 'heartbeat_stop') {
        await pollFinishedResult()
        return
    }
    if (activeGameType.value === 'red_packet_rain') {
        await submitRainFinalOnce(tuple)
        return
    }
    const runKey = `${tuple.round_id}:${tuple.run_instance_id}`
    if (finalSubmittedForRun === runKey || finalInFlight) return
    const currentCount = counter.getCount()
    // 页面隐藏期间传感器被卸载且从未收到过赛中采样时，避免误提 0 分覆盖已有成绩
    if (!pageVisible && currentCount === 0 && receivedRunningSampleForRun !== runKey) {
        return
    }
    finalInFlight = true
    finalSubmittedForRun = runKey
    const finalCount = counter.isFrozen() ? counter.getCount() : counter.freeze()
    frozenCount.value = finalCount
    const settleAtMs = computeSettleAtMs()
    try {
        const res = await sendFinalWsWithHttpFallback({
            isWsOpen: () => socketConnected.value && socket.connected.value,
            sendWsFinal: async (payload) => {
                try {
                    return await socket.sendFinalOverWs(payload, 600)
                } catch {
                    return null
                }
            },
            wsTimeoutMs: 600,
            httpUrl: '/wedding_interact/guestReport',
            tuple,
            finalCount,
            ticket: ticket.value,
            settleAtMs,
            now: () => nowServerMs(),
            sleep: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
            executeHttp: (cfg) => interactGuestReport<ShakeFinalReportResponse>(cfg)
        })
        if (res.acked) {
            if (res.confirmedCount > 0) {
                frozenCount.value = Math.max(frozenCount.value, res.confirmedCount)
            }
        }
    } catch {
        // 静默降级
    } finally {
        finalInFlight = false
    }
    // ACK 后拉取最终结果
    await pollFinishedResult()
}

async function pollFinishedResult() {
    // WS 在线时先等待 2000ms，由 WS round_finished 零 HTTP 推送接管结果
    if (socketConnected.value && socket.connected.value) {
        await new Promise((resolve) => setTimeout(resolve, 2000))
    }
    for (let i = 0; i < 6; i++) {
        if (!pageAlive) return
        if (
            (phase.value === 'finished' && resultState.value && !cacheMissing.value) ||
            phase.value === 'waiting' ||
            phase.value === 'cancelled' ||
            phase.value === 'anomaly'
        ) {
            return
        }
        if (!finalizeInFlight && ticket.value) {
            try {
                const res = await interactGuestState(ticket.value)
                if (res && (res.status === 'finished' || res.phase === 'finished')) {
                    handleHttpStateResult(res)
                    if (resultState.value && !cacheMissing.value) return
                }
            } catch {
                // ignore
            }
        }
        await new Promise((resolve) => setTimeout(resolve, 1000))
    }
}

async function finalizeResult(payload: any) {
    if (payload?.finished_lookup) {
        applyFinishedLookup(payload.finished_lookup)
    }
    if ((!resultState.value || cacheMissing.value) && !finalizeInFlight && ticket.value) {
        finalizeInFlight = true
        try {
            const res = await interactGuestState(ticket.value)
            if (res) handleHttpStateResult(res)
        } catch {
            // ignore
        } finally {
            finalizeInFlight = false
        }
    }
    const curRoundId = Number(
        payload?.active_round_id ||
            payload?.round_id ||
            stateMeta.value?.active_round_id ||
            activeTuple.value?.round_id ||
            0
    )
    triggerWinVibrationIfNeeded(curRoundId)
    void loadTeamCard()
    void loadGuestHistory(true)
}

async function loadTeamCard() {
    if (!ticket.value || teamCard.value) return
    try {
        const cfgId = Number(authResult.value?.config_id || routeConfigId.value || 0)
        teamCard.value = await interactGuestTeamCard(ticket.value, cfgId > 0 ? { config_id: cfgId } : {})
    } catch {
        // ignore
    }
}

async function handleModeSwitched(_nextMode?: string) {
    if (modeSwitching || (!routeConfigId.value && !routeOrderId.value)) return
    modeSwitching = true
    resetModeScopedState()
    if (socket.connected.value) socket.disconnect()
    try {
        const code = await getWxCode()
        const res = await interactGuestAuth({
            ...(routeConfigId.value > 0 ? { config_id: routeConfigId.value } : {}),
            ...(routeOrderId.value > 0 ? { order_id: routeOrderId.value } : {}),
            code
        })
        applyAuthResult(res)
        toast.info(Number(res.is_rehearsal || 0) === 1 ? '已切换到彩排模式' : '已切换到正式模式')
    } catch {
        toast.info('模式已切换，请重新扫码进入')
    } finally {
        modeSwitching = false
    }
}

function tickPhaseByClock() {
    if (!pageAlive || !pageVisible) return
    if (phase.value === 'running') {
        const meta = stateMeta.value || {}
        const start = Number(meta.round_start_ms || 0)
        const end = Number(meta.round_end_ms || 0)
        const now = nowServerMs()
        if (end > 0) {
            const remain = Math.max(0, end - now)
            raceRemainingSec.value = Math.ceil(remain / 1000)
            const rawDurationSec = Number(meta.duration_sec || 0)
            const duration =
                rawDurationSec > 0 ? rawDurationSec * 1000 : start > 0 && end > start ? end - start : 0
            if (duration > 0) {
                raceProgress.value =
                    Math.round(Math.min(1, Math.max(0, 1 - remain / duration)) * 100) / 100
            }
            if (remain <= 0) {
                guard.advanceLocalPhase('draining')
                phase.value = 'draining'
                clearRaceSensorWatchdog()
                stopRaceSensors(true)
                stopRaceReporting()
                void submitFinalOnce()
            }
        }
    }
}

function openStaff(item: InteractTeamStaffItem) {
    void interactGuestFunnel(ticket.value, 'staff_view').catch(() => undefined)
    rememberInteractFunnelContext(
        ticket.value,
        Number(authResult.value?.config_id || routeConfigId.value || 0),
        Number(authResult.value?.is_rehearsal || 0) === 1
    )
    uni.navigateTo({
        url: `/packages/pkg-catalog/pages/staff-detail/staff-detail?id=${item.staff_id}`
    })
}

function openMemorial() {
    const token = String(teamCard.value?.memorial_share_token || '').trim()
    if (!token) return
    void interactGuestFunnel(ticket.value, 'card_click').catch(() => undefined)
    rememberInteractFunnelContext(
        ticket.value,
        Number(authResult.value?.config_id || routeConfigId.value || 0),
        Number(authResult.value?.is_rehearsal || 0) === 1
    )
    uni.navigateTo({
        url: `/packages/pkg-wedding/pages/memorial-card/memorial-card?share_token=${encodeURIComponent(token)}`
    })
}

function cleanup() {
    pageAlive = false
    pageVisible = false
    warmupActive.value = false
    try {
        unbindSensors()
    } catch {
        // ignore
    }
    stopRaceReporting()
    clearCountdownTicks()
    clearRaceSensorWatchdog()
    stopTickLoop()
    if (racePulseTimer) {
        clearTimeout(racePulseTimer)
        racePulseTimer = null
    }
    if (warmupPulseTimer) {
        clearTimeout(warmupPulseTimer)
        warmupPulseTimer = null
    }
    screenKeep.disable()
    try {
        socket.destroy()
    } catch {
        // ignore
    }
}

onLoad((options: any) => {
    pageAlive = true
    pageVisible = true
    parseRouteParams(options)
    void bootstrap()
})

onShow(() => {
    pageVisible = true
    if (authResult.value) {
        startTickLoop()
    }
    syncSensorBinding()
    if (phase.value === 'running') {
        armRaceSensorWatchdog()
    } else if (phase.value === 'preparing' || phase.value === 'countdown') {
        scheduleCountdownTicks()
    }
    if (entryHubMode.value) {
        if (!hubFirstShowHandled) {
            hubFirstShowHandled = true
        } else {
            void loadEntryHubRooms()
        }
    } else if (ticket.value) {
        void syncStateFromHttp()
        if (historyVisible.value) {
            void loadGuestHistory(true)
        }
    }
})

onHide(() => {
    pageVisible = false
    unbindSensors()
    stopTickLoop()
    clearCountdownTicks()
    clearRaceSensorWatchdog()
    screenKeep.disable()
})

onUnload(() => {
    cleanup()
})
</script>

<style lang="scss" scoped>
.stage {
    position: relative;
    overflow-x: hidden;
    min-height: 100vh;
    box-sizing: border-box;
    padding: 0 var(--page-gutter);
    padding-bottom: calc(var(--sp-6) + var(--safe-bottom));
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-red-gold-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-red-gold-top) 0%,
            var(--c-interact-red-gold-mid) 46%,
            var(--c-interact-red-gold-bot) 100%
        );
    color: var(--c-stage-ink);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}

.stage-glow {
    position: absolute;
    top: -120rpx;
    left: 50%;
    width: 680rpx;
    height: 440rpx;
    transform: translateX(-50%);
    border-radius: var(--r-pill);
    background: radial-gradient(circle, var(--c-stage-gold-bg-strong) 0%, transparent 72%);
    pointer-events: none;
    z-index: 0;
}
.stage-glow--bottom {
    top: auto;
    bottom: -180rpx;
    width: 620rpx;
    height: 360rpx;
    opacity: 0.55;
}

.theme-red_gold {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-red-gold-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-red-gold-top) 0%,
            var(--c-interact-red-gold-mid) 46%,
            var(--c-interact-red-gold-bot) 100%
        );
}
.theme-champagne_gold {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-champagne-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-champagne-top) 0%,
            var(--c-interact-champagne-mid) 46%,
            var(--c-interact-champagne-bot) 100%
        );
}
.theme-ivory_pearl {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-ivory-glow) 0%, transparent 52%),
        linear-gradient(
            180deg,
            var(--c-interact-ivory-top) 0%,
            var(--c-interact-ivory-mid) 48%,
            var(--c-interact-ivory-bot) 100%
        );
}
.theme-starry_navy {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-starry-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-starry-top) 0%,
            var(--c-interact-starry-mid) 48%,
            var(--c-interact-starry-bot) 100%
        );
}
.theme-emerald_palace {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-emerald-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-emerald-top) 0%,
            var(--c-interact-emerald-mid) 48%,
            var(--c-interact-emerald-bot) 100%
        );
}
.theme-rose_velvet {
    background:
        radial-gradient(circle at 50% 0%, var(--c-interact-rose-glow) 0%, transparent 50%),
        linear-gradient(
            180deg,
            var(--c-interact-rose-top) 0%,
            var(--c-interact-rose-mid) 48%,
            var(--c-interact-rose-bot) 100%
        );
}

.head {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding-top: var(--sp-2);
}
.head__left {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 6rpx;
    min-width: 0;
}
.head__title-row {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
    min-width: 0;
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
    min-width: 0;
}
.head__nick {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}
.head__count {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    flex-shrink: 0;
}
.head__status {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    flex-shrink: 0;
    padding: 8rpx 18rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
}
.head__status.is-live {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}
.head__status-t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}
.dot {
    width: 12rpx;
    height: 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-ink-muted);
}
.dot.is-on {
    background: var(--c-stage-success);
    box-shadow: 0 0 12rpx var(--c-stage-success);
}
.tag {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-20);
    border: 1rpx solid transparent;
    flex-shrink: 0;
}
.tag--warn {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}

.panel {
    position: relative;
    z-index: 1;
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.panel--hero {
    border-color: var(--c-stage-line-strong);
    box-shadow: var(--shadow-stage-gold);
}
.panel__head-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.ready-pill {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 4rpx 16rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}
.ready-pill__dot {
    width: 10rpx;
    height: 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-success);
}
.ready-pill__text {
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    color: var(--c-stage-success);
}
.panel--center {
    margin-top: var(--sp-7);
    align-items: center;
    text-align: center;
}
.panel--settling {
    padding: var(--sp-5) var(--sp-4);
    border-color: var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
}
.settling-ring {
    width: 72rpx;
    height: 72rpx;
    border-radius: var(--r-pill);
    border: 4rpx solid var(--c-stage-gold-bg-strong);
    border-top-color: var(--c-stage-gold);
    margin-bottom: var(--sp-1);
    animation: stageSpin 1s linear infinite;
}
.settling-count {
    font-family: var(--font-serif);
    font-size: var(--fs-number);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}
.panel--result {
    margin-top: var(--sp-1);
    border-color: var(--c-stage-line-strong);
}
.panel__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-18);
    letter-spacing: 0.18em;
    color: var(--c-stage-gold);
}
.panel__title {
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
    line-height: var(--lh-tight);
}
.panel__desc {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-2);
    line-height: var(--lh-body);
}

.sk {
    border-radius: var(--r-sm);
    background: var(--c-stage-surface-2);
}
.sk--line {
    width: 100%;
    height: 32rpx;
}
.sk--btn {
    width: 100%;
    height: 88rpx;
    border-radius: var(--r-pill);
}

.join-form {
    margin-top: var(--sp-2);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
}
.avatar-btn {
    position: relative;
    width: 160rpx;
    height: 160rpx;
    margin: 0;
    padding: 0;
    border-radius: var(--r-pill);
    overflow: visible;
    background: var(--c-stage-surface-2);
    border: 2rpx solid var(--c-stage-gold-border);
    box-shadow: 0 0 0 8rpx var(--c-stage-gold-bg);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--c-stage-gold-soft);
}
.avatar-btn::after {
    border: none;
}
.avatar-btn__img {
    width: 100%;
    height: 100%;
    border-radius: var(--r-pill);
}
.avatar-btn__img.is-pending {
    opacity: 0.45;
}
.avatar-btn__placeholder {
    width: 100%;
    height: 100%;
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}
.avatar-btn__pending {
    position: absolute;
    left: 50%;
    bottom: -10rpx;
    transform: translateX(-50%);
    padding: 4rpx 16rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-warning-border);
    white-space: nowrap;
}
.avatar-btn__pending-t {
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
    color: var(--c-stage-warning);
}
.avatar-btn__badge {
    position: absolute;
    right: 2rpx;
    bottom: 2rpx;
    width: 44rpx;
    height: 44rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    border: 2rpx solid var(--c-stage-surface);
}
.join-form__hint {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.nick-input {
    width: 100%;
    height: 92rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    color: var(--c-stage-ink);
    font-size: var(--fs-md);
    box-sizing: border-box;
}
.nick-input__ph {
    color: var(--c-stage-ink-3);
}

.joined-card {
    margin-top: var(--sp-1);
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.joined-card__profile {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    min-width: 0;
    flex: 1;
}
.joined-card__avatar-wrap {
    position: relative;
    flex-shrink: 0;
}
.joined-card__avatar {
    width: 80rpx;
    height: 80rpx;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
    flex-shrink: 0;
}
.joined-card__avatar.is-pending {
    opacity: 0.45;
}
.joined-card__pending {
    position: absolute;
    left: 50%;
    bottom: -8rpx;
    transform: translateX(-50%);
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-warning-border);
    font-size: var(--fs-16);
    color: var(--c-stage-warning);
    white-space: nowrap;
}
.joined-card__avatar--init {
    background: var(--c-stage-gold-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}
.joined-card__init {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}
.joined-card__info {
    display: flex;
    flex-direction: column;
    gap: 4rpx;
    min-width: 0;
}
.joined-card__name {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.joined-card__sub {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

/* 提前练手卡片 */
.warmup-card {
    position: relative;
    z-index: 1;
    padding: var(--sp-3) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
    transition: border-color var(--dur-base) var(--ease-out), box-shadow var(--dur-base) var(--ease-out);
}
.warmup-card.is-active {
    border-color: var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
}
.warmup-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.warmup-card__title-wrap {
    display: flex;
    flex-direction: column;
    gap: 6rpx;
    min-width: 0;
    flex: 1;
}
.warmup-card__title-row {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.warmup-card__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.warmup-card__badge {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}
.warmup-card__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.warmup-toggle {
    flex-shrink: 0;
    min-width: 120rpx;
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
}
.warmup-toggle.is-on {
    background: var(--c-stage-surface-2);
    color: var(--c-stage-gold-soft);
    border: 1rpx solid var(--c-stage-gold-border);
}
.warmup-toggle__text {
    font-size: var(--fs-xs);
    font-weight: var(--fw-semibold);
    color: inherit;
}

.warmup-stage {
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-3);
}
.warmup-orb {
    position: relative;
    width: 240rpx;
    height: 240rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform var(--dur-fast) var(--ease-spring);
}
.warmup-orb.is-pulse {
    transform: scale(1.09);
}
.warmup-orb__ring {
    position: absolute;
    inset: 0;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
    background: radial-gradient(circle, var(--c-stage-gold-bg-strong) 0%, transparent 72%);
}
.warmup-orb.is-pulse .warmup-orb__ring {
    box-shadow: 0 0 36rpx var(--c-stage-gold-bg-strong);
}
.warmup-orb__core {
    position: relative;
    width: 196rpx;
    height: 196rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line-strong);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
}
.warmup-orb__num {
    font-family: var(--font-serif);
    font-size: 92rpx;
    font-weight: var(--fw-semibold);
    line-height: 1;
    color: var(--c-stage-gold-soft);
}
.warmup-orb__unit {
    margin-top: 4rpx;
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}
.warmup-stage__meta {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.warmup-stage__tier {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}
.warmup-stage__actions {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    flex-shrink: 0;
}
.warmup-stage__best {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.warmup-reset {
    min-height: 72rpx;
    padding: 0 var(--sp-3);
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
}
.warmup-reset__t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}

.sensor-alert {
    width: 100%;
    box-sizing: border-box;
    padding: var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-warning-bg);
    border: 1rpx solid var(--c-stage-warning-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
    text-align: center;
}
.sensor-alert__t {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
    line-height: var(--lh-body);
}
.sensor-alert__btn {
    min-height: 76rpx;
    padding: 0 var(--sp-4);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
}
.sensor-alert__btn-t {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: inherit;
}

.cta {
    width: 100%;
    min-height: 96rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    box-sizing: border-box;
    box-shadow: var(--shadow-interact-cta);
}
.cta--ghost {
    background: var(--c-stage-surface-2);
    color: var(--c-stage-gold-soft);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: none;
}
.cta.is-busy {
    opacity: 0.6;
}
.cta__text {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: inherit;
}

.voucher-inline {
    margin-top: var(--sp-1);
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.voucher-inline__left {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}
.voucher-inline__title-row {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.voucher-inline__label {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}
.voucher-inline__count {
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-18);
    color: var(--c-stage-gold-soft);
}
.voucher-inline__prize {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-2);
}
.voucher-inline__right {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    flex-shrink: 0;
    color: var(--c-stage-gold-soft);
}
.voucher-inline__code {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    letter-spacing: 0.12em;
    color: var(--c-stage-gold-soft);
}

/* 倒计时全屏舞台 */
.countdown-layer {
    position: relative;
    z-index: 1;
    flex: 1;
    min-height: 70vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--sp-4);
}
.countdown-layer__eyebrow {
    font-family: var(--font-serif);
    font-size: var(--fs-22);
    letter-spacing: 0.24em;
    color: var(--c-stage-gold);
}
.countdown-orb {
    position: relative;
    width: 420rpx;
    height: 420rpx;
    display: flex;
    align-items: center;
    justify-content: center;
}
.countdown-orb__halo {
    position: absolute;
    border-radius: var(--r-pill);
    border: 2rpx solid var(--c-stage-gold-border);
}
.countdown-orb__halo--outer {
    inset: 0;
    opacity: 0.45;
    animation: stagePulseRing 1s ease-out infinite;
}
.countdown-orb__halo--inner {
    inset: 36rpx;
    background: radial-gradient(circle, var(--c-stage-gold-bg-strong) 0%, transparent 72%);
}
.countdown-layer__hint {
    font-size: var(--fs-lg);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}
.countdown-layer__ready {
    position: relative;
    font-size: 96rpx;
    font-weight: var(--fw-semibold);
    letter-spacing: 0.14em;
    color: var(--c-stage-gold-soft);
    text-shadow: 0 0 48rpx var(--c-stage-gold-bg-strong);
}
.countdown-layer__num {
    position: relative;
    font-family: var(--font-serif);
    font-size: 280rpx;
    font-weight: var(--fw-semibold);
    line-height: 1;
    color: var(--c-stage-gold-soft);
    text-shadow: 0 0 64rpx var(--c-stage-gold-bg-strong);
}
.countdown-layer__cta {
    max-width: 460rpx;
}

/* 赛中主舞台 */
.race-stage {
    position: relative;
    z-index: 1;
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--sp-4);
    padding: var(--sp-3) 0;
}
.race-timer-pill {
    display: inline-flex;
    align-items: center;
    gap: var(--sp-2);
    padding: 12rpx 32rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-card);
}
.race-timer-pill.is-urgent {
    background: var(--c-stage-danger-bg);
    border-color: var(--c-stage-danger-border);
}
.race-timer-pill__label {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}
.race-timer-pill__val {
    font-family: var(--font-serif);
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
    line-height: 1;
}
.race-timer-pill.is-urgent .race-timer-pill__val {
    color: var(--c-stage-danger);
}

.race-orb {
    position: relative;
    width: 470rpx;
    height: 470rpx;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: transform var(--dur-fast) var(--ease-spring);
}
.race-orb.is-pulse {
    transform: scale(1.07);
}
.race-orb__ring {
    position: absolute;
    border-radius: var(--r-pill);
}
.race-orb__ring--outer {
    inset: 0;
    mask-image: radial-gradient(circle closest-side,transparent 94%,var(--c-stage-ink) 95%);
    border: 2rpx solid var(--c-stage-gold-border);
    opacity: 0.5;
}
.race-orb.is-pulse .race-orb__ring--outer {
    box-shadow: 0 0 48rpx var(--c-stage-gold-bg-strong);
    opacity: 0.95;
}
.race-orb__ring--mid {
    inset: 26rpx;
    border: 2rpx solid var(--c-stage-line-strong);
    background: radial-gradient(circle, var(--c-stage-gold-bg-strong) 0%, transparent 74%);
}
.race-orb__core {
    position: relative;
    width: 376rpx;
    height: 376rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface);
    border: 2rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
}
.race-count {
    font-family: var(--font-serif);
    font-size: 184rpx;
    font-weight: var(--fw-semibold);
    line-height: 1;
    color: var(--c-stage-gold-soft);
}
.race-label {
    font-size: var(--fs-xs);
    color: var(--c-stage-ink-2);
}

.race-meter {
    width: 100%;
    padding: var(--sp-3) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    box-sizing: border-box;
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.race-meter__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.race-meter__hint {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}
.race-meter__pct {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.race-progress {
    width: 100%;
    height: 18rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    overflow: hidden;
}
.race-progress__bar {
    height: 100%;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    transition: width var(--dur-fast) var(--ease-out);
}

.result-head {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-1);
    padding: var(--sp-3) 0 var(--sp-2);
}
.result-count {
    font-family: var(--font-serif);
    font-size: 176rpx;
    font-weight: var(--fw-semibold);
    line-height: 1;
    color: var(--c-stage-gold-soft);
}
.result-rank-pill {
    margin-top: var(--sp-1);
    padding: 8rpx 28rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}
.result-rank {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}
.result-zero-tip {
    margin-top: var(--sp-1);
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.result-note {
    font-size: var(--fs-22);
    color: var(--c-stage-warning);
    text-align: center;
}

.claim-card {
    position: relative;
    overflow: hidden;
    margin-top: var(--sp-2);
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
    text-align: center;
}
.claim-card--muted {
    background: var(--c-stage-surface-2);
    border-color: var(--c-stage-line);
    box-shadow: none;
}
@keyframes stageSpin {
    from {
        transform: rotate(0deg);
    }
    to {
        transform: rotate(360deg);
    }
}
@keyframes stagePulseRing {
    0% {
        transform: scale(0.94);
        opacity: 0.65;
    }
    100% {
        transform: scale(1.08);
        opacity: 0.1;
    }
}

.team {
    margin-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.team__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}
.team__title {
    font-size: var(--fs-xl);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.team__sub {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.team__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.staff {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    gap: var(--sp-3);
    color: var(--c-stage-ink-3);
}
.staff__avatar {
    width: 88rpx;
    height: 88rpx;
    border-radius: var(--r-pill);
    overflow: hidden;
    flex-shrink: 0;
}
.staff__avatar--init {
    background: var(--c-stage-gold-bg);
    display: flex;
    align-items: center;
    justify-content: center;
}
.staff__init {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}
.staff__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 4rpx;
}
.staff__name {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.staff__role {
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}
.staff__intro {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}

.memorial-btn {
    margin-top: var(--sp-2);
    min-height: 96rpx;
    padding: 0 var(--sp-4);
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    color: var(--c-stage-on-gold);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: var(--sp-1);
}
.memorial-btn__t {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
}

/* 全部轮次与领奖码快捷条 */
.history-bar {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
    padding: 14rpx var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink-2);
}
.history-bar.is-won {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}
.history-bar__left {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.history-bar__badge {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    flex-shrink: 0;
}
.history-bar__badge-t {
    font-size: var(--fs-20);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}
.history-bar__code {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    letter-spacing: 0.1em;
    color: var(--c-stage-gold-soft);
}
.history-bar__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink);
}
.history-bar__sub {
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    padding: 2rpx 12rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    flex-shrink: 0;
}
.history-bar__right {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    flex-shrink: 0;
    color: var(--c-stage-gold-soft);
}
.history-bar__action {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}

/* 无参入场大厅 */
.hub {
    position: relative;
    z-index: 1;
    padding-top: var(--sp-3);
    display: flex;
    flex-direction: column;
    gap: var(--sp-4);
}
.hub-hero {
    align-items: center;
    text-align: center;
    padding: var(--sp-5) var(--sp-4);
    gap: var(--sp-3);
}
.hub-scan-btn {
    margin-top: var(--sp-1);
    gap: var(--sp-1);
}
.hub-sk {
    gap: var(--sp-2);
}
.hub-empty {
    align-items: center;
    text-align: center;
    padding: var(--sp-5) var(--sp-4);
    gap: var(--sp-3);
}
.hub-empty__title {
    font-size: var(--fs-lg);
}
.hub-empty__desc {
    line-height: var(--lh-body);
}
.hub-rooms {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.hub-rooms__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.hub-rooms__title {
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.hub-rooms__list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.hub-room {
    padding: var(--sp-3) var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line-strong);
    box-shadow: var(--shadow-stage-card);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.hub-room__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.hub-room__title {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-lg);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.hub-room__tags {
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    flex-shrink: 0;
}
.hub-room__meta {
    display: flex;
    align-items: center;
    gap: var(--sp-2);
    min-width: 0;
}
.hub-room__meta-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.hub-room__foot {
    padding-top: var(--sp-2);
    border-top: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.hub-room__badges {
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.hub-room__won {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-20);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}
.hub-room__rounds {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
}
.hub-room__enter {
    display: inline-flex;
    align-items: center;
    gap: 4rpx;
    color: var(--c-stage-gold-soft);
}
.hub-room__enter-t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}

/* 全部轮次与我的领奖码抽屉 */
.history-mask {
    position: fixed;
    inset: 0;
    z-index: 60;
    background: var(--c-stage-mask);
    display: flex;
    align-items: flex-end;
    justify-content: center;
}
.history-sheet {
    width: 100%;
    max-height: 82vh;
    box-sizing: border-box;
    padding: var(--sp-3) var(--sp-4) calc(var(--sp-4) + var(--safe-bottom));
    border-radius: var(--r-xl) var(--r-xl) 0 0;
    background: var(--c-stage-surface);
    border-top: 1rpx solid var(--c-stage-gold-border);
    box-shadow: var(--shadow-stage-gold);
    display: flex;
    flex-direction: column;
    gap: var(--sp-3);
}
.history-sheet__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.history-tabs {
    flex: 1;
    min-width: 0;
    display: inline-flex;
    align-items: center;
    gap: 8rpx;
    padding: 6rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
}
.history-tab {
    flex: 1;
    min-height: 64rpx;
    padding: 0 var(--sp-2);
    border-radius: var(--r-pill);
    display: flex;
    align-items: center;
    justify-content: center;
}
.history-tab.is-active {
    background: var(--c-stage-gold-grad);
}
.history-tab__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-medium);
    color: var(--c-stage-ink-2);
}
.history-tab.is-active .history-tab__t {
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}
.history-sheet__close {
    width: 64rpx;
    height: 64rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    color: var(--c-stage-ink-2);
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.history-sheet__scroll {
    height: 62vh;
    width: 100%;
}
.history-list {
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
    padding-bottom: var(--sp-2);
}
.history-empty {
    padding: var(--sp-6) var(--sp-4);
    text-align: center;
}
.history-empty__t {
    font-size: var(--fs-md);
    color: var(--c-stage-ink-3);
}

/* 轮次历史卡片 */
.round-card {
    padding: var(--sp-3);
    border-radius: var(--r-lg);
    background: var(--c-stage-surface-2);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    flex-direction: column;
    gap: var(--sp-2);
}
.round-card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.round-card__title-wrap {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.round-card__title {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.round-status {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
    border: 1rpx solid transparent;
    flex-shrink: 0;
}
.round-status.is-finished {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}
.round-status.is-live {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
    border-color: var(--c-stage-success-border);
}
.round-status.is-wait {
    color: var(--c-stage-ink-2);
    background: var(--c-stage-surface);
    border-color: var(--c-stage-line);
}
.round-status.is-void {
    color: var(--c-stage-warning);
    background: var(--c-stage-warning-bg);
    border-color: var(--c-stage-warning-border);
}
.round-card__prize-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.round-card__prize {
    flex: 1;
    min-width: 0;
    font-size: var(--fs-22);
    color: var(--c-stage-gold-soft);
}
.round-card__limit {
    font-size: var(--fs-20);
    color: var(--c-stage-ink-3);
    flex-shrink: 0;
}
.winner-list {
    display: flex;
    flex-direction: column;
    gap: 12rpx;
}
.winner-row {
    padding: 12rpx var(--sp-2);
    border-radius: var(--r-md);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-line);
    display: flex;
    align-items: center;
    gap: var(--sp-2);
}
.winner-row.is-me {
    background: var(--c-stage-gold-bg);
    border-color: var(--c-stage-gold-border);
}
.winner-row__rank {
    width: 38rpx;
    text-align: center;
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink-3);
    flex-shrink: 0;
}
.winner-row__rank.is-top {
    color: var(--c-stage-gold-soft);
}
.winner-row__avatar {
    width: 56rpx;
    height: 56rpx;
    border-radius: var(--r-pill);
    flex-shrink: 0;
}
.winner-row__avatar--init {
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: center;
}
.winner-row__init {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-gold-soft);
}
.winner-row__name-wrap {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 8rpx;
}
.winner-row__name {
    font-size: var(--fs-md);
    color: var(--c-stage-ink);
}
.winner-row__me {
    padding: 2rpx 10rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    font-size: var(--fs-16);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
    flex-shrink: 0;
}
.winner-row__prize {
    max-width: 200rpx;
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
    flex-shrink: 0;
}
.round-card__empty {
    padding: var(--sp-2) 0;
    text-align: center;
}
.round-card__empty-t {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-3);
}
.round-my-code {
    margin-top: 4rpx;
    padding: 14rpx var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-gold-bg-strong);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.round-my-code__label {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
}
.round-my-code__val {
    flex: 1;
    font-family: var(--font-serif);
    font-size: var(--fs-2xl);
    font-weight: var(--fw-semibold);
    letter-spacing: 0.14em;
    color: var(--c-stage-gold-soft);
}
.round-my-code__status {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
}
.round-my-code__status.is-done {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}
.round-my-code__status.is-pending {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}

/* 我的领奖码卡片 */
.voucher-card {
    padding: var(--sp-4);
    border-radius: var(--r-lg);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: var(--sp-2);
    text-align: center;
}
.voucher-card__head {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--sp-2);
}
.voucher-card__title-wrap {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: var(--sp-1);
}
.voucher-card__round {
    font-size: var(--fs-md);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-ink);
}
.voucher-card__badge {
    padding: 4rpx 14rpx;
    border-radius: var(--r-pill);
    font-size: var(--fs-18);
    font-weight: var(--fw-medium);
    flex-shrink: 0;
}
.voucher-card__badge.is-done {
    color: var(--c-stage-success);
    background: var(--c-stage-success-bg);
    border: 1rpx solid var(--c-stage-success-border);
}
.voucher-card__badge.is-pending {
    color: var(--c-stage-gold-soft);
    background: var(--c-stage-surface);
    border: 1rpx solid var(--c-stage-gold-border);
}
.voucher-card__prize {
    font-size: var(--fs-lg);
    font-weight: var(--fw-medium);
    color: var(--c-stage-gold-soft);
}
.voucher-card__code {
    font-family: var(--font-serif);
    font-size: 120rpx;
    font-weight: var(--fw-semibold);
    line-height: 1.05;
    letter-spacing: 0.16em;
    color: var(--c-stage-gold-soft);
}
.voucher-card__tip {
    font-size: var(--fs-22);
    color: var(--c-stage-ink-2);
    line-height: var(--lh-body);
}
.tag--game {
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    color: var(--c-stage-gold-soft);
}
.rain-result-stats {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: var(--sp-2);
    margin-top: var(--sp-1);
}
.rain-result-stat {
    padding: 4rpx 18rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
    font-size: var(--fs-20);
    color: var(--c-stage-gold-soft);
}
.perfect-gold-badge {
    padding: 8rpx 26rpx;
    border-radius: var(--r-pill);
    background: var(--c-stage-gold-grad);
    margin-bottom: var(--sp-1);
}
.perfect-gold-badge__t {
    font-size: var(--fs-22);
    font-weight: var(--fw-semibold);
    color: var(--c-stage-on-gold);
}
.blessing-quote-box {
    max-width: 100%;
    padding: var(--sp-2) var(--sp-3);
    border-radius: var(--r-md);
    background: var(--c-stage-gold-bg);
    border: 1rpx solid var(--c-stage-gold-border);
}
.blessing-quote-box__t {
    font-size: var(--fs-md);
    color: var(--c-stage-gold-soft);
    line-height: 1.5;
    word-break: break-all;
}
.stage {
    &.theme-red_gold { --c-stage-gold:var(--interact-red); }
    &.theme-ivory_pearl { --c-stage-gold:var(--interact-ivory); }
    &.theme-starry_navy { --c-stage-gold:var(--interact-navy); }
    &.theme-emerald_palace { --c-stage-gold:var(--interact-emerald); }
    &.theme-rose_velvet { --c-stage-gold:var(--interact-rose); }
    .cta { min-height:var(--interact-action); transition:transform var(--interact-press); }
    .cta:not(.cta--ghost) { background:linear-gradient(120deg,var(--c-stage-gold-soft),var(--c-stage-gold)); }
    .t-num { font-family:var(--interact-mono); font-variant-numeric:tabular-nums; }
    .panel--hero,.panel--result,.race-stage { animation:v12-enter var(--interact-enter); }
    .panel--hero { background:var(--c-stage-surface); border-radius:32rpx; padding:34rpx; }
    .panel--hero .panel__title { font:600 46rpx var(--interact-serif); }
}
.v12-picker,.v12-chase,.v12-prize { color:var(--c-stage-gold); font-size:28rpx; }
.v12-picker,.v12-chase { background:var(--c-stage-gold-bg); padding:26rpx; border-radius:24rpx; }
.v12-chase { display:flex; justify-content:space-between; width:100%; box-sizing:border-box; }
@keyframes v12-enter { from { opacity:0; transform:translateY(18rpx); } }
@media (prefers-reduced-motion: reduce) {
    .stage .panel--hero,
    .stage .panel--result,
    .stage .race-stage {
        animation: none;
    }
}
</style>
