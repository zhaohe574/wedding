import test from 'node:test'
import assert from 'node:assert/strict'

import {
    OFFLINE_COCKPIT_PREFIX,
    buildMinimalExecutableCockpit,
    buildOfflineCockpitStorageKey,
    createOfflineCockpitStore,
    hashPadCode,
    isOfflineCockpitReady,
    shouldUseOfflineFallback
} from '../src/packages/pkg-wedding/composables/offline-cockpit-store.ts'

/** 内存持久化存储：模拟「强杀进程后重新读取同一份落盘数据」 */
function createMemoryStorage() {
    const map = new Map()
    return {
        map,
        adapter: {
            getSync: (key) => (map.has(key) ? map.get(key) : undefined),
            setSync: (key, value) => {
                map.set(key, value)
            },
            removeSync: (key) => {
                map.delete(key)
            },
            listKeysSync: () => Array.from(map.keys())
        }
    }
}

/** 可控时钟 */
function createClock(start = 1760000000000) {
    let now = start
    return {
        now: () => now,
        advanceMs: (ms) => {
            now += ms
        },
        set: (value) => {
            now = value
        }
    }
}

function makeCockpit(overrides = {}) {
    return {
        workspace: {
            id: 88,
            order_id: 50,
            groom_name: '周屿',
            groom_pinyin: 'zhou yu',
            bride_name: '林溪',
            bride_pinyin: 'lin xi',
            taboo_alerts: [{ title: '禁提前任', content: '禁提前任' }],
            vip_titles: [{ name: '大舅', title: '主桌' }],
            ceremony_status: 'confirmed',
            published_version: 3,
            confirmed_version: 3,
            live_version: 3,
            pad_console_expire_at: 0,
            program_rev: 11,
            timeline_rev: 7,
            props_rev: 5,
            // 以下为冗余字段，不应落盘
            couple_share_token: 'share-token-should-not-persist',
            pad_console_code: 'AbCd1234',
            memorial_photos: ['https://cdn.example.com/a.jpg']
        },
        order: {
            id: 50,
            order_sn: 'WD20261213',
            service_date: '2026-12-13',
            service_address: '地下宴会厅 B1',
            order_status: 3,
            order_status_text: '执行中',
            // 冗余：财务字段不落盘
            total_amount: 88888
        },
        program: {
            id: 9,
            version_no: 3,
            title: '冬季仪式流程',
            current_live_scene_no: 2,
            is_locked_snapshot: 1,
            // 冗余的巨型 acts 全量树：绝不能落盘
            acts: [
                {
                    act_code: 'opening',
                    act_title: '开场',
                    audio_blocks: [
                        {
                            track_id: 1,
                            track_title: '开场曲',
                            audio_url: '/uploads/opening.mp3',
                            start_sec: 0,
                            scenes: [{ scene_no: 1, title: '开场' }]
                        }
                    ]
                }
            ]
        },
        scenes_flat: [
            {
                scene_no: 1,
                title: '新人入场',
                action_prompt: '追光打向大门',
                cue_sec: 12,
                cue_button_label: '入场',
                audio_url: '/uploads/entry.mp3',
                track_id: 21,
                track_title: '入场曲',
                director_cue: { standby_tip: '催场 30 秒', prop_tags: ['手捧花'] }
            },
            {
                scene_no: 2,
                title: '誓言',
                action_prompt: '静音背景',
                cue_sec: 0,
                cue_button_label: '誓言',
                audio_url: '/uploads/vow.mp3',
                track_id: 22,
                track_title: '誓言曲',
                director_cue: { mic_tip: '主麦' }
            }
        ],
        offline_audio_manifest: [
            { track_id: 21, track_title: '入场曲', audio_url: '/uploads/entry.mp3' },
            { track_id: 22, track_title: '誓言曲', audio_url: '/uploads/vow.mp3' }
        ],
        materials: {
            lists: [{ id: 301, item_name: '钻戒', is_critical_prop: 1, handover_status: 'director_received' }],
            summary: { total: 1, critical_count: 1 },
            // 冗余
            extra_meta: { note: '不应落盘' }
        },
        live_versions: {
            program_updated_at: 100,
            timeline_updated_at: 200,
            props_updated_at: 300,
            server_time: 400,
            program_rev: 11,
            timeline_rev: 7,
            props_rev: 5
        },
        pad_console: { code: 'AbCd1234', expire_at: 0, is_active: true },
        ...overrides
    }
}

