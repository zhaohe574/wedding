import test from 'node:test'
import assert from 'node:assert/strict'

import {
    buildCountdownCheckRequestConfig,
    buildFinalReportRequestConfig,
    buildScoreReportRequestConfig,
    buildStartConfirmRequestConfig,
    createShakeClientStateGuard,
    createShakeCounter,
    sendFinalWithAckRetries,
    sendFinalWsWithHttpFallback
} from '../src/packages/pkg-wedding/composables/shake-sync.ts'

/**
 * 模拟项目真实 request/index.ts 的并发去重（dedupe 默认 true，仅 dedupe===false 关闭），
 * 直接复现三轮 & 四轮审计场景并验证修正后的配置彻底消除合并缺陷。
 */
function createSimulatedRequestLayer(transport) {
    const inflight = new Map()
    const stableStringify = (v) => {
        if (v === null || typeof v !== 'object') return String(v)
        if (Array.isArray(v)) return `[${v.map(stableStringify).join(',')}]`
        return `{${Object.keys(v)
            .sort()
            .map((k) => `${k}:${stableStringify(v[k])}`)
            .join(',')}}`
    }

    return async function request(config) {
        // 核验热路径强制 skipToken=true
        assert.equal(config.skipToken, true, '热路径请求必须显式 skipToken=true')
        assert.equal(config.auth, false, '热路径请求必须 auth=false')

        const useDedupe = config.dedupe !== false
        const key = useDedupe
            ? `${config.method ?? 'GET'}|${config.url}|${stableStringify(config.data ?? {})}`
            : ''
        if (useDedupe && inflight.has(key)) {
            return inflight.get(key)
        }

        const task = (async () => transport(config))()
        if (useDedupe) {
            inflight.set(key, task)
            task.finally(() => inflight.delete(key))
        }
        return task
    }
}

test('1. 终值 3 次重发（0/700/1400ms）关闭 dedupe 在挂起重叠期全部独立发出，且单次超时严守 2500ms 窗口', async () => {
    let now = 10000
    const settleAtMs = now + 2500
    const sentLogs = []
    const pendingRejects = []

    const request = createSimulatedRequestLayer((cfg) => {
        const sentAt = now
        sentLogs.push({ sentAt: sentAt - 10000, timeout: cfg.timeout, dedupe: cfg.dedupe, attempt: cfg.data.attempt })
        // 模拟前 2 次请求一直挂起不返回（真正产生并发重叠），第 3 次成功 ACK
        if (cfg.data.attempt < 3) {
            return new Promise((_, reject) => {
                pendingRejects.push(() => reject(new Error('TIMEOUT')))
            })
        }
        // 第 3 次成功返回，同时释放前 2 次超时
        pendingRejects.forEach((fn) => fn())
        return Promise.resolve({
            accepted: true,
            final_ack: true,
            confirmed_count: cfg.data.count,
            status: 'draining',
            state_rev: 5,
            run_instance_id: cfg.data.run_instance_id
        })
    })

    const res = await sendFinalWithAckRetries({
        url: '/wedding_interact/guestReport',
        tuple: { config_id: 1, is_rehearsal: 0, round_id: 101, run_instance_id: 'run_101_a' },
        finalCount: 186,
        ticket: 'guest_ticket_1',
        settleAtMs,
        now: () => now,
        sleep: async (ms) => {
            now += ms
        },
        execute: (cfg) => request(cfg)
    })

    assert.equal(res.acked, true)
    assert.equal(res.attemptsSent, 3)
    assert.equal(res.confirmedCount, 186)
    assert.equal(sentLogs.length, 3)
    assert.deepEqual(
        sentLogs.map((l) => l.sentAt),
        [0, 700, 1400]
    )
    // 第 3 次 1400ms 发出，timeout <= 950ms，1400 + 950 = 2350 < 2500 绝不越界
    assert.ok(sentLogs[2].sentAt + sentLogs[2].timeout <= 2350)
    assert.equal(sentLogs.every((l) => l.dedupe === false), true)
})

test('2. 手机卡顿延迟到 2250ms 时（剩余时间不足 350ms）自动停止新一轮终值重发', () => {
    const settleAtMs = 10000 + 2500
    const cfg = buildFinalReportRequestConfig(
        '/wedding_interact/guestReport',
        { config_id: 1, is_rehearsal: 0, round_id: 101, run_instance_id: 'run_1', count: 150, attempt: 3 },
        't1',
        settleAtMs,
        10000 + 2250
    )
    assert.equal(cfg, null, '2250ms 时剩余有效预算仅 100ms < 350ms，必须返回 null 停止越界重发')
})

