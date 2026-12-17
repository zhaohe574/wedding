import { ref } from 'vue'
import type { ShakeFinalReportResponse } from './shake-sync'

export interface ShakeReportPayload {
    round_id: number
    run_instance_id: string
    count: number
    is_final?: 0 | 1
}

export interface GameActionSendPayload {
    req_id?: string
    game_type: string
    action: string
    round_id: number
    run_instance_id?: string
    payload?: Record<string, unknown>
}

export interface ShakeRoomFrame {
    type: string
    config_id?: number
    is_rehearsal?: 0 | 1
    role?: string
    hydrated?: boolean
    event?: string
    game_event?: string
    phase?: string
    status?: string
    state_rev?: number
    active_round_id?: number
    active_run_instance_id?: string
    game_type?: string
    game_config?: Record<string, any>
    game_state?: Record<string, any> | null
    sub_state?: Record<string, any> | null
    jackpot?: Record<string, any> | null
    draw_candidates?: Array<Record<string, any>>
    opened_boxes?: number[]
    box_index?: number
    action?: string
    req_id?: string
    accepted?: boolean
    code?: string
    confirmed_count?: number
    raw_rank?: number
    final_ack?: boolean
    meta?: Record<string, any> | null
    player_state?: Record<string, any> | null
    finished_lookup?: Record<string, any> | null
    final_snapshot?: Record<string, any> | null
    current_mode?: string
    skin_theme?: string
    join_mode?: string
    joined_count?: number
    server_now_ms?: number
    [key: string]: any
}

export interface ShakeAckFrame {
    type: 'report_ack'
    req_id?: string
    is_final?: boolean
    accepted?: boolean
    code?: string
    confirmed_count?: number
    raw_rank?: number
    final_ack?: boolean
    status?: string
    state_rev?: number
    run_instance_id?: string
    round_end_ms?: number
    settle_at_ms?: number
    server_now_ms?: number
}

const HEARTBEAT_MS = 25000
const RECONNECT_DELAYS = [1500, 3000, 6000, 12000, 30000] as const
const TICKET_EXPIRY_BUFFER_MS = 60000
const MAX_HANDSHAKE_FAILURES = 6
const MAX_AUTH_REFRESH_FAILURES = 3

const B64_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/'

function decodeBase64UrlToString(input: string): string | null {
    const clean = input.replace(/-/g, '+').replace(/_/g, '/').replace(/\s+/g, '')
    if (!clean) return null
    const padLen = (4 - (clean.length % 4)) % 4
    const padded = clean + '='.repeat(padLen)
    const bytes: number[] = []
    for (let i = 0; i < padded.length; i += 4) {
        const c1 = B64_CHARS.indexOf(padded[i])
        const c2 = B64_CHARS.indexOf(padded[i + 1])
        const c3 = padded[i + 2] === '=' ? -1 : B64_CHARS.indexOf(padded[i + 2])
        const c4 = padded[i + 3] === '=' ? -1 : B64_CHARS.indexOf(padded[i + 3])
        if (
            c1 < 0 ||
            c2 < 0 ||
            (padded[i + 2] !== '=' && c3 < 0) ||
            (padded[i + 3] !== '=' && c4 < 0)
        ) {
            return null
        }
        const n = (c1 << 18) | (c2 << 12) | ((c3 < 0 ? 0 : c3) << 6) | (c4 < 0 ? 0 : c4)
        bytes.push((n >> 16) & 0xff)
        if (c3 >= 0) bytes.push((n >> 8) & 0xff)
        if (c4 >= 0) bytes.push(n & 0xff)
    }
    let out = ''
    let idx = 0
    while (idx < bytes.length) {
        const b0 = bytes[idx++]
        if (b0 < 0x80) {
            out += String.fromCharCode(b0)
        } else if ((b0 & 0xe0) === 0xc0 && idx < bytes.length) {
            const b1 = bytes[idx++]
            out += String.fromCharCode(((b0 & 0x1f) << 6) | (b1 & 0x3f))
        } else if ((b0 & 0xf0) === 0xe0 && idx + 1 < bytes.length) {
            const b1 = bytes[idx++]
            const b2 = bytes[idx++]
            out += String.fromCharCode(((b0 & 0x0f) << 12) | ((b1 & 0x3f) << 6) | (b2 & 0x3f))
        } else if ((b0 & 0xf8) === 0xf0 && idx + 2 < bytes.length) {
            const b1 = bytes[idx++]
            const b2 = bytes[idx++]
            const b3 = bytes[idx++]
            const cp =
                ((b0 & 0x07) << 18) | ((b1 & 0x3f) << 12) | ((b2 & 0x3f) << 6) | (b3 & 0x3f)
            const adj = cp - 0x10000
            out += String.fromCharCode(0xd800 + (adj >> 10), 0xdc00 + (adj & 0x3ff))
        }
    }
    return out
}

