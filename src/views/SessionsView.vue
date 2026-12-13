<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import { showConfirmation, showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref, watch } from 'vue'
import IconDevices from 'vue-material-design-icons/Devices.vue'
import IconKey from 'vue-material-design-icons/KeyVariant.vue'
import IconLogout from 'vue-material-design-icons/LogoutVariant.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconMonitor from 'vue-material-design-icons/Monitor.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import StatTile from '../components/StatTile.vue'
import ViewHeader from '../components/ViewHeader.vue'
import { api, errorMessage, type SessionRow } from '../api.ts'
import { APP_ID, formatDateTime, relativeTime } from '../utils.ts'

const INACTIVE_DAYS = 90

const loading = ref(true)
const sessions = ref<SessionRow[]>([])
const truncated = ref(false)
const search = ref('')
const onlyAdmins = ref(false)
const onlyAppPasswords = ref(false)
const busy = ref<Record<string, boolean>>({})

/**
 * Readable device name from the user agent Nextcloud stores as session name
 * @param name session / app password name
 */
function deviceLabel(name: string): string {
	if (name === '') {
		return '–'
	}
	if (!name.startsWith('Mozilla/') && !/\(.*\)/.test(name)) {
		return name
	}
	const client = /mirall\/|Nextcloud-Desktop/i.test(name)
		? 'Nextcloud Desktop'
		: /Nextcloud-android/i.test(name)
			? 'Nextcloud Android'
			: /Nextcloud-iOS/i.test(name)
				? 'Nextcloud iOS'
				: /Edg\//.test(name)
					? 'Edge'
					: /Firefox\//.test(name)
						? 'Firefox'
						: /Chrome\//.test(name)
							? 'Chrome'
							: /Safari\//.test(name)
								? 'Safari'
								: ''
	const os = /Windows/.test(name)
		? 'Windows'
		: /iPhone|iPad|iOS/.test(name)
			? 'iOS'
			: /Android/.test(name)
				? 'Android'
				: /Mac OS X|Macintosh|macOS/.test(name)
					? 'macOS'
					: /Linux/.test(name) ? 'Linux' : ''
	const label = [client, os].filter(x => x !== '').join(' · ')
	return label || name
}

const now = () => Math.floor(Date.now() / 1000)
const isStale = (s: SessionRow) => s.lastActivity > 0 && s.lastActivity < now() - INACTIVE_DAYS * 86400

const visible = computed(() => sessions.value.filter(s => !onlyAppPasswords.value || s.type === 'app_password'))

const totals = computed(() => ({
	sessions: sessions.value.filter(s => s.type === 'session').length,
	appPasswords: sessions.value.filter(s => s.type === 'app_password').length,
	accounts: new Set(sessions.value.map(s => s.uid)).size,
	stale: sessions.value.filter(isStale).length,
}))