const STAFF_SCOPE = { mode: 'staff', userId: 101, orderId: 50 }

test('完整断网冷启动闭环：落盘 → 推进环节 → 强杀重进 → 还原清单与第 4 环节', () => {
    const storage = createMemoryStorage()
    const clock = createClock()

    const store = createOfflineCockpitStore(storage.adapter, clock.now)
    const saved = store.saveSnapshot(STAFF_SCOPE, makeCockpit(), { lastLiveSceneNo: 2 })
    assert.ok(saved, '应成功落盘')
    assert.equal(saved.schema_version, 1)
    assert.equal(saved.workspace_id, 88)
    assert.equal(saved.program_version_no, 3)
    assert.equal(saved.last_live_scene_no, 2)

    assert.equal(store.updateLastLiveScene(STAFF_SCOPE, 4), true)

    // 模拟进程强杀：新建 Store 实例，只剩同一份持久化存储
    const revived = createOfflineCockpitStore(storage.adapter, clock.now)
    const cached = revived.loadSnapshot(STAFF_SCOPE)
    assert.ok(cached, '冷启动应命中本地快照')
    assert.equal(cached.last_live_scene_no, 4)
    assert.equal(cached.program_version_no, 3)
    assert.equal(cached.cockpit.workspace.id, 88)
    assert.equal(cached.cockpit.workspace.taboo_alerts.length, 1)
    assert.equal(cached.cockpit.scenes_flat.length, 2)
    assert.equal(cached.cockpit.scenes_flat[0].cue_sec, 12)
    assert.equal(cached.cockpit.scenes_flat[0].audio_url, '/uploads/entry.mp3')
    assert.equal(cached.cockpit.scenes_flat[0].track_id, 21)
    assert.equal(cached.cockpit.scenes_flat[0].director_cue.standby_tip, '催场 30 秒')
    assert.equal(cached.cockpit.offline_audio_manifest.length, 2)
    assert.equal(cached.cockpit.materials.lists.length, 1)
    assert.deepEqual(cached.cockpit.materials.summary, { total: 1, critical_count: 1 })
    assert.equal(cached.cockpit.live_versions.program_rev, 11)

    // 冗余巨型 acts 与明文口令绝不能落盘
    assert.equal(cached.cockpit.program.acts, undefined)
    assert.equal(cached.cockpit.pad_console.code, undefined)
    assert.equal(cached.cockpit.workspace.pad_console_code, undefined)
    assert.equal(cached.cockpit.workspace.couple_share_token, undefined)
    assert.equal(cached.cockpit.order.total_amount, undefined)
    assert.equal(cached.cockpit.materials.extra_meta, undefined)

    const raw = JSON.stringify(Array.from(storage.map.values()))
    assert.equal(raw.includes('share-token-should-not-persist'), false)
    assert.equal(raw.includes('AbCd1234'), false)
})

test('用户隔离防串单：同一订单不同服务人员互不可见', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)

    store.saveSnapshot({ mode: 'staff', userId: 101, orderId: 50 }, makeCockpit())

    const otherUser = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.equal(otherUser.loadSnapshot({ mode: 'staff', userId: 202, orderId: 50 }), null)
    // 本人依然可读
    assert.ok(otherUser.loadSnapshot({ mode: 'staff', userId: 101, orderId: 50 }))
})

