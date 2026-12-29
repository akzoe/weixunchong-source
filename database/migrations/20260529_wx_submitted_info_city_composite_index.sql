-- 首页同城生效订单查询复合索引

DROP PROCEDURE IF EXISTS patch_wx_submitted_info_city_composite_index;
DELIMITER //
CREATE PROCEDURE patch_wx_submitted_info_city_composite_index()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND INDEX_NAME = 'idx_pay_city_state_time'
    ) THEN
        ALTER TABLE `wx_submitted_info`
            ADD INDEX `idx_pay_city_state_time` (`pay_city`, `trade_state`, `order_state`, `pay_time_stamp`);
    END IF;
END//
DELIMITER ;
CALL patch_wx_submitted_info_city_composite_index();
DROP PROCEDURE IF EXISTS patch_wx_submitted_info_city_composite_index;