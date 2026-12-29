-- Preserve explicit v1 immediate-public consent recorded before version-scoped consent existed.
-- Only managed delivery facts are copied; legacy voucher, order and submitted-info tables are untouched.

UPDATE wx_pet_delivery_versions
SET immediate_public_authorized = 1
WHERE version_number = 1
  AND immediate_public_authorized = 0
  AND EXISTS (
      SELECT 1 FROM wx_pet_deliveries d
      WHERE d.id = wx_pet_delivery_versions.delivery_id
        AND d.auto_public_authorized = 1
  );