test('场控码隔离与脱敏：不同口令互不可见，key 不含明文口令', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)

    const keyA = buildOfflineCockpitStorageKey({ mode: 'pad', padCode: 'AbCd1234' })
    const keyB = buildOfflineCockpitStorageKey({ mode: 'pad', padCode: 'XyZw5678' })
    assert.ok(keyA && keyB)
    assert.notEqual(keyA, keyB)
    assert.equal(keyA.includes('AbCd1234'), false)
    assert.equal(keyA.includes('AbCd1234'.toLowerCase()), false)
    assert.equal(keyA.startsWith(`${OFFLINE_COCKPIT_PREFIX}pad_`), true)
    assert.equal(hashPadCode('AbCd1234').length, 16)
    assert.match(hashPadCode('AbCd1234'), /^[0-9a-f]{16}$/)

    store.saveSnapshot({ mode: 'pad', padCode: 'AbCd1234' }, makeCockpit())
    const revived = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.ok(revived.loadSnapshot({ mode: 'pad', padCode: 'AbCd1234' }))
    assert.equal(revived.loadSnapshot({ mode: 'pad', padCode: 'XyZw5678' }), null)

    // 非法口令不产生 key
    assert.equal(buildOfflineCockpitStorageKey({ mode: 'pad', padCode: 'short' }), null)
    assert.equal(buildOfflineCockpitStorageKey({ mode: 'staff', userId: 0, orderId: 50 }), null)
    assert.equal(buildOfflineCockpitStorageKey({ mode: 'staff', userId: 101, orderId: 0 }), null)
})

test('版本覆盖更新：同一 scope 再次写入 V2 后冷启动读到 V2', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)

    store.saveSnapshot(STAFF_SCOPE, makeCockpit())

    const v2 = makeCockpit({
        program: {
            id: 10,
            version_no: 2,
            title: '第二版流程',
            current_live_scene_no: 1,
            is_locked_snapshot: 0,
            acts: [{ act_code: 'opening', act_title: '开场', audio_blocks: [] }]
        },
        scenes_flat: [
            {
                scene_no: 1,
                title: '新人入场 V2',
                action_prompt: '追光',
                cue_sec: 30,
                cue_button_label: '入场',
                audio_url: '/uploads/entry-v2.mp3',
                track_id: 31,
                track_title: '入场曲 V2',
                director_cue: {}
            }
        ]
    })
    clock.advanceMs(1000)
    store.saveSnapshot(STAFF_SCOPE, v2, { lastLiveSceneNo: 1 })

    const revived = createOfflineCockpitStore(storage.adapter, clock.now)
    const cached = revived.loadSnapshot(STAFF_SCOPE)
    assert.ok(cached)
    assert.equal(cached.program_version_no, 2)
    assert.equal(cached.last_live_scene_no, 1)
    assert.equal(cached.cockpit.scenes_flat.length, 1)
    assert.equal(cached.cockpit.scenes_flat[0].title, '新人入场 V2')
    assert.equal(cached.cockpit.scenes_flat[0].cue_sec, 30)
    assert.equal(cached.cockpit.program.acts, undefined)
})

test('TTL 过期自动回收：超 7 天 loadSnapshot 返回 null 并删键', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)
    const key = buildOfflineCockpitStorageKey(STAFF_SCOPE)

    store.saveSnapshot(STAFF_SCOPE, makeCockpit())
    assert.equal(storage.map.has(key), true)

    clock.advanceMs(7 * 86400000 + 1)
    const revived = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.equal(revived.loadSnapshot(STAFF_SCOPE), null)
    assert.equal(storage.map.has(key), false, '过期快照必须自动删键')
    // 过期后推进环节也不写回
    assert.equal(revived.updateLastLiveScene(STAFF_SCOPE, 5), false)
    assert.equal(storage.map.has(key), false)
})

