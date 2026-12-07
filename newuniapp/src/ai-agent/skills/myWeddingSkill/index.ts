import {
    aiRequest,
    buildQueryString,
    createWeddingSkill,
    errResult,
    okResult
} from '../../_shared/runtime'
import { makeHandoff } from '../../_shared/types'

const INVALID_ORDER_STATUS = new Set([6, 8, 9])
const STATUS_TEXT: Record<number, string> = {
    0: '待确认',
    1: '待支付',
    2: '待服务',
    3: '服务中',
    4: '已完成',
    5: '已评价',
    6: '已取消',
    7: '已暂停',
    8: '已退款',
    9: '用户已删除',
    10: '退款中'
}

function money(value: any): number {
    const num = Number(value)
    return Number.isFinite(num) && num > 0 ? Math.round(num * 100) / 100 : 0
}

function pickList(data: any): any[] {
    if (Array.isArray(data)) return data
    if (!data || typeof data !== 'object') return []
    for (const key of ['lists', 'list', 'dataLists', 'data', 'items', 'rows']) {
        const value = (data as any)[key]
        if (Array.isArray(value)) return value
    }
    return []
}

function pickTotal(data: any, fallback: number): number {
    if (!data || typeof data !== 'object') return fallback
    const raw = Number((data as any).count ?? (data as any).total ?? (data as any).total_count)
    return Number.isFinite(raw) && raw >= 0 ? raw : fallback
}

function statusTextOf(status: any, provided?: any): string {
    const text = String(provided || '').trim()
    if (text) return text
    return STATUS_TEXT[Number(status)] || '未知状态'
}

function orderTitleOf(serviceDate: string, statusText: string): string {
    const suffix = statusText ? `（${statusText}）` : ''
    return serviceDate ? `${serviceDate} 婚礼订单${suffix}` : `婚礼订单${suffix}`
}

function orderDetailPath(orderId: number): string {
    return `packages/pkg-order/pages/detail/detail?id=${orderId}`
}

function staffSummaryOf(items: any): string {
    if (!Array.isArray(items)) return ''
    const parts: string[] = []
    for (const item of items) {
        if (!item || typeof item !== 'object') continue
        if (Number(item.item_status ?? 0) === 3) continue
        if (Number(item.item_type ?? 1) === 2) continue
        const role = String(item?.item_meta?.role_label || '').trim()
        const name = String(item?.staff?.name || item?.staff_name || '').trim()
        const packageName = String(item?.package?.name || item?.package_name || '').trim()
        const text = [role, name].filter(Boolean).join(' ') || packageName
        if (text && !parts.includes(text)) parts.push(text)
        if (parts.length >= 3) break
    }
    return parts.join('、')
}

function payTodoOf(needPayAmount: any, payStage: any): string {
    const needPay = money(needPayAmount)
    const stage = String(payStage || '')
    if (needPay <= 0 || stage === 'paid') return ''
    const stageName = stage === 'deposit' ? '定金' : stage === 'full' ? '全款' : '尾款'
    const openable = ['deposit', 'full', 'balance'].includes(stage)
    return openable
        ? `${stageName} ${needPay} 元待支付`
        : `${stageName} ${needPay} 元待开放`
}

function todosOfDetail(detail: any): string[] {
    const todos: string[] = []
    const pendingReselect = Array.isArray(detail?.pending_reselect_items)
        ? detail.pending_reselect_items
        : []
    for (const item of pendingReselect) {
        const role = String(item?.role_label || '协作老师').trim()
        todos.push(`${role}已取消，请重新挑选`)
        if (todos.length >= 3) break
    }

    const questionnaire = detail?.pending_questionnaire
    if (questionnaire && todos.length < 3) {
        todos.push(
            Number(questionnaire.is_issued ?? 0) === 1 ? '新人问卷未填写' : '新人问卷待发放'
        )
    }

    const payTodo = payTodoOf(
        detail?.pay?.need_pay_amount ?? detail?.need_pay_amount,
        detail?.pay?.current_pay_stage ?? detail?.current_pay_stage
    )
    if (payTodo && todos.length < 3) todos.push(payTodo)

    const orderStatus = Number(detail?.order?.order_status ?? detail?.order_status ?? -1)
    const actions = detail?.actions || {}
    if (
        orderStatus === 4 &&
        (detail?.pending_review || actions.review === true) &&
        todos.length < 3
    ) {
        todos.push('服务已完成，待评价')
    }

    return todos.slice(0, 3)
}

