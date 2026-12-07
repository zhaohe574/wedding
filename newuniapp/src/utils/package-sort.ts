/**
 * 挑选服务人员套餐排序：推荐 > 手动排序 > 价格（从高到低）> id。
 * 与后端 ServicePackage::sortForSelection 同口径，兼容扁平与 .package 嵌套字段。
 */
export function sortStaffPackages<T = any>(list: T[]): T[] {
    if (!Array.isArray(list) || list.length <= 1) {
        return Array.isArray(list) ? list.slice() : []
    }

    return list.slice().sort((a: any, b: any) => {
        const recommendA = Number(a?.is_recommend ?? a?.package?.is_recommend ?? 0) === 1 ? 1 : 0
        const recommendB = Number(b?.is_recommend ?? b?.package?.is_recommend ?? 0) === 1 ? 1 : 0
        if (recommendA !== recommendB) return recommendB - recommendA

        const sortA = Number(a?.sort ?? a?.package?.sort ?? 0) || 0
        const sortB = Number(b?.sort ?? b?.package?.sort ?? 0) || 0
        if (sortA !== sortB) return sortB - sortA

        // 换算成分整数比较，避免浮点误差
        const priceA = Math.round((Number(a?.price ?? a?.package?.price ?? 0) || 0) * 100)
        const priceB = Math.round((Number(b?.price ?? b?.package?.price ?? 0) || 0) * 100)
        if (priceA !== priceB) return priceB - priceA

        const idA = Number(a?.package_id ?? a?.id ?? a?.package?.id ?? 0) || 0
        const idB = Number(b?.package_id ?? b?.id ?? b?.package?.id ?? 0) || 0
        return idB - idA
    })
}