test('3. 倒计时中段挂起 + 最后1秒主持人取消 + 开赛确认独立发出且拒绝乱序旧响应', async () => {
    const sent = []
    let resolveMidCheck
    const midPromiseHolder = new Promise((resolve) => {
        resolveMidCheck = resolve
    })

    const request = createSimulatedRequestLayer(async (cfg) => {
        sent.push(cfg.data.probe)
        if (cfg.data.probe === 'countdown_mid') {
            // 模拟 4.8s 发出但一直挂起到 6.8s 才返回旧倒计时状态(rev=2)
            return midPromiseHolder
        }
        // 6.5s 开赛确认立刻拿到最新已取消状态(rev=3, status=waiting)
        return {
            config_id: 1,
            is_rehearsal: 0,
            round_id: 101,
            run_instance_id: '',
            status: 'waiting',
            state_rev: 3,
            confirmed_count: 0
        }
    })

    const guard = createShakeClientStateGuard()
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'countdown',
        state_rev: 2
    })
    guard.setLocalCount(5)

    const midCfg = buildCountdownCheckRequestConfig(
        '/wedding_interact/guestState',
        { config_id: 1, is_rehearsal: 0, round_id: 101, run_instance_id: 'run_101' },
        'tk'
    )
    const startCfg = buildStartConfirmRequestConfig(
        '/wedding_interact/guestState',
        { config_id: 1, is_rehearsal: 0, round_id: 101, run_instance_id: 'run_101' },
        'tk'
    )

    // 先发中段校验（挂起中），再发开赛确认
    const pMid = request(midCfg)
    const startState = await request(startCfg)

    assert.deepEqual(sent, ['countdown_mid', 'start_confirm'], '两次状态校验必须各自独立发出不被去重合并')

    const appliedCancel = guard.applyServerState(startState)
    assert.equal(appliedCancel.applied, true)
    assert.equal(appliedCancel.rolledBackFromActive, true)
    assert.equal(guard.getState().phase, 'waiting')
    assert.equal(guard.getState().localCount, 0, '被取消倒计时后本地临时分必须清零')

    // 迟到的旧中段响应(rev=2)此时才返回 -> 必须被 state_rev 守卫拒绝，绝不把界面又拉回 countdown！
    resolveMidCheck({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'countdown',
        state_rev: 2
    })
    const staleMidState = await pMid
    const appliedStale = guard.applyServerState(staleMidState)
    assert.equal(appliedStale.applied, false)
    assert.equal(appliedStale.reason, 'STALE_REV_IGNORED')
    assert.equal(guard.getState().phase, 'waiting')
})

test('4. 掉线重连严格绑定四元组：同轮恢复不归零，跨轮或重赛严禁把上一轮 186 分带入新轮', () => {
    const guard = createShakeClientStateGuard()

    // 第一轮运行中，本地摇到 186 分
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101_v1',
        status: 'running',
        state_rev: 2,
        confirmed_count: 170
    })
    guard.setLocalCount(186)

    // 同一轮接电话回来（四元组完全一致），服务端已确认 180 -> 保留 max(186, 180) = 186
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101_v1',
        status: 'running',
        state_rev: 2,
        confirmed_count: 180
    })
    assert.equal(guard.getState().localCount, 186)

    // 主持人作废重赛同一轮 101（run_instance_id 变为 run_101_v2）-> 必须清零，绝不把 186 带入！
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101_v2',
        status: 'running',
        state_rev: 5,
        confirmed_count: 0
    })
    assert.equal(guard.getState().localCount, 0, '重赛新实例绝不继承旧实例 186 分')

    // 进入第二轮 102 -> 同样彻底隔离
    guard.setLocalCount(95)
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 102,
        run_instance_id: 'run_102_v1',
        status: 'running',
        state_rev: 8,
        confirmed_count: 0
    })
    assert.equal(guard.getState().localCount, 0, '第二轮绝不继承第一轮分数')
})

test('5. 三轴峰谷换向 100ms 去抖与 freeze() 锁死校验 + 常规上报配置校验', () => {
    const counter = createShakeCounter({ peakToPeakG: 1.6, minIntervalMs: 100 })
    assert.equal(counter.onSample(0, 0, 1, 1000), false) // 基准采样
    assert.equal(counter.onSample(1.6, 0, 1, 1030), false) // 正向建锚（尚未换向）
    assert.equal(counter.onSample(-1.6, 0, 1, 1080), true) // 峰谷换向 ΔP2P >= 1.6g -> 计 1
    assert.equal(counter.onSample(1.6, 0, 1, 1130), false) // 距上次计次仅 50ms < 100ms -> 去抖忽略
    assert.equal(counter.onSample(1.8, 0, 1, 1190), true) // 距上次计次 110ms >= 100ms -> 计 2
    assert.equal(counter.getCount(), 2)

    // 到达 round_end_ms 冻结计数
    const frozenVal = counter.freeze()
    assert.equal(frozenVal, 2)
    assert.equal(counter.onSample(-2.5, 0, 1, 1320), false)
    assert.equal(counter.onSample(3.0, 0, 1, 1450), false)
    assert.equal(counter.getCount(), 2, '冻结后任何后续传感器抖动不得改动终值')

    const reportCfg = buildScoreReportRequestConfig(
        '/wedding_interact/guestReport',
        { config_id: 1, is_rehearsal: 0, round_id: 101, run_instance_id: 'run_1', count: 2, is_final: 0 },
        'tk'
    )
    assert.equal(reportCfg.skipToken, true)
    assert.equal(reportCfg.dedupe, false)
    assert.equal(reportCfg.timeout, 1500)
})