function milestonesOfDetail(detail: any): string[] {
    const milestones: string[] = []
    const payments = Array.isArray(detail?.payments) ? detail.payments : []
    const paid = payments.find(
        (item: any) => Number(item?.pay_status) === 1 && Number(item?.pay_amount) > 0
    )
    if (paid) {
        const paidText = Number(detail?.pay?.balance_paid ?? 0) === 1 ? '已付清' : '已付定金'
        const paidDate = String(paid?.pay_time || '').slice(0, 10)
        milestones.push(paidDate ? `${paidText} ${paidDate}` : paidText)
    }

    const questionnaire = detail?.pending_questionnaire
    if (questionnaire) {
        milestones.push(
            Number(questionnaire.is_issued ?? 0) === 1 ? '新人问卷待填写' : '新人问卷待发放'
        )
    }

    const serviceDate = String(
        detail?.order?.service_date ?? detail?.service_date ?? ''
    ).trim()
    if (serviceDate) milestones.push(`婚礼当天 ${serviceDate}`)

    return milestones.slice(0, 4)
}

function normalizeListOrder(row: any): Record<string, unknown> {
    const orderId = Number(row?.id || 0)
    const serviceDate = String(row?.service_date || '').trim()
    const statusText = statusTextOf(row?.order_status, row?.order_status_desc)
    const payStage = String(row?.current_pay_stage || '').trim()
    const payTodo = payTodoOf(row?.need_pay_amount, payStage)

    return {
        orderId,
        orderSn: String(row?.order_sn || ''),
        orderTitle: orderTitleOf(serviceDate, statusText),
        serviceDate,
        statusText,
        totalAmount: money(row?.total_amount),
        paidAmount: money(row?.paid_amount),
        needPayAmount: money(row?.need_pay_amount),
        payStage,
        staffSummary: staffSummaryOf(row?.items),
        todos: payTodo ? [payTodo] : [],
        milestones: [] as string[],
        orderDetailPath: orderDetailPath(orderId)
    }
}

function normalizeDetailOrder(detail: any): Record<string, unknown> {
    const order =
        detail?.order && typeof detail.order === 'object' && detail.order.id
            ? detail.order
            : detail || {}
    const orderId = Number(order?.id || 0)
    const serviceDate = String(order?.service_date || '').trim()
    const statusText = statusTextOf(order?.order_status, order?.order_status_desc)

    return {
        orderId,
        orderSn: String(order?.order_sn || ''),
        orderTitle: orderTitleOf(serviceDate, statusText),
        serviceDate,
        statusText,
        totalAmount: money(order?.total_amount),
        paidAmount: money(order?.paid_amount),
        needPayAmount: money(detail?.pay?.need_pay_amount ?? order?.need_pay_amount),
        payStage: String(detail?.pay?.current_pay_stage || order?.current_pay_stage || ''),
        staffSummary: staffSummaryOf(
            Array.isArray(detail?.items) ? detail.items : order?.items
        ),
        todos: todosOfDetail(detail),
        milestones: milestonesOfDetail(detail),
        orderDetailPath: orderDetailPath(orderId)
    }
}

function isValidOrder(row: any): boolean {
    return Number(row?.id || 0) > 0 && !INVALID_ORDER_STATUS.has(Number(row?.order_status))
}

const { registerAPI } = createWeddingSkill('packages/pkg-ai-skills/myWeddingSkill', [
    'getMyOrders',
    'precheckOrderDateChange',
    'getMyWaitlistAndTasks'
])

/* ------------------------------------------------------------------ */
/* 1. getMyOrders                                                      */
/* ------------------------------------------------------------------ */

