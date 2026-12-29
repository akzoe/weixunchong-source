#!/usr/bin/env python3
"""Generate, update, or validate a generic Git-backed filemap.tsv.

The script is project-neutral. It uses `git ls-files -z` as the source of
truth, includes filemap.tsv itself in the prospective inventory, and writes the
nine-column schema:

fid, path, module, layer, surface, type, description, modified_time, relevant_fids

Existing human-entered metadata and file identifiers are preserved by path when
possible. New paths receive a new identifier after the largest existing one, so
ordinary path insertion never rewrites unrelated relationships.
"""
from __future__ import annotations

import argparse
import csv
import datetime as dt
import json
import mimetypes
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path
from typing import Dict, Iterable, List, Sequence, Set, Tuple

HEADER = [
    "fid",
    "path",
    "module",
    "layer",
    "surface",
    "type",
    "description",
    "modified_time",
    "relevant_fids",
]
TEXT_EXTS = {
    ".c", ".cc", ".cfg", ".conf", ".cpp", ".cs", ".css", ".csv", ".env",
    ".example", ".go", ".h", ".hpp", ".html", ".ini", ".java", ".js",
    ".json", ".jsx", ".kt", ".md", ".mdx", ".php", ".prisma", ".py", ".rb",
    ".rs", ".scss", ".sh", ".sql", ".svelte", ".swift", ".toml", ".ts",
    ".tsx", ".txt", ".vue", ".xml", ".yaml", ".yml",
}
CHROME_TYPES = {
    ".css": "stylesheet",
    ".gif": "gif",
    ".htm": "document",
    ".html": "document",
    ".ico": "x-icon",
    ".jpeg": "jpeg",
    ".jpg": "jpeg",
    ".js": "script",
    ".mjs": "script",
    ".mp3": "media",
    ".mp4": "media",
    ".pdf": "pdf",
    ".png": "png",
    ".svg": "svg+xml",
    ".ts": "script",
    ".tsx": "script",
    ".webmanifest": "manifest",
    ".webp": "webp",
    ".woff": "font",
    ".woff2": "font",
    ".xml": "xml",
}
CONFIG_NAMES = {
    ".dockerignore", ".editorconfig", ".env", ".env.example", ".gitignore",
    ".npmignore", "AGENTS.md", "CLAUDE.md", "Dockerfile", "Makefile",
    "package.json", "package-lock.json", "pnpm-lock.yaml", "yarn.lock",
    "pyproject.toml", "requirements.txt", "setup.py", "go.mod", "Cargo.toml",
    "composer.json", "tsconfig.json",
}
REF_TOKEN_RE = re.compile(r"[A-Za-z0-9_./@-]+\.(?:ts|tsx|js|jsx|py|php|go|rs|rb|java|cs|css|scss|html|json|yaml|yml|md|sql)")


@dataclass(frozen=True)
class ExistingMap:
    rows_by_path: Dict[str, Dict[str, str]]
    fid_to_path: Dict[str, str]


def run_git(root: Path, args: Sequence[str]) -> bytes:
    return subprocess.check_output(["git", *args], cwd=str(root), stderr=subprocess.STDOUT)


def resolve_git_root(start: Path) -> Path:
    try:
        top = run_git(start, ["rev-parse", "--show-toplevel"]).decode().strip()
    except (subprocess.CalledProcessError, FileNotFoundError) as exc:
        raise SystemExit(f"not a Git repository: {start}") from exc
    return Path(top).resolve()


def git_files(root: Path, output_rel: str) -> List[str]:
    raw = run_git(root, ["ls-files", "-z"])
    files = [item.decode("utf-8", "surrogateescape") for item in raw.split(b"\0") if item]
    if output_rel not in files:
        files.append(output_rel)
    return sorted(set(files))


def fid_for(index: int) -> str:
    return f"F{index:04d}"


def fid_number(fid: str) -> int:
    match = re.fullmatch(r"F(\d+)", fid)
    return int(match.group(1)) if match else 0


def sanitize(value: object) -> str:
    text = str(value if value is not None else "")
    text = text.replace("\t", " ").replace("\r", " ").replace("\n", " ")
    return re.sub(r"\s+", " ", text).strip() or "-"


def output_relpath(root: Path, output: Path) -> str:
    try:
        return output.resolve().relative_to(root).as_posix()
    except ValueError as exc:
        raise SystemExit(f"output must be inside Git root: {output}") from exc


