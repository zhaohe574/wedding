import test from 'node:test'
import assert from 'node:assert/strict'

import {
    buildSlaveScreenUrl,
    buildStageWindowUrl,
    deriveStageCountdownMs,
    findMissingProfileKeys,
    findMissingProfileOpenids,
    formatHeartbeatMs,
    formatRpsMove,
    getDefaultGameConfig,
    getInteractGameOption,
    INTERACT_GAME_OPTIONS,
    isWsTicketNearExpiry,
    mergeTopWithProfiles,
    normalizeInteractGameType,
    normalizeScreenSkinTheme,
    paginateWinners,
    resolveRoundGameType,
    resolveScreenAccess,
    resolveStageViewMode,
    resolveWsReconnectDecision,
    SCREEN_THEME_OPTIONS,
    shouldIgnorePhaseRegression,
    shouldRefreshConsoleRecords,
    shouldTriggerAutoSettle
} from '../utils/wedding-screen-protocol.ts'

test('resolveScreenAccess：screen_token 优先、mode=stage 独立舞台、默认 console', () => {
    const tokenAccess = resolveScreenAccess({ screen_token: 'abc.def', mode: 'stage' })
    assert.equal(tokenAccess.accessType, 'slave_token')
    assert.equal(tokenAccess.screenToken, 'abc.def')

    const stageAccess = resolveScreenAccess({ mode: 'stage' })
    assert.equal(stageAccess.accessType, 'stage')
    assert.equal(stageAccess.screenToken, '')
    assert.equal(stageAccess.modeParam, 'stage')

    const consoleAccess = resolveScreenAccess({})
    assert.equal(consoleAccess.accessType, 'console')
    assert.equal(consoleAccess.screenToken, '')
    assert.equal(consoleAccess.modeParam, '')

    const arrayQuery = resolveScreenAccess({ screen_token: ['tok.first', 'ignored'] })
    assert.equal(arrayQuery.accessType, 'slave_token')
    assert.equal(arrayQuery.screenToken, 'tok.first')

    const consoleMode = resolveScreenAccess({ mode: 'console' })
    assert.equal(consoleMode.accessType, 'console')
    assert.equal(consoleMode.modeParam, 'console')
})

test('多屏链接构造：去重斜杠、保留尾斜杠防 301 并正确编码 token', () => {
    assert.equal(
        buildSlaveScreenUrl('https://example.com/', '/pc/', 'a.b+c'),
        'https://example.com/pc/wedding-screen/?screen_token=a.b%2Bc'
    )
    assert.equal(
        buildSlaveScreenUrl('https://example.com', '//pc//', 'tk'),
        'https://example.com/pc/wedding-screen/?screen_token=tk'
    )
    assert.equal(buildSlaveScreenUrl('https://example.com', '', 'tk'), 'https://example.com/wedding-screen/?screen_token=tk')
    assert.equal(buildStageWindowUrl('https://example.com/', '/pc/'), 'https://example.com/pc/wedding-screen/?mode=stage')
    assert.equal(buildStageWindowUrl('https://example.com', '/'), 'https://example.com/wedding-screen/?mode=stage')
})

test('paginateWinners：0 / 3 / 10 / 15 / 20 名中奖者分页结果', () => {
    const make = (n) => Array.from({ length: n }, (_, i) => ({ rank: i + 1 }))

    const zero = paginateWinners(make(0))
    assert.equal(zero.totalPages, 0)
    assert.deepEqual(zero.pages, [])

    const three = paginateWinners(make(3))
    assert.equal(three.totalPages, 1)
    assert.deepEqual(three.pages[0].map((r) => r.rank), [1, 2, 3])

    const ten = paginateWinners(make(10))
    assert.equal(ten.totalPages, 1)
    assert.equal(ten.pages[0].length, 10)

    const fifteen = paginateWinners(make(15))
    assert.equal(fifteen.totalPages, 2)
    assert.equal(fifteen.pages[0].length, 10)
    assert.deepEqual(fifteen.pages[1].map((r) => r.rank), [11, 12, 13, 14, 15])

    const twenty = paginateWinners(make(20))
    assert.equal(twenty.totalPages, 2)
    assert.equal(twenty.pages[0].length, 10)
    assert.equal(twenty.pages[1].length, 10)
    assert.equal(twenty.pages[1][0].rank, 11)
})