registerAPI('getMyOrders', async (args) => {
    const orderId = Number(args?.orderId || 0) || 0
    const status = String(args?.status || '').trim()
    const rawLimit = Number(args?.limit || 5) || 5
    const limit = Math.min(8, Math.max(1, Math.floor(rawLimit)))
    const handoff = (total: number) =>
        makeHandoff({
            query: buildQueryString({ from: 'ai' }),
            payload: { source: 'ai', total }
        })

    if (orderId > 0) {
        const v2Res = await aiRequest<any>({
            url: '/v2/order',
            method: 'GET',
            authMode: 'required',
            data: { id: orderId }
        })
        let detail: any = v2Res.ok ? v2Res.data : null

        if (!detail) {
            const detailRes = await aiRequest<any>({
                url: '/order/detail',
                method: 'GET',
                authMode: 'required',
                data: { id: orderId }
            })
            if (!detailRes.ok || !detailRes.data) {
                return errResult({
                    fact: `订单详情加载失败：${
                        detailRes.ok ? '订单不存在或已删除' : detailRes.message
                    }`,
                    nextAction: '请让用户确认订单号，或打开「我的订单」页面手动查看。',
                    forbidRepeat: true
                })
            }
            detail = detailRes.data
        }

        const order = normalizeDetailOrder(detail)
        if (!Number(order.orderId)) {
            return errResult({
                fact: '没有获取到有效的订单信息。',
                nextAction: '请让用户打开「我的订单」页面确认订单状态。',
                forbidRepeat: true
            })
        }

        return okResult({
            fact: `已找到订单 ${order.orderSn || order.orderId}：${order.orderTitle}。`,
            nextAction: '可以概括订单状态、支付进度与待办，并引导用户打开订单详情。',
            structuredContent: { orders: [order], total: 1 },
            handoff: handoff(1)
        })
    }

    const listRes = await aiRequest<any>({
        url: '/order/lists',
        method: 'GET',
        authMode: 'required',
        data: {
            page: 1,
            page_size: limit,
            status: status || undefined
        }
    })

    if (!listRes.ok) {
        return errResult({
            fact: `订单列表查询失败：${listRes.message}`,
            nextAction: '稍后重试，或打开「我的订单」页面手动查看。',
            forbidRepeat: true
        })
    }

    const rows = pickList(listRes.data).filter(isValidOrder)
    const total = pickTotal(listRes.data, rows.length)

    if (!rows.length) {
        return okResult({
            fact: status
                ? `当前没有处于「${status}」状态的订单。`
                : '当前账号下还没有有效订单。',
            nextAction: '可以引导用户浏览老师与套餐，或打开「我的订单」页面查看。',
            structuredContent: { orders: [], total: 0 },
            handoff: handoff(0)
        })
    }

    let orders = rows.slice(0, limit).map(normalizeListOrder)

    // 只有一笔有效订单时补充详情，带出支付阶段、待办、里程碑与团队老师摘要
    if (rows.length === 1) {
        const onlyId = Number(rows[0]?.id || 0)
        const v2Res = await aiRequest<any>({
            url: '/v2/order',
            method: 'GET',
            authMode: 'required',
            data: { id: onlyId }
        })
        if (v2Res.ok && v2Res.data) {
            const detailOrder = normalizeDetailOrder(v2Res.data)
            if (Number(detailOrder.orderId)) orders = [detailOrder]
        }
    }

    const first = orders[0]
    return okResult({
        fact: `共查询到 ${total} 笔有效订单${
            status ? `（状态筛选：${status}）` : ''
        }，最近一笔是 ${first.orderTitle}。`,
        nextAction: '可以先说明订单整体状态与最紧急的待办，再引导用户打开对应订单详情。',
        structuredContent: { orders, total },
        handoff: handoff(total)
    })
})

/* ------------------------------------------------------------------ */
/* 2. precheckOrderDateChange                                          */
/* ------------------------------------------------------------------ */

