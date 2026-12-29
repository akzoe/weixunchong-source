-- Durable review queue for expired vouchers whose payment_channel is not an exact refund adapter.
-- This evidence deliberately does not create a wx_refund_requests row or mutate voucher entitlement.

CREATE TABLE IF NOT EXISTS `wx_refund_channel_quarantines` (
    `voucher_id` INT NOT NULL,
    `detected_channel` VARCHAR(64) NULL,
    `reason` VARCHAR(64) NOT NULL,
    `first_seen_at` DATETIME NOT NULL,
    `last_seen_at` DATETIME NOT NULL,
    `last_selected_at` DATETIME NOT NULL,
    `seen_count` INT UNSIGNED NOT NULL DEFAULT 1,
    `review_status` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `reviewed_at` DATETIME NULL,
    `reviewed_by` VARCHAR(64) NULL,
    `review_note` VARCHAR(500) NULL,
    PRIMARY KEY (`voucher_id`),
    KEY `idx_review_selection` (`review_status`, `last_selected_at`, `voucher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
