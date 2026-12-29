#!/usr/bin/env python3
"""Inventory template controls and wx_* schema columns without touching business rows.

python3 tools/audit-control-schema.py --output tmp/20261030_101500_inventory.json
python3 tools/audit-control-schema.py --schema-fixture tests/fixtures/schema.json --output tmp/example.json

The result contains source references, not proof of runtime test coverage.
The live-schema mode accepts only a local testing *_test database.
"""
import argparse
import json
import re
import subprocess
from collections import Counter
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
VIEW_DIRS = ("views", "admin", "public")
PRODUCTION_DIRS = ("core", "controllers", "admin/controllers", "config", "tasks", "views", "admin/views")
TEST_DIRS = ("tests/unit", "tests/integration", "tests/e2e", "tools/e2e-chrome")
CONTROLS = {"button", "a", "input", "select", "textarea", "summary"}
ROLES = {"button", "link", "tab", "checkbox", "radio", "switch", "menuitem"}
PHP_QUERY = r"""
$cfg = @include $argv[1];
$dbName = is_array($cfg) ? (string)($cfg['DB_NAME'] ?? '') : '';
if (($cfg['ENV'] ?? '') !== 'testing' || !preg_match('/_test$/', $dbName)
    || !in_array((string)($cfg['DB_HOST'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "refusing non-test schema\n");
    exit(3);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    (string)($cfg['DB_HOST'] ?? '127.0.0.1'),
    (string)($cfg['DB_USERNAME'] ?? $cfg['DB_USER'] ?? ''),
    (string)($cfg['DB_PASSWORD'] ?? $cfg['DB_PASS'] ?? ''),
    $dbName,
    (int)($cfg['DB_PORT'] ?? 3306)
);
$res = $db->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
    CHARACTER_MAXIMUM_LENGTH, EXTRA FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION");
$rows = [];
while ($row = $res->fetch_assoc()) {
    if (strpos((string)$row['TABLE_NAME'], 'wx_') === 0) {
        $rows[] = $row;
    }
}
echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$db->close();
"""


class ControlParser(HTMLParser):
    def __init__(self, source):
        super().__init__(convert_charrefs=True)
        self.source = source
        self.controls = []

    def handle_starttag(self, tag, attrs):
        values = dict(attrs)
        if tag not in CONTROLS and values.get("role") not in ROLES:
            return
        if tag == "input" and values.get("type", "").lower() == "hidden":
            return
        if tag == "a" and not values.get("href") and values.get("role") not in ROLES:
            return
        line, _ = self.getpos()
        self.controls.append({
            "path": self.source,
            "line": line,
            "tag": tag,
            "id": values.get("id") or "",
            "name": values.get("name") or "",
            "type": values.get("type") or "",
            "role": values.get("role") or "",
            "href": values.get("href") or "",
            "data_action": values.get("data-action") or "",
        })


def source_files(root, directories, extensions):
    files = []
    for directory in directories:
        parent = root / directory
        if not parent.is_dir():
            continue
        files.extend(p for p in parent.rglob("*") if p.is_file() and p.suffix in extensions)
    return sorted(set(files))


def read_sources(root, directories, extensions):
    return {p.relative_to(root).as_posix(): p.read_text(encoding="utf-8", errors="replace")
            for p in source_files(root, directories, extensions)}


def source_mentions(name, contents):
    pattern = re.compile(r"(?<![a-zA-Z0-9_])" + re.escape(name) + r"(?![a-zA-Z0-9_])")
    return [path for path, text in contents.items() if pattern.search(text)]


def word_index(contents):
    index = {}
    for path, text in contents.items():
        for word in set(re.findall(r"[A-Za-z_][A-Za-z0-9_]*", text)):
            index.setdefault(word, []).append(path)
    return index


def sql_table_references(contents):
    patterns = [
        re.compile(r"\b(?:FROM|JOIN|INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+[`\"']?(wx_[A-Za-z0-9_]+)", re.I),
        re.compile(r"->(?:insert|update|delete)\s*\(\s*['\"](wx_[A-Za-z0-9_]+)", re.I),
    ]
    references = {}
    for path, source in contents.items():
        for pattern in patterns:
            for table in pattern.findall(source):
                references.setdefault(table, set()).add(path)
    return {table: sorted(paths) for table, paths in sorted(references.items())}


