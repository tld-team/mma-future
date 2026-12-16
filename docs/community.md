# Community runbook

Community turns a reader account into an identity: a public profile and a Fan Top 10 that feeds the fan ranking, then credibility levels and article comments in later releases. The module lives in `wp-content/plugins/mma-future-data-engine/includes/Services/Community/`. It is additive and off by default; with the switch off the site behaves exactly as before (`tests/integration/verify-community-off.php` holds that line).

## Switches

```php
define('MMAF_COMMUNITY_ENABLED', true);
```

Put the line **above** `/* That's all, stop editing! */` in `wp-config.php`, as the boolean `true` (not `'true'`). The area switches in the admin do nothing until it is set; while it is missing, **MMA Future → Community** says which condition below is not met.

Community is on only when all of these hold: the constant is `true`, the schema has reached `1.20.0`, and reader accounts (`MMAF_NOTIFICATIONS_ENABLED`) are on. The filter `mmaf_community_feature_enabled` can override the result.

Each area is switched separately, so a later area can be deployed dark and enabled after it has been checked on staging. Use the checkboxes under **MMA Future → Community → Oblasti**; they store the `mmaf_community_areas` option (default `["profiles"]`), which WP-CLI can set too. Choosing an area that needs profiles switches profiles on with it. The `mmaf_community_area_enabled` filter still has the last word.

```bash
wp option update mmaf_community_areas '["profiles","fan"]' --format=json
```

| Area | What it turns on |
| --- | --- |
| `profiles` | Profile form, public profile, account tabs. On by default once the feature is on. |
| `fan` | My rankings (the official men's and women's Top 30, each extendable to 100, any number of private lists, the poster), the Fans view of the rankings page, the fan-rank tag on fighter pages. Off until listed in the option. |
| `reputation` | XP, Scout levels and the octagon badge on profiles; with `fan`, props on Top 10 lists. Needs schema `1.21.0`; off until listed. |
| `comments` | The discussion under each article, with up and down votes and reports. Needs schema `1.21.0`; off until listed. |

## Release sequence

1. Deploy the code with the constant absent. Routes exist but answer 404; nothing else changes.
2. The release runner migrates to schema `1.20.0` (`wp mmaf system migrate`). **The next scraper import after a schema change must be a full package**: a delta whose base was exported under the old schema is refused.
3. Define `MMAF_COMMUNITY_ENABLED` on staging (and add `fan` to `mmaf_community_areas` for the Top 10) and check: sign in, open `/account/` (tabs appear, notifications unchanged), `/account/profile/`, save a profile, upload and remove a photo, open `/fan/{handle}/` signed out.
4. Enable production separately.

To turn everything off again, remove the constant. Data stays in place.

## Schema 1.21.0

| Table | Purpose |
| --- | --- |
| `mmaf_fan_list_ratings` | Props: one rating (1 Solid, 2 Sharp, 3 Elite) per reader per list, unique on `(list_id, rater_user_id)`. |
| `mmaf_rep_events` | One-off XP awards, unique on `(user_id, dedupe_key)`, so an award is stored once however often its trigger fires. |
| `mmaf_comment_votes` | Empty until comments arrive; created now so that release needs no migration. |

Only the `reputation` area waits for this schema (`Config::REPUTATION_SCHEMA_VERSION`). Profiles and the Top 10 keep working between the deploy and the migration. **The next scraper import after this migration must be a full package.**

## Schema 1.20.0

| Table | Purpose |
| --- | --- |
| `mmaf_profiles` | One row per reader: handle, display name, bio, social usernames, photo path, status, cached credibility points. |
| `mmaf_fan_lists` | One list per reader and board. Created empty in this release so the Fan Top 10 release needs no migration. |
| `mmaf_fan_list_items` | The ten positions of a list. |

Every table has a surrogate `id` and named unique keys (one profile per user, one owner per handle, one fighter per position). The migration verifies those keys, and `tests/integration/verify-community-schema.php` checks that a second migration has nothing left to change.

## Identity rules

Reader sign-in names are derived from the email address, so they are never printed. A profile is identified only by its `@handle` and display name.

