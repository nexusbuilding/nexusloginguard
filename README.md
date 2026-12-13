<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Login Guard for Nextcloud

**Who failed to log in, how often, from where – and why are they blocked right now?**

Login Guard records failed logins per account and shows the live state of Nextcloud's brute-force protection. Admins – and groups you delegate access to, e.g. a helpdesk – can unblock accounts or IP addresses with one click.

![Security dashboard](screenshots/1-dashboard.png)

## Features

- **Security dashboard**: offline world map (country level) of failed logins, rejected requests and admin logins with zoom, time ranges from 1 hour to the whole retention period and one-click country blocking; attack patterns (password spraying, distributed attacks on one account, spikes, most attacked login names); a security check of the instance (HTTPS, reverse proxy, brute-force protection, debug mode, 2FA for admins, password policy, public links, inactive accounts …); live event feed
- **Security alerts** to selected users and groups via the notification bell (incl. push to the mobile apps) and e-mail: admin login from a new country, attack detected, account locked by the password policy – with cool-down against alert floods and a test button
- Per-account overview of failed logins with last IP, client and reason (wrong password, unknown login name, disabled account, failed 2FA)
- Live brute-force state per IP – *throttled* (with the current delay) or *blocked* (HTTP 429) – read through `OCP\Security\Bruteforce\IThrottler`, so it works with the database **and** the Redis backend
- Unblock an account (all its IPs of the last 48 h) or a single IP; optionally re-enable disabled accounts
- Password policy integration: "maximum login attempts" counter per account, accounts locked by the policy, one-click unlock
- Permanent blocking of IPs, networks and countries (block list or allow list) with exceptions – blocked clients get 403 for every request
- Statistics, IP check and an audit log of all actions
- Delegation to groups in *Administration settings → Security*
- English and German translations

## Requirements

- Nextcloud 31 – 35
- PHP 8.1+

## Good to know

- Nextcloud throttles **per IP address** (IPv6: per /64 network), not per account. Unblocking therefore also unblocks other users behind the same address.
- Behind a reverse proxy, `trusted_proxies` and `forwarded_for_headers` must be configured – otherwise every failed login is attributed to the proxy and everybody gets throttled at once. Login Guard warns about this.
- Failed logins are recorded from the moment the app is enabled. The *IP check* also shows attempts from before that.
- `IThrottler::getAttempts()`, `getDelay()` and `resetDelayForIP()` are marked internal since Nextcloud 28, but are the only public way to read the throttling state (they are also used by `occ security:bruteforce:*`).

## Blocking

Blocked IP addresses, networks and countries get `403 Forbidden` for **every** request: web interface, WebDAV, OCS, desktop/mobile clients and public share links.

- **Country data** comes from the public "delegated" statistics of the five Regional Internet Registries (RIPE, ARIN, APNIC, LACNIC, AFRINIC) – no license key, no extra software. It is the country an address block is *registered* to (e.g. many AWS servers in Europe are registered in the US). Downloaded in the background (cron) and refreshed weekly, or manually: `occ nexusloginguard:geo-update`
- **Never blocked:** private/local networks, the exception list and the Nextcloud brute-force allowlist. Addresses without a known country are allowed.
- **Self lock-out protection:** rules that would block the address you are currently using are refused.
- **Emergency** (no web access needed):

```bash
# remove all blocks covering an address
occ nexusloginguard:unblock 203.0.113.17
# switch all blocking off immediately
occ config:app:set nexusloginguard blocking_enabled --value=false --type=boolean
```

## Active protection (1.3)

All of it is off by default and configured on the *Protection* page (administrators only).

- **Automatic blocking**: an address is blocked for 1/7/30 days or permanently after X failed logins per hour or password spraying. Internal addresses, exceptions and addresses an administrator signed in from in the last 7 days are never blocked automatically.
- **Trap login names**: names like `admin` or `root` that do not exist as accounts block the address at the first attempt.
- **Administrator access** only from allowed networks / countries. Internal addresses are always allowed; saving is refused if it would lock you out.

Emergency switches:

```bash
occ config:app:set nexusloginguard admin_restrict --value=false --type=boolean
occ config:app:set nexusloginguard auto_block --value=false --type=boolean
occ config:app:set nexusloginguard honeypot --value=false --type=boolean
```

## Security dashboard and alerts

- The map is rendered locally from [Natural Earth](https://www.naturalearthdata.com/) data (public domain, via `world-atlas`) – no map tiles, no external requests.
- Only **administrators** see successful admin logins and the security check; delegated groups see attacks only. Successful logins are only stored for administrators.
- Alerts are configured in *Administration settings → Security → Login Guard: security alerts*. E-mails are sent by the background job, so cron must be running. Thresholds can be changed there as well.
- "New country" alerts learn from the first login of each administrator after the update; that login itself does not alert.

## Installation

From the Nextcloud App Store: *Apps → Security → Login Guard*.

Manually (Docker):

```bash
tar -xzf nexusloginguard-1.1.0.tar.gz
docker cp nexusloginguard nextcloud:/var/www/html/custom_apps/
docker exec nextcloud chown -R www-data:www-data /var/www/html/custom_apps/nexusloginguard
docker exec -u www-data nextcloud php occ app:enable nexusloginguard
```

## License

AGPL-3.0-or-later
