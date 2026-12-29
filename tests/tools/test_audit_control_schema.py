import importlib.util
import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SOURCE = ROOT / "tools/audit-control-schema.py"
spec = importlib.util.spec_from_file_location("audit_control_schema", SOURCE)
audit = importlib.util.module_from_spec(spec)
spec.loader.exec_module(audit)


class ControlSchemaInventoryTest(unittest.TestCase):
    def test_collects_control_occurrences_and_schema_columns_without_claiming_coverage(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            for directory in ("views/pages", "core", "tests/unit", "public"):
                (root / directory).mkdir(parents=True, exist_ok=True)
            (root / "views/pages/page.php").write_text(
                '<form><input type="hidden" id="csrf">'
                '<input id="petName" name="pet_name">'
                '<a href="/app/orders">订单</a>'
                '<button type="button" id="publishNow">公开</button>'
                '<summary>展开</summary></form>', encoding="utf-8"
            )
            (root / "core/PetRecord.php").write_text(
                "<?php $record['pet_name'] = 'Mochi';", encoding="utf-8"
            )
            (root / "tests/unit/ControlTest.php").write_text(
                "<?php assert(strpos($html, 'petName'));", encoding="utf-8"
            )
            report = audit.inventory(root, [
                {"TABLE_NAME": "wx_drafts", "COLUMN_NAME": "pet_name",
                 "COLUMN_TYPE": "varchar(50)", "IS_NULLABLE": "YES",
                 "CHARACTER_MAXIMUM_LENGTH": 50, "EXTRA": ""},
                {"TABLE_NAME": "wx_drafts", "COLUMN_NAME": "unused_field",
                 "COLUMN_TYPE": "int", "IS_NULLABLE": "NO",
                 "CHARACTER_MAXIMUM_LENGTH": None, "EXTRA": ""},
                {"TABLE_NAME": "foreign_table", "COLUMN_NAME": "secret",
                 "COLUMN_TYPE": "text", "IS_NULLABLE": "YES"},
            ])
            self.assertEqual(report["schema_tables"], 1)
            self.assertEqual(report["schema_columns"], 2)
            self.assertEqual(report["template_control_occurrences"], 4)
            self.assertEqual(report["control_tags"]["button"], 1)
            self.assertEqual(report["columns_without_production_symbol_mention"],
                             ["wx_drafts.unused_field"])
            controls = {c["id"]: c for c in report["controls"] if c["id"]}
            self.assertNotIn("csrf", controls)
            self.assertEqual(controls["petName"]["test_selector_mentions"],
                             ["tests/unit/ControlTest.php"])
            self.assertEqual(controls["publishNow"]["test_selector_mentions"], [])

    def test_sql_table_reference_reverse_check_handles_literal_and_database_calls(self):
        found = audit.sql_table_references({
            "core/One.php": "SELECT id FROM wx_drafts JOIN wx_users ON 1=1",
            "core/Two.php": "$db->insert('wx_payment_intents', []);",
            "core/Three.php": "UPDATE wx_missing_example SET status=1",
        })
        self.assertEqual(found["wx_drafts"], ["core/One.php"])
        self.assertEqual(found["wx_payment_intents"], ["core/Two.php"])
        self.assertEqual(found["wx_missing_example"], ["core/Three.php"])
        self.assertEqual(found["wx_users"], ["core/One.php"])

    def test_non_test_or_remote_database_config_is_rejected_before_connect(self):
        if not shutil.which("php"):
            self.skipTest("PHP not installed")
        for database, environment, host in [
            ("weixunchong_com", "production", "127.0.0.1"),
            ("weixunchong_test", "production", "127.0.0.1"),
            ("weixunchong_test", "testing", "192.0.2.4"),
        ]:
            with self.subTest(database=database, environment=environment, host=host):
                with tempfile.TemporaryDirectory() as name:
                    config = Path(name) / "config.php"
                    config.write_text(
                        "<?php return [" +
                        "'DB_NAME'=>" + json.dumps(database) + "," +
                        "'ENV'=>" + json.dumps(environment) + "," +
                        "'DB_HOST'=>" + json.dumps(host) + "];",
                        encoding="utf-8",
                    )
                    result = subprocess.run(
                        ["php", "-r", audit.PHP_QUERY, "--", str(config)],
                        capture_output=True, text=True, check=False,
                    )
                    self.assertEqual(result.returncode, 3, result.stderr)
                    self.assertIn("refusing non-test schema", result.stderr)


if __name__ == "__main__":
    unittest.main()
