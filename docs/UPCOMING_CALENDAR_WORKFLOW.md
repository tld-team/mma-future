# Upcoming event calendar

The calendar lane is intentionally separate from canonical results, statistics, fighter tracking, and live rankings.

## Collect and export

Run from `dev-tools/scraper` with the project environment active:

```bash
python -m mma_future_scraper.cli scrape-upcoming --days 30
python -m mma_future_scraper.cli export-upcoming-bundle --output output/upcoming-YYYYMMDD.zip
```

`--days` is inclusive of today and accepts 1–30 (default: 30, the maximum window the WordPress importer accepts). The default timezone is `Europe/Belgrade`. The scraper writes isolated state to `data/upcoming`, uses the shared professional-MMA and promotion classifiers, and preserves the last successful export when a run is blocked or incomplete.

Tapology usually shows a Cloudflare check ("Just a moment…") to headless browsers, and the run then fails with `cloudflare_challenge_not_cleared`. Run headed with a persistent browser profile instead:

```bash
python -m mma_future_scraper.cli scrape-upcoming --days 30 --headed --browser-channel chrome --browser-profile-dir data/browser_profile/calendar-chrome
```

`--browser-channel chrome` uses the installed Google Chrome, so no Playwright browser download is needed (and a newer Playwright package can no longer fail with "Executable doesn't exist").

With `--headed` the scraper waits up to 600 seconds (`--wait-for-manual-challenge SECONDS`) for the check to be completed in the visible window, then continues automatically. `--pause-on-manual-challenge` waits for ENTER instead. The profile keeps the Cloudflare clearance, so later runs are usually not challenged.

The ZIP contains `mmaf_upcoming_v1` data, actual coverage, a run manifest, and a transport manifest with SHA-256 checksums.

## Import and edit

1. Run the additive schema migration: `wp mmaf system migrate`.
2. Open **MMA Future → Kalendar → ZIP import**.
3. Upload the package and review new, changed, unchanged, stale, protected, and review items.
4. Confirm the import. Repeating the same package is idempotent.

Manual events and bouts can be added from **Dodaj događaj**. Imported source values and editorial overrides are stored separately. Empty overrides, hidden rows, and manual bouts survive later source refreshes. Exact Tapology fighter identities may link to existing fighters, but names alone never create a match.

## Public output

Use the ACF block **Kalendar događaja** or the `[mmaf_event_calendar]` shortcode. Public routes are:

- `GET /wp-json/mma-future/v1/calendar`
- `GET /wp-json/mma-future/v1/calendar/day`

Supported timezone values are limited to the selector shown by the block (`CalendarService::timezones()`); anything else falls back to `Europe/Belgrade`. The server-rendered month and day remain usable without JavaScript.

### URL parameters

| Parameter | Format | Effect |
| --- | --- | --- |
| `calendar_month` | `YYYY-MM` | Month shown in the grid. When it is missing and `calendar_date` is set, the date's month is used. |
| `calendar_date` | `YYYY-MM-DD` | Selected day. |
| `calendar_tz` | one of the selector's zones | Time zone for days and start times. When present, the zone saved in the browser does not replace it. |
| `calendar_page` | integer | Three-event fallback page; the previous/next links preserve the date and time zone. |
| `calendar_event` | event id | Opens that event (see below). Takes precedence over `calendar_page`. |

### Deep link to one event

Notification emails link to one event with:

```
{calendar page}?calendar_month=YYYY-MM&calendar_date=YYYY-MM-DD&calendar_tz={zone}&calendar_event={event id}#mmaf-event-{event id}
```

Every event card has the stable id `mmaf-event-{event id}`, both server-rendered and loaded later. When `calendar_event` names an event on the selected day, the server renders the three-event page that contains it, with that card open and marked `is-target` (a red outline). The browser scrolls to it from the `#mmaf-event-…` fragment; the script does too, below the sticky header. The linked card stays open while the reader opens other cards or uses “Show fewer”, until the reader closes it; from then on it behaves like any other card (one open at a time). Choosing another day, month or time zone removes `calendar_event` and the fragment from the address bar. If the day no longer lists the event (moved or cancelled), a short note says so. A link to an event that has already taken place opens its results card.

## Past days and results

Past days stay on the calendar. A past day that listed events is selectable and recessed (slate background, slate event count; red marks only what is still ahead); a past day without events stays disabled. The legend calls it “Past · results”. History starts with the first calendar import: calendar rows are never deleted, so every event ever imported is shown. Results from before the calendar existed are not part of the calendar.

A past card shows its result state where an upcoming card shows its start time, “View results” instead of “View fight card”, and per bout the winner (full weight and a W mark; the loser is muted) and the outcome (“KO/TKO (Punches) · R2 · 3:14”, “Draw · Decision (Split)”, “No contest”, “Cancelled”). Reminders are not offered; Follow stays. A postponed card did not take place on its day, so it shows “Postponed” and no result state.

Results are not scraped or stored by the calendar. `Services/Upcoming/Results.php` joins them on every read of a past day from the canonical lane that the regular results import fills, so a result appears as soon as that import finishes and a later correction replaces it the same way. Only an exact chain counts:

