# Scraping cycles and regular imports

The supported flow is a declared scraping cycle, an immutable offline package,
the staging preflight, a dry-run, **Start import**, a private backup, committed
changes, career verification, statistics and a final report. Ranking activation
remains a separate administrator action.

The current plugin requires the explicit database migration to schema 1.21.0.
Deploy through the existing verified release runner. Legacy evidence contracts
v1/v2 remain readable without inventing newer proof; new exports use evidence
contract v3 and readiness contract v2. See
[event evidence and priorities](scraper-priorities.md) for the additive registry,
source identity gates and persistent event coverage.

Whole-career profile evidence uses parser `profile_dom_v4`. A complete claim
requires explicit professional-MMA scope for every accepted row, structured
W/L/D/NC aggregate agreement, and affirmative proof that filters, hidden cards,
pagination and load-more state are exhausted. Absence of a navigation button by
itself is not completeness evidence. Missing opponent-record or method details
are neutral coverage warnings; missing bouts, stale evidence and conflicts remain
targeted refresh work.

## Prepare one package after all runs

Use the Python environment installed from `dev-tools/scraper`. Set
`MMAF_SCRAPER_DATA_DIR` before starting Python when retaining an existing data
directory outside the checkout. The default is `dev-tools/scraper/data`.
All commands in a cycle must use the same data directory.

```sh
export MMAF_SCRAPER_DATA_DIR="/absolute/path/to/existing/scraper/data"

python -m mma_future_scraper.cli begin-import-cycle \
  --cycle-id daily-2026-10-14 --event-runs 1 --profile-runs 1

python -m mma_future_scraper.cli run --results-only --cumulative-results \
  --no-enrich-fighter-profiles \
  --cycle-id daily-2026-10-14 --cycle-task events-1

python -m mma_future_scraper.cli build-fighter-profile-queue

python -m mma_future_scraper.cli enrich-fighter-profiles \
  --from-queue --limit-fighters 20 \
  --cycle-id daily-2026-10-14 --cycle-task profiles-1 \
  --finalize-import --import-output-dir output/import-ready
```

Choose the planned run counts and normal source/browser limits for the intended
scope. A twenty-profile run is a bounded example, not a claim that every profile
was fetched. Declare additional `profiles-2`, `profiles-3`, etc. before starting
a larger cohort. Use a source enrichment queue for a recovery cohort.

Verified recovered event artifacts can produce an identity cohort without
re-scraping the old cards:

```sh
python -m mma_future_scraper.cli build-recovery-profile-queue \
  --results /absolute/path/to/recovered-events.json \
  --output /absolute/path/to/recovery-profile-queue.json
```

The output is `mmaf_source_enrichment_v1`. Numeric identities are
`review_canonical_coverage` candidates by default; discovery does not prove that
the profile is missing. Legacy slug-only identities stay in the same report as
`review_source_identity`; they are never silently discarded or name-merged.
Only exact identities already confirmed by the private priority workflow (or an
explicit pilot) become fetchable:

```sh
python -m mma_future_scraper.cli build-recovery-profile-queue \
  --results /absolute/path/to/recovered-events.json \
  --output /absolute/path/to/pilot-profile-queue.json \
  --source-id tapology_fighter_194617 \
  --confirmed-source-id tapology_fighter_194617
```

Confirmed items request the complete professional MMA career. The safe local
preparation script can merge one or more such queues ahead of the regular
strict-daily queue while preserving `priority_targets`.

If a complete profile exposes a numeric DOM bout ID, opponent, date, final
result and event/promotion label but no separate Tapology event link, the career
import retains the bout without inventing a Tapology event ID. It uses a private
`profile_history_placeholder` event container. A later normal event import with
the same source bout ID reconciles it to the canonical event and retires an empty
placeholder.

The last successful planned task can publish automatically. To finalize manually:

```sh
python -m mma_future_scraper.cli finalize-import \
  --cycle-id daily-2026-10-14 --output-dir output/import-ready
```

The cycle directory contains `package.zip`, `package.sha256`,
`readiness-report.json`, `readiness-report.md`, `source-enrichment-queue.json`
and `cycle-manifest.json`. The ZIP manifest binds the cycle, source runs, sealed
input hashes, evidence contract and every package file. Publication also binds
the separate reports. Repeating finalization returns the same verified ZIP.
It performs no network scraping and leaves `latest` unchanged.

An unfinished task blocks finalization. All scraper CLI commands share a writer
lock. A crash before a task finishes leaves a retryable task; after publication,
retry verifies and recovers the existing package. Changes to sealed input require
a new cycle, including changes to the incomplete-event state.

```sh
python -m mma_future_scraper.cli retry-import-task \
  --cycle-id daily-2026-10-14 --cycle-task profiles-1
```

Rerun that task with its original arguments. Do not retry a task still running in
another process. The writer lock prevents a competing CLI reset. Do not edit a
sealed registry or overwrite an already published package.

For already completed runs, declare a cycle and register the exact current
outputs before finalizing:

