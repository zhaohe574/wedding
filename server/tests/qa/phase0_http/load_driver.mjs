import assert from 'node:assert/strict'
import fs from 'node:fs'
import http from 'node:http'
import path from 'node:path'
import {
    computeExpectedMinReports,
    evaluateBurstJoinMatrixGate,
    evaluateNormalCapacityGate,
    evaluateSingleFlightGate
} from './gate_evaluator.mjs'

/**
 * Phase 0 真实墙钟 HTTP 并发与容错实测驱动（v6：闭环 v5 审计全部 3 项压测缺陷）。
 *
 * 1. 终值重发计时彻底独立于赛中普通上报与订单探针，并按终值调度器启动时刻（startedAtMs）计算 0/700/1400ms 重发间隔
 *    （与 shake-sync.ts L313-325 完全对齐，杜绝慢请求压缩重发间隔至 122ms 放大瞬时并发）；
 * 2. 赛中每人按绝对时间调度 1.2s±200ms 独立节拍（不受服务端响应变慢而自动降速），记录每人实际发送次数分布；
 * 3. Node 直接读取 PHP /phase0/orderProbe 响应中的真实 mode（杜绝 Node/PHP 环境变量不一致），
 *    测量空载订单探针基线并在 full30s 严禁回退模拟探针，且 12 组集中入场矩阵全部纳入自动门禁；
 * 4. Suite A 新增真实 Redis + MySQL 复验：P0-1 上一轮缓存滞留 settling 自动协调开第 2 轮、
 *    P0-2 重复 run_instance_id 跨轮拦截、P1-1 全新等待厅大屏实时人数与作废同步。
 */

const args = process.argv.slice(2)
function getArg(name, fallback = '') {
    const prefix = `--${name}=`
    const found = args.find((a) => a.startsWith(prefix))
    return found ? found.slice(prefix.length) : fallback
}

const profile = getArg('profile', process.env.PHASE0_PROFILE || 'local')
const outJsonPath = getArg('out', process.env.PHASE0_REPORT_JSON_PATH || '')
const requireRealOrderProbe = profile === 'full30s' || getArg('require-real-order-probe', '') === '1'

const workerUrls = (process.env.PHASE0_WORKER_URLS || 'http://127.0.0.1:18101')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)

let rr = 0
function pickBaseUrl() {
    const u = workerUrls[rr % workerUrls.length]
    rr += 1
    return u
}

let reqSeq = 0
async function httpCall(method, reqPath, body = null, timeoutMs = 10000) {
    const reqId = `r${++reqSeq}`
    const url = pickBaseUrl() + reqPath
    const sentAtMs = Date.now()
    const t0 = performance.now()
    const ctrl = new AbortController()
    const timer = setTimeout(() => ctrl.abort(), timeoutMs)
    try {
        const init = {
            method,
            headers: { 'Content-Type': 'application/json', 'X-Phase0-Req-Id': reqId },
            signal: ctrl.signal
        }
        if (body !== null && method !== 'GET') {
            init.body = JSON.stringify(body)
        }
        const res = await fetch(url, init)
        const ms = performance.now() - t0
        const endedAtMs = Date.now()
        const rawSqlHeader = res.headers.get('x-sql-count')
        const sqlHeaderPresent = rawSqlHeader !== null && rawSqlHeader !== '' && Number.isFinite(Number(rawSqlHeader))
        const sqlCount = sqlHeaderPresent ? Number(rawSqlHeader) : -1
        const txMs = res.headers.get('x-tx-ms') !== null ? Number(res.headers.get('x-tx-ms')) : null
        const text = await res.text()
        let json = null
        let parseError = null
        try {
            json = JSON.parse(text)
        } catch {
            parseError = `Non-JSON HTTP ${res.status}: ${text.slice(0, 180)}`
        }
        return {
            reqId,
            sentAtMs,
            endedAtMs,
            ok: res.status === 200 && parseError === null,
            timedOut: false,
            httpError: res.status !== 200 || parseError !== null,
            errorMessage: parseError || (res.status !== 200 ? `HTTP ${res.status}` : ''),
            status: res.status,
            ms,
            sqlHeaderPresent,
            sqlCount,
            txMs,
            body: json
        }
    } catch (err) {
        const ms = performance.now() - t0
        const endedAtMs = Date.now()
        const isAbort = err?.name === 'AbortError' || String(err?.message || '').toLowerCase().includes('abort')
        return {
            reqId,
            sentAtMs,
            endedAtMs,
            ok: false,
            timedOut: isAbort,
            httpError: !isAbort,
            errorMessage: String(err?.message || err),
            status: 0,
            ms,
            sqlHeaderPresent: false,
            sqlCount: -1,
            txMs: null,
            body: null
        }
    } finally {
        clearTimeout(timer)
    }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, Math.max(0, ms)))

function percentile(samples, p) {
    if (!samples.length) return 0
    const sorted = [...samples].sort((a, b) => a - b)
    const idx = Math.min(sorted.length - 1, Math.max(0, Math.ceil(sorted.length * p) - 1))
    return Number(sorted[idx].toFixed(2))
}

async function runPool(items, concurrency, fn) {
    const results = new Array(items.length)
    let cursor = 0
    const workers = Array.from({ length: Math.min(concurrency, items.length) }, async () => {
        for (;;) {
            const idx = cursor++
            if (idx >= items.length) break
            results[idx] = await fn(items[idx], idx)
        }
    })
    await Promise.all(workers)
    return results
}

