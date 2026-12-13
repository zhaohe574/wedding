import test from 'node:test'
import assert from 'node:assert/strict'

import {
    createBookingPreviewRunner,
    shouldFallbackToLegacyPreview
} from '../src/packages/pkg-catalog/pages/booking/booking-preview-guard.ts'

/** 可控 Promise：让测试精确编排「谁先返回」 */
function deferred() {
    let resolve
    let reject
    const promise = new Promise((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

/** 模拟页面状态：quote / quoteHash / quoteState */
function createHarness() {
    const state = { quote: null, quoteHash: '', quoteState: 'idle' }
    const calls = { v2: [], legacy: [], failed: [], applied: [] }

    const runner = createBookingPreviewRunner({
        previewV2: (params) => {
            calls.v2.push(params)
            return Promise.reject(new Error('未设置 previewV2'))
        },
        previewLegacy: (params) => {
            calls.legacy.push(params)
            return Promise.reject(new Error('未设置 previewLegacy'))
        },
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => {
            calls.applied.push(meta)
            state.quote = res
            state.quoteHash = String(res?.quote_hash || '')
            state.quoteState = state.quoteHash ? 'ready' : 'failed'
        },
        onFailed: (err, meta) => {
            calls.failed.push({ err, meta })
            state.quote = null
            state.quoteHash = ''
            state.quoteState = 'failed'
        },
        onInvalidate: () => {
            state.quote = null
            state.quoteHash = ''
            state.quoteState = 'idle'
        }
    })

    return { state, calls, runner }
}

test('经典竞态：A 发出 → 切 B → B 先返回 → A 晚返回，A 被丢弃不覆盖 B', async () => {
    const { state, calls } = createHarness()
    const gateA = deferred()
    const gateB = deferred()

    const race = createBookingPreviewRunner({
        previewV2: (params) => (params.package_id === 1 ? gateA.promise : gateB.promise),
        previewLegacy: () => {
            calls.legacy.push('legacy')
            return Promise.reject(new Error('不应降级'))
        },
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => {
            calls.applied.push(meta)
            state.quote = res
            state.quoteHash = String(res?.quote_hash || '')
            state.quoteState = 'ready'
        },
        onFailed: (err, meta) => calls.failed.push({ err, meta }),
        onInvalidate: () => {
            state.quote = null
            state.quoteHash = ''
            state.quoteState = 'idle'
        }
    })

    const runA = race.run({ package_id: 1 })
    const runB = race.run({ package_id: 2 })

    gateB.resolve({ quote: { total_amount: 200 }, quote_hash: 'hash-B' })
    const resB = await runB
    assert.equal(resB.applied, true)
    assert.equal(resB.stale, false)
    assert.equal(state.quoteHash, 'hash-B')
    assert.equal(state.quoteState, 'ready')

    gateA.resolve({ quote: { total_amount: 100 }, quote_hash: 'hash-A' })
    const resA = await runA
    assert.equal(resA.applied, false)
    assert.equal(resA.stale, true)
    assert.equal(resA.seq, 1)

    // A 的晚到结果绝不覆盖 B
    assert.equal(state.quoteHash, 'hash-B')
    assert.equal(state.quote.quote.total_amount, 200)
    assert.equal(state.quoteState, 'ready')
    assert.deepEqual(
        calls.applied.map((m) => m.seq),
        [2]
    )
    assert.equal(calls.legacy.length, 0)
})

test('过期请求失败不破坏新报价：A 晚到抛 404 也不降级、不调 onFailed', async () => {
    const { state, calls } = createHarness()
    const gateA = deferred()
    const gateB = deferred()
    let legacyCalls = 0

    const runner = createBookingPreviewRunner({
        previewV2: (params) => (params.package_id === 1 ? gateA.promise : gateB.promise),
        previewLegacy: () => {
            legacyCalls += 1
            return Promise.resolve({ quote_hash: 'legacy' })
        },
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => {
            calls.applied.push(meta)
            state.quote = res
            state.quoteHash = String(res?.quote_hash || '')
            state.quoteState = 'ready'
        },
        onFailed: (err, meta) => {
            calls.failed.push({ err, meta })
            state.quote = null
            state.quoteHash = ''
            state.quoteState = 'failed'
        }
    })

    const runA = runner.run({ package_id: 1 })
    const runB = runner.run({ package_id: 2 })

    gateB.resolve({ quote: { total_amount: 200 }, quote_hash: 'hash-B' })
    await runB
    assert.equal(state.quoteState, 'ready')
    assert.equal(state.quoteHash, 'hash-B')

    gateA.reject({ statusCode: 404, message: 'not found' })
    const resA = await runA

    assert.equal(resA.applied, false)
    assert.equal(resA.stale, true)
    assert.equal(resA.usedLegacy, false)
    assert.equal(legacyCalls, 0)
    assert.equal(calls.failed.length, 0)
    assert.equal(state.quoteState, 'ready')
    assert.equal(state.quoteHash, 'hash-B')
})

test('invalidate 拦截在途旧请求：A 返回成功后被丢弃，状态保持 idle', async () => {
    const { state, calls } = createHarness()
    const gateA = deferred()

    const runner = createBookingPreviewRunner({
        previewV2: () => gateA.promise,
        previewLegacy: () => Promise.resolve({ quote_hash: 'legacy' }),
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => {
            calls.applied.push(meta)
            state.quote = res
            state.quoteHash = String(res?.quote_hash || '')
            state.quoteState = 'ready'
        },
        onFailed: (err, meta) => calls.failed.push({ err, meta }),
        onInvalidate: () => {
            state.quote = null
            state.quoteHash = ''
            state.quoteState = 'idle'
        }
    })

    const runA = runner.run({ package_id: 1 })
    const seqAfterInvalidate = runner.invalidate()
    assert.equal(seqAfterInvalidate, 2)
    assert.equal(runner.getSeq(), 2)
    assert.equal(state.quoteState, 'idle')

    gateA.resolve({ quote: { total_amount: 100 }, quote_hash: 'hash-A' })
    const resA = await runA

    assert.equal(resA.applied, false)
    assert.equal(resA.stale, true)
    assert.equal(calls.applied.length, 0)
    assert.equal(state.quoteState, 'idle')
    assert.equal(state.quoteHash, '')
})

test('业务校验错误严禁降级 previewOrder：档期冲突直接上报 onFailed', async () => {
    const { state, calls } = createHarness()
    let legacyCalls = 0
    const bizError = { code: 0, statusCode: 200, message: '该档期已被预订' }

    const runner = createBookingPreviewRunner({
        previewV2: () => Promise.reject(bizError),
        previewLegacy: () => {
            legacyCalls += 1
            return Promise.resolve({ quote_hash: 'legacy' })
        },
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => calls.applied.push(meta),
        onFailed: (err, meta) => calls.failed.push({ err, meta })
    })

    const res = await runner.run({ package_id: 1 })

    assert.equal(legacyCalls, 0)
    assert.equal(res.applied, false)
    assert.equal(res.stale, false)
    assert.equal(res.usedLegacy, false)
    assert.equal(calls.failed.length, 1)
    assert.equal(calls.failed[0].err, bizError)
    assert.equal(calls.failed[0].meta.seq, 1)
    assert.equal(shouldFallbackToLegacyPreview(bizError), false)
})

test('网络超时 / 500 / 401 / 普通 Error 严禁降级 previewOrder', async () => {
    const cases = [
        { name: '网络超时', error: { errorCode: 'NETWORK_ERROR', code: -99, message: 'timeout' } },
        { name: '500 故障', error: { statusCode: 500, message: '服务异常' } },
        { name: '401 登录失效', error: { statusCode: 401, errorCode: 'TOKEN_EXPIRED', message: '请先登录' } },
        { name: '普通 Error', error: new Error('timeout') }
    ]

    for (const item of cases) {
        let legacyCalls = 0
        let failedErr = null
        const runner = createBookingPreviewRunner({
            previewV2: () => Promise.reject(item.error),
            previewLegacy: () => {
                legacyCalls += 1
                return Promise.resolve({ quote_hash: 'legacy' })
            },
            onLoading: () => undefined,
            onApplied: () => {
                throw new Error(`${item.name} 不应被应用`)
            },
            onFailed: (err) => {
                failedErr = err
            }
        })

        const res = await runner.run({ package_id: 1 })
        assert.equal(legacyCalls, 0, `${item.name} 不应降级`)
        assert.equal(res.usedLegacy, false)
        assert.equal(res.applied, false)
        assert.equal(failedErr, item.error, `${item.name} 应原样上报`)
        assert.equal(shouldFallbackToLegacyPreview(item.error), false, `${item.name} 判定应为 false`)
    }
})

test('仅明确未部署特征才精准降级：V2_UNAVAILABLE / 404 / 405 / 501', async () => {
    const cases = [
        { name: 'V2_UNAVAILABLE', error: { code: -98, errorCode: 'V2_UNAVAILABLE', message: '当前服务版本不支持该接口' } },
        { name: '404', error: { statusCode: 404, message: 'not found' } },
        { name: '405', error: { statusCode: 405, message: 'method not allowed' } },
        { name: '501', error: { statusCode: 501, message: 'not implemented' } }
    ]

    for (const item of cases) {
        let legacyCalls = 0
        let legacyParams = null
        const applied = []
        const snapshot = { package_id: 7, addon_ids: [3] }

        const runner = createBookingPreviewRunner({
            previewV2: () => Promise.reject(item.error),
            previewLegacy: (params) => {
                legacyCalls += 1
                legacyParams = params
                return Promise.resolve({ quote: { total_amount: 300 }, quote_hash: 'hash-legacy' })
            },
            onLoading: () => undefined,
            onApplied: (res, meta) => applied.push({ res, meta }),
            onFailed: () => {
                throw new Error(`${item.name} 不应失败`)
            }
        })

        const res = await runner.run(snapshot)

        assert.equal(shouldFallbackToLegacyPreview(item.error), true, `${item.name} 应允许降级`)
        assert.equal(legacyCalls, 1, `${item.name} 应精准降级一次`)
        assert.equal(legacyParams, snapshot, `${item.name} 降级必须复用同一份参数快照`)
        assert.equal(res.applied, true)
        assert.equal(res.stale, false)
        assert.equal(res.usedLegacy, true)
        assert.equal(applied.length, 1)
        assert.equal(applied[0].meta.usedLegacy, true)
        assert.equal(applied[0].res.quote_hash, 'hash-legacy')
    }
})

test('降级期间再次切条件：A 的 legacy 晚返回被丢弃，绝不覆盖 B', async () => {
    const { state, calls } = createHarness()
    const gateLegacyA = deferred()
    const gateB = deferred()
    const legacyStarted = deferred()

    const runner = createBookingPreviewRunner({
        previewV2: (params) => {
            if (params.package_id === 1) {
                return Promise.reject({ statusCode: 404, message: 'not found' })
            }
            return gateB.promise
        },
        previewLegacy: () => {
            legacyStarted.resolve()
            return gateLegacyA.promise
        },
        onLoading: () => {
            state.quoteState = 'loading'
        },
        onApplied: (res, meta) => {
            calls.applied.push(meta)
            state.quote = res
            state.quoteHash = String(res?.quote_hash || '')
            state.quoteState = 'ready'
        },
        onFailed: (err, meta) => calls.failed.push({ err, meta })
    })

    const runA = runner.run({ package_id: 1 })
    // 等 A 的 v2 404 已经落到 legacy 在途
    await legacyStarted.promise

    const runB = runner.run({ package_id: 2 })
    gateB.resolve({ quote: { total_amount: 200 }, quote_hash: 'hash-B' })
    const resB = await runB
    assert.equal(resB.applied, true)
    assert.equal(state.quoteHash, 'hash-B')

    gateLegacyA.resolve({ quote: { total_amount: 100 }, quote_hash: 'hash-legacy-A' })
    const resA = await runA

    assert.equal(resA.applied, false)
    assert.equal(resA.stale, true)
    assert.equal(resA.usedLegacy, true)
    assert.equal(state.quoteHash, 'hash-B')
    assert.equal(state.quote.quote.total_amount, 200)
    assert.equal(calls.failed.length, 0)
    assert.deepEqual(
        calls.applied.map((m) => m.seq),
        [2]
    )
})
