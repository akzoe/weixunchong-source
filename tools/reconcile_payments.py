import argparse
import csv
import json
import re
import sys
from collections import defaultdict

HEADER = ['channel', 'kind', 'out_trade_no', 'refund_no', 'transaction_id', 'amount_fen', 'status']


def read_ledger(stream, provider):
    reader = csv.DictReader(stream, delimiter='\t', strict=True)
    if reader.fieldnames != HEADER + (['settlement_fen'] if provider else []):
        raise ValueError('账单表头不符')
    rows = defaultdict(list)
    for row in reader:
        if None in row or None in row.values():
            raise ValueError(f'第 {reader.line_num} 行列数不符')
        kind = row['kind']
        refund = row['refund_no']
        amount = row['amount_fen']
        settlement = row.get('settlement_fen', '')
        if (kind not in ('payment', 'refund') or (kind == 'refund') != bool(refund)
                or not row['out_trade_no'] or row['status'] not in ('success', 'pending', 'failed')
                or not re.fullmatch(r'[1-9][0-9]{0,15}', amount)
                or (settlement and not re.fullmatch(r'0|[1-9][0-9]{0,15}', settlement))
                or any(value.strip() != value or not value.isprintable() for value in row.values())):
            raise ValueError(f'第 {reader.line_num} 行字段不合法')
        row['line'] = reader.line_num
        rows[kind, refund or row['out_trade_no']].append(row)
    return rows


def compare(local, provider):
    books = read_ledger(local, False), read_ledger(provider, True)
    keys = books[0].keys() | books[1].keys()
    if not keys:
        raise ValueError('账单均为空，无法核对')
    transactions = defaultdict(set)
    for book in books:
        for rows in book.values():
            for row in rows:
                if row['transaction_id']:
                    transactions[row['channel'], row['transaction_id']].add(row['out_trade_no'])
    issues = []
    for key in sorted(keys):
        left, right = (book.get(key, []) for book in books)
        reasons = []
        if len(left) != 1 or len(right) != 1:
            reasons.append('记录缺失' if not left or not right else '单号重复')
        else:
            a, b = left[0], right[0]
            reasons.extend(field for field in HEADER if a[field] != b[field])
            if a['channel'] not in ('wechat', 'alipay') or not a['transaction_id']:
                reasons.append('渠道或交易号待核实')
            if len(transactions[a['channel'], a['transaction_id']]) > 1:
                reasons.append('同一渠道交易号关联多个订单')
            if a['status'] != 'success' or b['status'] != 'success':
                reasons.append('未双边确认成功')
            if b['settlement_fen'] and b['settlement_fen'] != b['amount_fen']:
                reasons.append('结算金额有差异')
        if reasons:
            issues.append({'kind': key[0], 'local_lines': [r['line'] for r in left],
                           'provider_lines': [r['line'] for r in right], 'review': reasons})
    return issues


def main():
    parser = argparse.ArgumentParser(description='只读核对同一商户、同一范围的人民币支付和退款明细（TSV）')
    parser.add_argument('local', type=argparse.FileType('r', encoding='utf-8-sig'))
    parser.add_argument('provider', type=argparse.FileType('r', encoding='utf-8-sig'))
    args = parser.parse_args()
    try:
        with args.local, args.provider:
            issues = compare(args.local, args.provider)
    except UnicodeError:
        print('未完成核对：请使用 UTF-8 文件', file=sys.stderr)
        return 2
    except (csv.Error, ValueError, OSError) as error:
        print(f'未完成核对：{error}', file=sys.stderr)
        return 2
    print(json.dumps({'review_count': len(issues), 'items': issues}, ensure_ascii=False))
    return int(bool(issues))


if __name__ == '__main__':
    sys.exit(main())
