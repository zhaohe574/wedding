import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { stripTypeScriptTypes } from 'node:module'

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8')
const pages = JSON.parse(read('../src/pages.json').replace(/^\s*\/\/.*$/gm, ''))
const registered = new Set([
    ...pages.pages.map(page => '/' + page.path),
    ...pages.subPackages.flatMap(pkg => pkg.pages.map(page => '/' + pkg.root + '/' + page.path))
])
const code = ['../../shared/contracts/fulfillment.ts', '../src/composables/useNotificationRouter.ts']
    .map(path => read(path).replace(/^import .*$/gm, '').replace(/^export /gm, ''))
    .join('\n')
const calls = []
const { notificationRoute: route, notificationAliases, resolveNotificationRoute: open } = Function(
    'navigate', 'report', 'toast',
    stripTypeScriptTypes(code) + '\nreturn { notificationRoute, notificationAliases, resolveNotificationRoute }'
)(value => calls.push(value), () => calls.push('上报'), { error: () => calls.push('失效') })

const targets = {
    order: 'order/pages/detail/detail', staff_order: 'staff/pages/order-detail/order-detail',
    change: 'service/pages/change/detail', pause: 'service/pages/change/detail',
    ticket: 'service/pages/aftersale/ticket-detail', complaint: 'service/pages/aftersale/complaint-detail',
    callback: 'service/pages/aftersale/callback-detail', questionnaire: 'service/pages/questionnaire/detail',
    dynamic: 'catalog/pages/feed-detail/feed-detail', article: 'catalog/pages/article-detail/article-detail',
    activity: 'catalog/pages/feed-detail/feed-detail', staff: 'catalog/pages/staff-detail/staff-detail',
    activity_registration: 'user/pages/activity/activity', review_list: 'order/pages/review/list',
    waitlist: 'order/pages/waitlist/waitlist', staff_order_list: 'staff/pages/order-list/order-list',
    staff_schedule: 'staff/pages/schedule/schedule', staff_dynamic: 'staff/pages/dynamic-list/dynamic-list',
    staff_work: 'staff/pages/work-list/work-list', staff_certificate: 'staff/pages/certificate-list/certificate-list',
    staff_settlement: 'staff/pages/settlement-list/settlement-list', refund: 'order/pages/detail/detail'
}
for (const target of [...Object.keys(targets), ...Object.keys(notificationAliases)]) {
    test('登记目标及降级路径已注册，编号正确 · ' + target, () => {
        const type = notificationAliases[target] || target
        const result = route({ target_type: target, target_id: 17, refund_order_id: 23 })
        assert.equal(result.path, '/packages/pkg-' + targets[type])
        assert.ok(registered.has(result.path))
        assert.equal(result.query.id, type === 'refund' ? 23 : 17)
        if (['change', 'pause'].includes(type)) assert.equal(result.query.type, type)
        const fallback = route({ target_type: target })
        if (['article', 'questionnaire'].includes(type)) assert.equal(fallback, null)
        else {
            assert.ok(registered.has(fallback.path), fallback.path)
            assert.equal(fallback.query, undefined)
        }
    })
}

test('工作身份、退款解析及旧暂停参数', () => {
    for (const target_type of ['order', 'order_detail', 'refund_apply']) {
        const result = route({ target_type, audience: 'staff', target_id: 17, refund_order_id: 23 })
        assert.equal(result.path, '/packages/pkg-' + targets.staff_order)
    }
    assert.equal(route({ target_type: 'review_detail', audience: 'staff', target_id: 17 }).query.audience, 'staff')
    assert.equal(route({ target_type: 'order_change', params: { type: 'pause' }, target_id: 17 }).query.type, 'pause')
    assert.equal(route({ target_type: 'refund_apply', target_id: 17 }).path, '/pages/order/order')
})

test('V11 婚礼邀请、认领、我的出资、退款异议与关系核实路由', () => {
    const inv = route({ target_type: 'wedding_invite', params: { invite_code: 'WED12345' } })
    assert.equal(inv.path, '/packages/pkg-wedding/pages/claim/claim')
    assert.equal(inv.query.code, 'WED12345')
    assert.ok(registered.has(inv.path))

    const claimNoCode = route({ target_type: 'wedding_claim' })
    assert.equal(claimNoCode.path, '/packages/pkg-wedding/pages/claim/claim')
    assert.equal(claimNoCode.query, undefined)

    const funding = route({ target_type: 'my_funding' })
    assert.equal(funding.path, '/packages/pkg-user/pages/funding/funding')
    assert.ok(registered.has(funding.path))

    const objWithOrder = route({ target_type: 'refund_objection', refund_order_id: 88 })
    assert.equal(objWithOrder.path, '/packages/pkg-order/pages/detail/detail')
    assert.equal(objWithOrder.query.id, 88)

    const objFallback = route({ target_type: 'refund_objection' })
    assert.equal(objFallback.path, '/packages/pkg-user/pages/funding/funding')

    const rel = route({ target_type: 'relation_verify' })
    assert.equal(rel.path, '/pages/user/user')
    assert.ok(registered.has(rel.path))
})

test('缺失或非法编号降级，未知或伪造目标只显示消息详情', () => {
    for (const target_id of ['-2', '1e2', '0x10', '7&x=3', 0, 0.1, 2 ** 54]) {
        assert.equal(route({ target_type: 'order', target_id }).path, '/pages/order/order')
    }
    for (const target_type of ['constructor', '__proto__', 'unknown', '/pages/order/order']) {
        assert.equal(route({ target_type, target_id: 17 }), null)
    }
    open({ id: 8, target_type: 'unknown', target_id: 17 })
    open({ id: 8, target_type: 'unknown' }, true)
    assert.deepEqual(calls, [{ path: '/pages/message/detail', query: { id: 8 } }, '上报', '失效', '上报', '失效'])
})
