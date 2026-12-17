import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { stripTypeScriptTypes } from 'node:module'

const source = (name) =>
    readFileSync(
        new URL('../src/packages/pkg-catalog/pages/booking/' + name, import.meta.url),
        'utf8'
    )
const ref = (value) => ({ value })
const tick = () => new Promise((resolve) => setImmediate(resolve))
function loadCode(code, vars, result) {
    return Function(
        ...Object.keys(vars),
        stripTypeScriptTypes(code) + '\nreturn ' + result
    )(...Object.values(vars))
}

test('快切 A→B→A，迟到锁先释放再重新申请，离开后不显示已保留', async () => {
    const pending = []
    const calls = []
    let now = 0
    const useLock = loadCode(
        source('useBookingLock.ts')
            .replace(/^import .*$/gm, '')
            .replace('export function', 'function'),
        {
            ref,
            computed: (fn) => fn,
            Date: { now: () => now },
            setInterval: () => 1,
            clearInterval: () => undefined,
            lockSchedule: (slot) =>
                new Promise((resolve) => {
                    calls.push('锁' + slot.date)
                    pending.push(resolve)
                }),
            releaseLock: async (slot) => calls.push('释' + slot.date)
        },
        'useBookingLock'
    )
    const date = ref('A')
    const lock = useLock({ date, staffId: ref(1), orderId: ref(0) })
    const a = lock.doLock()
    await tick()
    lock.releaseActiveLock()
    date.value = 'B'
    const b = lock.doLock()
    await tick()
    lock.releaseActiveLock()
    date.value = 'A'
    const next = lock.doLock()
    pending[1]()
    await b
    assert.equal(lock.lockState.value, 'locking')
    pending[0]()
    await a
    await tick()
    assert.deepEqual(calls, ['锁A', '锁B', '释B', '释A', '锁A'])
    pending[2]()
    await next
    assert.equal(lock.lockState.value, 'locked')
    now = 901000
    lock.syncLockClock()
    assert.equal(lock.lockState.value, 'expired')
    const late = lock.doLock()
    await tick()
    lock.releaseActiveLock()
    pending[3]()
    await late
    assert.equal(lock.lockState.value, 'idle')
    assert.equal(calls.at(-1), '释A')
})

test('详情乱序和网络失败均不能裁剪新套餐或触发错误核价', async () => {
    const requests = []
    const effects = []
    const code = source('booking.vue')
        .split('async function reloadContext()')[1]
        .split('let wasLogin')[0]
    const state = Object.fromEntries(
        'staffName staffAvatar staffCover staffRating staffOrderCount staffRole city packages addons roleConfigs packageId loading error rawError'
            .split(' ')
            .map((k) => [k, ref(null)])
    )
    const reload = loadCode(
        'let contextLoadSeq=0; async function reloadContext()' + code,
        {
            ...state,
            staffId: ref(1),
            date: ref('A'),
            region: ref({}),
            isConfirm: ref(true),
            orderId: ref(0),
            orderPendingConfirm: ref(false),
            regionParams: () => ({}),
            sortStaffPackages: (x) => x,
            pkgId: (x) => x.id,
            getStaffDetail: () =>
                new Promise((resolve, reject) => requests.push({ resolve, reject })),
            pruneUnavailableRoles: () => undefined,
            pruneSelectedAddons: () => effects.push('裁剪'),
            report: () => undefined,
            runPreview: () => effects.push('报价'),
            doLock: () => effects.push('锁档'),
            invalidateQuote: () => effects.push('失效')
        },
        'reloadContext'
    )
    const a = reload()
    const b = reload()
    requests[1].resolve({ id: 1, packages: [{ id: 2 }] })
    await b
    requests[0].resolve({ id: 1, packages: [{ id: 1 }] })
    await a
    assert.equal(state.packageId.value, 2)
    const c = reload()
    requests[2].reject(new Error('断网'))
    await c
    assert.equal(state.error.value, true)
    assert.deepEqual(effects, ['裁剪', '报价', '锁档', '失效'])
})

