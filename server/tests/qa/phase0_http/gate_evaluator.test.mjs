import assert from 'node:assert/strict'
import test from 'node:test'
import {
    computeExpectedMinReports,
    evaluateBurstJoinMatrixGate,
    evaluateNormalCapacityGate,
    evaluateSingleFlightGate
} from './gate_evaluator.mjs'

function makeHealthySample(overrides = {}) {
    return {
        players: 200,
        durationSec: 30,
        maxHotSql: 0,
        missingSqlHeaderCount: 0,
        combinedErrorRatePct: 0,
        httpFailureRatePct: 0,
        networkTimeoutRatePct: 0,
        finalTimeoutRatePct: 0,
        businessRejectRatePct: 0,
        finalAckRatePct: 100,
        firstAttemptNotSentCount: 0,
        endToQueryableMs: 2650,
        orderProbeBaselineP95Ms: 80,
        orderProbeActualMode: 'staging_real_endpoint',
        consistency: {
            server_three_way_mismatches: 0,
            client_ack_db_mismatch: 0,
            client_local_db_mismatch: 0
        },
        endpoints: {
            report: { count: 4800, p95Ms: 110, httpFailures: 0, timeouts: 0, businessRejects: 0 },
            guestState_mid: { count: 200, p95Ms: 95, httpFailures: 0, timeouts: 0, businessRejects: 0 },
            guestState_confirm: { count: 200, p95Ms: 105, httpFailures: 0, timeouts: 0, businessRejects: 0 },
            guestState_final: { count: 200, p95Ms: 90, httpFailures: 0, timeouts: 0, businessRejects: 0 },
            screenState: { count: 60, p95Ms: 40, httpFailures: 0, timeouts: 0, businessRejects: 0 },
            orderProbe: { count: 70, p95Ms: 120, httpFailures: 0, timeouts: 0, businessRejects: 0 }
        },
        ...overrides
    }
}

test('1. 正常达标样本（200人×30s×4800上报、全部热接口≤150ms、订单探针正常）通过门禁', () => {
    const failures = evaluateNormalCapacityGate('healthy', makeHealthySample(), { requireRealOrderProbe: true })
    assert.deepEqual(failures, [])
})

test('2. v5 审计反例 A：200人×30s 仅 3,200 次上报必须被严格拦截（下限 >= 4,179）', () => {
    assert.ok(computeExpectedMinReports(200, 30) >= 4100)
    const sample = makeHealthySample({
        endpoints: {
            ...makeHealthySample().endpoints,
            report: { count: 3200, p95Ms: 110, httpFailures: 0, timeouts: 0, businessRejects: 0 }
        }
    })
    const failures = evaluateNormalCapacityGate('low_volume', sample)
    assert.ok(failures.some((f) => f.includes('actualReportCount=3200')), `got: ${failures}`)
})

test('3. v5 审计反例 B：开赛确认 200 次中 1 次超时（单接口错误率 0.5% ≥ 0.1%）必须拦截', () => {
    const sample = makeHealthySample({
        combinedErrorRatePct: 0.018,
        endpoints: {
            ...makeHealthySample().endpoints,
            guestState_confirm: { count: 200, p95Ms: 105, httpFailures: 0, timeouts: 1, businessRejects: 0 }
        }
    })
    const failures = evaluateNormalCapacityGate('confirm_err', sample)
    assert.ok(failures.some((f) => f.includes('guestState_confirm.errorRatePct=0.5%')), `got: ${failures}`)
})

test('4. v5 审计反例 C：订单探针 P95=3500ms 必须被拦截', () => {
    const sample = makeHealthySample({
        endpoints: {
            ...makeHealthySample().endpoints,
            orderProbe: { count: 70, p95Ms: 3500, httpFailures: 0, timeouts: 0, businessRejects: 0 }
        }
    })
    const failures = evaluateNormalCapacityGate('order_degraded', sample)
    assert.ok(failures.some((f) => f.includes('orderProbe.p95Ms=3500ms')), `got: ${failures}`)
})

