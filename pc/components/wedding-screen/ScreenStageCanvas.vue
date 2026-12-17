<template>
    <div
        class="stage"
        :class="[
            `stage--${normalizedTheme}`,
            {
                'is-compact': compact,
                'is-qr-role': screenRole === 'qr',
                'is-light-theme': isLightTheme,
                'has-custom-bg': hasActiveBg
            }
        ]"
        :style="stagePaddingStyle"
    >
        <!-- 自定义上传背景图层（LCP 视觉主图） -->
        <img
            v-if="hasActiveBg"
            :src="safeBgImageUrl"
            class="stage__bg-img"
            alt=""
            fetchpriority="high"
            decoding="async"
            @error="markImgFailed(safeBgImageUrl)"
        />
        <div
            v-if="hasActiveBg"
            class="stage__bg-scrim"
            :style="bgScrimStyle"
            aria-hidden="true"
        />
        <!-- 氛围微光层 -->
        <div class="stage__ambient" aria-hidden="true" />

        <div class="stage__inner">
            <!-- 礼仪装饰四角边框 -->
            <span class="stage__corner stage__corner--tl" aria-hidden="true" />
            <span class="stage__corner stage__corner--tr" aria-hidden="true" />
            <span class="stage__corner stage__corner--bl" aria-hidden="true" />
            <span class="stage__corner stage__corner--br" aria-hidden="true" />

            <!-- 顶部品牌与婚礼信息栏（全场景统一品牌露出，不影响比赛主视觉） -->
            <header class="stage__brand-bar">
                <div class="brand-lockup">
                    <div class="brand-lockup__emblem">
                        <img
                            v-if="canRenderImg(brandLogo)"
                            :src="brandLogo"
                            class="brand-lockup__logo"
                            :alt="brandName"
                            @error="markImgFailed(brandLogo)"
                        />
                        <span v-else class="brand-lockup__monogram">{{ brandMonogram }}</span>
                    </div>
                    <div class="brand-lockup__copy">
                        <span class="brand-lockup__name">{{ brandName }}</span>
                        <span v-if="brandSlogan" class="brand-lockup__slogan">{{ brandSlogan }}</span>
                    </div>
                </div>

                <div v-if="isRehearsal" class="stage__rehearsal-badge">彩排演练中 · 非正式数据</div>

                <div class="brand-bar__right">
                    <template v-if="showBrandBarMeta">
                        <span v-if="serviceDate" class="brand-pill">{{ serviceDate }}</span>
                        <span v-if="serviceAddress" class="brand-pill brand-pill--venue">{{ serviceAddress }}</span>
                    </template>
                    
                </div>
            </header>

            <!-- 专属超大扫码屏 -->
            <template v-if="screenRole === 'qr'">
                <div class="qr-screen">
                    <div class="qr-screen__couple">{{ coupleDisplayTitle }}</div>

                    <div class="qr-screen__card">
                        <div class="qr-screen__code">
                            <img
                                v-if="qrcode && qrcode.ok && canRenderImg(qrcode.url)"
                                :src="qrcode.url"
                                class="qr-screen__img"
                                alt="扫码参与婚礼互动"
                                @error="markImgFailed(qrcode.url)"
                            />
                            <div v-else class="qr-screen__fallback">
                                <div class="qr-screen__fallback-title">请使用微信扫码参与</div>
                                <div class="qr-screen__fallback-scene">入口编号 {{ qrcode?.scene || '—' }}</div>
                                <div v-if="qrcode && !qrcode.ok && qrcode.reason" class="qr-screen__fallback-reason">
                                    {{ qrcode.reason }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="qr-screen__stats">
                        <div class="qr-screen__count">
                            <span class="qr-screen__count-num">{{ joinedCount }}</span>
                            <span class="qr-screen__count-label">位宾客已报名</span>
                        </div>
                        <div v-if="currentRoundTitle" class="qr-screen__round">{{ currentRoundTitle }}</div>
                    </div>
                </div>
            </template>

            <!-- 异常 / 作废 提示卡 -->
            <template v-else-if="viewMode === 'notice'">
                <div class="notice">
                    <div class="notice__icon">{{ phase === 'cancelled' ? '✕' : '!' }}</div>
                    <div class="notice__title">
                        {{ phase === 'cancelled' ? '本轮已作废' : '现场连接异常' }}
                    </div>
                    <div class="notice__desc">
                        {{
                            phase === 'cancelled'
                                ? '请等候主持人开启下一轮互动'
                                : '系统正在自动恢复，请稍候片刻'
                        }}
                    </div>
                </div>
            </template>

            <LightTogetherStage v-else-if="normalizedGameType === 'light_together' && (viewMode === 'race' || viewMode === 'result')"
                :photo="safeBgImageUrl" :names="coupleDisplayTitle" :date="serviceDate" :finished="viewMode === 'result'"
                :state="activeGameState || finalSnapshot?.game_state" :now="Number(nowMs || 0)" />
            <!-- 倒计时阶段 -->
            <template v-else-if="viewMode === 'countdown'">
                <div class="countdown">
                    <div class="countdown__eyebrow">{{ currentRoundTitle || activeGameOption.label }}</div>
                    <div class="countdown__digit" aria-live="polite">{{ bigCountdownDigit }}</div>
                    <div class="countdown__hint">{{ countdownHint }}</div>
                    <div v-if="currentPrizeName" class="countdown__prize">奖品 · {{ currentPrizeName }}</div>
                    <div class="countdown__bar">
                        <div class="countdown__bar-fill" :style="{ transform: `scaleX(${clampedRatio})` }" />
                    </div>
                </div>
            </template>

            <!-- 竞速 / 互动进行阶段（按游戏类型分发） -->
            <template v-else-if="viewMode === 'race'">
                <LuckyDrawStage
                    v-if="normalizedGameType === 'lucky_draw'"
                    mode="rolling"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :draw-candidates="drawCandidates"
                    :final-snapshot="finalSnapshot"
                    :joined-count="joinedCount"
                    :can-control="canControl"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                    @open-box="emit('open-box', $event)"
                />
                <RedPacketRainStage
                    v-else-if="normalizedGameType === 'red_packet_rain'"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :top-rows="topRows"
                    :joined-count="joinedCount"
                    :online-guests="onlineGuests"
                    :remaining-ms="remainingMs"
                    :progress-ratio="progressRatio"
                    :max-combo="Number(activeGameState?.max_combo || 0)"
                    :latest-jackpot="latestJackpot"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <HeartbeatStopStage
                    v-else-if="normalizedGameType === 'heartbeat_stop'"
                    mode="race"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :round-start-ms="roundStartMs"
                    :server-now-offset-ms="serverNowOffsetMs"
                    :remaining-ms="remainingMs"
                    :progress-ratio="progressRatio"
                    :locked-count="lockedCount"
                    :joined-count="joinedCount"
                    :final-snapshot="finalSnapshot"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <RpsKnockoutStage
                    v-else-if="normalizedGameType === 'rps_knockout'"
                    mode="race"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :final-snapshot="finalSnapshot"
                    :now-ms="nowMs"
                    :latest-cheer="latestCheer"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <article v-else-if="normalizedGameType === 'blessing_wall' && focused" class="focus-letter">
                    <span class="focus-letter__frame" aria-hidden="true" />
                    <span class="focus-letter__eyebrow">精选寄语 · 浪漫定格</span>
                    <span class="focus-letter__mark" aria-hidden="true">“</span>
                    <p>{{ focused.content }}</p>
                    <small>—— {{ focused.display_nickname }}</small>
                </article>
                <BlessingWallStage
                    v-else-if="normalizedGameType === 'blessing_wall'"
                    mode="race"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :blessings="blessings"
                    :final-snapshot="finalSnapshot"
                    :joined-count="joinedCount"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <div v-else class="race">
                    <div class="race__head">
                        <div class="race__head-left">
                            <div class="race__eyebrow">{{ currentRoundTitle || '摇一摇现场赛' }}</div>
                            <div v-if="currentPrizeName" class="race__prize">奖品 · {{ currentPrizeName }}</div>
                        </div>
                        <div class="race__head-right">
                            <span v-if="phase === 'draining' || phase === 'settling'" class="race__status-badge">
                                {{ phase === 'settling' ? '正在结算' : '停止摇动 · 统计中' }}
                            </span>
                            <div class="race__timer">
                                <span class="race__timer-num">{{ remainingSeconds }}</span>
                                <span class="race__timer-unit">秒</span>
                            </div>
                        </div>
                    </div>

                    <div class="race__progress">
                        <div class="race__progress-fill" :style="{ transform: `scaleX(${clampedRatio})` }" />
                    </div>

                    <div class="race__meta">
                        <span>已加入 {{ joinedCount }} 人</span>
                        <span>{{ remainingSeconds <= 5 ? '最后冲刺' : clampedRatio < .2 ? '起跑' : '追赶中' }}</span>
                    </div>

                    <TransitionGroup class="race__tracks" name="place" tag="div" :class="{ sprint: remainingSeconds <= 5 }">
                        <div key="empty" v-if="topRows.length === 0" class="race__empty">宾客摇动后，实时赛道将在这里展开</div>
                        <div
                            v-for="(row, idx) in topRows.slice(0, 10)"
                            :key="row.guest_key || row.openid || idx"
                            class="track"
                            :class="`track--rank-${Math.min(10, idx + 1)}`"
                        >
                            <div class="track__rank">{{ row.rank }}</div>
                            <div class="track__avatar">
                                <img
                                    v-if="canRenderImg(row.display_avatar)"
                                    :src="row.display_avatar"
                                    alt=""
                                    @error="markImgFailed(row.display_avatar)"
                                />
                                <span v-else>{{ avatarInitial(row.display_nickname) }}</span>
                            </div>
                            <div class="track__main">
                                <div class="track__name">{{ row.display_nickname }}</div>
                                <div class="track__bar">
                                    <div
                                        class="track__bar-fill"
                                        :style="{ transform: `scaleX(${trackRatio(row.score)})` }"
                                    />
                                    <span class="track-runner" :style="{ left: (trackRatio(row.score) * 100) + '%' }">
                                        <img v-if="canRenderImg(row.display_avatar)" :src="row.display_avatar" alt="" />
                                        <span v-else>{{ avatarInitial(row.display_nickname) }}</span>
                                    </span>
                                </div>
                            </div>
                            <div class="track__score">{{ row.score }}</div>
                        </div>
                    </TransitionGroup>
                </div>
            </template>

            <!-- 结果阶段 -->
            <template v-else-if="viewMode === 'result'">
                <LuckyDrawStage
                    v-if="normalizedGameType === 'lucky_draw'"
                    :server-now-offset-ms="serverNowOffsetMs"
                    mode="result"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :draw-candidates="drawCandidates"
                    :final-snapshot="finalSnapshot"
                    :joined-count="joinedCount"
                    :can-control="canControl"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                    @open-box="emit('open-box', $event)"
                />
                <HeartbeatStopStage
                    v-else-if="normalizedGameType === 'heartbeat_stop'"
                    mode="result"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :round-start-ms="roundStartMs"
                    :server-now-offset-ms="serverNowOffsetMs"
                    :remaining-ms="remainingMs"
                    :progress-ratio="progressRatio"
                    :locked-count="lockedCount"
                    :joined-count="joinedCount"
                    :final-snapshot="finalSnapshot"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <RpsKnockoutStage
                    v-else-if="normalizedGameType === 'rps_knockout'"
                    mode="result"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :game-state="activeGameState"
                    :final-snapshot="finalSnapshot"
                    :now-ms="nowMs"
                    :latest-cheer="latestCheer"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <BlessingWallStage
                    v-else-if="normalizedGameType === 'blessing_wall'"
                    mode="result"
                    :phase="normalizedPhase"
                    :round-title="currentRoundTitle"
                    :prize-name="currentPrizeName"
                    :game-config="activeGameConfig"
                    :blessings="blessings"
                    :final-snapshot="finalSnapshot"
                    :joined-count="joinedCount"
                    :is-light-theme="isLightTheme"
                    :compact="compact"
                />
                <div v-else class="result">
                    <div class="result__head">
                        <div class="result__eyebrow">{{ currentRoundTitle || '本轮结果' }}</div>
                        <div class="result__title">
                            {{ pageWinners.length ? '恭喜以下幸运宾客' : '本轮暂无中奖宾客' }}
                        </div>
                        <div v-if="currentPrizeName" class="result__prize">奖品 · {{ currentPrizeName }}</div>
                    </div>

                    <template v-if="pageWinners.length">
                        <!-- 第 1 页：前三领奖台 + 4~10 名次卡 -->
                        <template v-if="currentPage === 0">
                            <div v-if="podium.length" class="podium">
                                <div
                                    v-for="item in podiumOrdered"
                                    :key="item.guest_key || item.openid || item.rank"
                                    class="podium__slot"
                                    :class="`podium__slot--rank-${item.rank}`"
                                >
                                    <div class="podium__avatar">
                                        <img
                                            v-if="canRenderImg(item.display_avatar)"
                                            :src="item.display_avatar"
                                            alt=""
                                            @error="markImgFailed(item.display_avatar)"
                                        />
                                        <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                                    </div>
                                    <div class="podium__name">{{ item.display_nickname }}</div>
                                    <span v-if="Number(item.is_tie_break_won) === 1" class="tie-break-pill">
                                        同分抽签胜出
                                    </span>
                                    <div class="podium__score">
                                        {{ item.score }}<span v-if="isRedPacketRain" class="score-unit"> 福气值</span>
                                    </div>
                                    <div class="podium__block">
                                        <span class="podium__medal">{{ medalText(item.rank) }}</span>
                                        <span class="podium__rank-no">NO.{{ item.rank }}</span>
                                    </div>
                                </div>
                            </div>

                            <div v-if="restOfFirstPage.length" class="result__grid">
                                <div
                                    v-for="item in restOfFirstPage"
                                    :key="item.guest_key || item.openid || item.rank"
                                    class="result-card"
                                >
                                    <div class="result-card__rank">{{ item.rank }}</div>
                                    <div class="result-card__avatar">
                                        <img
                                            v-if="canRenderImg(item.display_avatar)"
                                            :src="item.display_avatar"
                                            alt=""
                                            @error="markImgFailed(item.display_avatar)"
                                        />
                                        <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                                    </div>
                                    <div class="result-card__info">
                                        <div class="result-card__name">{{ item.display_nickname }}</div>
                                        <span
                                            v-if="Number(item.is_tie_break_won) === 1"
                                            class="tie-break-pill tie-break-pill--compact"
                                        >
                                            同分抽签胜出
                                        </span>
                                    </div>
                                    <div class="result-card__score">
                                        {{ item.score }}<span v-if="isRedPacketRain" class="score-unit"> 福气值</span>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- 第 2+ 页：11~20 名次卡 -->
                        <template v-else>
                            <div class="result__grid result__grid--page2">
                                <div
                                    v-for="item in pageWinners"
                                    :key="item.guest_key || item.openid || item.rank"
                                    class="result-card"
                                >
                                    <div class="result-card__rank">{{ item.rank }}</div>
                                    <div class="result-card__avatar">
                                        <img
                                            v-if="canRenderImg(item.display_avatar)"
                                            :src="item.display_avatar"
                                            alt=""
                                            @error="markImgFailed(item.display_avatar)"
                                        />
                                        <span v-else>{{ avatarInitial(item.display_nickname) }}</span>
                                    </div>
                                    <div class="result-card__info">
                                        <div class="result-card__name">{{ item.display_nickname }}</div>
                                        <span
                                            v-if="Number(item.is_tie_break_won) === 1"
                                            class="tie-break-pill tie-break-pill--compact"
                                        >
                                            同分抽签胜出
                                        </span>
                                    </div>
                                    <div class="result-card__score">
                                        {{ item.score }}<span v-if="isRedPacketRain" class="score-unit"> 福气值</span>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <!-- 多页翻页控制 -->
                        <div v-if="totalPages > 1" class="result__pager">
                            <button
                                type="button"
                                class="result__pager-btn"
                                :disabled="currentPage === 0"
                                @click="goToPage(currentPage - 1)"
                            >
                                ‹ 上一页
                            </button>
                            <div class="result__pager-dots">
                                <button
                                    v-for="p in totalPages"
                                    :key="p"
                                    type="button"
                                    class="result__pager-dot"
                                    :class="{ 'is-active': currentPage === p - 1 }"
                                    :aria-label="`第 ${p} 页`"
                                    @click="goToPage(p - 1)"
                                >
                                    {{ p }}
                                </button>
                            </div>
                            <button
                                type="button"
                                class="result__pager-toggle"
                                @click="toggleAutoPaging"
                            >
                                {{ pausedAutoPaging ? '继续翻页' : '暂停翻页' }}
                            </button>
                            <button
                                type="button"
                                class="result__pager-btn"
                                :disabled="currentPage >= totalPages - 1"
                                @click="goToPage(currentPage + 1)"
                            >
                                下一页 ›
                            </button>
                        </div>
                    </template>
                    <div v-else class="result__empty">
                        <div class="result__empty-desc">本轮未产生中奖名额，敬请期待下一轮互动</div>
                    </div>

                    <div v-if="tieBreakNotice" class="result__tie-notice" role="status">
                        {{ tieBreakNotice }}
                    </div>
                </div>
            </template>

            <!-- 迎宾主屏 -->
            <template v-else-if="viewMode === 'welcome'">
                <div class="welcome">
                    <div class="welcome__hero">
                        <div class="welcome__eyebrow">{{ brandName }} · 荣誉呈献</div>
                        <div class="welcome__couple">{{ coupleDisplayTitle }}</div>
                        <div class="welcome__divider" aria-hidden="true">
                            <span class="welcome__divider-line" />
                            <span class="welcome__divider-diamond" />
                            <span class="welcome__divider-line" />
                        </div>
                        <div v-if="serviceDate || serviceAddress" class="welcome__meta">
                            <span v-if="serviceDate">{{ serviceDate }}</span>
                            <span v-if="serviceDate && serviceAddress" class="welcome__dot">·</span>
                            <span v-if="serviceAddress">{{ serviceAddress }}</span>
                        </div>
                        <div class="welcome__subtitle">
                            {{ currentRoundTitle ? `互动预告 · ${currentRoundTitle}` : '感谢莅临 · 现场互动即将开启' }}
                        </div>

                        <!-- 本场婚礼服务团队名片带 -->
                        <div v-if="serviceTeam.length" class="welcome__team">
                            <span class="welcome__team-label">本场统筹团队</span>
                            <div class="welcome__team-list">
                                <div
                                    v-for="(member, mIdx) in serviceTeam"
                                    :key="`${member.category_name}-${member.name}-${mIdx}`"
                                    class="team-badge"
                                >
                                    <span class="team-badge__avatar">
                                        <img
                                            v-if="canRenderImg(member.avatar)"
                                            :src="member.avatar"
                                            alt=""
                                            @error="markImgFailed(member.avatar)"
                                        />
                                        <span v-else>{{ avatarInitial(member.name) }}</span>
                                    </span>
                                    <span class="team-badge__role">{{ member.category_name }}</span>
                                    <span class="team-badge__name">{{ member.name }}</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="welcome__dock">
                        <div class="welcome__footer">
                            <div class="welcome__qr-mini">
                                <img
                                    v-if="qrcode && qrcode.ok && canRenderImg(qrcode.url)"
                                    :src="qrcode.url"
                                    class="welcome__qr-img"
                                    alt="扫码参与婚礼互动"
                                    @error="markImgFailed(qrcode.url)"
                                />
                                <div v-else class="welcome__qr-fallback">扫码</div>
                            </div>
                            <div class="welcome__footer-text">
                                <div class="welcome__footer-title">微信扫码 · 提前加入婚礼现场互动</div>
                                <div class="welcome__footer-sub">
                                    当前已有 <strong>{{ joinedCount }}</strong> 位宾客就绪
                                    <span v-if="currentPrizeName"> · 奖品：{{ currentPrizeName }}</span>
                                </div>
                            </div>
                        </div>

                        <div v-if="canRenderImg(brandFollowQr) || brandSlogan" class="welcome__brand-card">
                            <div v-if="canRenderImg(brandFollowQr)" class="welcome__qr-mini welcome__qr-mini--brand">
                                <img
                                    :src="brandFollowQr"
                                    class="welcome__qr-img"
                                    :alt="brandName"
                                    @error="markImgFailed(brandFollowQr)"
                                />
                            </div>
                            <div class="welcome__footer-text">
                                <div class="welcome__footer-title">{{ brandName }}</div>
                                <div class="welcome__footer-sub">
                                    {{ canRenderImg(brandFollowQr) ? '扫码关注品牌 · 预约同款婚礼团队' : brandSlogan }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- 扫码等待入场厅 -->
            <template v-else>
                <div class="waiting">
                    <div class="waiting__head">
                        <div class="waiting__eyebrow">诚邀您参与</div>
                        <div class="waiting__couple">{{ coupleDisplayTitle }}</div>
                    </div>

                    <div class="gather" aria-hidden="true">
                        <div v-for="(guest,i) in recentGuests.slice(0,10)" :key="guest.guest_key || i" class="gather__guest"
                            :style="{ top: (13 + Math.floor(i/2)*17) + '%', [i%2 ? 'right' : 'left']: (2 + (i * 7) % 5) + '%' }">
                            <img v-if="canRenderImg(guest.display_avatar)" :src="guest.display_avatar" alt="" @error="markImgFailed(guest.display_avatar)" />
                            <span v-else>{{ avatarInitial(guest.display_nickname) }}</span>
                        </div>
                    </div>
                    <div class="waiting__body">
                        <div class="waiting__qr-card">
                            <div class="waiting__qr-frame">
                                <img
                                    v-if="qrcode && qrcode.ok && canRenderImg(qrcode.url)"
                                    :src="qrcode.url"
                                    class="waiting__qr-img"
                                    alt="扫码参与婚礼互动"
                                    @error="markImgFailed(qrcode.url)"
                                />
                                <div v-else class="waiting__qr-fallback">
                                    <div class="waiting__qr-fallback-title">微信扫码 · 参与现场互动</div>
                                    <div class="waiting__qr-fallback-scene">
                                        入口编号 {{ qrcode?.scene || '—' }}
                                    </div>
                                </div>
                            </div>
                            <div class="waiting__qr-caption">微信扫码加入现场互动</div>
                        </div>

                        <div class="waiting__side">
                            <div class="waiting__round">
                                <div class="waiting__round-label">
                                    <span>{{ normalizedPhase === 'cancelled' ? '等待下一轮' : '报名开放' }}</span>
                                    <span class="waiting__game-pill">{{ activeGameOption.shortLabel }}</span>
                                </div>
                                <div class="waiting__round-title">{{ currentRoundTitle || '等待开启现场互动' }}</div>
                                <div v-if="currentPrizeName" class="waiting__round-prize">
                                    奖品 · {{ currentPrizeName }}
                                </div>
                            </div>

                            <div class="waiting__joined">
                                <span class="waiting__joined-num">{{ joinedCount }}</span>
                                <span class="waiting__joined-label">位宾客已报名</span>
                            </div>

                        </div>
                    </div>
                </div>
            </template>

            <!-- 底部品牌与团队常驻印记条（等待 / 结果 / 扫码屏） -->
            <footer
                v-if="viewMode === 'result' && normalizedGameType !== 'light_together' && serviceTeamSummary"
                class="stage__brand-foot"
            >
                <span class="stage__brand-foot-main">
                    {{ brandName }}<template v-if="brandSlogan"> · {{ brandSlogan }}</template>
                </span>
                <span v-if="serviceTeamSummary" class="stage__brand-foot-team">
                    本场服务团队：{{ serviceTeamSummary }}
                </span>

            </footer>
        </div>
    </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import {
    getInteractGameOption,
    normalizeInteractGameType,
    normalizeScreenSkinTheme,
    paginateWinners,
    resolveStageViewMode,
    type BlessingItem,
    type BrandShowcase,
    type InteractGameType,
    type RainJackpotNotice,
    type RpsCheerNotice,
    type ScreenSkinTheme,
    type ScreenTopItem,
    type ScreenTopRow,
    type StageViewMode
} from '~/utils/wedding-screen-protocol'
import LightTogetherStage from '~/components/wedding-screen/stages/LightTogetherStage.vue'
import LuckyDrawStage from '~/components/wedding-screen/stages/LuckyDrawStage.vue'
import RedPacketRainStage from '~/components/wedding-screen/stages/RedPacketRainStage.vue'
import HeartbeatStopStage from '~/components/wedding-screen/stages/HeartbeatStopStage.vue'
import RpsKnockoutStage from '~/components/wedding-screen/stages/RpsKnockoutStage.vue'
import BlessingWallStage from '~/components/wedding-screen/stages/BlessingWallStage.vue'

interface FinalWinnerRow {
    guest_key?: string
    seq_no?: number
    openid?: string
    score?: number
    rank?: number
    winner_rank_no?: number
    raw_rank_no?: number
    display_nickname?: string
    display_avatar?: string
    prize_name?: string
    is_tie_break_won?: number | boolean
}

interface StageWinnerRow extends ScreenTopRow {
    is_tie_break_won?: number
}

const props = withDefaults(
    defineProps<{
        skinTheme: ScreenSkinTheme | string
        bgImageUrl?: string
        bgOpacity?: number
        brandShowcase?: BrandShowcase | null
        ledSafeMarginPct: 0 | 3 | 5
        isRehearsal: boolean
        screenRole: 'console' | 'stage' | 'main' | 'mirror' | 'qr'
        screenScene: 'welcome' | 'waiting' | 'race' | 'result'
        phase: string
        coupleNames: string
        serviceDate: string
        serviceAddress: string
        currentRoundTitle: string
        currentPrizeName: string
        joinedCount: number
        onlineGuests: number
        qrcode: { ok: boolean; url: string; scene: string; reason: string } | null
        recentGuests: Array<{ guest_key: string; openid?: string; seq_no?: number; display_nickname: string; display_avatar: string }>
        topRows: Array<{ guest_key: string; openid?: string; seq_no?: number; score: number; rank: number; display_nickname: string; display_avatar: string }>
        finalSnapshot: any
        countdownLabel: string
        remainingMs: number
        progressRatio: number
        compact?: boolean
        activeGameType?: InteractGameType | string
        activeGameConfig?: Record<string, unknown> | null
        activeGameState?: Record<string, unknown> | null
        drawCandidates?: ScreenTopItem[]
        latestJackpot?: RainJackpotNotice | null
        lockedCount?: number
        latestCheer?: RpsCheerNotice | null
        blessings?: BlessingItem[]
        roundStartMs?: number
        serverNowOffsetMs?: number
        nowMs?: number
        canControl?: boolean
    }>(),
    {
        compact: false,
        bgImageUrl: '',
        bgOpacity: 45,
        brandShowcase: null,
        activeGameType: 'shake',
        activeGameConfig: null,
        activeGameState: null,
        drawCandidates: () => [],
        latestJackpot: null,
        lockedCount: 0,
        latestCheer: null,
        blessings: () => [],
        roundStartMs: 0,
        serverNowOffsetMs: 0,
        nowMs: 0,
        canControl: false
    }
)

const emit = defineEmits<{
    (e: 'open-box', boxIndex: number): void
}>()

const normalizedGameType = computed<InteractGameType>(() => normalizeInteractGameType(props.activeGameType))
const activeGameOption = computed(() => getInteractGameOption(normalizedGameType.value))
const isRedPacketRain = computed(() => normalizedGameType.value === 'red_packet_rain')
const countdownHint = computed(() => {
    if (normalizedGameType.value === 'red_packet_rain') {
        const theme = String(props.activeGameConfig?.rain_theme || 'red_packet').toLowerCase()
        return theme === 'wedding_candy' ? '单手点落喜糖 · 抢夺甜蜜福气' : '单手点落红包 · 抢夺满屏福气'
    }
    if (normalizedGameType.value === 'heartbeat_stop') {
        return '看清前 3 秒节奏 · 盲数定格目标瞬间'
    }
    return '拿稳手机 · 准备开摇'
})

const normalizedTheme = computed<ScreenSkinTheme>(() => normalizeScreenSkinTheme(props.skinTheme))
const isLightTheme = computed(() => normalizedTheme.value === 'ivory_pearl')
const safeBgImageUrl = computed(() => String(props.bgImageUrl || '').trim())

const failedImgUrls = ref<Record<string, boolean>>({})

function markImgFailed(url: string | undefined | null) {
    const key = String(url || '').trim()
    if (!key || failedImgUrls.value[key]) return
    failedImgUrls.value = { ...failedImgUrls.value, [key]: true }
}

function canRenderImg(url: string | undefined | null): boolean {
    const key = String(url || '').trim()
    return Boolean(key) && !failedImgUrls.value[key]
}

const hasActiveBg = computed(() => canRenderImg(safeBgImageUrl.value))
const normalizedBgOpacity = computed(() => {
    const n = Number(props.bgOpacity)
    if (!Number.isFinite(n)) return 45
    return Math.min(85, Math.max(0, Math.round(n)))
})
const bgScrimStyle = computed(() => {
    const alpha = normalizedBgOpacity.value / 100
    const edgeAlpha = Math.min(0.92, alpha + 0.16)
    if (isLightTheme.value) {
        return {
            background: `linear-gradient(160deg, rgba(252, 248, 240, ${alpha.toFixed(2)}) 0%, rgba(244, 235, 218, ${edgeAlpha.toFixed(2)}) 100%)`
        }
    }
    return {
        background: `radial-gradient(ellipse at 50% 35%, rgba(12, 8, 10, ${(alpha * 0.78).toFixed(2)}) 0%, rgba(8, 5, 8, ${edgeAlpha.toFixed(2)}) 100%)`
    }
})

const brandName = computed(() => String(props.brandShowcase?.name || '').trim() || '格林社婚礼')
const brandSlogan = computed(() => String(props.brandShowcase?.slogan || '').trim() || '高端婚礼司仪 · 定制全案统筹')
const brandLogo = computed(() => String(props.brandShowcase?.logo || '').trim())
const brandMonogram = computed(() => brandName.value.slice(0, 1) || '礼')
const brandFollowQr = computed(
    () => String(props.brandShowcase?.mnp_qrcode || props.brandShowcase?.oa_qrcode || '').trim()
)
const serviceTeam = computed(() =>
    Array.isArray(props.brandShowcase?.service_team)
        ? props.brandShowcase!.service_team.filter((m) => m && m.name).slice(0, 6)
        : []
)
const serviceTeamSummary = computed(() =>
    serviceTeam.value.map((m) => `${m.category_name} ${m.name}`).join(' · ')
)

const normalizedMarginPct = computed(() => {
    const n = Number(props.ledSafeMarginPct)
    return n === 3 || n === 5 ? n : 0
})

const stagePaddingStyle = computed(() => {
    const pct = normalizedMarginPct.value
    if (pct <= 0) return { padding: '0' }
    if (props.compact) {
        return { padding: `calc(${pct} * 0.5625%) ${pct}%` }
    }
    return { padding: `${pct}vh ${pct}vw` }
})

const coupleDisplayTitle = computed(() => props.coupleNames || '百年好合 · 永结同心')

const normalizedPhase = computed(() => String(props.phase || 'waiting').toLowerCase())

const viewMode = computed<StageViewMode>(() =>
    resolveStageViewMode(props.phase, props.screenScene, normalizedGameType.value)
)
const focused = computed(() => props.blessings?.find(b => Number(b.id) === Number(props.activeGameState?.focused_id)))
const showBrandBarMeta = computed(() => viewMode.value !== 'welcome')

const clampedRatio = computed(() => {
    const n = Number(props.progressRatio)
    if (!Number.isFinite(n)) return 0
    return Math.min(1, Math.max(0, n))
})

const remainingSeconds = computed(() => {
    const ms = Number(props.remainingMs)
    if (!Number.isFinite(ms) || ms <= 0) return 0
    return Math.ceil(ms / 1000)
})

const bigCountdownDigit = computed(() => {
    const label = String(props.countdownLabel || '').trim()
    if (label === '准备' || label === '') {
        const ms = Number(props.remainingMs)
        if (Number.isFinite(ms) && ms > 0) return String(Math.max(1, Math.ceil(ms / 1000)))
        return '3'
    }
    if (/^\d+$/.test(label)) return label
    const ms = Number(props.remainingMs)
    if (Number.isFinite(ms) && ms > 0) return String(Math.max(1, Math.ceil(ms / 1000)))
    return '3'
})

// ---------------- 排行榜与结果页 ----------------

const maxTrackScore = computed(() => {
    let max = 1
    for (const row of props.topRows || []) {
        const s = Number(row?.score) || 0
        if (s > max) max = s
    }
    return max
})

function trackRatio(score: number) {
    const ratio = (Number(score) || 0) / maxTrackScore.value
    if (!Number.isFinite(ratio)) return 0
    return Math.min(1, Math.max(0.02, ratio))
}

function avatarInitial(name: string) {
    const text = String(name || '').trim()
    return text ? text.slice(0, 1) : '宾'
}

function medalText(rank: number) {
    if (rank === 1) return '金'
    if (rank === 2) return '银'
    if (rank === 3) return '铜'
    return String(rank)
}

const winners = computed<StageWinnerRow[]>(() => {
    const snap = props.finalSnapshot
    let sourceList: FinalWinnerRow[] = []
    if (snap && Array.isArray(snap.winners)) {
        // 严格采用结算快照 winners，哪怕为空数组也绝不回退到 top10 / topRows，防止 0 中奖轮次错误加冕
        sourceList = snap.winners
    } else if (snap && Array.isArray(snap.top10)) {
        sourceList = snap.top10
    } else if (!snap) {
        sourceList = (props.topRows || []).map((row) => ({ ...row }))
    }
    return sourceList.map((item, idx) => {
        const rank = Number(item.winner_rank_no || item.rank || item.raw_rank_no || 0) || idx + 1
        return {
            guest_key: String(item.guest_key || item.openid || ''),
            score: Math.max(0, Math.floor(Number(item.score) || 0)),
            rank,
            display_nickname: String(item.display_nickname || '').trim() || '幸运宾客',
            display_avatar: String(item.display_avatar || '').trim(),
            is_tie_break_won: Number(item.is_tie_break_won) === 1 ? 1 : 0
        }
    })
})

const tieBreakNotice = computed(() => {
    const tb = props.finalSnapshot?.tie_break
    if (!tb || typeof tb !== 'object') return ''
    const tiedCount = Math.max(0, Math.floor(Number(tb.tied_count) || 0))
    const selectedCount = Math.max(0, Math.floor(Number(tb.selected_count) || 0))
    if (!tb.triggered && tiedCount <= 0) return ''
    return `同分公平抽签：${tiedCount} 人竞争 ${selectedCount} 名额`
})

const pagination = computed(() => paginateWinners(winners.value, 10))
const totalPages = computed(() => pagination.value.totalPages)

const currentPage = ref(0)
const pausedAutoPaging = ref(false)
let autoPageTimer: number | null = null

const pageWinners = computed(() => {
    const pages = pagination.value.pages
    if (pages.length === 0) return []
    const safeIndex = Math.min(Math.max(0, currentPage.value), pages.length - 1)
    return pages[safeIndex] || []
})

const podium = computed(() => (currentPage.value === 0 ? pageWinners.value.slice(0, 3) : []))
// 领奖台视觉排列：第 2 - 第 1 - 第 3
const podiumOrdered = computed(() => {
    const list = podium.value
    if (list.length < 3) return list
    return [list[1], list[0], list[2]]
})
const restOfFirstPage = computed(() => (currentPage.value === 0 ? pageWinners.value.slice(3, 10) : []))

function clearAutoPageTimer() {
    if (autoPageTimer !== null) {
        window.clearInterval(autoPageTimer)
        autoPageTimer = null
    }
}

function startAutoPageTimer() {
    clearAutoPageTimer()
    if (totalPages.value <= 1 || pausedAutoPaging.value) return
    autoPageTimer = window.setInterval(() => {
        if (viewMode.value !== 'result' || totalPages.value <= 1) return
        currentPage.value = (currentPage.value + 1) % totalPages.value
    }, 6000)
}

function goToPage(index: number) {
    const pages = totalPages.value
    if (pages <= 0) {
        currentPage.value = 0
        return
    }
    currentPage.value = Math.min(Math.max(0, index), pages - 1)
    if (!pausedAutoPaging.value) startAutoPageTimer()
}

function toggleAutoPaging() {
    pausedAutoPaging.value = !pausedAutoPaging.value
    if (pausedAutoPaging.value) clearAutoPageTimer()
    else startAutoPageTimer()
}

watch(
    () => [viewMode.value, totalPages.value],
    ([mode, pages]) => {
        if (mode !== 'result' || Number(pages) <= 1) {
            clearAutoPageTimer()
            if (mode !== 'result') currentPage.value = 0
            return
        }
        if (currentPage.value >= Number(pages)) currentPage.value = 0
        if (!pausedAutoPaging.value) startAutoPageTimer()
        else clearAutoPageTimer()
    },
    { immediate: true }
)

watch(
    () => props.finalSnapshot,
    () => {
        currentPage.value = 0
        if (viewMode.value === 'result' && totalPages.value > 1 && !pausedAutoPaging.value) {
            startAutoPageTimer()
        }
    }
)

onMounted(() => {
    if (viewMode.value === 'result' && totalPages.value > 1 && !pausedAutoPaging.value) {
        startAutoPageTimer()
    }
})

onUnmounted(() => {
    clearAutoPageTimer()
})
</script>

<style scoped>
.stage {
    --stage-bg-1: #440a14;
    --stage-bg-2: #19040b;
    --stage-glow: rgba(244, 200, 118, 0.44);
    --stage-gold: #f3d48a;
    --stage-gold-strong: #ffe18f;
    --stage-gold-soft: rgba(243, 212, 138, 0.18);
    --stage-border: rgba(243, 212, 138, 0.36);
    --stage-border-subtle: rgba(255, 255, 255, 0.08);
    --stage-text: #fff7e8;
    --stage-text-dim: rgba(255, 247, 232, 0.74);
    --stage-card: rgba(34, 8, 14, 0.62);
    --stage-surface-pill: rgba(0, 0, 0, 0.36);
    --stage-surface-card: var(--stage-card);
    --stage-track-base: var(--stage-card);
    --stage-track-1: linear-gradient(90deg, rgba(243, 212, 138, 0.22) 0%, var(--stage-track-base) 62%);
    --stage-track-2: linear-gradient(90deg, rgba(220, 226, 235, 0.14) 0%, var(--stage-track-base) 62%);
    --stage-track-3: linear-gradient(90deg, rgba(226, 168, 115, 0.15) 0%, var(--stage-track-base) 62%);
    --stage-bar-track: rgba(0, 0, 0, 0.4);
    --stage-bar: linear-gradient(90deg, #ffe18f 0%, #f0955d 55%, #ff6b6b 100%);
    position: relative;
    box-sizing: border-box;
    width: 100%;
    height: 100%;
    overflow: hidden;
    color: var(--stage-text);
    background:
        radial-gradient(ellipse at 18% 8%, var(--stage-glow) 0%, transparent 46%),
        radial-gradient(ellipse at 86% 92%, rgba(255, 185, 120, 0.22) 0%, transparent 50%),
        linear-gradient(155deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 62%, #110208 100%);
    font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Microsoft YaHei', sans-serif;
}

.stage--champagne_gold {
    --stage-bg-1: #30200c;
    --stage-bg-2: #0f0a05;
    --stage-glow: rgba(235, 207, 142, 0.44);
    --stage-gold: #edd5a3;
    --stage-gold-strong: #fde8bc;
    --stage-gold-soft: rgba(237, 213, 163, 0.18);
    --stage-border: rgba(237, 213, 163, 0.38);
    --stage-text: #fff9ec;
    --stage-text-dim: rgba(255, 249, 236, 0.74);
    --stage-card: rgba(26, 19, 9, 0.64);
    --stage-bar: linear-gradient(90deg, #fde8bc 0%, #e5c17f 52%, #c99a4e 100%);
    background:
        radial-gradient(ellipse at 80% 6%, var(--stage-glow) 0%, transparent 48%),
        radial-gradient(ellipse at 12% 94%, rgba(201, 154, 78, 0.24) 0%, transparent 52%),
        linear-gradient(160deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 66%, #070502 100%);
}

.stage--ivory_pearl {
    color-scheme: light;
    --stage-bg-1: #fcf9f2;
    --stage-bg-2: #f1e6d2;
    --stage-glow: rgba(206, 164, 92, 0.24);
    --stage-gold: #8c6220;
    --stage-gold-strong: #6b4510;
    --stage-gold-soft: rgba(176, 134, 62, 0.16);
    --stage-border: rgba(154, 111, 42, 0.36);
    --stage-border-subtle: rgba(154, 111, 42, 0.22);
    --stage-text: #2a2016;
    --stage-text-dim: rgba(42, 32, 22, 0.76);
    --stage-card: rgba(255, 253, 248, 0.88);
    --stage-surface-pill: rgba(255, 252, 245, 0.9);
    --stage-surface-card: rgba(255, 253, 248, 0.9);
    --stage-track-base: rgba(255, 252, 246, 0.94);
    --stage-track-1: linear-gradient(90deg, rgba(216, 173, 96, 0.28) 0%, rgba(255, 252, 245, 0.94) 68%);
    --stage-track-2: linear-gradient(90deg, rgba(160, 170, 184, 0.24) 0%, rgba(255, 252, 245, 0.94) 68%);
    --stage-track-3: linear-gradient(90deg, rgba(205, 146, 92, 0.24) 0%, rgba(255, 252, 245, 0.94) 68%);
    --stage-bar-track: rgba(154, 111, 42, 0.18);
    --stage-bar: linear-gradient(90deg, #d8ad60 0%, #b58332 60%, #8c5f1b 100%);
    color: var(--stage-text);
    background:
        radial-gradient(ellipse at 20% 10%, rgba(255, 255, 255, 0.88) 0%, transparent 52%),
        radial-gradient(ellipse at 84% 88%, var(--stage-glow) 0%, transparent 56%),
        linear-gradient(155deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 100%);
}

.stage--starry_navy {
    --stage-bg-1: #10214a;
    --stage-bg-2: #060d20;
    --stage-glow: rgba(145, 190, 255, 0.34);
    --stage-gold: #c9ddff;
    --stage-gold-strong: #f0f5ff;
    --stage-gold-soft: rgba(170, 206, 255, 0.16);
    --stage-border: rgba(185, 214, 255, 0.34);
    --stage-text: #f3f7ff;
    --stage-text-dim: rgba(232, 241, 255, 0.74);
    --stage-card: rgba(10, 20, 46, 0.66);
    --stage-bar: linear-gradient(90deg, #e8f1ff 0%, #8cb8ff 52%, #e9c983 100%);
    background:
        radial-gradient(ellipse at 22% 12%, var(--stage-glow) 0%, transparent 48%),
        radial-gradient(ellipse at 82% 84%, rgba(233, 201, 131, 0.22) 0%, transparent 52%),
        linear-gradient(160deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 68%, #040814 100%);
}

.stage--emerald_palace {
    --stage-bg-1: #0d3d30;
    --stage-bg-2: #061b15;
    --stage-glow: rgba(232, 206, 145, 0.34);
    --stage-gold: #e7cf98;
    --stage-gold-strong: #faebc2;
    --stage-gold-soft: rgba(231, 207, 152, 0.16);
    --stage-border: rgba(231, 207, 152, 0.34);
    --stage-text: #f4fbf6;
    --stage-text-dim: rgba(232, 247, 238, 0.74);
    --stage-card: rgba(7, 30, 24, 0.66);
    --stage-bar: linear-gradient(90deg, #faebc2 0%, #5fd3a7 58%, #2fa47d 100%);
    background:
        radial-gradient(ellipse at 18% 10%, rgba(71, 184, 143, 0.28) 0%, transparent 48%),
        radial-gradient(ellipse at 86% 88%, var(--stage-glow) 0%, transparent 50%),
        linear-gradient(158deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 66%, #03110d 100%);
}

.stage--rose_velvet {
    --stage-bg-1: #4e1c34;
    --stage-bg-2: #1c0914;
    --stage-glow: rgba(255, 189, 211, 0.34);
    --stage-gold: #f7c5d5;
    --stage-gold-strong: #ffe2ea;
    --stage-gold-soft: rgba(247, 197, 213, 0.18);
    --stage-border: rgba(247, 197, 213, 0.36);
    --stage-text: #fff5f8;
    --stage-text-dim: rgba(255, 238, 244, 0.74);
    --stage-card: rgba(38, 12, 26, 0.64);
    --stage-bar: linear-gradient(90deg, #ffe2ea 0%, #f49cb8 54%, #e9b974 100%);
    background:
        radial-gradient(ellipse at 78% 10%, var(--stage-glow) 0%, transparent 48%),
        radial-gradient(ellipse at 16% 88%, rgba(233, 185, 116, 0.24) 0%, transparent 52%),
        linear-gradient(158deg, var(--stage-bg-1) 0%, var(--stage-bg-2) 66%, #12050d 100%);
}

.stage__bg-img,
.stage__bg-scrim,
.stage__ambient {
    position: absolute;
    inset: 0;
    pointer-events: none;
}

.stage__bg-img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    z-index: 0;
}

.stage__bg-scrim {
    z-index: 1;
}

.stage__ambient {
    z-index: 1;
    background:
        radial-gradient(circle at 12% 16%, var(--stage-glow) 0%, transparent 32%),
        radial-gradient(circle at 88% 82%, var(--stage-gold-soft) 0%, transparent 38%);
    opacity: 0.7;
}

.stage__inner {
    position: relative;
    z-index: 2;
    box-sizing: border-box;
    height: 100%;
    overflow: hidden;
    border-radius: clamp(10px, 1.3vw, 22px);
    border: 1px solid var(--stage-border);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.05), inset 0 0 80px rgba(0, 0, 0, 0.24);
    padding: clamp(12px, 1.8vw, 32px);
    display: flex;
    flex-direction: column;
    gap: clamp(6px, 1vh, 12px);
}

.is-light-theme .stage__inner {
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.65), inset 0 0 60px rgba(154, 111, 42, 0.08);
}

.stage__corner {
    position: absolute;
    width: clamp(16px, 1.8vw, 28px);
    height: clamp(16px, 1.8vw, 28px);
    pointer-events: none;
    z-index: 4;
    border-color: var(--stage-gold);
    opacity: 0.72;
}

.stage__corner--tl {
    top: 8px;
    left: 8px;
    border-top: 2px solid var(--stage-gold);
    border-left: 2px solid var(--stage-gold);
    border-top-left-radius: 6px;
}

.stage__corner--tr {
    top: 8px;
    right: 8px;
    border-top: 2px solid var(--stage-gold);
    border-right: 2px solid var(--stage-gold);
    border-top-right-radius: 6px;
}

.stage__corner--bl {
    bottom: 8px;
    left: 8px;
    border-bottom: 2px solid var(--stage-gold);
    border-left: 2px solid var(--stage-gold);
    border-bottom-left-radius: 6px;
}

.stage__corner--br {
    bottom: 8px;
    right: 8px;
    border-bottom: 2px solid var(--stage-gold);
    border-right: 2px solid var(--stage-gold);
    border-bottom-right-radius: 6px;
}

.stage__brand-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
    padding-bottom: clamp(4px, 0.7vh, 10px);
    border-bottom: 1px solid var(--stage-border);
}

.brand-lockup {
    display: flex;
    align-items: center;
    gap: clamp(8px, 0.9vw, 14px);
    min-width: 0;
}

.brand-lockup__emblem {
    width: clamp(28px, 2.8vw, 44px);
    height: clamp(28px, 2.8vw, 44px);
    border-radius: 10px;
    border: 1px solid var(--stage-border);
    background: var(--stage-card);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    flex-shrink: 0;
}

.brand-lockup__logo {
    width: 100%;
    height: 100%;
    object-fit: contain;
    padding: 3px;
}

.brand-lockup__monogram {
    font-size: clamp(13px, 1.3vw, 20px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.brand-lockup__copy {
    display: flex;
    align-items: baseline;
    gap: 10px;
    min-width: 0;
    flex-wrap: wrap;
}

.brand-lockup__name {
    font-size: clamp(13px, 1.35vw, 21px);
    font-weight: 700;
    letter-spacing: 0.08em;
    color: var(--stage-gold-strong);
    white-space: nowrap;
}

.brand-lockup__slogan {
    font-size: clamp(10px, 0.92vw, 14px);
    color: var(--stage-text-dim);
    letter-spacing: 0.05em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.brand-bar__right {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
}

.brand-pill {
    padding: 4px 11px;
    border-radius: 999px;
    background: var(--stage-card);
    border: 1px solid var(--stage-border);
    color: var(--stage-text);
    font-size: clamp(10px, 0.9vw, 13px);
    white-space: nowrap;
    backdrop-filter: blur(8px);
}

.brand-pill--venue {
    max-width: 24vw;
    overflow: hidden;
    text-overflow: ellipsis;
}

.brand-pill--role {
    color: var(--stage-gold-strong);
    background: var(--stage-gold-soft);
}

.stage__brand-foot {
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding-top: clamp(4px, 0.7vh, 10px);
    border-top: 1px solid var(--stage-border);
    font-size: clamp(10px, 0.92vw, 14px);
    color: var(--stage-text-dim);
}

.stage__brand-foot-main {
    color: var(--stage-gold-strong);
    font-weight: 600;
    letter-spacing: 0.05em;
}

.stage__brand-foot-team {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 58vw;
}

.is-compact .brand-lockup__slogan,
.is-compact .brand-pill--venue {
    display: none;
}

.is-light-theme .welcome__couple,
.is-light-theme .waiting__couple,
.is-light-theme .qr-screen__couple {
    text-shadow: 0 2px 12px rgba(154, 111, 42, 0.18);
}

.is-light-theme .countdown__digit {
    text-shadow: 0 6px 24px rgba(154, 111, 42, 0.22);
}

.is-light-theme .welcome__footer,
.is-light-theme .welcome__brand-card,
.is-light-theme .team-badge {
    background: var(--stage-surface-card);
}

.is-light-theme .track--rank-1 {
    border-color: rgba(181, 131, 50, 0.56);
}

.is-light-theme .track--rank-2 {
    border-color: rgba(128, 140, 158, 0.48);
}

.is-light-theme .track--rank-3 {
    border-color: rgba(182, 118, 62, 0.48);
}

.is-compact .stage__inner {
    padding: clamp(8px, 1.4vw, 16px);
    border-radius: 12px;
}

.stage__rehearsal-badge {
    flex-shrink: 0;
    padding: 4px 14px;
    border-radius: 999px;
    background: linear-gradient(135deg, #ff6b4a 0%, #d92d20 100%);
    color: #fff;
    font-size: clamp(10px, 0.98vw, 14px);
    font-weight: 700;
    letter-spacing: 0.05em;
    box-shadow: 0 4px 14px rgba(217, 45, 32, 0.35);
    white-space: nowrap;
}

/* ---------------- 专属超大扫码屏 ---------------- */
.qr-screen {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(12px, 2vh, 28px);
    text-align: center;
}

.qr-screen__couple {
    font-size: clamp(24px, 4.4vw, 64px);
    font-weight: 700;
    letter-spacing: 0.04em;
    line-height: 1.16;
    color: var(--stage-gold-strong);
    text-shadow: 0 6px 30px rgba(0, 0, 0, 0.45);
    max-width: 94%;
    overflow-wrap: anywhere;
}

.qr-screen__card {
    padding: clamp(10px, 1.6vw, 22px);
    border-radius: clamp(16px, 2vw, 28px);
    background: linear-gradient(145deg, rgba(255, 246, 224, 0.97) 0%, rgba(243, 226, 190, 0.95) 100%);
    box-shadow: 0 0 0 1px rgba(243, 212, 138, 0.6), 0 24px 70px rgba(0, 0, 0, 0.45);
}

.qr-screen__code {
    width: min(46vh, 42vw, 520px);
    aspect-ratio: 1 / 1;
    border-radius: clamp(10px, 1.2vw, 18px);
    overflow: hidden;
    background: #ffffff;
    padding: clamp(8px, 1vw, 14px);
    box-sizing: border-box;
    display: flex;
    align-items: center;
    justify-content: center;
}

.qr-screen__img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
}

.qr-screen__fallback {
    padding: 20px;
    text-align: center;
    color: #4a2e12;
    display: flex;
    flex-direction: column;
    gap: 10px;
    align-items: center;
}

.qr-screen__fallback-title {
    font-size: clamp(16px, 1.8vw, 26px);
    font-weight: 700;
}

.qr-screen__fallback-scene {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(12px, 1.3vw, 18px);
    opacity: 0.72;
}

.qr-screen__fallback-reason {
    font-size: clamp(11px, 1.05vw, 14px);
    color: #9b3b2a;
}

.qr-screen__stats {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(4px, 0.8vh, 10px);
}

.qr-screen__count {
    display: inline-flex;
    align-items: baseline;
    gap: 10px;
    padding: 8px 26px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
}

.qr-screen__count-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(26px, 3.2vw, 52px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    line-height: 1;
}

.qr-screen__count-label {
    font-size: clamp(13px, 1.35vw, 20px);
    color: var(--stage-text-dim);
}

.qr-screen__round {
    font-size: clamp(13px, 1.4vw, 20px);
    color: var(--stage-text-dim);
    overflow-wrap: anywhere;
}

/* ---------------- 异常 / 作废 ---------------- */
.notice {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(12px, 2vh, 24px);
    text-align: center;
}

.notice__icon {
    width: clamp(56px, 7vw, 100px);
    height: clamp(56px, 7vw, 100px);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(28px, 3.4vw, 48px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    background: var(--stage-gold-soft);
    border: 2px solid var(--stage-border);
}

.notice__title {
    font-size: clamp(26px, 3.6vw, 56px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.notice__desc {
    font-size: clamp(14px, 1.6vw, 24px);
    color: var(--stage-text-dim);
}

/* ---------------- 倒计时 ---------------- */
.countdown {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(10px, 1.8vh, 22px);
    text-align: center;
}

.countdown__eyebrow {
    font-size: clamp(15px, 1.8vw, 28px);
    font-weight: 600;
    color: var(--stage-text-dim);
    letter-spacing: 0.08em;
    overflow-wrap: anywhere;
}

.countdown__digit {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(120px, 26vh, 300px);
    font-weight: 800;
    line-height: 0.95;
    color: var(--stage-gold-strong);
    text-shadow: 0 0 60px var(--stage-glow), 0 12px 40px rgba(0, 0, 0, 0.5);
}

.countdown__hint {
    font-size: clamp(20px, 2.8vw, 44px);
    font-weight: 700;
    letter-spacing: 0.14em;
    color: var(--stage-text);
}

.countdown__prize {
    font-size: clamp(14px, 1.5vw, 22px);
    color: var(--stage-gold);
    overflow-wrap: anywhere;
}

.countdown__bar {
    width: min(72%, 860px);
    height: clamp(6px, 1vh, 12px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
    margin-top: clamp(6px, 1vh, 14px);
}

.countdown__bar-fill {
    width: 100%;
    height: 100%;
    border-radius: inherit;
    background: var(--stage-bar);
    transform-origin: left center;
    transition: transform 120ms linear;
    will-change: transform;
}

@media (prefers-reduced-motion: no-preference) {
    .countdown__digit {
        animation: stage-digit-pop 0.9s ease-out both;
    }

    .countdown__hint {
        animation: stage-hint-glow 1.6s ease-in-out infinite alternate;
    }
}

.waiting__game-pill {
    margin-left: 8px;
    padding: 2px 9px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 700;
    letter-spacing: 0.06em;
}

.score-unit {
    font-size: 0.56em;
    font-weight: 600;
    color: var(--stage-text-dim);
    margin-left: 2px;
}

@media (prefers-reduced-motion: reduce) {
    .countdown__digit,
    .countdown__hint {
        animation: none;
    }
}

@keyframes stage-digit-pop {
    0% {
        transform: scale(1.22);
        opacity: 0;
    }
    40% {
        transform: scale(1);
        opacity: 1;
    }
    100% {
        transform: scale(0.96);
        opacity: 0.94;
    }
}

@keyframes stage-hint-glow {
    from {
        opacity: 0.72;
    }
    to {
        opacity: 1;
    }
}

/* ---------------- 竞速 ---------------- */
.race {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(6px, 1vh, 14px);
}

.race__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}

.race__head-left {
    min-width: 0;
}

.race__eyebrow {
    font-size: clamp(17px, 2vw, 32px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    line-height: 1.2;
    overflow-wrap: anywhere;
}

.race__prize {
    margin-top: 4px;
    font-size: clamp(11px, 1.1vw, 16px);
    color: var(--stage-text-dim);
    overflow-wrap: anywhere;
}

.race__head-right {
    display: flex;
    align-items: center;
    gap: clamp(8px, 1vw, 16px);
    flex-shrink: 0;
}

.race__status-badge {
    padding: 5px 12px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 15px);
    font-weight: 600;
    white-space: nowrap;
}

.race__timer {
    display: inline-flex;
    align-items: baseline;
    gap: 4px;
    padding: 2px 14px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
}

.race__timer-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    line-height: 1.1;
}

.race__timer-unit {
    font-size: clamp(11px, 1vw, 15px);
    color: var(--stage-text-dim);
}

.race__progress {
    width: 100%;
    height: clamp(6px, 0.9vh, 11px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
    flex-shrink: 0;
}

.race__progress-fill {
    width: 100%;
    height: 100%;
    border-radius: inherit;
    background: var(--stage-bar);
    transform-origin: left center;
    transition: transform 120ms linear;
    will-change: transform;
}

.race__meta {
    display: flex;
    gap: 16px;
    font-size: clamp(11px, 1.05vw, 15px);
    color: var(--stage-text-dim);
    font-variant-numeric: tabular-nums;
    flex-shrink: 0;
}

.race__tracks {
    flex: 1;
    min-height: 0;
    display: grid;
    grid-template-rows: repeat(10, minmax(0, 1fr));
    gap: clamp(3px, 0.55vh, 8px);
    overflow: hidden;
}

.is-compact .race__tracks {
    gap: 3px;
}

.race__empty {
    grid-row: 1 / -1;
    align-self: center;
    justify-self: center;
    font-size: clamp(14px, 1.5vw, 22px);
    color: var(--stage-text-dim);
}

.track {
    min-height: 0;
    height: 100%;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    gap: clamp(6px, 0.85vw, 14px);
    padding: clamp(2px, 0.45vh, 8px) clamp(8px, 1vw, 14px);
    border-radius: clamp(6px, 0.8vw, 14px);
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border-subtle);
    overflow: hidden;
}

.track--rank-1 {
    border-color: rgba(255, 217, 120, 0.5);
    background: var(--stage-track-1);
}

.track--rank-2 {
    border-color: rgba(220, 226, 235, 0.34);
    background: var(--stage-track-2);
}

.track--rank-3 {
    border-color: rgba(226, 168, 115, 0.36);
    background: var(--stage-track-3);
}

.track__rank {
    width: clamp(20px, 2vw, 34px);
    text-align: center;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(12px, min(1.4vw, 2.2vh), 22px);
    font-weight: 700;
    color: var(--stage-gold);
    flex-shrink: 0;
}

.track__avatar {
    width: clamp(18px, min(2.4vw, 4vh), 40px);
    height: clamp(18px, min(2.4vw, 4vh), 40px);
    aspect-ratio: 1 / 1;
    border-radius: 50%;
    overflow: hidden;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(10px, min(1.1vw, 1.8vh), 16px);
    color: var(--stage-gold-strong);
    font-weight: 700;
    flex-shrink: 0;
}

.is-compact .track__avatar {
    width: clamp(16px, 2vw, 26px);
    height: clamp(16px, 2vw, 26px);
}

.track__avatar img,
.result-card__avatar img,
.podium__avatar img,
.guest-chip__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.track__main {
    flex: 1;
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: clamp(2px, 0.35vh, 4px);
}

.track__name {
    font-size: clamp(11px, min(1.2vw, 1.9vh), 18px);
    font-weight: 600;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.track__bar {
    width: 100%;
    height: clamp(4px, 0.65vh, 10px);
    border-radius: 999px;
    background: var(--stage-bar-track);
    overflow: hidden;
}

.track__bar-fill {
    width: 100%;
    height: 100%;
    border-radius: inherit;
    background: var(--stage-bar);
    transform-origin: left center;
    transition: transform 220ms linear;
    will-change: transform;
}

.track__score {
    width: clamp(40px, 4.2vw, 72px);
    text-align: right;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(13px, min(1.6vw, 2.3vh), 26px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.waiting__game-pill {
    margin-left: 8px;
    padding: 2px 9px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 700;
    letter-spacing: 0.06em;
}

.score-unit {
    font-size: 0.56em;
    font-weight: 600;
    color: var(--stage-text-dim);
    margin-left: 2px;
}

@media (prefers-reduced-motion: reduce) {
    .countdown__bar-fill,
    .race__progress-fill,
    .track__bar-fill {
        transition: none;
    }
}

/* ---------------- 结果 ---------------- */
.result {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(8px, 1.3vh, 16px);
    overflow: hidden;
}

.result__head {
    text-align: center;
}

.result__eyebrow {
    font-size: clamp(13px, 1.35vw, 20px);
    color: var(--stage-gold);
    letter-spacing: 0.08em;
    overflow-wrap: anywhere;
}

.result__title {
    margin-top: 4px;
    font-size: clamp(22px, 2.8vw, 44px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    overflow-wrap: anywhere;
}

.result__prize {
    margin-top: 2px;
    font-size: clamp(11px, 1.1vw, 16px);
    color: var(--stage-text-dim);
    overflow-wrap: anywhere;
}

.podium {
    display: flex;
    align-items: flex-end;
    justify-content: center;
    gap: clamp(10px, 2vw, 32px);
    margin-top: clamp(4px, 1vh, 12px);
}

.podium__slot {
    flex: 1;
    min-width: 0;
    max-width: 260px;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 5px;
}

.tie-break-pill {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(9px, 0.82vw, 12px);
    font-weight: 600;
    line-height: 1.25;
    white-space: nowrap;
}

.tie-break-pill--compact {
    padding: 1px 6px;
    font-size: clamp(9px, 0.76vw, 11px);
    align-self: flex-start;
}

.podium__avatar {
    width: clamp(44px, 5vw, 76px);
    height: clamp(44px, 5vw, 76px);
    aspect-ratio: 1 / 1;
    border-radius: 50%;
    overflow: hidden;
    background: var(--stage-gold-soft);
    border: 2px solid var(--stage-border);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(18px, 2vw, 30px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.podium__slot--rank-1 .podium__avatar {
    border-color: #ffd978;
    box-shadow: 0 0 0 4px rgba(255, 217, 120, 0.18);
}

.podium__slot--rank-2 .podium__avatar {
    border-color: #dce2eb;
}

.podium__slot--rank-3 .podium__avatar {
    border-color: #e2a873;
}

.podium__name {
    max-width: 100%;
    font-size: clamp(13px, 1.4vw, 21px);
    font-weight: 700;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.podium__score {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(14px, 1.6vw, 24px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.podium__block {
    width: 100%;
    min-height: clamp(48px, 8vh, 110px);
    border-radius: clamp(8px, 1vw, 14px) clamp(8px, 1vw, 14px) 0 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2px;
    background: linear-gradient(180deg, rgba(243, 212, 138, 0.24) 0%, rgba(243, 212, 138, 0.06) 100%);
    border: 1px solid var(--stage-border);
    border-bottom: none;
}

.podium__slot--rank-1 .podium__block {
    min-height: clamp(66px, 11vh, 148px);
    background: linear-gradient(180deg, rgba(255, 217, 120, 0.36) 0%, rgba(255, 217, 120, 0.08) 100%);
}

.podium__slot--rank-2 .podium__block {
    min-height: clamp(56px, 9.4vh, 126px);
    background: linear-gradient(180deg, rgba(220, 226, 235, 0.24) 0%, rgba(220, 226, 235, 0.05) 100%);
}

.podium__slot--rank-3 .podium__block {
    background: linear-gradient(180deg, rgba(226, 168, 115, 0.24) 0%, rgba(226, 168, 115, 0.05) 100%);
}

.podium__medal {
    font-size: clamp(18px, 2.2vw, 34px);
    font-weight: 800;
    color: var(--stage-gold-strong);
    line-height: 1;
}

.podium__rank-no {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(10px, 0.95vw, 14px);
    color: var(--stage-text-dim);
}

.result__grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(clamp(84px, 10vw, 140px), 1fr));
    gap: clamp(6px, 0.8vw, 12px);
}

.result__grid--page2 {
    flex: 1;
    align-content: center;
    grid-template-columns: repeat(auto-fit, minmax(clamp(96px, 12vw, 170px), 1fr));
}

.result-card {
    display: flex;
    align-items: center;
    gap: clamp(6px, 0.7vw, 10px);
    padding: clamp(6px, 0.8vh, 10px) clamp(8px, 0.9vw, 12px);
    border-radius: clamp(8px, 0.9vw, 14px);
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border-subtle);
    min-width: 0;
}

.result-card__rank {
    width: clamp(18px, 1.7vw, 28px);
    text-align: center;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(12px, 1.2vw, 18px);
    font-weight: 700;
    color: var(--stage-gold);
    flex-shrink: 0;
}

.result-card__avatar {
    width: clamp(24px, 2.5vw, 40px);
    height: clamp(24px, 2.5vw, 40px);
    aspect-ratio: 1 / 1;
    border-radius: 50%;
    overflow: hidden;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(11px, 1.05vw, 16px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.result-card__info {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.result-card__name {
    min-width: 0;
    font-size: clamp(11px, 1.15vw, 17px);
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.result-card__score {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(11px, 1.15vw, 17px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.result__empty {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: clamp(16px, 3vh, 36px);
}

.result__empty-desc {
    padding: clamp(12px, 1.6vw, 22px) clamp(20px, 2.6vw, 36px);
    border-radius: 16px;
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
    color: var(--stage-text-dim);
    font-size: clamp(14px, 1.5vw, 22px);
    text-align: center;
}

.result__tie-notice {
    align-self: center;
    padding: 5px 16px;
    border-radius: 999px;
    background: var(--stage-surface-pill);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(11px, 1.05vw, 15px);
    font-weight: 600;
    text-align: center;
    flex-shrink: 0;
}

.result__pager {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: clamp(8px, 0.9vw, 14px);
    padding-top: clamp(4px, 0.6vh, 8px);
    flex-wrap: wrap;
}

.result__pager-btn,
.result__pager-toggle {
    height: clamp(28px, 3.2vh, 38px);
    padding: 0 clamp(10px, 1.1vw, 18px);
    border-radius: 999px;
    border: 1px solid var(--stage-border);
    background: var(--stage-surface-pill);
    color: var(--stage-text);
    font-size: clamp(11px, 1.05vw, 15px);
    font-weight: 600;
    cursor: pointer;
}

.result__pager-toggle {
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
}

.result__pager-btn:disabled {
    opacity: 0.38;
    cursor: not-allowed;
}

.result__pager-dots {
    display: inline-flex;
    gap: 6px;
}

.result__pager-dot {
    width: clamp(26px, 2.4vw, 34px);
    height: clamp(26px, 2.4vw, 34px);
    border-radius: 50%;
    border: 1px solid var(--stage-border);
    background: var(--stage-surface-pill);
    color: var(--stage-text-dim);
    font-size: clamp(11px, 1vw, 14px);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    cursor: pointer;
}

.result__pager-dot.is-active {
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    border-color: var(--stage-gold);
}

/* ---------------- 迎宾主屏 ---------------- */
.welcome {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: space-between;
    padding: clamp(18px, 4vh, 48px) clamp(16px, 3vw, 40px) clamp(12px, 2.4vh, 28px);
    text-align: center;
}

.welcome__hero {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: clamp(10px, 1.8vh, 22px);
    max-width: 960px;
}

.welcome__eyebrow {
    font-size: clamp(11px, 1.1vw, 16px);
    letter-spacing: 0.34em;
    color: var(--stage-gold);
    font-weight: 600;
}

.welcome__couple {
    font-size: clamp(32px, 5.2vw, 84px);
    font-weight: 700;
    letter-spacing: 0.08em;
    line-height: 1.15;
    color: var(--stage-gold-strong);
    text-shadow: 0 10px 36px rgba(0, 0, 0, 0.48);
    overflow-wrap: anywhere;
}

.welcome__divider {
    display: flex;
    align-items: center;
    gap: 14px;
    width: min(320px, 55vw);
}

.welcome__divider-line {
    flex: 1;
    height: 1px;
    background: linear-gradient(90deg, transparent, var(--stage-gold), transparent);
}

.welcome__divider-diamond {
    width: 9px;
    height: 9px;
    transform: rotate(45deg);
    background: var(--stage-gold-strong);
    box-shadow: 0 0 12px var(--stage-gold);
}

.welcome__meta {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 10px;
    font-size: clamp(13px, 1.4vw, 22px);
    color: var(--stage-text);
    letter-spacing: 0.06em;
}

.welcome__dot {
    color: var(--stage-gold);
}

.welcome__subtitle {
    padding: 6px 18px;
    border-radius: 999px;
    border: 1px solid var(--stage-border);
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    font-size: clamp(12px, 1.1vw, 17px);
    letter-spacing: 0.06em;
    overflow-wrap: anywhere;
}

.welcome__team {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8px;
    margin-top: clamp(4px, 1vh, 12px);
}

.welcome__team-label {
    font-size: clamp(10px, 0.9vw, 13px);
    letter-spacing: 0.2em;
    color: var(--stage-gold);
    text-transform: uppercase;
}

.welcome__team-list {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: clamp(6px, 0.7vw, 12px);
}

.team-badge {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 5px 12px 5px 6px;
    border-radius: 999px;
    border: 1px solid var(--stage-border);
    background: var(--stage-card);
    backdrop-filter: blur(8px);
}

.team-badge__avatar {
    width: clamp(22px, 2vw, 30px);
    height: clamp(22px, 2vw, 30px);
    border-radius: 50%;
    overflow: hidden;
    background: var(--stage-gold-soft);
    color: var(--stage-gold-strong);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 700;
}

.team-badge__avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.team-badge__role {
    font-size: clamp(10px, 0.88vw, 13px);
    color: var(--stage-gold);
    font-weight: 600;
}

.team-badge__name {
    font-size: clamp(11px, 0.98vw, 15px);
    color: var(--stage-text);
    font-weight: 600;
}

.welcome__dock {
    display: flex;
    align-items: stretch;
    justify-content: center;
    flex-wrap: wrap;
    gap: clamp(10px, 1.4vw, 20px);
    width: 100%;
}

.welcome__footer,
.welcome__brand-card {
    display: flex;
    align-items: center;
    gap: clamp(12px, 1.4vw, 20px);
    padding: clamp(10px, 1.2vh, 14px) clamp(14px, 1.8vw, 24px);
    border-radius: 16px;
    border: 1px solid var(--stage-border);
    background: var(--stage-card);
    backdrop-filter: blur(10px);
    text-align: left;
}

.welcome__qr-mini {
    width: clamp(80px, 9vw, 136px);
    height: clamp(80px, 9vw, 136px);
    border-radius: 12px;
    background: #ffffff;
    padding: clamp(5px, 0.55vw, 8px);
    box-sizing: border-box;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
}

.welcome__qr-img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
}

.welcome__qr-fallback {
    font-size: 12px;
    font-weight: 700;
    color: #333;
}

.welcome__footer-title {
    font-size: clamp(13px, 1.25vw, 18px);
    font-weight: 700;
    color: var(--stage-gold-strong);
}

.welcome__footer-sub {
    margin-top: 4px;
    font-size: clamp(11px, 1vw, 15px);
    color: var(--stage-text-dim);
}

.welcome__footer-sub strong {
    color: var(--stage-text);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

/* ---------------- 扫码等待入场厅 ---------------- */
.waiting {
    flex: 1;
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.6vh, 20px);
}

.waiting__head {
    text-align: center;
    flex-shrink: 0;
}

.waiting__eyebrow {
    font-size: clamp(10px, 1vw, 14px);
    letter-spacing: 0.24em;
    color: var(--stage-gold);
    font-weight: 600;
}

.waiting__couple {
    margin-top: clamp(4px, 0.8vh, 10px);
    font-size: clamp(24px, 3.6vw, 56px);
    font-weight: 700;
    letter-spacing: 0.03em;
    line-height: 1.16;
    color: var(--stage-gold-strong);
    text-shadow: 0 6px 28px rgba(0, 0, 0, 0.42);
    overflow-wrap: anywhere;
}

.waiting__body {
    flex: 1;
    min-height: 0;
    display: grid;
    grid-template-columns: minmax(0, 0.92fr) minmax(0, 1.08fr);
    gap: clamp(14px, 2.2vw, 36px);
    align-items: center;
}

.is-compact .waiting__body {
    grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.1fr);
    gap: 12px;
}

.waiting__qr-card {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: clamp(6px, 1vh, 12px);
    padding: clamp(10px, 1.4vw, 20px);
    border-radius: clamp(14px, 1.5vw, 24px);
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
    min-width: 0;
}

.waiting__qr-frame {
    width: min(100%, 44vh, 480px);
    aspect-ratio: 1 / 1;
    border-radius: clamp(10px, 1vw, 16px);
    overflow: hidden;
    background: #ffffff;
    padding: clamp(8px, 1vw, 14px);
    box-sizing: border-box;
    display: flex;
    align-items: center;
    justify-content: center;
}

.waiting__qr-img {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
}

.waiting__qr-fallback {
    padding: 14px;
    text-align: center;
    color: #4a2e12;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.waiting__qr-fallback-title {
    font-size: clamp(12px, 1.25vw, 18px);
    font-weight: 700;
}

.waiting__qr-fallback-scene {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(11px, 1.05vw, 15px);
    opacity: 0.72;
}

.waiting__qr-caption {
    font-size: clamp(12px, 1.25vw, 18px);
    font-weight: 600;
    color: var(--stage-gold);
}

.waiting__side {
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: clamp(10px, 1.5vh, 18px);
}

.waiting__round {
    padding: clamp(10px, 1.2vw, 18px);
    border-radius: clamp(10px, 1.1vw, 18px);
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border);
}

.waiting__round-label {
    font-size: clamp(10px, 0.95vw, 14px);
    letter-spacing: 0.14em;
    color: var(--stage-gold);
    font-weight: 600;
}

.waiting__round-title {
    margin-top: 4px;
    font-size: clamp(16px, 1.9vw, 28px);
    font-weight: 700;
    line-height: 1.25;
    color: var(--stage-text);
    overflow-wrap: anywhere;
}

.waiting__round-prize {
    margin-top: 4px;
    font-size: clamp(11px, 1.05vw, 15px);
    color: var(--stage-text-dim);
    overflow-wrap: anywhere;
}

.waiting__joined {
    display: flex;
    align-items: baseline;
    gap: 10px;
    padding: clamp(8px, 1vw, 14px) clamp(12px, 1.4vw, 22px);
    border-radius: clamp(10px, 1.1vw, 18px);
    background: linear-gradient(120deg, var(--stage-gold-soft) 0%, var(--stage-surface-card) 100%);
    border: 1px solid var(--stage-border);
}

.waiting__joined-num {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-variant-numeric: tabular-nums;
    font-size: clamp(30px, 3.8vw, 58px);
    font-weight: 800;
    line-height: 1;
    color: var(--stage-gold-strong);
}

.waiting__joined-label {
    font-size: clamp(12px, 1.25vw, 18px);
    color: var(--stage-text-dim);
}

.waiting__guests {
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.waiting__guests-title {
    font-size: clamp(10px, 0.95vw, 14px);
    letter-spacing: 0.14em;
    color: var(--stage-gold);
    font-weight: 600;
}

.waiting__guest-wall {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    max-height: clamp(120px, 26vh, 260px);
    overflow: hidden;
}

.guest-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px 4px 4px;
    border-radius: 999px;
    background: var(--stage-surface-card);
    border: 1px solid var(--stage-border-subtle);
    max-width: 170px;
}

.guest-chip__avatar {
    width: clamp(20px, 2vw, 30px);
    height: clamp(20px, 2vw, 30px);
    aspect-ratio: 1 / 1;
    border-radius: 50%;
    overflow: hidden;
    background: var(--stage-gold-soft);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: clamp(10px, 0.95vw, 13px);
    font-weight: 700;
    color: var(--stage-gold-strong);
    flex-shrink: 0;
}

.guest-chip__name {
    font-size: clamp(11px, 1.05vw, 15px);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.waiting__game-pill {
    margin-left: 8px;
    padding: 2px 9px;
    border-radius: 999px;
    background: var(--stage-gold-soft);
    border: 1px solid var(--stage-border);
    color: var(--stage-gold-strong);
    font-size: clamp(10px, 0.85vw, 13px);
    font-weight: 700;
    letter-spacing: 0.06em;
}

.score-unit {
    font-size: 0.56em;
    font-weight: 600;
    color: var(--stage-text-dim);
    margin-left: 2px;
}

@media (prefers-reduced-motion: reduce) {
    .result__pager-btn,
    .result__pager-toggle,
    .result__pager-dot {
        transition: none;
    }
}
.stage .stage__inner { border:0; border-radius:0; box-shadow:none; }
.stage__corner,.welcome__brand-card,.welcome__team { display:none; }
.stage .welcome { flex-direction:row; text-align:left; gap:4vw; }
.stage .welcome__hero { align-items:flex-start; max-width:60%; }
.stage .welcome__dock { width:auto; flex:0 1 35%; }
.stage .welcome__footer { flex-direction:column; text-align:center; padding:3vh; }
.stage .welcome__qr-mini { width:min(24vw,42vh); height:min(24vw,42vh); }
.stage .welcome__couple,.stage .waiting__couple { font-family:"Songti SC",SimSun,serif; font-weight:500; letter-spacing:.06em; }
.stage .welcome__couple { font-size:min(6vw,11vh); }
.stage.has-custom-bg:not(.is-light-theme) .waiting { background:radial-gradient(ellipse at 45% 52%, #160c047a 0, transparent 71%); }
.stage .waiting { position:relative; justify-content:center; align-items:center; text-align:center; width:100%; container-type:size; }
.stage .waiting__head { position:absolute; top:6%; }
.stage .waiting__couple { font:500 5.5cqh "Songti SC",SimSun,serif; }
.stage .waiting__body { width:75%; flex:none; display:flex; flex-direction:row-reverse; justify-content:center; gap:4cqw; margin-top:9cqh; }
.stage .waiting__qr-card { padding:2.6cqh; border-radius:2cqh; background:var(--stage-surface-card); }
.stage .waiting__qr-frame { width:32cqh; height:32cqh; }
.stage .waiting__qr-caption { font-size:2.4cqh; }
.stage .waiting__side { align-items:center; max-width:45cqw; gap:3cqh; }
.stage .waiting__round,.stage .waiting__joined { background:none; border:none; padding:0; box-shadow:none; text-shadow:0 2px 22px #150c08aa; }
.stage .waiting__round-label,.stage .waiting__joined { justify-content:center; }
.stage .waiting__round-title { font:500 min(5.2cqw,10cqh)/1.2 "Songti SC",SimSun,serif; margin:3cqh auto; text-wrap:balance; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; }
.stage .waiting__round-prize,.stage .waiting__joined-label { font-size:3.1cqh; }
.stage .waiting__joined-num { font:500 8cqh Georgia,serif; }
.gather { position:absolute; inset:0; pointer-events:none; }
.gather__guest { position:absolute; display:grid; place-items:center; border-radius:50%; border:1px solid var(--stage-gold); background:var(--stage-surface-card); color:var(--stage-gold); width:7cqh; height:7cqh; overflow:hidden; font-size:3cqh; box-shadow:0 0 3cqh #ffce7e44; animation:join-in .65s ease-out both; }
.gather__guest img { width:100%; height:100%; object-fit:cover; }
@keyframes join-in { from { opacity:0; transform:translateY(6cqh) scale(.6); } }
.stage .countdown,.stage .race,.stage .waiting,.stage .welcome,.focus-letter { animation:fade-up .56s ease-out; }
.stage .countdown { background:radial-gradient(ellipse,transparent,#100b0899); }
.stage .race__tracks { grid-template-rows:repeat(3,minmax(0,1.85fr)) repeat(7,minmax(0,1fr)); }
.stage .track__main { flex-direction:row; align-items:center; gap:2.6vh; margin-right:2.4vh; }
.stage .track__bar { position:relative; overflow:visible; flex:1; }
.stage .track__name { width:14%; font-size:2vh; }
.stage .track:nth-child(-n+3) .track__name { font-size:2.7vh; }
.stage .track:nth-child(-n+3) .track__score { font-size:3.8vh; }
.stage .track:nth-child(n+4) .track__avatar { height:3.5vh; width:3.5vh; }
.stage .track:nth-child(n+4) .track-runner { display:none; }
.stage .track:nth-child(-n+3) { background:linear-gradient(100deg,var(--stage-track-1),var(--stage-surface-card)); }
.stage .track--rank-1 { box-shadow:inset 4px 0 var(--stage-gold); }
.stage .stage__rehearsal-badge { position:relative; z-index:8; }
.track-runner { position:absolute; top:50%; transform:translate(-50%,-50%); display:grid; place-items:center; transition:left .32s ease-out; border:2px solid var(--stage-gold); border-radius:50%; width:3.2vh; height:3.2vh; background:#211917; color:#ffe8b6; overflow:hidden; font-size:1.7vh; }
.track-runner img { width:100%; height:100%; object-fit:cover; }
.stage .track:nth-child(n+4) { opacity:.74; transform:scale(.96); }
.stage .track:nth-child(-n+3) .track-runner { width:4.3vh; height:4.3vh; }
.sprint .track-runner { box-shadow:-16px 0 25px #fbc068ab; }
.place-move { transition:transform .38s!important; }
.focus-letter { position:relative; flex:1; display:grid; place-content:center; justify-items:center; text-align:center; padding:6% 10%; margin:2vh 6vw; border-radius:28px; background:var(--stage-surface-card); backdrop-filter:blur(16px); border:1.5px solid var(--stage-gold); box-shadow:0 24px 64px rgba(0,0,0,0.34), 0 0 42px var(--stage-glow); overflow:hidden; }
.focus-letter__frame { position:absolute; inset:14px; border-radius:18px; border:1px solid var(--stage-border-subtle); pointer-events:none; }
.focus-letter__eyebrow { font-size:clamp(12px,1.1vw,18px); letter-spacing:.22em; color:var(--stage-gold); margin-bottom:1.2vh; }
.focus-letter__mark { font-family:Georgia,"Songti SC",SimSun,serif; font-size:clamp(44px,5vw,78px); line-height:.65; color:var(--stage-gold); opacity:.32; }
.focus-letter p { font:600 clamp(24px,3.2vw,5.4vh)/1.5 "Songti SC","Noto Serif CJK SC",SimSun,serif; margin:1.6vh 0 2.4vh; overflow-wrap:anywhere; text-wrap:balance; max-width:26em; color:var(--stage-text); }
.focus-letter small { font-size:clamp(16px,1.8vw,3.2vh); font-weight:700; color:var(--stage-gold-strong); letter-spacing:.08em; }
@keyframes fade-up { from { transform:translateY(12px); opacity:0; } }
@media (prefers-reduced-motion:reduce) { .stage * { animation:none!important; transition:none!important; } }
</style>