test('findMissingProfileOpenids 与 mergeTopWithProfiles：补齐昵称头像并去重', () => {
    const top = [
        { openid: 'o1', score: 120, rank: 1 },
        { openid: 'o2', score: 88, rank: 2 },
        { openid: 'o1', score: 120, rank: 1 },
        { openid: '', score: 1, rank: 9 },
        { openid: 'o3', score: 66, rank: 3, display_nickname: '自带昵称' }
    ]
    const profileMap = {
        o1: { display_nickname: '金童', display_avatar: 'https://cdn/a.png' }
    }

    assert.deepEqual(findMissingProfileOpenids(top, profileMap), ['o2', 'o3'])

    const rows = mergeTopWithProfiles(top, profileMap)
    assert.equal(rows.length, 5)
    assert.equal(rows[0].display_nickname, '金童')
    assert.equal(rows[0].display_avatar, 'https://cdn/a.png')
    assert.equal(rows[0].rank, 1)
    assert.equal(rows[0].score, 120)
    // 缺省昵称回退「幸运宾客」，头像为空
    assert.equal(rows[1].display_nickname, '幸运宾客')
    assert.equal(rows[1].display_avatar, '')
    // 保留 top 自带昵称
    assert.equal(rows[4].display_nickname, '自带昵称')
    // rank 缺省按序号补齐
    assert.equal(mergeTopWithProfiles([{ openid: 'x', score: '9' }], {})[0].rank, 1)
})

test('匿名 guest_key 协议：无 openid 时按 guest_key 补齐并输出 guest_key 行', () => {
    const top = [
        { guest_key: 'g_1', seq_no: 7, score: 200, rank: 1 },
        { guest_key: 'g_2', seq_no: 8, score: 150, rank: 2 },
        { guest_key: 'g_1', seq_no: 7, score: 200, rank: 1 },
        { guest_key: '', score: 1, rank: 9 }
    ]
    const profileMap = {
        g_1: { display_nickname: '匿名一号', display_avatar: 'https://cdn/g1.png' }
    }

    assert.deepEqual(findMissingProfileKeys(top, profileMap), ['g_2'])
    assert.deepEqual(findMissingProfileOpenids(top, profileMap), ['g_2'])

    const rows = mergeTopWithProfiles(top, profileMap)
    assert.equal(rows.length, 4)
    assert.equal(rows[0].guest_key, 'g_1')
    assert.equal('openid' in rows[0], false)
    assert.equal(rows[0].display_nickname, '匿名一号')
    assert.equal(rows[0].display_avatar, 'https://cdn/g1.png')
    assert.equal(rows[0].rank, 1)
    assert.equal(rows[0].score, 200)
    assert.equal(rows[0].seq_no, 7)
    assert.equal(rows[1].guest_key, 'g_2')
    assert.equal(rows[1].display_nickname, '幸运宾客')
    assert.equal(rows[1].display_avatar, '')
    assert.equal(rows[1].rank, 2)
    assert.equal(rows[1].score, 150)
    assert.equal(rows[1].seq_no, 8)
    assert.equal(rows[2].guest_key, 'g_1')
    assert.equal(rows[3].guest_key, '')
    assert.equal(rows[3].rank, 9)
})

