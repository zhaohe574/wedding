import test from 'node:test'
import assert from 'node:assert/strict'

import {
    buildSoundpadScopePrefix,
    buildSoundpadTrackCacheKey,
    countCurrentSessionCachedTracks,
    countUniqueManifestTracks,
    createSoundpadSessionController,
    isAudioSourceBelongingToSession,
    resolveStepTargetSceneNo
} from '../utils/soundpad-session.ts'

test('环节推进固定目标编号：3 环节不跳环、不报错', () => {
    const scenes = [{ scene_no: 1 }, { scene_no: 2 }, { scene_no: 3 }]

    // moveNext：1 → 2（必须固定上报 2，绝不能读修改后的 computed 变成 3）
    assert.equal(resolveStepTargetSceneNo(scenes, 1, 'next'), 2)
    // moveNext：2 → 3
    assert.equal(resolveStepTargetSceneNo(scenes, 2, 'next'), 3)
    // moveNext：3 → null（末环节不报错、直接放弃）
    assert.equal(resolveStepTargetSceneNo(scenes, 3, 'next'), null)

    // movePrev：3 → 2（必须固定上报 2，绝不能读修改后的 computed 变成 1）
    assert.equal(resolveStepTargetSceneNo(scenes, 3, 'prev'), 2)
    // movePrev：2 → 1
    assert.equal(resolveStepTargetSceneNo(scenes, 2, 'prev'), 1)
    // movePrev：1 → null
    assert.equal(resolveStepTargetSceneNo(scenes, 1, 'prev'), null)

    // 入参原数组不被修改
    assert.deepEqual(
        scenes.map((s) => s.scene_no),
        [1, 2, 3]
    )
})

test('连续切换两场婚礼：零残音、零缓存串场', () => {
    const revoked = []
    const controller = createSoundpadSessionController({
        revokeUrl: (url) => revoked.push(url)
    })

    // ---- 场次 1：workspaceId=10, version=1, A.mp3 ----
    const seq1 = controller.enterSession({
        padCode: 'ABCD1234',
        workspaceId: 10,
        versionNo: 1,
        initialSceneNo: 1
    })
    assert.equal(controller.isCurrentSession(seq1, 'ABCD1234'), true)

    const manifest1 = [{ audio_url: 'A.mp3' }]
    assert.equal(countUniqueManifestTracks(manifest1), 1)
    assert.equal(countCurrentSessionCachedTracks(manifest1, controller.getBlobMap(), 10, 1), 0)

    assert.equal(controller.setCachedBlob(seq1, 'A.mp3', 'blob:session1-A'), true)
    assert.equal(countCurrentSessionCachedTracks(manifest1, controller.getBlobMap(), 10, 1), 1)

    const source1 = controller.resolvePlayableSource('A.mp3')
    assert.equal(source1.isBlob, true)
    assert.equal(source1.src, 'blob:session1-A')
    controller.setAudioSourceKey(source1.cacheKey)
    assert.equal(controller.isCurrentAudioSourceValid(['A.mp3']), true)

    // ---- 退场：旧 blob 必须被释放 ----
    controller.leaveSession()
    assert.deepEqual(revoked, ['blob:session1-A'])
    assert.deepEqual(controller.getBlobMap(), {})

    // ---- 场次 2：workspaceId=20, version=1, B.mp3 ----
    const seq2 = controller.enterSession({
        padCode: 'EFGH5678',
        workspaceId: 20,
        versionNo: 1,
        initialSceneNo: 1
    })
    assert.notEqual(seq2, seq1)
    assert.equal(controller.isCurrentSession(seq1, 'ABCD1234'), false)

    const manifest2 = [{ audio_url: 'B.mp3' }]
    // 上一场缓存绝不能算进本场就绪数
    assert.equal(countCurrentSessionCachedTracks(manifest2, controller.getBlobMap(), 20, 1), 0)
    assert.equal(controller.getState().audioSourceKey, '')
    assert.equal(controller.isCurrentAudioSourceValid(['B.mp3']), false)

    // 重新起播命中 B.mp3，绝非 A.mp3
    const source2 = controller.resolvePlayableSource('B.mp3')
    assert.equal(source2.cacheKey, buildSoundpadTrackCacheKey(20, 1, 'B.mp3'))
    assert.equal(source2.isBlob, false)
    assert.equal(source2.src, 'B.mp3')
    assert.notEqual(source2.src, 'A.mp3')
    assert.equal(controller.setCachedBlob(seq2, 'B.mp3', 'blob:session2-B'), true)
    assert.equal(controller.resolvePlayableSource('B.mp3').src, 'blob:session2-B')
})

