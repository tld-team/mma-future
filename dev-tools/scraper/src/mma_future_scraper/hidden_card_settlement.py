"""Settle stored profiles whose career stayed unproven only because of hidden non-MMA cards.

Until December 2026 every hidden card on a Tapology profile (its sport filter hides boxing,
kickboxing and similar cards) left the professional MMA career "not fully loaded". The capture
itself was complete. This re-reads the exact saved DOM snapshot of each such profile, with no
network access, and rewrites only the loading-derived evidence: ``history_exhausted``,
``period_evidence`` and ``career_history_evidence``. Everything else in the profile, including its
observation time, stays as captured, so WordPress accepts it as the same observation.
"""
from __future__ import annotations

import json
import shutil
from copy import deepcopy
from pathlib import Path
from typing import Any

from .career_evidence import career_history_evidence
from .fighter_profiles import settle_hidden_other_sport_cards
from .scoring_evidence import period_evidence
from .storage import atomic_write_json
from .utils import utc_now

SETTLED_KEYS = ("history_exhausted", "period_evidence", "career_history_evidence")


def needs_settlement(profile: dict[str, Any]) -> bool:
    evidence = profile.get("career_history_evidence") or {}
    loading = evidence.get("loading") or {}
    hidden = loading.get("hidden_cards")
    return (profile.get("status") == "success" and profile.get("parser_version") == "profile_dom_v4"
            and profile.get("fetch_scope", "professional_mma_career") == "professional_mma_career"
            and evidence.get("complete") is not True and "hidden_cards_all" not in loading
            and isinstance(hidden, int) and not isinstance(hidden, bool) and hidden > 0)


def settle_profile(profile: dict[str, Any], snapshot: dict[str, Any]) -> dict[str, Any] | None:
    """The settled profile, or None when the snapshot proves nothing new."""
    if snapshot.get("scraped_at") != profile.get("scraped_at"):
        return None
    settled = settle_hidden_other_sport_cards(snapshot)
    if settled is snapshot:
        return None
    patched = deepcopy(profile)
    patched["history_exhausted"] = settled.get("history_exhausted") is True
    patched["period_evidence"] = period_evidence(settled, patched)
    patched["career_history_evidence"] = career_history_evidence(settled, patched)
    return patched


def settle_stored_profiles(profiles_path: Path, runs_dir: Path, *, apply: bool = False) -> dict[str, Any]:
    profiles_path = Path(profiles_path)
    document = json.loads(profiles_path.read_text(encoding="utf-8"))
    wanted = {p["source_fighter_id"]: i for i, p in enumerate(document.get("profiles") or [])
              if isinstance(p, dict) and p.get("source_fighter_id") and needs_settlement(p)}
    report = {"generated_at": utc_now(), "applied": False, "candidates": len(wanted), "no_snapshot": 0,
              "unchanged": 0, "settled": 0, "now_complete": 0, "still_incomplete": 0, "complete_names": []}
    matched: dict[str, dict[str, Any]] = {}
    for path in sorted(Path(runs_dir).glob("*/profile_snapshots/*.json")):
        key = path.stem
        if key not in wanted or key in matched:
            continue
        try:
            snapshot = json.loads(path.read_text(encoding="utf-8-sig"))
        except (ValueError, UnicodeError):
            continue
        if isinstance(snapshot, dict) and snapshot.get("scraped_at") == document["profiles"][wanted[key]].get("scraped_at"):
            matched[key] = snapshot
    for key, index in wanted.items():
        snapshot = matched.get(key)
        if snapshot is None:
            report["no_snapshot"] += 1
            continue
        patched = settle_profile(document["profiles"][index], snapshot)
        if patched is None:
            report["unchanged"] += 1
            continue
        document["profiles"][index] = patched
        report["settled"] += 1
        if patched["career_history_evidence"].get("complete") is True:
            report["now_complete"] += 1
            report["complete_names"].append(patched.get("display_name") or key)
        else:
            report["still_incomplete"] += 1
    if apply and report["settled"]:
        backup = profiles_path.with_name(profiles_path.stem + ".before-hidden-card-settlement.json")
        if not backup.exists():
            shutil.copyfile(profiles_path, backup)
        atomic_write_json(profiles_path, document)
        report["applied"] = True
        report["backup"] = str(backup)
    return report
