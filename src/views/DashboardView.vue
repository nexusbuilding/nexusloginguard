<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import type { Layers } from '../components/WorldMap.vue'

import { showConfirmation, showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import IconAccountAlert from 'vue-material-design-icons/AccountAlert.vue'
import IconCancel from 'vue-material-design-icons/Cancel.vue'
import IconClose from 'vue-material-design-icons/Close.vue'
import IconCloudDownload from 'vue-material-design-icons/CloudDownload.vue'
import IconEarth from 'vue-material-design-icons/Earth.vue'
import IconFlashAlert from 'vue-material-design-icons/FlashAlert.vue'
import IconLock from 'vue-material-design-icons/Lock.vue'
import IconLockOpen from 'vue-material-design-icons/LockOpenVariant.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconShieldAccount from 'vue-material-design-icons/ShieldAccount.vue'
import IconShieldCheck from 'vue-material-design-icons/ShieldCheck.vue'
import IconSprayBottle from 'vue-material-design-icons/SprayBottle.vue'
import IconTargetAccount from 'vue-material-design-icons/TargetAccount.vue'
import IconWeb from 'vue-material-design-icons/Web.vue'
import CountryBadge from '../components/CountryBadge.vue'
import LiveFeed from '../components/LiveFeed.vue'
import SecurityChecks from '../components/SecurityChecks.vue'
import StatTile from '../components/StatTile.vue'
import ViewHeader from '../components/ViewHeader.vue'
import WorldMap from '../components/WorldMap.vue'
import { api, type CountryDetails, type Dashboard, errorMessage, type FeedItem, type SecurityCheck } from '../api.ts'
import { countryName } from '../countries.ts'
import { blockRulesChanged, openBlockDialog, store } from '../store.ts'
import { APP_ID, formatDateTime, formatNumber, loadPref, relativeTime, savePref } from '../utils.ts'

const emit = defineEmits<{ (e: 'checkIp', ip: string): void }>()

const ranges = [
	{ id: 1, label: t(APP_ID, '1 h') },
	{ id: 6, label: t(APP_ID, '6 h') },
	{ id: 24, label: t(APP_ID, '24 h') },
	{ id: 48, label: t(APP_ID, '48 h') },
	{ id: 168, label: t(APP_ID, '7 days') },
	{ id: 720, label: t(APP_ID, '30 days') },
	{ id: 0, label: t(APP_ID, 'All') },
]

const storedRange = loadPref<number>('dashboardHours', 24)
const hours = ref<string>(String(ranges.some(r => r.id === storedRange) ? storedRange : 24))
const live = ref<boolean>(loadPref('dashboardLive', true) === true)
const layers = ref<Layers>({ failed: true, rejected: true, logins: true, ...loadPref<Partial<Layers>>('dashboardLayers', {}) })

const loading = ref(true)
const refreshing = ref(false)
const data = ref<Dashboard | null>(null)
const feed = ref<FeedItem[]>([])
const checks = ref<{ overall: 'ok' | 'warn' | 'bad', checks: SecurityCheck[] } | null>(null)
const checksLoading = ref(false)

const selected = ref<string | null>(null)
const details = ref<CountryDetails | null>(null)
const detailsLoading = ref(false)
const savingCountry = ref(false)
const geoQueued = ref(false)

const isAdmin = computed(() => data.value?.isAdmin ?? false)
const hoursNum = computed(() => Number(hours.value))
const realCountry = (cc: string): boolean => /^[A-Z]{2}$/.test(cc) && cc !== 'ZZ' && cc !== 'XP'

/** Countries currently blocked by the country rules (for the map overlay) */
const blockedCountries = computed<string[]>(() => {
	const rules = data.value?.blockedCountries
	if (!rules || rules.countries.length === 0) {
		return []
	}
	if (rules.mode === 'block') {
		return rules.countries
	}
	// allow-list: everything that is not listed is blocked – only mark countries with activity
	return (data.value?.countries ?? []).map(c => c.cc).filter(cc => realCountry(cc) && !rules.countries.includes(cc))
})

const topCountries = computed(() => (data.value?.countries ?? [])
	.filter(c => c.failed + c.blocked + (layers.value.logins ? c.logins : 0) > 0)
	.slice(0, 12))

const maxCountryValue = computed(() => Math.max(1, ...topCountries.value.map(c => c.failed + c.blocked)))

const selectedRow = computed(() => data.value?.countries.find(c => c.cc === selected.value) ?? null)

const geoMissing = computed(() => data.value !== null && data.value.geo.rows === 0)

async function load(background = false) {
	if (background) {
		refreshing.value = true
	} else {
		loading.value = true
	}
	try {
		const [d, f] = await Promise.all([api.dashboard(hoursNum.value), api.feed(60)])
		data.value = d
		feed.value = f
		if (selected.value) {
			await loadDetails(true)
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
		refreshing.value = false
	}
}

async function loadFeed() {
	try {
		feed.value = await api.feed(60)
	} catch {
		// keep the old feed, the next poll tries again
	}
}

async function loadChecks() {
	checksLoading.value = true
	try {
		checks.value = await api.checks()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		checksLoading.value = false
	}
}

async function loadDetails(quiet = false) {
	if (!selected.value) {
		details.value = null
		return
	}
	if (!quiet) {
		detailsLoading.value = true
	}
	try {
		details.value = await api.dashboardCountry(selected.value, hoursNum.value)
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		detailsLoading.value = false
	}
}

function selectCountry(cc: string | null) {
	selected.value = cc
	details.value = null
	loadDetails()
}

// ---- country rules from the map
const selectedBlocked = computed(() => selected.value !== null && blockedCountries.value.includes(selected.value))

async function toggleCountry() {
	const cc = selected.value
	const rules = data.value?.blockedCountries
	if (!cc || !rules) {
		return
	}
	const block = !selectedBlocked.value
	let countries = [...rules.countries]
	if (rules.mode === 'block') {
		countries = block ? [...countries, cc] : countries.filter(c => c !== cc)
	} else {
		countries = block ? countries.filter(c => c !== cc) : [...countries, cc]
		if (countries.length === 0) {
			showError(t(APP_ID, 'The allow list cannot be empty. Change the country rules on the "Blocking" page.'))
			return
		}
	}

	let confirmed = false
	try {
		confirmed = await showConfirmation({
			name: block
				? t(APP_ID, 'Block {country}?', { country: countryName(cc) })
				: t(APP_ID, 'Unblock {country}?', { country: countryName(cc) }),
			text: block
				? t(APP_ID, 'All requests from this country are rejected with HTTP 403 – web interface, WebDAV, apps and public links. Exceptions still apply.')
				: t(APP_ID, 'Requests from this country can reach Nextcloud again (IP blocks still apply).'),
			labelConfirm: block ? t(APP_ID, 'Block country') : t(APP_ID, 'Unblock country'),
			labelReject: t(APP_ID, 'Cancel'),
			severity: block ? 'warning' : 'info',
		})
	} catch {
		return
	}
	if (!confirmed) {
		return
	}

	savingCountry.value = true
	try {
		const state = await api.saveCountries(rules.mode, countries)
		rules.countries = state.countries
		showSuccess(block ? t(APP_ID, '{country} is blocked', { country: countryName(cc) }) : t(APP_ID, '{country} is unblocked', { country: countryName(cc) }))
		blockRulesChanged()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		savingCountry.value = false
	}
}

async function downloadGeo() {
	try {
		await api.geoUpdate()
		geoQueued.value = true
		showSuccess(t(APP_ID, 'Country data will be downloaded by the next background job run'))
	} catch (e) {
		showError(errorMessage(e))
	}
}

// ---- timeline
const timeline = computed(() => {
	const buckets = data.value?.timeline.buckets ?? []
	const max = Math.max(1, ...buckets.map(b => b.count))
	return { buckets, max }
})

function bucketLabel(ts: number): string {
	const d = new Date(ts * 1000)
	return data.value?.timeline.unit === 'hour'
		? d.toLocaleString(undefined, { weekday: 'short', hour: '2-digit', minute: '2-digit' })
		: d.toLocaleDateString(undefined, { day: '2-digit', month: '2-digit' })
}

// ---- polling
let feedTimer: number | undefined
let dataTimer: number | undefined

function startPolling() {
	stopPolling()
	if (!live.value) {
		return
	}
	feedTimer = window.setInterval(() => {
		if (!document.hidden) {
			loadFeed()
		}
	}, 15000)
	dataTimer = window.setInterval(() => {
		if (!document.hidden) {
			load(true)
		}
	}, 60000)
}

function stopPolling() {
	window.clearInterval(feedTimer)
	window.clearInterval(dataTimer)
}

watch(hours, (h) => {
	savePref('dashboardHours', Number(h))
	load(true)
})
watch(live, (on) => {
	savePref('dashboardLive', on)
	startPolling()
})
watch(layers, (l) => savePref('dashboardLayers', l), { deep: true })
watch(() => store.blockVersion, () => load(true))

onMounted(async () => {
	await load()
	if (isAdmin.value) {
		loadChecks()
	}
	startPolling()
})
onBeforeUnmount(stopPolling)
</script>

<template>
	<div class="dashboard">
		<ViewHeader :title="t(APP_ID, 'Security dashboard')" :description="t(APP_ID, 'Where attacks come from, what they target and how well the instance is protected')">
			<template #actions>
				<NcCheckboxRadioSwitch v-model="live" type="switch">
					<span class="dashboard__live">
						<span class="dashboard__pulse" :class="{ on: live }" />
						{{ t(APP_ID, 'Live') }}
					</span>
				</NcCheckboxRadioSwitch>
				<NcButton variant="secondary" :disabled="refreshing || loading" @click="load(true)">
					<template #icon>
						<NcLoadingIcon v-if="refreshing" :size="20" />
						<IconRefresh v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Refresh') }}
				</NcButton>
			</template>
		</ViewHeader>

		<div class="dashboard__ranges" role="radiogroup" :aria-label="t(APP_ID, 'Period')">
			<NcCheckboxRadioSwitch v-for="r in ranges"
				:key="r.id"
				v-model="hours"
				type="radio"
				button-variant
				button-variant-grouped="horizontal"
				name="nlg-dashboard-range"
				:value="String(r.id)">
				{{ r.label }}
			</NcCheckboxRadioSwitch>
		</div>

		<div v-if="loading && !data" class="center">
			<NcLoadingIcon :size="44" />
		</div>

		<template v-else-if="data">
			<NcNoteCard v-if="data.patterns.spike.spike" type="error" class="dashboard__alert">
				<strong>{{ t(APP_ID, 'Unusual number of failed logins') }}</strong> –
				{{ t(APP_ID, '{count} in the last hour, the average of the last 7 days is {avg} per hour.', { count: formatNumber(data.patterns.spike.lastHour), avg: formatNumber(data.patterns.spike.average) }) }}
			</NcNoteCard>

			<NcNoteCard v-if="geoMissing" type="info" class="dashboard__alert">
				<p>{{ t(APP_ID, 'Country data has not been downloaded yet, so attempts cannot be placed on the map. The data comes from the public statistics of the five regional internet registries (about 15 MB, no license key, updated weekly).') }}</p>
				<NcButton v-if="isAdmin && !geoQueued && !data.geo.enabled"
					variant="primary"
					class="dashboard__geo-button"
					@click="downloadGeo">
					<template #icon>
						<IconCloudDownload :size="20" />
					</template>
					{{ t(APP_ID, 'Download country data') }}
				</NcButton>
				<p v-else-if="isAdmin" class="muted">
					{{ t(APP_ID, 'Download queued – it runs with the next background job (cron). It can also be started with: occ nexusloginguard:geo-update') }}
				</p>
			</NcNoteCard>

			<div class="dashboard__tiles" :class="{ dimmed: refreshing }">
				<StatTile :label="t(APP_ID, 'Failed logins')" :value="data.totals.failed" tone="error">
					<template #icon>
						<IconAccountAlert :size="22" />
					</template>
				</StatTile>
				<StatTile :label="t(APP_ID, 'Attacking IP addresses')" :value="data.totals.failedIps" tone="warning">
					<template #icon>
						<IconWeb :size="22" />
					</template>
				</StatTile>
				<StatTile :label="t(APP_ID, 'Countries of origin')" :value="data.totals.countries">
					<template #icon>
						<IconEarth :size="22" />
					</template>
				</StatTile>
				<StatTile :label="t(APP_ID, 'Rejected requests')"
					:value="data.totals.blocked"
					:hint="n(APP_ID, 'from %n blocked address', 'from %n blocked addresses', data.totals.blockedIps)">
					<template #icon>
						<IconCancel :size="22" />
					</template>
				</StatTile>
				<StatTile v-if="isAdmin" :label="t(APP_ID, 'Admin logins')" :value="data.totals.logins">
					<template #icon>
						<IconShieldAccount :size="22" />
					</template>
				</StatTile>
			</div>

			<div class="dashboard__map-grid">
				<section class="card dashboard__map-card">
					<div class="dashboard__card-head">
						<h3>{{ t(APP_ID, 'Access attempts by country') }}</h3>
						<div class="dashboard__layers">
							<NcCheckboxRadioSwitch v-model="layers.failed" class="layer layer--failed">
								{{ t(APP_ID, 'Failed logins') }}
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-model="layers.rejected" class="layer layer--rejected">
								{{ t(APP_ID, 'Rejected') }}
							</NcCheckboxRadioSwitch>
							<NcCheckboxRadioSwitch v-if="isAdmin" v-model="layers.logins" class="layer layer--logins">
								{{ t(APP_ID, 'Admin logins') }}
							</NcCheckboxRadioSwitch>
						</div>
					</div>
					<WorldMap :countries="data.countries"
						:layers="{ ...layers, logins: layers.logins && isAdmin }"
						:selected="selected"
						:blocked-countries="blockedCountries"
						@select="selectCountry" />
					<p class="dashboard__hint">
						{{ t(APP_ID, 'Click a country for details. Zoom with the buttons, ctrl + mouse wheel or pinch.') }}
					</p>
				</section>

				<section class="card dashboard__side">
					<!-- country details -->
					<template v-if="selected">
						<div class="dashboard__card-head">
							<h3 class="dashboard__country-title">
								<CountryBadge :cc="realCountry(selected) ? selected : null" />
								{{ selected === 'ZZ' ? t(APP_ID, 'Unknown country') : selected === 'XP' ? t(APP_ID, 'Internal network') : countryName(selected) }}
							</h3>
							<NcButton variant="tertiary" :aria-label="t(APP_ID, 'Close')" @click="selectCountry(null)">
								<template #icon>
									<IconClose :size="20" />
								</template>
							</NcButton>
						</div>

						<div v-if="selectedRow" class="dashboard__country-stats">
							<span><strong>{{ formatNumber(selectedRow.failed) }}</strong> {{ t(APP_ID, 'failed') }}</span>
							<span><strong>{{ formatNumber(selectedRow.failedIps) }}</strong> {{ t(APP_ID, 'IPs') }}</span>
							<span><strong>{{ formatNumber(selectedRow.blocked) }}</strong> {{ t(APP_ID, 'rejected') }}</span>
							<span v-if="isAdmin && selectedRow.logins"><strong>{{ formatNumber(selectedRow.logins) }}</strong> {{ t(APP_ID, 'admin logins') }}</span>
						</div>

						<div v-if="isAdmin && realCountry(selected)" class="dashboard__country-action">
							<NcButton :variant="selectedBlocked ? 'secondary' : 'error'"
								:disabled="savingCountry"
								wide
								@click="toggleCountry">
								<template #icon>
									<NcLoadingIcon v-if="savingCountry" :size="20" />
									<IconLockOpen v-else-if="selectedBlocked" :size="20" />
									<IconLock v-else :size="20" />
								</template>
								{{ selectedBlocked ? t(APP_ID, 'Unblock country') : t(APP_ID, 'Block country') }}
							</NcButton>
						</div>

						<div v-if="detailsLoading" class="center">
							<NcLoadingIcon :size="32" />
						</div>
						<template v-else-if="details">
							<h4 v-if="details.ips.length">
								{{ t(APP_ID, 'IP addresses') }}
							</h4>
							<ul class="dashboard__list">
								<li v-for="ip in details.ips.slice(0, 12)" :key="ip.ip">
									<code class="ellipsis" :title="ip.ip">{{ ip.ip }}</code>
									<span class="muted">{{ n(APP_ID, '%n name', '%n names', ip.names) }}</span>
									<strong>{{ formatNumber(ip.attempts) }}</strong>
									<span class="dashboard__row-actions">
										<NcButton variant="tertiary"
											:aria-label="t(APP_ID, 'Check IP address')"
											:title="t(APP_ID, 'Check IP address')"
											@click="emit('checkIp', ip.ip)">
											<template #icon>
												<IconMagnify :size="18" />
											</template>
										</NcButton>
										<NcButton variant="tertiary"
											:aria-label="t(APP_ID, 'Block permanently')"
											:title="t(APP_ID, 'Block permanently')"
											@click="openBlockDialog(ip.ip)">
											<template #icon>
												<IconCancel :size="18" />
											</template>
										</NcButton>
									</span>
								</li>
							</ul>

							<h4 v-if="details.names.length">
								{{ t(APP_ID, 'Login names tried') }}
							</h4>
							<div class="dashboard__chips">
								<span v-for="name in details.names"
									:key="name.loginName"
									class="dashboard__chip"
									:class="{ 'dashboard__chip--known': name.known }"
									:title="name.known ? t(APP_ID, 'Existing account') : t(APP_ID, 'Unknown login name')">
									{{ name.loginName || '–' }} <small>{{ formatNumber(name.count) }}</small>
								</span>
							</div>

							<template v-if="details.logins.length">
								<h4>{{ t(APP_ID, 'Admin logins') }}</h4>
								<ul class="dashboard__list">
									<li v-for="l in details.logins.slice(0, 8)" :key="`${l.uid}-${l.occurred}`">
										<strong class="ellipsis">{{ l.uid }}</strong>
										<code class="ellipsis">{{ l.ip }}</code>
										<span class="muted" :title="formatDateTime(l.occurred)">{{ relativeTime(l.occurred) }}</span>
									</li>
								</ul>
							</template>

							<template v-if="details.blocked.length">
								<h4>{{ t(APP_ID, 'Rejected addresses') }}</h4>
								<ul class="dashboard__list">
									<li v-for="b in details.blocked.slice(0, 8)" :key="b.ip">
										<code class="ellipsis">{{ b.ip }}</code>
										<span class="muted" :title="formatDateTime(b.lastSeen)">{{ relativeTime(b.lastSeen) }}</span>
										<strong>{{ formatNumber(b.hits) }}</strong>
									</li>
								</ul>
							</template>

							<NcEmptyContent v-if="!details.ips.length && !details.blocked.length && !details.logins.length"
								:name="t(APP_ID, 'No activity in this period')">
								<template #icon>
									<IconShieldCheck />
								</template>
							</NcEmptyContent>
						</template>
					</template>

					<!-- top countries -->
					<template v-else>
						<h3>{{ t(APP_ID, 'Top countries') }}</h3>
						<NcEmptyContent v-if="!topCountries.length" :name="t(APP_ID, 'No attacks in this period')">
							<template #icon>
								<IconShieldCheck />
							</template>
						</NcEmptyContent>
						<ul v-else class="dashboard__countries">
							<li v-for="c in topCountries" :key="c.cc">
								<button type="button" class="dashboard__country" @click="selectCountry(c.cc)">
									<span class="dashboard__country-name">
										<CountryBadge :cc="realCountry(c.cc) ? c.cc : null" />
										<span class="ellipsis">{{ c.cc === 'ZZ' ? t(APP_ID, 'Unknown') : c.cc === 'XP' ? t(APP_ID, 'Internal network') : countryName(c.cc) }}</span>
										<IconLock v-if="blockedCountries.includes(c.cc)"
											:size="14"
											class="dashboard__locked"
											:title="t(APP_ID, 'Blocked country')" />
									</span>
									<span class="dashboard__country-bar">
										<span class="dashboard__bar dashboard__bar--failed" :style="{ width: `${(c.failed / maxCountryValue) * 100}%` }" />
										<span class="dashboard__bar dashboard__bar--rejected" :style="{ width: `${(c.blocked / maxCountryValue) * 100}%` }" />
									</span>
									<span class="dashboard__country-value">{{ formatNumber(c.failed + c.blocked) }}</span>
								</button>
							</li>
						</ul>
					</template>
				</section>
			</div>

			<section class="card" :class="{ dimmed: refreshing }">
				<div class="dashboard__card-head">
					<h3>{{ data.timeline.unit === 'hour' ? t(APP_ID, 'Failed logins per hour') : t(APP_ID, 'Failed logins per day') }}</h3>
				</div>
				<div class="dashboard__timeline" role="img" :aria-label="t(APP_ID, 'Failed logins over time')">
					<span v-for="b in timeline.buckets"
						:key="b.ts"
						class="dashboard__tbar"
						:class="{ 'dashboard__tbar--zero': b.count === 0 }"
						:style="{ height: `${Math.max(2, (b.count / timeline.max) * 100)}%` }"
						:title="`${bucketLabel(b.ts)}: ${formatNumber(b.count)}`" />
				</div>
				<div v-if="timeline.buckets.length" class="dashboard__timeline-axis">
					<span>{{ bucketLabel(timeline.buckets[0]!.ts) }}</span>
					<span>{{ t(APP_ID, 'max. {count}', { count: formatNumber(timeline.max) }) }}</span>
					<span>{{ bucketLabel(timeline.buckets[timeline.buckets.length - 1]!.ts) }}</span>
				</div>
			</section>

			<div class="dashboard__grid">
				<section class="card">
					<h3>{{ t(APP_ID, 'Attack patterns') }}</h3>

					<div class="dashboard__pattern">
						<div class="dashboard__pattern-head">
							<IconSprayBottle :size="20" />
							<div>
								<strong>{{ t(APP_ID, 'Password spraying') }}</strong>
								<p class="muted">
									{{ t(APP_ID, 'One address tries at least {count} different login names', { count: String(data.patterns.thresholds.sprayNames) }) }}
								</p>
							</div>
						</div>
						<p v-if="!data.patterns.spraying.length" class="dashboard__none">
							{{ t(APP_ID, 'Not detected') }}
						</p>
						<ul v-else class="dashboard__list">
							<li v-for="s in data.patterns.spraying.slice(0, 8)" :key="s.ip">
								<span class="dashboard__ip">
									<code class="ellipsis" :title="s.ip">{{ s.ip }}</code>
									<CountryBadge :cc="realCountry(s.country) ? s.country : null" />
								</span>
								<span class="muted">{{ n(APP_ID, '%n name', '%n names', s.names) }}</span>
								<strong>{{ formatNumber(s.attempts) }}</strong>
								<span class="dashboard__row-actions">
									<NcButton variant="tertiary"
										:aria-label="t(APP_ID, 'Block permanently')"
										:title="t(APP_ID, 'Block permanently')"
										@click="openBlockDialog(s.ip)">
										<template #icon>
											<IconCancel :size="18" />
										</template>
									</NcButton>
								</span>
							</li>
						</ul>
					</div>

					<div class="dashboard__pattern">
						<div class="dashboard__pattern-head">
							<IconTargetAccount :size="20" />
							<div>
								<strong>{{ t(APP_ID, 'Distributed attack on one account') }}</strong>
								<p class="muted">
									{{ t(APP_ID, 'One login name is tried from at least {count} different addresses', { count: String(data.patterns.thresholds.targetIps) }) }}
								</p>
							</div>
						</div>
						<p v-if="!data.patterns.targeted.length" class="dashboard__none">
							{{ t(APP_ID, 'Not detected') }}
						</p>
						<ul v-else class="dashboard__list">
							<li v-for="tg in data.patterns.targeted.slice(0, 8)" :key="tg.loginName">
								<strong class="ellipsis">{{ tg.loginName }}</strong>
								<span class="muted">
									{{ n(APP_ID, '%n IP', '%n IPs', tg.ips) }} · {{ n(APP_ID, '%n country', '%n countries', tg.countries) }}
								</span>
								<strong>{{ formatNumber(tg.attempts) }}</strong>
							</li>
						</ul>
					</div>

					<div class="dashboard__pattern">
						<div class="dashboard__pattern-head">
							<IconFlashAlert :size="20" />
							<div>
								<strong>{{ t(APP_ID, 'Spike') }}</strong>
								<p class="muted">
									{{ t(APP_ID, 'At least {min} failed logins per hour and three times the usual rate', { min: String(data.patterns.thresholds.spikeMin) }) }}
								</p>
							</div>
						</div>
						<p class="dashboard__none" :class="{ 'dashboard__none--alert': data.patterns.spike.spike }">
							{{ t(APP_ID, 'Last hour: {count} · average: {avg} per hour', { count: formatNumber(data.patterns.spike.lastHour), avg: formatNumber(data.patterns.spike.average) }) }}
						</p>
					</div>

					<h4>{{ t(APP_ID, 'Most attacked login names') }}</h4>
					<div class="dashboard__chips">
						<span v-for="name in data.patterns.topNames"
							:key="name.loginName"
							class="dashboard__chip"
							:class="{ 'dashboard__chip--known': name.known }"
							:title="name.known ? t(APP_ID, 'Existing account') : t(APP_ID, 'Unknown login name')">
							{{ name.loginName || '–' }} <small>{{ formatNumber(name.count) }}</small>
						</span>
						<span v-if="!data.patterns.topNames.length" class="dashboard__none">{{ t(APP_ID, 'None') }}</span>
					</div>
					<p class="muted dashboard__legend-note">
						<span class="dashboard__chip dashboard__chip--known">{{ t(APP_ID, 'existing account') }}</span>
						{{ t(APP_ID, 'Existing accounts are worth protecting with two-factor authentication.') }}
					</p>
				</section>

				<section class="card dashboard__feed">
					<div class="dashboard__card-head">
						<h3>{{ t(APP_ID, 'Live events') }}</h3>
						<span v-if="live" class="muted dashboard__live-note">
							<span class="dashboard__pulse on" />
							{{ t(APP_ID, 'updates every 15 seconds') }}
						</span>
					</div>
					<NcEmptyContent v-if="!feed.length" :name="t(APP_ID, 'No events yet')">
						<template #icon>
							<IconShieldCheck />
						</template>
					</NcEmptyContent>
					<LiveFeed v-else :items="feed" @ip="emit('checkIp', $event)" />
				</section>
			</div>

			<section v-if="isAdmin" class="card">
				<div class="dashboard__card-head">
					<h3>{{ t(APP_ID, 'Security check') }}</h3>
					<NcButton variant="tertiary" :disabled="checksLoading" @click="loadChecks">
						<template #icon>
							<NcLoadingIcon v-if="checksLoading" :size="20" />
							<IconRefresh v-else :size="20" />
						</template>
						{{ t(APP_ID, 'Check again') }}
					</NcButton>
				</div>
				<div v-if="!checks" class="center">
					<NcLoadingIcon :size="32" />
				</div>
				<SecurityChecks v-else :overall="checks.overall" :checks="checks.checks" />
			</section>
		</template>
	</div>
</template>

<style scoped>
.center {
	display: flex;
	justify-content: center;
	padding: 48px 0;
}

.card {
	padding: 16px 20px 20px;
	margin-bottom: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	background: var(--color-main-background);
	min-width: 0;
}

.card h3 {
	margin: 0 0 12px;
	font-size: 16px;
	font-weight: 600;
}

.dimmed {
	opacity: .6;
	transition: opacity .2s ease;
}

code {
	font-family: var(--font-face-monospace, monospace);
	font-size: 13px;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.ellipsis {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.dashboard__ranges {
	display: flex;
	flex-wrap: wrap;
	margin: -8px 0 16px;
}

.dashboard__live {
	display: inline-flex;
	align-items: center;
	gap: 6px;
}

.dashboard__pulse {
	display: inline-block;
	width: 8px;
	height: 8px;
	border-radius: 50%;
	background: var(--color-text-maxcontrast);
}

.dashboard__pulse.on {
	background: #2ecc71;
	animation: dashboard-pulse 1.8s infinite;
}

@keyframes dashboard-pulse {
	0% {
		box-shadow: 0 0 0 0 rgba(46, 204, 113, .6);
	}

	70% {
		box-shadow: 0 0 0 7px rgba(46, 204, 113, 0);
	}

	100% {
		box-shadow: 0 0 0 0 rgba(46, 204, 113, 0);
	}
}

@media (prefers-reduced-motion: reduce) {
	.dashboard__pulse.on {
		animation: none;
	}
}

.dashboard__alert {
	margin: 0 0 16px;
}

.dashboard__geo-button {
	margin-top: 8px;
}

.dashboard__tiles {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
	gap: 12px;
	margin-bottom: 16px;
}

.dashboard__map-grid {
	display: grid;
	grid-template-columns: minmax(0, 2.2fr) minmax(280px, 1fr);
	gap: 16px;
	margin-bottom: 16px;
}

.dashboard__map-grid > .card,
.dashboard__grid > .card {
	margin-bottom: 0;
}

.dashboard__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
	gap: 16px;
	margin-bottom: 16px;
}

@media (max-width: 1100px) {
	.dashboard__map-grid {
		grid-template-columns: minmax(0, 1fr);
	}
}

.dashboard__card-head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	flex-wrap: wrap;
	gap: 8px;
	margin-bottom: 8px;
}

.dashboard__card-head h3 {
	margin: 0;
}

.dashboard__layers {
	display: flex;
	flex-wrap: wrap;
	gap: 0 6px;
}

.layer :deep(.checkbox-content__icon) {
	color: var(--layer-color);
}

.layer--failed {
	--layer-color: #e8364b;
}

.layer--rejected {
	--layer-color: #e8890f;
}

.layer--logins {
	--layer-color: #1a9fd8;
}

.dashboard__hint {
	margin: 6px 0 0;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

.dashboard__side {
	display: flex;
	flex-direction: column;
	min-width: 0;
}

.dashboard__side h4,
.card h4 {
	margin: 14px 0 6px;
	font-size: 13px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
	letter-spacing: .04em;
}

.dashboard__country-title {
	display: flex;
	align-items: center;
	gap: 8px;
}

.dashboard__country-stats {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 14px;
	color: var(--color-text-maxcontrast);
}

.dashboard__country-stats strong {
	color: var(--color-main-text);
}

.dashboard__country-action {
	margin-top: 12px;
}

.dashboard__countries {
	margin: 0;
	padding: 0;
	list-style: none;
}

.dashboard__country {
	display: grid;
	grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr) auto;
	align-items: center;
	gap: 10px;
	width: 100%;
	min-height: 36px;
	margin: 0;
	padding: 4px 8px;
	border: none;
	border-radius: var(--border-radius-element, 8px);
	background: none;
	color: var(--color-main-text);
	font-weight: normal;
	text-align: start;
	cursor: pointer;
}

.dashboard__country:hover,
.dashboard__country:focus-visible {
	background: var(--color-background-hover);
}

.dashboard__country-name {
	display: flex;
	align-items: center;
	gap: 8px;
	min-width: 0;
}

.dashboard__locked {
	color: var(--color-warning-text);
}

.dashboard__country-bar {
	display: flex;
	height: 8px;
	border-radius: 4px;
	background: var(--color-background-dark);
	overflow: hidden;
}

.dashboard__bar {
	height: 100%;
}

.dashboard__bar--failed {
	background: #e8364b;
}

.dashboard__bar--rejected {
	background: #f0a03c;
}

.dashboard__country-value {
	font-variant-numeric: tabular-nums;
	font-weight: 600;
}

.dashboard__list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.dashboard__list li {
	display: grid;
	grid-template-columns: minmax(0, 1fr) auto auto auto;
	align-items: center;
	gap: 10px;
	min-height: 36px;
	border-bottom: 1px solid var(--color-border);
}

.dashboard__list li:last-child {
	border-bottom: none;
}

.dashboard__list strong {
	font-variant-numeric: tabular-nums;
}

.dashboard__ip {
	display: flex;
	align-items: center;
	gap: 6px;
	min-width: 0;
}

.dashboard__row-actions {
	display: flex;
}

.dashboard__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
}

.dashboard__chip {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 2px 8px;
	border-radius: var(--border-radius-pill, 12px);
	background: var(--color-background-dark);
	font-size: 13px;
}

.dashboard__chip small {
	color: var(--color-text-maxcontrast);
}

.dashboard__chip--known {
	background: color-mix(in srgb, var(--color-error-text) 14%, transparent);
	color: var(--color-error-text);
}

.dashboard__chip--known small {
	color: inherit;
	opacity: .8;
}

.dashboard__legend-note {
	display: flex;
	align-items: center;
	gap: 8px;
	margin-top: 10px;
	font-size: 12px;
}

.dashboard__pattern {
	padding: 10px 0;
	border-bottom: 1px solid var(--color-border);
}

.dashboard__pattern-head {
	display: flex;
	gap: 10px;
	align-items: flex-start;
}

.dashboard__pattern-head p {
	margin: 0;
}

.dashboard__none {
	margin: 4px 0 0 30px;
	color: var(--color-success-text);
}

.dashboard__none--alert {
	color: var(--color-error-text);
	font-weight: 600;
}

.dashboard__pattern .dashboard__list {
	margin-inline-start: 30px;
}

.dashboard__timeline {
	display: flex;
	align-items: flex-end;
	gap: 2px;
	height: 90px;
}

.dashboard__tbar {
	flex: 1;
	min-width: 2px;
	border-radius: 2px 2px 0 0;
	background: #e8364b;
	opacity: .85;
}

.dashboard__tbar:hover {
	opacity: 1;
}

.dashboard__tbar--zero {
	background: var(--color-border-dark);
	opacity: .5;
}

.dashboard__timeline-axis {
	display: flex;
	justify-content: space-between;
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
	font-size: 12px;
}

.dashboard__feed {
	max-height: 760px;
	overflow-y: auto;
}

.dashboard__live-note {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	font-size: 12px;
}
</style>
