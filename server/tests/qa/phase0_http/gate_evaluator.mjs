/**
 * Phase 0 压测门禁独立评估器（v6：彻底封堵负载不足、单接口超标、订单探针退化与模拟回退误判）。
 *
 * 严格卡控：
 * 1. 0 SQL 响应头缺失必须失败；
 * 2. 全部 5 个高频热接口（report / guestState_mid / guestState_confirm / guestState_final / screenState）
 *    同时校验 P95 <= 150ms 且各接口独立错误率（http + timeout + biz）均 < 0.1%；
 * 3. 实际 report 总量下限（按 1.2s 均值、有效窗口 durationSec-0.5s 的 85% 计算：200人×30s 需 >= 4,179 次）；
 * 4. 订单/支付探针：错误率 < 0.1%、P95 <= max(300ms, 空载基线 × 3)；正式容量验收（requireRealOrderProbe=true）
 *    严格要求 PHP 实际响应 mode === 'staging_real_endpoint'，禁止静默回退模拟探针；
 * 5. SingleFlight 500 路全房重建：1 次重建任务 + 499 次严格 0 SQL + 500 人 0 误差；
 * 6. 12 组集中入场矩阵全部纳入自动门禁判断。
 */

export function computeExpectedMinReports(players, durationSec) {
    const activeSec = Math.max(1, durationSec - 0.5)
    return Math.floor(players * (activeSec / 1.2) * 0.85)
}

export function evaluateNormalCapacityGate(label, s, opts = {}) {
    const { requireRealOrderProbe = false } = opts
    const failures = []

    if ((s.missingSqlHeaderCount ?? 1) !== 0) {
        failures.push(`${label}: missingSqlHeaderCount=${s.missingSqlHeaderCount} (expected 0)`)
    }
    if (s.maxHotSql !== 0) {
        failures.push(`${label}: maxHotSql=${s.maxHotSql} (expected 0)`)
    }
    if (s.combinedErrorRatePct >= 0.1) {
        failures.push(`${label}: combinedErrorRatePct=${s.combinedErrorRatePct}% (http=${s.httpFailureRatePct}%, timeout=${s.networkTimeoutRatePct}%, finalTimeout=${s.finalTimeoutRatePct}%, biz=${s.businessRejectRatePct}%, expected <0.1%)`)
    }
    if (s.finalAckRatePct < 100) {
        failures.push(`${label}: finalAckRatePct=${s.finalAckRatePct}% (expected 100%)`)
    }
    if (s.firstAttemptNotSentCount !== 0) {
        failures.push(`${label}: firstAttemptNotSentCount=${s.firstAttemptNotSentCount} (expected 0)`)
    }
    if ((s.consistency?.server_three_way_mismatches ?? 1) !== 0) {
        failures.push(`${label}: server_three_way_mismatches=${s.consistency?.server_three_way_mismatches} (expected 0)`)
    }
    if ((s.consistency?.client_ack_db_mismatch ?? 1) !== 0) {
        failures.push(`${label}: client_ack_db_mismatch=${s.consistency?.client_ack_db_mismatch} (expected 0)`)
    }
    if ((s.consistency?.client_local_db_mismatch ?? 1) !== 0) {
        failures.push(`${label}: client_local_db_mismatch=${s.consistency?.client_local_db_mismatch} (expected 0)`)
    }
    if (s.endToQueryableMs > 3500) {
        failures.push(`${label}: endToQueryableMs=${s.endToQueryableMs}ms (expected <=3500ms)`)
    }

    // 实际 report 总量严格下限（200人×30s 要求 >= 4,179 次，杜绝 3,200/5,000 漏判）
    const expectedMinReports = s.expectedMinReports ?? computeExpectedMinReports(s.players, s.durationSec)
    const actualReports = s.endpoints?.report?.count ?? 0
    if (actualReports < expectedMinReports) {
        failures.push(`${label}: actualReportCount=${actualReports} < expectedMinReports=${expectedMinReports} (durationSec=${s.durationSec}, players=${s.players})`)
    }

    // 全部 5 个高频热接口分别强制校验 P95 <= 150ms 且单接口错误率 < 0.1%
    const hotEps = ['report', 'guestState_mid', 'guestState_confirm', 'guestState_final', 'screenState']
    for (const epName of hotEps) {
        const ep = s.endpoints?.[epName]
        if (!ep || ep.count <= 0) {
            failures.push(`${label}: endpoint ${epName} missing or 0 calls`)
            continue
        }
        if (ep.p95Ms > 150) {
            failures.push(`${label}: ${epName}.p95Ms=${ep.p95Ms}ms (expected <=150ms)`)
        }
        const epErrors = (ep.httpFailures ?? 0) + (ep.timeouts ?? 0) + (ep.businessRejects ?? 0)
        const epErrRatePct = Number(((epErrors / ep.count) * 100).toFixed(4))
        if (epErrRatePct >= 0.1) {
            failures.push(`${label}: ${epName}.errorRatePct=${epErrRatePct}% (${epErrors}/${ep.count}, expected <0.1%)`)
        }
    }

    // 订单/支付业务探针门禁（校验业务成功率、空载基线退化比例及真实探针运行模式）
    const op = s.endpoints?.orderProbe
    if (!op || op.count <= 0) {
        failures.push(`${label}: endpoint orderProbe missing or 0 calls`)
    } else {
        const opErrors = (op.httpFailures ?? 0) + (op.timeouts ?? 0) + (op.businessRejects ?? 0)
        const opErrRatePct = Number(((opErrors / op.count) * 100).toFixed(4))
        if (opErrRatePct >= 0.1) {
            failures.push(`${label}: orderProbe.errorRatePct=${opErrRatePct}% (${opErrors}/${op.count}, expected <0.1%)`)
        }
        const baselineP95 = Number(s.orderProbeBaselineP95Ms ?? 100)
        const maxAllowedOrderP95 = Math.max(300, Number((baselineP95 * 3).toFixed(2)))
        if (op.p95Ms > maxAllowedOrderP95) {
            failures.push(`${label}: orderProbe.p95Ms=${op.p95Ms}ms > maxAllowed=${maxAllowedOrderP95}ms (baseline=${baselineP95}ms)`)
        }
    }

    if (requireRealOrderProbe && s.orderProbeActualMode !== 'staging_real_endpoint') {
        failures.push(`${label}: orderProbeActualMode=${s.orderProbeActualMode || 'unknown'} (expected staging_real_endpoint; fallback forbidden in full30s)`)
    }

    return failures
}

