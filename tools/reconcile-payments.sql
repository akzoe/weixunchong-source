SELECT CASE WHEN LEFT(i.channel, 7) = 'wechat_' THEN 'wechat' ELSE i.channel END AS channel,
       'payment' AS kind, i.out_trade_no, '' AS refund_no,
       COALESCE(NULLIF(i.provider_transaction_id, ''), v.wx_transaction_id, '') AS transaction_id,
       CAST(i.amount * 100 AS SIGNED) AS amount_fen,
       CASE WHEN i.status = 'matched' AND (
           (v.id IS NULL AND i.payment_confirmed_at IS NOT NULL AND i.provider_transaction_id <> '')
           OR (v.price = i.amount AND v.wx_transaction_id <> ''
               AND v.payment_channel = CASE WHEN LEFT(i.channel, 7) = 'wechat_' THEN 'wechat' ELSE i.channel END
               AND (NULLIF(i.provider_transaction_id, '') IS NULL OR BINARY v.wx_transaction_id = BINARY i.provider_transaction_id))
       ) THEN 'success' ELSE 'pending' END AS status
FROM wx_payment_intents i
LEFT JOIN wx_voucher v ON v.out_trade_no = i.out_trade_no
UNION ALL
SELECT COALESCE(v.payment_channel, ''), 'payment', COALESCE(v.out_trade_no, ''), '',
       COALESCE(v.wx_transaction_id, ''), CAST(v.price * 100 AS SIGNED),
       IF(v.wx_transaction_id <> '', 'success', 'pending')
FROM wx_voucher v
WHERE NOT EXISTS (SELECT 1 FROM wx_payment_intents i WHERE i.out_trade_no = v.out_trade_no)
UNION ALL
SELECT r.payment_channel, 'refund', r.out_trade_no, r.refund_no, r.provider_transaction_id,
       CAST(r.refund_amount * 100 AS SIGNED),
       IF(r.status = 'completed' AND r.provider_succeeded_at IS NOT NULL AND r.refund_time IS NOT NULL, 'success', 'pending')
FROM wx_pet_delivery_refunds r
UNION ALL
SELECT COALESCE(v.payment_channel, ''), 'refund', COALESCE(v.out_trade_no, ''), r.refund_no,
       COALESCE(v.wx_transaction_id, ''), CAST(r.refund_amount * 100 AS SIGNED),
       CASE WHEN r.status = 'completed' AND r.refund_time IS NOT NULL THEN 'success'
            WHEN r.status = 'failed' THEN 'failed' ELSE 'pending' END
FROM wx_refund_requests r
LEFT JOIN wx_voucher v ON v.id = r.voucher_id
WHERE NULLIF(r.refund_no, '') IS NOT NULL
ORDER BY out_trade_no, kind, refund_no;
