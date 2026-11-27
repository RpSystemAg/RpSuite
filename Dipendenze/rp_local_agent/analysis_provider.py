from __future__ import annotations

import csv
import io
import json
import math
from collections import Counter
from fractions import Fraction

DEFAULT_MAX_BYTES = 8 * 1024 * 1024
HARD_MAX_BYTES = 32 * 1024 * 1024
MAX_SUMMARY_COLUMNS = 500


def _reject_constant(value):
    raise ValueError("analysis_invalid_json_constant:" + value)



def _finite_float(value):
    result = float(value)
    if not math.isfinite(result):
        raise ValueError("analysis_json_float_out_of_range")
    return result


def _weighted_mean(numeric, count):
    # Binary64 floats have denominators which divide 2**1074. Accumulate
    # integers exactly; only the final quotient is rounded to binary64.
    total = 0
    for value, multiplicity in numeric:
        numerator, denominator = value.as_integer_ratio()
        total += numerator * multiplicity << (1074 - (denominator.bit_length() - 1))
    return float(Fraction(total, count << 1074))


class AnalysisProvider:
    def __init__(self, fs):
        self.fs = fs

    def file(self, path, kind="auto", max_bytes=DEFAULT_MAX_BYTES):
        if kind not in ("auto", "json", "csv", "text"):
            raise ValueError("analysis_unsupported_kind")
        if isinstance(max_bytes, bool) or not isinstance(max_bytes, int) or not 1 <= max_bytes <= HARD_MAX_BYTES:
            raise ValueError("analysis_invalid_max_bytes")
        p = self.fs._p(path)
        size = p.stat().st_size
        if size > max_bytes:
            raise ValueError(f"analysis_file_too_large:{size}>{max_bytes}")
        # Bound actual bytes read as well as the advisory initial stat.
        with p.open("rb") as stream:
            raw = stream.read(max_bytes + 1)
        size = len(raw)
        if size > max_bytes:
            raise ValueError(f"analysis_file_too_large:{size}>{max_bytes}")
        suffix = p.suffix.lower()
        detected = kind
        if kind == "auto":
            detected = "json" if suffix == ".json" else "csv" if suffix in (".csv", ".tsv") else "text"
        if detected == "json":
            value = json.loads(raw.decode("utf-8-sig"), parse_constant=_reject_constant, parse_float=_finite_float)
            return {"kind": "json", "size": size, "shape": self._shape(value),
                    "top_keys": list(value)[:200] if isinstance(value, dict) else None}
        if detected == "csv":
            return self._csv(raw, size, suffix)
        text = raw.decode("utf-8", errors="replace")
        return {"kind": "text", "size": size, "lines": len(text.splitlines()),
                "words": len(text.split()), "characters": len(text), "preview": text[:4000]}

    def _csv(self, raw, size, suffix):
        dialect = csv.excel_tab if suffix == ".tsv" else csv.excel
        # newline="" preserves embedded CRLF within quoted fields.
        stream = io.StringIO(raw.decode("utf-8-sig", errors="replace"), newline="")
        reader = csv.reader(stream, dialect=dialect, strict=True)
        try:
            header = next(reader, [])
            summaries = [Counter() for _ in header[:MAX_SUMMARY_COLUMNS]]
            row_count = ragged_rows = 0
            for row in reader:
                row_count += 1
                ragged_rows += len(row) != len(header)
                for i, value in enumerate(row[:len(summaries)]):
                    if value != "":
                        summaries[i][value] += 1
        except csv.Error as exc:
            raise ValueError(f"analysis_invalid_csv:line={reader.line_num}") from exc
        columns = []
        for name, counts in zip(header, summaries):
            non_empty = sum(counts.values())
            numeric = []
            nonfinite = 0
            for value, count in counts.items():
                try:
                    number = float(value)
                except ValueError:
                    continue
                if math.isfinite(number):
                    numeric.append((number, count))
                else:
                    nonfinite += count
            numeric_count = sum(count for _, count in numeric)
            item = {"name": name, "non_empty": non_empty, "unique": len(counts)}
            if nonfinite:
                item["nonfinite_count"] = nonfinite
            if numeric_count and numeric_count >= max(1, non_empty // 2):
                low = min(v for v, _ in numeric)
                high = max(v for v, _ in numeric)
                mean = _weighted_mean(numeric, numeric_count)
                item["numeric"] = {"count": numeric_count, "min": low, "max": high, "mean": mean}
            else:
                item["top_values"] = counts.most_common(10)
            columns.append(item)
        return {"kind": "csv", "size": size, "rows": row_count, "columns": len(header),
                "header": header, "column_summary": columns, "ragged_rows": ragged_rows,
                "summary_truncated": len(header) > MAX_SUMMARY_COLUMNS}

    def _shape(self, v, depth=0):
        if depth > 4:
            return {"type": type(v).__name__}
        if isinstance(v, dict):
            return {"type": "object", "keys": len(v),
                    "sample": {str(k): self._shape(x, depth+1) for k, x in list(v.items())[:20]}}
        if isinstance(v, list):
            return {"type": "array", "length": len(v),
                    "sample": self._shape(v[0], depth+1) if v else None}
        return {"type": type(v).__name__}