def read_existing(path: Path) -> ExistingMap:
    if not path.exists():
        return ExistingMap({}, {})
    rows_by_path: Dict[str, Dict[str, str]] = {}
    fid_to_path: Dict[str, str] = {}
    with path.open("r", encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle, delimiter="\t")
        if reader.fieldnames != HEADER:
            return ExistingMap({}, {})
        for row in reader:
            clean = {key: sanitize(row.get(key, "")) for key in HEADER}
            rel = clean.get("path", "")
            fid = clean.get("fid", "")
            if rel and rel != "-":
                rows_by_path[rel] = clean
            if fid and fid != "-" and rel and rel != "-":
                fid_to_path[fid] = rel
    return ExistingMap(rows_by_path, fid_to_path)


def chrome_type(path: str) -> str:
    suffix = Path(path).suffix.lower()
    name = Path(path).name
    if suffix in CHROME_TYPES:
        return CHROME_TYPES[suffix]
    if name.endswith(".webmanifest"):
        return "manifest"
    guessed, _ = mimetypes.guess_type(path)
    if guessed:
        major, _, minor = guessed.partition("/")
        if major == "image":
            return minor or "other"
        if major in {"audio", "video"}:
            return "media"
        if guessed in {"application/json", "text/plain"}:
            return "fetch"
    if suffix in {".json", ".lock", ".toml", ".yaml", ".yml"}:
        return "fetch"
    if suffix in {".md", ".txt", ".rst"} or name in {"README", "README.md"}:
        return "document"
    return "other"


def module_for(path: str) -> str:
    parts = Path(path).parts
    if not parts or len(parts) == 1:
        return "root"
    first = parts[0]
    if first in {"src", "app", "lib", "server", "client", "web", "api", "packages", "apps"} and len(parts) > 1:
        return "/".join(parts[:2])
    return first


def layer_for(path: str) -> str:
    p = path.lower()
    name = Path(path).name
    suffix = Path(path).suffix.lower()
    parts = set(Path(path).parts)
    if name in CONFIG_NAMES or suffix in {".toml", ".yaml", ".yml", ".ini", ".conf"}:
        return "config"
    if "test" in parts or "tests" in parts or "__tests__" in parts or re.search(r"(test|spec)\.[^.]+$", name):
        return "test"
    if "docs" in parts or suffix in {".md", ".mdx", ".rst", ".txt"}:
        return "document"
    if "migrations" in parts or "migration" in p or suffix == ".sql":
        return "migration"
    if "controllers" in parts or "routes" in parts:
        return "controller"
    if "services" in parts or "service" in p:
        return "service"
    if "models" in parts or "entities" in parts or "schema" in parts:
        return "model"
    if "components" in parts or "views" in parts or "pages" in parts:
        return "view"
    if "assets" in parts or "public" in parts or suffix in {".css", ".scss", ".png", ".jpg", ".jpeg", ".svg", ".webp", ".gif", ".ico", ".woff", ".woff2"}:
        return "asset"
    if "scripts" in parts or "tools" in parts or (suffix in {".sh", ".py", ".rb"} and Path(path).parts[:1] and Path(path).parts[0] in {"scripts", "tools", "bin"}):
        return "tool"
    if suffix in {".js", ".jsx", ".ts", ".tsx", ".py", ".php", ".go", ".rs", ".java", ".rb", ".swift", ".cs"}:
        return "source"
    return "artifact"


def surface_for(path: str, output_rel: str) -> str:
    parts = set(Path(path).parts)
    name = Path(path).name
    if "test" in parts or "tests" in parts or "__tests__" in parts:
        return "test_only"
    if parts & {"docs", ".github"} or name in {"AGENTS.md", "CLAUDE.md", "README.md"} or path == output_rel:
        return "governance_internal"
    if parts & {"public", "static", "assets"}:
        return "static_asset"
    if parts & {"api", "routes", "controllers", "pages", "app"}:
        return "public_http"
    if parts & {"scripts", "tools", "bin"}:
        return "cli"
    return "internal"


def modified_time(root: Path, path: str) -> str:
    fp = root / path
    if not fp.exists():
        return dt.datetime.now(dt.timezone.utc).isoformat(timespec="seconds")
    return dt.datetime.fromtimestamp(fp.stat().st_mtime, tz=dt.timezone.utc).isoformat(timespec="seconds")


