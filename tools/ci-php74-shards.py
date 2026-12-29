#!/usr/bin/env python3
"""Hosted CI's WXC_PHP74_BIN: pass through PHP calls except the full unit suite."""
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

UNIT = ['tools/phpunit/vendor/bin/phpunit', '--testsuite', 'unit']


def discover(path):
    cases = Counter()
    for cls in ET.parse(path).getroot():
        name = cls.attrib['name']
        if not re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]*', name):
            raise ValueError('unsupported PHPUnit class name')
        for method in cls:
            case = method.attrib['name']
            if 'dataSet' in method.attrib:
                case += ' with data set ' + method.attrib['dataSet']
            cases[name, case] += 1
    if not cases or max(cases.values()) != 1:
        raise ValueError('empty or duplicate PHPUnit discovery')
    return cases


def partition(cases):
    counts = Counter(cls for cls, _ in cases)
    # Fresh VMs have no timings cache. Give the long-running contracts a head start.
    seconds = {'DeepModulesGateContractTest': 15, 'AdminRefundReviewCoverageTest': 6,
               'SearchSubmitServiceTest': 4, 'TestHarnessContractTest': 3,
               'AlertWebhookTest': 3, 'AlipayServiceCoverageTest': 3}
    weights = {cls: seconds.get(cls, n * .015) for cls, n in counts.items()}
    groups = [[] for _ in range(min(4, len(counts)))]
    loads = [0.] * len(groups)
    for cls in sorted(counts, key=lambda c: (-weights[c], c)):
        index = min(range(len(groups)), key=loads.__getitem__)
        groups[index].append(cls)
        loads[index] += weights[cls]
    return groups


def verify(expected, paths):
    rows = []
    for path in paths:
        for case in ET.parse(path).iter('testcase'):
            if case.find('failure') is not None or case.find('error') is not None:
                raise ValueError('unsuccessful test in JUnit')
            rows.append((case.attrib['class'], case.attrib['name'],
                         int(case.attrib['assertions']), case.find('skipped') is not None))
    actual = Counter(row[:2] for row in rows)
    if actual != expected:
        raise ValueError(f'coverage mismatch: missing={sum((expected - actual).values())} '
                         f'extra={sum((actual - expected).values())}')
    digest = hashlib.sha256(json.dumps(sorted(rows), separators=(',', ':')).encode()).hexdigest()
    print('PHPUnit', json.dumps(dict(tests=len(rows), assertions=sum(r[2] for r in rows),
                                    skipped=sum(r[3] for r in rows), cases_sha256=digest)))


def main():
    if sys.argv[1:] != UNIT:
        os.execvp('php', ['php', *sys.argv[1:]])
    os.environ.pop('WXC_PHP74_BIN', None)
    root = Path.cwd()
    with tempfile.TemporaryDirectory(dir=root.parent) as tmp:
        folder = Path(tmp)
        listing = folder / 'tests.xml'
        subprocess.run(['php', *UNIT, '--list-tests-xml', listing], check=True)
        expected = discover(listing)

        def run_shard(item):
            number, classes = item
            work = folder / f'work-{number}'
            scratch = folder / f'tmp-{number}'
            scratch.mkdir()
            shutil.copytree(root, work, symlinks=True)
            report = folder / f'{number}.xml'
            pattern = '/^(?:' + '|'.join(classes) + ')::/'
            env = dict(os.environ, TMPDIR=str(scratch), GITHUB_WORKSPACE=str(work))
            with (folder / f'{number}.log').open('w+') as log:
                result = subprocess.run(['php', *UNIT, '--filter', pattern, '--do-not-cache-result',
                                         '--log-junit', report], cwd=work, env=env,
                                        stdout=log, stderr=subprocess.STDOUT)
                print(f'shard={number} classes={len(classes)} exit={result.returncode}', flush=True)
                if result.returncode:
                    log.seek(0)
                    print(log.read()[-12000:], file=sys.stderr)
                    result.check_returncode()
            return report

        with ThreadPoolExecutor(max_workers=4) as pool:
            reports = list(pool.map(run_shard, enumerate(partition(expected), 1)))
        verify(expected, reports)


if __name__ == '__main__':
    main()
