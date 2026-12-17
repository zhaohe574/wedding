<?php

$parseEnvBool = static function ($value, bool $default = false): bool {
    if ($value === null) {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value)) {
        return (int)$value === 1;
    }
    if (is_string($value)) {
        $normalized = strtolower(trim($value));
        if (in_array($normalized, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'off', 'no', ''], true)) {
            return false;
        }
    }
    return $default;
};

$appDebug = $parseEnvBool(env('app_debug', false), false);
$dbDebug = $parseEnvBool(env('database.debug', false), false);
$fieldsCache = $parseEnvBool(env('database.fields_cache', null), !$appDebug);

return [
    // 默认使用的数据库连接配置
    'default'         => env('database.driver', 'mysql'),

    // 自定义时间查询规则
    'time_query_rule' => [],

    // 自动写入时间戳字段
    // true为自动识别类型 false关闭
    // 字符串则明确指定时间字段类型 支持 int timestamp datetime date
    'auto_timestamp'  => true,

    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',

    // 时间字段配置 配置格式：create_time,update_time
    'datetime_field'  => '',

    // 数据库连接配置信息
    'connections'     => [
        'mysql' => [
            // 数据库类型
            'type'            => env('database.type', 'mysql'),
            // 服务器地址
            'hostname'        => env('database.hostname', 'likeshop-mysql'),
            // 数据库名
            'database'        => env('database.database', 'localhost_likeadmin'),
            // 用户名
            'username'        => env('database.username', 'root'),
            // 密码
            // 密码保持原文，避免框架把 true、false 等字面值转换为布尔值。
            'password'        => \think\facade\Env::get()['DATABASE_PASSWORD'] ?? (getenv('PHP_DATABASE_PASSWORD') === false ? '' : getenv('PHP_DATABASE_PASSWORD')),
            // 端口
            'hostport'        => env('database.hostport', '3306'),
            // 数据库连接参数
            'params'          => [],
            // 数据库编码默认采用utf8
            'charset'         => env('database.charset', 'utf8mb4'),
            // 数据库表前缀
            'prefix'          => env('database.prefix', 'la_'),
            // 数据库部署方式:0 集中式(单一服务器),1 分布式(主从服务器)
            'deploy'          => 0,
            // 数据库读写是否分离 主从式有效
            'rw_separate'     => false,
            // 读写分离后 主服务器数量
            'master_num'      => 1,
            // 指定从服务器序号
            'slave_no'        => '',
            // 是否严格检查字段是否存在
            'fields_strict'   => true,
            // 是否需要断线重连
            'break_reconnect' => false,
            // 监听SQL
            // 注意：开启后会把完整 SQL 写入日志，包含 token、手机号等敏感值，
            // 仅当 APP_DEBUG 与 [DATABASE] DEBUG 均为真时才允许开启，生产环境强制关闭。
            'trigger_sql'     => $appDebug && $dbDebug,
            // 开启字段缓存（默认生产开启、开发关闭，可通过 [DATABASE] FIELDS_CACHE 显式覆盖）
            'fields_cache'    => $fieldsCache,
        ],

        // 更多的数据库配置信息
    ],
];
