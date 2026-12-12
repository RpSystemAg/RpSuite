"""Reader-sized observations; no silent truncation or mutation replay."""
import hashlib
import json


def json_bytes(value):
    return json.dumps(value, ensure_ascii=False, separators=(",", ":")).encode("utf-8")


def observation_page(value, args, metadata=None, text_key="text"):
    source = value if isinstance(value, str) else json_bytes(value).decode("utf-8")
    fingerprint = hashlib.sha256(source.encode("utf-8")).hexdigest()
    expected = args.get("expected_fingerprint")
    if expected and expected != fingerprint:
        return {"ok": False, "complete": False, "error": "snapshot_changed", "do_not_replay": True}
    offset = int(args.get("offset", 0))
    if offset < 0 or offset > len(source):
        return {"ok": False, "complete": False, "error": "invalid_observation_offset"}
    budget = max(4096, min(32000, int(args.get("max_bytes", 24000))))
    ceiling = min(len(source), offset + max(1, min(8000, int(args.get("max_chars", 4000)))))
    preserved = {key: args[key] for key in ("page_id", "tab_id", "selector", "role", "name", "text", "label", "max_bytes", "max_chars") if key in args}

    def payload(end):
        complete = end == len(source)
        return {**(metadata or {}), "ok": True, "encoding": "text" if isinstance(value, str) else "json",
                text_key: source[offset:end], "source_fingerprint": fingerprint,
                "offset_unit": "unicode_codepoints", "offset": offset, "total_chars": len(source),
                "complete": complete, "has_more": not complete,
                "next_offset": None if complete else end,
                "next_arguments": None if complete else {**preserved, "offset": end, "expected_fingerprint": fingerprint}}

    if len(json_bytes(payload(offset))) > budget:
        return {"ok": False, "complete": False, "error": "observation_metadata_exceeds_budget"}
    low, high = offset, ceiling
    while low < high:
        middle = (low + high + 1) // 2
        if len(json_bytes(payload(middle))) <= budget - 128:
            low = middle
        else:
            high = middle - 1
    if low == offset and offset < len(source):
        return {"ok": False, "complete": False, "error": "observation_cannot_progress"}
    result = payload(low)
    result["delivered_bytes"] = 0
    for _ in range(4):
        result["delivered_bytes"] = len(json_bytes(result))
    return result
