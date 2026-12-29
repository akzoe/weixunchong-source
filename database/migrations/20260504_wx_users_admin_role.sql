DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_users_admin_role//

CREATE PROCEDURE patch_wx_users_admin_role()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_users'
          AND COLUMN_NAME = 'admin_role'
    ) THEN
        ALTER TABLE `wx_users`
        ADD COLUMN `admin_role` VARCHAR(20) DEFAULT NULL COMMENT 'Dashboard admin role: admin/operator/auditor' AFTER `avatar_url`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_users'
          AND INDEX_NAME = 'idx_admin_role'
    ) THEN
        CREATE INDEX `idx_admin_role` ON `wx_users`(`admin_role`);
    END IF;
END//

DELIMITER ;

CALL patch_wx_users_admin_role();

DROP PROCEDURE IF EXISTS patch_wx_users_admin_role;