async function load() {
	loading.value = true
	try {
		const res = await api.sessions(search.value.trim(), onlyAdmins.value)
		sessions.value = res.sessions
		truncated.value = res.truncated
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

let timer: number | undefined
watch(search, () => {
	window.clearTimeout(timer)
	timer = window.setTimeout(load, 300)
})
watch(onlyAdmins, load)

async function confirm(name: string, text: string, label: string): Promise<boolean> {
	try {
		return await showConfirmation({ name, text, labelConfirm: label, labelReject: t(APP_ID, 'Cancel'), severity: 'warning' })
	} catch {
		return false
	}
}

async function endOne(s: SessionRow) {
	const ok = await confirm(
		s.type === 'app_password' ? t(APP_ID, 'Revoke app password?') : t(APP_ID, 'End session?'),
		s.type === 'app_password'
			? t(APP_ID, 'The app password "{name}" of {user} stops working immediately. Apps that use it have to sign in again.', { name: s.name, user: s.displayName })
			: t(APP_ID, '{user} is signed out on this device.', { user: s.displayName }),
		s.type === 'app_password' ? t(APP_ID, 'Revoke') : t(APP_ID, 'End session'),
	)
	if (!ok) {
		return
	}
	busy.value[`s${s.id}`] = true
	try {
		await api.endSession(s.id)
		sessions.value = sessions.value.filter(x => x.id !== s.id)
		showSuccess(t(APP_ID, 'Session ended'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value[`s${s.id}`] = false
	}
}

async function endAll(s: SessionRow) {
	const ok = await confirm(
		t(APP_ID, 'Sign out {user} everywhere?', { user: s.displayName }),
		t(APP_ID, 'All browser sessions and app passwords of {user} are ended. Desktop and mobile clients have to sign in again. Change the password as well if the account may be compromised.', { user: s.displayName }),
		t(APP_ID, 'Sign out everywhere'),
	)
	if (!ok) {
		return
	}
	busy.value[`u${s.uid}`] = true
	try {
		await api.endUserSessions(s.uid)
		sessions.value = sessions.value.filter(x => x.uid !== s.uid)
		showSuccess(t(APP_ID, '{user} was signed out everywhere', { user: s.displayName }))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value[`u${s.uid}`] = false
	}
}

onMounted(load)
</script>

<template>
	<div>
		<ViewHeader :title="t(APP_ID, 'Sessions')" :description="t(APP_ID, 'Signed-in browsers, clients and app passwords of all accounts')">
			<template #actions>
				<NcButton variant="secondary" :disabled="loading" @click="load">
					<template #icon>
						<NcLoadingIcon v-if="loading" :size="20" />
						<IconRefresh v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Refresh') }}
				</NcButton>
			</template>
		</ViewHeader>

		<div class="tiles">
			<StatTile :label="t(APP_ID, 'Browser sessions')" :value="totals.sessions">
				<template #icon>
					<IconMonitor :size="22" />
				</template>
			</StatTile>
			<StatTile :label="t(APP_ID, 'App passwords')" :value="totals.appPasswords" :hint="t(APP_ID, 'bypass two-factor authentication')">
				<template #icon>
					<IconKey :size="22" />
				</template>
			</StatTile>
			<StatTile :label="t(APP_ID, 'Accounts')" :value="totals.accounts">
				<template #icon>
					<IconDevices :size="22" />
				</template>
			</StatTile>
			<StatTile :label="t(APP_ID, 'Unused for 90 days')" :value="totals.stale" :tone="totals.stale ? 'warning' : undefined">
				<template #icon>
					<IconLogout :size="22" />
				</template>
			</StatTile>
		</div>

		<div class="filters">
			<NcTextField v-model="search"
				:label="t(APP_ID, 'Search account or device')"
				trailing-button-icon="close"
				:show-trailing-button="search !== ''"
				@trailing-button-click="search = ''">
				<IconMagnify :size="20" />
			</NcTextField>
			<NcCheckboxRadioSwitch v-model="onlyAdmins">
				{{ t(APP_ID, 'Administrators only') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="onlyAppPasswords">
				{{ t(APP_ID, 'App passwords only') }}
			</NcCheckboxRadioSwitch>
		</div>

		<NcNoteCard v-if="truncated" type="info">
			{{ t(APP_ID, 'Only the 1000 most recently used sessions are shown. Use the search to narrow down the list.') }}
		</NcNoteCard>

		<div v-if="loading && !sessions.length" class="center">
			<NcLoadingIcon :size="44" />
		</div>
		<NcEmptyContent v-else-if="!visible.length" :name="t(APP_ID, 'No sessions found')">
			<template #icon>
				<IconDevices />
			</template>
		</NcEmptyContent>

		<div v-else class="table-wrap">
			<table class="table">
				<thead>
					<tr>
						<th>{{ t(APP_ID, 'Account') }}</th>
						<th>{{ t(APP_ID, 'Device / name') }}</th>
						<th>{{ t(APP_ID, 'Type') }}</th>
						<th>{{ t(APP_ID, 'Last activity') }}</th>
						<th><span class="hidden-visually">{{ t(APP_ID, 'Actions') }}</span></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="s in visible" :key="s.id" :class="{ stale: isStale(s) }">
						<td>
							<div class="user">
								<strong>{{ s.displayName }}</strong>
								<span v-if="s.isAdmin" class="badge badge--admin">{{ t(APP_ID, 'Admin') }}</span>
							</div>
							<div class="muted small">
								{{ s.uid }}
							</div>
						</td>
						<td class="device" :title="s.name">
							{{ deviceLabel(s.name) }}
						</td>
						<td>
							<span class="badge" :class="s.type === 'app_password' ? 'badge--key' : ''">
								{{ s.type === 'app_password' ? t(APP_ID, 'App password') : (s.remember ? t(APP_ID, 'Browser (remembered)') : t(APP_ID, 'Browser')) }}
							</span>
						</td>
						<td :title="s.lastActivity ? formatDateTime(s.lastActivity) : ''">
							{{ s.lastActivity ? relativeTime(s.lastActivity) : '–' }}
							<div v-if="isStale(s)" class="small warn">
								{{ n(APP_ID, 'unused for %n day', 'unused for %n days', Math.floor((now() - s.lastActivity) / 86400)) }}
							</div>
						</td>
						<td>
							<div class="actions">
								<NcButton variant="tertiary" :disabled="busy[`s${s.id}`]" @click="endOne(s)">
									{{ s.type === 'app_password' ? t(APP_ID, 'Revoke') : t(APP_ID, 'End') }}
								</NcButton>
								<NcButton variant="tertiary"
									:disabled="busy[`u${s.uid}`]"
									:title="t(APP_ID, 'Sign out everywhere')"
									:aria-label="t(APP_ID, 'Sign out everywhere')"
									@click="endAll(s)">
									<template #icon>
										<IconLogout :size="18" />
									</template>
								</NcButton>
							</div>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>
</template>

<style scoped>
.center {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}

.tiles {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
	gap: 12px;
	margin-bottom: 16px;
}

.filters {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 16px;
	margin-bottom: 12px;
}

.filters > :first-child {
	flex: 1 1 260px;
	max-width: 420px;
}

.table-wrap {
	overflow-x: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
}

.table {
	width: 100%;
	border-collapse: collapse;
}

.table th {
	padding: 10px 12px;
	color: var(--color-text-maxcontrast);
	font-weight: 600;
	text-align: start;
	white-space: nowrap;
	border-bottom: 1px solid var(--color-border);
}

.table td {
	padding: 8px 12px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.table tr:last-child td {
	border-bottom: none;
}

.table tr.stale td {
	background: color-mix(in srgb, var(--color-warning) 8%, transparent);
}

.user {
	display: flex;
	align-items: center;
	gap: 6px;
}

.device {
	max-width: 360px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.badge {
	display: inline-block;
	padding: 0 8px;
	border-radius: var(--border-radius-pill, 10px);
	background: var(--color-background-dark);
	font-size: 12px;
	line-height: 20px;
	white-space: nowrap;
}

.badge--admin {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
}

.badge--key {
	background: color-mix(in srgb, var(--color-warning) 30%, transparent);
	color: var(--color-warning-text);
}

.muted {
	color: var(--color-text-maxcontrast);
}

.small {
	font-size: 12px;
}

.warn {
	color: var(--color-warning-text);
}

.actions {
	display: flex;
	justify-content: flex-end;
	white-space: nowrap;
}
</style>