def description_for(path: str, output_rel: str) -> str:
    name = Path(path).name
    layer = layer_for(path)
    if path == output_rel:
        return "Repository file inventory mapping Git-tracked paths to metadata and related file identifiers."
    if name in CONFIG_NAMES:
        return f"Project configuration or governance file: {name}."
    if layer == "test":
        return f"Test or test-support file: {name}."
    if layer == "document":
        return f"Documentation file: {name}."
    if layer == "controller":
        return f"Route/controller file: {name}."
    if layer == "service":
        return f"Service or business logic file: {name}."
    if layer == "model":
        return f"Model, schema, or data-shape file: {name}."
    if layer == "view":
        return f"UI view, page, or component file: {name}."
    if layer == "asset":
        return f"Static asset file: {name}."
    if layer == "tool":
        return f"Repository tool or script: {name}."
    return f"Project file: {name}."


def text_sample(root: Path, path: str, max_bytes: int) -> str:
    fp = root / path
    if not fp.is_file() or fp.suffix.lower() not in TEXT_EXTS:
        return ""
    try:
        data = fp.read_bytes()[:max_bytes]
    except OSError:
        return ""
    if b"\0" in data:
        return ""
    return data.decode("utf-8", "ignore")


def infer_relationships(root: Path, files: List[str], output_rel: str, max_read_bytes: int) -> Dict[str, List[str]]:
    by_basename: Dict[str, List[str]] = {}
    for rel in files:
        by_basename.setdefault(Path(rel).name, []).append(rel)
    relationships: Dict[str, Set[str]] = {rel: set() for rel in files}
    searchable = [rel for rel in files if rel != output_rel]
    for rel in searchable:
        text = text_sample(root, rel, max_read_bytes)
        if not text:
            continue
        for token in REF_TOKEN_RE.findall(text):
            basename = Path(token).name
            candidates = by_basename.get(basename, [])
            if len(candidates) == 1 and candidates[0] != rel:
                relationships[rel].add(candidates[0])
        for target in searchable:
            if target != rel and target in text:
                relationships[rel].add(target)
    return {rel: sorted(targets) for rel, targets in relationships.items()}


def remap_existing_refs(existing: ExistingMap, prior: Dict[str, str], new_fids_by_path: Dict[str, str]) -> List[str]:
    refs = prior.get("relevant_fids", "-") if prior else "-"
    if not refs or refs == "-":
        return []
    result: List[str] = []
    for old_fid in refs.split(";"):
        old_path = existing.fid_to_path.get(old_fid.strip())
        new_fid = new_fids_by_path.get(old_path or "")
        if new_fid:
            result.append(new_fid)
    return result


def build_rows(root: Path, output: Path, preserve: bool, infer_refs: bool, max_read_bytes: int) -> Tuple[List[Dict[str, str]], Dict[str, object]]:
    output_rel = output_relpath(root, output)
    files = git_files(root, output_rel)
    existing = read_existing(output) if preserve else ExistingMap({}, {})
    fids_by_path = {
        rel: existing.rows_by_path[rel]["fid"]
        for rel in files
        if rel in existing.rows_by_path and fid_number(existing.rows_by_path[rel].get("fid", "")) > 0
    }
    # Include deleted paths when choosing the next ID so IDs are never reused.
    historical_max_fid = max(
        [fid_number(fid) for fid in existing.fid_to_path] or [0]
    )
    next_fid = max(
        historical_max_fid,
        max([fid_number(fid) for fid in fids_by_path.values()] or [0]),
    ) + 1
    for rel in files:
        if rel not in fids_by_path:
            fids_by_path[rel] = fid_for(next_fid)
            next_fid += 1
    inferred = infer_relationships(root, files, output_rel, max_read_bytes) if infer_refs else {rel: [] for rel in files}
    rows: List[Dict[str, str]] = []
    preserved_fields = 0
    for rel in files:
        prior = existing.rows_by_path.get(rel, {})
        # The output file's mtime is self-referential: rewriting the map changes
        # the value it would record. Keep the prior value on preserved updates
        # so an unchanged repository produces byte-identical output.
        prior_modified_time = prior.get("modified_time", "") if rel == output_rel else ""
        row = {
            "fid": fids_by_path[rel],
            "path": rel,
            "module": prior.get("module") or module_for(rel),
            "layer": prior.get("layer") or layer_for(rel),
            "surface": prior.get("surface") or surface_for(rel, output_rel),
            "type": prior.get("type") or chrome_type(rel),
            "description": prior.get("description") or description_for(rel, output_rel),
            "modified_time": prior_modified_time or modified_time(root, rel),
            "relevant_fids": "-",
        }
        refs = remap_existing_refs(existing, prior, fids_by_path) if prior else []
        if not refs:
            refs = [fids_by_path[target] for target in inferred.get(rel, []) if target in fids_by_path]
        row["relevant_fids"] = ";".join(sorted(set(refs))) if refs else "-"
        if prior:
            preserved_fields += sum(1 for field in ["module", "layer", "surface", "type", "description"] if prior.get(field))
        rows.append({key: sanitize(row[key]) for key in HEADER})
    summary = {
        "git_tracked_files": len([rel for rel in files if rel != output_rel]),
        "expected_rows": len(files),
        "preserved_metadata_fields": preserved_fields,
        "relationship_mode": "preserved-or-inferred" if infer_refs else "preserved-only",
    }
    return rows, summary


