-- Align legacy production column drift without rewriting financial records.
-- All guards run before the first non-transactional DDL. Backup is mandatory.
DROP PROCEDURE IF EXISTS wx_align_owned_columns_20261018;
DELIMITER $$
CREATE PROCEDURE wx_align_owned_columns_20261018()
BEGIN
    DECLARE previous_sql_mode TEXT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        SET SESSION sql_mode = previous_sql_mode;
        RESIGNAL;
    END;
    SET previous_sql_mode = @@SESSION.sql_mode;
    IF EXISTS (SELECT 1 FROM wx_order_status WHERE order_number IS NULL OR CHAR_LENGTH(order_number) > 32)
       OR EXISTS (SELECT 1 FROM wx_submitted_info WHERE order_number IS NULL OR CHAR_LENGTH(order_number) > 32
           OR pay_plan IS NULL OR pay_plan NOT REGEXP '^[0-9]{1,8}([.][0-9]{1,2})?$'
           OR CHAR_LENGTH(trade_state) > 20 OR CHAR_LENGTH(order_state) > 20)
       OR EXISTS (SELECT 1 FROM wx_users WHERE openid IS NULL OR CHAR_LENGTH(openid) > 64) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Owned column alignment blocked: incompatible existing values; no DDL applied';
    END IF;
    SET SESSION sql_mode = CONCAT_WS(',', NULLIF(previous_sql_mode, ''), 'STRICT_ALL_TABLES');
    ALTER TABLE wx_order_status MODIFY order_number VARCHAR(32) NOT NULL COMMENT '订单号（关联 wx_submitted_info）';
    ALTER TABLE wx_submitted_info
        MODIFY order_number VARCHAR(32) NOT NULL COMMENT '订单号',
        MODIFY pay_plan DECIMAL(10,2) NOT NULL COMMENT '支付金额',
        MODIFY trade_state VARCHAR(20) DEFAULT 'SUCCESS' COMMENT '支付状态',
        MODIFY order_state VARCHAR(20) DEFAULT '进行中' COMMENT '订单状态';
    ALTER TABLE wx_users MODIFY openid VARCHAR(64) NOT NULL COMMENT '用户微信OpenID';
    SET SESSION sql_mode = previous_sql_mode;
END$$
DELIMITER ;
CALL wx_align_owned_columns_20261018();
DROP PROCEDURE wx_align_owned_columns_20261018;
