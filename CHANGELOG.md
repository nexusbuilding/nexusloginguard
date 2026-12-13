<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## 1.3.0 – 2026-12-13

### Added
- Protection page (admins): automatic temporary blocks after too many failed logins or password spraying, trap login names (honeypot) that block an address at the first attempt, administrator access only from allowed networks or countries (self-lockout check, occ emergency switch)
- Alerts for critical changes: new administrator, administrator disables two-factor authentication, app enabled, new app password of an administrator, admin login from a network that is not allowed
- Impossible travel alert: the same account signs in from two countries too far apart for the time in between
- Sessions page (admins): all browser sessions and app passwords of all accounts, end single sessions or sign an account out everywhere
- Public links page (admins): links without password (and expiration date), set an expiration date or delete them in bulk
- Security check: suspicious login app, automatic blocking and administrator access
- Views can be opened by link (e.g. #sessions)

## 1.2.0 – 2026-12-11

### Added
- Security dashboard (new start page): world map of failed logins, rejected requests and admin logins per country with zoom, layers, time ranges (1 h – all) and country details with one-click blocking
- Attack pattern detection: password spraying, distributed attacks on one account, spikes, most attacked login names
- Security check for administrators: HTTPS, reverse proxy, brute-force protection, debug mode, 2FA enforcement and admins without 2FA, number of admins, password policy, account lock, public links without password/expiry, inactive accounts, audit logging, country data, alerts
- Live event feed (failed logins, rejected requests, admin logins, actions)
- Security alerts via notification bell / push and e-mail to selected users and groups: admin login from a new country, attack detected, account locked by the password policy; configurable thresholds, cool-down, test button
- Country of each failed login is stored; older entries are filled in automatically

### Fixed
- Audit log showed internal names for block actions

## 1.1.0 – 2026-12-11

### Added
- Permanent blocking of IP addresses and networks (CIDR), optionally limited in time – directly from the account list, the account details, the IP check and the statistics
- Country rules: block selected countries or allow only selected countries
- Country of every IP address shown in the account list, details, IP check and statistics (public RIR allocation data, no license key, weekly update)
- Exceptions (IP/network allowlist); private networks and the Nextcloud brute-force allowlist are always exempt
- Blocked clients get 403 for every request – web interface, WebDAV, OCS, clients and public share links
- Log of rejected requests with counters
- Protection against locking yourself out, master switch, `occ nexusloginguard:unblock` and `occ nexusloginguard:geo-update`

## 1.0.2 – 2026-11-10

### Fixed
- "Auto refresh", the selected period and the filter are remembered per browser instead of resetting on reload or when switching views

## 1.0.1 – 2026-11-10

### Added
- Password policy integration: per-account counter for "maximum login attempts", detection of accounts locked by the policy (new state "Account locked"), one-click unlock and counter reset
- Records why and by whom an account was disabled (password policy, administrator, system)
- New audit log entries for policy locks, disabled accounts and counter resets

### Changed
- Clearer states: "IP blocked" / "IP throttled" instead of "Blocked" / "Throttled", because Nextcloud blocks IP addresses, not accounts
- The reverse proxy warning is only shown when a forwarded client address is actually ignored (no more false alarm for clients in a private network)

### Fixed
- Long reasons in the account list are wrapped and truncated cleanly

## 1.0.0 – 2026-11-09

### Added
- Per-account overview of failed logins (24 h / 7 days / selected period) with last IP, client and reason
- Live brute-force state per IP (throttled with current delay / blocked) using Nextcloud's throttler – works with the database and the Redis backend
- Unblock an account (all IP addresses of the last 48 hours) or a single IP address
- Re-enable disabled accounts (admins; optionally delegated groups, never admin accounts)
- Statistics: failed logins per day, reasons, top accounts and top IP addresses
- IP address check for any address
- Audit log of all unblock / enable actions, also written to the Nextcloud log
- Access delegation to groups in *Administration settings → Security*
- Configurable retention with daily cleanup background job
- English and German (informal and formal) translations
