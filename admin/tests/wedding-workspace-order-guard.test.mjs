import assert from 'node:assert/strict'
import { test } from 'node:test'

import { createWorkspaceOrderGuard } from '../src/views/staff_center/wedding_workspace/utils/order-switch-guard.ts'

test('用例 1：订单 A 加载成功后切到 B，B 加载失败 → 回退 A 且禁止写 B', () => {
    const guard = createWorkspaceOrderGuard()

    const seqA = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seqA, 1), true)
    assert.equal(guard.getState().loadedOrderId, 1)
    assert.equal(guard.getState().pickerOrderId, 1)
    assert.equal(guard.getState().loading, false)

    const seqB = guard.beginLoad(2).seq
    assert.equal(guard.getState().pickerOrderId, 2)
    assert.equal(guard.getState().loadedOrderId, 1, '加载中不得提前改写 loadedOrderId')
    assert.equal(guard.getState().loading, true)

    const failed = guard.failLoad(seqB)
    assert.equal(failed.stale, false)
    assert.equal(failed.restoredOrderId, 1)

    const state = guard.getState()
    assert.equal(state.pickerOrderId, 1, 'pickerOrderId 必须回退为 1')
    assert.equal(state.loadedOrderId, 1, 'loadedOrderId 必须保持 1')
    assert.equal(state.loading, false)

    const writeB = guard.canWrite(2)
    assert.equal(writeB.ok, false)
    assert.match(writeB.reason, /拦截/)

    const writeA = guard.canWrite(1)
    assert.equal(writeA.ok, true)
    assert.equal(writeA.orderId, 1)
})

test('用例 2：空态下加载 B 失败 → picker/loaded 均为 undefined 且禁止写入', () => {
    const guard = createWorkspaceOrderGuard()

    const seq = guard.beginLoad(2).seq
    const failed = guard.failLoad(seq)

    assert.equal(failed.stale, false)
    assert.equal(failed.restoredOrderId, undefined)

    const state = guard.getState()
    assert.equal(state.pickerOrderId, undefined)
    assert.equal(state.loadedOrderId, undefined)
    assert.equal(state.loading, false)

    const write = guard.canWrite(2)
    assert.equal(write.ok, false)
    assert.equal(write.reason, '请先选择并成功加载订单')
})

test('用例 3：A→B→C 快速切换，C 先返回、B 慢请求后返回 → commitLoad(seqB) 被拒绝', () => {
    const guard = createWorkspaceOrderGuard()

    const seqA = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seqA, 1), true)

    const seqB = guard.beginLoad(2).seq
    const seqC = guard.beginLoad(3).seq

    assert.equal(guard.commitLoad(seqC, 3), true)
    assert.equal(guard.getState().loadedOrderId, 3)
    assert.equal(guard.getState().pickerOrderId, 3)
    assert.equal(guard.getState().loading, false)

    assert.equal(guard.commitLoad(seqB, 2), false, '旧请求晚返回必须被丢弃')

    const state = guard.getState()
    assert.equal(state.loadedOrderId, 3)
    assert.equal(state.pickerOrderId, 3)
    assert.equal(state.loading, false)

    assert.equal(guard.canWrite(3).ok, true)
    assert.equal(guard.canWrite(2).ok, false)
})

test('用例 4：A→B→C，C 已成功、B 迟到报错 → failLoad(seqB) 判定 stale 且不污染状态', () => {
    const guard = createWorkspaceOrderGuard()

    const seqA = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seqA, 1), true)

    const seqB = guard.beginLoad(2).seq
    const seqC = guard.beginLoad(3).seq
    assert.equal(guard.commitLoad(seqC, 3), true)

    const stale = guard.failLoad(seqB)
    assert.equal(stale.stale, true)
    assert.equal(stale.restoredOrderId, 3)

    const state = guard.getState()
    assert.equal(state.pickerOrderId, 3)
    assert.equal(state.loadedOrderId, 3)
    assert.equal(state.loading, false)
    assert.equal(state.loadSeq, seqC)

    assert.equal(guard.canWrite(3).ok, true)
})

test('用例 5：加载中任何写入均被拦截', () => {
    const guard = createWorkspaceOrderGuard()

    const seqA = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seqA, 1), true)

    guard.beginLoad(2)
    assert.equal(guard.getState().loading, true)

    const write1 = guard.canWrite(1)
    const write2 = guard.canWrite(2)

    assert.equal(write1.ok, false)
    assert.equal(write1.reason, '订单数据正在加载中，请稍后再操作')
    assert.equal(write2.ok, false)
    assert.equal(write2.reason, '订单数据正在加载中，请稍后再操作')
})

test('用例 6：详情归属篡改（loadedOrderId=1 但 detailOrderId=2）→ 拦截防串单', () => {
    const guard = createWorkspaceOrderGuard()

    const seq = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seq, 1), true)

    const tampered = guard.canWrite(2)
    assert.equal(tampered.ok, false)
    assert.equal(tampered.reason, '当前详情归属订单与提交订单不一致，已拦截防串单')

    const missing = guard.canWrite(undefined)
    assert.equal(missing.ok, false)

    const nullish = guard.canWrite(null)
    assert.equal(nullish.ok, false)

    assert.equal(guard.canWrite(1).ok, true)
})

test('用例 7：clear() 清空后在途加载晚返回被拒绝，且 canWrite 全面拦截', () => {
    const guard = createWorkspaceOrderGuard()

    const seqA = guard.beginLoad(1).seq
    assert.equal(guard.commitLoad(seqA, 1), true)

    const seqB = guard.beginLoad(2).seq
    guard.clear()

    const state = guard.getState()
    assert.equal(state.pickerOrderId, undefined)
    assert.equal(state.loadedOrderId, undefined)
    assert.equal(state.loading, false)

    assert.equal(guard.commitLoad(seqB, 2), false, 'clear 之后在途请求必须作废')
    assert.equal(guard.failLoad(seqB).stale, true)

    assert.equal(guard.canWrite(1).ok, false)
    assert.equal(guard.canWrite(2).ok, false)
    assert.equal(guard.getState().loadedOrderId, undefined)
})