test('同场次版本升级隔离：缓存键不互通', () => {
    const controller = createSoundpadSessionController()
    const seq = controller.enterSession({
        padCode: 'ABCD1234',
        workspaceId: 10,
        versionNo: 1,
        initialSceneNo: 1
    })
    assert.equal(controller.setCachedBlob(seq, 'A.mp3', 'blob:v1-A'), true)

    const manifest = [{ audio_url: 'A.mp3' }]
    assert.equal(countCurrentSessionCachedTracks(manifest, controller.getBlobMap(), 10, 1), 1)
    assert.equal(countCurrentSessionCachedTracks(manifest, controller.getBlobMap(), 10, 2), 0)

    assert.notEqual(
        buildSoundpadTrackCacheKey(10, 1, 'A.mp3'),
        buildSoundpadTrackCacheKey(10, 2, 'A.mp3')
    )
    assert.equal(buildSoundpadScopePrefix(10, 1), 'ws:10:v:1:')
    assert.equal(buildSoundpadScopePrefix(10, 2), 'ws:10:v:2:')
    assert.equal(isAudioSourceBelongingToSession('ws:10:v:1:A.mp3', 10, 2, ['A.mp3']), false)
    assert.equal(isAudioSourceBelongingToSession('ws:10:v:2:A.mp3', 10, 2, ['A.mp3']), true)
    assert.equal(isAudioSourceBelongingToSession('ws:10:v:2:B.mp3', 10, 2, ['A.mp3']), false)
})

test('会话代次防串场：旧 seq 被拒绝且立即释放新 blob', () => {
    const revoked = []
    const controller = createSoundpadSessionController({
        revokeUrl: (url) => revoked.push(url)
    })

    const seq1 = controller.enterSession({
        padCode: 'ABCD1234',
        workspaceId: 10,
        versionNo: 1,
        initialSceneNo: 1
    })

    const seq2 = controller.enterSession({
        padCode: 'EFGH5678',
        workspaceId: 20,
        versionNo: 1,
        initialSceneNo: 1
    })

    assert.equal(controller.isCurrentSession(seq1), false)
    assert.equal(controller.isCurrentSession(seq1, 'ABCD1234'), false)
    assert.equal(controller.isCurrentSession(seq2), true)
    assert.equal(controller.isCurrentSession(seq2, 'EFGH5678'), true)
    assert.equal(controller.isCurrentSession(seq2, 'ABCD1234'), false)

    // 旧 seq 写入被拒绝，并立即释放新传入的 blob URL
    assert.equal(controller.setCachedBlob(seq1, 'A.mp3', 'blob:stale'), false)
    assert.deepEqual(revoked, ['blob:stale'])
    assert.deepEqual(controller.getBlobMap(), {})

    // 退场后旧 seq 同样失效
    const seq3 = controller.leaveSession()
    assert.equal(controller.isCurrentSession(seq2), false)
    assert.equal(controller.isCurrentSession(seq3), true)
    assert.equal(controller.setCachedBlob(seq2, 'B.mp3', 'blob:stale-2'), false)
    assert.deepEqual(revoked, ['blob:stale', 'blob:stale-2'])
})

test('step 固定目标编号：控制器内推进不跳环', () => {
    const controller = createSoundpadSessionController()
    controller.enterSession({
        padCode: 'ABCD1234',
        workspaceId: 10,
        versionNo: 1,
        initialSceneNo: 1
    })
    const scenes = [{ scene_no: 1 }, { scene_no: 2 }, { scene_no: 3 }]

    const first = controller.step(scenes, 'next')
    assert.deepEqual(first, { changed: true, targetSceneNo: 2, previousSceneNo: 1 })

    const second = controller.step(scenes, 'next')
    assert.deepEqual(second, { changed: true, targetSceneNo: 3, previousSceneNo: 2 })

    const third = controller.step(scenes, 'next')
    assert.deepEqual(third, { changed: false, targetSceneNo: null, previousSceneNo: 3 })

    const back = controller.step(scenes, 'prev')
    assert.deepEqual(back, { changed: true, targetSceneNo: 2, previousSceneNo: 3 })
})

test('去重统计：空 URL 与重复 URL 不计入曲目数', () => {
    assert.equal(
        countUniqueManifestTracks([
            { audio_url: 'A.mp3' },
            { audio_url: 'A.mp3' },
            { audio_url: '  ' },
            {},
            { audio_url: 'B.mp3' }
        ]),
        2
    )
})
