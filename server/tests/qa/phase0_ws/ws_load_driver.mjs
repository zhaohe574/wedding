/**
 * Phase 0 方案 A（Workerman 独立 WebSocket 网关 + Redis Pub/Sub + HTTP 终值兜底）真实隔离压测驱动。
 *
 * 严格使用：
 * - Node 原生 WebSocket 客户端连接真实 Workerman 进程；
 * - 真实隔离 Redis（独立端口）执行 Lua 计分/冻结与 Pub/Sub 广播；
 * - 真实隔离 MySQL（*_test 独立库）执行行锁事务开赛与结算归档；
 * - 真实 PHP HTTP Worker 执行建场/入场/控场/结算/orderProbe 与 WS 断链 HTTP 终值兜底。
 */

import assert from 'node:assert/strict'
import fs from 'node:fs'
import crypto from 'node:crypto'

const args = process.argv.slice(2)
function getArg(name, fallback = '') {
    const prefix = `--${name}=`
    const hit = args.find((a) => a.startsWith(prefix))
    return hit ? hit.slice(prefix.length) : fallback
}

const outPath = getArg('out', '')
const httpUrls = (process.env.PHASE0_HTTP_URLS || 'http://127.0.0.1:18101').split(',').map((s) => s.trim()).filter(Boolean)
const wsUrls = (process.env.PHASE0_WS_URLS || 'ws://127.0.0.1:18201').split(',').map((s) => s.trim()).filter(Boolean)
const wsSecret = process.env.PHASE0_WS_TICKET_SECRET || 'wedding_shake_phase0_ws_secret_key_2026'

let httpRr = 0
let wsRr = 0
const pickHttp = () => httpUrls[httpRr++ % httpUrls.length]
const pickWs = () => wsUrls[wsRr++ % wsUrls.length]

const sleep = (ms) => new Promise((r) => setTimeout(r, Math.max(0, ms)))

function percentile(arr, p) {
    if (!arr.length) return 0
    const sorted = [...arr].sort((a, b) => a - b)
    const idx = Math.min(sorted.length - 1, Math.max(0, Math.ceil((p / 100) * sorted.length) - 1))
    return Number(sorted[idx].toFixed(2))
}