test('deriveStageCountdownMs：preparing / countdown / running / draining 边界与钳制', () => {
    const meta = {
        prepare_start_ms: 1000,
        countdown_start_ms: 4500,
        round_start_ms: 7500,
        round_end_ms: 37500,
        settle_at_ms: 40000,
        duration_sec: 30
    }

    // preparing：总 3500ms，中点 2750ms 剩余 1750ms，比例 0.5
    const preparing = deriveStageCountdownMs(meta, 2750, 'preparing')
    assert.equal(preparing.remainingMs, 1750)
    assert.equal(preparing.progressRatio, 0.5)
    assert.equal(preparing.label, '准备')
    // preparing 超过终点钳制为 0 / 1
    const prepareOver = deriveStageCountdownMs(meta, 5000, 'preparing')
    assert.equal(prepareOver.remainingMs, 0)
    assert.equal(prepareOver.progressRatio, 1)

    // countdown：总 3000ms，5500 时剩余 2000ms -> 数字 2，比例 1/3
    const countdown = deriveStageCountdownMs(meta, 5500, 'countdown')
    assert.equal(countdown.remainingMs, 2000)
    assert.equal(countdown.label, '2')
    assert.ok(Math.abs(countdown.progressRatio - 1 / 3) < 1e-9)
    const countdownZero = deriveStageCountdownMs(meta, 7600, 'countdown')
    assert.equal(countdownZero.remainingMs, 0)
    assert.equal(countdownZero.progressRatio, 1)
    assert.equal(countdownZero.label, '0')

    // running：总 30000ms，17500 时剩余 20000ms，比例 1/3
    const running = deriveStageCountdownMs(meta, 17500, 'running')
    assert.equal(running.remainingMs, 20000)
    assert.equal(running.label, '20')
    assert.ok(Math.abs(running.progressRatio - 1 / 3) < 1e-9)
    // nowMs > endMs 钳制为 0 与 1
    const runningOver = deriveStageCountdownMs(meta, 50000, 'running')
    assert.equal(runningOver.remainingMs, 0)
    assert.equal(runningOver.progressRatio, 1)
    assert.equal(runningOver.label, '0')

    // draining：总 2500ms，38250 时剩余 1750ms，比例 0.3
    const draining = deriveStageCountdownMs(meta, 38250, 'draining')
    assert.equal(draining.remainingMs, 1750)
    assert.ok(Math.abs(draining.progressRatio - 0.3) < 1e-9)
    const drainingOver = deriveStageCountdownMs(meta, 45000, 'draining')
    assert.equal(drainingOver.remainingMs, 0)
    assert.equal(drainingOver.progressRatio, 1)
    const settling = deriveStageCountdownMs(meta, 39500, 'settling')
    assert.equal(settling.remainingMs, 500)
    assert.ok(Math.abs(settling.progressRatio - 0.8) < 1e-9)

    // 空闲阶段返回零值
    const waiting = deriveStageCountdownMs(meta, 1000, 'waiting')
    assert.equal(waiting.remainingMs, 0)
    assert.equal(waiting.progressRatio, 0)
    assert.equal(waiting.label, '')
})

test('shouldTriggerAutoSettle：仅 console、到达 settle_at_ms、未重复触发时返回 true', () => {
    const meta = { active_run_instance_id: 'run_1', settle_at_ms: 5000, status: 'running' }
    const settled = new Set()

    // 未到 settle_at_ms
    assert.equal(shouldTriggerAutoSettle(meta, 4999, true, settled), false)
    // 副屏（非 console）即使到点也不触发
    assert.equal(shouldTriggerAutoSettle(meta, 5000, false, settled), false)
    // 主控台到达 settle_at_ms 且未触发过
    assert.equal(shouldTriggerAutoSettle(meta, 5000, true, settled), true)
    // 触发并记录后不再重复触发
    settled.add('run_1')
    assert.equal(shouldTriggerAutoSettle(meta, 5200, true, settled), false)
    // 新运行实例允许触发
    assert.equal(
        shouldTriggerAutoSettle({ ...meta, active_run_instance_id: 'run_2' }, 5200, true, settled),
        true
    )
    // 缺 settle_at_ms / 缺 run_instance_id / 终态均不触发
    assert.equal(shouldTriggerAutoSettle({ active_run_instance_id: 'run_1', settle_at_ms: 0 }, 9999, true, new Set()), false)
    assert.equal(shouldTriggerAutoSettle({ active_run_instance_id: '', settle_at_ms: 5000 }, 9999, true, new Set()), false)
    assert.equal(shouldTriggerAutoSettle({ ...meta, status: 'finished' }, 9999, true, new Set()), false)
    assert.equal(shouldTriggerAutoSettle(null, 9999, true, new Set()), false)
})

test('isWsTicketNearExpiry：校验正常/临期/过期/畸形票据', () => {
    const makeTicket = (payload) => {
        const b64 = Buffer.from(JSON.stringify(payload), 'utf8')
            .toString('base64')
            .replace(/\+/g, '-')
            .replace(/\//g, '_')
            .replace(/=+$/g, '')
        return `${b64}.fake_sig`
    }

    const now = 1_750_000_000_000
    // 远未过期
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: now + 10 * 60_000 }), now), false)
    // 临近过期（默认 60s 余量内）
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: now + 30_000 }), now), true)
    // 恰好命中余量边界
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: now + 60_000 }), now, 60_000), true)
    // 自定义更小余量时不视为临期
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: now + 30_000 }), now, 10_000), false)
    // 已过期
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: now - 5_000 }), now), true)

    // 畸形与缺失 exp：安全返回 false 且不抛异常
    assert.equal(isWsTicketNearExpiry('', now), false)
    assert.equal(isWsTicketNearExpiry('no_dot_ticket', now), false)
    assert.equal(isWsTicketNearExpiry('!!!invalid!!!.sig', now), false)
    assert.equal(isWsTicketNearExpiry('bm90LWpzb24.sig', now), false)
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1 }), now), false)
    assert.equal(isWsTicketNearExpiry(makeTicket({ cid: 1, exp: '12345' }), now), false)
})

