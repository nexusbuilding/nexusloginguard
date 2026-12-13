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
import { computed, onMounted, ref, watch } from 'vue'
import IconCalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconLink from 'vue-material-design-icons/LinkVariant.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconRefresh from 'vue-material-design-icons/Refresh.vue'
import IconShieldCheck from 'vue-material-design-icons/ShieldCheck.vue'
import StatTile from '../components/StatTile.vue'
import ViewHeader from '../components/ViewHeader.vue'
import { api, type BulkResult, errorMessage, type LinkRow } from '../api.ts'
import { APP_ID, formatDateTime, relativeTime } from '../utils.ts'

type Option = { id: string, label: string }

const loading = ref(true)
const working = ref(false)
const links = ref<LinkRow[]>([])
const truncated = ref(false)
const onlyNoExpiry = ref(true)
const search = ref('')
const selected = ref<Set<number>>(new Set())

const expiryOptions: Option[] = [
	{ id: '7', label: t(APP_ID, 'in 7 days') },
	{ id: '30', label: t(APP_ID, 'in 30 days') },
	{ id: '90', label: t(APP_ID, 'in 90 days') },
	{ id: '365', label: t(APP_ID, 'in one year') },
]
const expiry = ref<Option>(expiryOptions[1]!)

const visible = computed(() => {
	const q = search.value.trim().toLowerCase()
	if (q === '') {
		return links.value
	}
	return links.value.filter(l => l.path.toLowerCase().includes(q) || l.ownerName.toLowerCase().includes(q) || l.owner.toLowerCase().includes(q) || l.label.toLowerCase().includes(q))
})

const allSelected = computed(() => visible.value.length > 0 && visible.value.every(l => selected.value.has(l.id)))

const totals = computed(() => ({
	total: links.value.length,
	editable: links.value.filter(l => l.canEdit).length,
	owners: new Set(links.value.map(l => l.owner)).size,
}))

function toggleAll(on: boolean) {
	const next = new Set(selected.value)
	for (const l of visible.value) {
		if (on) {
			next.add(l.id)
		} else {
			next.delete(l.id)
		}
	}
	selected.value = next
}

function toggle(id: number, on: boolean) {
	const next = new Set(selected.value)
	if (on) {
		next.add(id)
	} else {
		next.delete(id)
	}
	selected.value = next
}

