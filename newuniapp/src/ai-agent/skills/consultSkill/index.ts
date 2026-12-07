import {
    aiRequest,
    bindPhoneInteractive,
    buildQueryString,
    createWeddingSkill,
    errResult,
    okResult,
    readStoredToken
} from '../../_shared/runtime'
import { makeHandoff } from '../../_shared/types'

const MOBILE_RE = /^1\d{10}$/

/** 判断客服当前是否在线：优先用接口 online 标记，否则按服务时段推导 */
function resolveOnline(serviceTime: any, metaOnline?: any): boolean {
    if (typeof metaOnline === 'number') return Number(metaOnline) === 1

    const raw = String(serviceTime || '').trim()
    if (!raw) return false
    const matched = /(\d{1,2})\s*[:：]\s*(\d{2})\s*[-–—~～至]\s*(\d{1,2})\s*[:：]\s*(\d{2})/.exec(
        raw
    )
    if (!matched) return false

    const startH = Number(matched[1])
    const startM = Number(matched[2])
    const endH = Number(matched[3])
    const endM = Number(matched[4])
    if (startH > 23 || endH > 23 || startM > 59 || endM > 59) return false

    const now = new Date()
    if (raw.includes('工作日')) {
        const day = now.getDay()
        if (day === 0 || day === 6) return false
    }

    const current = now.getHours() * 60 + now.getMinutes()
    const start = startH * 60 + startM
    const end = endH * 60 + endM
    return start <= end ? current >= start && current <= end : current >= start || current <= end
}

const { registerAPI } = createWeddingSkill('packages/pkg-ai-skills/consultSkill', [
    'submitConsultIntention'
])

/* ------------------------------------------------------------------ */
/* 1. getAdvisorContact                                                */
/* ------------------------------------------------------------------ */

registerAPI('getAdvisorContact', async (args) => {
    const scene = String(args?.scene || 'home').trim() || 'home'
    const staffId = Number(args?.staffId || 0) || 0
    const orderId = Number(args?.orderId || 0) || 0
    const weddingDate = String(args?.weddingDate || '').trim()
    const city = String(args?.city || '').trim()
    const district = String(args?.district || '').trim()

    const res = await aiRequest<any>({
        url: '/customer_service/startConsult',
        method: 'POST',
        authMode: 'optional',
        data: {
            scene,
            staff_id: staffId > 0 ? staffId : undefined,
            order_id: orderId > 0 ? orderId : undefined,
            wedding_date: weddingDate || undefined,
            city: city || undefined,
            district: district || undefined
        }
    })

    if (!res.ok) {
        return errResult({
            fact: `咨询入口加载失败：${res.message}`,
            nextAction: '稍后重试，或直接打开客服管家页面联系人工客服。',
            forbidRepeat: true
        })
    }

    const data = res.data || {}
    const contact = data?.contact || {}
    const entryType = String(data?.entry_type || 'fallback')
    const advisorName = String(contact?.name || '').trim()
    const roleLabel = String(
        contact?.role || (entryType === 'advisor' ? '专属婚礼顾问' : '婚礼顾问')
    ).trim()
    const wechat = String(contact?.wechat || '').trim()
    const mobile = String(contact?.mobile || '').trim()
    const serviceTime = String(contact?.service_time || '').trim()
    const isOnline = resolveOnline(serviceTime, contact?.online)

    const servicePageTitle = '打开客服管家页面'
    const query = buildQueryString({
        scene,
        staff_id: staffId > 0 ? staffId : undefined,
        order_id: orderId > 0 ? orderId : undefined,
        from: 'ai'
    })
    const servicePagePath = `pages/customer-service/customer-service?${query}`

    const factParts = [
        advisorName ? `已为你匹配${roleLabel}${advisorName}` : '已为你准备客服管家入口',
        isOnline ? '当前在线' : '当前非服务时段',
        serviceTime ? `服务时段 ${serviceTime}` : '',
        mobile ? `联系电话 ${mobile}` : ''
    ].filter(Boolean)

    return okResult({
        fact: `${factParts.join('，')}。`,
        nextAction: '可以说明顾问身份与联系方式，并引导用户打开客服管家页面继续沟通。',
        structuredContent: {
            advisorName,
            roleLabel,
            wechat,
            mobile,
            serviceTime,
            isOnline,
            entryType,
            servicePageTitle,
            servicePagePath
        },
        handoff: makeHandoff({
            query,
            payload: {
                source: 'ai',
                scene,
                weddingDate,
                city,
                district
            }
        })
    })
})

/* ------------------------------------------------------------------ */
/* 2. submitConsultIntention                                           */
/* ------------------------------------------------------------------ */

