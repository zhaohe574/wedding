/**
 * 婚礼现场互动 · 轮次级多游戏共享契约（唯一事实源）。
 *
 * 约束：禁止使用 TS enum 与参数属性，确保 Node 原生 type-stripping 与三端构建均可直接加载。
 */

export const INTERACT_GAME_TYPES = [
    'shake',
    'red_packet_rain',
    'heartbeat_stop',
    'lucky_draw',
    'blessing_wall',
    'rps_knockout',
    'light_together'
] as const

export type InteractGameType = (typeof INTERACT_GAME_TYPES)[number]

export type InteractGameEngineKind = 'score' | 'host_driven' | 'stream_wall'

export type LuckyDrawMode = 'avatar_galaxy' | 'table_no' | 'blind_box'

/** 以服务端确认开奖的时刻为起点，手机与舞台共用同一揭晓节奏。 */
export function drawRevealOffsetMs(index: number): number {
    return 850 + Math.min(Math.max(0, index), 15) * 360
}
export type RedPacketRainTheme = 'red_packet' | 'wedding_candy'
export type RpsMove = 'rock' | 'paper' | 'scissors'
export type RpsAdvanceRule = 'win_only' | 'win_or_draw'
export type RpsHostMode = 'manual' | 'auto_random'
export type BlessingDisplayMode = 'danmaku' | 'card_wall' | 'mixed'

/** 未标版本的历史轮次继续沿用原计分和报名规则。 */
export interface InteractRuleVersion {
    rules_version?: 12
}

export interface LightTogetherConfig extends InteractRuleVersion {
    target_percent: number
}

export interface LightTogetherState {
    light_count: number
    target: number
    revealed_at_ms?: number
    sent?: boolean
}

export interface RainHit {
    id: number
    elapsed_ms: number
}

export type InteractShowAction =
    | { game_type: 'light_together'; action: 'light_send' | 'light_reveal' }
    | { game_type: 'rps_knockout'; action: 'rps_predict'; sub_round_no: number; move: RpsMove }
    | { game_type: 'blessing_wall'; action: 'blessing_focus'; blessing_id: number }
    | { game_type: 'red_packet_rain'; action: 'rain_report'; hits: RainHit[]; is_final?: boolean | number }

export interface ShakeGameConfig extends InteractRuleVersion {
    [key: string]: unknown
}

export interface RedPacketRainGameConfig extends InteractRuleVersion {
    rain_theme: RedPacketRainTheme
    enable_bomb: boolean
    combo_threshold: number
    /** 开赛后由服务端下发，依次为普通、金色、金喜蛋、酸柠檬。 */
    drops?: string
    duration_ms?: number
}

export interface HeartbeatStopGameConfig extends InteractRuleVersion {
    target_ms: number
    blind_after_ms: number
    max_window_ms: number
}

export interface LuckyDrawGameConfig extends InteractRuleVersion {
    draw_mode: LuckyDrawMode
    table_count: number
    exclude_table_nos: number[]
    box_count: number
}

export interface RpsKnockoutGameConfig extends InteractRuleVersion {
    choice_sec: number
    advance_rule: RpsAdvanceRule
    max_sub_rounds: number
    host_mode: RpsHostMode
}

export interface BlessingWallGameConfig extends InteractRuleVersion {
    allow_photo: boolean
    display_mode: BlessingDisplayMode
    cooldown_sec: number
    preset_blessings: string[]
}

export type InteractGameConfig =
    | LightTogetherConfig
    | ShakeGameConfig
    | RedPacketRainGameConfig
    | HeartbeatStopGameConfig
    | LuckyDrawGameConfig
    | RpsKnockoutGameConfig
    | BlessingWallGameConfig
    | Record<string, unknown>

export interface InteractGameMeta {
    type: InteractGameType
    label: string
    shortLabel: string
    subtitle: string
    sceneTag: string
    engineKind: InteractGameEngineKind
    defaultDurationSec: number
    minDurationSec: number
    maxDurationSec: number
    /** true 表示由主持人手动开奖/推进，无固定竞速倒计时 */
    isUntimed: boolean
    defaultWinnerLimit: number
    badgeColor: string
    implemented: boolean
}

export const DEFAULT_BLESSING_PRESETS: readonly string[] = [
    '新婚快乐，百年好合！',
    '永结同心，白头偕老！',
    '执子之手，与子偕老！',
    '郎才女貌，天作之合！',
    '甜甜蜜蜜，早生贵子！',
    '今生今世，幸福美满！'
]