def inventory(root, schema):
    production = read_sources(root, PRODUCTION_DIRS, {".php"})
    tests = read_sources(root, TEST_DIRS, {".php", ".js"})
    views = read_sources(root, VIEW_DIRS, {".php", ".html"})
    prod_index = word_index(production)
    test_index = word_index(tests)

    controls = []
    for path, source in views.items():
        parser = ControlParser(path)
        parser.feed(source)
        for control in parser.controls:
            identifier = control["id"]
            control["test_selector_mentions"] = (
                source_mentions(identifier, tests)[:8]
                if identifier and "<?" not in identifier and len(identifier) > 2
                else []
            )
            controls.append(control)

    columns = []
    for raw in schema:
        table = str(raw["TABLE_NAME"])
        name = str(raw["COLUMN_NAME"])
        if not table.startswith("wx_"):
            continue
        columns.append({
            "table": table,
            "column": name,
            "sql_type": raw.get("COLUMN_TYPE"),
            "nullable": raw.get("IS_NULLABLE"),
            "max_characters": raw.get("CHARACTER_MAXIMUM_LENGTH"),
            "extra": raw.get("EXTRA"),
            "production_symbol_mentions": prod_index.get(name, [])[:12],
            "test_symbol_mentions": test_index.get(name, [])[:12],
        })
    columns.sort(key=lambda c: (c["table"], c["column"]))
    controls.sort(key=lambda c: (c["path"], c["line"], c["tag"], c["id"]))

    counts = Counter(c["tag"] for c in controls)
    table_sources = sql_table_references(production)
    schema_tables = {c["table"] for c in columns}
    return {
        "sql_table_symbol_mentions": table_sources,
        "sql_table_mentions_without_schema": [t for t in table_sources if t not in schema_tables],
        "schema_tables_without_sql_mention": sorted(schema_tables - table_sources.keys()),
        "schema_tables": len(schema_tables),
        "schema_columns": len(columns),
        "templates": len(views),
        "template_control_occurrences": len(controls),
        "control_tags": dict(sorted(counts.items())),
        "columns_without_production_symbol_mention": [
            c["table"] + "." + c["column"] for c in columns
            if not c["production_symbol_mentions"]
        ],
        "controls_without_test_id_mention": [
            c["path"] + ":" + str(c["line"]) + "#" + c["id"]
            for c in controls if c["id"] and "<?" not in c["id"]
            and not c["test_selector_mentions"]
        ],
        "columns": columns,
        "controls": controls,
    }


def load_schema(args):
    if args.schema_fixture:
        return json.loads(Path(args.schema_fixture).read_text(encoding="utf-8"))
    config = Path(args.test_config).resolve()
    if not config.is_file():
        raise RuntimeError("test config missing: " + str(config))
    result = subprocess.run(
        ["php", "-r", PHP_QUERY, "--", str(config)],
        capture_output=True, text=True, check=False,
    )
    if result.returncode:
        raise RuntimeError(result.stderr.strip() or "schema read failed")
    return json.loads(result.stdout)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--test-config", default=str(ROOT / ".env.php.test"))
    parser.add_argument("--schema-fixture", help="read sanitized schema metadata without a database")
    parser.add_argument("--output", required=True, help="write a complete JSON inventory")
    args = parser.parse_args()
    report = inventory(ROOT, load_schema(args))
    if not report["schema_columns"] or not report["template_control_occurrences"]:
        raise RuntimeError("missing schema columns or template controls")
    report["evidence_limit"] = (
        "Symbol and selector occurrences are discovery hints, not execution, "
        "read/write direction, authorization, or test coverage evidence."
    )
    output = Path(args.output)
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    for key in ("schema_tables", "schema_columns", "templates", "template_control_occurrences"):
        print(key + "=" + str(report[key]))
    print("unreferenced_columns=" + str(len(report["columns_without_production_symbol_mention"])))
    print("unmatched_control_ids=" + str(len(report["controls_without_test_id_mention"])))
    print("output=" + str(output))


if __name__ == "__main__":
    main()