test('5b. 50Hz (20ms) 高频采样真实正弦摇动必须稳定计次，静止、翻腕、走路与单向轻拿不得误触', () => {
    const counter = createShakeCounter()
    // 1) 静止手持（含轻微手抖 ±0.06g）持续 1 秒 -> 必须为 0
    for (let i = 0; i <= 50; i++) {
        const t = 1000 + i * 20
        const noise = Math.sin(i * 1.7) * 0.05
        counter.onSample(noise, -noise, -1 + noise * 0.5, t)
    }
    assert.equal(counter.getCount(), 0, '静止微抖不得误计次')

    // 2) 缓慢翻转手机（1 秒内从竖直平滑转到水平）-> 不得误触
    for (let i = 1; i <= 50; i++) {
        const t = 2000 + i * 20
        const rad = (i / 50) * (Math.PI / 2)
        counter.onSample(Math.sin(rad), 0, -Math.cos(rad), t)
    }
    assert.equal(counter.getCount(), 0, '缓慢改变握持姿势不得误计次')

    // 3) 持机正常步行 5 秒（1.8Hz 步伐不对称落脚颠簸 +0.48g / -0.20g）-> 不得误触
    counter.reset(0)
    for (let i = 0; i <= 250; i++) {
        const sec = i * 0.02
        const ph = (sec * 1.8) % 1
        const impact =
            ph < 0.22
                ? 0.48 * Math.sin((ph / 0.22) * Math.PI)
                : ph < 0.55
                  ? -0.2 * Math.sin(((ph - 0.22) / 0.33) * Math.PI)
                  : 0
        counter.onSample(0.05 * Math.sin(i), -1 + impact, 0.04, 3000 + i * 20)
    }
    assert.equal(counter.getCount(), 0, '步行持机颠簸不得误计次')

    // 4) 模拟单次晃动脉冲（持续 240ms，峰值 1.9g 后停稳）-> 必须只计 1 次，绝不拖尾连加
    counter.reset(0)
    counter.onSample(0, 0, -1, 4000)
    for (let i = 1; i <= 20; i++) {
        const t = 4000 + i * 20
        const ax = i <= 12 ? 1.9 * Math.sin((i / 12) * Math.PI) : 0
        counter.onSample(ax, 0, -1, t)
    }
    assert.equal(counter.getCount(), 1, `单次晃动应精准计 1 次，实际为 ${counter.getCount()}`)

    // 5) 模拟单向轻拿/轻晃（峰值 0.9g 无主动回摆）-> 不得误触
    counter.reset(0)
    for (let i = 0; i <= 20; i++) {
        const t = 4500 + i * 20
        const ax = i <= 10 ? 0.9 * Math.sin((i / 10) * Math.PI) : 0
        counter.onSample(ax, 0, -1, t)
    }
    assert.equal(counter.getCount(), 0, `单向轻微晃动不应误触发，实际为 ${counter.getCount()}`)

    // 6) 模拟 50Hz (20ms/帧) 连续用力摇手机：振幅 2.0g，频率 3Hz，持续 2 秒
    counter.reset(0)
    for (let i = 0; i <= 100; i++) {
        const t = 5000 + i * 20
        const sec = (i * 20) / 1000
        const ax = 2.0 * Math.sin(2 * Math.PI * 3 * sec)
        counter.onSample(ax, 0.1 * Math.cos(2 * Math.PI * 3 * sec), -1.0, t)
    }
    assert.ok(
        counter.getCount() >= 10 && counter.getCount() <= 13,
        `50Hz 连续用力摇动 2 秒预期计次 10~13（接近真实 12 次半周），实际为 ${counter.getCount()}`
    )
})