function b64Url(buf) {
    return Buffer.from(buf).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function signTicketLocal(configId, isRehearsal, subject, role = 'guest', ttlMs = 3600000) {
    const payload = {
        cid: configId,
        reh: isRehearsal ? 1 : 0,
        sub: subject,
        role,
        exp: Date.now() + ttlMs,
        n: crypto.randomBytes(6).toString('hex')
    }
    const encoded = b64Url(JSON.stringify(payload))
    const sig = b64Url(crypto.createHmac('sha256', wsSecret).update(encoded).digest())
    return `${encoded}.${sig}`
}

async function httpCall(method, path, body = null, timeoutMs = 8000) {
    const url = pickHttp() + path
    const ctrl = new AbortController()
    const t0 = performance.now()
    const timer = setTimeout(() => ctrl.abort(), timeoutMs)
    try {
        const opts = { method, signal: ctrl.signal, headers: {} }
        if (body !== null) {
            opts.headers['Content-Type'] = 'application/json'
            opts.body = JSON.stringify(body)
        }
        const res = await fetch(url, opts)
        const text = await res.text()
        const ms = Number((performance.now() - t0).toFixed(2))
        let json = null
        try { json = JSON.parse(text) } catch {}
        const sqlHeader = res.headers.get('x-sql-count')
        return {
            ok: res.ok && json !== null,
            status: res.status,
            ms,
            timedOut: false,
            body: json,
            rawText: text.slice(0, 200),
            sqlCount: sqlHeader === null ? null : Number(sqlHeader)
        }
    } catch (e) {
        return {
            ok: false,
            status: 0,
            ms: Number((performance.now() - t0).toFixed(2)),
            timedOut: e?.name === 'AbortError',
            body: null,
            error: String(e?.message || e),
            sqlCount: null
        }
    } finally {
        clearTimeout(timer)
    }
}

async function runPool(items, concurrency, fn) {
    const results = new Array(items.length)
    let cursor = 0
    const workers = Array.from({ length: Math.min(concurrency, items.length) }, async () => {
        while (cursor < items.length) {
            const i = cursor++
            results[i] = await fn(items[i], i)
        }
    })
    await Promise.all(workers)
    return results
}

function connectWsClient(wsBaseUrl, ticket, timeoutMs = 6000) {
    return new Promise((resolve, reject) => {
        const ws = new WebSocket(`${wsBaseUrl}?ticket=${encodeURIComponent(ticket)}`)
        const pendingAcks = new Map()
        const events = []
        const rankPushes = []
        let finishedSnapshot = null
        let helloMsg = null
        let settled = false
        let closed = false

        const timer = setTimeout(() => {
            if (!settled) {
                settled = true
                try { ws.close() } catch {}
                reject(new Error(`WS_CONNECT_TIMEOUT ${wsBaseUrl}`))
            }
        }, timeoutMs)

        ws.onmessage = (ev) => {
            let msg
            try { msg = JSON.parse(String(ev.data)) } catch { return }
            const recvWallMs = Date.now()
            if (msg.type === 'hello') {
                helloMsg = msg
                if (!settled) {
                    settled = true
                    clearTimeout(timer)
                    resolve(client)
                }
                return
            }
            if (msg.type === 'error' && !settled) {
                settled = true
                clearTimeout(timer)
                reject(new Error(`WS_REJECTED:${msg.code || 'UNKNOWN'}`))
                return
            }
            if (msg.type === 'report_ack' && msg.req_id && pendingAcks.has(msg.req_id)) {
                const entry = pendingAcks.get(msg.req_id)
                pendingAcks.delete(msg.req_id)
                clearTimeout(entry.timer)
                entry.resolve({ ok: true, ms: Number((performance.now() - entry.t0).toFixed(2)), msg })
                return
            }
            if (msg.type === 'room_event') {
                events.push({ ...msg, recvWallMs })
                if (msg.final_snapshot) finishedSnapshot = msg.final_snapshot
                return
            }
            if (msg.type === 'screen_rank') {
                rankPushes.push({ ...msg, recvWallMs })
                return
            }
            if (msg.type === 'screen_finished' && msg.final_snapshot) {
                finishedSnapshot = msg.final_snapshot
            }
        }

        ws.onerror = () => {
            if (!settled) {
                settled = true
                clearTimeout(timer)
                reject(new Error(`WS_CONNECT_ERROR ${wsBaseUrl}`))
            }
        }

        ws.onclose = () => {
            closed = true
            for (const [k, entry] of pendingAcks.entries()) {
                pendingAcks.delete(k)
                clearTimeout(entry.timer)
                entry.resolve({ ok: false, closed: true, ms: Number((performance.now() - entry.t0).toFixed(2)), msg: null })
            }
            if (!settled) {
                settled = true
                clearTimeout(timer)
                reject(new Error('WS_CLOSED_BEFORE_HELLO'))
            }
        }

        const client = {
            ws,
            get hello() { return helloMsg },
            get events() { return events },
            get rankPushes() { return rankPushes },
            get finishedSnapshot() { return finishedSnapshot },
            isOpen: () => !closed && ws.readyState === WebSocket.OPEN,
            close: () => {
                closed = true
                try { ws.close() } catch {}
            },
            sendReport: (payload, ackTimeoutMs = 1500) => {
                if (closed || ws.readyState !== WebSocket.OPEN) {
                    return Promise.resolve({ ok: false, closed: true, ms: 0, msg: null })
                }
                const reqId = `w_${crypto.randomBytes(4).toString('hex')}`
                const t0 = performance.now()
                return new Promise((res) => {
                    const t = setTimeout(() => {
                        pendingAcks.delete(reqId)
                        res({ ok: false, timedOut: true, ms: Number((performance.now() - t0).toFixed(2)), msg: null })
                    }, ackTimeoutMs)
                    pendingAcks.set(reqId, { resolve: res, timer: t, t0 })
                    try {
                        ws.send(JSON.stringify({ type: 'shake_report', req_id: reqId, ...payload }))
                    } catch {
                        pendingAcks.delete(reqId)
                        clearTimeout(t)
                        res({ ok: false, closed: true, ms: Number((performance.now() - t0).toFixed(2)), msg: null })
                    }
                })
            }
        }
    })
}

async function runSuiteAFunctionalAndFallback() {
    // 1. 篡改票据必须被 Workerman 握手拒绝（返回 HTTP 401 Unauthorized，快速拒绝而非超时）
    const badTicket = signTicketLocal(901, false, 'bad_u', 'guest') + 'tamper'
    let invalidRejected = false
    let rejectReason = ''
    try {
        await connectWsClient(wsUrls[0], badTicket, 2000)
    } catch (e) {
        rejectReason = String(e.message)
        invalidRejected = !rejectReason.includes('WS_CONNECT_TIMEOUT')
            && (rejectReason.includes('WS_CONNECT_ERROR') || rejectReason.includes('WS_REJECTED') || rejectReason.includes('WS_CLOSED'))
    }
    assert.equal(invalidRejected, true, `Invalid ticket must be rejected (got: ${rejectReason})`)

    // 2. 跨全部 Workerman 进程的实时 Pub/Sub 广播延迟（start & cancelCountdown）
    const configId = 901
    const roundId = 9011
    const seed = await httpCall('POST', '/phase0/seedRound', { id: roundId, config_id: configId, is_rehearsal: 0, status: 'waiting', duration_sec: 10, winner_limit: 3, prize_name: '伴手礼' })
    assert.equal(seed.ok, true, `seedRound failed: ${JSON.stringify(seed)}`)

    const clients = []
    for (let i = 0; i < 12; i++) {
        const oid = `ws_a_g_${i}`
        await httpCall('POST', '/phase0/join', { config_id: configId, round_id: roundId, openid: oid, join_mode: 'quick_join' })
        // 均匀分散连接到全部 WS Worker 进程，验证跨进程 Pub/Sub！
        const c = await connectWsClient(wsUrls[i % wsUrls.length], signTicketLocal(configId, false, oid, 'guest'))
        clients.push({ oid, c, role: 'guest' })
    }
    for (let s = 0; s < 4; s++) {
        const sc = await connectWsClient(wsUrls[s % wsUrls.length], signTicketLocal(configId, false, `scr_${s}`, 'screen'))
        clients.push({ oid: `scr_${s}`, c: sc, role: 'screen' })
    }

    const tStartTrigger = Date.now()
    const stRes = await httpCall('POST', '/phase0/start', { config_id: configId, round_id: roundId, expected_state_rev: 1 })
    assert.equal(stRes.ok && stRes.body.data.ok, true)
    await sleep(120)
    const startBroadcastLats = clients.map(({ c }) => {
        const e = c.events.find((x) => x.event === 'round_started')
        return e ? Math.max(0, e.recvWallMs - tStartTrigger) : 9999
    })
    assert.equal(startBroadcastLats.every((x) => x < 1000), true, `All cross-worker clients must receive round_started: ${JSON.stringify(startBroadcastLats)}`)

    const tCancelTrigger = Date.now()
    const cancelRes = await httpCall('POST', '/phase0/cancelCountdown', {
        config_id: configId,
        round_id: roundId,
        expected_state_rev: stRes.body.data.state_rev
    })
    assert.equal(cancelRes.ok && cancelRes.body.data.ok, true)
    await sleep(120)
    const cancelBroadcastLats = clients.map(({ c }) => {
        const e = c.events.find((x) => x.event === 'countdown_cancelled')
        return e ? Math.max(0, e.recvWallMs - tCancelTrigger) : 9999
    })
    assert.equal(cancelBroadcastLats.every((x) => x < 1000), true, `All cross-worker clients must receive countdown_cancelled: ${JSON.stringify(cancelBroadcastLats)}`)

    // 3. 50% 宾客在 draining 前强断 WS -> 自动降级 HTTP 终值兜底，验证 100% ACK + 0 误差
    const st2 = await httpCall('POST', '/phase0/start', {
        config_id: configId,
        round_id: roundId,
        expected_state_rev: cancelRes.body.data.state_rev
    })
    assert.equal(st2.ok && st2.body.data.ok, true)
    const m = st2.body.data.meta
    const runId = st2.body.data.run_instance_id
    const serverOffset = (st2.body.data.meta.prepare_start_ms || Date.now()) - Date.now()
    const serverNow = () => Date.now() + serverOffset

    await sleep(m.round_start_ms + 300 - serverNow())
    const guestClients = clients.filter((x) => x.role === 'guest')
    const localFinal = new Map()
    for (let i = 0; i < guestClients.length; i++) {
        const { oid, c } = guestClients[i]
        const r = await c.sendReport({ round_id: roundId, run_instance_id: runId, count: 20 + i, is_final: 0 })
        assert.equal(r.ok && r.msg?.accepted, true)
        localFinal.set(oid, 25 + i)
    }

    // 强断前一半（6 人）WS 连接模拟现场 Wi-Fi 切 4G 断链！
    for (let i = 0; i < 6; i++) {
        guestClients[i].c.close()
    }
    await sleep(m.round_end_ms + 30 - serverNow())

    let wsFinalAcked = 0
    let httpFallbackAcked = 0
    await Promise.all(
        guestClients.map(async ({ oid, c }) => {
            const cnt = localFinal.get(oid)
            if (c.isOpen()) {
                const r = await c.sendReport({ round_id: roundId, run_instance_id: runId, count: cnt, is_final: 1 }, 600)
                if (r.ok && r.msg?.final_ack) {
                    wsFinalAcked++
                    return
                }
            }
            const fb = await httpCall('POST', '/phase0/report', {
                config_id: configId, round_id: roundId, run_instance_id: runId, openid: oid, count: cnt, is_final: 1
            }, 1200)
            assert.equal(fb.ok && fb.body?.data?.final_ack === true, true, `HTTP fallback failed for ${oid}`)
            httpFallbackAcked++
        })
    )

    await sleep(m.settle_at_ms + 30 - serverNow())
    const settle = await httpCall('POST', '/phase0/settle', { round_id: roundId })
    assert.equal(settle.ok && settle.body?.data?.ok, true)

    const audit = await httpCall('GET', `/phase0/auditRoundRecords?round_id=${roundId}`)
    assert.equal(audit.body.data.record_count, 12)
    let mismatch = 0
    for (const { oid } of guestClients) {
        if (audit.body.data.score_map[oid]?.score !== localFinal.get(oid)) mismatch++
    }
    assert.equal(mismatch, 0)
    clients.forEach(({ c }) => c.close())

    return {
        passed: true,
        invalidTicketRejected: invalidRejected,
        startBroadcastP95Ms: percentile(startBroadcastLats, 95),
        cancelBroadcastP95Ms: percentile(cancelBroadcastLats, 95),
        wsFinalAcked,
        httpFallbackAcked,
        fallbackZeroMismatch: mismatch === 0
    }
}

async function runWsRaceSuite({ name, configId, roundId, players, screensCount = 5, durationSec = 5, disconnectPct = 0, orderProbeBaselineP95Ms = 80 }) {
    const seed = await httpCall('POST', '/phase0/seedRound', { id: roundId, config_id: configId, is_rehearsal: 0, status: 'waiting', duration_sec: durationSec, winner_limit: 6, prize_name: '大奖', rules_version: name.startsWith('V12_') ? 12 : undefined })
    assert.equal(seed.ok, true, `${name} seedRound failed: ${JSON.stringify(seed)}`)
    const openids = Array.from({ length: players }, (_, i) => `ws_${configId}_${i + 1}`)

    // 1. 批量 HTTP 快速入场 + 建 WS 连接
    const joinStart = performance.now()
    const joinRes = await runPool(openids, 32, (oid) =>
        httpCall('POST', '/phase0/join', { config_id: configId, round_id: roundId, openid: oid, join_mode: 'quick_join' }, 10000)
    )
    const joinFailed = joinRes.filter((r) => !r.ok || !r.body?.data?.joined).length
    assert.equal(joinFailed, 0, `${name}: ${joinFailed} joins failed`)
    const joinElapsedMs = Number((performance.now() - joinStart).toFixed(2))

    const wsConnectStart = performance.now()
    const guestClients = await runPool(openids, 64, async (oid) => {
        const tk = signTicketLocal(configId, false, oid, 'guest')
        const c = await connectWsClient(pickWs(), tk, 10000)
        return { oid, c }
    })
    const screenClients = await runPool(Array.from({ length: screensCount }, (_, i) => `scr_${configId}_${i + 1}`), 16, async (sid) => {
        const tk = signTicketLocal(configId, false, sid, 'screen')
        const c = await connectWsClient(pickWs(), tk, 10000)
        return { sid, c }
    })
    const wsConnectElapsedMs = Number((performance.now() - wsConnectStart).toFixed(2))

    // 2. 开赛并测跨进程实时广播延迟
    const startWall = Date.now()
    const startRes = await httpCall('POST', '/phase0/start', { config_id: configId, round_id: roundId, expected_state_rev: 1 })
    assert.equal(startRes.ok && startRes.body?.data?.ok, true, `${name} start failed: ${JSON.stringify(startRes)}`)
    const m = startRes.body.data.meta
    if (name.startsWith('V12_')) assert.equal(m.game_config?.rules_version, 12, '压测必须启用新版规则')
    const runId = startRes.body.data.run_instance_id
    const clockOffset = m.prepare_start_ms - Date.now()
    const serverNow = () => Date.now() + clockOffset

    // 3. 伴随整场压测的 PHP-FPM 订单/支付探针（每 250ms 探测一次，验证 WS 网关对主站 PHP-FPM 零影响）
    const orderProbeLats = []
    let orderProbeErrors = 0
    let stopProbing = false
    const orderPoller = (async () => {
        while (!stopProbing) {
            const r = await httpCall('GET', '/phase0/orderProbe', null, 5000)
            orderProbeLats.push(r.ms)
            if (!r.ok || r.body?.code !== 1) orderProbeErrors++
            await sleep(250)
        }
    })()

    // 4. 赛中 WS 绝对节拍 1.2s ± 200ms 上报
    const reportLats = []
    const finalWsLats = []
    let reportErrors = 0
    let wsReportsSent = 0
    let wsFinalAckCount = 0
    let httpFallbackCount = 0
    let httpFallbackAckCount = 0
    let maxFallbackHttpSql = 0
    const expectedLocalFinal = new Map()
    const expectedConfirmed = new Map()

    const reportCutoffMs = m.round_end_ms - 180
    const waitStart = m.round_start_ms - serverNow()
    if (waitStart > 0) await sleep(waitStart)

    const broadcastLats = guestClients.map(({ c }) => {
        const ev = c.events.find((e) => e.event === 'round_started')
        return ev ? Math.max(0, ev.recvWallMs - startWall) : -1
    }).filter((x) => x >= 0)

    const reporters = Promise.all(
        guestClients.map(async ({ oid, c }, idx) => {
            let nextDue = m.round_start_ms + 80 + ((idx * 173) % 850)
            let tick = 0
            let lastLocal = 0
            while (nextDue < reportCutoffMs) {
                const w = nextDue - serverNow()
                if (w > 0) await sleep(w)
                if (serverNow() >= reportCutoffMs) break
                tick++
                lastLocal = tick * (4 + (idx % 6))
                wsReportsSent++
                const r = await c.sendReport({ round_id: roundId, run_instance_id: runId, count: lastLocal, is_final: 0 }, 1500)
                reportLats.push(r.ms)
                if (r.ok && (r.msg?.accepted || r.msg?.code === 'DRAINING_FINAL_ONLY')) {
                    if (r.msg?.accepted) {
                        expectedConfirmed.set(oid, Math.max(expectedConfirmed.get(oid) || 0, Number(r.msg.confirmed_count || 0)))
                    }
                } else {
                    reportErrors++
                }
                nextDue += 1000 + Math.floor(Math.random() * 401)
            }
            expectedLocalFinal.set(oid, lastLocal + (idx % 5) + 1)
        })
    )

    // 5. 到达 round_end_ms，按 disconnectPct 强制断开部分 WS 模拟酒店弱网切换 -> 走 HTTP 兜底
    await sleep(m.round_end_ms + 15 - serverNow())
    await reporters

    const disconnectCount = Math.floor(players * disconnectPct)
    for (let i = 0; i < disconnectCount; i++) {
        guestClients[i].c.close()
    }

    await Promise.all(
        guestClients.map(async ({ oid, c }) => {
            const frozen = expectedLocalFinal.get(oid) || 1
            if (c.isOpen()) {
                const r = await c.sendReport({ round_id: roundId, run_instance_id: runId, count: frozen, is_final: 1 }, 600)
                if (r.ok && r.msg?.final_ack) {
                    finalWsLats.push(r.ms)
                    wsFinalAckCount++
                    expectedConfirmed.set(oid, Math.max(expectedConfirmed.get(oid) || 0, Number(r.msg.confirmed_count || 0)))
                    return
                }
            }
            // 自动降级 HTTP 幂等兜底（最多 3 次 0/700/1400ms）
            httpFallbackCount++
            const offsets = [0, 700, 1400]
            const tStart = serverNow()
            for (let a = 0; a < offsets.length; a++) {
                const wait = tStart + offsets[a] - serverNow()
                if (wait > 0) await sleep(wait)
                const budget = m.settle_at_ms - serverNow() - 150
                if (budget < 350) break
                const fb = await httpCall('POST', '/phase0/report', {
                    config_id: configId, round_id: roundId, run_instance_id: runId, openid: oid, count: frozen, is_final: 1
                }, Math.min(1000, Math.floor(budget)))
                if (fb.sqlCount !== null) maxFallbackHttpSql = Math.max(maxFallbackHttpSql, fb.sqlCount)
                if (fb.ok && fb.body?.data?.final_ack === true) {
                    httpFallbackAckCount++
                    expectedConfirmed.set(oid, Math.max(expectedConfirmed.get(oid) || 0, Number(fb.body.data.confirmed_count || 0)))
                    break
                }
            }
        })
    )

    // 6. 结算并验收大屏实时推送 + 全员 100% 一致性
    await sleep(m.settle_at_ms + 25 - serverNow())
    const settleRes = await httpCall('POST', '/phase0/settle', { round_id: roundId }, 15000)
    assert.equal(settleRes.ok && settleRes.body?.data?.ok, true, `${name} settle failed: ${JSON.stringify(settleRes)}`)
    const endToSettleMs = serverNow() - m.round_end_ms

    // 等待大屏通过 WS 收到 round_finished 推送（最多等 600ms）
    const waitScreenDeadline = Date.now() + 600
    while (Date.now() < waitScreenDeadline && screenClients.some(({ c }) => !c.finishedSnapshot)) {
        await sleep(20)
    }
    const endToScreenPushMs = serverNow() - m.round_end_ms
    stopProbing = true
    await orderPoller

    const audit = await httpCall('GET', `/phase0/auditRoundRecords?round_id=${roundId}`, null, 10000)
    assert.equal(audit.ok, true)
    const dbMap = audit.body.data.score_map
    const dbRecordCount = audit.body.data.record_count

    let localVsDbMismatches = 0
    let ackVsDbMismatches = 0
    let screenMismatches = 0
    let missingRecords = Math.abs(players - dbRecordCount)

    for (const oid of openids) {
        const row = dbMap[oid]
        if (!row) {
            missingRecords++
            continue
        }
        if (row.score !== (expectedLocalFinal.get(oid) || 0)) localVsDbMismatches++
        if (row.score !== (expectedConfirmed.get(oid) || 0)) ackVsDbMismatches++
    }

    // 公屏仅使用匿名标识。按数据库获奖集合逐一匹配，重复、遗漏和泄露领奖码都视为失败。
    const expectedWinners = new Map()
    for (const [oid, row] of Object.entries(dbMap)) {
        if (row.is_winner !== 1) continue
        const key = 'g_' + crypto.createHmac('sha256', wsSecret)
            .update('guest:' + configId + ':0:' + oid).digest('hex').slice(0, 16)
        expectedWinners.set(key, row)
    }
    assert.equal(expectedWinners.size, Math.min(players, 6))
    let screensReceivedRankPushes = 0
    let screensReceivedFinishPush = 0
    for (const { c } of screenClients) {
        if (c.rankPushes.length > 0) screensReceivedRankPushes++
        if (!c.finishedSnapshot) {
            screenMismatches++
            continue
        }
        screensReceivedFinishPush++
        const unmatched = new Map(expectedWinners)
        for (const w of c.finishedSnapshot.winners || []) {
            const dbRow = unmatched.get(w.guest_key)
            if (!dbRow || dbRow.score !== w.score || 'openid' in w || 'claim_code' in w) {
                screenMismatches++
            }
            unmatched.delete(w.guest_key)
        }
        screenMismatches += unmatched.size
    }

    guestClients.forEach(({ c }) => c.close())
    screenClients.forEach(({ c }) => c.close())

    const totalFinalAck = wsFinalAckCount + httpFallbackAckCount
    return {
        name,
        players,
        screensCount,
        durationSec,
        joinElapsedMs,
        wsConnectElapsedMs,
        startBroadcastReceivedCount: broadcastLats.length,
        startBroadcastP95Ms: percentile(broadcastLats, 95),
        wsReportsSent,
        reportErrors,
        wsReportP50Ms: percentile(reportLats, 50),
        wsReportP95Ms: percentile(reportLats, 95),
        wsReportP99Ms: percentile(reportLats, 99),
        wsFinalP95Ms: percentile(finalWsLats, 95),
        wsFinalAckCount,
        httpFallbackCount,
        httpFallbackAckCount,
        maxFallbackHttpSql,
        finalAckRatePct: Number(((totalFinalAck / players) * 100).toFixed(2)),
        settleHttpMs: settleRes.ms,
        mysqlTxMs: Number(settleRes.body?.data?.tx_ms || 0),
        endToSettleMs,
        endToScreenPushMs,
        screensReceivedRankPushes,
        screensReceivedFinishPush,
        orderProbeBaselineP95Ms,
        orderProbeCount: orderProbeLats.length,
        orderProbeP95Ms: percentile(orderProbeLats, 95),
        orderProbeErrors,
        dbRecordCount,
        missingRecords,
        localVsDbMismatches,
        ackVsDbMismatches,
        screenMismatches
    }
}

async function main() {
    const report = {
        version: 'phase0-workerman-ws-v1',
        startedAt: new Date().toISOString(),
        httpWorkers: httpUrls.length,
        wsWorkers: wsUrls.length,
        suites: {}
    }

    // 初始化隔离测试库表结构
    const initRes = await httpCall('POST', '/phase0/initSchema', {})
    assert.equal(initRes.ok && initRes.body?.code === 1, true, `initSchema failed: ${JSON.stringify(initRes)}`)

    // 空载订单探针基线（10 次）
    const baseLats = []
    for (let i = 0; i < 10; i++) {
        const r = await httpCall('GET', '/phase0/orderProbe', null, 5000)
        assert.equal(r.ok, true, `orderProbe baseline failed: ${JSON.stringify(r)}`)
        baseLats.push(r.ms)
    }
    const baselineP95 = percentile(baseLats, 95)
    report.orderProbeBaselineP95Ms = baselineP95

    console.log(`[WS-A] Functional + Cross-Worker Pub/Sub + 50% Disconnect HTTP Fallback...`)
    report.suites.WS_A_functional = await runSuiteAFunctionalAndFallback()

    const runs = []
    if (getArg('wedding-show') === 'True') {
        for (const [index, players] of [10, 100, 300, 500, 2000].entries()) {
            const name = 'V12_' + players
            console.log('开始隔离并发测试', players)
            const result = await runWsRaceSuite({
                name, players, configId: 950 + index, roundId: 9501 + index,
                screensCount: 5, durationSec: 6, disconnectPct: 0.1,
                orderProbeBaselineP95Ms: baselineP95
            })
            report.suites[name] = result
            runs.push(result)
            console.log(JSON.stringify(result))
        }
    } else {
        console.log(`[WS-B] 200 players + 5 screens real-clock WS race...`)
        report.suites.WS_B_200 = await runWsRaceSuite({
            name: 'WS_B_200',
            configId: 910,
            roundId: 9101,
            players: 200,
            screensCount: 5,
            durationSec: 5,
            disconnectPct: 0,
            orderProbeBaselineP95Ms: baselineP95
        })

        console.log(`[WS-C] 500 players + 5 screens real-clock WS race (10% forced WS disconnect -> HTTP fallback)...`)
        report.suites.WS_C_500_with_10pct_fallback = await runWsRaceSuite({
            name: 'WS_C_500_with_10pct_fallback',
            configId: 920,
            roundId: 9201,
            players: 500,
            screensCount: 5,
            durationSec: 6,
            disconnectPct: 0.1,
            orderProbeBaselineP95Ms: baselineP95
        })

        console.log(`[WS-D] Parallel 2x500 (1,000 players + 10 screens) real-clock WS race...`)
        const [roomA, roomB] = await Promise.all([
            runWsRaceSuite({
                name: 'WS_D_parallel_500_A',
                configId: 931,
                roundId: 9311,
                players: 500,
                screensCount: 5,
                durationSec: 6,
                disconnectPct: 0,
                orderProbeBaselineP95Ms: baselineP95
            }),
            runWsRaceSuite({
                name: 'WS_D_parallel_500_B',
                configId: 932,
                roundId: 9321,
                players: 500,
                screensCount: 5,
                durationSec: 6,
                disconnectPct: 0,
                orderProbeBaselineP95Ms: baselineP95
            })
        ])
        report.suites.WS_D_parallel_2x500 = { roomA, roomB }
        runs.push(report.suites.WS_B_200, report.suites.WS_C_500_with_10pct_fallback, roomA, roomB)
    }

    report.finishedAt = new Date().toISOString()

    // 自动门禁校验
    const failures = []
    for (const s of runs) {
        if (s.finalAckRatePct < 100) failures.push(`${s.name}: finalAckRatePct=${s.finalAckRatePct}%`)
        if (s.localVsDbMismatches !== 0) failures.push(`${s.name}: localVsDbMismatches=${s.localVsDbMismatches}`)
        if (s.ackVsDbMismatches !== 0) failures.push(`${s.name}: ackVsDbMismatches=${s.ackVsDbMismatches}`)
        if (s.screenMismatches !== 0) failures.push(`${s.name}: screenMismatches=${s.screenMismatches}`)
        if (s.missingRecords !== 0) failures.push(`${s.name}: missingRecords=${s.missingRecords}`)
        if (s.wsReportP95Ms > 150) failures.push(`${s.name}: wsReportP95Ms=${s.wsReportP95Ms}ms (>150ms)`)
        if (s.maxFallbackHttpSql !== 0) failures.push(`${s.name}: maxFallbackHttpSql=${s.maxFallbackHttpSql}`)
        if (s.orderProbeErrors !== 0) failures.push(`${s.name}: orderProbeErrors=${s.orderProbeErrors}`)
        const maxOrderP95 = Math.max(300, Number((baselineP95 * 3).toFixed(2)))
        if (s.orderProbeP95Ms > maxOrderP95) failures.push(`${s.name}: orderProbeP95Ms=${s.orderProbeP95Ms}ms > ${maxOrderP95}ms`)
    }
    report.gateFailures = failures

    if (outPath) {
        fs.writeFileSync(outPath, JSON.stringify(report, null, 2), 'utf8')
    }
    console.log(JSON.stringify(report, null, 2))
    if (failures.length > 0) {
        console.error('WS_GATE_FAILURES:', failures)
        process.exit(2)
    }
}

main().catch((e) => {
    console.error(e)
    process.exit(1)
})