export function evaluateSingleFlightGate(sf) {
    const failures = []
    const total = sf.concurrentHydrateRequests ?? 500
    if ((sf.httpErrorCount ?? 1) !== 0) {
        failures.push(`C2_singleflight: httpErrorCount=${sf.httpErrorCount} (expected 0)`)
    }
    if ((sf.missingSqlHeaderCount ?? 1) !== 0) {
        failures.push(`C2_singleflight: missingSqlHeaderCount=${sf.missingSqlHeaderCount} (expected 0)`)
    }
    if (sf.rebuiltTaskCount !== 1) {
        failures.push(`C2_singleflight: rebuiltTaskCount=${sf.rebuiltTaskCount} (expected 1)`)
    }
    if (sf.hydratedOkCount !== total) {
        failures.push(`C2_singleflight: hydratedOkCount=${sf.hydratedOkCount} (expected ${total})`)
    }
    if (sf.zeroSqlCacheHitRequests !== total - 1) {
        failures.push(`C2_singleflight: zeroSqlCacheHitRequests=${sf.zeroSqlCacheHitRequests} (expected ${total - 1})`)
    }
    if (sf.postRebuild500GuestMismatches !== 0) {
        failures.push(`C2_singleflight: postRebuild500GuestMismatches=${sf.postRebuild500GuestMismatches} (expected 0)`)
    }
    return failures
}