test('场控口令模式受 pad_console_expire_at 上限约束：第 25 小时自动拒绝', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)
    const scope = { mode: 'pad', padCode: 'AbCd1234' }
    const key = buildOfflineCockpitStorageKey(scope)

    // 口令 24 小时后过期（秒级时间戳）
    const padExpireSec = Math.floor(clock.now() / 1000) + 24 * 3600
    const padCockpit = makeCockpit({
        workspace: { ...makeCockpit().workspace, pad_console_expire_at: padExpireSec }
    })
    const saved = store.saveSnapshot(scope, padCockpit)
    assert.ok(saved)
    assert.equal(saved.expires_at, padExpireSec * 1000)

    clock.advanceMs(23 * 3600 * 1000)
    const before = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.ok(before.loadSnapshot(scope), '第 23 小时仍可离线访问')

    clock.advanceMs(2 * 3600 * 1000)
    const after = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.equal(after.loadSnapshot(scope), null, '第 25 小时必须拒绝')
    assert.equal(storage.map.has(key), false)

    // 已过期口令不得写入
    clock.set(padExpireSec * 1000 + 1)
    const expiredWrite = createOfflineCockpitStore(storage.adapter, clock.now)
    assert.equal(expiredWrite.saveSnapshot(scope, padCockpit), null)
    assert.equal(storage.map.has(key), false)
})

test('cleanupExpiredSnapshots：清理过期键与损坏键，保留有效键', () => {
    const storage = createMemoryStorage()
    const clock = createClock()
    const store = createOfflineCockpitStore(storage.adapter, clock.now)

    const validKey = buildOfflineCockpitStorageKey(STAFF_SCOPE)
    store.saveSnapshot(STAFF_SCOPE, makeCockpit())

    // 损坏键
    storage.map.set(`${OFFLINE_COCKPIT_PREFIX}u_9_o_9`, 'not-json')
    storage.map.set(`${OFFLINE_COCKPIT_PREFIX}u_8_o_8`, { schema_version: 1, scope_key: 'mismatch' })
    // 过期键
    storage.map.set(`${OFFLINE_COCKPIT_PREFIX}u_7_o_7`, {
        schema_version: 1,
        scope_key: `${OFFLINE_COCKPIT_PREFIX}u_7_o_7`,
        workspace_id: 5,
        cached_at: clock.now(),
        expires_at: clock.now() - 1,
        cockpit: { scenes_flat: [] }
    })
    // 无关键不得触碰
    storage.map.set('wedding_offline_audio_88', { updated_at: clock.now(), files: {} })

    const removed = store.cleanupExpiredSnapshots(7)
    assert.equal(removed, 3)
    assert.equal(storage.map.has(validKey), true)
    assert.equal(storage.map.has(`${OFFLINE_COCKPIT_PREFIX}u_9_o_9`), false)
    assert.equal(storage.map.has(`${OFFLINE_COCKPIT_PREFIX}u_8_o_8`), false)
    assert.equal(storage.map.has(`${OFFLINE_COCKPIT_PREFIX}u_7_o_7`), false)
    assert.equal(storage.map.has('wedding_offline_audio_88'), true)

    // 超 maxAgeDays 的旧快照同样回收
    clock.advanceMs(8 * 86400000)
    assert.equal(store.cleanupExpiredSnapshots(7), 1)
    assert.equal(storage.map.has(validKey), false)
})

test('最小可执行快照裁剪：只保留断网演播必需字段', () => {
    const minimal = buildMinimalExecutableCockpit(makeCockpit())
    assert.deepEqual(Object.keys(minimal.workspace).sort(), [
        'bride_name',
        'bride_pinyin',
        'ceremony_status',
        'confirmed_version',
        'groom_name',
        'groom_pinyin',
        'id',
        'live_version',
        'order_id',
        'pad_console_expire_at',
        'program_rev',
        'props_rev',
        'published_version',
        'taboo_alerts',
        'timeline_rev',
        'vip_titles'
    ].sort())
    assert.deepEqual(Object.keys(minimal.program).sort(), [
        'current_live_scene_no',
        'id',
        'is_locked_snapshot',
        'title',
        'version_no'
    ])
    assert.deepEqual(Object.keys(minimal.order).sort(), [
        'id',
        'order_sn',
        'order_status',
        'order_status_text',
        'service_address',
        'service_date'
    ])
    assert.deepEqual(Object.keys(minimal.pad_console).sort(), ['expire_at', 'is_active'])
    assert.equal(minimal.scenes_flat.length, 2)
    assert.equal(minimal.offline_audio_manifest.length, 2)
    assert.equal(minimal.materials.lists.length, 1)

    // 空输入不崩
    const empty = buildMinimalExecutableCockpit(null)
    assert.deepEqual(empty.scenes_flat, [])
    assert.deepEqual(empty.offline_audio_manifest, [])
    assert.equal(empty.program, null)
})

