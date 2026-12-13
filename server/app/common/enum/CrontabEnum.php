<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\common\enum;

/**
 * 定时任务枚举
 * Class CrontabEnum
 * @package app\common\enum
 */
class CrontabEnum
{
    /**
     * 类型
     * CRONTAB 定时任务
     */
    const CRONTAB = 1;
    const DAEMON = 2;

    /**
     * 定时任务状态（调度开关）
     * ERROR 仅为历史兼容，不再由调度器写入
     */
    const START = 1;
    const STOP = 2;
    const ERROR = 3;

    /**
     * 运行健康状态（与调度开关 status 分离）
     */
    const RUN_STATUS_IDLE = 0;          // 未运行
    const RUN_STATUS_SUCCESS = 1;       // 成功
    const RUN_STATUS_PARTIAL_FAIL = 2;  // 部分失败
    const RUN_STATUS_FAILED = 3;        // 失败

    /**
     * 子命令退出码约定
     */
    const EXIT_OK = 0;
    const EXIT_PARTIAL_FAIL = 2;
}