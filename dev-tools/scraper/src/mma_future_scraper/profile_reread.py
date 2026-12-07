"""Re-read stored profiles from their saved page snapshots with the current parser; no network.

A parser fix (see ``PARSER_REVISION`` in fighter_profiles.py) usually changes how an existing capture
should be read, not what Tapology shows. Each profile whose saved snapshot has the same observation
time is parsed again; it keeps its observation time and fetch details, so WordPress accepts it as the
same capture read by a newer parser revision. Profiles without a snapshot wait for their next fetch.
"""
from __future__ import annotations

import json
import shutil
from pathlib import Path
from typing import Any

from .fighter_profile_report import add_profile_completeness_scores
from .fighter_profiles import PARSER_REVISION, parse_profile_snapshot
from .storage import atomic_write_json
from .utils import utc_now


def revision(profile: dict[str, Any]) -> int:
    value = profile.get("parser_revision")
    return value if isinstance(value, int) and not isinstance(value, bool) else 1


def needs_reread(profile: dict[str, Any]) -> bool:
    return (isinstance(profile, dict) and profile.get("status") == "success"
            and profile.get("parser_version") == "profile_dom_v4" and bool(profile.get("source_fighter_id"))
            and profile.get("fetch_scope", "professional_mma_career") == "professional_mma_career"
            and revision(profile) < PARSER_REVISION)


def reread_profile(profile: dict[str, Any], snapshot: dict[str, Any]) -> dict[str, Any] | None:
    """The same capture read by the current parser, or None when the snapshot is not that capture."""
    if not isinstance(snapshot, dict) or not snapshot.get("scraped_at") or snapshot.get("scraped_at") != profile.get("scraped_at"):
        return None
    parsed = parse_profile_snapshot(snapshot, profile["source_url"])
    if parsed.get("status") != "success" or parsed.get("source_fighter_id") != profile.get("source_fighter_id"):
        return None
    parsed["scraped_at"] = profile["scraped_at"]
    for key in ("fetch_scope", "last_attempt"):
        if key in profile:
            parsed[key] = profile[key]
    return parsed


def _complete(profile: dict[str, Any]) -> bool:
    return (profile.get("career_history_evidence") or {}).get("complete") is True


def reread_stored_profiles(profiles_path: Path, runs_dir: Path, *, apply: bool = False) -> dict[str, Any]:
    profiles_path = Path(profiles_path)
    document = json.loads(profiles_path.read_text(encoding="utf-8"))
    wanted = {p["source_fighter_id"]: i for i, p in enumerate(document.get("profiles") or []) if needs_reread(p)}
    report = {"generated_at": utc_now(), "applied": False, "parser_revision": PARSER_REVISION,
              "candidates": len(wanted), "no_snapshot": 0, "reread": 0, "complete_before": 0,
              "complete_after": 0, "newly_complete": 0, "no_longer_complete": 0, "no_longer_complete_names": []}
    found: dict[str, dict[str, Any]] = {}
    for path in sorted(Path(runs_dir).glob("*/profile_snapshots/*.json")):
        key = path.stem
        if key not in wanted or key in found:
            continue
        try:
            snapshot = json.loads(path.read_text(encoding="utf-8-sig"))
        except (ValueError, UnicodeError):
            continue
        if isinstance(snapshot, dict) and snapshot.get("scraped_at") == document["profiles"][wanted[key]].get("scraped_at"):
            found[key] = snapshot
    for key, index in wanted.items():
        old = document["profiles"][index]
        new = reread_profile(old, found[key]) if key in found else None
        if new is None:
            report["no_snapshot"] += 1
            continue
        document["profiles"][index] = new
        report["reread"] += 1
        report["complete_before"] += _complete(old)
        report["complete_after"] += _complete(new)
        if _complete(new) and not _complete(old):
            report["newly_complete"] += 1
        if _complete(old) and not _complete(new):
            report["no_longer_complete"] += 1
            report["no_longer_complete_names"].append(new.get("display_name") or key)
    if apply and report["reread"]:
        document = add_profile_completeness_scores(document, copy_history=False)
        backup = profiles_path.with_name(profiles_path.stem + f".before-reread-r{PARSER_REVISION}.json")
        if not backup.exists():
            shutil.copyfile(profiles_path, backup)
        atomic_write_json(profiles_path, document)
        report["applied"] = True
        report["backup"] = str(backup)
    return report
