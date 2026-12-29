import csv
import io
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'tools'))
import reconcile_payments as audit


class ReconciliationTest(unittest.TestCase):
    payment = ('wechat', 'payment', 'ORDER123456789', '', 'TXN123456789', '13800', 'success')
    refund = ('wechat', 'refund', 'ORDER123456789', 'REF123456789', 'TXN123456789', '29', 'success')

    def compare(self, local, channel):
        def stream(rows, provider):
            data = io.StringIO()
            writer = csv.writer(data, delimiter='\t')
            writer.writerow(audit.HEADER + (['settlement_fen'] if provider else []))
            writer.writerows(rows)
            data.seek(0)
            return data
        return audit.compare(stream(local, False), stream(channel, True))

    def test_exact_payment_and_refund(self):
        self.assertEqual([], self.compare([self.payment, self.refund], [self.refund + ('29',), self.payment + ('',)]))

    def test_missing_or_duplicate_rows_never_match(self):
        for local, channel in [([], [self.payment + ('',)]), ([self.payment], []),
                               ([self.payment] * 2, [self.payment + ('',)]),
                               ([self.payment], [self.payment + ('',)] * 2)]:
            self.assertTrue(self.compare(local, channel))
        with self.assertRaises(ValueError):
            self.compare([], [])

    def test_mismatch_and_no_leak(self):
        for index, value in enumerate(['alipay', 'payment', 'OTHER', 'OTHER', 'OTHER', '28', 'pending', '28']):
            changed = list(self.refund) + ['29']
            changed[index] = value
            if index == 1:
                changed[3] = ''
            issues = self.compare([self.refund], [changed])
            self.assertTrue(issues)
            for secret in self.refund[2:5]:
                self.assertNotIn(secret, str(issues))

    def test_payment_transaction_cannot_belong_to_two_orders(self):
        other = self.payment[:2] + ('OTHER',) + self.payment[3:]
        self.assertTrue(self.compare([self.payment, other], [self.payment + ('',), other + ('',)]))

    def test_unconfirmed_and_malformed_data(self):
        pending = self.payment[:4] + ('', '13800', 'pending')
        self.assertTrue(self.compare([pending], [pending + ('',)]))
        self.assertTrue(self.compare([self.payment[:4] + ('',) + self.payment[5:]], [self.payment + ('',)]))
        for amount in ['-1', '1.00', '1e3', '0', '']:
            with self.assertRaises(ValueError):
                self.compare([self.payment], [self.payment[:5] + (amount, 'success', '')])
        with self.assertRaises(ValueError):
            audit.compare(io.StringIO('garbage'), io.StringIO(''))


if __name__ == '__main__':
    unittest.main()
