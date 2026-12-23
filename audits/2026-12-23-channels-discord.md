# Plan: Discord webhooks (and the smallest channel seam that Teams can reuse)

Task: `notifycrew-plan-event-triggers`, milestone 2 of `audits/2026-11-16-site-alerts.md` ("channel abstraction"),
first step of the "one door at a time" phase (decision desk, 2026-12-22). Written 2026-12-23, before any code.

## Goal
A site owner who lives in Discord, not Slack, can send NotifyCrew reminders and site alerts to a Discord channel by
pasting one webhook URL. Success = an outside install that uses it, and a top-20 rank for 'discord notifications' or
'discord webhook' within 28 days of the release.

## Which searches and users it wins
From `ops/wporg_stats.py` search on 2026-12-22 (`state/audits/2026-12-22-notifycrew-new-doors.md` in the ops repo):
- 'discord notifications' and 'discord webhook': the top 10 are narrow plugins with 60-600 installs (WooCommerce sale
  alerts, PMPro/MemberPress add-ons, "Init Pulse for Discord" at 90) plus generalists (FluentSMTP, Notification,
  WP Mail SMTP). No general "site events and reminders to Discord" plugin. 'slack reminders' shows a dedicated plugin
  ranks top 15 with under 10 installs, so this door is open to us at our size. It is small: hundreds, not thousands.
- Who: community and gaming sites, small dev teams and agencies on Discord, membership sites. Same use cases as Slack:
  update/crash alerts and recurring team reminders.

## Design (smallest change that works)
No generic multi-channel framework yet. One new service, one routing decision, no change to the Slack code path.

1. **`Discord_Service`** (`includes/services/class-discord-service.php`), the same shape as the Slack service:
   - `save_webhook()` / `get_webhook()` / `has_webhook()`, encrypted at rest with the same sodium secretbox as Slack.
     The encrypt/decrypt pair moves out of `Slack_Service` into a small `Crypto` class both use (pure move; Slack's
     stored values must still decrypt: covered by `tests/smoke/salt-rotation.php` plus a new round-trip check).
   - URL check on save: `https` only, host exactly `discord.com`, `discordapp.com`, `canary.discord.com` or
     `ptb.discord.com`, path `/api/webhooks/<digits>/<token>`. Anything else is refused with a clear error. The URL is
     never shown again in the UI (same as Slack).
   - `send( Reminder $r, string $webhook_override = '' )` and `send_message( string $title, string $markdown )`.
   - Payload: `content` (mention line only, or empty) plus one embed: `title` (reminder title, max 256), `description`
     (notes, max 4096), `fields` Scheduled / Link / Added by (value max 1024), `url` = task link when valid,
     `timestamp` ISO 8601. The Scheduled field uses Discord's `<t:UNIX:f>` so each reader sees their own time (the
     same promise Slack's `<!date^…>` makes today). Total embed under Discord's 6000-character cap via the existing
     static `Slack_Service::fit_text()` / `text_length()` (already public; no move needed).
   - `allowed_mentions`: `{"parse": []}` by default, so an "@everyone" typed in a reminder title never pings anyone.
     Only the team's chosen mention is allowed: team '@channel' -> `@everyone` with `parse: ["everyone"]`, '@here' ->
     `@here` with the same. Slack-only mention values (user groups) are dropped for Discord, and the team form says so.
   - Response: success is HTTP 204 (or 200). 429 -> `WP_Error` carrying Discord's `retry_after`, so the existing retry
     with backoff handles it. 401/404 -> `WP_Error` "Discord says this webhook no longer exists: paste a new one",
     which the 1.3.2 Failed status and admin email already surface.
   - `username` from the existing "Bot Username" setting when set (Discord allows it per message).

2. **Routing: one destination per team, no fan-out for reminders.** New team column `channel_type`
   (`slack`|`discord`, default `slack`, so every existing team keeps working unchanged) and `discord_webhook`
   (encrypted, optional; empty = the global Discord webhook). `NCRW_DB_VERSION` bump, dbDelta adds the columns.
   `Cron_Service::process()` calls a 6-line `Delivery::send( $reminder )` that picks Slack or Discord from the team.
   Why not "send to both": a reminder that reaches Slack but fails on Discord would be retried and arrive twice in
   Slack. One destination per team keeps the 1.2.1 no-duplicates promise without per-channel delivery state. Teams that
   want both can be two teams. Revisit only if a user asks.

