/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { getLanguage, n, t } from '@nextcloud/l10n'
import type { IpState, Reason, State } from './api.ts'

export const APP_ID = 'nexusloginguard'

/** BCP 47 locale for Intl APIs (Nextcloud uses de_DE style) */
export const locale = (): string => getLanguage().replace('_', '-')

export function stateLabel(state: State): string {
	switch (state) {
	case 'locked': return t(APP_ID, 'Account locked')
	case 'blocked': return t(APP_ID, 'IP blocked')
	case 'throttled': return t(APP_ID, 'IP throttled')
	case 'disabled': return t(APP_ID, 'Disabled')
	default: return t(APP_ID, 'OK')
	}
}

export function stateVariant(state: State): 'error' | 'warning' | 'secondary' | 'success' {
	switch (state) {
	case 'locked':
	case 'blocked': return 'error'
	case 'throttled': return 'warning'
	case 'disabled': return 'secondary'
	default: return 'success'
	}
}

export function ipState(s: IpState): State {
	return s.blocked ? 'blocked' : (s.throttled ? 'throttled' : 'ok')
}

export function seconds(ms: number): string {
	return (ms / 1000).toLocaleString(locale(), { maximumFractionDigits: 1, minimumFractionDigits: ms > 0 && ms < 10000 ? 1 : 0 })
}

export function reasonText(r: Reason): string {
	switch (r.type) {
	case 'ip_blocked':
		return t(APP_ID, 'IP {ip} is blocked (HTTP 429): {attempts} failed attempts in 30 minutes, limit is {limit}', {
			ip: r.ip ?? '', attempts: String(r.attempts ?? 0), limit: String(r.limit ?? 0),
		})
	case 'ip_throttled':
		return t(APP_ID, 'IP {ip} is throttled: {attempts} failed attempts in 12 hours, every login is delayed by {seconds} s', {
			ip: r.ip ?? '', attempts: String(r.attempts ?? 0), seconds: seconds(r.delayMs ?? 0),
		})
	case 'account_locked':
		return r.at
			? n(APP_ID, 'Account locked by the password policy after %n failed login on {date}', 'Account locked by the password policy after %n consecutive failed logins on {date}', r.attempts ?? 0, { date: formatDateTime(r.at) })
			: n(APP_ID, 'Account locked by the password policy after %n failed login', 'Account locked by the password policy after %n consecutive failed logins', r.attempts ?? 0)
	case 'account_disabled':
		if (r.cause === 'manual' && r.by) {
			return t(APP_ID, 'The user account was disabled by {user} on {date}', { user: r.by, date: formatDateTime(r.at ?? 0) })
		}
		if (r.cause === 'system') {
			return t(APP_ID, 'The user account was disabled by the system (e.g. occ or LDAP) on {date}', { date: formatDateTime(r.at ?? 0) })
		}
		return t(APP_ID, 'The user account is disabled')
	case 'policy_counter':
		return t(APP_ID, '{count} of {max} consecutive failed logins until the password policy locks the account', { count: String(r.count ?? 0), max: String(r.max ?? 0) })
	}
	return ''
}

export function failureReason(reason: string): string {
	switch (reason) {
	case 'wrong_password': return t(APP_ID, 'Wrong password')
	case 'unknown_user': return t(APP_ID, 'Unknown login name')
	case 'user_disabled': return t(APP_ID, 'Account disabled')
	case 'twofactor_failed': return t(APP_ID, 'Two-factor authentication failed')
	default: return reason
	}
}

export function clientLabel(client: string): string {
	switch (client) {
	case 'desktop': return t(APP_ID, 'Desktop client')
	case 'android': return t(APP_ID, 'Android app')
	case 'ios': return t(APP_ID, 'iOS app')
	case 'dav': return t(APP_ID, 'WebDAV / CalDAV / CardDAV')
	case 'office': return t(APP_ID, 'Outlook / Office')
	case 'browser': return t(APP_ID, 'Browser')
	case 'script': return t(APP_ID, 'Script / bot')
	case 'unknown': return t(APP_ID, 'Unknown')
	default: return t(APP_ID, 'Other')
	}
}

export function actionLabel(action: string): string {
	switch (action) {
	case 'unblock_account': return t(APP_ID, 'Account unblocked')
	case 'unblock_ip': return t(APP_ID, 'IP unblocked')
	case 'enable_account': return t(APP_ID, 'Account enabled')
	case 'reset_counter': return t(APP_ID, 'Failed login counter reset')
	case 'policy_lock': return t(APP_ID, 'Account locked by password policy')
	case 'account_disabled': return t(APP_ID, 'Account disabled')
	case 'block_ip': return t(APP_ID, 'IP address blocked permanently')
	case 'unblock_rule': return t(APP_ID, 'Permanent block removed')
	case 'add_exception': return t(APP_ID, 'Exception added')
	case 'remove_exception': return t(APP_ID, 'Exception removed')
	case 'country_rules': return t(APP_ID, 'Country rules changed')
	case 'blocking_on': return t(APP_ID, 'Blocking switched on')
	case 'blocking_off': return t(APP_ID, 'Blocking switched off')
	case 'auto_block': return t(APP_ID, 'IP address blocked automatically')
	case 'admin_denied': return t(APP_ID, 'Admin login rejected (network not allowed)')
	case 'protection_settings': return t(APP_ID, 'Protection settings changed')
	case 'end_session': return t(APP_ID, 'Session ended')
	case 'end_all_sessions': return t(APP_ID, 'All sessions ended')
	case 'share_expiry': return t(APP_ID, 'Expiration date set for public links')
	case 'share_delete': return t(APP_ID, 'Public links deleted')
	default: return action
	}
}

export function formatDateTime(ts: number): string {
	if (!ts) {
		return '–'
	}
	return new Date(ts * 1000).toLocaleString(locale(), { dateStyle: 'medium', timeStyle: 'short' })
}

export function relativeTime(ts: number): string {
	if (!ts) {
		return '–'
	}
	const diff = Math.max(0, Math.floor(Date.now() / 1000) - ts)
	if (diff < 60) {
		return t(APP_ID, 'just now')
	}
	if (diff < 3600) {
		return n(APP_ID, '%n minute ago', '%n minutes ago', Math.floor(diff / 60))
	}
	if (diff < 86400) {
		return n(APP_ID, '%n hour ago', '%n hours ago', Math.floor(diff / 3600))
	}
	return n(APP_ID, '%n day ago', '%n days ago', Math.floor(diff / 86400))
}

export function formatNumber(value: number): string {
	return value.toLocaleString(locale())
}

/**
 * Per-browser view preferences (localStorage). Storage may be unavailable
 * (private mode, blocked site data), so every access is guarded.
 * @param key preference name
 * @param fallback value when nothing is stored
 */
export function loadPref<T>(key: string, fallback: T): T {
	try {
		const raw = window.localStorage.getItem(`${APP_ID}:${key}`)
		return raw === null ? fallback : JSON.parse(raw) as T
	} catch {
		return fallback
	}
}

/**
 * @param key preference name
 * @param value value to store
 */
export function savePref(key: string, value: unknown): void {
	try {
		window.localStorage.setItem(`${APP_ID}:${key}`, JSON.stringify(value))
	} catch {
		// ignore – preference is just not remembered
	}
}