test('安全兜底判定：网络层 / 5xx 允许离线，鉴权与业务拒绝严禁兜底', () => {
    const allowed = [
        { name: 'NETWORK_ERROR', error: { errorCode: 'NETWORK_ERROR', code: -99, message: '网络异常' } },
        { name: 'code -99', error: { code: -99, message: '请求失败' } },
        { name: '500', error: { statusCode: 500, message: '服务异常(500)' } },
        { name: '502', error: { statusCode: 502 } },
        { name: '503', error: { statusCode: 503 } },
        { name: '504', error: { statusCode: 504 } },
        { name: 'request:fail', error: { errMsg: 'request:fail net::ERR_INTERNET_DISCONNECTED' } },
        { name: 'timeout', error: new Error('request timeout') },
        { name: '断网', error: { message: '当前已断网' } }
    ]
    for (const item of allowed) {
        assert.equal(shouldUseOfflineFallback(item.error), true, `${item.name} 应允许离线兜底`)
    }

    const denied = [
        { name: 'TOKEN_EXPIRED', error: { errorCode: 'TOKEN_EXPIRED', code: -1, message: '登录已失效' } },
        { name: '401', error: { statusCode: 401, message: '请先登录' } },
        { name: '403', error: { statusCode: 403, message: '无权访问' } },
        { name: 'relogin', error: { retryStrategy: 'relogin', message: '请重新登录' } },
        {
            name: '口令无效',
            error: { code: 0, statusCode: 200, message: '场控口令无效' }
        },
        {
            name: '口令过期',
            error: { code: 0, statusCode: 200, message: '口令已过期' }
        },
        {
            name: '无权访问',
            error: { code: 0, statusCode: 200, message: '无权访问该订单' }
        },
        {
            name: '订单不存在',
            error: { code: 0, statusCode: 200, message: '订单不存在' }
        },
        { name: '非对象', error: 'boom' },
        { name: '空错误', error: null }
    ]
    for (const item of denied) {
        assert.equal(shouldUseOfflineFallback(item.error), false, `${item.name} 严禁离线兜底`)
    }
})

test('离线就绪必须有可回读的本场版本、相同曲单和全部有效文件', () => {
    const storage = createMemoryStorage()
    const store = createOfflineCockpitStore(storage.adapter, createClock().now)
    const cockpit = makeCockpit()
    const files = { '/uploads/entry.mp3': 'local1', '/uploads/vow.mp3': 'local2' }
    store.saveSnapshot(STAFF_SCOPE, cockpit)
    const cached = store.loadSnapshot(STAFF_SCOPE)
    assert.equal(isOfflineCockpitReady(cached, cockpit, files), true)
    assert.equal(isOfflineCockpitReady(null, cockpit, files), false)
    assert.equal(isOfflineCockpitReady(cached, cockpit, {}), false)
    assert.equal(isOfflineCockpitReady({ ...cached, program_version_no: 2 }, cockpit, files), false)
    assert.equal(
        isOfflineCockpitReady(cached, { ...cockpit, offline_audio_manifest: [] }, files),
        false
    )
    storage.adapter.setSync = () => {
        throw new Error('写满')
    }
    assert.equal(store.saveSnapshot(STAFF_SCOPE, cockpit), null)
})