registerAPI('precheckOrderDateChange', async (args) => {
    let orderId = Number(args?.orderId || 0) || 0
    const newDate = String(args?.newDate || '').trim()
    const reason = String(args?.reason || '').trim()

    if (orderId <= 0) {
        const listRes = await aiRequest<any>({
            url: '/order/lists',
            method: 'GET',
            authMode: 'required',
            data: { page: 1, page_size: 5 }
        })
        if (!listRes.ok) {
            return errResult({
                fact: `订单列表查询失败：${listRes.message}`,
                nextAction: '稍后重试，或打开「我的订单」页面手动选择订单。',
                forbidRepeat: true
            })
        }

        const rows = pickList(listRes.data).filter(isValidOrder)
        if (!rows.length) {
            return okResult({
                fact: '当前账号下没有可申请改期的有效订单。',
                nextAction: '可以引导用户先浏览老师与套餐，或打开「我的订单」页面确认。',
                structuredContent: { orders: [], needOrderId: true }
            })
        }

        if (rows.length === 1) {
            orderId = Number(rows[0]?.id || 0)
        } else {
            const candidates = rows.slice(0, 5).map((row: any) => {
                const id = Number(row?.id || 0)
                const serviceDate = String(row?.service_date || '').trim()
                const statusText = statusTextOf(row?.order_status, row?.order_status_desc)
                return {
                    orderId: id,
                    orderSn: String(row?.order_sn || ''),
                    orderTitle: orderTitleOf(serviceDate, statusText),
                    serviceDate,
                    statusText,
                    orderDetailPath: orderDetailPath(id)
                }
            })
            return okResult({
                fact: `找到 ${rows.length} 笔订单，需要先确认要为哪一笔申请改期。`,
                nextAction: '请让用户指定订单，再带上 orderId 重新调用本接口。',
                structuredContent: { orders: candidates, needOrderId: true }
            })
        }
    }

    const checkRes = await aiRequest<any>({
        url: '/order_change/checkCanChange',
        method: 'GET',
        authMode: 'required',
        data: { order_id: orderId }
    })

    if (!checkRes.ok) {
        return errResult({
            fact: `改期资格查询失败：${checkRes.message}`,
            nextAction: '稍后重试，或打开订单详情页手动发起改期申请。',
            forbidRepeat: true
        })
    }

    const data = checkRes.data || {}
    // 后端 can_change 可能为 bool 或 0/1，统一按真值判断
    const canChange = Boolean(data?.can_change)
    const order = data?.order || {}
    const orderSn = String(order?.order_sn || '')
    const currentServiceDate = String(order?.service_date || '')
    const message = String(data?.message || '')

    if (canChange) {
        const applyTitle = '去提交订单改期申请'
        const query = buildQueryString({
            order_id: orderId,
            new_date: newDate,
            from: 'ai'
        })
        const applyPath = `packages/pkg-service/pages/change/apply-date?${query}`

        return okResult({
            fact: `订单 ${orderSn || orderId} 当前可以申请改期${
                currentServiceDate ? `，现服务日期为 ${currentServiceDate}` : ''
            }${newDate ? `，拟改到 ${newDate}` : ''}。`,
            nextAction: '请让用户确认新日期后，打开改期申请页提交。',
            structuredContent: {
                orderId,
                orderSn,
                currentServiceDate,
                canChange: true,
                message,
                applyTitle,
                applyPath
            },
            handoff: makeHandoff({
                query,
                payload: { source: 'ai', orderId, newDate, reason }
            })
        })
    }

    const consultTitle = '联系专属顾问人工协助'
    const consultPath = `pages/customer-service/customer-service?${buildQueryString({
        scene: 'order_detail',
        order_id: orderId,
        from: 'ai'
    })}`

    return okResult({
        fact: `订单 ${orderSn || orderId} 当前暂不支持自助改期：${
            message || '当前订单暂不支持自助改期'
        }。`,
        nextAction: '可以向用户说明原因，并引导联系专属顾问人工协助。',
        structuredContent: {
            orderId,
            orderSn,
            currentServiceDate,
            canChange: false,
            message: message || '当前订单暂不支持自助改期',
            consultTitle,
            consultPath
        }
    })
})

