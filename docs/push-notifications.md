# Push notifications runbook

Push sends a short notification to a signed-in reader's phone or computer. It runs alongside the email channel but is separate from it: it keeps its own queue, rules and pause switch, so email can stay paused while push runs, or the other way round. Push arrived with plugin `2.30.0` and schema `1.22.0`. It is off by default, and paused once it is turned on.

The site does it all itself through the standard Web Push protocol (VAPID, RFC 8292; encryption RFC 8291), using PHP's `openssl`. No outside notification service is involved, and no reader data leaves the site except the encrypted message. That message goes to the push service of the reader's own browser (Google, Mozilla, Apple or Microsoft).

## What readers get (this release)

| Notification | When | Counts toward the daily limit |
|---|---|---|
| Fight announced | A followed fighter gets a new fight. Several at once become one notification | yes |
| Fight off / Postponed | Only to readers who were pushed about that fight, or asked for its email reminder | yes |
| Day-before reminder | 24 h before a known start, otherwise 09:00 reader-local the day before. One per event | no |
| Starting soon | 60 min before a known start; skipped (not delayed) if that falls in quiet hours | no |
| Signed with the UFC | A followed fighter's current UFC signing is confirmed (`UfcNotice`, kind `ufc_signed`, group "fights"). Once per reader and fighter; dropped if the confirmation is corrected or the reader unfollows | yes |

Reminders are automatic for every fight of a followed fighter. Readers can switch off "Your fighters" or "Fight reminders" on `/account/#push`, or turn push off for one device.

### Rules that keep it quiet

- **Asking for permission.** The browser's permission prompt never appears on page load. Readers see it only after pressing "Turn on", either on the account page or in the small note that appears after they follow a fighter. A reader who presses "Not now" on that note won't see it again for 30 days.
- **Quiet hours.** Between 23:00 and 08:00 in the reader's time zone (the one their email settings use), messages wait for the morning.
- **Daily limit.** At most 4 non-reminder pushes per reader per local day (filter `mmaf_push_daily_limit`). The rest wait for the next morning.
- **Expiry.** Every message has an expiry and is dropped after it, never sent late. A reminder whose event moved is dropped too, and the new time gets its own reminder.
- **Fresh changes only.** Calendar changes older than two days are not pushed, so resuming after a long pause sends nothing stale.
- **Staging allowlist.** Staging pushes only to readers whose email is on `MMAF_NOTIFICATION_STAGING_ALLOWLIST`, the same list as sports email.

## Phones

| Device | Works |
|---|---|
| Android: Chrome, Samsung Internet, Firefox, Edge | In the browser, no install |
| iPhone / iPad, iOS 16.4+ | Only after Share → Add to Home Screen, and only when the site is opened from that icon. The account page shows these steps instead of a button that cannot work |
| Desktop: Chrome, Edge, Firefox, Safari | In the browser |

On iOS the Home Screen app keeps its own cookies, so a reader may need to sign in once more there.

The site serves a web app manifest and a service worker from the home URL (`/?mmaf_push_manifest=1`, `/?mmaf_push_sw=1`), so no rewrite rules are needed. The service worker handles only `push`, `notificationclick` and `pushsubscriptionchange`. It has no `fetch` handler and caches nothing, so it does not affect page loads or the page cache.

## Configuration (`wp-config.php`)

```php
define('MMAF_PUSH_ENABLED', true);
define('MMAF_PUSH_VAPID_PUBLIC', '…');   // 87 characters
define('MMAF_PUSH_VAPID_PRIVATE', '…');  // 43 characters, secret
define('MMAF_PUSH_SUBJECT', 'mailto:notifications@example.com'); // optional; defaults to MMAF_SENDER_FROM_EMAIL
```

Push is on only when all of these hold: `MMAF_PUSH_ENABLED` is `true`, schema `1.22.0` or later is installed, `MMAF_NOTIFICATIONS_ENABLED` is on, and both keys are present.

- Create a key pair with `wp mmaf push keys`. **Staging and production use different pairs.** Each browser subscription is tied to the key pair it was made with, so a production database copied to staging cannot push to real readers.
- Changing the pair later retires every subscribed device. Each reader then has to turn push on again.
- Local and development environments never contact a push service. Deliveries go to the `mmaf_push_fake_outbox` option instead.

## Release sequence

1. Deploy the code with `MMAF_PUSH_ENABLED` undefined.
2. `wp mmaf system migrate`. This creates `mmaf_push_subscriptions` and `mmaf_push_messages`, and sets `mmaf_push_paused` to true.
3. The next scraper import must be a **full package**, as after every schema bump.
4. `wp mmaf push selftest`: proves this host's OpenSSL can derive P-256 keys and run AES-128-GCM, and that the configured keys form a pair. Do this before anything else; without it push cannot work on the host.
5. `wp mmaf push keys`. Put the output in `wp-config.php` together with `MMAF_PUSH_ENABLED`. Run `selftest` again.
6. On a test phone, sign in as an allowlisted reader, open `/account/#push` and turn push on. In **MMA Future → Notifications → Push**, press "Send test to my devices".
7. Press **Resume push** on that page.

Rollback: press **Pause push**, or remove `MMAF_PUSH_ENABLED`. Queued messages stay in the table and expire on their own.

## How it runs

The supervisor already runs `wp mmaf notifications work` every minute. After the email worker, that command runs the push worker, which takes its own lock (`mmaf_push_worker_lock`). The command still prints a single line of JSON, now with a `push` key: `paused`, `locked`, `schema`, `error` or `ok` (with `queued` and `sent`).

Push reads the calendar changes the email channel records (`mmaf_notification_changes`) through its own cursor (`mmaf_push_change_cursor`), so it never changes email's `processed_at`. On its first run the cursor starts at the newest change, so nothing recorded before push existed is sent.

Useful commands:

```bash
wp mmaf push selftest
wp mmaf push work --seconds=20
wp mmaf push test --user=123
```

## Admin

**MMA Future → Notifications → Push** shows which condition keeps push off, the pause switch, devices per platform, the transport in use, sent and opened counts per type for the last 7 days, and the last 30 messages with their status. **Followers** has a Push column showing how many devices each reader has.

Message statuses: `pending`, `sending`, `sent`, `skipped` (no device, or blocked by the staging allowlist), `cancelled` (switched off, or no longer true), `expired`, `failed`.

## Devices and failures

- When a reader signs out, the device they signed out on is forgotten: the browser keeps its device id in the `mmaf_push_device` cookie for this. If another reader signs in on the same browser, the device moves to them.
- If a push service answers 404 or 410, the device is retired. After three other refusals in a row it is retired as well. A 429 or 5xx is retried later, honouring `Retry-After`, up to five attempts and never after the message expires.
- The server posts only to the vendors' push hosts (`fcm.googleapis.com`, `*.push.services.mozilla.com`, `*.push.apple.com`, `web.push.apple.com`, `*.notify.windows.com`; filter `mmaf_push_endpoint_hosts`), and only through `wp_safe_remote_post`. A forged subscription cannot make the site call an address of the sender's choosing.
- Each reader can have at most 10 devices; a new device replaces the oldest. Inactive devices are deleted after 30 days and messages after 90.

## Privacy

WordPress's personal data export lists the reader's devices (platform, browser, dates), their push settings and their messages. Erasing personal data, or deleting the account, removes all three. Endpoints and keys never appear on the account page or in the export.

## Next release

Replies to comments, like milestones, props, Scout levels, the Top 30 expiry and a 7-day "since your last visit" summary are coming next, with no schema change. An on-site bell that reads `mmaf_push_messages` (`read_at` already exists) will be a separate task after that.
