-- Allow bootstrap/skip tracker rows whose checksum is intentionally unknown.
-- Fresh runners already create checksum as NULL; this migrates older tracker tables.
ALTER TABLE `wx_schema_migrations`
    MODIFY `checksum` CHAR(64) NULL;