test('5c. 真机单摇防双计、猛甩防余震、轻柔转腕/小幅快抖、开赛换握姿+向心力零死锁、攒包抖动与限频', () => {
    // 1) 真实人体 Minimum-Jerk 单次快速甩腕停住（起手 +1.79g + 急停刹车 -1.79g + 静止）-> 必须精准计 1 次，绝不双计成 2！
    const singleFlick = createShakeCounter()
    singleFlick.onSample(0, 0, -1, 1000)
    for (let i = 1; i <= 25; i++) {
        const t = i * 20
        let ax = 0
        if (t <= 160) {
            const tau = t / 160
            ax = 0.3185 * (60 * tau - 180 * tau * tau + 120 * tau * tau * tau)
        }
        singleFlick.onSample(ax, 0, -1, 1000 + t)
    }
    assert.equal(singleFlick.getCount(), 1, `真实单次甩腕（含反向急停波谷）必须严格计 1 次，实际为 ${singleFlick.getCount()}`)

    // 2) 单次暴力猛甩带肌肉被动回弹余震（+2.8g -> -2.6g -> +0.65g 回弹 -> 静止）-> 动态包络拦截余震，严格计 1 次！
    const violentWhip = createShakeCounter()
    violentWhip.onSample(0, 0, -1, 2000)
    for (let i = 1; i <= 30; i++) {
        const t = i * 20
        let ax = 0
        if (t <= 80) ax = 2.8 * Math.sin((t / 80) * Math.PI)
        else if (t <= 170) ax = -2.6 * Math.sin(((t - 80) / 90) * Math.PI)
        else if (t <= 240) ax = 0.65 * Math.sin(((t - 170) / 70) * Math.PI)
        violentWhip.onSample(ax, 0, -1, 2000 + t)
    }
    assert.equal(violentWhip.getCount(), 1, `暴力猛甩一次含肌肉回弹应严格计 1 次，实际为 ${violentWhip.getCount()}`)

    // 3) 微信经典纯手腕左右拧转 ±32°（2.8Hz 持续 3 秒，零手臂平移）-> 顺滑计次不漏摇
    const wristTwist = createShakeCounter()
    wristTwist.primeSample(0, -0.707, -0.707, 3000)
    for (let i = 1; i <= 150; i++) {
        const sec = i * 0.02
        const theta = 0.56 * Math.sin(2 * Math.PI * 2.8 * sec)
        wristTwist.onSample(Math.sin(theta), -0.707 * Math.cos(theta), -0.707 * Math.cos(theta), 3000 + i * 20)
    }
    assert.ok(
        wristTwist.getCount() >= 14 && wristTwist.getCount() <= 18,
        `纯手腕左右拧转 3 秒预期计次 14~18，实际为 ${wristTwist.getCount()}`
    )

    // 4) 小振幅高频紧绷抖腕冲刺（5Hz 仅 ±0.85g 持续 2 秒 = 20 半周）-> 高速响应拉开手速差距
    const smallSprint = createShakeCounter()
    smallSprint.primeSample(0, 0, -1, 5000)
    for (let i = 1; i <= 100; i++) {
        const sec = i * 0.02
        smallSprint.onSample(0.85 * Math.sin(2 * Math.PI * 5 * sec), 0, -1, 5000 + i * 20)
    }
    assert.ok(
        smallSprint.getCount() >= 17 && smallSprint.getCount() <= 21,
        `小幅 5Hz 高频抖腕 2 秒预期计次 17~21，实际为 ${smallSprint.getCount()}`
    )

    // 5) 致命死锁回归：竖屏看倒计时 -> GO! 瞬间 90° 放平 + 持续径向向心加速度偏置 + 3.5Hz 连续摇 2 秒（14 半周）
    const gripFlip = createShakeCounter()
    for (let i = 0; i < 15; i++) {
        gripFlip.primeSample(0, -1, 0, 7000 + i * 20)
    }
    assert.equal(gripFlip.getCount(), 0, '倒计时预热绝不计分')
    for (let i = 1; i <= 100; i++) {
        const sec = i * 0.02
        const centripetal = 0.6 + 0.5 * Math.cos(4 * Math.PI * 3.5 * sec)
        gripFlip.onSample(1.2 * Math.sin(2 * Math.PI * 3.5 * sec), centripetal, -1.0, 7300 + i * 20)
    }
    assert.ok(
        gripFlip.getCount() >= 12 && gripFlip.getCount() <= 15,
        `开赛 90° 换握姿叠加向心力偏置 2 秒不得死锁，预期 12~15，实际为 ${gripFlip.getCount()}`
    )

    // 6) 低端安卓 10Hz 跳零帧 & 微信 JSBridge 3 帧同毫秒攒包突发
    const choppy = createShakeCounter()
    choppy.primeSample(0, 0, -1, 9500)
    for (let i = 1; i <= 10; i++) {
        choppy.onSample((i % 2 === 1 ? 1 : -1) * 2.2, 0, -1, 9500 + i * 100)
    }
    assert.ok(choppy.getCount() >= 8 && choppy.getCount() <= 10, `10Hz 跳零帧 10 次预期 8~10，实际 ${choppy.getCount()}`)

    const bridgeBurst = createShakeCounter()
    bridgeBurst.primeSample(0, 0, -1, 11000)
    for (let i = 1; i <= 100; i++) {
        const realT = i * 20
        const bridgeT = Math.ceil(i / 3) * 60 + (i % 3)
        bridgeBurst.onSample(1.4 * Math.sin(2 * Math.PI * 3.5 * (realT / 1000)), 0, -1, 11000 + bridgeT)
    }
    assert.ok(
        bridgeBurst.getCount() >= 12 && bridgeBurst.getCount() <= 15,
        `JSBridge 攒包抖动 2 秒预期 12~15，实际 ${bridgeBurst.getCount()}`
    )

    // 7) 异常高频伪造脉冲（50Hz 满帧正负尖峰）必须被 1 秒软限频压在 <= 16 CPS（匹配服务端 16 CPS），且异常 m/s² 容器正常折算
    const spam = createShakeCounter()
    spam.primeSample(0, 0, -1, 14000)
    for (let i = 1; i <= 50; i++) {
        spam.onSample((i % 2 === 1 ? 1 : -1) * 3.5, 0, -1, 14000 + i * 20)
    }
    assert.ok(spam.getCount() <= 16, `1 秒内高频伪造脉冲必须被限频 <= 16，实际为 ${spam.getCount()}`)

    const mps2 = createShakeCounter()
    for (let i = 0; i < 8; i++) {
        mps2.onSample(0.05 * Math.sin(i), 0, 9.81, 16000 + i * 20)
    }
    assert.equal(mps2.getCount(), 0, 'm/s² 静止重力不得误触发')
    mps2.onSample(18, 0, 9.81, 16200)
    mps2.onSample(-18, 0, 9.81, 16310)
    mps2.onSample(18, 0, 9.81, 16420)
    assert.equal(mps2.getCount(), 2, `m/s² 折算为 g 后两次峰谷换向应计 2 次，实际为 ${mps2.getCount()}`)

    // 8) 真机「微信式快速转腕摇」四大漏计重灾区专项回归（10 个来回 = 20 半拍，捕获率须达 18~20 半拍）：
    // 8a. 内扣强(+0.82g) / 外旋回腕浅(-0.22g) 正反手不对称快速转腕（防正向锚点锁死连环吞拍）
    const asymFastWrist = createShakeCounter()
    asymFastWrist.primeSample(0, -0.7, -0.7, 20000)
    const asymDurMs = Math.round((10 / 4.8) * 1000)
    for (let t = 20; t <= asymDurMs; t += 25) {
        const s = Math.sin(2 * Math.PI * 4.8 * (t / 1000))
        const mod = 0.85 + 0.2 * Math.sin(2 * Math.PI * 1.1 * (t / 1000))
        const ax = (s >= 0 ? 0.82 : 0.22) * s * mod
        const jitter = Math.round(Math.sin(t) * 8)
        asymFastWrist.onSample(ax, -0.7, -0.7, 20000 + t + jitter)
    }
    assert.ok(
        asymFastWrist.getCount() >= 18 && asymFastWrist.getCount() <= 21,
        `正反手不对称快速转腕 10 来回(20半拍)预期 18~21，实际 ${asymFastWrist.getCount()}`
    )

    // 8b. 70° 竖屏盯屏微角度(±15°) 5.2Hz 快速转腕 + 钟摆抵消效应（仅 ±0.14g~±0.35g 微振幅）
    const uprightPendulumWrist = createShakeCounter()
    uprightPendulumWrist.primeSample(0, -0.94, -0.34, 28000)
    const uprightDurMs = Math.round((10 / 5.2) * 1000)
    for (let t = 20; t <= uprightDurMs; t += 20) {
        const sec = t / 1000
        const th = 0.26 * Math.sin(2 * Math.PI * 5.2 * sec)
        const d2th = -0.26 * Math.pow(2 * Math.PI * 5.2, 2) * Math.sin(2 * Math.PI * 5.2 * sec)
        const ax = -0.34 * Math.sin(th) - (-0.012 * d2th) / 9.81
        uprightPendulumWrist.onSample(ax, -0.94, -0.34 * Math.cos(th), 28000 + t)
    }
    assert.ok(
        uprightPendulumWrist.getCount() >= 18 && uprightPendulumWrist.getCount() <= 21,
        `竖屏盯屏微幅快速转腕 10 来回(20半拍)预期 18~21，实际 ${uprightPendulumWrist.getCount()}`
    )

    // 8c. 6.2Hz 高速扇腕冲刺（10 来回 = 20 半拍，半周期 80ms，验证无相位失锁丢拍）
    const sprintFan = createShakeCounter()
    sprintFan.primeSample(0, -0.7, -0.7, 32000)
    const fanDurMs = Math.round((10 / 6.2) * 1000)
    for (let t = 20; t <= fanDurMs; t += 20) {
        const ax = 0.45 * Math.sin(2 * Math.PI * 6.2 * (t / 1000))
        sprintFan.onSample(ax, -0.7, -0.7, 32000 + t)
    }
    assert.ok(
        sprintFan.getCount() >= 18 && sprintFan.getCount() <= 21,
        `6.2Hz 高速扇腕冲刺 10 来回(20半拍)预期 18~21，实际 ${sprintFan.getCount()}`
    )
})

