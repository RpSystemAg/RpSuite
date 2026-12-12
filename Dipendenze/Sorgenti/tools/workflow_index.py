"""Generate the bounded runtime views from the canonical workflow index."""
import argparse
import gzip
import hashlib
import json
from release import ROOT


def encode(value):
    return json.dumps(value, separators=(",", ":"), ensure_ascii=False).encode()


def indexed_rows(rows, aliases):
    locations = {}
    data = bytearray()
    for identifier, row in rows.items():
        encoded = encode(row)
        locations[identifier] = f"{len(data)}:{len(encoded)}"
        data.extend(encoded + b"\n")
    offsets = {alias: locations[target] for alias, target in aliases.items() if target is not None}
    return bytes(data), gzip.compress(encode(offsets | locations), mtime=0)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--write", action="store_true")
    args = parser.parse_args()
    root = ROOT / "apps/wordpress/rpsuite-unified-control/runtime/workflows"
    index = json.loads(gzip.decompress((root / "index.json.gz").read_bytes()))
    items = index.pop("items")
    routes = json.loads(gzip.decompress((root.parents[1] / "contract/command-routes.json.gz").read_bytes()))
    workflows = routes["exact"]["workflow"]
    assert set(workflows) == set(items)
    assert not any(workflows.keys() & group.keys()
                   for group in (routes["routes"], routes["exact"]["capability"], routes["exact"]["tool"]))
    opcodes = {}
    for workflow_id, row in workflows.items():
        read_only, destructive = row["read_only"], row["destructive"]
        common = {"kind": "workflow", "executor_lane": "workflow", "mutation": not read_only,
                  "read_only": read_only, "destructive": destructive, "route_cost": 50, "id": workflow_id}
        opcode = row["opcode"]
        if row != {**common, "opcode": opcode} or type(opcode) is not int or (read_only and destructive):
            raise ValueError(f"Unsupported workflow route shape for {workflow_id}")
        opcodes[workflow_id] = ("r" if read_only else "d" if destructive else "w") + str(opcode)
    outputs = {
        "metadata.json": encode(index),
        "lookup.json.gz": gzip.compress(encode({key: row["shard"] for key, row in items.items()}), mtime=0),
        "catalog.jsonl.gz": gzip.compress(b"".join(encode(row) + b"\n" for row in items.values()), mtime=0),
        "opcodes.json.gz": gzip.compress(encode(opcodes), mtime=0),
    }
    plugin = root.parents[1]
    capabilities = {}
    for name in ("capability-registry", "agency-capabilities"):
        document = json.loads((plugin / f"capabilities/{name}.json").read_bytes())
        for row in document["capabilities"]:
            if row.get("id"):
                capabilities[row["id"]] = row
    aliases = {}
    for identifier, row in capabilities.items():
        alias = row.get("source", {}).get("tool_name", "").strip().lower()
        if alias:
            aliases[alias] = identifier.lower() if alias not in aliases else None
    capability_rows, capability_index = indexed_rows(
        {identifier.lower(): row for identifier, row in capabilities.items()}, aliases)
    actions = {}
    action_catalog = json.loads((plugin / "connector/action-catalog.json").read_bytes())
    for row in action_catalog["actions"]:
        if all(row.get(key) for key in ("tool_name", "route", "action")):
            actions[row["tool_name"]] = row
    action_rows, action_index = indexed_rows(actions, {
        actions[name]["route"] + "|" + actions[name]["action"]: name for name in sorted(actions)})
    generated = {root / name: expected for name, expected in outputs.items()}
    compact_routes = {key: value for key, value in routes.items() if key != "prepared_opcodes"}
    compact_routes["exact"] = {key: value for key, value in routes["exact"].items() if key != "workflow"}
    generated |= {
        plugin / "contract/command-routes-compact.json": encode(compact_routes),
        plugin / "capabilities/lookup-records.jsonl": capability_rows,
        plugin / "capabilities/lookup-offsets.json.gz": capability_index,
        plugin / "capabilities/lookup-metadata.json": encode({
            "total_capabilities": len(capabilities),
            "registry_hash": hashlib.sha256(capability_rows).hexdigest(),
        }),
        plugin / "connector/action-metadata.json": encode({key: value for key, value in action_catalog.items() if key != "actions"}),
        plugin / "connector/action-records.jsonl": action_rows,
        plugin / "connector/action-offsets.json.gz": action_index,
    }
    for target, expected in generated.items():
        if args.write:
            target.write_bytes(expected)
        else:
            actual = target.read_bytes()
            if target.suffix == ".gz":
                actual, expected = gzip.decompress(actual), gzip.decompress(expected)
            if actual != expected:
                raise ValueError(f"Stale runtime index: {target.relative_to(ROOT)}")


if __name__ == "__main__":
    main()
