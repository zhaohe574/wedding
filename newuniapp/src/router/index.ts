import routes from 'uni-router-routes'
import { createRouter } from 'uniapp-router-next'

import { useUserStore } from '@/stores/user'
import cache from '@/utils/cache'
import { BACK_URL, BACK_URL_AT } from '@/enums/constantEnums'
import { captureOaInvitation, OA_BINDING_PATH } from '@/utils/oa-invitation'
import { getLockedStaffDetailUrl, isShareLocked, isUrlAllowedInShareLock } from '@/utils/share-lock'

/**
 * 路由守卫。
 *
 * 规则：
 *   1. 未登录访问 meta.auth 页面 → 跳登录，并把目标路径存进 BACK_URL，登录后回跳
 *   2. 登录页在白名单（meta.white），不拦截
 *   3. 只做跳转决策，不做业务判断 —— 业务判断放页面或 composable
 *
 * ⚠️ BACK_URL 只代表「被拦下来的那一页」，不等于「登录后一律去那里」。
 *   内页里点某个动作（收藏 / 预约 / 提交）才触发登录的，用户本该回到原页面、
 *   并且保留已选内容，那种情况不能写 BACK_URL —— 写了就会把用户带到别处、
 *   甚至因为页面被重建而丢掉选择。登录页据此区分两种来源，见 login.vue 的 finish()。
 */
const router = createRouter({
    routes: [
        ...routes,
        {
            path: '*',
            redirect() {
                return { path: isShareLocked.value ? getLockedStaffDetailUrl() : '/pages/index/index' }
            }
        }
    ],
    debug: import.meta.env.DEV,
    //@ts-ignore uni 平台标识
    platform: process.env.UNI_PLATFORM,
    h5: {}
})

router.beforeEach((to: any) => {
    // 分享单人独占：锁定态下只放行该人员与履约链路，其余一律回到锁定详情页
    if (isShareLocked.value && !isUrlAllowedInShareLock(String(to?.fullPath || to?.path || ''))) {
        return getLockedStaffDetailUrl()
    }

    const userStore = useUserStore()

    // 服务号邀请凭据：只要导航目标带 invitation 参数就先捕获/清理，与登录拦截无关
    captureOaInvitation(to?.path || '', to?.query || {})

    if (to?.meta?.auth && !userStore.isLogin) {
        // 服务号绑定页：BACK_URL 只写纯路径，严禁把 ?invitation=... 凭据写进缓存
        //（凭据由 oa-invitation 单独限时保存，登录后从那里回填）
        const isOaBinding = '/' + String(to?.path || '').replace(/^\//, '') === OA_BINDING_PATH
        cache.set(BACK_URL, isOaBinding ? OA_BINDING_PATH : to.fullPath)
        // 时间戳：登录页只认「刚刚被拦下」的目标，避免用户放弃登录后再进来被带到旧页面
        cache.set(BACK_URL_AT, Date.now())
        return '/pages/login/login'
    }

    return true
})

export default router
