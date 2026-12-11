# Whole-career ranking: Formula v2.0 (current), v1.9 and v1.8

## Formula v2.0

Formula v2.0 is the current calculation engine. It keeps everything from v1.9
(scope, evidence contracts, 0.25 finish points, loss limit, loss-quality
penalties, age, tie-breakers) and changes one client decision: **win-opponent
quality is rated once for the whole career**, from the combined pre-fight
record of every beaten opponent, instead of once per win.

```text
score = 0.5 × wins − 1.5 × losses
      + 0.25 × known KO/TKO or submission wins
      + table( Σ pre-fight W−L of every beaten opponent with a known record )   ← once, −2 … +10
      + Σ loss-opponent quality (per loss, unchanged)
      + one age adjustment
```

The table is the existing opponent-differential table (≤ −10 → −2, −9…−1 → 0,
0…10 → +1, 11…30 → +3, 31…60 → +5, 61…100 → +7, > 100 → +10). Its upper
bands only make sense for a sum, which is how the client's spreadsheet uses it.
Per win, up to v1.9, almost every win landed in the +1 or +3 band and the
component grew with the number of wins rather than the quality of opposition.

- Only **beaten** opponents enter the sum. A loss to a strong opponent never
  adds points, and each loss keeps its own loss-quality penalty.
- The opponent record is still the trusted record **before that fight**
  (`RecordEvidence::opponent()`); a rematch counts each win with the record
  before that bout. A confirmed 0–0 is a known record.
- Unknown or untrusted records stay out of the sum and are reported in
  coverage. No known record at all (or no wins) scores the table's `missing`
  value, 0, not +1. Conflicting records remain blockers.

`FormulaV20` extends `FormulaV19` and only adds
`opponent_differential_scope: beaten_opponents_combined` to its config. The
shared scoring method `FormulaV18::win_opponent_points()` reads that switch, so
the calculator and the frozen activation replay (`CareerAssessment::validate_frozen`)
use the same rule, and v1.8/v1.9 runs replay exactly as before.

A v2.0 breakdown stores the combined record as `opponent_aggregate`
(`wins`, `losses`, `diff`, `known_wins`, `unknown_wins`, `points`). Per-fight
`opponent_diff_points` is 0 for wins; per-fight `opponent_prefight_diff` and the
loss penalties are unchanged. The public API adds
`opponent_impact.beaten_opponents` and the methodology field `opponent_scope`
(`per_win` or `beaten_opponents_combined`). The theme shows "Beaten opponents
W–L (±diff)" in the Opponents part and a separate row below the fight-by-fight
list, so every column still adds up to the score.

Rollout is the same as for v1.9: deploy with no import running (the
calculation policy hash changes, so the next import must be a full package),
import a full package, calculate an inactive draft (it is v2.0 automatically),
compare it with the client's list, and activate manually. The first v2.0
activation is a Movers methodology boundary.

## Formula v1.9

Formula v1.9 kept v1.8's opponent quality per win. It keeps the v1.8 scope
`professional_mma_career_v1`, evidence contracts, 30-day verification window,
frozen assessment contract and tie-breakers. Two client decisions change:

- a known KO/TKO or submission win adds **0.25** points (v1.8: 1 point);
- a fighter with **fewer than five career wins may have at most one career
  loss**. The full loss table is 20+ wins → 5, 15+ → 4, 10+ → 3, 5+ → 2,
  0–4 → 1. v1.8 had no limit below five wins.

```text
score = 0.5 × wins − 1.5 × losses
      + 0.25 × known KO/TKO or submission wins
      + win-opponent quality
      + loss-opponent quality
      + one age adjustment
```

`FormulaV19` extends `FormulaV18` and overrides only its config, so the scoring
methods read the version's own values. `FormulaRegistry::is_career_version()`,
`career_formula()` and `points_per_finish()` replace hardcoded `v1.8` checks:
calculation, frozen-input activation replay, run scope, public DTOs and the
theme treat v1.8 and v1.9 the same way except for those values. Completed and
active v1.8 runs keep their frozen v1.8 config and stay activatable.

The public API exposes `points_per_finish` with the methodology, and finish
summaries are validated against it. Public labels are English:

> Base points, known finishes and opponent quality across the whole professional MMA career.

Rollout: deploy with no import running (the import calculation policy hash
changes, so the next import must be a full package), import a full package,
calculate an inactive draft (it is v1.9 automatically), review and activate
manually. The ranking disposition pass pauses fighters that now fail the loss
limit. The first v1.9 activation is a Movers methodology boundary.

## Formula v1.8

Formula v1.8 uses scope `professional_mma_career_v1`. Every unique, accepted
professional MMA bout through the run reference date is evaluated once. The
9 May 2026 boundary belongs only to the preserved v1.6/v1.7 engines.

```text
score = 0.5 × wins − 1.5 × losses
      + known KO/TKO or submission wins
      + win-opponent quality
      + loss-opponent quality
      + one age adjustment
```