export const INTERACT_GAME_META: Record<InteractGameType, InteractGameMeta> = {
    shake: {
        type: 'shake',
        label: '摇一摇竞速',
        shortLabel: '摇一摇',
        subtitle: '握稳手机，轻快摇动，向前一名发起挑战',
        sceneTag: '经典热场',
        engineKind: 'score',
        defaultDurationSec: 30,
        minDurationSec: 5,
        maxDurationSec: 180,
        isUntimed: false,
        defaultWinnerLimit: 6,
        badgeColor: '#d97706',
        implemented: true
    },
    lucky_draw: {
        type: 'lucky_draw',
        label: '大屏星河抽奖',
        shortLabel: '星河抽奖',
        subtitle: '头像星河 / 幸运桌号 / 烫金盲盒三合一纯运气开奖',
        sceneTag: '压轴大奖',
        engineKind: 'host_driven',
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        isUntimed: true,
        defaultWinnerLimit: 3,
        badgeColor: '#dc2626',
        implemented: true
    },
    red_packet_rain: {
        type: 'red_packet_rain',
        label: '红包雨 / 喜糖雨',
        shortLabel: '红包雨',
        subtitle: '点好礼攒连击，避开酸柠檬，最后八秒迎接黄金雨',
        sceneTag: '全民爽玩',
        engineKind: 'score',
        defaultDurationSec: 30,
        minDurationSec: 10,
        maxDurationSec: 120,
        isUntimed: false,
        defaultWinnerLimit: 6,
        badgeColor: '#e11d48',
        implemented: true
    },
    heartbeat_stop: {
        type: 'heartbeat_stop',
        label: '13.14秒心动卡点',
        shortLabel: '心动卡点',
        subtitle: '3秒后盲数定格目标秒数，误差最小胜出、老少平等',
        sceneTag: '宴席间隙',
        engineKind: 'score',
        defaultDurationSec: 22,
        minDurationSec: 8,
        maxDurationSec: 70,
        isUntimed: false,
        defaultWinnerLimit: 5,
        badgeColor: '#db2777',
        implemented: true
    },
    rps_knockout: {
        type: 'rps_knockout',
        label: '新人猜拳挑战',
        shortLabel: '挑战新人',
        subtitle: '选一张手势牌，和新人一起揭晓胜负',
        sceneTag: '主舞台高潮',
        engineKind: 'host_driven',
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        isUntimed: true,
        defaultWinnerLimit: 3,
        badgeColor: '#7c3aed',
        implemented: true
    },
    light_together: {
        type: 'light_together',
        label: '点亮此刻',
        shortLabel: '点亮此刻',
        subtitle: '轻触送出一束光，和全场一起点亮新人合影',
        sceneTag: '全场合作',
        engineKind: 'host_driven',
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 0,
        isUntimed: true,
        defaultWinnerLimit: 0,
        badgeColor: '#c69a58',
        implemented: true
    },
    blessing_wall: {
        type: 'blessing_wall',
        label: '浪漫祝福弹幕墙',
        shortLabel: '祝福弹幕墙',
        subtitle: '宾客实时送上新婚祝福，主持人随时定格弹幕抓锦鲤',
        sceneTag: '入场暖场',
        engineKind: 'stream_wall',
        defaultDurationSec: 0,
        minDurationSec: 0,
        maxDurationSec: 3600,
        isUntimed: true,
        defaultWinnerLimit: 3,
        badgeColor: '#059669',
        implemented: true
    }
}

export const INTERACT_GAME_LIST: readonly InteractGameMeta[] = [
    INTERACT_GAME_META.shake,
    INTERACT_GAME_META.lucky_draw,
    INTERACT_GAME_META.red_packet_rain,
    INTERACT_GAME_META.heartbeat_stop,
    INTERACT_GAME_META.rps_knockout,
    INTERACT_GAME_META.blessing_wall,
    INTERACT_GAME_META.light_together
]

export function normalizeInteractGameType(raw: unknown): InteractGameType {
    const val = String(raw || '').trim().toLowerCase()
    if ((INTERACT_GAME_TYPES as readonly string[]).includes(val)) {
        return val as InteractGameType
    }
    return 'shake'
}

export function getInteractGameMeta(raw: unknown): InteractGameMeta {
    return INTERACT_GAME_META[normalizeInteractGameType(raw)]
}

export function getDefaultInteractGameConfig(raw: unknown): Record<string, unknown> {
    const type = normalizeInteractGameType(raw)
    switch (type) {
        case 'light_together':
            return { target_percent: 80 }
        case 'red_packet_rain':
            return {
                rain_theme: 'red_packet',
                enable_bomb: true,
                combo_threshold: 8
            }
        case 'heartbeat_stop':
            return {
                target_ms: 13140,
                blind_after_ms: 3000,
                max_window_ms: 21140
            }
        case 'lucky_draw':
            return {
                draw_mode: 'avatar_galaxy',
                table_count: 30,
                exclude_table_nos: [],
                box_count: 9
            }
        case 'rps_knockout':
            return {
                choice_sec: 8,
                advance_rule: 'win_or_draw',
                max_sub_rounds: 8,
                host_mode: 'manual'
            }
        case 'blessing_wall':
            return {
                allow_photo: false,
                display_mode: 'mixed',
                cooldown_sec: 5,
                preset_blessings: [...DEFAULT_BLESSING_PRESETS]
            }
        case 'shake':
        default:
            return {}
    }
}

export interface WsGameActionMsg {
    type: 'game_action'
    req_id?: string
    game_type: InteractGameType
    action: string
    round_id: number
    run_instance_id?: string
    payload?: Record<string, unknown>
}

export interface WsGameEventMsg {
    type: 'room_event' | 'game_event'
    event: string
    game_type?: InteractGameType
    game_config?: Record<string, unknown>
    sub_state?: Record<string, unknown> | null
    jackpot?: Record<string, unknown> | null
    blessing?: Record<string, unknown> | null
    server_now_ms?: number
}