test('resolveWsReconnectDecision：握手失败全程刷新票据、5 次起进入 60s 慢探活永不死停、正常断网 1500ms 起步', () => {
    assert.deepEqual(resolveWsReconnectDecision(false, 1), {
        action: 'reconnect',
        delayMs: 2000,
        refreshTicket: true,
        degraded: false
    })
    assert.deepEqual(resolveWsReconnectDecision(false, 2), {
        action: 'reconnect',
        delayMs: 5000,
        refreshTicket: true,
        degraded: false
    })
    assert.deepEqual(resolveWsReconnectDecision(false, 3), {
        action: 'reconnect',
        delayMs: 15000,
        refreshTicket: true,
        degraded: false
    })
    assert.deepEqual(resolveWsReconnectDecision(false, 4), {
        action: 'reconnect',
        delayMs: 30000,
        refreshTicket: true,
        degraded: false
    })
    assert.deepEqual(resolveWsReconnectDecision(false, 5), {
        action: 'probe',
        delayMs: 60000,
        refreshTicket: true,
        degraded: true
    })
    assert.deepEqual(resolveWsReconnectDecision(false, 12), {
        action: 'probe',
        delayMs: 60000,
        refreshTicket: true,
        degraded: true
    })

    // 已建立过连接后断开：普通断网默认 1500ms，不强制刷新票据
    assert.deepEqual(resolveWsReconnectDecision(true, 0, { normalDelayMs: 4000 }), {
        action: 'reconnect',
        delayMs: 4000,
        refreshTicket: false,
        degraded: false
    })
    assert.deepEqual(resolveWsReconnectDecision(true, 0), {
        action: 'reconnect',
        delayMs: 1500,
        refreshTicket: false,
        degraded: false
    })
})

test('shouldRefreshConsoleRecords：忽略进行中阶段与待开赛切轮，仅首次/切模式/进入结束/切已结束轮次刷新', () => {
    const waiting3 = { isRehearsal: false, phase: 'waiting', activeRoundId: 3 }
    // prev 为空（首次加载）
    assert.equal(shouldRefreshConsoleRecords(null, waiting3), true)
    assert.equal(shouldRefreshConsoleRecords(undefined, waiting3), true)

    // 字段未变
    assert.equal(shouldRefreshConsoleRecords(waiting3, { isRehearsal: false, phase: 'waiting', activeRoundId: 3 }), false)
    // 模式切换
    assert.equal(shouldRefreshConsoleRecords(waiting3, { isRehearsal: true, phase: 'waiting', activeRoundId: 3 }), true)
    // 待开赛轮次切换：不刷新
    assert.equal(shouldRefreshConsoleRecords(waiting3, { isRehearsal: false, phase: 'waiting', activeRoundId: 4 }), false)
    // 所有进行中中间阶段转换：不刷新
    assert.equal(shouldRefreshConsoleRecords(waiting3, { isRehearsal: false, phase: 'preparing', activeRoundId: 3 }), false)
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'preparing', activeRoundId: 3 },
            { isRehearsal: false, phase: 'countdown', activeRoundId: 3 }
        ),
        false
    )
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'countdown', activeRoundId: 3 },
            { isRehearsal: false, phase: 'running', activeRoundId: 3 }
        ),
        false
    )
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'running', activeRoundId: 3 },
            { isRehearsal: false, phase: 'draining', activeRoundId: 3 }
        ),
        false
    )
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'draining', activeRoundId: 3 },
            { isRehearsal: false, phase: 'settling', activeRoundId: 3 }
        ),
        false
    )
    // 进入 finished：触发刷新
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'settling', activeRoundId: 3 },
            { isRehearsal: false, phase: 'finished', activeRoundId: 3 }
        ),
        true
    )
    // 同已结束轮次重复通知：不刷新
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'finished', activeRoundId: 3 },
            { isRehearsal: false, phase: 'finished', activeRoundId: 3 }
        ),
        false
    )
    // 切换到另一场已结束轮次：刷新
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'finished', activeRoundId: 3 },
            { isRehearsal: false, phase: 'finished', activeRoundId: 4 }
        ),
        true
    )
    // 离开 finished 切回 waiting：不刷新
    assert.equal(
        shouldRefreshConsoleRecords(
            { isRehearsal: false, phase: 'finished', activeRoundId: 3 },
            { isRehearsal: false, phase: 'waiting', activeRoundId: 5 }
        ),
        false
    )
    // 不传 activeRoundId 时仍兼容
    assert.equal(
        shouldRefreshConsoleRecords({ isRehearsal: false, phase: 'settling' }, { isRehearsal: false, phase: 'finished' }),
        true
    )
})

