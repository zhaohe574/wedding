<?php
declare(strict_types=1);

/**
 * 增量迁移：创建铁三角备婚交付与现场场控系统 9 张核心表：
 * - la_staff_music_track（婚礼配乐曲库）
 * - la_staff_ceremony_block_tpl（仪式环节积木母版）
 * - la_staff_ceremony_flow_tpl（整场仪式组合母版）
 * - la_staff_day_plan_tpl（管家全天模块与婚品致辞母版）
 * - la_order_wedding_workspace（订单婚礼协同主舱）
 * - la_order_ceremony_program（仪式流程与听觉彩排版本）
 * - la_order_day_timeline（管家全天动态时间轴与亲友角色切片节点）
 * - la_order_material_prop（备婚物资核对与现场贵重道具点收归还）
 * - la_order_speech_submission（父母致辞与新人誓言提报箱）
 *
 * 默认只读预检；传入 --apply 执行变更：
 *   php server/database/migrations/20261209_wedding_execution_suite.php
 *   php server/database/migrations/20261209_wedding_execution_suite.php --apply
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$app = new \think\App($serverRoot . DIRECTORY_SEPARATOR);
$app->initialize();

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, '迁移失败：' . $error->getMessage() . "\n");
    exit(1);
});

$db = \think\facade\Db::connect();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
if (!preg_match('/^[a-zA-Z0-9_]*$/', $prefix)) {
    throw new RuntimeException('数据库表前缀不合法');
}

$apply = in_array('--apply', $argv, true);
$existingTables = array_map(
    static fn (array $row): string => (string)array_values($row)[0],
    $db->query('SHOW TABLES')
);

$definitions = [
    $prefix . 'staff_music_track' => <<<SQL
CREATE TABLE `{$prefix}staff_music_track` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `owner_type` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'staff' COMMENT '归属类型:platform/staff',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属服务人员ID(platform为0)',
  `title` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '曲目名称',
  `subtitle` varchar(160) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '副标题/艺术家/风格描述',
  `audio_url` varchar(500) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '音频文件地址',
  `duration_sec` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '音频时长(秒)',
  `mood_image_url` varchar(500) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '默认情绪氛围底图',
  `default_cues_json` longtext COLLATE utf8mb4_general_ci COMMENT '预切Cue点JSON数组:[{sec,label,action_tip}]',
  `scene_tags` varchar(255) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '适用场景标签(逗号分隔)',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '状态:0=停用,1=启用',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_owner_staff_status` (`owner_type`,`staff_id`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='婚礼配乐曲库表'
SQL,
    $prefix . 'staff_ceremony_block_tpl' => <<<SQL
CREATE TABLE `{$prefix}staff_ceremony_block_tpl` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `owner_type` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'staff' COMMENT '归属类型:platform/staff',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属服务人员ID',
  `act_code` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'act1' COMMENT '所属幕次:act1/act2/act3/act4',
  `block_title` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '环节积木标题',
  `action_prompt` varchar(255) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '现场动作与走位提示',
  `mc_design_tpl` text COLLATE utf8mb4_general_ci COMMENT '主持人设计文案母版(支持{groom_name}等变量)',
  `mood_image_url` varchar(500) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '情绪氛围底图',
  `default_track_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '默认绑定配乐ID',
  `candidate_track_ids_json` text COLLATE utf8mb4_general_ci COMMENT '预置备选配乐ID列表JSON',
  `director_cue_json` text COLLATE utf8mb4_general_ci COMMENT '督导指令JSON:{standby_tip,light_tip,mic_tip,prop_tags}',
  `linked_material_keys_json` text COLLATE utf8mb4_general_ci COMMENT '联动婚品物资键JSON数组',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '状态:0=停用,1=启用',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_owner_act` (`owner_type`,`staff_id`,`act_code`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='仪式环节积木母版表'
SQL,
    $prefix . 'staff_ceremony_flow_tpl' => <<<SQL
CREATE TABLE `{$prefix}staff_ceremony_flow_tpl` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `owner_type` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'staff' COMMENT '归属类型:platform/staff',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属服务人员ID',
  `tpl_name` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '母版名称',
  `style_tag` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '风格标签',
  `acts_schema_json` longtext COLLATE utf8mb4_general_ci COMMENT '幕次结构与积木组合JSON(支持一曲贯通)',
  `is_default` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否默认母版:0=否,1=是',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '状态:0=停用,1=启用',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_owner_status` (`owner_type`,`staff_id`,`status`,`is_default`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='整场仪式组合母版表'
SQL,
    $prefix . 'staff_day_plan_tpl' => <<<SQL
CREATE TABLE `{$prefix}staff_day_plan_tpl` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `owner_type` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'staff' COMMENT '归属类型:platform/staff',
  `staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '所属服务人员ID',
  `tpl_type` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'timeline_module' COMMENT 'timeline_module/material_pack/speech_sample',
  `module_key` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT 'pickup_home/first_look/tea_ceremony/rehearsal/banquet等',
  `tpl_name` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '母版名称',
  `content_json` longtext COLLATE utf8mb4_general_ci COMMENT '母版内容JSON',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `status` tinyint(1) unsigned NOT NULL DEFAULT '1' COMMENT '状态:0=停用,1=启用',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_owner_type_module` (`owner_type`,`staff_id`,`tpl_type`,`module_key`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='管家全天模块与婚品致辞母版表'
SQL,
    $prefix . 'order_wedding_workspace' => <<<SQL
CREATE TABLE `{$prefix}order_wedding_workspace` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '关联订单ID',
  `lead_staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '铁三角主责服务人员ID',
  `extra_collaborators_json` text COLLATE utf8mb4_general_ci COMMENT '额外增派铁三角成员JSON',
  `groom_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新郎姓名',
  `groom_pinyin` varchar(128) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新郎姓名注音',
  `bride_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新娘姓名',
  `bride_pinyin` varchar(128) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新娘姓名注音',
  `groom_parents` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新郎父母称谓',
  `bride_parents` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新娘父母称谓',
  `vip_titles_json` text COLLATE utf8mb4_general_ci COMMENT '证婚人/领导头衔与注音JSON',
  `taboo_alerts_json` text COLLATE utf8mb4_general_ci COMMENT '避讳红线置顶警示JSON',
  `couple_share_token` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '新人协同分享令牌',
  `pad_console_code` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '现场Pad控台激活码',
  `pad_console_expire_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT 'Pad控台激活码过期时间戳',
  `ceremony_status` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'draft' COMMENT 'draft/published/confirmed',
  `confirmed_version` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '新人确认的流程版本号',
  `confirmed_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '确认时间戳',
  `confirmed_by_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '确认人姓名',
  `memorial_status` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'none' COMMENT 'none/draft/published',
  `memorial_photos_json` text COLLATE utf8mb4_general_ci COMMENT '声音纪念卡照片JSON',
  `memorial_published_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '纪念卡发布时间戳',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_order_id` (`order_id`),
  UNIQUE KEY `uniq_couple_share_token` (`couple_share_token`),
  KEY `idx_lead_staff` (`lead_staff_id`,`ceremony_status`),
  KEY `idx_pad_console_code` (`pad_console_code`,`pad_console_expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='订单婚礼协同主舱表'
SQL,
    $prefix . 'order_ceremony_program' => <<<SQL
CREATE TABLE `{$prefix}order_ceremony_program` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '协同主舱ID',
  `version_no` int(11) unsigned NOT NULL DEFAULT '1' COMMENT '流程版本号',
  `title` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '版本标题',
  `summary_json` text COLLATE utf8mb4_general_ci COMMENT '版本摘要JSON',
  `acts_json` longtext COLLATE utf8mb4_general_ci COMMENT '幕次与场景完整结构JSON',
  `current_live_scene_no` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '现场当前执行场景序号',
  `is_locked_snapshot` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否锁定快照:0=否,1=是',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_workspace_version` (`workspace_id`,`version_no`),
  KEY `idx_workspace_locked` (`workspace_id`,`is_locked_snapshot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='仪式流程与听觉彩排版本表'
SQL,
    $prefix . 'order_day_timeline' => <<<SQL
CREATE TABLE `{$prefix}order_day_timeline` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '协同主舱ID',
  `module_key` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '流程模块键',
  `base_time` varchar(8) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '08:00' COMMENT '基准时间',
  `delay_offset_min` int(11) NOT NULL DEFAULT '0' COMMENT '顺延分钟数',
  `effective_time` varchar(8) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '08:00' COMMENT '生效时间(含顺延)',
  `title` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '节点标题',
  `location_name` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '地点名称',
  `address` varchar(255) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '详细地址',
  `latitude` decimal(10,6) DEFAULT NULL COMMENT '纬度',
  `longitude` decimal(10,6) DEFAULT NULL COMMENT '经度',
  `visible_roles_json` text COLLATE utf8mb4_general_ci COMMENT '可见角色JSON数组',
  `role_tips_json` text COLLATE utf8mb4_general_ci COMMENT '分角色提示JSON',
  `contacts_json` text COLLATE utf8mb4_general_ci COMMENT '联系人JSON',
  `is_done` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否已完成:0=否,1=是',
  `done_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '完成时间戳',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_workspace_sort` (`workspace_id`,`sort`,`effective_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='管家全天动态时间轴与亲友角色切片节点表'
SQL,
    $prefix . 'order_material_prop' => <<<SQL
CREATE TABLE `{$prefix}order_material_prop` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '协同主舱ID',
  `category` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'ceremony' COMMENT '物资分类',
  `item_name` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '物资/道具名称',
  `quantity_text` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '1份' COMMENT '数量描述',
  `source_party` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'couple' COMMENT 'couple/hotel/team',
  `is_critical_prop` tinyint(1) unsigned NOT NULL DEFAULT '0' COMMENT '是否贵重道具:0=否,1=是',
  `prepare_status` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'todo' COMMENT 'todo/ready',
  `keeper_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '当前保管人姓名',
  `keeper_mobile` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '当前保管人电话',
  `handover_status` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'with_keeper' COMMENT 'with_keeper/director_received/returned',
  `received_by_staff_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '点收督导人员ID',
  `received_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '点收时间戳',
  `returned_to_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '归还对象姓名',
  `returned_at` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '归还时间戳',
  `remark` varchar(255) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '备注',
  `sort` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '排序权重',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  KEY `idx_workspace_critical` (`workspace_id`,`is_critical_prop`,`handover_status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='备婚物资核对与现场贵重道具点收归还表'
SQL,
    $prefix . 'order_speech_submission' => <<<SQL
CREATE TABLE `{$prefix}order_speech_submission` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` int(11) unsigned NOT NULL DEFAULT '0' COMMENT '协同主舱ID',
  `speech_role` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'groom_vow' COMMENT '致辞角色',
  `speaker_name` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '' COMMENT '致辞人姓名',
  `content_text` longtext COLLATE utf8mb4_general_ci COMMENT '致辞正文',
  `image_urls_json` text COLLATE utf8mb4_general_ci COMMENT '附图JSON数组',
  `updated_by_role` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'couple' COMMENT '最后更新人角色',
  `create_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
  `delete_time` int(10) unsigned DEFAULT NULL COMMENT '删除时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_workspace_speech_role` (`workspace_id`,`speech_role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='父母致辞与新人誓言提报箱表'
SQL,
];

$pendingCount = 0;
foreach ($definitions as $tableName => $sql) {
    if (in_array($tableName, $existingTables, true)) {
        echo "{$tableName} 已存在，跳过。\n";
        continue;
    }
    $pendingCount++;
    echo ($apply ? '[APPLY] ' : '[PLAN]  ') . "CREATE TABLE `{$tableName}` (...)\n";
    if ($apply) {
        $db->execute($sql);
    }
}

if ($pendingCount === 0) {
    echo "铁三角备婚执行套件数据表均已存在，无需变更。\n";
    exit(0);
}

echo $apply ? "执行完成（新建 {$pendingCount} 张表）。\n" : "预检完成（待建 {$pendingCount} 张表，传入 --apply 执行）。\n";