/* ------------------------------------------------------------------ */
/* 3. getMyWaitlistAndTasks                                            */
/* ------------------------------------------------------------------ */

registerAPI('getMyWaitlistAndTasks', async (args) => {
    const onlyPending = args?.onlyPending !== false

    const [waitlistRes, questionnaireRes] = await Promise.all([
        aiRequest<any>({
            url: '/schedule/myWaitlist',
            method: 'GET',
            authMode: 'required'
        }),
        aiRequest<any>({
            url: '/couple_questionnaire/lists',
            method: 'GET',
            authMode: 'required',
            data: { page: 1, page_size: 10 }
        })
    ])

    if (!waitlistRes.ok && !questionnaireRes.ok) {
        return errResult({
            fact: `候补与问卷查询失败：${waitlistRes.message}`,
            nextAction: '稍后重试，或打开候补页面与问卷页面手动查看。',
            forbidRepeat: true
        })
    }

    const rawWaitlists = waitlistRes.ok ? pickList(waitlistRes.data) : []
    const pendingWaitlists = onlyPending
        ? rawWaitlists.filter((row: any) => [0, 1].includes(Number(row?.notify_status)))
        : rawWaitlists

    const waitlists = pendingWaitlists
        .map((row: any) => ({
            waitlistId: Number(row?.id || 0),
            staffName: String(row?.staff?.name || row?.staff_name || '').trim(),
            packageName: String(row?.package?.name || row?.package_name || '').trim(),
            scheduleDate: String(row?.schedule_date || '').trim(),
            statusHint: String(row?.status_hint || '').trim(),
            canBookNow: Boolean(row?.can_book_now),
            expireTimeText: String(row?.expire_time_text || '').trim(),
            bookBlockReason: String(row?.book_block_reason || '').trim()
        }))
        .filter((item) => item.waitlistId > 0)

    const rawTasks = questionnaireRes.ok ? pickList(questionnaireRes.data) : []
    const tasks = rawTasks
        .map((row: any) => {
            const taskId = Number(row?.id || 0)
            // 契约 CQ-FE-002：can_submit===1 或 status ∈ [0,3] 都视为可填写
            const canSubmit =
                Number(row?.can_submit) === 1 || [0, 3].includes(Number(row?.status))
            return {
                taskId,
                questionnaireTitle: String(
                    row?.title_snapshot || row?.title || '新人问卷'
                ).trim(),
                orderSn: String(row?.order?.order_sn || row?.order_sn || '').trim(),
                statusText: String(row?.status_desc || '').trim(),
                canSubmit,
                questionnairePath: `packages/pkg-service/pages/questionnaire/detail?id=${taskId}`
            }
        })
        .filter((item) => item.taskId > 0 && (!onlyPending || item.canSubmit))

    const waitlistTitle = '查看我的档期候补'
    const waitlistPath = 'packages/pkg-order/pages/waitlist/waitlist'

    const facts: string[] = []
    if (waitlistRes.ok) {
        facts.push(
            waitlists.length
                ? `有 ${waitlists.length} 条${onlyPending ? '待处理' : ''}档期候补`
                : '暂无待处理档期候补'
        )
    } else {
        facts.push('档期候补暂时无法获取')
    }
    if (questionnaireRes.ok) {
        facts.push(
            tasks.length
                ? `${tasks.length} 份新人问卷${onlyPending ? '待填写' : ''}`
                : '暂无待填写新人问卷'
        )
    } else {
        facts.push('新人问卷暂时无法获取')
    }

    return okResult({
        fact: `当前${facts.join('，')}。`,
        nextAction:
            waitlists.some((item) => item.canBookNow) || tasks.length
                ? '可以先提醒用户最紧急的待办，再引导打开候补页面或问卷详情。'
                : '可以继续介绍备婚服务，或引导用户浏览老师与套餐。',
        structuredContent: {
            waitlists,
            waitlistTitle,
            waitlistPath,
            tasks
        }
    })
})
