/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export type State = 'locked' | 'blocked' | 'throttled' | 'disabled' | 'ok'

export interface Reason {
	type: 'ip_blocked' | 'ip_throttled' | 'account_locked' | 'account_disabled' | 'policy_counter'
	ip?: string
	attempts?: number
	limit?: number
	delayMs?: number
	count?: number
	max?: number
	by?: string
	at?: number
	cause?: 'policy' | 'manual' | 'system'
}

export interface Account {
	key: string
	uid: string | null
	exists: boolean
	displayName: string
	loginNames: string[]
	enabled: boolean | null
	lastLogin: number
	total: number
	c24: number
	c7: number
	lastAttempt: number
	firstAttempt: number
	lastIp: string
	lastIpCountry: string | null
	lastIpBlocked: boolean
	ipCount: number
	policyCount: number
	policyMax: number
	state: State
	reasons: Reason[]
}

export interface IpState {
	ip: string
	attempts12h: number
	attempts30m: number
	delayMs: number
	blocked: boolean
	throttled: boolean
	bypass: boolean
	country?: string | null
	permanentlyBlocked?: boolean
	blockRule?: string
	exception?: boolean
}

export interface AccountIp extends IpState {
	count30d: number
	last: number
}

export interface Attempt {
	loginName: string
	ip: string
	userAgent: string
	client: string
	reason: string
	occurred: number
}

export interface Meta {
	isAdmin: boolean
	canEnable: boolean
	maxAttempts: number
	protectionEnabled: boolean
	backend: 'redis' | 'database'
	retentionDays: number
	remoteAddr: string
	proxyMisconfigured: boolean
	policyMax: number
}

export interface Stats {
	days: number
	perDay: { day: string, count: number }[]
	reasons: { reason: string, count: number }[]
	topIps: { ip: string, count: number, country: string | null, permanentlyBlocked: boolean }[]
	topAccounts: { key: string, uid: string | null, displayName: string, exists: boolean, count: number }[]
	totals: { h24: number, d7: number, range: number, accounts: number, ips: number }
	live: { blockedIps: number, throttledIps: number }
}

export interface AuditEntry {
	actor: string
	action: string
	target: string
	details: string
	occurred: number
}

export interface BlockRule {
	id: number
	type: 'block' | 'allow'
	cidr: string
	country: string | null
	comment: string
	createdBy: string
	createdAt: number
	expiresAt: number
	hits: number
	lastHit: number
}

export interface BlockedEntry {
	ip: string
	country: string
	rule: string
	hits: number
	firstSeen: number
	lastSeen: number
}

export interface BlockingState {
	enabled: boolean
	isAdmin: boolean
	currentIp: string
	currentCountry: string | null
	rules: BlockRule[]
	exceptions: BlockRule[]
	countryMode: 'block' | 'allow'
	countries: string[]
	countryRulesActive: boolean
	geo: { enabled: boolean, rows: number, updatedAt: number, error: string, queued: boolean }
	log: BlockedEntry[]
	totals: { h24: { requests: number, ips: number }, d7: { requests: number, ips: number } }
}

export interface CountryRow {
	cc: string
	failed: number
	failedIps: number
	names: number
	blocked: number
	blockedIps: number
	logins: number
	loginUsers: number
}

export interface Spray { ip: string, country: string, names: number, attempts: number, last: number }
export interface Target { loginName: string, uid: string | null, ips: number, countries: number, attempts: number, last: number }

export interface Dashboard {
	hours: number
	since: number
	isAdmin: boolean
	countries: CountryRow[]
	totals: { failed: number, failedIps: number, blocked: number, blockedIps: number, logins: number, countries: number }
	timeline: { unit: 'hour' | 'day', buckets: { ts: number, count: number }[] }
	patterns: {
		thresholds: { sprayNames: number, targetIps: number, spikeMin: number }
		spraying: Spray[]
		targeted: Target[]
		spike: { lastHour: number, average: number, spike: boolean }
		topNames: { loginName: string, known: boolean, count: number, ips: number }[]
	}
	blockedCountries: { mode: 'block' | 'allow', countries: string[] }
	geo: { enabled: boolean, rows: number, updatedAt: number, error: string }
}

export interface CountryDetails {
	ips: { ip: string, attempts: number, names: number, last: number }[]
	names: { loginName: string, known: boolean, count: number }[]
	blocked: { ip: string, hits: number, rule: string, lastSeen: number }[]
	logins: { uid: string, ip: string, country: string, userAgent: string, newCountry: boolean, occurred: number }[]
}

export interface FeedItem {
	type: 'failed' | 'rejected' | 'login' | 'action'
	ts: number
	ip: string
	country: string
	name: string
	detail: string
	actor: string
	count: number
	flag: boolean
}

export interface SecurityCheck {
	id: string
	group: 'server' | 'accounts' | 'data' | 'guard'
	status: 'ok' | 'warn' | 'bad' | 'info'
	title: string
	detail: string
	items: string[]
	link: string
}

export interface NotifyConfig {
	users: string[]
	groups: string[]
	bell: boolean
	mail: boolean
	triggers: { adminCountry: boolean, attack: boolean, policyLock: boolean, critical: boolean, travel: boolean }
	thresholds: { sprayNames: number, targetIps: number, spikeMin: number }
	recipientCount?: number
}

export interface ProtectionConfig {
	autoBlock: boolean
	autoBlockAttempts: number
	autoBlockSpray: boolean
	autoBlockDays: number
	honeypot: boolean
	honeypotNames: string[]
	adminRestrict: boolean
	adminNetworks: string[]
	adminCountries: string[]
}