test('5. full30s 要求真实预发探针时，PHP 返回 isolated_synthetic_tx 必须被拒绝（禁止静默回退）', () => {
    const sample = makeHealthySample({ orderProbeActualMode: 'isolated_synthetic_tx' })
    const failures = evaluateNormalCapacityGate('fake_probe', sample, { requireRealOrderProbe: true })
    assert.ok(failures.some((f) => f.includes('orderProbeActualMode=isolated_synthetic_tx')))
})

test('6. 缺失 x-sql-count 响应头 & SingleFlight 非 499 次 0 SQL 均严格拦截', () => {
    const f1 = evaluateNormalCapacityGate('missing_sql_hdr', makeHealthySample({ missingSqlHeaderCount: 2 }))
    assert.ok(f1.some((f) => f.includes('missingSqlHeaderCount=2')))

    const f2 = evaluateSingleFlightGate({
        concurrentHydrateRequests: 500,
        httpErrorCount: 0,
        missingSqlHeaderCount: 0,
        rebuiltTaskCount: 1,
        hydratedOkCount: 500,
        zeroSqlCacheHitRequests: 495,
        postRebuild500GuestMismatches: 0
    })
    assert.ok(f2.some((f) => f.includes('zeroSqlCacheHitRequests=495')))
})

test('7. 12 组集中入场矩阵门禁校验（缺组、超时或订单退化均拦截）', () => {
    const fShort = evaluateBurstJoinMatrixGate([{ name: 'only_one' }], 80)
    assert.ok(fShort.some((f) => f.includes('expected exactly 12')))

    const rows = Array.from({ length: 12 }, (_, i) => ({
        name: [
            'quick_join_10s',
            'bulkhead_6_slow1500_10s',
            'bulkhead_8_slow1500_10s',
            'bulkhead_12_normal50_10s',
            'bulkhead_12_slow1500_10s',
            'bulkhead_12_timeout2500_10s',
            'bulkhead_12_normal50_30s',
            'bulkhead_12_slow1500_30s',
            'bulkhead_12_timeout2500_30s',
            'bulkhead_12_normal50_60s',
            'bulkhead_12_slow1500_60s',
            'bulkhead_12_timeout2500_60s'
        ][i],
        totalUsers: 500,
        httpFailureRatePct: 0,
        networkTimeoutRatePct: i === 5 ? 0.4 : 0,
        businessRejectRatePct: 0,
        joinP95Ms: 420,
        orderProbeP95Ms: 180,
        passedCount: [3, 6, 9].includes(i) ? 500 : 0,
        degradedCount: [1, 2, 4, 5, 7, 8, 10, 11].includes(i) ? 500 : 0,
        riskyCount: 0,
        skippedCount: i === 0 ? 500 : 0,
        orderProbeActualMode: 'staging_real_endpoint'
    }))
    const fMatrix = evaluateBurstJoinMatrixGate(rows, 80, { requireRealOrderProbe: true })
    assert.ok(fMatrix.some((f) => f.includes('bulkhead_12_timeout2500_10s') && f.includes('networkTimeoutRatePct=0.4%')))
})

test('8. 2500ms 审核超时却报告全部通过时，集中入场门禁必须失败', () => {
    const names = [
        'quick_join_10s',
        'bulkhead_6_slow1500_10s',
        'bulkhead_8_slow1500_10s',
        'bulkhead_12_normal50_10s',
        'bulkhead_12_slow1500_10s',
        'bulkhead_12_timeout2500_10s',
        'bulkhead_12_normal50_30s',
        'bulkhead_12_slow1500_30s',
        'bulkhead_12_timeout2500_30s',
        'bulkhead_12_normal50_60s',
        'bulkhead_12_slow1500_60s',
        'bulkhead_12_timeout2500_60s'
    ]
    const rows = names.map((name) => ({
        name,
        totalUsers: 500,
        passedCount: 500,
        degradedCount: 0,
        riskyCount: 0,
        skippedCount: 0,
        httpFailureRatePct: 0,
        networkTimeoutRatePct: 0,
        businessRejectRatePct: 0,
        joinP95Ms: 50,
        orderProbeP95Ms: 50,
        orderProbeActualMode: 'staging_real_endpoint'
    }))
    const failures = evaluateBurstJoinMatrixGate(rows, 80, { requireRealOrderProbe: true })
    assert.ok(failures.some((f) => f.includes('bulkhead_12_timeout2500_10s') && f.includes('expected degraded fallback')))
})
