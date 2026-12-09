-- 后台录单规则收紧与商单录入：登记 3 个订单操作按钮权限，并补授给已拥有线下建单权限的角色。
--
-- 背景：
--   1) 后台录单新增「录入商单」（ops.order/addCommercial）；
--   2) 临时客户线下凭证改为后台上传 + 审核（ops.order/uploadOfflineVoucher）；
--   3) 临时客户订单可绑定线上用户（ops.order/bindUser）。
-- 权限标识必须与控制器 action 完全一致（ops 别名同步登记），否则 AuthMiddleware 会拒绝。
-- 三段 SQL 均可重复执行：菜单按 perms 判重，角色授权按 (role_id, menu_id) 判重。

-- ---- ops.order/addCommercial ----
INSERT INTO `la_system_menu` (`pid`,`type`,`name`,`perms`,`create_time`,`update_time`)
SELECT MIN(`id`), 'A', '录入商单', 'ops.order/addCommercial', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM `la_system_menu`
WHERE `perms` = 'ops.order/lists' HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `la_system_menu`) AS existing WHERE existing.`perms` = 'ops.order/addCommercial');

-- ---- ops.order/uploadOfflineVoucher ----
INSERT INTO `la_system_menu` (`pid`,`type`,`name`,`perms`,`create_time`,`update_time`)
SELECT MIN(`id`), 'A', '上传线下凭证', 'ops.order/uploadOfflineVoucher', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM `la_system_menu`
WHERE `perms` = 'ops.order/lists' HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `la_system_menu`) AS existing WHERE existing.`perms` = 'ops.order/uploadOfflineVoucher');

-- ---- ops.order/bindUser ----
INSERT INTO `la_system_menu` (`pid`,`type`,`name`,`perms`,`create_time`,`update_time`)
SELECT MIN(`id`), 'A', '绑定线上用户', 'ops.order/bindUser', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM `la_system_menu`
WHERE `perms` = 'ops.order/lists' HAVING MIN(`id`) IS NOT NULL AND NOT EXISTS (SELECT 1 FROM (SELECT `perms` FROM `la_system_menu`) AS existing WHERE existing.`perms` = 'ops.order/bindUser');

-- ---- 补授角色：已拥有 ops.order/addOffline 的角色自动获得 3 个新按钮权限 ----
INSERT INTO `la_system_role_menu` (`role_id`,`menu_id`)
SELECT DISTINCT rm.`role_id`, target.`id`
FROM `la_system_role_menu` rm
INNER JOIN `la_system_menu` anchor ON anchor.`id` = rm.`menu_id` AND anchor.`perms` = 'ops.order/addOffline'
INNER JOIN `la_system_menu` target ON target.`perms` = 'ops.order/addCommercial'
WHERE NOT EXISTS (
    SELECT 1 FROM (SELECT `role_id`, `menu_id` FROM `la_system_role_menu`) AS granted
    WHERE granted.`role_id` = rm.`role_id` AND granted.`menu_id` = target.`id`
);

INSERT INTO `la_system_role_menu` (`role_id`,`menu_id`)
SELECT DISTINCT rm.`role_id`, target.`id`
FROM `la_system_role_menu` rm
INNER JOIN `la_system_menu` anchor ON anchor.`id` = rm.`menu_id` AND anchor.`perms` = 'ops.order/addOffline'
INNER JOIN `la_system_menu` target ON target.`perms` = 'ops.order/uploadOfflineVoucher'
WHERE NOT EXISTS (
    SELECT 1 FROM (SELECT `role_id`, `menu_id` FROM `la_system_role_menu`) AS granted
    WHERE granted.`role_id` = rm.`role_id` AND granted.`menu_id` = target.`id`
);

INSERT INTO `la_system_role_menu` (`role_id`,`menu_id`)
SELECT DISTINCT rm.`role_id`, target.`id`
FROM `la_system_role_menu` rm
INNER JOIN `la_system_menu` anchor ON anchor.`id` = rm.`menu_id` AND anchor.`perms` = 'ops.order/addOffline'
INNER JOIN `la_system_menu` target ON target.`perms` = 'ops.order/bindUser'
WHERE NOT EXISTS (
    SELECT 1 FROM (SELECT `role_id`, `menu_id` FROM `la_system_role_menu`) AS granted
    WHERE granted.`role_id` = rm.`role_id` AND granted.`menu_id` = target.`id`
);