def write_rows(path: Path, rows: List[Dict[str, str]]) -> None:
    with path.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(handle, fieldnames=HEADER, delimiter="\t", lineterminator="\n")
        writer.writeheader()
        writer.writerows(rows)


def read_rows(path: Path) -> Tuple[List[Dict[str, str]], List[str]]:
    errors: List[str] = []
    if not path.exists():
        return [], [f"missing file: {path}"]
    with path.open("r", encoding="utf-8", newline="") as handle:
        reader = csv.DictReader(handle, delimiter="\t")
        if reader.fieldnames != HEADER:
            errors.append(f"header mismatch: expected {HEADER}, got {reader.fieldnames}")
        rows = [{key: sanitize(row.get(key, "")) for key in HEADER} for row in reader]
    return rows, errors


def check_rows(expected_files: List[str], rows: List[Dict[str, str]], errors: List[str]) -> Dict[str, object]:
    """Single source of truth for row invariants, shared by disk and in-memory validation."""
    expected_paths = set(expected_files)
    path_counts: Dict[str, int] = {}
    fid_counts: Dict[str, int] = {}
    invalid_refs: List[str] = []
    empty_fields: List[str] = []
    bad_cells: List[str] = []
    wrong_fids: List[str] = []

    for index, row in enumerate(rows, start=2):
        path = row.get("path", "")
        fid = row.get("fid", "")
        path_counts[path] = path_counts.get(path, 0) + 1
        fid_counts[fid] = fid_counts.get(fid, 0) + 1
        if fid_number(fid) <= 0:
            wrong_fids.append(f"line {index}: {path} has invalid fid {fid}")
        for key in HEADER:
            value = row.get(key, "")
            if key != "relevant_fids" and (not value or value == "-"):
                empty_fields.append(f"line {index}: empty {key}")
            if "\t" in value or "\n" in value or "\r" in value:
                bad_cells.append(f"line {index}: raw separator in {key}")

    fids = set(fid_counts)
    for index, row in enumerate(rows, start=2):
        refs = row.get("relevant_fids", "-")
        if refs and refs != "-":
            for ref in refs.split(";"):
                if ref not in fids:
                    invalid_refs.append(f"line {index}: {row.get('path')} -> {ref}")

    duplicate_paths = sorted(path for path, count in path_counts.items() if count > 1)
    duplicate_fids = sorted(fid for fid, count in fid_counts.items() if count > 1)
    actual_paths = set(path_counts)
    missing = sorted(expected_paths - actual_paths)
    extra = sorted(actual_paths - expected_paths)
    row_count_ok = len(rows) == len(expected_files)
    ok = not (errors or duplicate_paths or duplicate_fids or missing or extra or invalid_refs or empty_fields or bad_cells or wrong_fids) and row_count_ok
    return {
        "ok": ok,
        "row_count_ok": row_count_ok,
        "expected_rows": len(expected_files),
        "actual_rows": len(rows),
        "errors": errors,
        "duplicate_paths": duplicate_paths,
        "duplicate_fids": duplicate_fids,
        "missing_paths": missing,
        "extra_paths": extra,
        "invalid_refs": invalid_refs,
        "empty_fields": empty_fields,
        "bad_cells": bad_cells,
        "wrong_fids": wrong_fids,
    }


