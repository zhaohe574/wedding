<?php

// +----------------------------------------------------------------------
// | 日志设置
// +----------------------------------------------------------------------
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

return [
    // 默认日志记录通道
    'default'      => env('log.channel', 'file'),
    // 日志记录级别（生产关闭 sql / debug 落盘，防止敏感参数与高频 SQL 撑爆磁盘）
    'level'        => $appDebug ? [] : ['error', 'warning', 'notice', 'info'],
    // 日志类型记录的通道 ['error'=>'email',...]
    'type_channel' => [],
    // 关闭全局日志写入
    'close'        => false,
    // 全局日志处理 支持闭包
    'processor'    => null,

    // 日志通道列表
    'channels'     => [
        'file' => [
            // 日志记录方式
            'type'           => 'File',
            // 日志保存目录
            'path'           => '',
            // 单文件日志写入
            'single'         => false,
            // 独立日志级别
            'apart_level'    => [],
            // 最大日志文件数量（0 表示不清理，会无限增长；保留 30 天）
            'max_files'      => 30,
            // 使用JSON格式记录
            'json'           => false,
            // 日志处理
            'processor'      => null,
            // 关闭通道日志写入
            'close'          => false,
            // 日志输出格式化
            'format'         => '[%s][%s] %s',
            // 是否实时写入
            'realtime_write' => false,
        ],
        // 其它日志通道配置
    ],

];
