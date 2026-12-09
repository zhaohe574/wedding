import request from '@/request'

/**
 * 服务人员本人录单（线下录单）与订单收款凭证提交。
 *
 * 线下录单走平台正式订单：提交即预占本人档期，线下收款凭证由门店管理员核实到账后记入实收。
 * 全部接口受 feature_switch.staff_center 与用户 is_staff 双重控制。
 */

export interface ManualOrderCustomer {
    selection_token: string
    nickname: string
    mobile: string
}

export interface ManualOrderPackage {
    id: number
    name: string
    price: number | string
    [k: string]: any
}

export interface ManualOrderAddon {
    id: number
    name: string
    price: number | string
    [k: string]: any
}

export interface ManualOrderOptionsResult {
    staff_id: number
    staff_name: string
    packages: ManualOrderPackage[]
    addons: ManualOrderAddon[]
}

export interface ManualQuote {
    total_amount?: number
    pay_amount: number
    deposit_amount: number
    balance_amount: number
    need_deposit?: number
    quote_hash: string
    [k: string]: any
}

export interface ReceiptPhase {
    value: number
    label: string
    amount: number
}

export interface ReceiptDraft {
    pay_type: number
    voucher: string
    collection_owner: 1 | 2
}

/** 录单/预览/选套餐共用的表单载荷（服务端只取白名单字段） */
export interface ManualOrderPayload {
    service_date: string
    service_address: string
    province_code?: string
    province_name?: string
    city_code?: string
    city_name?: string
    district_code?: string
    district_name?: string
    contact_name: string
    contact_mobile: string
    admin_remark?: string
    main_package_id?: number
    addon_ids?: number[]
    payment_entry_mode?: 'offline_voucher' | 'online_pending'
    bind_mode?: 'user' | 'temp'
    selection_token?: string
}

/** 商单录单载荷：固定登记为待收款，可选随单提交收款凭证 */
export interface CommercialOrderPayload {
    commercial_title: string
    service_date: string
    province_code?: string
    province_name?: string
    city_code?: string
    city_name?: string
    district_code?: string
    district_name?: string
    service_address?: string
    contact_name: string
    contact_mobile: string
    pay_amount: number
    commercial_pay_mode?: 'pending'
    admin_remark?: string
    submit_key: string
    receipt?: {
        voucher: string
        collection_owner: 1 | 2
    }
}

export interface OrderBindUserResult {
    order_id: number
    user_id: number
    switched_to_online_pay: boolean
}

export interface ManualOrderCreateResult {
    order_id?: number
    order_sn?: string
    order_status?: number
    quote_changed?: boolean
    quote?: ManualQuote
    receipt?: any
}

export interface ReceiptSubmitResult {
    id: number
    status: number
}

/**
 * 提交幂等键：服务端校验 /^[a-zA-Z0-9_-]{16,80}$/，这里固定输出 24~40 位。
 * 每次录单 / 每次打开收款抽屉各生成一个，防重不串单。
 */
export function newStaffSubmitKey(prefix = 'smo'): string {
    const safePrefix = String(prefix || 'smo').replace(/[^a-zA-Z0-9_-]/g, '') || 'smo'
    const time = Date.now().toString(36)
    const node =
        Math.random().toString(36).slice(2, 10).padEnd(8, '0') +
        Math.random().toString(36).slice(2, 10).padEnd(8, '0')
    return `${safePrefix}_${time}_${node}`.slice(0, 40)
}

/** @endpoint staff_center.orderCustomerLookup 按手机号查询可关联的注册客户 */
export function staffOrderCustomerLookup(params: { mobile: string }) {
    return request.post<ManualOrderCustomer[]>('/staff_center/orderCustomerLookup', params, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.manualOrderOptions 本人可用的套餐与指定套餐的附加项 */
export function staffManualOrderOptions(data: ManualOrderPayload) {
    return request.post<ManualOrderOptionsResult>('/staff_center/manualOrderOptions', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.manualOrderPreview 录单费用试算 */
export function staffManualOrderPreview(data: ManualOrderPayload) {
    return request.post<ManualQuote>('/staff_center/manualOrderPreview', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.manualOrderCreate 创建本人录单订单（立即预占档期） */
export function staffManualOrderCreate(
    data: ManualOrderPayload & {
        submit_key: string
        quote_hash?: string
        selection_token?: string
        receipt?: ReceiptDraft
    }
) {
    return request.post<ManualOrderCreateResult>('/staff_center/manualOrderCreate', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.orderReceiptSubmit 提交线下收款凭证（补传 / 驳回重传 / 尾款提审） */
export function staffOrderReceiptSubmit(
    data: ReceiptDraft & { order_id: number; submit_key: string }
) {
    return request.post<ReceiptSubmitResult>('/staff_center/orderReceiptSubmit', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.manualCommercialCreate 登记商单（固定待收款并预占商单档期） */
export function staffCommercialOrderCreate(data: CommercialOrderPayload) {
    return request.post<ManualOrderCreateResult>('/staff_center/manualCommercialCreate', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}

/** @endpoint staff_center.orderBindUser 临时客户订单绑定线上用户 */
export function staffOrderBindUser(data: {
    order_id: number
    selection_token: string
    sync_contact?: boolean
    switch_to_online_pay?: 0 | 1 | boolean
}) {
    return request.post<OrderBindUserResult>('/staff_center/orderBindUser', data, {
        auth: true,
        dedupe: false,
        silent: true
    })
}