function createMetricsTracker() {
    const endpoints = {}
    let totalRequests = 0
    let httpFailureCount = 0
    let networkTimeoutCount = 0
    let businessRejectCount = 0
    let maxHotSql = 0
    let missingSqlHeaderCount = 0
    const errorSamples = []

    const ensureEp = (name) => {
        if (!endpoints[name]) {
            endpoints[name] = {
                count: 0,
                httpFailures: 0,
                timeouts: 0,
                businessRejects: 0,
                latencies: []
            }
        }
        return endpoints[name]
    }

    async function call(endpointName, method, reqPath, body = null, timeoutMs = 10000, opts = {}) {
        const { isHot = false, isBizOk = null } = opts
        const ep = ensureEp(endpointName)
        const res = await httpCall(method, reqPath, body, timeoutMs)

        totalRequests++
        ep.count++
        ep.latencies.push(res.ms)

        if (isHot && res.ok) {
            if (!res.sqlHeaderPresent || res.sqlCount < 0) {
                missingSqlHeaderCount++
            } else if (res.sqlCount > maxHotSql) {
                maxHotSql = res.sqlCount
            }
        }

        if (res.timedOut) {
            networkTimeoutCount++
            ep.timeouts++
            if (errorSamples.length < 10) {
                errorSamples.push({ req_id: res.reqId, endpoint: endpointName, type: 'timeout', ms: Number(res.ms.toFixed(1)), msg: res.errorMessage })
            }
        } else if (res.httpError || !res.body) {
            httpFailureCount++
            ep.httpFailures++
            if (errorSamples.length < 10) {
                errorSamples.push({ req_id: res.reqId, endpoint: endpointName, type: 'http_failure', status: res.status, ms: Number(res.ms.toFixed(1)), msg: res.errorMessage })
            }
        } else if (typeof isBizOk === 'function' && !isBizOk(res.body)) {
            businessRejectCount++
            ep.businessRejects++
            if (errorSamples.length < 10) {
                errorSamples.push({ req_id: res.reqId, endpoint: endpointName, type: 'business_reject', status: res.status, data: res.body?.data ?? res.body })
            }
        }
        return res
    }

    function summarize() {
        const denom = Math.max(1, totalRequests)
        const endpointSummary = {}
        for (const [name, ep] of Object.entries(endpoints)) {
            const epDenom = Math.max(1, ep.count)
            endpointSummary[name] = {
                count: ep.count,
                httpFailures: ep.httpFailures,
                httpFailureRatePct: Number(((ep.httpFailures / epDenom) * 100).toFixed(2)),
                timeouts: ep.timeouts,
                timeoutRatePct: Number(((ep.timeouts / epDenom) * 100).toFixed(2)),
                businessRejects: ep.businessRejects,
                businessRejectRatePct: Number(((ep.businessRejects / epDenom) * 100).toFixed(2)),
                p50Ms: percentile(ep.latencies, 0.5),
                p95Ms: percentile(ep.latencies, 0.95),
                maxMs: ep.latencies.length ? Number(Math.max(...ep.latencies).toFixed(2)) : 0
            }
        }
        const httpFailureRatePct = Number(((httpFailureCount / denom) * 100).toFixed(4))
        const networkTimeoutRatePct = Number(((networkTimeoutCount / denom) * 100).toFixed(4))
        const businessRejectRatePct = Number(((businessRejectCount / denom) * 100).toFixed(4))
        return {
            totalRequests,
            maxHotSql,
            missingSqlHeaderCount,
            httpFailureCount,
            httpFailureRatePct,
            networkTimeoutCount,
            networkTimeoutRatePct,
            businessRejectCount,
            businessRejectRatePct,
            combinedErrorRatePct: Number((httpFailureRatePct + networkTimeoutRatePct + businessRejectRatePct).toFixed(4)),
            finalTimeoutRatePct: endpointSummary.final?.timeoutRatePct ?? 0,
            endpoints: endpointSummary,
            errorSamples
        }
    }

    return { call, summarize }
}

// 启动本地 Mock 微信审核 HTTP 服务器
let mockTokenDelayMs = 20
let mockWechatDelayMs = 1500
let mockWechatMode = 'pass'
let mockMsgCheckHits = 0

const mockWechatServer = http.createServer((req, res) => {
    const reqPath = (req.url || '').split('?')[0]
    if (reqPath === '/cgi-bin/token') {
        const delay = mockTokenDelayMs
        const timer = setTimeout(() => {
            if (res.writableEnded) return
            res.writeHead(200, { 'Content-Type': 'application/json' })
            res.end(JSON.stringify({ access_token: 'mock_shared_budget_token', expires_in: 7200 }))
        }, delay)
        req.on('close', () => clearTimeout(timer))
        return
    }

    mockMsgCheckHits++
    const delay = mockWechatDelayMs
    const mode = mockWechatMode
    const timer = setTimeout(() => {
        if (res.writableEnded) return
        res.writeHead(200, { 'Content-Type': 'application/json' })
        if (mode === 'empty_json') {
            res.end('{}')
        } else if (mode === 'errcode_only') {
            res.end(JSON.stringify({ errcode: 0 }))
        } else if (mode === 'unknown_suggest') {
            res.end(JSON.stringify({ errcode: 0, errmsg: 'ok', result: { suggest: 'unknown_future_state' } }))
        } else if (mode === 'float_errcode') {
            res.end(JSON.stringify({ errcode: 0.5, errmsg: 'ok', result: { suggest: 'pass', label: 100 } }))
        } else if (mode === 'string_label') {
            res.end(JSON.stringify({ errcode: 0, errmsg: 'ok', result: { suggest: 'pass', label: 'unknown' } }))
        } else if (mode === 'risky') {
            res.end(JSON.stringify({ errcode: 0, errmsg: 'ok', result: { suggest: 'risky', label: 20001 } }))
        } else {
            res.end(JSON.stringify({ errcode: 0, errmsg: 'ok', result: { suggest: 'pass', label: 100 } }))
        }
    }, delay)
    req.on('close', () => clearTimeout(timer))
})
await new Promise((resolve) => mockWechatServer.listen(0, '127.0.0.1', resolve))
const mockWechatPort = mockWechatServer.address().port
const mockWechatBase = `http://127.0.0.1:${mockWechatPort}`

const report = {
    version: 'phase0_http_v6',
    profile,
    requireRealOrderProbe,
    startedAt: new Date().toISOString(),
    workers: workerUrls.length,
    orderProbeActualMode: 'unknown',
    orderProbeBaselineP95Ms: 0,
    suites: {},
    gateFailures: []
}