3. **Site alerts:** a "Send alerts to" choice under Site alerts: Slack, Discord, or both. Alerts are fire-once (no
   retry), so fan-out is safe. `Site_Alerts_Service::send()` keeps building Slack mrkdwn; a 10-line converter turns it
   into Discord markdown (`*bold*` -> `**bold**`, `<url|text>` -> `[text](url)`, `<url>` -> `url`). The last error is
   recorded per destination.

4. **Settings and onboarding:** the Settings page gets a "Discord" section under Slack: webhook URL, "Send test
   message" (shows Discord's real error). The setup checklist's "Connect" step is done when either Slack or Discord is
   connected; the "Send test message" step tests whichever the default team uses. The review prompt's
   "credential unreadable" and "send failed in 24 h" checks include Discord.

5. **Readme:** new "External services" entry for Discord (discord.com/api/webhooks: exactly what is sent, when, links
   to discord.com/terms and discord.com/privacy). FAQ "Can I send to Discord?" and a short "Discord" section in the
   description. In 1.4.0: add the `discord` tag (swap out the weakest) and mention Discord in the short description;
   tags are not a rename. The name follows phase rule 3: no rename before the 2027-01-08 check, and a name change only
   with this Discord release if that check allows. Trademark: "for Discord" in text only, never a name that starts with
   Discord, no Discord logo in listing assets.

6. **Uninstall:** delete the Discord option; the team columns go with the table.

## What it does not do (later milestones, each its own release)
- M2b: Microsoft Teams (Workflows webhook, Adaptive Card payload). `Delivery::send()` gets a third branch; no
  framework needed until a fourth channel exists.
- Google Chat, Telegram, generic webhook, message templates, per-trigger routing: unchanged in the site-alerts plan.

