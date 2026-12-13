import test from 'node:test'
import assert from 'node:assert/strict'

import { createLiveSyncGuard, normalizeLiveSyncWatermarks } from '../../shared/utils/live-sync-guard.ts'

test('空列表初始化：rev=0 发出 since_props_rev=0，首条到达后水位推进到 1', () => {
    const guard = createLiveSyncGuard()

    assert.deepEqual(guard.getRequestParams(), {
        since_program_rev: 0,
        since_timeline_rev: 0,
        since_props_rev: 0,
        since_timeline_at: 0,
        since_props_at: 0
    })

    const ticket = guard.beginRequest()
    const itemA = { id: 1, item_name: 'A' }
    const applied = []
    const result = guard.applyResponse(ticket, { props_rev: 1, materials: { lists: [itemA] } }, (state) => {
        applied.push(state.materials.lists)
    })

    assert.equal(result.applied, true)
    assert.equal(result.reason, 'ok')
    assert.deepEqual(applied, [[itemA]])
    assert.equal(result.watermarks.propsRev, 1)
    assert.equal(guard.getWatermarks().propsRev, 1)
    assert.equal(guard.getRequestParams().since_props_rev, 1)
})

test('同秒二次修改 / 删最后一条：空数组必须清空列表且水位推进到 2', () => {
    const guard = createLiveSyncGuard()
    const lists = [{ id: 1, item_name: 'A' }]

    const first = guard.beginRequest()
    guard.applyResponse(first, { props_rev: 1, props_updated_at: 1700000000, materials: { lists } }, (state) => {
        lists.splice(0, lists.length, ...state.materials.lists)
    })
    assert.deepEqual(lists, [{ id: 1, item_name: 'A' }])

    // 同秒内删除最后一条：时间戳不前进（props_updated_at=0），只有修订号递增
    const second = guard.beginRequest()
    const result = guard.applyResponse(
        second,
        { props_rev: 2, props_updated_at: 0, materials: { lists: [] } },
        (state) => {
            lists.splice(0, lists.length, ...state.materials.lists)
        }
    )

    assert.equal(result.applied, true)
    assert.deepEqual(lists, [])
    assert.equal(result.watermarks.propsRev, 2)
    assert.equal(guard.getRequestParams().since_props_rev, 2)
})

test('请求乱序：迟到的旧包被 stale_seq 拒收，applyFn 绝不调用', () => {
    const guard = createLiveSyncGuard()

    const ticket1 = guard.beginRequest()
    const ticket2 = guard.beginRequest()
    assert.equal(ticket1.seq, 1)
    assert.equal(ticket2.seq, 2)

    const calls = []
    // #2 先返回
    const applied2 = guard.applyResponse(ticket2, { props_rev: 5 }, () => calls.push('new'))
    assert.equal(applied2.applied, true)
    assert.equal(guard.getWatermarks().propsRev, 5)

    // #1 迟到返回（props_rev=3）
    const applied1 = guard.applyResponse(ticket1, { props_rev: 3 }, () => calls.push('old'))
    assert.equal(applied1.applied, false)
    assert.equal(applied1.reason, 'stale_seq')
    assert.deepEqual(calls, ['new'])
    assert.equal(guard.getWatermarks().propsRev, 5)
})

test('异常不推进水位：applyFn 抛错后旧水位与 lastAppliedSeq 均保持原值', () => {
    const guard = createLiveSyncGuard()

    const first = guard.beginRequest()
    guard.applyResponse(first, { props_rev: 1 }, () => undefined)
    const before = guard.getWatermarks()
    assert.equal(before.propsRev, 1)

    const second = guard.beginRequest()
    assert.throws(() => {
        guard.applyResponse(second, { props_rev: 9 }, () => {
            throw new Error('boom')
        })
    }, /boom/)

    // 水位未被推进
    assert.deepEqual(guard.getWatermarks(), before)
    assert.equal(guard.getRequestParams().since_props_rev, 1)
    // lastAppliedSeq 未被推进：同一张票据重放仍可被接受
    const replay = guard.applyResponse(second, { props_rev: 9 }, () => undefined)
    assert.equal(replay.applied, true)
    assert.equal(guard.getWatermarks().propsRev, 9)
})

test('切场 epoch 隔离：在途旧请求被 stale_epoch 拒收，新场次低修订号不被污染', () => {
    const guard = createLiveSyncGuard()

    guard.seedFromVersions({ props_rev: 99, timeline_rev: 99, props_updated_at: 1700000000 })
    assert.equal(guard.getWatermarks().propsRev, 99)

    const staleTicket = guard.beginRequest()

    // 切换到另一场婚礼：低修订号快照
    guard.seedFromVersions({ props_rev: 0, timeline_rev: 0, props_updated_at: 0 })
    assert.equal(guard.getWatermarks().propsRev, 0)

    let staleApplied = false
    const staleResult = guard.applyResponse(staleTicket, { props_rev: 99 }, () => {
        staleApplied = true
    })
    assert.equal(staleResult.applied, false)
    assert.equal(staleResult.reason, 'stale_epoch')
    assert.equal(staleApplied, false)
    assert.equal(guard.getWatermarks().propsRev, 0)

    // 新场次自己的请求正常应用
    const fresh = guard.beginRequest()
    const freshResult = guard.applyResponse(fresh, { props_rev: 1 }, () => undefined)
    assert.equal(freshResult.applied, true)
    assert.equal(guard.getWatermarks().propsRev, 1)
})

test('修订号倒退：seq 更新但 props_rev 小于已应用值时被 stale_revision 拦截', () => {
    const guard = createLiveSyncGuard()

    const first = guard.beginRequest()
    guard.applyResponse(first, { props_rev: 7, timeline_rev: 4 }, () => undefined)
    assert.equal(guard.getWatermarks().propsRev, 7)

    const second = guard.beginRequest()
    let called = false
    const result = guard.applyResponse(second, { props_rev: 3, timeline_rev: 4 }, () => {
        called = true
    })

    assert.equal(result.applied, false)
    assert.equal(result.reason, 'stale_revision')
    assert.equal(called, false)
    assert.equal(guard.getWatermarks().propsRev, 7)
})

test('归一化：负数 / NaN / 字符串一律收敛为非负整数', () => {
    assert.deepEqual(normalizeLiveSyncWatermarks(null), {
        programRev: 0,
        timelineRev: 0,
        propsRev: 0,
        timelineAt: 0,
        propsAt: 0
    })
    assert.deepEqual(
        normalizeLiveSyncWatermarks({
            program_rev: -3,
            timeline_rev: 'abc',
            props_rev: 2.9,
            timeline_updated_at: -1,
            props_updated_at: 12
        }),
        {
            programRev: 0,
            timelineRev: 0,
            propsRev: 2,
            timelineAt: 0,
            propsAt: 12
        }
    )
})
