/**
 * 现场互动控制台纯逻辑助手（不依赖 Vue / uni 运行时，便于单测与复用）。
 */
import {
    getDefaultInteractGameConfig,
    getInteractGameMeta,
    normalizeInteractGameType
} from '@/api/wedding-interact'
import type {
    BlessingDisplayMode,
    InteractGameType,
    InteractJoinMode,
    InteractRecordItemDto,
    InteractRoundDto,
    InteractSkinTheme,
    LuckyDrawMode,
    RedPacketRainTheme,
    RpsAdvanceRule
} from '@/api/wedding-interact'

/** 规范化大屏地址路径，保证 `/pc/wedding-screen` 携带尾斜杠 `/pc/wedding-screen/`。 */
export function normalizeWeddingScreenPath(rawUrl: string): string {
    const raw = String(rawUrl || '').trim()
    if (!raw) return ''
    return raw.replace(/(\/pc\/wedding-screen)(?=($|[?#]))/i, '$1/')
}

/** 将原始投屏地址解析为完整可打开的 http(s) 链接。 */
export function resolveInteractPublicUrl(rawUrl: string, domainFallback?: string): string {
    const raw = normalizeWeddingScreenPath(rawUrl)
    if (!raw) return ''
    if (/^https?:\/\//i.test(raw)) return raw
    const domain = String(domainFallback || '')
        .trim()
        .replace(/\/+$/, '')
    if (!domain || !/^https?:\/\//i.test(domain)) return raw
    if (raw.startsWith('/')) return `${domain}${raw}`
    return `${domain}/${raw}`
}

/** 解析大屏投屏链接（保证 `/pc/wedding-screen/` 尾斜杠）。 */
export function resolveInteractScreenUrl(rawUrl: string, domainFallback?: string): string {
    return resolveInteractPublicUrl(normalizeWeddingScreenPath(rawUrl), domainFallback)
}

export const POLL_BACKOFF_DELAYS = [2000, 4000, 8000, 15000] as const
export const POLL_PAUSE_FAIL_THRESHOLD = 4

/** 根据连续失败次数计算下次退避轮询间隔（ms）。 */
export function nextPollBackoffDelay(failCount: number): number {
    const idx = Math.max(0, Math.min(POLL_BACKOFF_DELAYS.length - 1, Math.floor(Number(failCount) || 0)))
    return POLL_BACKOFF_DELAYS[idx]
}

/**
 * 校验状态版本号单调递增，避免旧 HTTP/WS 响应回退阶段或覆盖新状态。
 * `allowReset` 仅在切模式或清空彩排时放行。
 */
export function shouldAcceptStateUpdate(
    incomingRev: number | null | undefined,
    currentRev: number,
    allowReset = false
): boolean {
    if (allowReset) return true
    if (incomingRev == null) return true
    const next = Number(incomingRev)
    if (!Number.isFinite(next)) return true
    if (currentRev > 0 && next < currentRev) return false
    return true
}

export const INTERACT_SKIN_THEMES: ReadonlyArray<{
    key: InteractSkinTheme
    label: string
    swatch: string
}> = [
    { key: 'red_gold', label: '红金盛典', swatch: '#b92b27' },
    { key: 'champagne_gold', label: '香槟鎏金', swatch: '#cfa760' },
    { key: 'ivory_pearl', label: '象牙珍珠', swatch: '#dfd5c5' },
    { key: 'starry_navy', label: '星夜深蓝', swatch: '#284575' },
    { key: 'emerald_palace', label: '翡翠宫殿', swatch: '#216e57' },
    { key: 'rose_velvet', label: '玫瑰丝绒', swatch: '#9c3c57' }
]

export const INTERACT_JOIN_MODES: ReadonlyArray<{
    key: InteractJoinMode
    label: string
}> = [
    { key: 'profile_first', label: '资料入场' },
    { key: 'quick_join', label: '极速入场' }
]

export function skinThemeLabel(theme?: string): string {
    const hit = INTERACT_SKIN_THEMES.find((item) => item.key === String(theme || ''))
    return hit ? hit.label : '红金盛典'
}

export function joinModeLabel(mode?: string): string {
    const hit = INTERACT_JOIN_MODES.find((item) => item.key === String(mode || ''))
    return hit ? hit.label : '资料入场'
}

export const LUCKY_DRAW_MODES: ReadonlyArray<{
    key: LuckyDrawMode
    label: string
    desc: string
}> = [
    { key: 'avatar_galaxy', label: '头像星河', desc: '大屏头像聚光抽奖' },
    { key: 'table_no', label: '幸运桌号', desc: '全桌同庆抽桌号' },
    { key: 'blind_box', label: '烫金盲盒', desc: '逐个翻开礼盒揭晓' }
]

export const RED_PACKET_RAIN_THEMES: ReadonlyArray<{
    key: RedPacketRainTheme
    label: string
}> = [
    { key: 'red_packet', label: '喜庆红包雨' },
    { key: 'wedding_candy', label: '甜蜜喜糖雨' }
]

export const HEARTBEAT_TARGET_PRESETS: ReadonlyArray<{
    sec: string
    label: string
    targetMs: number
}> = [
    { sec: '5.20', label: '5.20s', targetMs: 5200 },
    { sec: '9.99', label: '9.99s', targetMs: 9990 },
    { sec: '13.14', label: '13.14s', targetMs: 13140 }
]

export const RPS_ADVANCE_RULES: ReadonlyArray<{
    key: RpsAdvanceRule
    label: string
}> = [
    { key: 'win_or_draw', label: '赢和平晋级' },
    { key: 'win_only', label: '仅赢晋级' }
]

export const BLESSING_DISPLAY_MODES: ReadonlyArray<{
    key: BlessingDisplayMode
    label: string
}> = [
    { key: 'mixed', label: '混合上墙' },
    { key: 'danmaku', label: '纯弹幕' },
    { key: 'card_wall', label: '卡片墙' }
]

export function rpsMoveLabel(move?: string): string {
    const m = String(move || '').toLowerCase()
    if (m === 'rock') return '✊ 石头'
    if (m === 'scissors') return '✌️ 剪刀'
    if (m === 'paper') return '🖐 布'
    return ''
}

export function computeHeartbeatTiming(targetSecInput: string | number): {
    target_ms: number
    blind_after_ms: number
    max_window_ms: number
    duration_sec: number
} | null {
    const sec = Number(targetSecInput)
    if (!Number.isFinite(sec) || sec < 3 || sec > 60) return null
    const target_ms = Math.round(sec * 1000)
    const blind_after_ms = Math.min(3000, Math.max(1500, Math.floor(target_ms * 0.3)))
    const max_window_ms = target_ms + 8000
    const duration_sec = Math.min(70, Math.max(8, Math.ceil(max_window_ms / 1000)))
    return { target_ms, blind_after_ms, max_window_ms, duration_sec }
}

export function luckyDrawModeLabel(mode?: string): string {
    const hit = LUCKY_DRAW_MODES.find((item) => item.key === String(mode || ''))
    return hit ? hit.label : '头像星河'
}

export function rainThemeLabel(theme?: string): string {
    const hit = RED_PACKET_RAIN_THEMES.find((item) => item.key === String(theme || ''))
    return hit ? hit.label : '喜庆红包雨'
}

/** 解析轮次的多游戏配置对象（兼容对象与 JSON 字符串，补齐默认值）。 */
export function parseRoundGameConfig(
    round?: Pick<InteractRoundDto, 'game_type' | 'game_config' | 'game_config_json'> | null
): Record<string, any> {
    const gameType = normalizeInteractGameType(round?.game_type)
    const defaults = getDefaultInteractGameConfig(gameType)
    let raw: Record<string, any> | null = null
    if (round?.game_config && typeof round.game_config === 'object') {
        raw = round.game_config as Record<string, any>
    } else if (typeof round?.game_config_json === 'string' && round.game_config_json.trim()) {
        try {
            const parsed = JSON.parse(round.game_config_json)
            if (parsed && typeof parsed === 'object') raw = parsed
        } catch {
            // ignore
        }
    }
    return { ...defaults, ...(raw || {}) }
}

/** 格式化轮次规格摘要（适配无倒计时抽奖与竞速游戏）。 */
export function formatRoundSpecText(round: InteractRoundDto): string {
    const gameType = normalizeInteractGameType(round.game_type)
    const meta = getInteractGameMeta(gameType)
    const cfg = parseRoundGameConfig(round)
    const parts: string[] = [meta.shortLabel]
    if (gameType === 'lucky_draw') {
        const mode = String(cfg.draw_mode || 'avatar_galaxy')
        if (mode === 'table_no') {
            parts.push(`幸运桌号(${Number(cfg.table_count || 30)}桌)`)
        } else if (mode === 'blind_box') {
            parts.push(`烫金盲盒(${Number(cfg.box_count || 9)}盒)`)
        } else {
            parts.push('头像星河')
        }
    } else if (gameType === 'red_packet_rain') {
        parts.push(String(cfg.rain_theme) === 'wedding_candy' ? '喜糖主题' : '红包主题')
        parts.push(`${round.duration_sec}秒`)
    } else if (gameType === 'heartbeat_stop') {
        const targetSec = (Number(cfg.target_ms || 13140) / 1000).toFixed(2)
        parts.push(`目标${targetSec}s`)
        parts.push(`${round.duration_sec}秒`)
    } else if (gameType === 'rps_knockout') {
        parts.push(String(cfg.advance_rule) === 'win_only' ? '仅赢晋级' : '赢/平晋级')
        parts.push(`${Number(cfg.choice_sec || 8)}s/局`)
    } else if (gameType === 'blessing_wall') {
        const modeMap: Record<string, string> = {
            danmaku: '纯弹幕',
            card_wall: '卡片墙',
            mixed: '混合墙'
        }
        parts.push(modeMap[String(cfg.display_mode || 'mixed')] || '混合墙')
        if (cfg.allow_photo) parts.push('可发合影')
    } else if (!meta.isUntimed) {
        parts.push(`${round.duration_sec}秒`)
    } else {
        parts.push('主持推进')
    }
    parts.push(`${round.winner_limit}名`)
    if (round.prize_name) parts.push(round.prize_name)
    return parts.join(' · ')
}

/** 根据游戏类型与 detail 格式化成绩/摘要文本。 */
export function formatGameScoreText(
    score: number,
    gameType?: string,
    detail?: Record<string, unknown> | null
): string {
    const gt = normalizeInteractGameType(gameType)
    const d = detail && typeof detail === 'object' ? detail : null
    if (gt === 'lucky_draw') return '幸运中奖'
    if (gt === 'red_packet_rain') return `${score} 福气`
    if (gt === 'heartbeat_stop') {
        if (d && d.elapsed_ms != null) {
            const sec = (Number(d.elapsed_ms) / 1000).toFixed(3)
            const diff = (Number(d.diff_ms ?? 0) / 1000).toFixed(3)
            return `${sec}s · 误差${diff}s`
        }
        if (score > 0 && score <= 1000000) {
            const diff = ((1000000 - score) / 1000).toFixed(3)
            return `误差 ${diff}s`
        }
        return '未定格'
    }
    if (gt === 'rps_knockout') {
        if (d && d.survived_rounds != null) {
            return `存活 ${Number(d.survived_rounds)} 局`
        }
        const approx = Math.max(0, Math.floor(score / 100))
        return approx > 0 ? `存活 ${approx} 局` : '已参与'
    }
    if (gt === 'blessing_wall') {
        return '弹幕锦鲤'
    }
    return `${score} 次`
}

/** 校验轮次表单参数（支持按多游戏类型动态校验时长与游戏参数）。 */
export function validateRoundForm(input: {
    title: string
    prize_name?: string
    game_type?: InteractGameType | string
    duration_sec: string | number
    winner_limit: string | number
    draw_mode?: string
    table_count?: string | number
    exclude_table_nos?: string | number[]
    box_count?: string | number
    rain_theme?: string
    enable_bomb?: boolean
    combo_threshold?: string | number
    target_sec?: string | number
    blind_after_sec?: string | number
    host_mode?: string
    choice_sec?: string | number
    advance_rule?: string
    max_sub_rounds?: string | number
    display_mode?: string
    allow_photo?: boolean
    cooldown_sec?: string | number
    game_config?: Record<string, unknown>
}):
    | {
          ok: true
          value: {
              title: string
              prize_name: string
              game_type: InteractGameType
              duration_sec: number
              winner_limit: number
              game_config: Record<string, unknown>
          }
      }
    | { ok: false; message: string } {
    const title = String(input.title || '').trim()
    if (!title) {
        return { ok: false, message: '请填写轮次名称' }
    }
    const gameType = normalizeInteractGameType(input.game_type)
    const meta = getInteractGameMeta(gameType)
    let duration = 0
    if (!meta.isUntimed && gameType !== 'heartbeat_stop') {
        duration = Number(input.duration_sec)
        const minD = Math.max(1, meta.minDurationSec || 5)
        const maxD = Math.max(minD, meta.maxDurationSec || 180)
        if (!Number.isInteger(duration) || duration < minD || duration > maxD) {
            return { ok: false, message: `时长需为 ${minD} 至 ${maxD} 秒的整数` }
        }
    }
    if (gameType === 'light_together') {
        return { ok: true, value: { title, game_type: gameType, game_config: { target_percent: 80 }, prize_name: '', duration_sec: 0, winner_limit: 0 } }
    }
    const winnerLimit = Number(input.winner_limit)
    if (!Number.isInteger(winnerLimit) || winnerLimit < 1 || winnerLimit > 20) {
        return { ok: false, message: '中奖名额需为 1 至 20 的整数' }
    }

    const baseCfg = {
        ...getDefaultInteractGameConfig(gameType),
        ...(input.game_config && typeof input.game_config === 'object' ? input.game_config : {})
    }
    let gameConfig: Record<string, unknown> = { ...baseCfg }

    if (gameType === 'lucky_draw') {
        const rawMode = String(input.draw_mode ?? baseCfg.draw_mode ?? 'avatar_galaxy')
        const drawMode: LuckyDrawMode =
            rawMode === 'table_no' || rawMode === 'blind_box' ? rawMode : 'avatar_galaxy'
        const tableCount = Number(input.table_count ?? baseCfg.table_count ?? 30)
        if (drawMode === 'table_no' && (!Number.isInteger(tableCount) || tableCount < 2 || tableCount > 200)) {
            return { ok: false, message: '宴席桌数需为 2 至 200 的整数' }
        }
        const boxCount = Number(input.box_count ?? baseCfg.box_count ?? 9)
        if (drawMode === 'blind_box' && (!Number.isInteger(boxCount) || boxCount < 3 || boxCount > 16)) {
            return { ok: false, message: '盲盒数量需为 3 至 16 的整数' }
        }
        let excludeTables: number[] = []
        const rawEx = input.exclude_table_nos ?? baseCfg.exclude_table_nos
        if (Array.isArray(rawEx)) {
            excludeTables = rawEx
                .map((n) => Math.floor(Number(n)))
                .filter((n) => Number.isFinite(n) && n >= 1 && n <= 200)
        } else if (typeof rawEx === 'string' && rawEx.trim()) {
            excludeTables = rawEx
                .split(/[,，\s]+/)
                .map((s) => Math.floor(Number(s.trim())))
                .filter((n) => Number.isFinite(n) && n >= 1 && n <= 200)
        }
        excludeTables = Array.from(new Set(excludeTables))
        gameConfig = {
            draw_mode: drawMode,
            table_count: Number.isInteger(tableCount) ? Math.min(200, Math.max(2, tableCount)) : 30,
            exclude_table_nos: excludeTables,
            box_count: Number.isInteger(boxCount) ? Math.min(16, Math.max(3, boxCount)) : 9
        }
    } else if (gameType === 'red_packet_rain') {
        const rawTheme = String(input.rain_theme ?? baseCfg.rain_theme ?? 'red_packet')
        const rainTheme: RedPacketRainTheme = rawTheme === 'wedding_candy' ? 'wedding_candy' : 'red_packet'
        const enableBomb =
            typeof input.enable_bomb === 'boolean' ? input.enable_bomb : Boolean(baseCfg.enable_bomb ?? true)
        const comboThreshold = Number(input.combo_threshold ?? baseCfg.combo_threshold ?? 8)
        if (!Number.isInteger(comboThreshold) || comboThreshold < 3 || comboThreshold > 20) {
            return { ok: false, message: '连击双倍阈值需为 3 至 20 的整数' }
        }
        gameConfig = {
            rain_theme: rainTheme,
            enable_bomb: enableBomb,
            combo_threshold: comboThreshold
        }
    } else if (gameType === 'heartbeat_stop') {
        const timing = computeHeartbeatTiming(
            input.target_sec ?? Number(baseCfg.target_ms || 13140) / 1000
        )
        if (!timing) {
            return { ok: false, message: '目标秒数需在 3.00 至 60.00 秒之间' }
        }
        const visibleMs = input.blind_after_sec == null ? timing.blind_after_ms : Math.round(Number(input.blind_after_sec) * 1000)
        if (!Number.isFinite(visibleMs) || visibleMs < 1000 || visibleMs > timing.target_ms - 1000) {
            return { ok: false, message: '显示时长至少 1 秒，并为盲数留出至少 1 秒' }
        }
        duration = timing.duration_sec
        gameConfig = {
            target_ms: timing.target_ms,
            blind_after_ms: visibleMs,
            max_window_ms: timing.max_window_ms
        }
    } else if (gameType === 'rps_knockout') {
        const choiceSec = Number(input.choice_sec ?? baseCfg.choice_sec ?? 8)
        if (!Number.isInteger(choiceSec) || choiceSec < 5 || choiceSec > 15) {
            return { ok: false, message: '每局出招时长需为 5 至 15 秒的整数' }
        }
        const maxSubRounds = Number(input.max_sub_rounds ?? baseCfg.max_sub_rounds ?? 8)
        if (!Number.isInteger(maxSubRounds) || maxSubRounds < 2 || maxSubRounds > 15) {
            return { ok: false, message: '最大局数需为 2 至 15 的整数' }
        }
        const rawRule = String(input.advance_rule ?? baseCfg.advance_rule ?? 'win_or_draw')
        const advanceRule: RpsAdvanceRule = rawRule === 'win_only' ? 'win_only' : 'win_or_draw'
        gameConfig = {
            choice_sec: choiceSec,
            advance_rule: advanceRule,
            max_sub_rounds: maxSubRounds,
            host_mode: input.host_mode === 'auto_random' || (!input.host_mode && baseCfg.host_mode === 'auto_random') ? 'auto_random' : 'manual'
        }
    } else if (gameType === 'blessing_wall') {
        const cooldownSec = Number(input.cooldown_sec ?? baseCfg.cooldown_sec ?? 5)
        if (!Number.isInteger(cooldownSec) || cooldownSec < 2 || cooldownSec > 30) {
            return { ok: false, message: '发言冷却需为 2 至 30 秒的整数' }
        }
        const rawMode = String(input.display_mode ?? baseCfg.display_mode ?? 'mixed')
        const displayMode: BlessingDisplayMode =
            rawMode === 'danmaku' || rawMode === 'card_wall' ? rawMode : 'mixed'
        const allowPhoto =
            typeof input.allow_photo === 'boolean' ? input.allow_photo : Boolean(baseCfg.allow_photo ?? true)
        gameConfig = {
            allow_photo: allowPhoto,
            display_mode: displayMode,
            cooldown_sec: cooldownSec,
            preset_blessings: Array.isArray(baseCfg.preset_blessings) ? baseCfg.preset_blessings : []
        }
    }

    return {
        ok: true,
        value: {
            title,
            prize_name: String(input.prize_name || '').trim(),
            game_type: gameType,
            duration_sec: duration,
            winner_limit: winnerLimit,
            game_config: gameConfig
        }
    }
}

/** 仅保留最多 4 位数字领奖码。 */
export function sanitizeClaimCode(raw: string): string {
    return String(raw || '')
        .replace(/\D+/g, '')
        .slice(0, 4)
}

/** 核销人类型中文标签。 */
export function verifierTypeLabel(type?: string): string {
    const t = String(type || '').toLowerCase()
    if (t === 'staff') return '服务人员'
    if (t === 'admin') return '管理员'
    if (t === 'pad' || t === 'console' || t === 'screen') return '导播端'
    return ''
}

/** 导播主控台「复制链接 + 场控口令」微信发送文案。 */
export function buildConsoleShareText(params: {
    coupleNames: string
    serviceDate?: string
    consoleUrl: string
    padCode?: string
    padExpireText?: string
}): string {
    const name = String(params.coupleNames || '').trim() || '婚礼现场'
    const lines: string[] = []
    lines.push(`【现场互动 · 导播主控台】${name}${params.serviceDate ? `（${params.serviceDate}）` : ''}`)
    lines.push(`主控台：${params.consoleUrl}`)
    const code = String(params.padCode || '').trim()
    if (code) {
        lines.push(`场控码：${code}${params.padExpireText ? `（有效至 ${params.padExpireText}）` : ''}`)
        lines.push('打开主控台后输入场控码即可控场投屏')
    } else {
        lines.push('场控码：尚未生成，请先在小程序控制台生成 8 位场控码')
    }
    return lines.join('\n')
}

/** 只读副屏投屏链接分享文案。 */
export function buildSlaveLinkShareText(label: string, coupleNames: string, url: string): string {
    const name = String(coupleNames || '').trim() || '婚礼现场'
    return `【现场互动 · ${label}】${name}\n免口令直接打开：${url}`
}

/** 当前筛选的中奖名单一键汇总文本。 */
export function buildWinnersSummaryText(params: {
    coupleNames: string
    modeLabel: string
    roundTitle: string
    records: InteractRecordItemDto[]
    roundMap: Record<number, InteractRoundDto>
}): string {
    const name = String(params.coupleNames || '').trim() || '婚礼现场'
    const records = Array.isArray(params.records) ? params.records : []
    const lines: string[] = []
    lines.push(`【现场互动 · 中奖名单】${name} · ${params.modeLabel} · ${params.roundTitle}`)
    if (records.length === 0) {
        lines.push('暂无记录')
        return lines.join('\n')
    }
    records.forEach((row, idx) => {
        const round = params.roundMap[Number(row.round_id)]
        const roundTitle = row.round_title || round?.title || `第${round?.round_no || ''}轮`
        const gameType = normalizeInteractGameType(row.game_type || round?.game_type)
        const gameLabel = getInteractGameMeta(gameType).shortLabel
        const nickname = String(row.guest?.display_nickname || '').trim() || '幸运宾客'
        const score = Number((row as any).score ?? (row as any).final_count ?? 0)
        const scoreText = formatGameScoreText(score, gameType, row.detail)
        const rank = Number(row.winner_rank_no || row.raw_rank_no || 0)
        if (Number(row.is_winner) === 1) {
            const prize = row.prize_name || round?.prize_name || '奖品'
            const status = Number(row.prize_status) === 1 ? '已核销' : '待核销'
            lines.push(
                `${idx + 1}. ${nickname} · 第${rank}名 · ${scoreText} · ${prize} · 领奖码 ${row.claim_code || '—'} · ${status}（${roundTitle}·${gameLabel}）`
            )
        } else {
            lines.push(
                `${idx + 1}. ${nickname} · 第${rank || '-'}名 · ${scoreText} · 未中奖（${roundTitle}·${gameLabel}）`
            )
        }
    })
    return lines.join('\n')
}

export interface ConsolePhaseClock {
    label: string
    seconds: number
    valueText: string
}

/**
 * 根据阶段与 meta 时间戳计算倒计时 / 剩余秒数展示值。
 */
export function computeConsolePhaseClock(
    phase: string,
    meta: Record<string, any> | null,
    nowMs: number
): ConsolePhaseClock {
    const p = String(phase || '').toLowerCase()
    const m = meta || {}
    const now = Number.isFinite(Number(nowMs)) ? Number(nowMs) : 0
    const toMs = (v: unknown) => {
        const n = Number(v)
        return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0
    }
    const countdownStart = toMs(m.countdown_start_ms)
    const roundStart = toMs(m.round_start_ms)
    const roundEnd = toMs(m.round_end_ms)
    const settleAt = toMs(m.settle_at_ms)
    const durationSec = toMs(m.duration_sec)

    if (p === 'countdown' || p === 'preparing') {
        const end = roundStart > 0 ? roundStart : countdownStart > 0 ? countdownStart + 3000 : 0
        const remainMs = end > 0 ? Math.max(0, end - now) : 0
        const sec = Math.max(0, Math.ceil(remainMs / 1000))
        return { label: '倒计时', seconds: sec, valueText: `${sec}` }
    }
    if (p === 'running') {
        const end = roundEnd > 0 ? roundEnd : roundStart > 0 && durationSec > 0 ? roundStart + durationSec * 1000 : 0
        const remainMs = end > 0 ? Math.max(0, end - now) : 0
        const sec = Math.max(0, Math.ceil(remainMs / 1000))
        return { label: '剩余', seconds: sec, valueText: `${sec}` }
    }
    if (p === 'draining' || p === 'settling' || p === 'locked') {
        const end = settleAt > 0 ? settleAt : roundEnd > 0 ? roundEnd + 2500 : 0
        const remainMs = end > 0 ? Math.max(0, end - now) : 0
        const sec = Math.max(0, Math.ceil(remainMs / 1000))
        return { label: '结算中', seconds: sec, valueText: `${sec}` }
    }
    return { label: '', seconds: 0, valueText: '' }
}

/** 阶段中文徽章。 */
export function consolePhaseLabel(phase: string, gameType?: string): string {
    const p = String(phase || '').toLowerCase()
    const gt = normalizeInteractGameType(gameType)
    if (gt === 'lucky_draw') {
        if (p === 'waiting') return '待抽奖'
        if (p === 'running') return '星河滚屏中'
        if (p === 'finished') return '已开奖'
    }
    if (gt === 'red_packet_rain' && p === 'running') {
        return '抢红包中'
    }
    if (gt === 'heartbeat_stop' && p === 'running') {
        return '盲数卡点中'
    }
    if (gt === 'rps_knockout') {
        if (p === 'waiting') return '待开战'
        if (p === 'running') return '猜拳淘汰中'
        if (p === 'finished') return '已决出王者'
    }
    if (gt === 'blessing_wall') {
        if (p === 'waiting') return '待开墙'
        if (p === 'running') return '祝福上墙中'
        if (p === 'finished') return '已抓锦鲤'
    }
    const map: Record<string, string> = {
        waiting: '待开赛',
        initializing: '初始化',
        preparing: '准备中',
        countdown: '倒计时',
        running: '摇动中',
        draining: '收尾统计',
        settling: '结算中',
        locked: '已锁定',
        finished: '已完赛',
        cancelled: '已作废',
        anomaly: '异常终止'
    }
    return map[p] || '待开赛'
}

/** 轮次状态中文标签。 */
export function consoleRoundStatusLabel(status: string): string {
    const map: Record<string, string> = {
        waiting: '待开赛',
        preparing: '准备中',
        countdown: '倒计时',
        running: '进行中',
        draining: '统计中',
        settling: '结算中',
        finished: '已完赛',
        cancelled: '已作废',
        anomaly: '异常'
    }
    return map[String(status || '').toLowerCase()] || '待开赛'
}