1. the calendar bout's `source_bout_id` is the Tapology source of exactly one live canonical bout (`bout_sources`, `source_type='tapology'`);
2. that bout is `valid`/`completed` with a `win_loss`, `draw` or `no_contest` result;
3. the winner is placed on the calendar bout's side by Tapology fighter id, else by canonical fighter id, and the loser lands on the other side.

Names and the A/B order are never used. A bout the results import left out because the event evidence (`event_sources.raw_payload` → `event_coverage`, current parser only) marks it cancelled shows “Cancelled”. A canonical bout of the same event (matched by `source_event_id`) that the announced card did not list is added at the end as “Not on the announced card”, with its result.

| Event state | When | Card says |
| --- | --- | --- |
| `final` | every listed bout has a result or is cancelled | Final |
| `partial` | some bouts have results | Results incoming; after 14 days “Partial results” |
| `pending` | no results yet, fewer than 14 days after the event | Result pending, with a note that results appear once confirmed |
| `none` | no results 14 days after the event (`Results::NO_RESULT_AFTER_DAYS`) | No result recorded |

A bout without a result says “Result pending”, or “No result recorded” after 14 days. Expected gaps: results arrive only after the operator's results scrape and import (the planner reads 10 event pages per run and looks back 30 days); hand-added events and `local_` ids never get results; bouts dropped on fight night and absent from the evidence stay without one; a corrected result on Tapology (for example a win overturned to a no contest) reaches the calendar only after that event is scraped again (`--force-recheck-event`), because complete events are not re-read.

**MMA Future → Kalendar → Rezultati na čekanju** lists past calendar events of the last 30 days whose results are not complete, oldest first, with the Tapology event id to recheck. It only reads.

To measure coverage on a live database (read only):

```bash
wp eval-file tests/integration/measure-calendar-results.php 30
```

It reports how many past events and bouts have a Tapology identity, a canonical counterpart and a shown result, why the rest have none, whether partial events received results, and the delay from the event day to the stored result.

## Verification

```bash
pytest -q dev-tools/scraper/tests/test_upcoming_calendar.py
wp eval-file tests/integration/verify-upcoming-calendar.php
php tests/integration/verify-calendar-results.php
```

`verify-calendar-results.php` (run in CI) builds a canonical event and its calendar card, then checks the join: winners placed across swapped roles, a draw, a result under review kept pending, a cancelled bout from the evidence, a bout added after the announcement, the event state, and that reading changes nothing.

The integration test verifies preview classification, idempotency, preservation of manual values and intentionally empty fields, manual events outside coverage, and unchanged canonical fighter/event/bout/ranking counts. It removes its isolated fixture rows when finished.

## Compact calendar UI

At desktop widths (1024px and above), the 360px calendar sits beside the daily schedule. Each date shows its event count; the legend explains the day states (past with results, covered, partly covered, schedule may change for hand-added events, pending, today, selected). The initial response contains at most three collapsed event summaries; “Show more” fetches the next three through the existing day API (`page`, `per_page=3`, `total`). The page size is defined once, in `Renderer::PAGE_SIZE`, and reaches the script as `data-page-size`. “Show fewer” restores the first three. One fight card opens at a time, apart from a deep-linked card the reader has not closed yet.

An event summary shows the promotion, title, start time, venue and location (once), the number of bouts and a “Postponed” badge for postponed events. Each bout row lists the two fighters (profile link, else Tapology) with a Follow button beside each fighter on the MMA Future ranking (`followable` in the day response; a linked fighter off the ranking gets a hidden button that only his existing followers see, to unfollow; see `docs/notifications.md`, “Who can be followed”), the weight class below, and “Remind me” on the right; on narrow screens the reminder wraps below. For a signed-in reader, `notifications.js` reads the active reminders (`GET …/notifications/reminders`) and shows those buttons as “Reminder set”; pressing it again cancels the reminder. Colours come from the `--cal-*` custom properties in `event-calendar.css`; the theme's dark mode (`color-scheme.css`) only sets those properties. Date/month/time-zone changes reset the list and invalidate previous requests. A failed additional page preserves the current list and can be retried.

The native details controls and previous/next page links work without JavaScript. Browser storage is optional. Calendar CSS/JS asset versions include their file modification times so a release does not reuse stale cached assets.

Run the database-free renderer/DOM regression suite (PHP 8.2+ and Node 18+):

```bash
npm --prefix tests/frontend ci
npm --prefix tests/frontend test
```

Set `MMAF_TEST_PHP` to the PHP executable when it is not on PATH. The fixture is synthetic, does not bootstrap WordPress, and is excluded from deployment with the rest of `tests/`. For a local visual preview, run `php -S 127.0.0.1:8098 -t tests/frontend` and open `/fixture.php`; its typography stylesheet uses the existing `mma-future.local` site. Days 1–7 cover 0, 1, 3, 4, 19, 23 events and incomplete coverage; every third event (502, 505, …) is postponed. Today is the 5th, so days 1–4 are past: May 2 is final with a bout added after the announcement, May 3 has no results after 14 days, and May 4 has final, pending and partial cards. `nojs=1` omits the calendar script, `theme=dark` previews dark mode, and `calendar_event=507` previews a deep link.
