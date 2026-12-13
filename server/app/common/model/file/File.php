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

namespace app\common\model\file;

use app\common\model\BaseModel;
use think\facade\Db;
use think\model\concern\SoftDelete;
use Throwable;

class File extends BaseModel
{
    use SoftDelete;
    protected $deleteTime = 'delete_time';

    /**
     * @notes 回收站保留天数
     */
    public const RECYCLE_RETENTION_DAYS = 30;

    /**
     * @notes 进程内静态缓存：素材表是否已具备回收站列
     */
    private static ?bool $hasRecycleColumns = null;

    /**
     * @notes 探测素材表是否已具备回收站列（SHOW COLUMNS 进程内缓存，异常兜底返回 false，保证未跑迁移环境平稳降级）
     */
    public static function hasRecycleColumns(): bool
    {
        if (self::$hasRecycleColumns !== null) {
            return self::$hasRecycleColumns;
        }

        try {
            $prefix = (string)config('database.connections.mysql.prefix', 'la_');
            $rows = (array)Db::query("SHOW COLUMNS FROM `{$prefix}file`");
            $names = [];
            foreach ($rows as $row) {
                $row = array_change_key_case((array)$row, CASE_LOWER);
                if (isset($row['field'])) {
                    $names[] = (string)$row['field'];
                }
            }
            self::$hasRecycleColumns = in_array('recycle_expire_time', $names, true)
                && in_array('deleted_by_admin_id', $names, true);
        } catch (Throwable) {
            self::$hasRecycleColumns = false;
        }

        return self::$hasRecycleColumns;
    }
}