export interface ProtectionState {
	config: ProtectionConfig
	defaultHoneypot: string[]
	currentIp: string
	currentCountry: string | null
	geo: { enabled: boolean, rows: number, updatedAt: number, error: string }
}

export interface SessionRow {
	id: number
	uid: string
	displayName: string
	isAdmin: boolean
	name: string
	type: 'session' | 'app_password'
	remember: boolean
	lastActivity: number
}

export interface LinkRow {
	id: number
	owner: string
	ownerName: string
	path: string
	itemType: string
	created: number
	expiration: string | null
	canEdit: boolean
	label: string
}

export interface BulkResult { done: number, failed: { id: number, error: string }[] }

const url = (path: string) => generateUrl('/apps/nexusloginguard' + path)

/**
 * Extract a readable error message from an axios error
 * @param e the caught error
 */
export function errorMessage(e: unknown): string {
	// eslint-disable-next-line @typescript-eslint/no-explicit-any
	const err = e as any
	return err?.response?.data?.error ?? err?.message ?? String(e)
}

export const api = {
	async meta(): Promise<Meta> {
		return (await axios.get(url('/api/meta'))).data
	},
	async accounts(days: number, search: string): Promise<Account[]> {
		return (await axios.get(url('/api/accounts'), { params: { days, search } })).data.accounts
	},
	async account(key: string): Promise<{ ips: AccountIp[], attempts: Attempt[] }> {
		return (await axios.get(url('/api/account'), { params: { key } })).data
	},
	async stats(days: number): Promise<Stats> {
		return (await axios.get(url('/api/stats'), { params: { days } })).data
	},
	async ip(ip: string): Promise<IpState> {
		return (await axios.get(url('/api/ip'), { params: { ip } })).data
	},
	async unblock(key: string): Promise<string[]> {
		return (await axios.post(url('/api/unblock'), { key })).data.resetIps
	},
	async unblockIp(ip: string): Promise<void> {
		await axios.post(url('/api/unblock-ip'), { ip })
	},
	async enable(uid: string): Promise<void> {
		await axios.post(url('/api/enable'), { uid })
	},
	async resetCounter(uid: string): Promise<void> {
		await axios.post(url('/api/reset-counter'), { uid })
	},
	async actions(): Promise<AuditEntry[]> {
		return (await axios.get(url('/api/actions'))).data.actions
	},
	async blocking(): Promise<BlockingState> {
		return (await axios.get(url('/api/blocking'))).data
	},
	async blockIp(value: string, comment: string, days: number): Promise<BlockRule> {
		return (await axios.post(url('/api/blocking/ip'), { value, comment, days })).data
	},
	async removeRule(id: number): Promise<void> {
		await axios.delete(url(`/api/blocking/rule/${id}`))
	},
	async addException(value: string, comment: string): Promise<BlockRule> {
		return (await axios.post(url('/api/blocking/exception'), { value, comment })).data
	},
	async saveCountries(mode: 'block' | 'allow', countries: string[]): Promise<BlockingState> {
		return (await axios.put(url('/api/blocking/countries'), { mode, countries })).data
	},
	async setBlockingEnabled(enabled: boolean): Promise<void> {
		await axios.put(url('/api/blocking/enabled'), { enabled })
	},
	async geoUpdate(): Promise<void> {
		await axios.post(url('/api/blocking/geo-update'))
	},
	async dashboard(hours: number): Promise<Dashboard> {
		return (await axios.get(url('/api/dashboard'), { params: { hours } })).data
	},
	async dashboardCountry(cc: string, hours: number): Promise<CountryDetails> {
		return (await axios.get(url('/api/dashboard/country'), { params: { cc, hours } })).data
	},
	async feed(limit = 60): Promise<FeedItem[]> {
		return (await axios.get(url('/api/dashboard/feed'), { params: { limit } })).data.items
	},
	async checks(): Promise<{ overall: 'ok' | 'warn' | 'bad', checks: SecurityCheck[] }> {
		return (await axios.get(url('/api/dashboard/checks'))).data
	},
	async saveNotifications(config: NotifyConfig): Promise<NotifyConfig> {
		return (await axios.put(url('/settings/notifications'), config)).data
	},
	async testNotification(): Promise<{ recipients: number, bell: boolean, mail: { sent: number, failed: number, noAddress: number } | null }> {
		return (await axios.post(url('/settings/notifications/test'))).data
	},
	async protection(): Promise<ProtectionState> {
		return (await axios.get(url('/api/protection'))).data
	},
	async saveProtection(config: ProtectionConfig): Promise<ProtectionState> {
		return (await axios.put(url('/api/protection'), config)).data
	},
	async sessions(search: string, admins: boolean): Promise<{ sessions: SessionRow[], truncated: boolean }> {
		return (await axios.get(url('/api/sessions'), { params: { search, admins: admins ? 1 : 0 } })).data
	},
	async endSession(id: number): Promise<void> {
		await axios.delete(url(`/api/sessions/${id}`))
	},
	async endUserSessions(uid: string): Promise<void> {
		await axios.post(url('/api/sessions/end-user'), { uid })
	},
	async shares(noExpiry: boolean): Promise<{ links: LinkRow[], truncated: boolean }> {
		return (await axios.get(url('/api/shares'), { params: { noExpiry: noExpiry ? 1 : 0 } })).data
	},
	async expireShares(ids: number[], days: number): Promise<BulkResult> {
		return (await axios.post(url('/api/shares/expire'), { ids, days })).data
	},
	async deleteShares(ids: number[]): Promise<BulkResult> {
		return (await axios.post(url('/api/shares/delete'), { ids })).data
	},
	async saveSettings(settings: { groups: string[], managersCanEnable: boolean, retentionDays: number }) {
		return (await axios.put(url('/settings'), settings)).data
	},
}
