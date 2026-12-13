import test from 'node:test'
import assert from 'node:assert/strict'
import path from 'node:path'
import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

import { isNonMoneyToFixedLine } from '../../scripts/check-contract-usage.mjs'
import { validateRouteReference } from '../../newuniapp/scripts/check-pages.mjs'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const ROOT = path.resolve(__dirname, '../..')

// ---------- FORMAT-001 行级语义校验 ----------

test('FORMAT-001 放行 CSS 变换表达式', () => {
    assert.equal(isNonMoneyToFixedLine('transform: `translate3d(0, ${shift.toFixed(2)}px, 0)`'), true)
})

test('FORMAT-001 放行音控滑块比例', () => {
    assert.equal(isNonMoneyToFixedLine("emit('set-volume', Number(ratio.toFixed(2)))"), true)
})

test('FORMAT-001 放行 format-non-money 显式豁免', () => {
    assert.equal(isNonMoneyToFixedLine('const ratioText = val.toFixed(2) // format-non-money'), true)
})

test('FORMAT-001 放行整行注释', () => {
    assert.equal(isNonMoneyToFixedLine('// foo.toFixed(2)'), true)
})

test('FORMAT-001 阻断金额字段 toFixed(2)', () => {
    assert.equal(isNonMoneyToFixedLine('Number(row.pay_amount).toFixed(2)'), false)
})

test('FORMAT-001 阻断货币符号 toFixed(2)', () => {
    assert.equal(isNonMoneyToFixedLine('`¥${val.toFixed(2)}`'), false)
})

test('FORMAT-001 阻断 price / refund 关键字', () => {
    assert.equal(isNonMoneyToFixedLine('price.toFixed(2)'), false)
    assert.equal(isNonMoneyToFixedLine('refund.toFixed(2)'), false)
})

test('FORMAT-001 阻断未知语义的 toFixed(2)', () => {
    assert.equal(isNonMoneyToFixedLine('unknownVal.toFixed(2)'), false)
})

test('FORMAT-001 金额 + 单位混写不可被单位规则豁免', () => {
    assert.equal(isNonMoneyToFixedLine('`¥${price.toFixed(2)}px`'), false)
    assert.equal(isNonMoneyToFixedLine('Number(row.pay_amount).toFixed(2) // format-non-money'), false)
    assert.equal(isNonMoneyToFixedLine('actualRefundAmount.toFixed(2) // format-non-money'), false)
})

test('FORMAT-001 放行百分比单位且不误伤 display/feedback 等非金额词', () => {
    assert.equal(isNonMoneyToFixedLine('width: `${pct.toFixed(2)}%`'), true)
    assert.equal(isNonMoneyToFixedLine('transform: `translate3d(0, ${displayOffset.toFixed(2)}px, 0)`'), true)
})

// ---------- check-pages 路由引用校验 ----------

const registeredRoutes = new Map([
    ['/packages/pkg-order/pages/detail/detail', 'detail.vue'],
    ['/packages/pkg-order/pages/review/list', 'list.vue'],
    ['/packages/pkg-order/pages/review/publish', 'publish.vue']
])

test('check-pages 放行已注册页面', () => {
    const result = validateRouteReference('/packages/pkg-order/pages/detail/detail', registeredRoutes)
    assert.equal(result.ok, true)
    assert.equal(result.kind, 'page')
})

test('check-pages 放行匹配已注册页面的前缀', () => {
    const result = validateRouteReference('/packages/pkg-order/pages/review/', registeredRoutes)
    assert.equal(result.ok, true)
    assert.equal(result.kind, 'prefix')
})

test('check-pages 阻断未注册页面', () => {
    const result = validateRouteReference('/packages/pkg-order/pages/ghost/ghost', registeredRoutes)
    assert.equal(result.ok, false)
    assert.equal(result.kind, 'page')
})

test('check-pages 阻断无对应注册页的死前缀', () => {
    const result = validateRouteReference('/packages/pkg-order/pages/ghost/', registeredRoutes)
    assert.equal(result.ok, false)
    assert.equal(result.kind, 'prefix')
})

// ---------- 真实 CLI 集成 ----------

function runScript(relPath) {
    return spawnSync(process.execPath, [path.join(ROOT, relPath)], {
        cwd: ROOT,
        encoding: 'utf8'
    })
}

test('CLI scripts/check-contract-usage.mjs 退出码 0', () => {
    const result = runScript('scripts/check-contract-usage.mjs')
    assert.equal(result.status, 0, result.stdout + result.stderr)
})

test('CLI newuniapp/scripts/check-pages.mjs 退出码 0', () => {
    const result = runScript('newuniapp/scripts/check-pages.mjs')
    assert.equal(result.status, 0, result.stdout + result.stderr)
})

test('CLI newuniapp/scripts/check-staff-guard.mjs 退出码 0', () => {
    const result = runScript('newuniapp/scripts/check-staff-guard.mjs')
    assert.equal(result.status, 0, result.stdout + result.stderr)
})