test('6. 审计复现 #5：相同 state_rev 迟到响应绝不导致 running 回退 countdown 或 draining 回退 running', () => {
    const guard = createShakeClientStateGuard()

    // 进入 countdown (rev=2)
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'countdown',
        state_rev: 2,
        server_now_ms: 105000
    })
    assert.equal(guard.getState().phase, 'countdown')

    // 进入 running (相同 state_rev=2)
    guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'running',
        state_rev: 2,
        confirmed_count: 15,
        server_now_ms: 108000
    })
    assert.equal(guard.getState().phase, 'running')

    // 迟到的同 rev=2 countdown 响应到达 -> 必须拒绝，绝不回退！
    const reg1 = guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'countdown',
        state_rev: 2,
        confirmed_count: 0,
        server_now_ms: 106000
    })
    assert.equal(reg1.applied, false)
    assert.equal(reg1.reason, 'STALE_PHASE_REGRESSION_IGNORED')
    assert.equal(guard.getState().phase, 'running')
    assert.equal(guard.getState().confirmedCount, 15)

    // 本地时钟推进进入 draining（相同 state_rev=2）
    assert.equal(guard.advanceLocalPhase('draining'), true)
    assert.equal(guard.getState().phase, 'draining')

    // 迟到的同 rev=2 running 响应到达 -> 必须拒绝，绝不把 draining 回退为 running！
    const reg2 = guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: 'run_101',
        status: 'running',
        state_rev: 2,
        confirmed_count: 12,
        server_now_ms: 130000
    })
    assert.equal(reg2.applied, false)
    assert.equal(reg2.reason, 'STALE_PHASE_REGRESSION_IGNORED')
    assert.equal(guard.getState().phase, 'draining')

    // 合法的新版本取消/作废（state_rev=3 > 2）仍可立刻生效
    const validCancel = guard.applyServerState({
        config_id: 1,
        is_rehearsal: 0,
        round_id: 101,
        run_instance_id: '',
        status: 'cancelled',
        state_rev: 3,
        confirmed_count: 0,
        server_now_ms: 135000
    })
    assert.equal(validCancel.applied, true)
    assert.equal(guard.getState().phase, 'cancelled')
})