The confirmed W/L/D/NC aggregate is a completeness and eligibility control; it
is never added on top of the canonical bouts and never manufactures missing
bouts. Draws and no contests add zero points but remain part of the component
comparison and total professional-fight count. `sample_size` is career W+L.

Opponent quality is calculated only from trusted W−L values explicitly shown
as the opponent's pre-fight record. A confirmed 0–0 is known evidence. An unknown
or untrusted record contributes zero quality points and is reported in coverage.
An unknown method contributes zero finish points and is also reported, without
blocking a final score. Conflicting trusted records or methods, unknown results,
unresolved identities, missing bouts and aggregate mismatches remain blockers.

A `main` assessment requires versioned whole-career evidence, complete loading,
row-level professional MMA scope, reciprocal canonical participants/results,
component-equal aggregate totals, source profile evidence that covers every
professional result the site knows, and the existing eligibility rules.
From Formula v2.1 a verified career stays current until the site knows a
professional result missing from the stored profile
(`known_result_not_covered_refresh_required`); that result arrives with the
regular event scrape, which fetches the fighter's profile with it. v1.8–v2.0
runs keep their 30-day limit (`FormulaV18::MAX_VERIFICATION_AGE_DAYS`) and
replay unchanged; the preserved v1.6/v1.7 engines keep their seven-day window. An
incomplete assessment is `provisional`: `score`, `raw_score` and `total_score`
are null, while `known_points` may display a clearly provisional neutral sum.
The frozen assessment contract v2 stores accepted career bouts, aggregate,
career statistics, evidence, fallback reasons, coverage, breakdown and input
hash. Activation independently replays those frozen inputs.

New packages use evidence contract v3, readiness contract v2, parser
`profile_dom_v4`, preparation fingerprint `career_full_tracking_v4` and policy
`import_career_evidence_v3`. Schema 1.17.0 adds nullable participant record
evidence and permits a null assessment `period_start`; old assessments and old
formula engines remain reproducible. A first v1.8 activation establishes a new
Movers baseline, so comparisons resume only after a second compatible v1.8
activation.

Public surfaces use the frozen career breakdown and the label:

> Osnovni poeni, poznate završnice i kvalitet protivnika za celu profesionalnu MMA karijeru.

The current profile record remains separate from the run's score inputs. Ranking
activation is always a distinct manual operation after pilot review.

## Preserved Formula v1.7 behavior

Formula v1.7 uses a hybrid professional-MMA score. The accepted full-career W/L aggregate supplies base points, while finish and opponent-quality adjustments apply only to accepted results from **9 May 2026 through the ranking reference date, inclusive**. Import and first-seen dates never decide the scoring period. Formula v1.5 and v1.6 runs keep their frozen behavior and remain readable/activatable.

## Score contract

```text
score = 0.5 × career wins
      − 1.5 × career losses
      + recent finish points
      + recent win-opponent points
      + recent loss-quality points
      + one age adjustment
```

Draws and no contests contribute zero but are included when splitting the aggregate. The historical record is the accepted career record minus every accepted recent W/L/D/NC result. Career and period observations must share the same source content hash (or, for a protected manual correction, the same verified snapshot date). Negative components, source evidence newer than the reference date, confirmed older results exceeding the derived historical aggregate, or a mismatch between accepted recent W/L results and scoring rows blocks the final score; values are never clamped to zero.

`career_record`, canonical `recorded_stats`, and the frozen `scoring_assessment` remain separate facts. Career aggregates are scoring inputs only: they are not added to canonical statistics and do not create synthetic bouts. Old opponent and method details are intentionally irrelevant to v1.7.

Age is applied once. Recent wins receive the existing KO/TKO/submission bonus and pre-fight opponent differential. Recent losses receive the existing loss-quality adjustment. A current opponent record is never substituted for the record immediately before the fight.

## Evidence and eligibility

A main v1.7 position requires:

- an accepted professional-MMA career aggregate and complete source coverage through the May 9 boundary (or reliable history exhaustion);
- successful career and period verification no older than seven days at calculation time;
- exactly one scoring row for every accepted recent W/L result;
- verified opponent pre-fight W/L values for every recent W/L result; a stored differential alone is not evidence and a contradictory differential is a review conflict;
- a known method for every recent win;
- at least one career win or loss and all existing age, career-fight-count, loss-limit, UFC, tracking, rankability and publication rules.

### Exclusion before manual work (December 2026)

Every rule that can exclude a fighter is checked before anybody is asked for data:

- **Record not accepted yet.** The latest record the source stated (`CareerRecords::known_for_fighters()`, status `review` included) still applies the loss limit and the 30-bout limit; the bout count also takes the site's own results when they are higher. Such an exclusion is temporary (`paused`, `ineligible_loss_limit` / `ineligible_too_many_fights`, evidence `record_source: unverified_source_record`) and is re-checked with the next fight. The calculation uses the same record for the same two gates (`EligibilityService::evaluate(..., $known_record)`), so an unconfirmed 1–2 is `ineligible` instead of counting as 0–0. It never admits anybody.
- **No stored profile.** The record the source labelled on the fighter's latest completed bout (`prefight_*` with a proven `record_evidence_json`), plus that bout's result, applies the same two gates (`Scoring\BoutRecords`, evidence `record_source: bout_recorded_record`, rule `ranking-disposition-v6`). Only the latest bout counts: an older bout's record is stale. The pause is re-checked with the next fight, whose own record then decides. The owed-profile export (`wp mmaf data-process refresh-queue`) uses the same record for its net-wins threshold (`--min-net-wins`, default 3).
- **Last fight not verified.** The 24-month inactivity rule uses the latest fight known anywhere (site results or the stored profile).
- **Date of birth missing.** Only after all of the above: `age_unresolved` is the first reason, so Fighters → *Fali samo DoB* (ordered by points in the active run) lists exactly the fighters that a date of birth could bring to the ranking.

### Bouts in other sports

Bouts in boxing, kickboxing, muay thai, grappling, wrestling, bare knuckle and other non-MMA sports never hold a fighter back and never need an admin decision (since 2.28.0). Only the professional MMA record counts: the career aggregate, the scored bouts, the last professional fight and the "professional appearance" that permits a basic profile all take professional MMA rows only. Every other ranking rule (age, UFC, bout count, loss limit, activity, career evidence) applies as for anyone else.

The former review (`other_sports_review:fighter:<id>` in `review_items`, 2.25–2.27) is released once by the operations worker after deploy (`OtherSports::release_step`, progress in the `mmaf_other_sports_release_v1` option). It waits while an import or a frozen calculation is running.

- An open review is closed as `other_sports_ignored`.
- A fighter removed only for other sports (opponent-only, `ineligible_other_sports`) returns to normal tracking (`pro_mma_record_only`, `pending_review`) and goes through preparation like any candidate. If another rule excludes them, they get that rule's own exclusion and reason instead.
- A fighter whose tracking changed since the removal is left as it is.

`wp mmaf fighter other-sports-release` reports what is left; `--apply` finishes it at once.

An unknown method on a recent loss does not block the result. A fighter with no recent fight may rank when the source positively confirms the empty period and supplies a last professional fight date for the 24-month activity rule. `sample_size` continues to mean recent W/L scoring rows and may therefore be zero.

Incomplete calculations have `score`, `raw_score`, and assessment `total_score` set to `null` and receive no main position. `known_points` may expose the sum of currently known components, but it is explicitly provisional and is not a lower bound.

Tie-break order is recent wins, recent-win finish rate, younger age, latest confirmed professional fight date, then fighter ID. With no recent wins the displayed finish rate is `—` and its sorting value is zero.

## Storage and system behavior

Formula v1.7 has scope `professional_mma_hybrid_20260509_v1`. Each run freezes the formula config, accepted career observation, derived historical record, recent record, source evidence, scoring rows, breakdown, reasons and input hash in the existing run/snapshot/assessment storage. No new database table is required.

Direct and bounded calculation use the same evaluator and sorter. Activation rejects a main snapshot unless its immutable v1.7 assessment is complete, confirmed, reason-free and numerically identical. The first v1.7 activation is a Movers methodology boundary; Movers resumes after a second activation with the same version, scope and config.

The public API retains `main` and `provisional` routes. v1.7 adds `historical_record`, `period_record`, `historical_base_points`, `period_base_points`, `career_base_points`, `known_points`, completeness reasons and the no-recent-fights flag. All public surfaces use the same label:

> Osnovni poeni za celu karijeru; završnice i kvalitet protivnika od 9. maja 2026.

The live career record may advance after activation; the score explanation always uses the career snapshot frozen in the active run.

## Import and rollout

The established cycle → finalize → ZIP → dry-run → approved import → preparation → statistics → inactive draft flow remains unchanged. Preparation fingerprint `career_hybrid_tracking_v3`, scraper readiness policy `import_hybrid_evidence_v2`, and the calculation-policy hash force re-evaluation under v1.7. Delta imports created against an older policy require a new full base/receipt.

Readiness treats missing recent pre-fight records and missing recent-win methods as blockers. Old history gaps remain separate and do not block the hybrid score when the accepted aggregate and recent-period proof are sound. Failed fetches never refresh the successful observation date; manual protections and publication/ranking approvals are preserved.

Rollout steps:

1. Run deterministic formula tests and the isolated parser → package → import → preparation → draft → activation suite on the exact release commit.
2. Capture the active run/hash and a verified backup. Deploy code without changing the active ranking.
3. Pilot the current and previous top 25, ranked conflicts, and verified fighters with no recent bouts.
4. Enrich approved candidates in bounded batches. Review missing career facts, recent pre-fight records, recent-win methods, scoring mismatches, gender and category gaps.
5. Create a full import base/receipt under the new policies and calculate an inactive v1.7 draft.
6. Independently recompute every main score from its frozen career/recent inputs and review entries, exits and category changes.
7. Activate manually. Keep a supported, currently valid prior run available; before deploying older code, reactivate a run that code can safely read and re-check UFC/tracking exclusions.