try {
    const initRes = await httpCall('POST', '/phase0/initSchema', {})
    assert.equal(initRes.status, 200, `initSchema failed: ${JSON.stringify(initRes.body)}`)

    // 测量订单/支付探针空载基线，并直接以 PHP 实际响应的 mode 为准（杜绝 Node/PHP 环境变量不一致）
    const baselineLats = []
    let detectedProbeMode = 'unknown'
    for (let i = 0; i < 10; i++) {
        const bp = await httpCall('GET', '/phase0/orderProbe', null, 5000)
        assert.equal(bp.ok, true, `orderProbe baseline failed: ${JSON.stringify(bp)}`)
        baselineLats.push(bp.ms)
        detectedProbeMode = bp.body?.data?.mode || 'unknown'
    }
    report.orderProbeActualMode = detectedProbeMode
    report.orderProbeBaselineP95Ms = percentile(baselineLats, 0.95)

    // =====================================================================
    // Suite A: 真实 Redis + MySQL + Curl 全链路故障复验（含 v5 P0-1/P0-2/P1-1/P1-2）
    // =====================================================================
    {
        const baseMs = 1767200000000
        await httpCall('POST', '/phase0/seedRound', { id: 700, config_id: 70, duration_sec: 15, winner_limit: 1, prize_name: '超时测试' })

        // A1: 微信 1500ms 挂起 + 5 类畸形响应 + token/msg 共享 600ms 预算
        mockWechatDelayMs = 1500
        mockWechatMode = 'pass'
        const slowCurl = await httpCall('POST', '/phase0/join', {
            config_id: 70, round_id: 700, openid: 'curl_slow_1', seq_no: 7, nickname: '慢审原名',
            join_mode: 'profile_first', bulkhead_limit: 12, audit_timeout_ms: 600,
            mock_wechat_base: mockWechatBase, clock_mode: 'simulated', now_ms: baseMs
        })
        assert.equal(slowCurl.body.data.moderation.check_status, 'degraded')
        assert.equal(slowCurl.body.data.moderation.display_nickname, '幸运宾客007')
        assert.ok(slowCurl.body.data.moderation.elapsed_ms < 800)

        const malformedCases = [
            { mode: 'empty_json', seq: 10, openid: 'curl_empty_10', expectedDisplay: '幸运宾客010' },
            { mode: 'errcode_only', seq: 11, openid: 'curl_err0_11', expectedDisplay: '幸运宾客011' },
            { mode: 'unknown_suggest', seq: 12, openid: 'curl_unk_12', expectedDisplay: '幸运宾客012' },
            { mode: 'float_errcode', seq: 16, openid: 'curl_flt_16', expectedDisplay: '幸运宾客016' },
            { mode: 'string_label', seq: 17, openid: 'curl_strlbl_17', expectedDisplay: '幸运宾客017' }
        ]
        const malformedResults = {}
        for (const mc of malformedCases) {
            mockWechatDelayMs = 15
            mockWechatMode = mc.mode
            const res = await httpCall('POST', '/phase0/join', {
                config_id: 70, round_id: 700, openid: mc.openid, seq_no: mc.seq, nickname: '不应放行原名',
                join_mode: 'profile_first', bulkhead_limit: 12, audit_timeout_ms: 600,
                mock_wechat_base: mockWechatBase, clock_mode: 'simulated', now_ms: baseMs
            })
            assert.equal(res.body.data.moderation.check_status, 'degraded')
            assert.equal(res.body.data.moderation.display_nickname, mc.expectedDisplay)
            malformedResults[mc.mode] = res.body.data.moderation.reason
        }

        mockTokenDelayMs = 320
        mockWechatDelayMs = 550
        mockWechatMode = 'pass'
        const sharedBudgetTimeout = await httpCall('POST', '/phase0/join', {
            config_id: 70, round_id: 700, openid: 'curl_tok_msg_13', seq_no: 13, nickname: '共享预算超时',
            join_mode: 'profile_first', bulkhead_limit: 12, audit_timeout_ms: 600,
            mock_wechat_base: mockWechatBase, fetch_real_token: 1, clock_mode: 'simulated', now_ms: baseMs
        })
        assert.equal(sharedBudgetTimeout.body.data.moderation.check_status, 'degraded')
        assert.ok(sharedBudgetTimeout.body.data.moderation.elapsed_ms < 800)

        const msgHitsBefore = mockMsgCheckHits
        mockTokenDelayMs = 750
        mockWechatDelayMs = 20
        const tokenOnlyTimeout = await httpCall('POST', '/phase0/join', {
            config_id: 70, round_id: 700, openid: 'curl_tok_only_14', seq_no: 14, nickname: 'Token超时原名',
            join_mode: 'profile_first', bulkhead_limit: 12, audit_timeout_ms: 600,
            mock_wechat_base: mockWechatBase, fetch_real_token: 1, clock_mode: 'simulated', now_ms: baseMs
        })
        assert.equal(tokenOnlyTimeout.body.data.moderation.check_status, 'degraded')
        assert.equal(mockMsgCheckHits, msgHitsBefore)

        // A5: 并发重复结算 + 立即开启下一轮 + P0-2 跨轮复用 run_instance_id 严格拦截
        await httpCall('POST', '/phase0/seedRound', { id: 708, config_id: 74, duration_sec: 15, winner_limit: 1, prize_name: 'P01_R1' })
        await httpCall('POST', '/phase0/seedRound', { id: 709, config_id: 74, duration_sec: 15, winner_limit: 1, prize_name: 'P01_R2' })
        await httpCall('POST', '/phase0/join', { config_id: 74, round_id: 708, openid: 'p74_a', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: baseMs })
        const s708 = await httpCall('POST', '/phase0/start', { config_id: 74, round_id: 708, expected_state_rev: 1, clock_mode: 'simulated', now_ms: baseMs })
        const run708 = s708.body.data.run_instance_id
        await httpCall('POST', '/phase0/report', { config_id: 74, round_id: 708, run_instance_id: run708, openid: 'p74_a', count: 130, is_final: 1, clock_mode: 'simulated', now_ms: s708.body.data.meta.round_start_ms + 12000 })
        await Promise.all([
            httpCall('POST', '/phase0/settle', { round_id: 708, clock_mode: 'simulated', now_ms: s708.body.data.meta.settle_at_ms }),
            httpCall('POST', '/phase0/settle', { round_id: 708, clock_mode: 'simulated', now_ms: s708.body.data.meta.settle_at_ms })
        ])
        const scr708 = await httpCall('GET', `/phase0/screenState?config_id=74&clock_mode=simulated&now_ms=${s708.body.data.meta.settle_at_ms + 200}`)
        assert.equal(scr708.body.data.status, 'finished')

        // P0-2：第 709 轮故意复用第 708 轮 run_instance_id -> 必须被 DB 事务拦截 DUPLICATE_RUN_INSTANCE 且不遗留活动状态！
        await httpCall('POST', '/phase0/join', { config_id: 74, round_id: 709, openid: 'p74_b', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: s708.body.data.meta.settle_at_ms + 250 })
        const dupRunStart = await httpCall('POST', '/phase0/start', {
            config_id: 74, round_id: 709, expected_state_rev: scr708.body.data.state_rev,
            run_instance_id: run708, clock_mode: 'simulated', now_ms: s708.body.data.meta.settle_at_ms + 300
        })
        assert.equal(dupRunStart.body.data.ok, false)
        assert.equal(dupRunStart.body.data.code, 'DUPLICATE_RUN_INSTANCE')

        // 随后正常不复用实例 ID 开启第 709 轮 -> 必须成功！
        const s709 = await httpCall('POST', '/phase0/start', {
            config_id: 74, round_id: 709, expected_state_rev: scr708.body.data.state_rev,
            clock_mode: 'simulated', now_ms: s708.body.data.meta.settle_at_ms + 400
        })
        assert.equal(s709.body.data.ok, true)

        // A7: 倒计时丢 meta 入场自动恢复
        await httpCall('POST', '/phase0/seedRound', { id: 712, config_id: 76, duration_sec: 15, winner_limit: 2, prize_name: 'P11' })
        await httpCall('POST', '/phase0/join', { config_id: 76, round_id: 712, openid: 'cd_u1', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: baseMs })
        const s712 = await httpCall('POST', '/phase0/start', { config_id: 76, round_id: 712, expected_state_rev: 1, clock_mode: 'simulated', now_ms: baseMs })
        const m712 = s712.body.data.meta
        await httpCall('POST', '/phase0/faultInject', { config_id: 76, action: 'drop_meta' })
        const lateJoin = await httpCall('POST', '/phase0/join', { config_id: 76, round_id: 712, openid: 'cd_u2', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: m712.round_start_ms - 500 })
        assert.equal(lateJoin.body.data.admitted_to_current_run, true)
        await httpCall('POST', '/phase0/report', { config_id: 76, round_id: 712, run_instance_id: s712.body.data.run_instance_id, openid: 'cd_u1', count: 80, is_final: 1, clock_mode: 'simulated', now_ms: m712.round_start_ms + 12000 })
        await httpCall('POST', '/phase0/report', { config_id: 76, round_id: 712, run_instance_id: s712.body.data.run_instance_id, openid: 'cd_u2', count: 95, is_final: 1, clock_mode: 'simulated', now_ms: m712.round_start_ms + 12000 })
        await httpCall('POST', '/phase0/settle', { round_id: 712, clock_mode: 'simulated', now_ms: m712.settle_at_ms })
        const aud712 = await httpCall('GET', '/phase0/auditRoundRecords?round_id=712')
        assert.equal(aud712.body.data.record_count, 2)

        // A10 (v5 P1-1 真实 Redis + MySQL): 全新等待厅 2 人报名 -> 大屏立即显示 active_round_id=715 & joined_count=2 -> 作废后第 3 人被拒！
        await httpCall('POST', '/phase0/seedRound', { id: 715, config_id: 77, duration_sec: 15, winner_limit: 1, prize_name: 'WaitTest' })
        await httpCall('POST', '/phase0/join', { config_id: 77, round_id: 715, openid: 'w_u1', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: baseMs })
        await httpCall('POST', '/phase0/join', { config_id: 77, round_id: 715, openid: 'w_u2', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: baseMs + 50 })
        const scrWait = await httpCall('GET', `/phase0/screenState?config_id=77&clock_mode=simulated&now_ms=${baseMs + 100}`)
        assert.equal(scrWait.body.data.active_round_id, 715)
        assert.equal(scrWait.body.data.joined_count, 2)
        const cancelWait = await httpCall('POST', '/phase0/cancel', { config_id: 77, round_id: 715, expected_state_rev: 1, reason: '取消等待轮' })
        assert.equal(cancelWait.body.data.ok, true)
        assert.equal(cancelWait.body.data.cache_synced, true)
        const joinAfterCancel = await httpCall('POST', '/phase0/join', { config_id: 77, round_id: 715, openid: 'w_u3', join_mode: 'quick_join', clock_mode: 'simulated', now_ms: baseMs + 200 })
        assert.equal(joinAfterCancel.body.data.joined, false)

        report.suites.A_real_curl_and_p0_p1_faults = {
            passed: true,
            curlSlow1500msInternalMs: slowCurl.body.data.moderation.elapsed_ms,
            malformedStrictWhitelist: malformedResults,
            sharedTokenAndMsgTimeoutMs: sharedBudgetTimeout.body.data.moderation.elapsed_ms,
            sharedTokenOnlyTimeoutMs: tokenOnlyTimeout.body.data.moderation.elapsed_ms,
            duplicateRunInstanceBlocked: dupRunStart.body.data.code,
            nextRoundStartedAfterDupBlocked: s709.body.data.ok,
            countdownDropMetaArchivedPlayers: aud712.body.data.record_count,
            waitingRoomScreenRoundId: scrWait.body.data.active_round_id,
            waitingRoomScreenJoinedCount: scrWait.body.data.joined_count,
            waitingRoomCancelBlocksThirdGuest: !joinAfterCancel.body.data.joined
        }
    }

    // =====================================================================
    // 真实墙钟比赛执行器（绝对时间 1.2s±200ms 调度 + 独立终值 0/700/1400ms 重发对齐 shake-sync.ts）
    // =====================================================================
    async function runRealWallClockRace({ configId, roundId, players, waveConcurrency, durationSec = 5 }) {
        const metrics = createMetricsTracker()
        const seedRes = await httpCall('POST', '/phase0/seedRound', {
            id: roundId, config_id: configId, duration_sec: durationSec, winner_limit: 6, allow_repeat_winner: 0, prize_name: '实测奖'
        })
        assert.equal(seedRes.ok, true, `seedRound failed: ${JSON.stringify(seedRes)}`)

        const openids = Array.from({ length: players }, (_, i) => `rw_${configId}_${i + 1}`)
        await runPool(openids, waveConcurrency, (oid) =>
            metrics.call('join', 'POST', '/phase0/join', {
                config_id: configId, round_id: roundId, openid: oid, join_mode: 'quick_join'
            }, 10000, { isHot: false, isBizOk: (b) => b?.code === 1 && b?.data?.joined === true })
        )

        const startRes = await httpCall('POST', '/phase0/start', { config_id: configId, round_id: roundId, expected_state_rev: 0 })
        assert.equal(startRes.ok && startRes.body?.data?.ok === true, true, `start failed: ${JSON.stringify(startRes)}`)
        const m = startRes.body.data.meta
        const runId = startRes.body.data.run_instance_id
        const clockOffset = m.prepare_start_ms - Date.now()
        const serverNow = () => Date.now() + clockOffset

        // 每名宾客独立调度校验请求，慢响应不阻塞其他宾客的赛中上报。
        const guestVerifiers = Promise.all([
            ...openids.map(async (oid, idx) => {
                const jitter = Math.floor((idx * 173) % 850)
                await sleep(m.countdown_start_ms + 1300 + jitter - serverNow())
                return metrics.call('guestState_mid', 'GET', `/phase0/guestState?config_id=${configId}&openid=${oid}`, null, 1500, {
                    isHot: true,
                    isBizOk: (b) => b?.code === 1 && b?.data?.hydrated === true
                })
            }),
            ...openids.map(async (oid, idx) => {
                const jitter = Math.floor((idx * 173) % 850)
                await sleep(m.round_start_ms + 40 + jitter - serverNow())
                return metrics.call('guestState_confirm', 'GET', `/phase0/guestState?config_id=${configId}&openid=${oid}`, null, 1500, {
                    isHot: true,
                    isBizOk: (b) => b?.code === 1 && b?.data?.hydrated === true
                })
            })
        ])

        // 赛中：按绝对时间调度 1.2s±200ms 上报（绝不阻塞终值定时器启动！）
        const expectedAck = new Map()
        const expectedLocalCount = new Map()
        const expectedFinalLocalCount = new Map()
        const perGuestReportCounts = new Array(players).fill(0)
        const reportCutoffMs = m.round_end_ms - 250
        let actualOrderProbeMode = report.orderProbeActualMode

        const screenPoller = (async () => {
            let nextDue = serverNow()
            while (serverNow() < m.settle_at_ms) {
                await metrics.call('screenState', 'GET', `/phase0/screenState?config_id=${configId}`, null, 4000, {
                    isHot: true,
                    isBizOk: (b) => b?.code === 1 && b?.data?.hydrated === true
                })
                nextDue += 500
                const wait = nextDue - serverNow()
                if (wait > 0) await sleep(Math.min(wait, Math.max(0, reportCutoffMs - serverNow())))
            }
        })()

        const orderPoller = (async () => {
            let nextDue = serverNow()
            while (serverNow() < reportCutoffMs) {
                const r = await metrics.call('orderProbe', 'GET', '/phase0/orderProbe', null, 5000, {
                    isHot: false,
                    isBizOk: (b) => b?.code === 1
                })
                if (r.ok && r.body?.data?.mode) {
                    actualOrderProbeMode = r.body.data.mode
                }
                nextDue += 400
                const wait = nextDue - serverNow()
                if (wait > 0) await sleep(Math.min(wait, Math.max(0, reportCutoffMs - serverNow())))
            }
        })()

        const guestReporters = Promise.all(
            openids.map(async (oid, idx) => {
                const initialJitter = Math.floor((idx * 173) % 850)
                let nextDue = m.round_start_ms + 80 + initialJitter
                let tick = 0
                while (nextDue < reportCutoffMs) {
                    const wait = nextDue - serverNow()
                    if (wait > 0) await sleep(wait)
                    if (serverNow() >= reportCutoffMs) break
                    tick++
                    perGuestReportCounts[idx]++
                    const countVal = tick * (4 + (idx % 6))
                    expectedLocalCount.set(oid, countVal)
                    // 并发发射不阻塞绝对节拍推进（但单用户串行单飞防乱序覆盖）
                    const res = await metrics.call('report', 'POST', '/phase0/report', {
                        config_id: configId, round_id: roundId, run_instance_id: runId, openid: oid,
                        count: countVal, is_final: 0
                    }, 1500, {
                        isHot: true,
                        isBizOk: (b) => b?.code === 1 && (b?.data?.accepted === true || b?.data?.code === 'DRAINING_FINAL_ONLY')
                    })
                    if (res.ok && res.body?.data?.accepted) {
                        expectedAck.set(oid, Math.max(expectedAck.get(oid) || 0, res.body.data.confirmed_count))
                    }
                    // 绝对时间步进 1.2s ± 200ms，不叠加请求耗时
                    nextDue += 1000 + Math.floor(Math.random() * 401)
                }
            })
        )

        // 关键修复：终值爆发按绝对时间 m.round_end_ms 独立触发，绝不 await 慢普通上报/订单探针！
        await sleep(m.round_end_ms + 15 - serverNow())
        let firstAttemptFinalAckCount = 0
        let finalAckCount = 0
        let firstAttemptNotSentCount = 0
        let overlappedRetriesIssued = 0
        const finalAttemptTraces = new Map()
        const retry1Gaps = []
        const retry2Gaps = []

        await Promise.all(
            openids.map(async (oid, idx) => {
                const frozenCount = (expectedLocalCount.get(oid) || 0) + (idx % 5) + 1
                expectedFinalLocalCount.set(oid, frozenCount)
                const offsets = [0, 700, 1400]
                // 对齐 shake-sync.ts L313-325：以终值调度器实际启动时间 startedAtMs 为基准计算 700/1400ms 间隔！
                const startedAtMs = serverNow()
                let acked = false
                let ackedOnFirst = false
                let sentFirst = false
                let firstSentWallMs = 0
                const inflight = []
                const traces = []
                finalAttemptTraces.set(oid, traces)

                for (let a = 0; a < offsets.length; a++) {
                    if (acked) break
                    const waitMs = startedAtMs + offsets[a] - serverNow()
                    if (waitMs > 0) await sleep(waitMs)
                    if (acked) break

                    const budget = m.settle_at_ms - serverNow() - 150
                    if (budget < 350) break

                    if (a === 0) {
                        sentFirst = true
                        firstSentWallMs = Date.now()
                    } else {
                        overlappedRetriesIssued++
                        const gap = Date.now() - firstSentWallMs
                        if (a === 1) retry1Gaps.push(gap)
                        if (a === 2) retry2Gaps.push(gap)
                    }

                    const timeout = Math.min(1000, Math.floor(budget))
                    const attemptIdx = a
                    const p = metrics
                        .call('final', 'POST', '/phase0/report', {
                            config_id: configId, round_id: roundId, run_instance_id: runId, openid: oid,
                            count: frozenCount, is_final: 1
                        }, timeout, {
                            isHot: true,
                            isBizOk: (b) => b?.code === 1 && b?.data?.final_ack === true
                        })
                        .then((res) => {
                            traces.push({
                                req_id: res.reqId,
                                attempt: attemptIdx,
                                sent_at_ms: res.sentAtMs,
                                ended_at_ms: res.endedAtMs,
                                timed_out: res.timedOut,
                                status: res.status,
                                acked: res.ok && res.body?.data?.final_ack === true,
                                confirmed_count: res.body?.data?.confirmed_count ?? null
                            })
                            if (res.ok && res.body?.data?.final_ack === true) {
                                if (!acked && attemptIdx === 0) ackedOnFirst = true
                                acked = true
                                expectedAck.set(oid, Math.max(expectedAck.get(oid) || 0, res.body.data.confirmed_count))
                            }
                        })
                    inflight.push(p)

                    if (a < offsets.length - 1) {
                        const nextWait = Math.max(0, startedAtMs + offsets[a + 1] - serverNow())
                        await Promise.race([p, sleep(nextWait)])
                    } else {
                        await p
                    }
                }
                if (!acked && inflight.length > 0) {
                    await Promise.allSettled(inflight)
                }
                if (!sentFirst) firstAttemptNotSentCount++
                if (ackedOnFirst) firstAttemptFinalAckCount++
                if (acked) finalAckCount++
            })
        )

        // 回收赛中后台循环（已自然结束）
        await Promise.allSettled([guestReporters, screenPoller, orderPoller, guestVerifiers])

        // 真实 settle_at_ms 结算
        await sleep(m.settle_at_ms + 20 - serverNow())
        const settleRes = await metrics.call('settle', 'POST', '/phase0/settle', { round_id: roundId }, 15000, {
            isHot: false,
            isBizOk: (b) => b?.code === 1 && b?.data?.ok === true
        })
        assert.equal(settleRes.ok && settleRes.body?.data?.ok === true, true, `settle failed: ${JSON.stringify(settleRes)}`)

        const scrFinal = await metrics.call('screenState', 'GET', `/phase0/screenState?config_id=${configId}`, null, 4000, {
            isHot: true,
            isBizOk: (b) => b?.code === 1 && b?.data?.hydrated === true && b?.data?.status === 'finished'
        })
        const endToQueryableMs = serverNow() - m.round_end_ms

        const dbAudit = await httpCall('GET', `/phase0/auditRoundRecords?round_id=${roundId}`)
        assert.equal(dbAudit.ok, true, `auditRoundRecords failed`)
        const dbRecordCount = dbAudit.body.data.record_count
        const dbMap = dbAudit.body.data.score_map

        const consistency = {
            client_ack_db_mismatch: 0,
            client_local_db_mismatch: 0,
            guest_db_score_mismatch: 0,
            guest_db_winner_mismatch: 0,
            guest_db_claim_code_mismatch: 0,
            guest_db_final_ack_mismatch: 0,
            screen_db_mismatch: 0,
            missing_record_count: dbRecordCount === players ? 0 : Math.abs(players - dbRecordCount),
            server_three_way_mismatches: 0,
            client_ack_db_traces: [],
            server_three_way_samples: []
        }

        const snap = scrFinal.body?.data?.final_snapshot
        if (!scrFinal.ok || !scrFinal.body?.data?.hydrated || scrFinal.body?.data?.status !== 'finished' || !snap) {
            consistency.screen_db_mismatch++
            consistency.server_three_way_samples.push({ type: 'screen_not_finished', screen: scrFinal.body?.data ?? scrFinal.errorMessage })
        } else {
            const dbWinners = Object.entries(dbMap).filter(([, v]) => v.is_winner === 1)
            const dbFinalAckSum = Object.values(dbMap).filter((v) => v.final_acked === 1).length
            if (snap.final_ack_count !== dbFinalAckSum) {
                consistency.screen_db_mismatch++
                consistency.server_three_way_samples.push({ type: 'screen_final_ack_count', screen: snap.final_ack_count, db: dbFinalAckSum })
            }
            if ((snap.winners || []).length !== dbWinners.length) {
                consistency.screen_db_mismatch++
                consistency.server_three_way_samples.push({ type: 'screen_winner_count', screen: (snap.winners || []).length, db: dbWinners.length })
            }
            for (const w of snap.winners || []) {
                const dbRow = dbMap[w.openid]
                if (!dbRow || dbRow.score !== w.score || dbRow.is_winner !== 1 || dbRow.winner_rank_no !== w.winner_rank_no || dbRow.claim_code !== w.claim_code) {
                    consistency.screen_db_mismatch++
                    consistency.server_three_way_samples.push({ type: 'screen_winner_row', openid: w.openid, screen: w, db: dbRow ?? null })
                }
            }
        }

        const allGuestStates = await runPool(openids, waveConcurrency, (oid) =>
            metrics.call('guestState_final', 'GET', `/phase0/guestState?config_id=${configId}&openid=${oid}`, null, 5000, {
                isHot: true,
                isBizOk: (b) => b?.code === 1 && b?.data?.hydrated === true && b?.data?.result_status === 'ok'
            })
        )
        for (let i = 0; i < openids.length; i++) {
            const oid = openids[i]
            const res = allGuestStates[i]
            const gs = res.body?.data
            const dbRow = dbMap[oid]
            const clientExp = expectedAck.get(oid) ?? 0
            const clientLocalFinal = expectedFinalLocalCount.get(oid) ?? 0

            if (!dbRow || !res.ok || !gs || !gs.hydrated || gs.result_status !== 'ok') {
                consistency.missing_record_count++
                if (consistency.server_three_way_samples.length < 20) {
                    consistency.server_three_way_samples.push({ type: 'missing_record_or_guest_state', openid: oid, hasDb: !!dbRow, gs: gs ?? res.errorMessage })
                }
                continue
            }

            if (dbRow.score !== clientExp || dbRow.score !== clientLocalFinal) {
                if (dbRow.score !== clientExp) consistency.client_ack_db_mismatch++
                if (dbRow.score !== clientLocalFinal) consistency.client_local_db_mismatch++
                const attempts = finalAttemptTraces.get(oid) || []
                consistency.client_ack_db_traces.push({
                    openid: oid,
                    client_confirmed: clientExp,
                    client_local_final_score: clientLocalFinal,
                    db_score: dbRow.score,
                    guest_score: gs.confirmed_count,
                    db_final_acked: dbRow.final_acked === 1,
                    had_client_timeout: attempts.some((t) => t.timed_out),
                    attempts
                })
            }
            if (gs.confirmed_count !== dbRow.score) {
                consistency.guest_db_score_mismatch++
                if (consistency.server_three_way_samples.length < 20) {
                    consistency.server_three_way_samples.push({ type: 'guest_db_score', openid: oid, guest: gs.confirmed_count, db: dbRow.score })
                }
            }
            if (gs.is_winner !== dbRow.is_winner || gs.winner_rank_no !== dbRow.winner_rank_no) {
                consistency.guest_db_winner_mismatch++
                if (consistency.server_three_way_samples.length < 20) {
                    consistency.server_three_way_samples.push({ type: 'guest_db_winner', openid: oid, guest: { is_winner: gs.is_winner, rank: gs.winner_rank_no }, db: { is_winner: dbRow.is_winner, rank: dbRow.winner_rank_no } })
                }
            }
            if (gs.claim_code !== dbRow.claim_code) {
                consistency.guest_db_claim_code_mismatch++
                if (consistency.server_three_way_samples.length < 20) {
                    consistency.server_three_way_samples.push({ type: 'guest_db_claim_code', openid: oid, guest: gs.claim_code, db: dbRow.claim_code })
                }
            }
            if (gs.final_ack !== (dbRow.final_acked === 1)) {
                consistency.guest_db_final_ack_mismatch++
                if (consistency.server_three_way_samples.length < 20) {
                    consistency.server_three_way_samples.push({ type: 'guest_db_final_ack', openid: oid, guest: gs.final_ack, db: dbRow.final_acked === 1 })
                }
            }
        }

        consistency.server_three_way_mismatches =
            consistency.guest_db_score_mismatch +
            consistency.guest_db_winner_mismatch +
            consistency.guest_db_claim_code_mismatch +
            consistency.guest_db_final_ack_mismatch +
            consistency.screen_db_mismatch +
            consistency.missing_record_count

        const mSum = metrics.summarize()
        const expectedMinReports = computeExpectedMinReports(players, durationSec)
        const avgPerGuest = Number((perGuestReportCounts.reduce((a, b) => a + b, 0) / Math.max(1, players)).toFixed(2))

        return {
            clockMode: 'REAL_SERVER_WALL_CLOCK',
            pacingMode: 'INDEPENDENT_PER_GUEST_VERIFY_AND_ABSOLUTE_1200MS_PM_200MS_REPORTS_WITH_LOCAL_FINAL_SCORE',
            durationSec,
            expectedMinReports,
            perGuestReportStats: {
                min: Math.min(...perGuestReportCounts),
                p50: percentile(perGuestReportCounts, 0.5),
                avg: avgPerGuest,
                max: Math.max(...perGuestReportCounts)
            },
            finalRetryGapStats: {
                retry1MinMs: retry1Gaps.length ? Math.min(...retry1Gaps) : null,
                retry1P50Ms: retry1Gaps.length ? percentile(retry1Gaps, 0.5) : null,
                retry2MinMs: retry2Gaps.length ? Math.min(...retry2Gaps) : null,
                retry2P50Ms: retry2Gaps.length ? percentile(retry2Gaps, 0.5) : null
            },
            orderProbeActualMode: actualOrderProbeMode,
            orderProbeBaselineP95Ms: report.orderProbeBaselineP95Ms,
            players,
            maxHotSql: mSum.maxHotSql,
            missingSqlHeaderCount: mSum.missingSqlHeaderCount,
            totalRequests: mSum.totalRequests,
            httpFailureCount: mSum.httpFailureCount,
            httpFailureRatePct: mSum.httpFailureRatePct,
            networkTimeoutCount: mSum.networkTimeoutCount,
            networkTimeoutRatePct: mSum.networkTimeoutRatePct,
            finalTimeoutRatePct: mSum.finalTimeoutRatePct,
            businessRejectCount: mSum.businessRejectCount,
            businessRejectRatePct: mSum.businessRejectRatePct,
            combinedErrorRatePct: mSum.combinedErrorRatePct,
            reportP95Ms: mSum.endpoints.report?.p95Ms ?? 0,
            guestConfirmP95Ms: mSum.endpoints.guestState_confirm?.p95Ms ?? 0,
            finalP95Ms: mSum.endpoints.final?.p95Ms ?? 0,
            screenP95Ms: mSum.endpoints.screenState?.p95Ms ?? 0,
            orderProbeP95Ms: mSum.endpoints.orderProbe?.p95Ms ?? 0,
            firstAttemptFinalAckRatePct: Number(((firstAttemptFinalAckCount / players) * 100).toFixed(2)),
            finalAckRatePct: Number(((finalAckCount / players) * 100).toFixed(2)),
            firstAttemptNotSentCount,
            overlappedRetriesIssued,
            settleHttpMs: Number(settleRes.ms.toFixed(2)),
            mysqlTxMs: settleRes.txMs,
            endToQueryableMs,
            dbRecordCount,
            fullMemberChecked: players,
            consistency,
            endpoints: mSum.endpoints,
            errorSamples: mSum.errorSamples,
            openids,
            dbMap
        }
    }

    const isFull = profile === 'full30s'
    const bRounds = isFull ? 10 : 1
    const cRounds = isFull ? 5 : 1
    const raceDurationSec = isFull ? 30 : 5

    // Suite B: 200 人比赛
    const bResults = []
    for (let r = 0; r < bRounds; r++) {
        const res = await runRealWallClockRace({
            configId: 80, roundId: 801 + r, players: 200, waveConcurrency: 32, durationSec: raceDurationSec
        })
        bResults.push({ ...res, openids: undefined, dbMap: undefined })
    }
    report.suites.B_real_clock_200 = bRounds === 1 ? bResults[0] : { rounds: bResults.length, results: bResults }

    // Suite C: 500 人比赛
    const cResults = []
    let lastC500Full = null
    for (let r = 0; r < cRounds; r++) {
        const res = await runRealWallClockRace({
            configId: 81, roundId: 811 + r, players: 500, waveConcurrency: 48, durationSec: isFull ? 30 : 6
        })
        lastC500Full = res
        cResults.push({ ...res, openids: undefined, dbMap: undefined })
    }
    report.suites.C_real_clock_500 = cRounds === 1 ? cResults[0] : { rounds: cResults.length, results: cResults }

    // Suite C2: 500 人全房缓存失效 SingleFlight 重建
    await httpCall('POST', '/phase0/faultInject', { config_id: 81, action: 'wipe_room' })
    const sf500 = await Promise.all(
        lastC500Full.openids.map(() => httpCall('POST', '/phase0/hydrate', { config_id: 81 }))
    )
    const sfHttpErrors = sf500.filter((x) => !x.ok).length
    const sfMissingSqlHeaders = sf500.filter((x) => !x.sqlHeaderPresent).length
    const sfRebuiltTasks = sf500.filter((x) => x.body?.data?.rebuilt === true).length
    const sfHydratedOk = sf500.filter((x) => x.body?.data?.hydrated === true).length
    const sfSqlCounts = sf500.map((x) => x.sqlCount)
    const sfZeroSqlRequests = sfSqlCounts.filter((c) => c === 0).length
    const sfMaxSqlSingleTask = Math.max(...sfSqlCounts)
    const postSfGuests = await runPool(lastC500Full.openids, 48, (oid) =>
        httpCall('GET', `/phase0/guestState?config_id=81&openid=${oid}`)
    )
    let postSfMismatch = 0
    for (let i = 0; i < lastC500Full.openids.length; i++) {
        const oid = lastC500Full.openids[i]
        const gs = postSfGuests[i].body?.data
        const dbRow = lastC500Full.dbMap[oid]
        if (!postSfGuests[i].ok || !gs?.hydrated || gs.result_status !== 'ok' || gs.confirmed_count !== dbRow.score || gs.is_winner !== dbRow.is_winner || gs.claim_code !== dbRow.claim_code) {
            postSfMismatch++
        }
    }
    report.suites.C2_full_500_room_wipe_singleflight = {
        totalRecordsInDb: 500,
        concurrentHydrateRequests: 500,
        httpErrorCount: sfHttpErrors,
        missingSqlHeaderCount: sfMissingSqlHeaders,
        rebuiltTaskCount: sfRebuiltTasks,
        hydratedOkCount: sfHydratedOk,
        zeroSqlCacheHitRequests: sfZeroSqlRequests,
        maxSqlInRebuildTask: sfMaxSqlSingleTask,
        postRebuild500GuestMismatches: postSfMismatch
    }

    // Suite D1: 双场并行（2×250）
    const [par250A, par250B] = await Promise.all([
        runRealWallClockRace({ configId: 82, roundId: 821, players: 250, waveConcurrency: 24, durationSec: isFull ? 30 : 5 }),
        runRealWallClockRace({ configId: 83, roundId: 831, players: 250, waveConcurrency: 24, durationSec: isFull ? 30 : 5 })
    ])
    report.suites.D1_parallel_2x250 = {
        roomA: { ...par250A, openids: undefined, dbMap: undefined },
        roomB: { ...par250B, openids: undefined, dbMap: undefined }
    }

    // Suite D2: 容量探底（2×500）
    const [par500A, par500B] = await Promise.all([
        runRealWallClockRace({ configId: 84, roundId: 841, players: 500, waveConcurrency: 24, durationSec: isFull ? 30 : 6 }),
        runRealWallClockRace({ configId: 85, roundId: 851, players: 500, waveConcurrency: 24, durationSec: isFull ? 30 : 6 })
    ])
    report.suites.D2_parallel_2x500_probe = {
        roomA: { ...par500A, openids: undefined, dbMap: undefined },
        roomB: { ...par500B, openids: undefined, dbMap: undefined }
    }

    // full30s 完整 12 组集中入场矩阵并纳入自动门禁
    if (isFull) {
        const joinMatrix = []
        const joinConfigs = [
            { name: 'quick_join_10s', mode: 'quick_join', windowSec: 10, bulkhead: 12, delayMs: 0, expectedModeration: 'skipped_quick_join' },
            { name: 'bulkhead_6_slow1500_10s', mode: 'profile_first', windowSec: 10, bulkhead: 6, delayMs: 1500, expectedModeration: 'degraded' },
            { name: 'bulkhead_8_slow1500_10s', mode: 'profile_first', windowSec: 10, bulkhead: 8, delayMs: 1500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_normal50_10s', mode: 'profile_first', windowSec: 10, bulkhead: 12, delayMs: 50, expectedModeration: 'passed' },
            { name: 'bulkhead_12_slow1500_10s', mode: 'profile_first', windowSec: 10, bulkhead: 12, delayMs: 1500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_timeout2500_10s', mode: 'profile_first', windowSec: 10, bulkhead: 12, delayMs: 2500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_normal50_30s', mode: 'profile_first', windowSec: 30, bulkhead: 12, delayMs: 50, expectedModeration: 'passed' },
            { name: 'bulkhead_12_slow1500_30s', mode: 'profile_first', windowSec: 30, bulkhead: 12, delayMs: 1500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_timeout2500_30s', mode: 'profile_first', windowSec: 30, bulkhead: 12, delayMs: 2500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_normal50_60s', mode: 'profile_first', windowSec: 60, bulkhead: 12, delayMs: 50, expectedModeration: 'passed' },
            { name: 'bulkhead_12_slow1500_60s', mode: 'profile_first', windowSec: 60, bulkhead: 12, delayMs: 1500, expectedModeration: 'degraded' },
            { name: 'bulkhead_12_timeout2500_60s', mode: 'profile_first', windowSec: 60, bulkhead: 12, delayMs: 2500, expectedModeration: 'degraded' }
        ]
        for (let idx = 0; idx < joinConfigs.length; idx++) {
            const jc = joinConfigs[idx]
            const cfgId = 900 + idx
            const rId = 9001 + idx
            await httpCall('POST', '/phase0/seedRound', { id: rId, config_id: cfgId, duration_sec: 15, winner_limit: 6, prize_name: '入场压测' })
            mockWechatDelayMs = jc.delayMs
            mockWechatMode = 'pass'
            const jm = createMetricsTracker()
            let degradedCnt = 0
            let passedCnt = 0
            let riskyCnt = 0
            let skippedCnt = 0
            let missingModerationCnt = 0
            let rowProbeMode = report.orderProbeActualMode
            const totalUsers = 500
            const intervalMs = (jc.windowSec * 1000) / totalUsers
            const tasks = []
            const tStart = performance.now()
            for (let u = 1; u <= totalUsers; u++) {
                const due = tStart + (u - 1) * intervalMs
                const wait = due - performance.now()
                if (wait > 1) await sleep(wait)
                tasks.push(
                    jm.call('join', 'POST', '/phase0/join', {
                        config_id: cfgId, round_id: rId, openid: `burst_${cfgId}_${u}`, seq_no: u, nickname: `宾客${u}`,
                        join_mode: jc.mode, bulkhead_limit: jc.bulkhead, audit_timeout_ms: 600,
                        mock_wechat_base: jc.mode === 'quick_join' ? '' : mockWechatBase
                    }, 5000, { isBizOk: (b) => b?.code === 1 && b?.data?.joined === true }).then((r) => {
                        const st = r.body?.data?.moderation?.check_status
                        if (st === 'degraded') degradedCnt++
                        else if (st === 'passed') passedCnt++
                        else if (st === 'risky') riskyCnt++
                        else if (st === 'skipped_quick_join') skippedCnt++
                        else missingModerationCnt++
                    })
                )
                if (u % 50 === 0) {
                    tasks.push(
                        jm.call('orderProbe', 'GET', '/phase0/orderProbe', null, 5000, { isBizOk: (b) => b?.code === 1 }).then((r) => {
                            if (r.ok && r.body?.data?.mode) rowProbeMode = r.body.data.mode
                        })
                    )
                }
            }
            await Promise.all(tasks)
            const s = jm.summarize()
            joinMatrix.push({
                name: jc.name,
                totalUsers,
                degradedCount: degradedCnt,
                degradedRatePct: Number(((degradedCnt / totalUsers) * 100).toFixed(2)),
                passedCount: passedCnt,
                riskyCount: riskyCnt,
                skippedCount: skippedCnt,
                missingModerationCount: missingModerationCnt,
                joinP95Ms: s.endpoints.join?.p95Ms ?? 0,
                orderProbeP95Ms: s.endpoints.orderProbe?.p95Ms ?? 0,
                orderProbeActualMode: rowProbeMode,
                httpFailureRatePct: s.httpFailureRatePct,
                networkTimeoutRatePct: s.networkTimeoutRatePct,
                businessRejectRatePct: s.businessRejectRatePct
            })
        }
        report.suites.E_full30s_burst_join_matrix = joinMatrix
        report.gateFailures.push(
            ...evaluateBurstJoinMatrixGate(joinMatrix, report.orderProbeBaselineP95Ms, { requireRealOrderProbe })
        )
    }

    // 严格门禁评估
    const gateOpts = { requireRealOrderProbe }
    bResults.forEach((s, idx) => report.gateFailures.push(...evaluateNormalCapacityGate(`B_real_clock_200#${idx + 1}`, s, gateOpts)))
    cResults.forEach((s, idx) => report.gateFailures.push(...evaluateNormalCapacityGate(`C_real_clock_500#${idx + 1}`, s, gateOpts)))
    report.gateFailures.push(...evaluateNormalCapacityGate('D1_parallel_2x250.roomA', par250A, gateOpts))
    report.gateFailures.push(...evaluateNormalCapacityGate('D1_parallel_2x250.roomB', par250B, gateOpts))
    report.gateFailures.push(...evaluateSingleFlightGate(report.suites.C2_full_500_room_wipe_singleflight))

    for (const [label, s] of [
        ['D2_probe.roomA', par500A],
        ['D2_probe.roomB', par500B]
    ]) {
        if (s.missingSqlHeaderCount !== 0) report.gateFailures.push(`${label}: missingSqlHeaderCount=${s.missingSqlHeaderCount} (expected 0)`)
        if (s.maxHotSql !== 0) report.gateFailures.push(`${label}: maxHotSql=${s.maxHotSql} (expected 0)`)
        if (s.consistency.server_three_way_mismatches !== 0) {
            report.gateFailures.push(`${label}: server_three_way_mismatches=${s.consistency.server_three_way_mismatches} (expected 0)`)
        }
    }

    report.finishedAt = new Date().toISOString()
    const rawJson = JSON.stringify(report, null, 2)
    if (outJsonPath) {
        fs.mkdirSync(path.dirname(path.resolve(outJsonPath)), { recursive: true })
        fs.writeFileSync(outJsonPath, rawJson, 'utf8')
    }

    const stdoutReport = JSON.parse(rawJson)
    for (const key of ['D2_parallel_2x500_probe']) {
        for (const rk of ['roomA', 'roomB']) {
            const c = stdoutReport.suites[key]?.[rk]?.consistency
            if (c && Array.isArray(c.client_ack_db_traces) && c.client_ack_db_traces.length > 5) {
                c.client_ack_db_traces_total_in_raw_json = c.client_ack_db_traces.length
                c.client_ack_db_traces = c.client_ack_db_traces.slice(0, 5)
            }
        }
    }
    console.log(JSON.stringify(stdoutReport, null, 2))

    if (report.gateFailures.length > 0) {
        console.error('GATE_FAILURES:', JSON.stringify(report.gateFailures, null, 2))
        process.exitCode = 2
    }
} finally {
    mockWechatServer.close()
}