- **Handle**: 3–20 characters, `a–z`, `0–9`, `_`, at least one letter. Reserved words (`admin`, `staff`, route names, anything starting with `mmafuture`), other readers' handles and the names of published fighters are refused. Add site-specific reserved handles with the `mmaf_community_reserved_handles` filter.
- **Changing a handle**: the first handle can be corrected once straight away; after that a change is allowed every 90 days (`mmaf_community_handle_change_days`).
- **Display name**: up to 40 characters. Readers cannot use names that read as the site or its staff.
- **Bio**: plain text, up to 280 characters. It is escaped on output and never auto-linked.
- **Social links**: Instagram, X, YouTube, TikTok, Facebook. Readers enter a username or paste their profile link; only the username is stored and the URL is composed by the site, with `rel="nofollow ugc noopener"`.

## Photos

The uploaded file is never kept. It must be a JPG, PNG or WebP of at most 2 MB (`mmaf_community_avatar_max_bytes`) and 24 megapixels; it is decoded with GD, cropped to a 256 px square and written as `uploads/mmaf-avatars/{random}.webp` (JPG where GD has no WebP). That drops EXIF data. Photos are plain files, not Media Library attachments.

Wherever WordPress prints an avatar for a reader, it uses this photo or a local placeholder, so no Gravatar request (a hash of the reader's email) is made. Staff avatars are untouched.

## Getting a new reader to a profile

Every sign-in lands on `/account/` by default, which is about email notifications. So:

- **After registering** with email and password, a reader who came with no destination of their own is sent to `/account/profile/` instead (`mmaf_account_registered_return_to`). A destination they brought, such as the fighter they wanted to follow, is kept.
- **On `/account/`**, a reader without a profile sees a "Set up your profile" invitation under the tabs. This also reaches readers who registered with Google.
- **On `/account/my-rankings/`**, a new account is told when its picks start to count (see "Which lists count" below), so a first save that does not move the fan ranking yet does not look broken.

## Routes and caching

| URL | What it is |
| --- | --- |
| `/account/profile/` | The reader's own form. Signed-out visitors are sent to `/login/`. |
| `/account/my-rankings/` | The reader's lists (`fan` area); `?list=female` opens the women's list, `?list=lightweight-2` a private one. `/account/top-10/`, the address before 2.26.0, redirects here. |
| `/fan/{handle}/` | The public profile. Hidden or unknown handles answer 404. |

Both are excluded from page caches and marked `noindex` for now. The public profile prints only the profile itself; the "Edit profile" link is revealed by the script for its owner, so the page can be cached later without change.

The script reads the session (`admin-ajax.php?action=mmafc_session`) with a **GET** and takes its REST nonce from there. This must stay a GET and must not be renamed to start with `mmaf_`: admin POSTs with that prefix pass through the canonical write guard and are refused while an import or calculation runs. For the same reason the moderation form posts as `mmafc_profile_moderate`. Community code never takes the canonical write mutex.

Rewrite rules are registered on `init` at priority 9 and flushed once per `Routes::REWRITE_VERSION`, because the account routes flush from their own `init` callback at priority 10.

REST (`mma-future/v1/community/…`, signed-in reader, own data only): `GET|POST profile`, `GET profile/handle?value=`, `POST|DELETE profile/avatar`, `GET|POST lists/{board}` (`fighter_ids`, `revision`; `board` is `male`, `female`, a division, or `{category}-{n}` for a private list the reader has created; anything else answers 404), `POST lists` (`category`, optional `name`: a new private list), `POST lists/{board}/rename` (`name`) and `DELETE lists/{board}` (private lists only; an official list answers 400), `POST lists/{board}/confirm` ("still current", official lists only). `GET|POST top-10` is kept for one release as an alias of `lists/male`. Validation errors answer 400 with `data.fields` keyed by form field. `GET fan-scores?fighter_ids=` is public and may be cached for a minute.

During a backup or release, writes answer a plain-text 503. The form explains that, keeps what was typed and can be saved again.

## Fan lists and the fan ranking

A reader's lists on `/account/my-rankings/`, each of up to 100 fighters (2.27.0):

| List | `board_key` | Scores | On the public profile |
| --- | --- | --- | --- |
| Men's Top 30 (official) | `male` | places 1–30 | yes |
| Women's Top 30 (official) | `female` | places 1–30 | yes |
| Private lists, any number | `{category}-{n}`: `lightweight-2`, `male-1`, … | no | no |

**Official lists.** Every reader has exactly two: a men's and a women's. Each may run to 100 fighters, but only its first 30 places (`FanLists::OFFICIAL_SIZE`) are the official Top 30: they earn points and are what the fan ranking counts. Places 31–100 are the reader's **extended list**. The editor puts a divider under place 30 ("Extended list. Places 31–100 don’t count toward the fan ranking"), shows the rows below it smaller and without points, and says above the list that only places 1–30 count; the total reads "30 official + 12 extended". An official list cannot be renamed or deleted, only saved empty.

**Private lists.** As many as the reader likes, each in one **category** (all men, all women or one of the twelve divisions) and with a name of up to 40 characters ("Prospects to watch"); left unnamed, a list is called after its category ("Lightweight list", then "Lightweight list 2"). Several lists may share a category. They earn nothing and are never shown to anyone else. `FanLists::create()`, `rename()` and `delete()` manage them; a save cannot start one, so `create()` is the one place that counts them. `FanLists::PRIVATE_MAX` (100, filter `mmaf_community_private_lists_max`, 1–1000) is a guard against scripts, not a limit readers are meant to meet, and creating is limited to 30 an hour.

**No schema change.** A private list is an ordinary row in `mmaf_fan_lists` whose `board_key` is `{category}-{n}` (n from 1, numbered per reader and category). The standings query matches `male` and `female` exactly, so a private men's list (`male-1`) can never score. Names are kept in the user meta `_mmafc_list_names` (board key => name) and are removed with the list, with the account, and by the erasure tool. A division key on its own (`lightweight`) is the single division list of 2.26.0: still a private list, shown with the others, and it can be renamed or deleted like them. `MMAF_DB_VERSION` stays `1.21.0`.

Divisions may be mixed freely on the men's and the women's list. A fighter can be added to a list only while the official board of the list's category lists them (`FanLists::allowed()`); the official men's division boards are not split by gender, so a division list is also held to its gender's board and the editor's field leaves the others out (`field.exclude`). The editor's field is that category's official board (`field.board`), whatever the list's own key. A fighter already on a list stays there after leaving the official ranking: greyed, with the reason ("Signed with the UFC"), no points, and left out of the poster. The official ranking changes only through activation, so a fighter who signs with the UFC keeps scoring, and can still be added, until the next activation leaves him out. If they come back into the ranking they score again from the same place. Only the list's own positions are stored; the rest of the field is the official order.

The public profile shows the two official lists, each marked "Official list" with the line "Places 1–30 count toward the fan ranking": places 1–10 as a fight card (#1 as the main event, #2 and #3 as co-main events, each with its distance from the official rank: ▲ higher, ▼ lower, = the same), places 11–30 behind "Places 11–30", and anything deeper behind its own, quieter "Extended list: places 31–N, not counted in the fan ranking". Private lists never appear there. Props are given to the reader's rankings as a whole and sit above both lists. The profile photo sits in an octagon coloured like the reader's level.

**Points.** Stored and summed as whole hundredths, shown with two decimals:

| Places | Points |
| --- | --- |
| 1–10 | 2.75, 2.42, 2.15, 1.93, 1.75, 1.60, 1.48, 1.39, 1.32, 1.27 |
| 11–21 | 1.22, 1.17, 1.12, 1.08, 1.04, 1.00, 0.96, 0.92, 0.88, 0.85, 0.82 |
| 22–30 | (101 − place) / 100: 0.79 down to 0.71 |
| 31–100 | nothing: the extended list |

A full Top 30 hands out 35.87 points. Places 1–30 are worth what they were in 2.26.0; only the small tail below 30 (0.70 down to 0.01) is gone, so a list saved before 2.27.0 needs no conversion: its first 30 places keep counting and the rest becomes its extended list. A fighter picked only below place 30 is not in the fan ranking and is not counted as "on N lists". `mmaf_community_fan_points` takes a list of 30 values in hundredths (a list of 100 from 2.26.0 is read for its first 30); any other length (such as the ten values of earlier releases) is ignored. A fighter's fan score is the sum over the Top 30 of every counted list of their gender; ties fall to more first places, then more lists, then the better official rank.

**No stored totals.** The standings are one `GROUP BY board_key, fighter_id` over the first 30 positions of `mmaf_fan_list_items` for the two official lists, cached through `PublicCacheService` under the `mmaf_fan_revision` option, which every save of a scoring list rotates (private lists do not). So the standings follow each save, cannot drift from the lists, and need no recalculation when an account is removed, a reader is excluded or a fighter leaves the ranking. Saving a list does **not** rotate `mmaf_public_data_revision`: that would purge the whole page cache on every save.

**Which lists count.** A men's or women's list counts when its owner is a reader with a confirmed email (staff can keep lists; they are stored as `unlisted`), the account is old enough, the reader's profile is neither hidden by a moderator nor marked `shadow`, and the list was saved or confirmed within the last year. A fighter is ranked only while the official ranking would list them.

- **One year.** A list not saved or confirmed for 365 days (`mmaf_community_fan_stale_days`, 30–3650) stops counting until its owner saves a change or presses "My list is still current" (`POST lists/{board}/confirm`, which moves `updated_at` and leaves the revision alone). The editor warns 30 days ahead. Nothing runs on a schedule: the rule is part of the standings query, whose cache lasts five minutes.
- **Account age.** 24 hours by default, set under **MMA Future → Community → Fan ranking** (option `mmaf_community_fan_min_account_hours`, 0–720; the filter of the same name still has the last word). The same rule applies to giving props. Set it to 0 on staging to see a fresh test account's list at once.
- **Waiting lists are shown.** The standings also count the lists that only wait for their account's age (`waiting`, with `next_counts_at`) and those left out as more than a year old (`stale`), so the Fans view says "2 more lists from new accounts start counting in 9 hours" instead of looking empty.
- **The stored status follows the account.** `active` / `unlisted` is written on save and again whenever the reader's `_mmaf_email_verified` meta or role changes (`FanLists::restamp()`), for every list of the reader. Lists saved before 2.23.0 are repaired once with **Proveri liste ponovo** on the admin page (`FanLists::restamp_all()`).
- **Why a list does not count** is answered in one place, `FanLists::standing()`: `counts`, `waiting`, `no_list`, `private`, `staff`, `email`, `hidden`, `shadow`, `recheck` or `stale`. The admin page shows it per profile (men's and women's list) and for accounts that keep a list without a profile; the editor shows the reader only what they can act on (`email`, `staff`, `stale`, `private`), never a moderator's decision.

**The Fans view.** The men's board by default, then the women's and each division; the overall and age boards still answer by URL but are not in the switch, because they would compare points from two different sets of lists. The fans' Top 10 is a fight card (#1 large, #2 and #3 side by side, then 4–10), each with points, a bar measured against the leader, on how many lists and as how many #1 picks, and the distance from the official rank; places 11–30 follow as rows ("The chasing pack"). Nothing deeper is shown: past 30 the order rests on a handful of lists.

**Boards.** A fighter has one fan score, within their gender. A division view is its gender's standings narrowed to the fighters on that official board and renumbered.

**Saving.** One transaction: lock the list row, compare the revision, replace the positions in one multi-row insert (keeping `picked_at` for fighters that stay), advance the revision. A save from an older copy answers 409 and the editor offers to reload; an unsaved order is kept in the browser per list (`mmafc-list:{board}:{key}`) and restored after a reload or a switch between lists. An unsaved order on a private list is kept the same way, and dropped when the list is deleted. The editor shows the picks and one open place after them; it works with buttons and keys (arrows by one, Page Up and Page Down by ten, Home and End); dragging is an enhancement built on pointer events, with no third-party library.

**Converting the Top 10 of earlier releases.** Until 2.26.0 a reader had one mixed list (`board_key = overall`). On `init`, `FanLists::maybe_convert()` splits up to 200 of them per request under a MySQL lock, each in its own transaction, until none are left, then sets `mmaf_fan_lists_layout = 2` and stops costing anything. The list row is re-keyed to the gender with more picks (keeping its id, so props given to it stay), the other gender's picks move to a new list with the same status and dates, positions are renumbered and `picked_at` kept. A reader who opens the editor or saves first has their own list split on the spot. If the reader already saved a new list of that gender, theirs wins. Running it again changes nothing; the admin page shows how many are left and has a button to split them at once. No schema change: `MMAF_DB_VERSION` stays `1.21.0`.

### The poster

"Create your poster", beside the list's title in the editor, is a button whose mark is the poster in miniature; its second line says whether there is a poster to make ("Your ranking, ready to post anywhere", "Save your changes first", "Save a list to make your poster"). The wording says "poster" at every step (button, panel, "Create poster", "Your poster is ready."), never "image". It opens a panel right under the title (so it is not below a list of a hundred rows), with its own close button, and the note shown after a save offers it too. The panel draws the reader's **saved** list (Top 10, 30, 50 or the whole list; sizes longer than the list are switched off) on a `<canvas>` in the browser (`assets/community-poster.js`, no server work, no library) and offers it as PNG or JPG, and through the system share sheet where `navigator.canShare({ files })` allows it. Every list can be pictured at every length: the official Top 30, the whole extended list, and each private list. A private list the reader has named is titled by that name ("Prospects to watch", with "Top 12 · by @handle" under it; a long name is set smaller before it is cut), and its file is named after it. Up to ten fighters make a 1080×1350 card with portraits; more make a 1080×1920 story in two columns (portraits down to 30, division and record down to 50, names only beyond). Every poster has the MMA Future logo in the header, as a faint watermark and in the footer corner, the title ("Men’s Top 30"), "FAN RANKING · NOT OFFICIAL", "Personal fan ranking by @handle" (or the account name without a profile), "Not the official MMA Future ranking", and the date and time it was made with the site's host. Fighters no longer ranked are left out and the rest renumbered. The logo is the theme's `logo-dark.png`, or the `mmaf_dark_logo` theme setting, or `mmaf_community_poster_logo_url`; portraits load with CORS and are simply left out where the image host does not allow it, so the canvas can always be exported. The editor turns the button off while there are unsaved changes, so the picture always matches what is stored.

### Where the theme calls in

Three guarded calls, each a no-op while the `fan` area is off, so the official ranking renders exactly as before:

| Theme file | Call |
| --- | --- |
| `inc/public-render.php`, `mmaf_render_rankings()` | `FanBoard::requested()` and `FanBoard::render()`: the Fans view replaces the official section for `?mmaf_ranking=fans` |
| `template-parts/integration/all-rankings.php` | `FanBoard::source_toggle( 'official' )`: the Official / Fans switch |
| `template-parts/integration/fighter-hero.php` | `FanBoard::chip( $fighter_id )`: a hidden placeholder the script fills with "Fan rank #N" |

The Fans view is rendered by the plugin with plain links for division and page, and is never page-cached. The theme's own ranking templates, script and stylesheet are unchanged, so the theme needs no rebuild. Fighter pages stay cached: the tag is filled from the public `fan-scores` route.

## Credibility: XP, levels and props

`XP = earned points + tenure`. Earned points are cached in `mmaf_profiles.rep_points` and recalculated from the stored facts whenever they change, so the cache cannot drift; tenure is added when read.

| Source | XP |
| --- | --- |
| Complete profile: photo, bio and a display name other than the handle | +10, once |
| First full Top 10 | +15, once |
| Props on your Top 10: Solid / Sharp / Elite | +1 / +2 / +3 per reader; they can change or withdraw it |
| A comment (with the `comments` area) | +1, at most three a day |
| Votes on your comments | the comment's score, between −5 and +25 per comment |
| Tenure | +10 for every full three months since registration, at most 80 |

Levels: 1 Spectator 0 · 2 Spotter 25 · 3 Scout 100 · 4 Senior Scout 300 · 5 Head Scout 750 · 6 Matchmaker 2000 · 7 Oracle 5000. Earned points never go below zero. Tenure alone cannot reach Scout.

**Badge.** An inline SVG octagon (`Badge::svg()`): the level number in the middle, and one side lit for every eighth of the way to the next level. Steel for levels 1–2, brand blue for 3–6, gold for Oracle. It shows on the public profile (with the XP bar) and on the reader's own profile form, with where the XP came from.

**Props.** A reader gives props to another reader's Top 10 from their public profile, where the control sits beside the list's title. Only readers at level 2 or above whose account is older than the account-age rule may give them (a complete profile and a full Top 10 are enough), never to their own list, at most 30 changes an hour. Staff accounts neither give nor receive props. The totals are printed in the page; the viewer's own rating and the controls are loaded by the script.

**Awards that existed before levels** are granted the next time the reader saves, opens their profile form or the `reputation` route.

REST (`mma-future/v1/community/…`): `GET reputation` (the signed-in reader's level and breakdown); `GET props?handle=` (public totals, plus the viewer's rating and whether they may rate); `POST props` (`handle`, `value` 1–3); `DELETE props?handle=`. A refused rating answers 400 with the reason in `data.fields.props`.

## Comments

The discussion under an article is ordinary WordPress comments, so **Comments** in wp-admin moderates them as before and `comment_count` (used by Trending) keeps counting. The article prints only an empty section (`Comments::shell()`, one guarded call in the theme's `single.php`, an empty string while the area is off); `community-comments.js` loads the thread from REST, so nothing per-reader is in the cached article.

- **Who writes.** Readers with a profile, and staff. Other fans see the handle, display name, mini level badge and a link to the profile; staff show their WordPress name with an "MMA Future" tag. Plain text, up to 2,000 characters. Older anonymous comments are not shown in the discussion; they stay in wp-admin.
- **Signed out.** Anyone can read the discussion, scores and folds included. Up and down votes, Reply and Report stay visible and take a signed-out visitor to sign-in (`login_url`, which returns them to the article's discussion); nothing is sent to the server. The payload's `signed_in` tells the script which.
- **Visible at once.** WordPress's own disallowed-words check still applies. Replies nest two levels; an answer to the deepest level joins that conversation.
- **Votes.** Up for anyone who can comment, down from level 2. One vote per account per comment, changeable; none on one's own comments. A comment's score is cached in comment meta `_mmafc_score`, counting only votes from accounts that are not hidden or excluded.
- **Holding for a moderator.** Three reports from different accounts, or a score of −5, set the comment to pending. A score of −3 or lower starts folded.
- **XP.** +1 per comment, at most three a day; each comment's votes count toward its author between −5 and +25. A comment that leaves the discussion takes its +1 with it, and its votes stop counting.
- **The core form is closed.** While the area is on, `wp-comments-post.php` and `POST /wp/v2/comments` refuse everyone who cannot moderate comments.
- **Sorting.** Best (score, then newest) or New. Replies always read oldest first.
- **Limits.** 5 comments per 10 minutes and 40 a day per account, 120 votes an hour, 20 reports a day.

REST (`mma-future/v1/community/…`): `GET comments?post_id=&sort=best|new` (public); `POST comments` (`post_id`, `content`, `parent`); `POST comments/{id}/vote` (`value` 1, −1 or 0); `POST comments/{id}/report`.

Before switching the area on in production, count the existing comments by signed-out visitors (`user_id = 0`): they disappear from the article, though they stay in wp-admin.

## Moderation

**MMA Future → Community** lists profiles with search, their level and XP, whether their Top 10 counts and why not, and exports them as CSV. Accounts that keep a Top 10 without a profile (often staff testing the editor) are listed under the fan ranking with the same reason. Below the list: the top of the fan ranking, the readers with the most XP, and who gave the most props in the last seven days (where accounts rating each other show up).

A moderator can **exclude a profile from ranking** (status `shadow`): the page stays public and its owner notices nothing, but their Top 10 and the props they give stop counting. A moderator can also hide a profile (its public page answers 404, its photo is replaced by the placeholder and its Top 10 stops counting; the owner can still edit it), show it again, or remove its photo.

## Privacy

The profile is part of the WordPress personal-data export and erasure tools. Erasing a reader, or deleting the account, removes the profile, the photo file, the reader's fan list, their XP awards and the props they gave or received; the lists they rated lose those props. The export includes the level and how many props the reader gave.

## Tests

- `tests/unit/community-handles.php`: handle and social-link rules. `tests/unit/community-fan-points.php`: the points for the official Top 30 and the order of the standings. `tests/unit/community-fan-lists.php`: which lists exist and score, the keys of official and private lists, list names, the one-year rule and the men/women split. `tests/unit/community-levels.php`: levels, tenure and the badge.
- `tests/integration/verify-community-reputation.php`: awards, who may give props, moderation, tenure, REST and erasure.
- `tests/integration/verify-community-comments.php`: posting, nesting, votes, reports, XP, the closed core form and REST. `tests/frontend/community-comments.test.cjs`: the discussion in jsdom.
- `tests/integration/verify-community-schema.php`, `verify-community-profiles.php`, `verify-community-fan.php`, `verify-community-off.php`: need the CI database.
- `tests/frontend/community.test.cjs`, `community-editor.test.cjs` and `community-poster.test.cjs`: the profile form, the list editor and the poster's layout and wording in jsdom (the poster is drawn on a recording context; jsdom has no canvas). Dragging itself is not covered there (jsdom has no layout); check it by hand on a phone and a desktop.
