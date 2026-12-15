import type { OrderExecutionDetail, OrderHandover } from '@shared/contracts'
import { ElMessageBox } from 'element-plus'
import { h } from 'vue'

/** 按详情最新版本逐单确认交接，缺项只允许查看原因。 */
export async function confirmHandover(order: OrderExecutionDetail): Promise<OrderHandover | undefined> {
    const execution = order.execution
    if (!execution) {
        await ElMessageBox.alert('服务项暂不可用，请刷新订单后重试', '现场核对')
        return
    }
    const rows = execution.items.map(item =>
        h('p', { key: item.id }, [item.staff_name, item.package_name, item.status_text].join(' · '))
    )
    const content = h('div', [
        h('strong', order.order_sn), ...rows,
        h('p', execution.balance_effect),
        h('p', execution.blocked_reason || '已核对本单全部服务项与现场交接？')
    ])
    if (!execution.can_complete) {
        await ElMessageBox.alert(content, '现场核对')
        return
    }
    const confirmed = await ElMessageBox.confirm(content, '现场核对', {
        confirmButtonText: '确认交接并完工', cancelButtonText: '返回'
    }).catch(() => false)
    if (confirmed) return { id: order.id, execution_version: execution.version, handover_confirmed: 1 }
}
