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

namespace app\common\model;

use app\common\enum\CrontabEnum;
use think\model\concern\SoftDelete;

/**
 * 定时任务模型
 * Class Crontab
 * @package app\common\model
 */
class Crontab extends BaseModel
{
    use SoftDelete;

    protected $deleteTime = 'delete_time';

    protected $name = 'dev_crontab';


    /**
     * @notes 探测运行健康列是否已就绪（静态缓存，避免未跑迁移的环境报 Unknown column）
     * @return bool
     */
    public static function hasHealthColumns(): bool
    {
        static $has = null;

        if ($has !== null) {
            return $has;
        }

        $has = false;
        try {
            $table = (new static())->getTable();
            $rows = \think\facade\Db::query('SHOW COLUMNS FROM `' . $table . '`');
            foreach ($rows as $row) {
                if (($row['Field'] ?? '') === 'last_run_status') {
                    $has = true;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $has = false;
        }

        return $has;
    }


    /**
     * @notes 类型获取器
     * @param $value
     * @return string
     * @author 段誉
     * @date 2022/3/29 12:05
     */
    public function getTypeDescAttr($value)
    {
        $desc = [
            CrontabEnum::CRONTAB => '定时任务',
            CrontabEnum::DAEMON => '守护进程',
        ];
        return $desc[$value] ?? '';
    }


    /**
     * @notes 状态获取器
     * @param $value
     * @return string
     * @author 段誉
     * @date 2022/3/29 12:06
     */
    public function getStatusDescAttr($value)
    {
        $desc = [
            CrontabEnum::START => '启用',
            CrontabEnum::STOP => '停用',
            CrontabEnum::ERROR => '历史错误',
        ];
        return $desc[$value] ?? '';
    }


    /**
     * @notes 运行健康状态获取器
     * @param $value
     * @return string
     */
    public function getLastRunStatusDescAttr($value)
    {
        $desc = [
            CrontabEnum::RUN_STATUS_IDLE => '未运行',
            CrontabEnum::RUN_STATUS_SUCCESS => '成功',
            CrontabEnum::RUN_STATUS_PARTIAL_FAIL => '部分失败',
            CrontabEnum::RUN_STATUS_FAILED => '失败',
        ];
        return $desc[$value] ?? '';
    }


    /**
     * @notes 最近成功时间获取器
     * @param $value
     * @return string
     */
    public function getLastSuccessTimeAttr($value)
    {
        return empty($value) || (int)$value <= 0 ? '' : date('Y-m-d H:i:s', (int)$value);
    }


    /**
     * @notes 下次重试时间获取器
     * @param $value
     * @return string
     */
    public function getNextRetryTimeAttr($value)
    {
        return empty($value) || (int)$value <= 0 ? '' : date('Y-m-d H:i:s', (int)$value);
    }


    /**
     * @notes 最后执行时间获取器
     * @param $value
     * @return string
     * @author 段誉
     * @date 2022/3/29 12:06
     */
    public function getLastTimeAttr($value)
    {
        return empty($value) ? '' : date('Y-m-d H:i:s', $value);
    }
}