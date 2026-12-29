-- ============================================================
-- 修复字段语义错位：pay_petage → pay_petsize
-- 创建日期: 2026-05-24
-- 说明:
--   字段 pay_petage 实际存储的是宠物体型（小型/中型/大型），
--   而非年龄，字段名严重误导。重命名为 pay_petsize 以匹配实际语义。
--
-- 影响范围:
--   - controllers/HomeController.php:62,144
--   - controllers/PosterController.php:111,160
--   - controllers/OrderController.php:21
--   - core/service/SubmissionService.php:76
--
-- 幂等：重复执行无副作用
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS rename_pay_petage_to_pay_petsize//

CREATE PROCEDURE rename_pay_petage_to_pay_petsize()
BEGIN
    -- 检查旧字段是否存在
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_petage'
    ) THEN
        -- 检查新字段是否已存在（防止重复执行）
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_submitted_info'
              AND COLUMN_NAME = 'pay_petsize'
        ) THEN
            -- 重命名字段
            ALTER TABLE `wx_submitted_info`
            CHANGE COLUMN `pay_petage` `pay_petsize` VARCHAR(10) DEFAULT ''
            COMMENT '宠物体型(小型/中型/大型)';
        END IF;
    END IF;
END//

DELIMITER ;

CALL rename_pay_petage_to_pay_petsize();

DROP PROCEDURE IF EXISTS rename_pay_petage_to_pay_petsize;

-- ============================================================
-- 回滚（仅参考，生产回滚需要先确认数据完整性）：
--   ALTER TABLE wx_submitted_info
--   CHANGE COLUMN pay_petsize pay_petage VARCHAR(10) DEFAULT ''
--   COMMENT '宠物体型(小型/中型/大型)';
-- ============================================================