```sh
python -m mma_future_scraper.cli record-import-run \
  --cycle-id existing-cohort --cycle-task events-1 \
  --run-dir "$MMAF_SCRAPER_DATA_DIR/latest"
python -m mma_future_scraper.cli record-import-run \
  --cycle-id existing-cohort --cycle-task profiles-1 \
  --run-dir "$MMAF_SCRAPER_DATA_DIR/latest"
```

Registration compares actual bytes with `latest`; an unrelated run folder cannot
stand in for the declared latest output. Reports are regenerated from the sealed
copy. The current dataset can be packaged without pretending it was freshly
scraped.

## Read the evidence report

Transport/results readiness, successful profile candidates and career evidence
are separate. A legacy profile may supply useful facts while its career needs
classification, exact links, scope or exhaustion evidence. Candidate readiness
does not grant publication or certify destination coverage.

A successful bounded event run is also not a claim that the listing scope is
complete. `run_manifest.json.coverage` records `batch_status`,
`listing_scope_complete` and the stop reason. Limits such as `max_event_fetches`,
`max_events` and `max_pages` leave listing coverage incomplete while preserving
the successfully captured event data.

The report counts parser versions, missing evidence groups, failed recorded
attempts, unrecorded historical attempts and the last merged batch. A failed new
fetch retains the old success content while recording its own time and reason.
The latest merge timestamp is not the observation date of every retained profile.

Exact bout identities connect two perspectives. Incompatible confirmed results,
participants, events or dates enter `review_conflict`, grouped by shared bout.
They are excluded from automatic source fetching. Missing source proof enters
`refresh_source_evidence`. Career verification still runs against the final
destination after all accepted perspectives are committed.

## Recover older profiles

New successful profile fetches retain a structured DOM snapshot in
`data/runs/<run>/profile_snapshots/`. The parser checks a redirected profile's
identity and captures the actual observation time. A professional section can
provide classification only with an explicit verified row boundary and proof.

```sh
python -m mma_future_scraper.cli prepare-import-recovery \
  --source-profiles "$MMAF_SCRAPER_DATA_DIR/latest/fighter_profiles.json" \
  --snapshots-dir /absolute/path/to/coherent/saved-snapshots \
  --output-dir output/recovery/cohort-1
```

This creates candidate reparsed profiles, a recovery report and a remaining
source queue atomically. It preserves the source file and observation dates,
binds each candidate to its original content and snapshot hash, and refuses
ambiguous duplicate snapshots. A different reparse at the same observation time
as stored success requires review; it is not silently treated as a new fetch.
The one exception is gender evidence: a profile that equals the stored one except
for `profile_summary.gender` and `gender_evidence`, where the stored one has
neither, completes the stored capture and resolves its open review hold.

For rows without recoverable DOM evidence, use a bounded targeted fetch:

```sh
python -m mma_future_scraper.cli enrich-fighter-profiles --from-queue \
  --queue-file output/recovery/cohort-1/source_enrichment_queue.json \
  --limit-fighters 20 \
  --cycle-id recovery-1 --cycle-task profiles-1
```

Begin the recovery cycle first and register its existing event output. The queue
does not reselect source IDs already attempted since that queue was generated,
so subsequent bounded batches advance. A later newly generated queue permits a
fresh retry of profiles still missing evidence. Existing browser, challenge and
source access limits continue to apply.

The 14 October legacy audit found zero eligible stored DOM snapshots for the
9,245 profiles. Those missing historical proofs require fresh source observation.
The synthetic recovery cohort demonstrates preserved observations and complete
evidence through the actual Python-to-PHP import, but is not a claim that the
legacy careers have been repaired.

## Refresh ageing ranking evidence (v1.8–v2.0 only)

From Formula v2.1 profile evidence no longer expires: a fighter without a new
fight keeps a verified career, and a new fight brings the profile in with the
regular event scrape. The queue below is needed only to keep a v1.8–v2.0 run
current.

Formulas v1.8–v2.0 keep a fighter in the main ranking only while their
whole-career profile evidence is at most 30 days old at calculation time
(`FormulaV18::MAX_VERIFICATION_AGE_DAYS`); otherwise they move to the
provisional list with `career_verification_stale`. The strict daily queue only
follows new or changed events, so a ranked fighter who does not fight for a
month would never be re-scraped. Before preparing the daily fighter queue, build
a refresh queue from the site's public rankings API and pass it to
`prepare_fighters.py`:

```sh
python -m mma_future_scraper.cli build-ranking-refresh-queue \
  --site-url https://mma-future-dev.tldteam.com \
  --min-age-days 20 --limit 60 \
  --output "$MMAF_SCRAPER_DATA_DIR/latest/ranking_refresh_queue.json"
python output/safe-scrape/prepare_fighters.py \
  --enrichment-queue "$MMAF_SCRAPER_DATA_DIR/latest/ranking_refresh_queue.json"
```