test('shouldIgnorePhaseRegression：阻止同 (roundId, stateRev) 阶段倒退，放行前进、新 stateRev 与新轮次', () => {
    // 同 (roundId, stateRev) 倒退必须拦截
    assert.equal(shouldIgnorePhaseRegression('countdown', 10, 5, 'preparing', 10, 5), true)
    assert.equal(shouldIgnorePhaseRegression('running', 10, 5, 'countdown', 10, 5), true)
    assert.equal(shouldIgnorePhaseRegression('draining', 10, 5, 'running', 10, 5), true)
    assert.equal(shouldIgnorePhaseRegression('settling', 10, 5, 'draining', 10, 5), true)
    assert.equal(shouldIgnorePhaseRegression('finished', 10, 5, 'settling', 10, 5), true)

    // 同 (roundId, stateRev) 正向推进放行
    assert.equal(shouldIgnorePhaseRegression('waiting', 10, 5, 'preparing', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('preparing', 10, 5, 'countdown', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('countdown', 10, 5, 'running', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('running', 10, 5, 'draining', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('draining', 10, 5, 'settling', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('settling', 10, 5, 'finished', 10, 5), false)

    // 更高 stateRev（如取消倒计时 / 重置）始终放行
    assert.equal(shouldIgnorePhaseRegression('countdown', 10, 5, 'waiting', 10, 6), false)
    assert.equal(shouldIgnorePhaseRegression('finished', 10, 5, 'waiting', 10, 6), false)

    // 更旧 stateRev 直接丢弃
    assert.equal(shouldIgnorePhaseRegression('running', 10, 6, 'finished', 10, 5), true)

    // 切换不同轮次放行
    assert.equal(shouldIgnorePhaseRegression('finished', 10, 5, 'waiting', 11, 5), false)

    // 异常/作废覆盖放行
    assert.equal(shouldIgnorePhaseRegression('running', 10, 5, 'cancelled', 10, 5), false)
    assert.equal(shouldIgnorePhaseRegression('running', 10, 5, 'anomaly', 10, 5), false)
})

test('resolveStageViewMode：进行中锁比赛，结束/作废/待开赛禁止停留在空竞速画面', () => {
    // 强实时阶段优先
    assert.equal(resolveStageViewMode('preparing', 'welcome'), 'countdown')
    assert.equal(resolveStageViewMode('countdown', 'result'), 'countdown')
    assert.equal(resolveStageViewMode('running', 'welcome'), 'race')
    assert.equal(resolveStageViewMode('draining', 'waiting'), 'race')
    assert.equal(resolveStageViewMode('settling', 'welcome'), 'race')
    assert.equal(resolveStageViewMode('anomaly', 'welcome'), 'notice')

    // finished：scene 为 race 或空时必须回落 result，仍允许 welcome/waiting
    assert.equal(resolveStageViewMode('finished', 'race'), 'result')
    assert.equal(resolveStageViewMode('finished', ''), 'result')
    assert.equal(resolveStageViewMode('finished', 'result'), 'result')
    assert.equal(resolveStageViewMode('finished', 'welcome'), 'welcome')
    assert.equal(resolveStageViewMode('finished', 'waiting'), 'waiting')

    // cancelled：scene 为 race 或空时进入作废公告 notice，允许 welcome/waiting/result
    assert.equal(resolveStageViewMode('cancelled', 'race'), 'notice')
    assert.equal(resolveStageViewMode('cancelled', ''), 'notice')
    assert.equal(resolveStageViewMode('cancelled', 'welcome'), 'welcome')
    assert.equal(resolveStageViewMode('cancelled', 'waiting'), 'waiting')
    assert.equal(resolveStageViewMode('cancelled', 'result'), 'result')

    // waiting / idle：scene 为 race 时回落 waiting，禁止展示空竞速页
    for (const idlePhase of ['waiting', 'idle']) {
        assert.equal(resolveStageViewMode(idlePhase, 'race'), 'waiting')
        assert.equal(resolveStageViewMode(idlePhase, ''), 'waiting')
        assert.equal(resolveStageViewMode(idlePhase, 'welcome'), 'welcome')
        assert.equal(resolveStageViewMode(idlePhase, 'waiting'), 'waiting')
        assert.equal(resolveStageViewMode(idlePhase, 'result'), 'result')
    }
})

test('normalizeScreenSkinTheme：支持全部 6 套主题，未知值回落 red_gold', () => {
    assert.equal(SCREEN_THEME_OPTIONS.length, 6)
    for (const opt of SCREEN_THEME_OPTIONS) {
        assert.equal(normalizeScreenSkinTheme(opt.value), opt.value)
    }
    assert.equal(normalizeScreenSkinTheme('unknown_skin'), 'red_gold')
    assert.equal(normalizeScreenSkinTheme(''), 'red_gold')
})

test('多游戏注册表：INTERACT_GAME_OPTIONS / normalizeInteractGameType / getInteractGameOption', () => {
    assert.equal(INTERACT_GAME_OPTIONS.length, 7)
    const types = INTERACT_GAME_OPTIONS.map((item) => item.type)
    assert.deepEqual(types, [
        'shake',
        'lucky_draw',
        'red_packet_rain',
        'heartbeat_stop',
        'rps_knockout',
        'light_together',
        'blessing_wall'
    ])

    for (const opt of INTERACT_GAME_OPTIONS) {
        assert.ok(opt.label && opt.shortLabel && opt.subtitle && opt.sceneTag)
        assert.equal(typeof opt.isUntimed, 'boolean')
        assert.equal(typeof opt.defaultDurationSec, 'number')
        assert.equal(typeof opt.defaultWinnerLimit, 'number')
        assert.equal(normalizeInteractGameType(opt.type), opt.type)
        assert.equal(getInteractGameOption(opt.type).type, opt.type)
    }

    assert.equal(normalizeInteractGameType(' LUCKY_DRAW '), 'lucky_draw')
    assert.equal(normalizeInteractGameType('Red_Packet_Rain'), 'red_packet_rain')
    assert.equal(normalizeInteractGameType('unknown_game'), 'shake')
    assert.equal(normalizeInteractGameType(null), 'shake')

    assert.equal(getInteractGameOption('lucky_draw').isUntimed, true)
    assert.equal(getInteractGameOption('lucky_draw').defaultDurationSec, 0)
    assert.equal(getInteractGameOption('red_packet_rain').isUntimed, false)
    assert.equal(getInteractGameOption('red_packet_rain').defaultDurationSec, 30)
})

test('getDefaultGameConfig 与 resolveRoundGameType：默认参数完整且返回独立副本', () => {
    const drawCfg1 = getDefaultGameConfig('lucky_draw')
    assert.deepEqual(drawCfg1, {
        draw_mode: 'avatar_galaxy',
        table_count: 30,
        exclude_table_nos: [],
        box_count: 9
    })
    // 验证返回副本，修改不影响后续调用
    drawCfg1.exclude_table_nos.push(4)
    assert.deepEqual(getDefaultGameConfig('lucky_draw').exclude_table_nos, [])

    assert.deepEqual(getDefaultGameConfig('red_packet_rain'), {
        rain_theme: 'red_packet',
        enable_bomb: true,
        combo_threshold: 8
    })
    assert.deepEqual(getDefaultGameConfig('shake'), {})
    assert.equal(getDefaultGameConfig('heartbeat_stop').target_ms, 13140)
    assert.equal(getDefaultGameConfig('rps_knockout').choice_sec, 8)
    assert.ok(Array.isArray(getDefaultGameConfig('blessing_wall').preset_blessings))

    // resolveRoundGameType：优先轮次字段，其次 fallback，最后 shake
    assert.equal(resolveRoundGameType({ game_type: 'lucky_draw' }, 'shake'), 'lucky_draw')
    assert.equal(resolveRoundGameType({ game_type: '' }, 'red_packet_rain'), 'red_packet_rain')
    assert.equal(resolveRoundGameType(null, 'lucky_draw'), 'lucky_draw')
    assert.equal(resolveRoundGameType(undefined, undefined), 'shake')
})

test('resolveStageViewMode：兼容无定时游戏 lucky_draw（running -> race，finished -> result）', () => {
    assert.equal(resolveStageViewMode('running', 'welcome', 'lucky_draw'), 'race')
    assert.equal(resolveStageViewMode('running', 'race', 'lucky_draw'), 'race')
    assert.equal(resolveStageViewMode('preparing', 'waiting', 'lucky_draw'), 'race')
    assert.equal(resolveStageViewMode('finished', 'race', 'lucky_draw'), 'result')
    assert.equal(resolveStageViewMode('finished', '', 'lucky_draw'), 'result')
    assert.equal(resolveStageViewMode('finished', 'result', 'lucky_draw'), 'result')
    assert.equal(resolveStageViewMode('finished', 'welcome', 'lucky_draw'), 'welcome')
    assert.equal(resolveStageViewMode('waiting', 'race', 'lucky_draw'), 'waiting')
    // 定时游戏（red_packet_rain / shake）保持倒计时进入 countdown
    assert.equal(resolveStageViewMode('countdown', 'waiting', 'red_packet_rain'), 'countdown')
    assert.equal(resolveStageViewMode('running', 'waiting', 'red_packet_rain'), 'race')
    assert.equal(resolveStageViewMode('finished', 'race', 'red_packet_rain'), 'result')
})

test('formatHeartbeatMs 与 formatRpsMove：毫秒精准格式化与猜拳手势映射', () => {
    assert.equal(formatHeartbeatMs(13142), '13.142s')
    assert.equal(formatHeartbeatMs(5200), '5.200s')
    assert.equal(formatHeartbeatMs(2), '0.002s')
    assert.equal(formatHeartbeatMs(0), '0.000s')
    assert.equal(formatHeartbeatMs(-50), '0.000s')
    assert.equal(formatHeartbeatMs(Number.NaN), '0.000s')

    assert.deepEqual(formatRpsMove('rock'), { icon: '⬡', label: '石头' })
    assert.deepEqual(formatRpsMove('SCISSORS'), { icon: '✂︎', label: '剪刀' })
    assert.deepEqual(formatRpsMove(' paper '), { icon: '▤', label: '布' })
    assert.deepEqual(formatRpsMove(''), { icon: '？', label: '未出招' })
    assert.deepEqual(formatRpsMove('unknown'), { icon: '？', label: '未出招' })
})

test('M2/M3 视图推导与全 6 款游戏 stageReady 校验（blessing_wall / rps_knockout / heartbeat_stop）', () => {
    for (const opt of INTERACT_GAME_OPTIONS) {
        assert.equal(opt.stageReady, true)
    }

    // 无定时游戏：rps_knockout & blessing_wall
    for (const untimed of ['rps_knockout', 'blessing_wall']) {
        assert.equal(resolveStageViewMode('preparing', 'waiting', untimed), 'race')
        assert.equal(resolveStageViewMode('running', 'welcome', untimed), 'race')
        assert.equal(resolveStageViewMode('finished', 'race', untimed), 'result')
        assert.equal(resolveStageViewMode('finished', '', untimed), 'result')
        assert.equal(resolveStageViewMode('finished', 'welcome', untimed), 'welcome')
        assert.equal(resolveStageViewMode('waiting', 'race', untimed), 'waiting')
    }

    // 定时游戏：heartbeat_stop
    assert.equal(resolveStageViewMode('preparing', 'waiting', 'heartbeat_stop'), 'countdown')
    assert.equal(resolveStageViewMode('countdown', 'waiting', 'heartbeat_stop'), 'countdown')
    assert.equal(resolveStageViewMode('running', 'waiting', 'heartbeat_stop'), 'race')
    assert.equal(resolveStageViewMode('draining', 'waiting', 'heartbeat_stop'), 'race')
    assert.equal(resolveStageViewMode('finished', 'race', 'heartbeat_stop'), 'result')
})