function getTicketExpMs(rawTicket: string): number | null {
    const clean = String(rawTicket || '').trim()
    const dotIdx = clean.indexOf('.')
    if (dotIdx <= 0) return null
    const decoded = decodeBase64UrlToString(clean.slice(0, dotIdx))
    if (!decoded) return null
    try {
        const payload = JSON.parse(decoded)
        const exp = Number(payload?.exp || 0)
        if (!Number.isFinite(exp) || exp <= 0) return null
        return exp < 1e12 ? exp * 1000 : exp
    } catch {
        return null
    }
}

function isTicketExpiringSoon(rawTicket: string, bufferMs = TICKET_EXPIRY_BUFFER_MS): boolean {
    const expMs = getTicketExpMs(rawTicket)
    if (expMs === null) return false
    return Date.now() + bufferMs >= expMs
}

/**
 * 微信小程序 WebSocket 连接管理器（Workerman 摇一摇实时通道）。
 *
 * - 25s 心跳 ping；断链按 1.5s -> 3s -> 6s -> 12s -> 30s 指数退避重连，显式 disconnect()/销毁后停止重连；
 * - 重连前校验票据 exp（过期或距过期 <=60s）及握手未成功即断链场景，按需调用 onAuthExpired 换新票据，
 *   并对连续握手/鉴权失败设上限，杜绝过期票据死循环 401；
 * - 服务端握手成功后会立即主动推送全量 hello 帧，客户端 onOpen 不再重复发 sync_state；
 * - 维护 pendingAcks：sendFinalOverWs 发出 is_final=1 后等待同 req_id 的 report_ack，
 *   超时 reject 交由上层 sendFinalWsWithHttpFallback 自动切换 HTTP 重发；
 * - 赛中 sendReport 复用同一长连接，无连接时返回 false，由页面回退 HTTP guestReport。
 */
