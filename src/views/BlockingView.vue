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
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import IconCancel from 'vue-material-design-icons/Cancel.vue'
import IconCloudDownload from 'vue-material-design-icons/CloudDownload.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconEarth from 'vue-material-design-icons/Earth.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconShieldCheck from 'vue-material-design-icons/ShieldCheckOutline.vue'
import IconShieldOff from 'vue-material-design-icons/ShieldOffOutline.vue'
import CountryBadge from '../components/CountryBadge.vue'
import StatTile from '../components/StatTile.vue'
import ViewHeader from '../components/ViewHeader.vue'
import { api, type BlockingState, type BlockRule, errorMessage } from '../api.ts'
import { countryName, countryOptions, type CountryOption } from '../countries.ts'
import { blockRulesChanged, store } from '../store.ts'
import { APP_ID, formatDateTime, formatNumber, loadPref, relativeTime, savePref } from '../utils.ts'

type Section = 'ips' | 'countries' | 'exceptions' | 'log'
type Option = { id: string, label: string }

const durations: Option[] = [
	{ id: '0', label: t(APP_ID, 'Permanently') },
	{ id: '1', label: t(APP_ID, '24 hours') },
	{ id: '7', label: t(APP_ID, '7 days') },
	{ id: '30', label: t(APP_ID, '30 days') },
	{ id: '365', label: t(APP_ID, '1 year') },
]

const state = ref<BlockingState | null>(null)
const loading = ref(true)
const section = ref<Section>(loadPref<Section>('blockSection', 'ips'))
const busy = ref<Record<string, boolean>>({})

// add forms
const newIp = ref('')
const newComment = ref('')
const newDuration = ref<Option>(durations[0]!)
const newException = ref('')
const newExceptionComment = ref('')

// countries form
const allCountries = countryOptions()
const countryMode = ref<'block' | 'allow'>('block')
const selectedCountries = ref<CountryOption[]>([])
const countriesDirty = ref(false)

let poll: number | undefined

const isAdmin = computed(() => !!state.value?.isAdmin)
const sections = computed(() => [
	{ id: 'ips', label: t(APP_ID, 'Blocked IPs') },
	{ id: 'countries', label: t(APP_ID, 'Countries') },
	...(isAdmin.value ? [{ id: 'exceptions', label: t(APP_ID, 'Exceptions') }] : []),
	{ id: 'log', label: t(APP_ID, 'Rejected requests') },
])

const countrySummary = computed(() => {
	const s = state.value
	if (!s || s.countries.length === 0) {
		return t(APP_ID, 'off')
	}
	const list = s.countries.join(', ')
	return s.countryMode === 'allow'
		? t(APP_ID, 'Only {list} allowed', { list })
		: t(APP_ID, '{list} blocked', { list })
})

const ownAddressBlocked = computed(() => {
	const s = state.value
	if (!s || !s.currentCountry) {
		return false
	}
	const codes = selectedCountries.value.map(c => c.id)
	if (codes.length === 0) {
		return false
	}
	const listed = codes.includes(s.currentCountry)
	return countryMode.value === 'allow' ? !listed : listed
})

function applyState(s: BlockingState) {
	state.value = s
	if (!countriesDirty.value) {
		countryMode.value = s.countryMode
		selectedCountries.value = s.countries.map(cc => allCountries.find(o => o.id === cc) ?? { id: cc, label: cc })
	}
	// poll while a country data download is queued
	window.clearInterval(poll)
	if (s.geo.queued) {
		poll = window.setInterval(() => load(true), 15000)
	}
}