The command only sends GET requests to
`/wp-json/mma-future/v1/rankings` (main and `view=provisional`, 50 per page).
It selects fighters whose `scoring_assessment.verified_at` is older than
`--min-age-days` or missing, oldest first, up to `--limit`, and writes an
`mmaf_source_enrichment_v1` document with `refresh_source_evidence` /
`professional_mma_career` items. Fighters without a numeric Tapology URL are
skipped and listed under `invalid_source_urls`. `--tracking-decisions` applies
the same `opponent_only`/`paused` policy as the regular queue. A failed page,
a changed ranking run or a short page aborts without writing a partial queue.
With daily runs, the 20-day threshold and 60-per-day limit leave ten days, up
to 600 profiles, to refresh fighters verified on the same day before they reach
the 30-day limit; raise `--limit` for a larger cohort.

## Import on staging

1. Open **MMA Future → Import → Setup**. Check schema, extensions, private
   storage, worker heartbeat, backup space and account bytes/inodes. If capacity
   evidence is stale, enter actual current cPanel usage and limits in the provided
   form. The system records a fresh observation only after valid values are saved.
2. Select `package.zip`. Package validation and the dry-run start automatically.
   Review source evidence and the proposed changes, then select **Start import**.
3. Follow each phase's actual units: package batches, prepared profiles, verified
   careers and calculated fighters. Closing the page does not stop the worker.
   Pause takes effect between committed units; Resume uses saved checkpoints.
4. Download the final report and source enrichment queue. New/changed raw
   snapshots and profiles with applied fact fields have separate counters.
   Review conflicts and the inactive ranking draft separately.

The managed supervisor uses `mmaf background work --seconds=35 --memory-mb=256`.
One WordPress bootstrap handles multiple existing atomic units. The loop checks
time, memory, step budget and release/pause flags between units, and yields to
existing shared locks. It reports phase duration, query count and peak memory.
It does not guarantee that an individual backup fits the loop's elapsed budget;
backup creation retains its existing dedicated lock and consistency checks.

Statistics are calculated from a frozen input revision. When canonical data
changes before the import's generation finishes (an import held for attention,
a reconcile run in between), the generation is cancelled and a new one starts
from the current data, at most three times per import; `stats_restarts` in the
job's technical details counts them.

The final audit compares protected data with the baseline taken after the
backup. A fighter flag that the ranking disposition is allowed to change
(`is_public`, `is_rankable`, `status`, `rankability_status`, tracking fields)
can also carry manual provenance, for example a `rankability_status` an admin
verified long ago. The audit then puts the baseline value of each approved
disposition change back and requires the manually protected data to match the
baseline exactly; any other manual change still stops the import.

The pre-import backup is one unit and grows with the database, so the supervisor
gives the worker 30 minutes before it treats the process as hung (notifications
keep 120 seconds). A backup process that dies leaves `writes-paused.flag`
behind, which refuses every write, sign-in and `wp` command. The supervisor
lifts that barrier on its next run when nobody holds `deployment.lock` and no
`maintenance.flag` exists; a failed release keeps both and is left alone.

## Backups and restore verification

Each backup verifies readable SQL, gzip CRC/size, SHA-256, table/row metadata,
ranking baseline and locally managed media. A full isolated restore is a separate
check. Setup displays the latest recorded successful restore.

After schema/backup-format changes, and at least monthly, run the supported
verification command with the private runner configuration and a newly prepared
empty dedicated verification database:

```sh
python3 ops/verify-import-backup.py --config /private/operations/config.json \
  --job-id 123 --media-dir /private/operations/verification-media-123
```

The configuration must have mode 600 and a `verification` target accepted by the
existing restore engine. The command binds the requested import backup to its
private catalog, uses the existing supervisor/restore locks, restores SQL and
media without WordPress/email/cron, verifies rows/rankings/media, and updates the
restore evidence. It refuses a populated verification database and does not
create or clear one. Existing verified retention rules and import holds continue
to apply. A fresh capacity observation is required for filesystem work.

## Optional delta packages

First complete a full import with this release and download its final report.
Imports completed before receipt support require one new full import. Then:

```sh
python -m mma_future_scraper.cli finalize-import \
  --cycle-id next-cohort --output-dir output/import-ready \
  --base-receipt /absolute/path/to/completed-import-report.json
```

Delta selection uses the receipt's acknowledged input hashes, not `changes.json`.
The backend verifies destination, base job/hash, schema, policy/formula and current
canonical revision before writes. Missing/expired receipts, changed rules or a
changed destination require a full package. A source deletion does not delete a
canonical record. Whole changed events remain intact, preserving existing partial
event protection. An identical input can produce a valid empty delta.

Unchanged careers are reused only when both source content and canonical context
match, including shared bouts, participants, identity bindings and manual facts.
Statistics are reused only with unchanged calculation inputs, the same site date,
current rules and complete fighter coverage; otherwise the existing coalesced
generation produces one inactive draft.

## Verification

CI runs scraper regressions and shared URL/digest fixtures, builds the actual
parser/cycle ZIP, imports it into an isolated database and verifies both career
perspectives, receipts/deltas, context invalidation, progress counters, worker
budgets and capacity validation. Existing manual/ranking protection and restore
tests remain enabled. Production data and credentials never enter the fixtures.