test('每个可选服务独立一步，逐步前进后退，未选完角色时拦截当前步，无可选项时直接核价', () => {
    const code = source('booking.vue').split('function nextStep()')[1].split('/** 语义 key')[0]
    const step = ref(1)
    const confirmStep = ref(4)
    const rolePicked = {}
    const effects = []
    const stepsMeta = [
        { key: 'package' },
        { key: 'addon:10' },
        { key: 'role:director', roleKey: 'director' },
        { key: 'confirm' }
    ]
    const directorRole = { role_key: 'director', role_label: '督导' }
    const actions = loadCode(
        'function nextStep()' + code,
        {
            step,
            confirmStep,
            isConfirm: {
                get value() {
                    return step.value === confirmStep.value
                }
            },
            activeRole: {
                get value() {
                    return stepsMeta[step.value - 1]?.roleKey === 'director' ? directorRole : null
                }
            },
            activeRoleSlot: {
                get value() {
                    return stepsMeta[step.value - 1]?.roleKey === 'director'
                        ? { key: 'director', label: '督导' }
                        : null
                }
            },
            activeRoleIncluded: ref(false),
            activeRoleSelfPick: ref(true),
            roleWanted: { director: true },
            rolePicked,
            currentStepKey: {
                get value() {
                    return stepsMeta[step.value - 1]?.key || ''
                }
            },
            packageId: ref(1),
            quoteState: ref('idle'),
            ensureDateTime: () => true,
            resetScrollAfterStepChange: () => undefined,
            toast: { info: (msg) => effects.push(msg) },
            runPreview: () => effects.push('核价'),
            doLock: () => effects.push('锁档')
        },
        '({ nextStep, prevStep })'
    )
    actions.nextStep()
    assert.equal(step.value, 2)
    actions.nextStep()
    assert.equal(step.value, 3)
    actions.nextStep()
    assert.equal(step.value, 3)
    assert.deepEqual(effects, ['请选择督导人员'])
    rolePicked.director = { staff_id: 1, package_id: 2 }
    actions.nextStep()
    assert.equal(step.value, 4)
    actions.prevStep()
    assert.equal(step.value, 3)
    actions.prevStep()
    assert.equal(step.value, 2)
    actions.prevStep()
    assert.equal(step.value, 1)
    confirmStep.value = 2
    actions.nextStep()
    assert.equal(step.value, 2)
    assert.deepEqual(effects.slice(1), ['核价', '锁档', '核价', '锁档'])
})

test('清空上个地区的附加人员，再晚返回的旧列表也不能覆盖新候选人', async () => {
    const requests = []
    const code = source('useBookingRoles.ts')
    const load = code.slice(
        code.indexOf('async function loadRoleCandidates'),
        code.indexOf('function setActiveRoleNeeded')
    )
    const reset = code.slice(
        code.indexOf('function resetAllRoles'),
        code.indexOf('function pruneUnavailableRoles')
    )
    const roleCandidateMap = ref({})
    const roleLoadingMap = ref({})
    const actions = loadCode(
        'let candidateGeneration=0;' + load + reset,
        {
            roleCandidateMap,
            roleLoadingMap,
            pendingPickRole: ref(''),
            rolePicked: {},
            roleWanted: {},
            staffId: ref(1),
            date: ref('A'),
            region: ref({}),
            regionParams: () => ({}),
            getBookingRoleCandidates: () => new Promise((resolve) => requests.push(resolve))
        },
        '({ loadRoleCandidates, resetAllRoles })'
    )
    const old = actions.loadRoleCandidates('director')
    actions.resetAllRoles()
    const fresh = actions.loadRoleCandidates('director')
    requests[1]([{ id: 2 }])
    await fresh
    requests[0]([{ id: 1 }])
    await old
    assert.deepEqual(roleCandidateMap.value.director, [{ id: 2 }])
    assert.equal(roleLoadingMap.value.director, false)
})