test('7. 方案 A 双通道终值提交：WS 在线毫秒级 ACK 不触发 HTTP；WS 断链自动降级 HTTP 幂等兜底', async () => {
    let now = 50000
    const settleAtMs = now + 2500
    let httpCalls = 0

    // 7a. WS 在线正常返回 final_ack -> 0 HTTP 请求
    const wsOk = await sendFinalWsWithHttpFallback({
        isWsOpen: () => true,
        sendWsFinal: async (p) => ({
            accepted: true,
            final_ack: true,
            confirmed_count: p.count,
            status: 'draining',
            state_rev: 6,
            run_instance_id: p.run_instance_id
        }),
        httpUrl: '/wedding_interact/guestReport',
        tuple: { config_id: 1, is_rehearsal: 0, round_id: 201, run_instance_id: 'run_201' },
        finalCount: 168,
        ticket: 'tk_ws',
        settleAtMs,
        now: () => now,
        sleep: async (ms) => {
            now += ms
        },
        executeHttp: async () => {
            httpCalls++
            throw new Error('should not call HTTP when WS acked')
        }
    })
    assert.equal(wsOk.channel, 'ws')
    assert.equal(wsOk.acked, true)
    assert.equal(wsOk.confirmedCount, 168)
    assert.equal(httpCalls, 0)

    // 7b. WS 断链 -> 立即自动降级走 HTTP 幂等兜底成功
    const httpReq = createSimulatedRequestLayer(async (cfg) => {
        httpCalls++
        return {
            accepted: true,
            final_ack: true,
            confirmed_count: cfg.data.count,
            status: 'draining',
            state_rev: 6,
            run_instance_id: cfg.data.run_instance_id
        }
    })
    const fbOk = await sendFinalWsWithHttpFallback({
        isWsOpen: () => false,
        sendWsFinal: async () => null,
        httpUrl: '/wedding_interact/guestReport',
        tuple: { config_id: 1, is_rehearsal: 0, round_id: 201, run_instance_id: 'run_201' },
        finalCount: 168,
        ticket: 'tk_ws',
        settleAtMs,
        now: () => now,
        sleep: async (ms) => {
            await new Promise((r) => setTimeout(r, 0))
            now += ms
        },
        executeHttp: (cfg) => httpReq(cfg)
    })
    assert.equal(fbOk.channel, 'http_fallback')
    assert.equal(fbOk.acked, true)
    assert.equal(fbOk.confirmedCount, 168)
    assert.equal(httpCalls, 1)
})

