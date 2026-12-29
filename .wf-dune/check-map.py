import json
from pathlib import Path
import sys


CHECK_ID = "wf-dune-map"
FIELDS = ("name", "entry", "guide", "implementation", "check")


def project_path(value, location):
    if not isinstance(value, str) or not value.strip():
        raise ValueError(f"{location} 须为非空的项目相对路径")
    path = Path(value)
    if path.is_absolute() or not path.parts or ".." in path.parts or path.parts[0] in {"tmp", ".git"}:
        raise ValueError(f"{location} 须指向项目内的持久文件：{value}")
    return path


def scoped_entries(root, patterns):
    if not isinstance(patterns, list) or not patterns:
        raise ValueError("entry_globs 须至少登记一种项目入口路径")
    entries = set()
    for value in patterns:
        pattern = project_path(value, "entry_globs")
        matches = set()
        for path in root.glob(str(pattern)):
            relative = path.relative_to(root)
            if relative.parts[0] in {"tmp", ".git"}:
                continue
            if path.resolve() != path:
                raise ValueError(f"entry_globs 的入口须为项目内的普通文件：{relative}")
            if path.is_file():
                matches.add(relative)
        if not matches:
            raise ValueError(f"entry_globs 找不到入口文件：{value}。请核对入口约定。")
        entries.update(matches)
    return entries


def validate_features(root, document, check_ids):
    scoped = isinstance(document, dict)
    if scoped and set(document) != {"entry_globs", "features"}:
        raise ValueError("功能地图对象须有 entry_globs 和 features")
    features = document["features"] if scoped else document
    if not isinstance(features, list):
        raise ValueError("features 须为数组")
    entries = scoped_entries(root, document["entry_globs"]) if scoped else set()
    listed = set()
    names = set()
    for index, feature in enumerate(features, 1):
        location = f"features.json 第 {index} 项"
        if not isinstance(feature, dict) or set(feature) - {"entry_file"} != set(FIELDS):
            raise ValueError(f"{location} 须有 {', '.join(FIELDS)}")
        if any(not isinstance(feature[key], str) or not feature[key].strip() for key in FIELDS):
            raise ValueError(f"{location} 的字段须为非空文字")
        name = feature["name"].strip()
        if name in names:
            raise ValueError(f"{location} 的功能名重复：{name}")
        names.add(name)
        files = ["guide", "implementation"]
        if "entry_file" in feature:
            files.append("entry_file")
        for field in files:
            value = feature[field]
            path = project_path(value, f"{location} 的 {field}")
            target = (root / path).resolve()
            if root not in target.parents or not target.is_file():
                raise ValueError(f"{location} 找不到项目内的 {field}：{value}。请更新功能地图。")
        check_id = feature["check"]
        if check_id not in check_ids or check_id == CHECK_ID:
            raise ValueError(f"{location} 的检查 {check_id} 未登记。请绑定实际的功能检查。")
        listed.add(Path(feature.get("entry_file", feature["implementation"])))
    if entries - listed:
        missing = ", ".join(sorted(str(path) for path in entries - listed))
        raise ValueError(f"功能地图漏登入口：{missing}。请登记该功能、实现及检查。")
    return features


def read_project_json(root, relative):
    path = root / relative
    if path.resolve() != path or not path.is_file():
        raise ValueError(f"{relative} 须为项目内的普通文件")
    return json.loads(path.read_text(encoding="utf-8"))


def main():
    root = Path(__file__).resolve().parents[1]
    try:
        document = read_project_json(root, ".wf-dune/features.json")
        manifest = read_project_json(root, "wf-dune.json")
        features = validate_features(root, document, {item["id"] for item in manifest["checks"]})
        if not features:
            raise ValueError("请在 .wf-dune/features.json 登记首个可运行的功能")
    except (OSError, ValueError, TypeError, KeyError, RuntimeError) as error:
        print(f"{CHECK_ID}: {error}", file=sys.stderr)
        return 1
    coverage = "已核对入口范围" if isinstance(document, dict) else "仅核对已列出的入口"
    print(f"{CHECK_ID}: {len(features)} 项功能的文件和检查入口有效，{coverage}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