def validate(root: Path, output: Path) -> Dict[str, object]:
    output_rel = output_relpath(root, output)
    expected_files = git_files(root, output_rel)
    rows, errors = read_rows(output)
    return check_rows(expected_files, rows, errors)


def validate_generated_rows(root: Path, output: Path, rows: List[Dict[str, str]]) -> Dict[str, object]:
    output_rel = output_relpath(root, output)
    expected_files = git_files(root, output_rel)
    return check_rows(expected_files, rows, [])


def emit_payload(payload: Dict[str, object], fmt: str) -> None:
    if fmt == "json":
        print(json.dumps(payload, ensure_ascii=False, indent=2, sort_keys=True))
        return
    print(f"status: {payload.get('status')}")
    for key in ("output", "dry_run"):
        if key in payload:
            print(f"{key}: {payload[key]}")
    build = payload.get("build")
    if isinstance(build, dict):
        print(f"expected_rows: {build.get('expected_rows')}")
        print(f"git_tracked_files: {build.get('git_tracked_files')}")
        print(f"preserved_metadata_fields: {build.get('preserved_metadata_fields')}")
    validation = payload.get("validation")
    if isinstance(validation, dict):
        print(f"valid: {validation.get('ok')}")
        issues: List[str] = []
        for field in ("errors", "duplicate_paths", "duplicate_fids", "missing_paths", "extra_paths", "invalid_refs", "empty_fields", "bad_cells", "wrong_fids"):
            values = validation.get(field) or []
            issues.extend(str(v) for v in values[:20])
        for issue in issues:
            print(f"- {issue}")


def main(argv: Sequence[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Generate, update, or validate a generic Git-backed filemap.tsv.")
    parser.add_argument("repo_root", nargs="?", default=".", help="Git repository root or any path inside it; default is current directory")
    parser.add_argument("--root", dest="root_override", default=None, help="Alias for repo_root; useful for scripted calls")
    parser.add_argument("--output", default="filemap.tsv", help="Output file path, relative to repo root unless absolute")
    parser.add_argument("--validate-only", "--validate", "--check", action="store_true", dest="validate_only", help="Validate the existing output file without writing")
    parser.add_argument("--dry-run", action="store_true", help="Generate and validate in memory without writing")
    parser.add_argument("--format", choices=["json", "text"], default="json", help="Report format")
    parser.add_argument("--no-preserve", action="store_true", help="Do not preserve metadata from an existing filemap.tsv")
    parser.add_argument("--infer-refs", action="store_true", help="Infer relevant_fids from direct path/basename mentions when no prior refs exist")
    parser.add_argument("--max-read-bytes", type=int, default=120_000, help="Bytes to read per text file when --infer-refs is enabled")
    args = parser.parse_args(argv)

    start = Path(args.root_override or args.repo_root).resolve()
    root = resolve_git_root(start)
    output = Path(args.output)
    if not output.is_absolute():
        output = root / output
    output = output.resolve()
    output_relpath(root, output)  # validate location early

    if args.validate_only:
        validation = validate(root, output)
        payload = {"status": "validated" if validation["ok"] else "invalid", "output": str(output), "validation": validation}
        emit_payload(payload, args.format)
        return 0 if validation["ok"] else 1

    rows, build_summary = build_rows(
        root=root,
        output=output,
        preserve=not args.no_preserve,
        infer_refs=args.infer_refs,
        max_read_bytes=args.max_read_bytes,
    )
    if args.dry_run:
        validation = validate_generated_rows(root, output, rows)
        payload = {
            "status": "dry_run_valid" if validation["ok"] else "dry_run_invalid",
            "output": str(output),
            "dry_run": True,
            "build": build_summary,
            "validation": validation,
        }
        emit_payload(payload, args.format)
        return 0 if validation["ok"] else 1

    output.parent.mkdir(parents=True, exist_ok=True)
    write_rows(output, rows)
    validation = validate(root, output)
    payload = {
        "status": "written" if validation["ok"] else "written_with_validation_errors",
        "output": str(output),
        "dry_run": False,
        "build": build_summary,
        "validation": validation,
    }
    emit_payload(payload, args.format)
    return 0 if validation["ok"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
