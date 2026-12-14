"""Separate frozen mission comparison; never creates or promotes evidence."""
MISSION_RUN = 49160661712
MISSION_ARTIFACT = 16696157458
MISSION_SOURCE = "8a723d218db3405c1a3271cc85b3f8c6244ff85d"
MISSION_DIGEST = "e243db05785fc67cedd46bc7611148c67264bdcc08e8e3b2d6cb74087a7c874b"
MISSION_TOTAL = 84714
MISSION_PASS = 22907
MISSION_TARGET = (MISSION_TOTAL * 5 + 99) // 100


def report(base, current, compare):
    if (base["archive_sha256"] != MISSION_DIGEST or
            base["summary"]["source"] != MISSION_SOURCE or
            len(base["rows"]) != MISSION_TOTAL or
            base["summary"]["counts"] != {"PASS": MISSION_PASS, "PARTIAL": 35712, "MISSING": 26095}):
        raise ValueError("frozen mission baseline differs")
    delta = compare(base, base, current)
    net = delta["net_functional"]
    return {
        "baseline_run": MISSION_RUN,
        "baseline_artifact": MISSION_ARTIFACT,
        "baseline_source": MISSION_SOURCE,
        "baseline_sha256": MISSION_DIGEST,
        "baseline_total": MISSION_TOTAL,
        "baseline_pass": MISSION_PASS,
        "target_net_functional": MISSION_TARGET,
        "current_source": current["summary"]["source"],
        "current_sha256": current["archive_sha256"],
        "current_counts": current["summary"]["counts"],
        "cohort_comparable_pass": MISSION_PASS + delta["net_pass"],
        "cohort_functional_net": net,
        "cohort_functional_percent": round(100 * (MISSION_PASS + net) / MISSION_TOTAL, 6),
        "remaining": max(0, MISSION_TARGET - net),
        "mission": "MET" if net >= MISSION_TARGET else "NOT_MET",
        "gate": current["summary"]["status"],
        "delta": delta,
        "scope": "read-only comparison of official hosted ledgers; no new evidence or gate override",
    }