registerAPI('submitConsultIntention', async (args = {}, context = {}) => {
    const rawQuery = String(context?.query || '').trim()

    const customerName = String(args?.customerName || '').trim()
    const customerMobileArg = String(args?.customerMobile || '').trim()
    const customerWechat = String(args?.customerWechat || '').trim()
    const weddingDate = String(args?.weddingDate || '').trim()
    const city = String(args?.city || '').trim()
    const district = String(args?.district || '').trim()
    const budgetRange = String(args?.budgetRange || '').trim()
    const serviceNeeds = Array.isArray(args?.serviceNeeds)
        ? args.serviceNeeds.map((item: any) => String(item).trim()).filter(Boolean)
        : []
    const remark = String(args?.remark || '').trim()

    if (args?.userConfirmed !== true) {
        const summary = [
            customerName ? `称呼：${customerName}` : '',
            weddingDate ? `婚期：${weddingDate}` : '',
            city ? `城市：${city}${district ? `/${district}` : ''}` : '',
            budgetRange ? `预算：${budgetRange}` : '',
            serviceNeeds.length ? `需求：${serviceNeeds.join('、')}` : ''
        ]
            .filter(Boolean)
            .join('；')

        return okResult({
            fact: `即将提交专属顾问回电意向${summary ? `：${summary}` : ''}。`,
            nextAction:
                '请先向用户复述称呼、婚期、城市、预算与需求，取得明确同意后再带 userConfirmed: true 调用。',
            structuredContent: {
                needConfirm: true,
                customerName,
                customerMobile: customerMobileArg,
                weddingDate,
                city,
                district,
                budgetRange,
                serviceNeeds
            }
        })
    }

    let customerMobile = customerMobileArg
    if (customerMobile) {
        if (!MOBILE_RE.test(customerMobile)) {
            return errResult({
                fact: '手机号格式不正确，需要 11 位大陆手机号。',
                nextAction: '请让用户重新确认手机号，或留空由系统读取已绑定手机号。',
                forbidRepeat: true
            })
        }
    } else {
        const infoRes = await aiRequest<{ mobile?: string }>({
            url: '/user/info',
            method: 'GET',
            authMode: 'required'
        })
        customerMobile = String(infoRes.ok ? infoRes.data?.mobile || '' : '').trim()

        if (!customerMobile) {
            const bound = await bindPhoneInteractive(readStoredToken())
            if (bound.ok) {
                customerMobile = String(bound.mobile || '').trim()
                if (!customerMobile) {
                    const retryRes = await aiRequest<{ mobile?: string }>({
                        url: '/user/info',
                        method: 'GET',
                        authMode: 'required'
                    })
                    customerMobile = String(
                        retryRes.ok ? retryRes.data?.mobile || '' : ''
                    ).trim()
                }
            }
        }

        if (!MOBILE_RE.test(customerMobile)) {
            return errResult({
                fact: '还没有拿到可用的联系手机号。',
                nextAction: '请让用户直接口述 11 位手机号，或打开客服管家页面填写联系方式。',
                forbidRepeat: true
            })
        }
    }

    const submitRes = await aiRequest<any>({
        url: '/customer_service/submitIntention',
        method: 'POST',
        authMode: 'required',
        idempotent: true,
        data: {
            customer_name: customerName || undefined,
            customer_mobile: customerMobile,
            customer_wechat: customerWechat || undefined,
            wedding_date: weddingDate || undefined,
            city: city || undefined,
            district: district || undefined,
            budget_range: budgetRange || undefined,
            service_needs: serviceNeeds.length ? serviceNeeds : undefined,
            remark: remark || rawQuery.slice(0, 200) || undefined
        }
    })

    if (!submitRes.ok) {
        return errResult({
            fact: `留资提交失败：${submitRes.message}`,
            nextAction: '稍后重试，或打开客服管家页面手动填写需求。',
            forbidRepeat: true
        })
    }

    const data = submitRes.data || {}
    const customerId = Number(data?.customer_id || 0)
    const advisorId = Number(data?.advisor_id || 0)
    const advisorName = String(data?.advisor_name || '').trim()
    const servicePageTitle = '查看专属顾问联系方式'
    const query = 'scene=home&from=ai'
    const servicePagePath = `pages/customer-service/customer-service?${query}`

    return okResult({
        fact: advisorName
            ? `意向已提交，专属顾问${advisorName}会尽快回电。`
            : '意向已提交，专属顾问会尽快回电。',
        nextAction: '可以告知用户顾问回电安排，并引导打开客服管家页面查看联系方式。',
        structuredContent: {
            customerId,
            advisorId,
            advisorName,
            servicePageTitle,
            servicePagePath
        },
        handoff: makeHandoff({
            query,
            payload: {
                source: 'ai',
                submitted: true,
                advisorId,
                advisorName,
                weddingDate,
                city,
                district
            }
        })
    })
})
