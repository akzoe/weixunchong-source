-- wx_submitted_info 城市精确查询列与索引
-- 目的：替代首页 top-info 的 pay_lostarea LIKE '% 城市 %' 扫描。

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_submitted_info_city_columns//

CREATE PROCEDURE patch_wx_submitted_info_city_columns()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_province'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_province` VARCHAR(100) DEFAULT '' COMMENT '走失省份' AFTER `pay_lostarea`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_city'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_city` VARCHAR(100) DEFAULT '' COMMENT '走失城市' AFTER `pay_province`;
    END IF;

    UPDATE `wx_submitted_info`
       SET `pay_province` = TRIM(SUBSTRING_INDEX(`pay_lostarea`, ' ', 1)),
           `pay_city` = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(`pay_lostarea`, ' ', 2), ' ', -1))
     WHERE (`pay_city` IS NULL OR `pay_city` = '')
       AND `pay_lostarea` IS NOT NULL
       AND `pay_lostarea` != '';

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND INDEX_NAME = 'idx_pay_city'
    ) THEN
        ALTER TABLE `wx_submitted_info` ADD INDEX `idx_pay_city` (`pay_city`);
    END IF;
END//

CALL patch_wx_submitted_info_city_columns()//

DROP PROCEDURE IF EXISTS patch_wx_submitted_info_city_columns//

DELIMITER ;
