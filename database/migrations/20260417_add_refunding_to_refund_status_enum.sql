-- ============================================================
-- wx_refund_requests.status 扩展 ENUM 加入 'refunding'
-- 创建日期: 2026-04-17
-- 说明: RefundController 在 API 已受理但尚未回调时写入 'refunding' 中间态，
--       但原建表脚本 ENUM 未包含，导致严格 sql_mode 下截断为 ''。
--       此脚本幂等，可重复执行。
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS patch_refund_status_enum//

CREATE PROCEDURE patch_refund_status_enum()
BEGIN
    DECLARE col_type TEXT;

    SELECT COLUMN_TYPE INTO col_type
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'wx_refund_requests'
       AND COLUMN_NAME  = 'status'
     LIMIT 1;

    IF col_type IS NOT NULL AND FIND_IN_SET('refunding', REPLACE(REPLACE(REPLACE(col_type, 'enum(', ''), ')', ''), '''', '')) = 0 THEN
        ALTER TABLE `wx_refund_requests`
        MODIFY COLUMN `status`
        ENUM('pending','approved','refunding','rejected','completed','failed')
        NOT NULL DEFAULT 'pending'
        COMMENT '状态: pending待审核,approved已批准,refunding处理中,rejected已拒绝,completed已完成,failed失败';
    END IF;
END//

DELIMITER ;

CALL patch_refund_status_enum();
DROP PROCEDURE IF EXISTS patch_refund_status_enum;