test('8. V2 陀螺仪主通道 + 3D 双传感器耦合：高速微信抖腕、斜向拧腕、单甩防双计、桌面旋转防作弊与无缝切法', () => {
    // 8a. 7.2Hz 微信式高速紧绷抖腕（±15° = 0.26rad，2 秒 = 28.8 半拍），同时叠加 2.2g 二倍频向心加速度干扰
    const fused = createShakeCounter()
    for (let i = 0; i < 10; i++) {
        fused.primeSample(0, -0.7, -0.7, 1000 + i * 20)
        fused.primeGyro(0.04, -0.03, 0.02, 1000 + i * 20)
    }
    assert.equal(fused.getCount(), 0, '倒计时双传感器预热绝不计次')
    for (let t = 20; t <= 2000; t += 20) {
        const sec = t / 1000
        const omega = 2 * Math.PI * 7.2 * 0.26 * Math.cos(2 * Math.PI * 7.2 * sec)
        const at = 0.55 * Math.sin(2 * Math.PI * 7.2 * sec)
        const ac = 1.4 + 1.1 * Math.cos(4 * Math.PI * 7.2 * sec)
        fused.onGyroSample(0.04, omega - 0.03, 0.02, 1200 + t)
        fused.onSample(at, -0.7 + ac, -0.7, 1200 + t + 2)
    }
    const diag = fused.getDiagnostics()
    assert.ok(
        fused.getCount() >= 26 && fused.getCount() <= 30,
        `7.2Hz 双传感器耦合抖腕 2 秒(28.8半拍)预期 26~30，实际 ${fused.getCount()} (gyro=${diag.gyroStrokes}, accel=${diag.accelStrokes})`
    )
    assert.ok(diag.gyroStrokes >= 24, `高速抖腕应由陀螺仪主通道主导，实际 gyroStrokes=${diag.gyroStrokes}`)

    // 8b. 45° 斜向拧腕（单轴峰值 3.0 rad/s < 3.4 冷启门限，但 45° 对角投影达 4.24 rad/s）
    const diagWrist = createShakeCounter()
    diagWrist.primeGyro(0, 0, 0, 5000)
    for (let t = 20; t <= 2000; t += 20) {
        const sec = t / 1000
        const w = 3.0 * Math.sin(2 * Math.PI * 4.5 * sec)
        diagWrist.onGyroSample(w, w, 0, 5000 + t)
    }
    assert.ok(
        diagWrist.getCount() >= 16 && diagWrist.getCount() <= 19,
        `45° 斜向 4.5Hz 拧腕 2 秒(18半拍)预期 16~19，实际 ${diagWrist.getCount()}`
    )

    // 8c. 单次 Minimum-Jerk 甩腕（陀螺仪单极单峰 + 加速度计正负双峰同步到达）-> 严格计 1 次，绝不双计
    const singleDual = createShakeCounter()
    singleDual.primeSample(0, 0, -1, 8000)
    singleDual.primeGyro(0, 0, 0, 8000)
    for (let i = 1; i <= 25; i++) {
        const t = i * 20
        let omega = 0
        let ax = 0
        if (t <= 160) {
            const tau = t / 160
            omega = (0.65 / 0.16) * (30 * tau * tau - 60 * tau * tau * tau + 30 * tau * tau * tau * tau)
            ax = 0.36 * (60 * tau - 180 * tau * tau + 120 * tau * tau * tau)
        }
        singleDual.onGyroSample(0, omega, 0, 8000 + t)
        singleDual.onSample(ax, 0, -1, 8000 + t + 1)
    }
    assert.equal(singleDual.getCount(), 1, `双传感器单次甩腕必须严格计 1 次，实际 ${singleDual.getCount()}`)

    // 8d. 陀螺仪防误触与桌面单向旋转防作弊
    const guardGyro = createShakeCounter()
    guardGyro.primeGyro(0.06, -0.05, 0.04, 10000)
    // 1 秒慢翻 90° (1.57 rad/s) + 走路小幅摆动 (1.3 rad/s) -> 必须为 0
    for (let t = 20; t <= 1000; t += 20) {
        guardGyro.onGyroSample(0.06 + 1.57, -0.05, 0.04, 10000 + t)
    }
    for (let t = 20; t <= 2000; t += 20) {
        const w = 1.3 * Math.sin(2 * Math.PI * 1.8 * (t / 1000))
        guardGyro.onGyroSample(0.06 + w, -0.05, 0.04, 11000 + t)
    }
    assert.equal(guardGyro.getCount(), 0, '慢翻 90° 与走路角速度不得误计次')

    // 桌面单向持续高速自转（恒正 +14 rad/s 持续 2 秒）-> 最多计 1 次后锁死防作弊
    guardGyro.reset(0)
    for (let t = 20; t <= 2000; t += 20) {
        guardGyro.onGyroSample(0, 0, 14, 15000 + t)
    }
    assert.ok(guardGyro.getCount() <= 1, `桌面单向持续高速自转最多计 1 次，实际 ${guardGyro.getCount()}`)

    // 8e. 中途无缝切换：先 1s 微信抖腕（6Hz=12半拍）-> 紧接 1s 纯手臂直线上下平移（4Hz=8半拍，角速度归零）
    const switchMode = createShakeCounter()
    switchMode.primeSample(0, 0, -1, 20000)
    switchMode.primeGyro(0, 0, 0, 20000)
    for (let t = 20; t <= 1000; t += 20) {
        const sec = t / 1000
        switchMode.onGyroSample(0, 12 * Math.sin(2 * Math.PI * 6 * sec), 0, 20000 + t)
        switchMode.onSample(0.5 * Math.sin(2 * Math.PI * 6 * sec), 0, -1, 20000 + t + 1)
    }
    const afterWrist = switchMode.getCount()
    assert.ok(afterWrist >= 10 && afterWrist <= 13, `前 1s 抖腕预期 10~13，实际 ${afterWrist}`)
    for (let t = 20; t <= 1200; t += 20) {
        const sec = t / 1000
        switchMode.onGyroSample(0, 0.1 * Math.sin(sec), 0, 21000 + t)
        switchMode.onSample(0, 1.8 * Math.sin(2 * Math.PI * 4 * sec), -1, 21000 + t + 1)
    }
    const afterLinear = switchMode.getCount() - afterWrist
    assert.ok(afterLinear >= 6, `切换纯手臂直线摇后加速计应无缝接管，新增预期 >=6，实际 ${afterLinear}`)

    // 8f. 陀螺仪 50Hz 高频伪造反转尖峰必须受 16 CPS 滑动上限约束
    const gyroSpam = createShakeCounter()
    for (let i = 1; i <= 50; i++) {
        gyroSpam.onGyroSample((i % 2 === 1 ? 1 : -1) * 25, 0, 0, 25000 + i * 20)
    }
    assert.ok(gyroSpam.getCount() <= 16, `陀螺仪伪造 50Hz 尖峰必须被限频 <= 16，实际 ${gyroSpam.getCount()}`)
})

