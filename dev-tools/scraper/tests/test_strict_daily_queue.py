"""strict-daily adds a never-scraped fighter only from this cycle's events; the backlog is the site's."""
import json

from mma_future_scraper.fighter_profile_queue import build_fighter_profile_queue


def _fighter(source: int, name: str) -> dict:
    return {"name": name, "url": f"https://www.tapology.com/fightcenter/fighters/{source}-{name.lower().replace(' ', '-')}"}


def _event(internal: str, source: str, *pairs: tuple[dict, dict]) -> dict:
    return {
        "internal_event_id": internal,
        "source_event_id": source,
        "event_date": "2026-11-28",
        "bouts": [{"fighter_a": a, "fighter_b": b} for a, b in pairs],
    }


def _build(tmp_path, changes: dict, *, history: list[dict] | None = None, profiles: list[dict] | None = None):
    latest = tmp_path / "latest"
    latest.mkdir()
    runs = tmp_path / "runs"
    (latest / "results.json").write_text(json.dumps({"events": [
        _event("mf_event_new", "tapology_event_900", (_fighter(901, "Current A"), _fighter(902, "Current B"))),
        _event("mf_event_old", "tapology_event_800", (_fighter(801, "Backfilled A"), _fighter(802, "Backfilled B"))),
    ]}), encoding="utf-8")
    if history:
        (runs / "older").mkdir(parents=True)
        (runs / "older" / "results.json").write_text(json.dumps({"events": history}), encoding="utf-8")
    (latest / "changes.json").write_text(json.dumps(changes), encoding="utf-8")
    (latest / "fighter_profiles.json").write_text(json.dumps({"profiles": profiles or []}), encoding="utf-8")
    queue, _report, _paths = build_fighter_profile_queue(
        latest_results_path=latest / "results.json",
        latest_upcoming_path=latest / "missing_upcoming.json",
        latest_changes_path=latest / "changes.json",
        existing_profiles_path=latest / "fighter_profiles.json",
        derived_index_path=latest / "missing_index.json",
        runs_dir=runs,
        include_run_history=bool(history),
        queue_mode="strict-daily",
        output_path=latest / "queue.json",
        report_path=latest / "report.json",
    )
    return {item["source_fighter_id"] for item in queue["queue"]}, queue


def test_never_scraped_fighters_of_older_events_are_not_requeued(tmp_path):
    queued, queue = _build(tmp_path, {"new_events": ["mf_event_new"], "updated_events": [], "incomplete_events": []})
    assert queued == {"tapology_fighter_901", "tapology_fighter_902"}
    assert queue["mode_filtered_count"] == 2


def test_a_cycle_event_matched_by_source_id_queues_its_never_scraped_fighters(tmp_path):
    queued, _queue = _build(tmp_path, {"new_events": [], "updated_events": ["tapology_event_800"], "incomplete_events": []})
    assert queued == {"tapology_fighter_801", "tapology_fighter_802"}


def test_run_history_never_queues_a_never_scraped_fighter_on_its_own(tmp_path):
    history = [_event("mf_event_history", "tapology_event_700", (_fighter(701, "History A"), _fighter(702, "History B")))]
    queued, _queue = _build(tmp_path, {"new_events": ["mf_event_new"]}, history=history)
    assert queued == {"tapology_fighter_901", "tapology_fighter_902"}


def test_a_cycle_with_no_changed_events_queues_nobody(tmp_path):
    queued, _queue = _build(tmp_path, {"new_events": [], "updated_events": [], "incomplete_events": []})
    assert queued == set()