## Risks
- **Leaking a webhook URL** = anyone can post to that channel. Encrypted at rest, never rendered, never logged (the
  error_log line in `Cron_Service` logs the message, not the URL: keep it that way; Discord error bodies don't echo it).
- **SSRF / wrong host:** strict host and path check on save; `wp_remote_post` with `sslverify`. Re-check the host at
  send time too, so a value written straight into the option can't point elsewhere.
- **Mass pings:** `allowed_mentions` default empty (above). Test it.
- **Rate limits:** Discord allows about 30 messages a minute per webhook. Cron batches 25 a run, and a 429 becomes a
  retry, so a big backlog drains instead of failing.
- **Migration:** existing teams default to Slack; a test upgrades a 1.3.2 database and sends a Slack reminder unchanged.
- **Scope creep:** no Discord bot, no OAuth, no slash commands. Webhook only.

## Milestones (each its own release, 5-day rule, nothing ships before the mini's SVN login exists: chair-asks item 12)
1. **1.4.0 "Discord":** items 1-6 above, with tests. Build steps across runs on `feat/notifycrew-discord`:
   a. `Crypto` move + `Discord_Service` + URL check + payload builder + `tests/smoke/discord.php`.
   b. Team columns, `Delivery::send()`, team form, migration test.
   c. Settings section, test button, site-alert destinations, onboarding/review-prompt checks, readme.
   d. Release gate (sandbox, Plugin Check every severity, notices), a real Discord test channel message checked by eye
      and screenshotted, Opus review of `v1.3.2..HEAD`, ship.
2. **1.5.0 "Microsoft Teams":** after 1.4.0's 7-day rank check.

## Tests (`tests/smoke/discord.php`, HTTP captured with `pre_http_request`, nothing leaves the sandbox)
- Save: Slack URL, `http://`, `discord.com.evil.test`, `/api/webhooks/abc/x` refused; a valid URL saved encrypted
  (option value isn't the URL) and read back.
- Reminder for a Discord team: exactly one POST, to that webhook, with one embed, `<t:…:f>` in Scheduled,
  `allowed_mentions.parse` empty; with team '@channel' -> content `@everyone` and parse `["everyone"]`.
- A title containing "@everyone" with no team mention: parse stays empty.
- 204 -> marked sent; 429 -> failed attempt with retry; 404 -> failed attempt with the "no longer exists" message.
- Reminder for a Slack team: unchanged Slack payload, no Discord request (guards the existing path).
- Site alert with "both": one Slack and one Discord request; Discord body has `**bold**` and `[text](url)`.
- Upgrade: 1.3.2 schema -> new version adds the columns, existing team is `slack`.
- Embed limits: 5,000-character notes stay under 4096 and the whole embed under 6000.

## Changes after the Opus review (2026-12-23, first pass: 10 findings, all taken)
1. **429 bursts:** Discord allows about 5 requests per 2 s per webhook, and `mark_failed_attempt()` ignores
   `retry_after`, so a burst would burn the 5 attempts. `Discord_Service` waits and retries once in the run when
   `retry_after` <= 5 s; past that, `Delivery` skips the rest of that webhook's reminders this run **without** recording
   a failed attempt (they stay due). Test: 6 reminders on one webhook.
2. **Username:** Discord rejects names containing "discord" or "clyde" (any case) or over 80 characters; such a name is
   left out of the payload. Test it.
3. **Update alerts with "both":** `check_updates()` (site-alerts ~180) marks versions announced only on `true`; it now
   counts as announced when any destination succeeded, with the last error kept per destination. Crash alerts send in
   sequence with the 5 s cap each (up to 10 s at shutdown, noted). Test the partial failure.
4. **Converter and mentions:** after converting links/bold, decode the `&amp; &lt; &gt;` that `esc()` adds.
   `allowed_mentions: {"parse": []}` applies to `send_message()` too (crash text or a plugin name may say "@everyone").
5. **Privacy:** Discord gets the submitter's **name only**, no email (servers are often public). External services
   entry lists exactly that.
6. **Other Slack assumptions to change:** `models/class-team.php` (new properties), `Team_Service::update_team`
   allowlist (`channel_type`, encrypted `discord_webhook`), `class-admin.php` failure and unreadable-credential notices
   (also check per-team Discord webhooks), reminder-service "sent to Slack" log line and failure email, teams list
   column, `Onboarding::was_working_before()` (counts Discord teams too). "Default team" for the checklist test =
   the first team by id; with no team, test whichever service is connected (Slack first).
7. **Migration:** `NCRW_DB_VERSION` 2.6.0 -> 2.7.0 in `notifycrew.php`; `discord_webhook` is `TEXT` (encrypted ~220
   chars); dbDelta formatting kept. (Stale 2.4.0 fallback in `uninstall.php` is harmless; leave it.)
8. **Hardening:** `wp_parse_url`; reject userinfo, port, query and fragment; accept an optional `/api/v<digits>/`
   prefix; `'redirection' => 0` on `wp_remote_post`; embed `url` only for http(s) links.
9. **Listing:** as revised in design item 5.
10. **Extra tests:** 429 burst, banned username, alert partial failure, entity decoding, unreadable per-team Discord
    webhook (salt rotation), "@everyone" in a site-alert text.

## Second Opus pass (2026-12-23): APPROVE with these taken
- Fix 1, tightened: (a) `Delivery` checks a webhook's throttle before `claim()` (which pushes `next_attempt_at` 10 min
  ahead); the reminder that got the 429 gets a new `Reminder_Service::defer( $id, $seconds )`: `next_attempt_at = now +
  retry_after`, `attempts` untouched. (b) Defer without counting only when `retry_after` <= 60 s; longer = a normal failed
  attempt, so a banned webhook still reaches Failed, the email and the notice. (c) A run cut short by deferrals schedules
  `_more` at `now + retry_after`.
- Fix 7: `discord_webhook TEXT NULL` with no DEFAULT (MySQL < 8.0.13 / MariaDB < 10.2); NULL or '' = the global webhook.