test('9. V2 无陀螺仪加速计专项回归：消除强拍吃弱拍、隔离强向心力、修复攒包丢拍与 18Hz 低帧抗混叠', () => {
    // 9a. 强拍切小幅快抖：开局 1 次 3.2g 猛甩 -> 紧接 5Hz 小幅快抖 (±0.65g 持续 1.6s = 16 半拍)，绝不能被包络吞拍
    const strongToSmall = createShakeCounter()
    strongToSmall.primeSample(0, 0, -1, 1000)
    for (let t = 20; t <= 160; t += 20) {
        const ax = t <= 80 ? 3.2 * Math.sin((t / 80) * Math.PI) : -3.0 * Math.sin(((t - 80) / 80) * Math.PI)
        strongToSmall.onSample(ax, 0, -1, 1000 + t)
    }
    assert.equal(strongToSmall.getCount(), 1, '开局单次 3.2g 猛甩计 1 次')
    for (let t = 20; t <= 1600; t += 20) {
        const ax = 0.65 * Math.sin(2 * Math.PI * 5 * (t / 1000))
        strongToSmall.onSample(ax, 0, -1, 1160 + t)
    }
    assert.ok(
        strongToSmall.getCount() >= 15 && strongToSmall.getCount() <= 18,
        `强甩后紧接 5Hz 小幅快抖 1.6s 预期总计 15~18（零强拍吃弱拍），实际 ${strongToSmall.getCount()}`
    )

    // 9b. 纯加速计抗强向心力污染：X 切向 ±0.95g @ 4.5Hz + Y 向心 0.9 + 0.75*cos(4π*4.5t)（2s = 18 半拍）
    const centripetal = createShakeCounter()
    centripetal.primeSample(0, -1, 0, 5000)
    for (let t = 20; t <= 2000; t += 20) {
        const sec = t / 1000
        const ax = 0.95 * Math.sin(2 * Math.PI * 4.5 * sec)
        const ay = -1.0 + 0.9 + 0.75 * Math.cos(4 * Math.PI * 4.5 * sec)
        centripetal.onSample(ax, ay, 0, 5000 + t)
    }
    assert.ok(
        centripetal.getCount() >= 16 && centripetal.getCount() <= 19,
        `强 2f 向心力耦合 4.5Hz 摇动 2s(18半拍)预期 16~19（既不锁死也不 2f 误倍频），实际 ${centripetal.getCount()}`
    )

    // 9c. 微信 JSBridge 极限同毫秒攒包（6Hz 2s = 24 半拍，每 100ms 同批 5 帧间隔 0~1ms 到达）
    const heavyBurst = createShakeCounter()
    heavyBurst.primeSample(0, 0, -1, 9000)
    for (let i = 1; i <= 100; i++) {
        const realSec = (i * 20) / 1000
        const batchIdx = Math.ceil(i / 5)
        const inBatch = (i - 1) % 5
        const ts = 9000 + batchIdx * 100 + Math.floor(inBatch / 2)
        heavyBurst.onSample(1.3 * Math.sin(2 * Math.PI * 6 * realSec), 0, -1, ts)
    }
    assert.ok(
        heavyBurst.getCount() >= 20 && heavyBurst.getCount() <= 25,
        `极限 5 帧同毫秒攒包 6Hz 2s(24半拍)预期 20~25（零 pending 覆盖丢拍），实际 ${heavyBurst.getCount()}`
    )

    // 9d. 低端安卓降频至 18Hz（55ms/帧）4.2Hz 快摇 2s（16.8 半拍）
    const lowFps = createShakeCounter()
    lowFps.primeSample(0, 0, -1, 14000)
    for (let t = 55; t <= 2000; t += 55) {
        const ax = 1.45 * Math.sin(2 * Math.PI * 4.2 * (t / 1000))
        lowFps.onSample(ax, 0, -1, 14000 + t)
    }
    assert.ok(
        lowFps.getCount() >= 14 && lowFps.getCount() <= 18,
        `18Hz 低帧降频 4.2Hz 摇动 2s(16.8半拍)预期 14~18，实际 ${lowFps.getCount()}`
    )
})

test('10. 安卓 5Hz (200ms) 极限降频冷启动真摇必须稳定计分，且 5Hz 慢翻腕与轻拿不得误触', () => {
    // 10a. 5Hz (200ms/帧，含轻微 JSBridge 抖动) 2.5Hz 交替摇动 4s（20 帧）
    const throttled = createShakeCounter()
    throttled.primeSample(0, 0, -1, 1000)
    // 先喂几帧静止样本让 accelAvgDtMs 稳定在 ~200ms（模拟倒计时期间安卓 normal 档）
    for (let i = 1; i <= 6; i++) {
        throttled.primeSample(0, 0, -1, 1000 + i * 200)
    }
    let ts = 2200
    for (let i = 0; i < 20; i++) {
        ts += i % 2 === 0 ? 195 : 210
        const sign = i % 2 === 0 ? 1 : -1
        throttled.onSample(sign * 0.85, 0, -1, ts)
    }
    assert.ok(
        throttled.getCount() >= 12,
        `安卓 5Hz 降频冷启动 ±0.85g 交替摇动 20 帧预期 >= 12 次（严禁归零），实际 ${throttled.getCount()}`
    )

    // 10b. 5Hz 下的慢速翻腕与轻微走路（±0.22g）不得误触
    const walk5hz = createShakeCounter()
    walk5hz.primeSample(0, 0, -1, 10000)
    for (let i = 1; i <= 20; i++) {
        const angle = (i / 20) * Math.PI * 0.7
        const gx = Math.sin(angle) + 0.18 * (i % 2 === 0 ? 1 : -1)
        const gz = -Math.cos(angle)
        walk5hz.onSample(gx, 0.1 * Math.sin(i), gz, 10000 + i * 200)
    }
    assert.equal(
        walk5hz.getCount(),
        0,
        `5Hz 慢翻腕与轻步不得误触，实际 ${walk5hz.getCount()}`
    )
})