async function load() {
	loading.value = true
	try {
		const res = await api.shares(onlyNoExpiry.value)
		links.value = res.links
		truncated.value = res.truncated
		selected.value = new Set([...selected.value].filter(id => res.links.some(l => l.id === id)))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

watch(onlyNoExpiry, load)

function report(res: BulkResult, okText: string) {
	if (res.done > 0) {
		showSuccess(okText)
	}
	if (res.failed.length > 0) {
		showError(n(APP_ID, '%n link could not be changed: {error}', '%n links could not be changed: {error}', res.failed.length, { error: res.failed[0]!.error }))
	}
}

async function setExpiry() {
	const ids = [...selected.value]
	const days = Number(expiry.value.id)
	working.value = true
	try {
		const res = await api.expireShares(ids, days)
		report(res, n(APP_ID, 'Expiration date set for %n link', 'Expiration date set for %n links', res.done))
		selected.value = new Set()
		await load()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		working.value = false
	}
}

async function remove() {
	const ids = [...selected.value]
	let ok = false
	try {
		ok = await showConfirmation({
			name: n(APP_ID, 'Delete %n public link?', 'Delete %n public links?', ids.length),
			text: t(APP_ID, 'Everybody who has the link loses access immediately. The files themselves are not deleted. The owners are not informed.'),
			labelConfirm: t(APP_ID, 'Delete links'),
			labelReject: t(APP_ID, 'Cancel'),
			severity: 'error',
		})
	} catch {
		return
	}
	if (!ok) {
		return
	}
	working.value = true
	try {
		const res = await api.deleteShares(ids)
		report(res, n(APP_ID, '%n link deleted', '%n links deleted', res.done))
		selected.value = new Set()
		await load()
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		working.value = false
	}
}

onMounted(load)
</script>

<template>
	<div>
		<ViewHeader :title="t(APP_ID, 'Public links')" :description="t(APP_ID, 'Links without password that anybody with the address can open')">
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
			<StatTile :label="onlyNoExpiry ? t(APP_ID, 'Without password and expiration date') : t(APP_ID, 'Without password')" :value="totals.total" :tone="totals.total ? 'warning' : undefined">
				<template #icon>
					<IconLink :size="22" />
				</template>
			</StatTile>
			<StatTile :label="t(APP_ID, 'Of these editable')"
				:value="totals.editable"
				:hint="t(APP_ID, 'anybody can change or upload files')"
				:tone="totals.editable ? 'error' : undefined">
				<template #icon>
					<IconLink :size="22" />
				</template>
			</StatTile>
			<StatTile :label="t(APP_ID, 'Owners')" :value="totals.owners">
				<template #icon>
					<IconLink :size="22" />
				</template>
			</StatTile>
		</div>

		<div class="filters">
			<NcTextField v-model="search"
				:label="t(APP_ID, 'Search path or owner')"
				trailing-button-icon="close"
				:show-trailing-button="search !== ''"
				@trailing-button-click="search = ''">
				<IconMagnify :size="20" />
			</NcTextField>
			<NcCheckboxRadioSwitch v-model="onlyNoExpiry">
				{{ t(APP_ID, 'Only links without expiration date') }}
			</NcCheckboxRadioSwitch>
		</div>

		<div v-if="selected.size" class="bulk">
			<strong>{{ n(APP_ID, '%n selected', '%n selected', selected.size) }}</strong>
			<NcSelect v-model="expiry"
				class="bulk__select"
				:options="expiryOptions"
				:clearable="false"
				:input-label="t(APP_ID, 'Expires')" />
			<NcButton variant="primary" :disabled="working" @click="setExpiry">
				<template #icon>
					<NcLoadingIcon v-if="working" :size="20" />
					<IconCalendarClock v-else :size="20" />
				</template>
				{{ t(APP_ID, 'Set expiration date') }}
			</NcButton>
			<NcButton variant="error" :disabled="working" @click="remove">
				<template #icon>
					<IconDelete :size="20" />
				</template>
				{{ t(APP_ID, 'Delete links') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="truncated" type="info">
			{{ t(APP_ID, 'Only the 2000 newest links are shown.') }}
		</NcNoteCard>

		<div v-if="loading && !links.length" class="center">
			<NcLoadingIcon :size="44" />
		</div>
		<NcEmptyContent v-else-if="!visible.length" :name="t(APP_ID, 'No public links without password')">
			<template #icon>
				<IconShieldCheck />
			</template>
		</NcEmptyContent>

		<div v-else class="table-wrap">
			<table class="table">
				<thead>
					<tr>
						<th class="check">
							<NcCheckboxRadioSwitch :model-value="allSelected" :aria-label="t(APP_ID, 'Select all')" @update:model-value="toggleAll" />
						</th>
						<th>{{ t(APP_ID, 'File or folder') }}</th>
						<th>{{ t(APP_ID, 'Owner') }}</th>
						<th>{{ t(APP_ID, 'Access') }}</th>
						<th>{{ t(APP_ID, 'Created') }}</th>
						<th>{{ t(APP_ID, 'Expires') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="l in visible" :key="l.id" :class="{ selected: selected.has(l.id) }">
						<td class="check">
							<NcCheckboxRadioSwitch :model-value="selected.has(l.id)" :aria-label="t(APP_ID, 'Select')" @update:model-value="(v: boolean) => toggle(l.id, v)" />
						</td>
						<td class="path" :title="l.path">
							{{ l.path }}
							<div v-if="l.label" class="small muted">
								{{ l.label }}
							</div>
						</td>
						<td>{{ l.ownerName }}</td>
						<td>
							<span class="badge" :class="{ 'badge--edit': l.canEdit }">
								{{ l.canEdit ? t(APP_ID, 'Can edit') : t(APP_ID, 'View only') }}
							</span>
						</td>
						<td :title="formatDateTime(l.created)">
							{{ relativeTime(l.created) }}
						</td>
						<td>{{ l.expiration ?? t(APP_ID, 'never') }}</td>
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
	grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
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

.bulk {
	position: sticky;
	top: 0;
	z-index: 2;
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 10px 14px;
	padding: 10px 14px;
	margin-bottom: 12px;
	border-radius: var(--border-radius-element, 10px);
	background: var(--color-primary-element-light);
}

.bulk strong {
	align-self: center;
}

.bulk__select {
	min-width: 180px;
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
	padding: 6px 12px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.table tr:last-child td {
	border-bottom: none;
}

.table tr.selected td {
	background: var(--color-primary-element-light);
}

.check {
	width: 44px;
}

.path {
	max-width: 420px;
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

.badge--edit {
	background: color-mix(in srgb, var(--color-error) 18%, transparent);
	color: var(--color-error-text);
	font-weight: 600;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.small {
	font-size: 12px;
}
</style>