export function useShakeSocket(options: {
    onFrame?: (frame: ShakeRoomFrame) => void
    onGameActionAck?: (frame: ShakeRoomFrame) => void
    onGameEvent?: (frame: ShakeRoomFrame) => void
    onOpen?: () => void
    onClose?: () => void
    onAuthExpired?: () => Promise<string | null>
}) {
    const connected = ref(false)

    let wsUrl = ''
    let ticket = ''
    let task: any = null
    let disposed = false
    let manuallyClosed = false
    let generation = 0
    let reconnectAttempt = 0
    let consecutiveHandshakeFailures = 0
    let authRefreshFailures = 0
    let authRefreshing = false
    let reconnectTimer: ReturnType<typeof setTimeout> | null = null
    let heartbeatTimer: ReturnType<typeof setInterval> | null = null
    let reqSeq = 0
    const pendingAcks = new Map<
        string,
        {
            resolve: (res: ShakeFinalReportResponse) => void
            reject: (err: Error) => void
            timer: ReturnType<typeof setTimeout>
        }
    >()
    const pendingGameAcks = new Map<
        string,
        {
            resolve: (res: ShakeRoomFrame) => void
            reject: (err: Error) => void
            timer: ReturnType<typeof setTimeout>
        }
    >()

    function clearTimers() {
        if (reconnectTimer) {
            clearTimeout(reconnectTimer)
            reconnectTimer = null
        }
        if (heartbeatTimer) {
            clearInterval(heartbeatTimer)
            heartbeatTimer = null
        }
    }

    function rejectAllPending(reason: string) {
        pendingAcks.forEach((pending) => {
            clearTimeout(pending.timer)
            pending.reject(new Error(reason))
        })
        pendingAcks.clear()
        pendingGameAcks.forEach((pending) => {
            clearTimeout(pending.timer)
            pending.reject(new Error(reason))
        })
        pendingGameAcks.clear()
    }

    function sendRaw(payload: Record<string, any>): boolean {
        if (!task || !connected.value) return false
        try {
            task.send({ data: JSON.stringify(payload) })
            return true
        } catch {
            return false
        }
    }

    function startHeartbeat() {
        if (heartbeatTimer) clearInterval(heartbeatTimer)
        heartbeatTimer = setInterval(() => {
            if (!connected.value) return
            sendRaw({ type: 'ping', client_ts: Date.now() })
        }, HEARTBEAT_MS)
    }

    function handleMessage(raw: any) {
        let frame: any = raw
        if (typeof raw === 'string') {
            try {
                frame = JSON.parse(raw)
            } catch {
                return
            }
        }
        if (!frame || typeof frame !== 'object') return
        const type = String(frame.type || '')
        if (type === 'report_ack') {
            if (frame.req_id) {
                const reqId = String(frame.req_id)
                const pending = pendingAcks.get(reqId)
                if (pending) {
                    pendingAcks.delete(reqId)
                    clearTimeout(pending.timer)
                    pending.resolve({
                        accepted: Boolean(frame.accepted),
                        final_ack: Boolean(frame.final_ack),
                        confirmed_count: Math.max(0, Number(frame.confirmed_count || 0)),
                        status: String(frame.status || 'waiting') as any,
                        state_rev: Number(frame.state_rev || 0),
                        run_instance_id: String(frame.run_instance_id || '')
                    })
                }
            }
            // 常规与终值 report_ack 均干净透传给页面
            if (options.onFrame) {
                options.onFrame({ ...frame, type: 'report_ack' } as ShakeRoomFrame)
            }
            return
        }
        if (type === 'game_action_ack') {
            const ackFrame = { ...frame, type: 'game_action_ack' } as ShakeRoomFrame
            if (frame.req_id) {
                const reqId = String(frame.req_id)
                const pending = pendingGameAcks.get(reqId)
                if (pending) {
                    pendingGameAcks.delete(reqId)
                    clearTimeout(pending.timer)
                    pending.resolve(ackFrame)
                }
            }
            options.onGameActionAck?.(ackFrame)
            options.onFrame?.(ackFrame)
            return
        }
        if (type === 'game_event') {
            const evtFrame = { ...frame, type: 'game_event' } as ShakeRoomFrame
            options.onGameEvent?.(evtFrame)
            options.onFrame?.(evtFrame)
            return
        }
        if (options.onFrame) {
            options.onFrame(frame as ShakeRoomFrame)
        }
    }

    function scheduleReconnect(closedBeforeOpen = false) {
        if (disposed || manuallyClosed) return
        if (reconnectTimer || authRefreshing) return
        if (closedBeforeOpen) {
            consecutiveHandshakeFailures += 1
        }
        if (consecutiveHandshakeFailures > MAX_HANDSHAKE_FAILURES) {
            return
        }
        if (!options.onAuthExpired && isTicketExpiringSoon(ticket, 0)) {
            return
        }
        const delay = RECONNECT_DELAYS[Math.min(reconnectAttempt, RECONNECT_DELAYS.length - 1)]
        reconnectAttempt += 1
        const scheduledGen = generation
        reconnectTimer = setTimeout(() => {
            reconnectTimer = null
            void reconnectWithTicketCheck(scheduledGen, closedBeforeOpen)
        }, delay)
    }

    async function reconnectWithTicketCheck(scheduledGen: number, closedBeforeOpen: boolean) {
        if (disposed || manuallyClosed || scheduledGen !== generation) return
        const needsRefresh = isTicketExpiringSoon(ticket) || closedBeforeOpen
        if (needsRefresh && options.onAuthExpired) {
            if (authRefreshFailures >= MAX_AUTH_REFRESH_FAILURES) {
                return
            }
            authRefreshing = true
            let stopConnecting = false
            let retryRefreshLater = false
            try {
                const freshTicket = await options.onAuthExpired()
                if (disposed || manuallyClosed || scheduledGen !== generation) return
                const clean = String(freshTicket || '').trim()
                if (clean) {
                    ticket = clean
                    authRefreshFailures = 0
                } else {
                    authRefreshFailures += 1
                    if (authRefreshFailures >= MAX_AUTH_REFRESH_FAILURES) {
                        stopConnecting = true
                    } else if (isTicketExpiringSoon(ticket, 0)) {
                        // 票据已过期：绝不用旧票据发 401 握手，按退避稍后再尝试换票
                        stopConnecting = true
                        retryRefreshLater = true
                    }
                }
            } catch {
                if (disposed || manuallyClosed || scheduledGen !== generation) return
                authRefreshFailures += 1
                if (authRefreshFailures >= MAX_AUTH_REFRESH_FAILURES) {
                    stopConnecting = true
                } else if (isTicketExpiringSoon(ticket, 0)) {
                    stopConnecting = true
                    retryRefreshLater = true
                }
            } finally {
                authRefreshing = false
            }
            if (stopConnecting) {
                if (retryRefreshLater && !disposed && !manuallyClosed && scheduledGen === generation) {
                    scheduleReconnect(true)
                }
                return
            }
        } else if (!options.onAuthExpired && isTicketExpiringSoon(ticket, 0)) {
            return
        }
        if (disposed || manuallyClosed || scheduledGen !== generation) return
        openSocket()
    }

    function closeSocket() {
        if (heartbeatTimer) {
            clearInterval(heartbeatTimer)
            heartbeatTimer = null
        }
        const current = task
        task = null
        connected.value = false
        if (current) {
            try {
                current.close({})
            } catch {
                // ignore
            }
        }
    }

    function openSocket() {
        if (disposed || manuallyClosed) return
        if (!wsUrl || !ticket) return
        closeSocket()
        const gen = ++generation
        let openedOnce = false
        const url = `${wsUrl}${wsUrl.includes('?') ? '&' : '?'}ticket=${encodeURIComponent(ticket)}`
        try {
            const socketTask = uni.connectSocket({
                url,
                complete: () => undefined
            })
            task = socketTask
            socketTask.onOpen(() => {
                if (gen !== generation) return
                openedOnce = true
                connected.value = true
                reconnectAttempt = 0
                consecutiveHandshakeFailures = 0
                authRefreshFailures = 0
                if (reconnectTimer) {
                    clearTimeout(reconnectTimer)
                    reconnectTimer = null
                }
                startHeartbeat()
                options.onOpen?.()
            })
            socketTask.onMessage((res: any) => {
                if (gen !== generation) return
                handleMessage(res?.data)
            })
            socketTask.onError(() => {
                if (gen !== generation) return
                // onClose 会随后触发并进入重连
            })
            socketTask.onClose(() => {
                if (gen !== generation) return
                connected.value = false
                task = null
                if (heartbeatTimer) {
                    clearInterval(heartbeatTimer)
                    heartbeatTimer = null
                }
                rejectAllPending('WS_CLOSED')
                options.onClose?.()
                scheduleReconnect(!openedOnce)
            })
        } catch {
            connected.value = false
            scheduleReconnect(true)
        }
    }

    function connect(url: string, nextTicket: string) {
        disposed = false
        manuallyClosed = false
        wsUrl = String(url || '').trim()
        ticket = String(nextTicket || '').trim()
        reconnectAttempt = 0
        consecutiveHandshakeFailures = 0
        authRefreshFailures = 0
        authRefreshing = false
        if (reconnectTimer) {
            clearTimeout(reconnectTimer)
            reconnectTimer = null
        }
        generation += 1
        closeSocket()
        openSocket()
    }

    function disconnect() {
        manuallyClosed = true
        generation += 1
        clearTimers()
        rejectAllPending('WS_DISCONNECTED')
        closeSocket()
    }

    function sendSyncState(): boolean {
        return sendRaw({ type: 'sync_state' })
    }

    function sendGameAction(msg: GameActionSendPayload): boolean {
        const reqId = msg.req_id || `ga_${Date.now().toString(36)}_${++reqSeq}`
        return sendRaw({
            type: 'game_action',
            req_id: reqId,
            game_type: msg.game_type,
            action: msg.action,
            round_id: msg.round_id,
            ...(msg.run_instance_id ? { run_instance_id: msg.run_instance_id } : {}),
            ...(msg.payload ? { payload: msg.payload } : {})
        })
    }

    function sendGameActionOverWs(
        msg: GameActionSendPayload,
        timeoutMs = 700
    ): Promise<ShakeRoomFrame> {
        if (!task || !connected.value) {
            return Promise.reject(new Error('WS_NOT_CONNECTED'))
        }
        const reqId = msg.req_id || `gaf_${Date.now().toString(36)}_${++reqSeq}`
        return new Promise<ShakeRoomFrame>((resolve, reject) => {
            const timer = setTimeout(() => {
                pendingGameAcks.delete(reqId)
                reject(new Error('WS_GAME_ACTION_ACK_TIMEOUT'))
            }, timeoutMs)
            pendingGameAcks.set(reqId, { resolve, reject, timer })
            const sent = sendRaw({
                type: 'game_action',
                req_id: reqId,
                game_type: msg.game_type,
                action: msg.action,
                round_id: msg.round_id,
                ...(msg.run_instance_id ? { run_instance_id: msg.run_instance_id } : {}),
                ...(msg.payload ? { payload: msg.payload } : {})
            })
            if (!sent) {
                clearTimeout(timer)
                pendingGameAcks.delete(reqId)
                reject(new Error('WS_SEND_FAILED'))
            }
        })
    }

    function sendReport(payload: ShakeReportPayload): boolean {
        const reqId = `r_${Date.now().toString(36)}_${++reqSeq}`
        return sendRaw({
            type: 'shake_report',
            req_id: reqId,
            round_id: payload.round_id,
            run_instance_id: payload.run_instance_id,
            count: payload.count,
            is_final: false
        })
    }

    function sendFinalOverWs(
        payload: {
            round_id: number
            run_instance_id: string
            count: number
            is_final: 1
        },
        timeoutMs = 600
    ): Promise<ShakeFinalReportResponse> {
        if (!task || !connected.value) {
            return Promise.reject(new Error('WS_NOT_CONNECTED'))
        }
        const reqId = `f_${Date.now().toString(36)}_${++reqSeq}`
        return new Promise<ShakeFinalReportResponse>((resolve, reject) => {
            const timer = setTimeout(() => {
                pendingAcks.delete(reqId)
                reject(new Error('WS_FINAL_ACK_TIMEOUT'))
            }, timeoutMs)
            pendingAcks.set(reqId, { resolve, reject, timer })
            const sent = sendRaw({
                type: 'shake_report',
                req_id: reqId,
                round_id: payload.round_id,
                run_instance_id: payload.run_instance_id,
                count: payload.count,
                is_final: true
            })
            if (!sent) {
                clearTimeout(timer)
                pendingAcks.delete(reqId)
                reject(new Error('WS_SEND_FAILED'))
            }
        })
    }

    function destroy() {
        disposed = true
        manuallyClosed = true
        generation += 1
        clearTimers()
        rejectAllPending('WS_DESTROYED')
        closeSocket()
    }

    return {
        connected,
        connect,
        disconnect,
        destroy,
        sendReport,
        sendFinalOverWs,
        sendGameAction,
        sendGameActionOverWs,
        sendSyncState
    }
}
