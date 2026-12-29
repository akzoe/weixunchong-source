-- wx_schema_migrations.filename length normalization for utf8mb4 unique index safety.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_schema_migrations_filename_191_20260528//

CREATE PROCEDURE patch_wx_schema_migrations_filename_191_20260528()
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_schema_migrations'
           AND COLUMN_NAME = 'filename'
           AND CHARACTER_MAXIMUM_LENGTH > 191
    ) THEN
        ALTER TABLE `wx_schema_migrations` MODIFY `filename` VARCHAR(191) NOT NULL;
    END IF;
END//

CALL patch_wx_schema_migrations_filename_191_20260528()//
DROP PROCEDURE IF EXISTS patch_wx_schema_migrations_filename_191_20260528//

DELIMITER ;