async function load(silent = false) {
	if (!silent) {
		loading.value = true
	}
	try {
		applyState(await api.blocking())
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

watch(section, s => savePref('blockSection', s))
watch(() => store.blockVersion, () => load(true))
watch([countryMode, selectedCountries], () => {
	const s = state.value
	if (s) {
		countriesDirty.value = countryMode.value !== s.countryMode
			|| selectedCountries.value.map(c => c.id).sort().join() !== [...s.countries].sort().join()
	}
}, { deep: true })

onMounted(() => load())
onBeforeUnmount(() => window.clearInterval(poll))

async function toggleEnabled(enabled: boolean) {
	try {
		await api.setBlockingEnabled(enabled)
		showSuccess(enabled ? t(APP_ID, 'Blocking is active') : t(APP_ID, 'Blocking is switched off'))
		await load(true)
	} catch (e) {
		showError(errorMessage(e))
	}
}

async function addBlock() {
	if (!newIp.value.trim()) {
		return
	}
	busy.value.addBlock = true
	try {
		const rule = await api.blockIp(newIp.value.trim(), newComment.value, Number(newDuration.value.id))
		showSuccess(t(APP_ID, '{cidr} is blocked', { cidr: rule.cidr }))
		newIp.value = ''
		newComment.value = ''
		blockRulesChanged()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value.addBlock = false
	}
}

async function addException() {
	if (!newException.value.trim()) {
		return
	}
	busy.value.addException = true
	try {
		const rule = await api.addException(newException.value.trim(), newExceptionComment.value)
		showSuccess(t(APP_ID, '{cidr} added as exception', { cidr: rule.cidr }))
		newException.value = ''
		newExceptionComment.value = ''
		await load(true)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value.addException = false
	}
}

async function removeRule(rule: BlockRule) {
	let confirmed = false
	try {
		confirmed = await showConfirmation({
			name: rule.type === 'allow' ? t(APP_ID, 'Remove exception {cidr}?', { cidr: rule.cidr }) : t(APP_ID, 'Unblock {cidr}?', { cidr: rule.cidr }),
			text: rule.type === 'allow'
				? t(APP_ID, 'The address will be subject to the block rules again.')
				: t(APP_ID, 'The address can reach Nextcloud again (country rules still apply).'),
			labelConfirm: rule.type === 'allow' ? t(APP_ID, 'Remove') : t(APP_ID, 'Unblock'),
			labelReject: t(APP_ID, 'Cancel'),
			severity: 'warning',
		})
	} catch {
		return
	}
	if (!confirmed) {
		return
	}
	busy.value['r' + rule.id] = true
	try {
		await api.removeRule(rule.id)
		showSuccess(rule.type === 'allow' ? t(APP_ID, 'Exception removed') : t(APP_ID, '{cidr} unblocked', { cidr: rule.cidr }))
		blockRulesChanged()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value['r' + rule.id] = false
	}
}

async function saveCountries() {
	busy.value.countries = true
	try {
		const s = await api.saveCountries(countryMode.value, selectedCountries.value.map(c => c.id))
		countriesDirty.value = false
		applyState(s)
		showSuccess(t(APP_ID, 'Country rules saved'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value.countries = false
	}
}

async function geoUpdate() {
	busy.value.geo = true
	try {
		await api.geoUpdate()
		showSuccess(t(APP_ID, 'Country data will be downloaded by the next background job run'))
		await load(true)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		busy.value.geo = false
	}
}

function ruleLabel(rule: string): string {
	if (rule.startsWith('country:')) {
		const cc = rule.slice(8)
		return t(APP_ID, 'Country {country}', { country: `${countryName(cc)} (${cc})` })
	}
	if (rule.startsWith('ip:')) {
		const id = Number(rule.slice(3))
		const r = state.value?.rules.find(x => x.id === id)
		return r ? t(APP_ID, 'IP block {cidr}', { cidr: r.cidr }) : t(APP_ID, 'IP block (removed)')
	}
	return rule
}

function expiry(rule: BlockRule): string {
	return rule.expiresAt ? t(APP_ID, 'until {date}', { date: formatDateTime(rule.expiresAt) }) : t(APP_ID, 'permanent')
}
</script>

<template>
	<div class="blocking">
		<ViewHeader :title="t(APP_ID, 'Blocking')"
			:description="t(APP_ID, 'Permanently block IP addresses, networks and countries – blocked clients get 403 for every request')">
			<template #actions>
				<NcCheckboxRadioSwitch v-if="state && isAdmin"
					:model-value="state.enabled"
					type="switch"
					@update:model-value="toggleEnabled">
					{{ t(APP_ID, 'Blocking active') }}
				</NcCheckboxRadioSwitch>
				<NcButton variant="secondary" @click="load(true)">
					<template #icon>
						<IconRefresh :size="20" />
					</template>
					{{ t(APP_ID, 'Refresh') }}
				</NcButton>
			</template>
		</ViewHeader>

		<div v-if="loading && !state" class="center">
			<NcLoadingIcon :size="44" />
		</div>

		<template v-else-if="state">
			<NcNoteCard v-if="!state.enabled" type="warning" :heading="t(APP_ID, 'Blocking is switched off')">
				{{ t(APP_ID, 'The rules below are kept, but nothing is blocked at the moment.') }}
			</NcNoteCard>

			<div class="blocking__tiles">
				<StatTile :label="t(APP_ID, 'Blocked IPs and networks')" :value="state.rules.length">
					<template #icon>
						<IconCancel :size="22" />
					</template>
				</StatTile>
				<StatTile :label="t(APP_ID, 'Rejected requests (24 hours)')"
					:value="state.totals.h24.requests"
					:hint="n(APP_ID, 'from %n address', 'from %n addresses', state.totals.h24.ips)"
					tone="error">
					<template #icon>
						<IconShieldOff :size="22" />
					</template>
				</StatTile>
				<StatTile :label="t(APP_ID, 'Rejected requests (7 days)')"
					:value="state.totals.d7.requests"
					:hint="n(APP_ID, 'from %n address', 'from %n addresses', state.totals.d7.ips)">
					<template #icon>
						<IconShieldCheck :size="22" />
					</template>
				</StatTile>
				<div class="country-tile">
					<div class="country-tile__icon">
						<IconEarth :size="22" />
					</div>
					<div>
						<div class="country-tile__value">
							{{ countrySummary }}
						</div>
						<div class="country-tile__label">
							{{ t(APP_ID, 'Country rule') }}
						</div>
						<div v-if="state.countries.length && !state.countryRulesActive" class="country-tile__warn">
							{{ t(APP_ID, 'Inactive – country data missing') }}
						</div>
					</div>
				</div>
			</div>

			<div class="blocking__sections" role="tablist">
				<NcCheckboxRadioSwitch v-for="s in sections"
					:key="s.id"
					v-model="section"
					type="radio"
					button-variant
					button-variant-grouped="horizontal"
					name="nlg-block-section"
					:value="s.id">
					{{ s.label }}
				</NcCheckboxRadioSwitch>
			</div>

			<!-- Blocked IPs -->
			<section v-if="section === 'ips'" class="card">
				<form class="add-form" @submit.prevent="addBlock">
					<NcTextField v-model="newIp"
						class="add-form__ip"
						:label="t(APP_ID, 'IP address or network (CIDR)')"
						:placeholder="t(APP_ID, 'e.g. 203.0.113.17 or 203.0.113.0/24')" />
					<NcTextField v-model="newComment" class="add-form__comment" :label="t(APP_ID, 'Comment (optional)')" />
					<NcSelect v-model="newDuration"
						class="add-form__duration"
						:options="durations"
						:clearable="false"
						:searchable="false"
						:input-label="t(APP_ID, 'Duration')" />
					<NcButton type="submit" variant="error" :disabled="!newIp.trim() || busy.addBlock">
						<template #icon>
							<NcLoadingIcon v-if="busy.addBlock" :size="20" />
							<IconCancel v-else :size="20" />
						</template>
						{{ t(APP_ID, 'Block') }}
					</NcButton>
				</form>

				<NcEmptyContent v-if="state.rules.length === 0"
					:name="t(APP_ID, 'No blocked IP addresses')"
					:description="t(APP_ID, 'Block attackers here or directly from the account list, the IP check or the statistics.')">
					<template #icon>
						<IconShieldCheck />
					</template>
				</NcEmptyContent>
				<div v-else class="table-wrap">
					<table class="table">
						<thead>
							<tr>
								<th>{{ t(APP_ID, 'IP address / network') }}</th>
								<th>{{ t(APP_ID, 'Comment') }}</th>
								<th>{{ t(APP_ID, 'Blocked by') }}</th>
								<th>{{ t(APP_ID, 'Duration') }}</th>
								<th class="num">
									{{ t(APP_ID, 'Rejected') }}
								</th>
								<th>{{ t(APP_ID, 'Last request') }}</th>
								<th />
							</tr>
						</thead>
						<tbody>
							<tr v-for="r in state.rules" :key="r.id">
								<td><code>{{ r.cidr }}</code> <CountryBadge :cc="r.country" /></td>
								<td class="muted">
									{{ r.comment || '–' }}
								</td>
								<td :title="formatDateTime(r.createdAt)">
									{{ r.createdBy }} <span class="muted">· {{ relativeTime(r.createdAt) }}</span>
								</td>
								<td>{{ expiry(r) }}</td>
								<td class="num">
									{{ formatNumber(r.hits) }}
								</td>
								<td :title="formatDateTime(r.lastHit)">
									{{ relativeTime(r.lastHit) }}
								</td>
								<td class="actions">
									<NcButton variant="tertiary"
										:aria-label="t(APP_ID, 'Unblock {cidr}', { cidr: r.cidr })"
										:title="t(APP_ID, 'Unblock')"
										:disabled="busy['r' + r.id]"
										@click="removeRule(r)">
										<template #icon>
											<IconDelete :size="20" />
										</template>
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</section>

			<!-- Countries -->
			<section v-else-if="section === 'countries'" class="card">
				<div class="geo-status">
					<div>
						<strong>{{ t(APP_ID, 'Country data') }}:</strong>&nbsp;
						<span v-if="state.geo.rows > 0">
							{{ t(APP_ID, '{count} address ranges, updated {date}', { count: formatNumber(state.geo.rows), date: formatDateTime(state.geo.updatedAt) }) }}
						</span>
						<span v-else class="warn">{{ t(APP_ID, 'not downloaded yet') }}</span>
						<div class="muted small">
							{{ t(APP_ID, 'Source: public allocation data of the Regional Internet Registries (RIPE, ARIN, APNIC, LACNIC, AFRINIC), updated weekly. It shows the country an address block is registered to – e.g. many AWS servers in Europe are registered in the US.') }}
						</div>
						<div v-if="state.geo.error" class="warn small">
							{{ t(APP_ID, 'Last update failed: {error}', { error: state.geo.error }) }}
						</div>
						<div v-if="state.geo.queued" class="small queued">
							<NcLoadingIcon :size="16" />
							<span>{{ t(APP_ID, 'Download queued – runs with the next background job (cron).') }}</span>
						</div>
					</div>
					<NcButton v-if="isAdmin"
						variant="secondary"
						:disabled="busy.geo || state.geo.queued"
						@click="geoUpdate">
						<template #icon>
							<IconCloudDownload :size="20" />
						</template>
						{{ state.geo.rows > 0 ? t(APP_ID, 'Update now') : t(APP_ID, 'Download country data') }}
					</NcButton>
				</div>

				<fieldset class="country-form" :disabled="!isAdmin">
					<div class="country-form__mode">
						<NcCheckboxRadioSwitch v-model="countryMode"
							type="radio"
							value="block"
							name="nlg-country-mode">
							{{ t(APP_ID, 'Block the selected countries') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch v-model="countryMode"
							type="radio"
							value="allow"
							name="nlg-country-mode">
							{{ t(APP_ID, 'Allow only the selected countries') }}
						</NcCheckboxRadioSwitch>
					</div>

					<NcSelect v-model="selectedCountries"
						class="country-form__select"
						:options="allCountries"
						multiple
						:close-on-select="false"
						:disabled="!isAdmin"
						:input-label="countryMode === 'allow' ? t(APP_ID, 'Allowed countries') : t(APP_ID, 'Blocked countries')"
						:placeholder="t(APP_ID, 'Select countries …')" />

					<NcNoteCard v-if="countryMode === 'allow' && selectedCountries.length" type="info">
						{{ t(APP_ID, 'All other countries are blocked completely – also for travelling users, mobile networks abroad and public share links. Private networks and exceptions are never blocked; addresses without known country are allowed.') }}
					</NcNoteCard>
					<NcNoteCard v-if="ownAddressBlocked" type="error">
						{{ t(APP_ID, 'Your own address {ip} ({country}) would be blocked. Add it as an exception first.', { ip: state.currentIp, country: state.currentCountry ?? '' }) }}
					</NcNoteCard>
					<p class="muted small">
						{{ state.currentCountry
							? t(APP_ID, 'Your current address: {ip} ({country})', { ip: state.currentIp, country: countryName(state.currentCountry) })
							: t(APP_ID, 'Your current address: {ip}', { ip: state.currentIp }) }}
					</p>

					<div v-if="isAdmin" class="country-form__actions">
						<NcButton variant="primary" :disabled="!countriesDirty || busy.countries || ownAddressBlocked" @click="saveCountries">
							<template #icon>
								<NcLoadingIcon v-if="busy.countries" :size="20" />
							</template>
							{{ t(APP_ID, 'Save country rules') }}
						</NcButton>
					</div>
					<p v-else class="muted small">
						{{ t(APP_ID, 'Only administrators can change country rules.') }}
					</p>
				</fieldset>
			</section>

			<!-- Exceptions -->
			<section v-else-if="section === 'exceptions' && isAdmin" class="card">
				<p class="muted">
					{{ t(APP_ID, 'Exceptions are never blocked – neither by IP blocks nor by country rules. Private networks and the Nextcloud brute-force allowlist are always exempt.') }}
				</p>
				<form class="add-form" @submit.prevent="addException">
					<NcTextField v-model="newException"
						class="add-form__ip"
						:label="t(APP_ID, 'IP address or network (CIDR)')"
						:placeholder="t(APP_ID, 'e.g. office: 198.51.100.0/24')" />
					<NcTextField v-model="newExceptionComment" class="add-form__comment" :label="t(APP_ID, 'Comment (optional)')" />
					<NcButton type="submit" variant="primary" :disabled="!newException.trim() || busy.addException">
						<template #icon>
							<NcLoadingIcon v-if="busy.addException" :size="20" />
							<IconPlus v-else :size="20" />
						</template>
						{{ t(APP_ID, 'Add exception') }}
					</NcButton>
				</form>
				<NcButton v-if="state.currentIp && !state.exceptions.some(e => e.cidr === state?.currentIp)"
					variant="tertiary"
					@click="newException = state.currentIp">
					{{ t(APP_ID, 'Use my current address ({ip})', { ip: state.currentIp }) }}
				</NcButton>

				<div v-if="state.exceptions.length" class="table-wrap">
					<table class="table">
						<thead>
							<tr>
								<th>{{ t(APP_ID, 'IP address / network') }}</th>
								<th>{{ t(APP_ID, 'Comment') }}</th>
								<th>{{ t(APP_ID, 'Added by') }}</th>
								<th />
							</tr>
						</thead>
						<tbody>
							<tr v-for="r in state.exceptions" :key="r.id">
								<td><code>{{ r.cidr }}</code> <CountryBadge :cc="r.country" /></td>
								<td class="muted">
									{{ r.comment || '–' }}
								</td>
								<td :title="formatDateTime(r.createdAt)">
									{{ r.createdBy }} <span class="muted">· {{ relativeTime(r.createdAt) }}</span>
								</td>
								<td class="actions">
									<NcButton variant="tertiary"
										:aria-label="t(APP_ID, 'Remove exception {cidr}?', { cidr: r.cidr })"
										:disabled="busy['r' + r.id]"
										@click="removeRule(r)">
										<template #icon>
											<IconDelete :size="20" />
										</template>
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</section>

			<!-- Rejected requests -->
			<section v-else-if="section === 'log'" class="card">
				<NcEmptyContent v-if="state.log.length === 0"
					:name="t(APP_ID, 'No rejected requests yet')"
					:description="t(APP_ID, 'Requests rejected by IP blocks or country rules will show up here.')">
					<template #icon>
						<IconShieldCheck />
					</template>
				</NcEmptyContent>
				<div v-else class="table-wrap">
					<table class="table">
						<thead>
							<tr>
								<th>{{ t(APP_ID, 'IP address') }}</th>
								<th>{{ t(APP_ID, 'Blocked by') }}</th>
								<th class="num">
									{{ t(APP_ID, 'Requests') }}
								</th>
								<th>{{ t(APP_ID, 'First request') }}</th>
								<th>{{ t(APP_ID, 'Last request') }}</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="e in state.log" :key="e.ip">
								<td><code>{{ e.ip }}</code> <CountryBadge :cc="e.country || null" /></td>
								<td>{{ ruleLabel(e.rule) }}</td>
								<td class="num">
									{{ formatNumber(e.hits) }}
								</td>
								<td :title="formatDateTime(e.firstSeen)">
									{{ relativeTime(e.firstSeen) }}
								</td>
								<td :title="formatDateTime(e.lastSeen)">
									{{ relativeTime(e.lastSeen) }}
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</section>
		</template>
	</div>
</template>

<style scoped>
.center {
	display: flex;
	justify-content: center;
	padding: 64px 0;
}

.blocking__tiles {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
	gap: 12px;
	margin: 8px 0 20px;
}

.country-tile {
	display: flex;
	gap: 12px;
	padding: 16px;
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	border: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.country-tile__icon {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 40px;
	height: 40px;
	flex-shrink: 0;
	border-radius: var(--border-radius-element, 12px);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.country-tile__value {
	font-size: 16px;
	font-weight: 700;
	line-height: 1.3;
	padding-top: 2px;
	overflow-wrap: anywhere;
}

.country-tile__label {
	color: var(--color-text-maxcontrast);
}

.country-tile__warn,
.warn {
	color: var(--color-warning-text);
}

.blocking__sections {
	display: flex;
	flex-wrap: wrap;
	margin-bottom: 16px;
}

.card {
	padding: 16px 20px 20px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	background: var(--color-main-background);
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.add-form {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 12px;
}

.add-form__ip {
	flex: 1 1 240px;
	max-width: 320px;
}

.add-form__comment {
	flex: 2 1 220px;
	max-width: 360px;
}

.add-form__duration {
	width: 170px;
	margin: 0 !important;
}

.table-wrap {
	overflow-x: auto;
}

.table {
	width: 100%;
	border-collapse: collapse;
}

.table th {
	text-align: start;
	padding: 8px 10px;
	font-weight: 600;
	font-size: var(--font-size-small, 13px);
	color: var(--color-text-maxcontrast);
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
}

.table td {
	padding: 8px 10px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.table tr:last-child td {
	border-bottom: none;
}

.table code,
.geo-status code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 13px;
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.actions {
	text-align: end;
	width: 1%;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.small {
	font-size: var(--font-size-small, 13px);
	margin-top: 4px;
}

.queued {
	display: flex;
	align-items: center;
	gap: 6px;
}

.geo-status {
	display: flex;
	justify-content: space-between;
	align-items: flex-start;
	gap: 16px;
	flex-wrap: wrap;
	padding-bottom: 12px;
	border-bottom: 1px solid var(--color-border);
}

.geo-status > div {
	flex: 1 1 360px;
}

.country-form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	border: none;
	padding: 0;
	margin: 0;
}

.country-form__mode {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 24px;
}

.country-form__select {
	width: 100%;
	max-width: 720px;
}

.country-form__actions {
	display: flex;
	gap: 8px;
}
</style>