export function evaluateBurstJoinMatrixGate(rows, baselineOrderP95Ms = 100, opts = {}) {
    const { requireRealOrderProbe = false } = opts
    const failures = []
    const expectedNames = [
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
    if (!Array.isArray(rows) || rows.length !== expectedNames.length) {
        failures.push(`E_burst_join_matrix: rows=${rows?.length ?? 0} (expected exactly ${expectedNames.length})`)
        return failures
    }
    const actualNames = rows.map((r) => r?.name)
    if (new Set(actualNames).size !== expectedNames.length || expectedNames.some((name) => !actualNames.includes(name))) {
        failures.push('E_burst_join_matrix: scenario names do not match the complete 12-case matrix')
    }
    const maxAllowedOrderP95 = Math.max(300, Number((baselineOrderP95Ms * 3).toFixed(2)))
    for (const r of rows) {
        const expectedModeration = r.name === 'quick_join_10s'
            ? 'skipped_quick_join'
            : r.name.includes('normal50')
                ? 'passed'
                : 'degraded'
        if ((r.httpFailureRatePct ?? 1) > 0) {
            failures.push(`E_burst_join[${r.name}]: httpFailureRatePct=${r.httpFailureRatePct}% (expected 0%)`)
        }
        if ((r.networkTimeoutRatePct ?? 1) >= 0.1) {
            failures.push(`E_burst_join[${r.name}]: networkTimeoutRatePct=${r.networkTimeoutRatePct}% (expected <0.1%)`)
        }
        if ((r.businessRejectRatePct ?? 0) >= 0.1) {
            failures.push(`E_burst_join[${r.name}]: businessRejectRatePct=${r.businessRejectRatePct}% (expected <0.1%)`)
        }
        if ((r.joinP95Ms ?? 9999) > 1200) {
            failures.push(`E_burst_join[${r.name}]: joinP95Ms=${r.joinP95Ms}ms (expected <=1200ms)`)
        }
        if ((r.orderProbeP95Ms ?? 9999) > maxAllowedOrderP95) {
            failures.push(`E_burst_join[${r.name}]: orderProbeP95Ms=${r.orderProbeP95Ms}ms > maxAllowed=${maxAllowedOrderP95}ms`)
        }
        if (r.name === 'quick_join_10s' && (r.degradedCount ?? 0) !== 0) {
            failures.push(`E_burst_join[quick_join_10s]: degradedCount=${r.degradedCount} (expected 0)`)
        }
        const moderationCount = (r.passedCount ?? 0)
            + (r.degradedCount ?? 0)
            + (r.riskyCount ?? 0)
            + (r.skippedCount ?? 0)
        if (moderationCount !== (r.totalUsers ?? 0)) {
            failures.push(`E_burst_join[${r.name}]: moderationCount=${moderationCount} (expected totalUsers=${r.totalUsers})`)
        }
        if (expectedModeration === 'passed' && ((r.passedCount ?? 0) !== r.totalUsers || (r.degradedCount ?? 0) !== 0 || (r.riskyCount ?? 0) !== 0 || (r.skippedCount ?? 0) !== 0)) {
            failures.push(`E_burst_join[${r.name}]: moderation result counts do not match expected passed`)
        }
        if (expectedModeration === 'degraded' && ((r.degradedCount ?? 0) !== r.totalUsers || (r.passedCount ?? 0) !== 0 || (r.riskyCount ?? 0) !== 0 || (r.skippedCount ?? 0) !== 0)) {
            failures.push(`E_burst_join[${r.name}]: moderation result counts do not match expected degraded fallback`)
        }
        if (expectedModeration === 'skipped_quick_join' && ((r.skippedCount ?? 0) !== r.totalUsers || (r.passedCount ?? 0) !== 0 || (r.degradedCount ?? 0) !== 0 || (r.riskyCount ?? 0) !== 0)) {
            failures.push(`E_burst_join[${r.name}]: moderation result counts do not match expected quick-join skip`)
        }
        if (requireRealOrderProbe && r.orderProbeActualMode !== 'staging_real_endpoint') {
            failures.push(`E_burst_join[${r.name}]: orderProbeActualMode=${r.orderProbeActualMode} (expected staging_real_endpoint)`)
        }
    }
    return failures
}
