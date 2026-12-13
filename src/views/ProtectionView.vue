<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref } from 'vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import IconRobot from 'vue-material-design-icons/Robot.vue'
import IconShieldAccount from 'vue-material-design-icons/ShieldAccount.vue'
import IconBug from 'vue-material-design-icons/Bug.vue'
import ViewHeader from '../components/ViewHeader.vue'
import { api, errorMessage, type ProtectionState } from '../api.ts'
import { countryName, countryOptions } from '../countries.ts'
import { blockRulesChanged } from '../store.ts'
import { APP_ID } from '../utils.ts'

type Option = { id: string, label: string }

const loading = ref(true)
const saving = ref(false)
const state = ref<ProtectionState | null>(null)

const autoBlock = ref(false)
const autoBlockAttempts = ref<string | number>(20)
const autoBlockSpray = ref(true)
const autoBlockDays = ref<Option | null>(null)
const honeypot = ref(false)
const honeypotText = ref('')
const adminRestrict = ref(false)
const adminNetworksText = ref('')
const adminCountries = ref<Option[]>([])

const durations: Option[] = [
	{ id: '1', label: t(APP_ID, '1 day') },
	{ id: '7', label: t(APP_ID, '7 days') },
	{ id: '30', label: t(APP_ID, '30 days') },
	{ id: '0', label: t(APP_ID, 'Permanently') },
]
const allCountries = countryOptions()

const lines = (text: string): string[] => text.split(/[\n,;]+/).map(s => s.trim()).filter(s => s !== '')

function apply(s: ProtectionState) {
	state.value = s
	const c = s.config
	autoBlock.value = c.autoBlock
	autoBlockAttempts.value = c.autoBlockAttempts
	autoBlockSpray.value = c.autoBlockSpray
	autoBlockDays.value = durations.find(d => d.id === String(c.autoBlockDays)) ?? durations[1]!
	honeypot.value = c.honeypot
	honeypotText.value = c.honeypotNames.join('\n')
	adminRestrict.value = c.adminRestrict
	adminNetworksText.value = c.adminNetworks.join('\n')
	adminCountries.value = c.adminCountries.map(cc => allCountries.find(o => o.id === cc) ?? { id: cc, label: cc })
}

const currentAddress = computed(() => {
	if (!state.value) {
		return ''
	}
	const cc = state.value.currentCountry
	return cc ? `${state.value.currentIp} (${countryName(cc)})` : state.value.currentIp
})

const geoMissing = computed(() => (state.value?.geo.rows ?? 0) === 0)

function addCurrentNetwork() {
	if (!state.value) {
		return
	}
	const ip = state.value.currentIp
	const entry = ip.includes(':') ? `${ip}/64` : ip
	const list = lines(adminNetworksText.value)
	if (!list.includes(entry)) {
		list.push(entry)
	}
	adminNetworksText.value = list.join('\n')
}

async function load() {
	loading.value = true
	try {
		apply(await api.protection())
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		loading.value = false
	}
}

async function save() {
	saving.value = true
	try {
		apply(await api.saveProtection({
			autoBlock: autoBlock.value,
			autoBlockAttempts: Number(autoBlockAttempts.value) || 20,
			autoBlockSpray: autoBlockSpray.value,
			autoBlockDays: Number(autoBlockDays.value?.id ?? 7),
			honeypot: honeypot.value,
			honeypotNames: lines(honeypotText.value),
			adminRestrict: adminRestrict.value,
			adminNetworks: lines(adminNetworksText.value),
			adminCountries: adminCountries.value.map(o => o.id),
		}))
		blockRulesChanged()
		showSuccess(t(APP_ID, 'Settings saved'))
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		saving.value = false
	}
}

function resetHoneypot() {
	if (state.value) {
		honeypotText.value = state.value.defaultHoneypot.join('\n')
	}
}

onMounted(load)
</script>

<template>
	<div>
		<ViewHeader :title="t(APP_ID, 'Protection')" :description="t(APP_ID, 'Stop attackers automatically and restrict where administrators can sign in')" />

		<div v-if="loading" class="center">
			<NcLoadingIcon :size="44" />
		</div>

		<template v-else-if="state">
			<section class="card">
				<div class="card__head">
					<IconRobot :size="22" />
					<h3>{{ t(APP_ID, 'Automatic blocking') }}</h3>
				</div>
				<p class="muted">
					{{ t(APP_ID, 'Addresses that attack your instance are blocked for all requests, like a permanent block you set by hand. Internal addresses, exceptions and addresses an administrator signed in from in the last 7 days are never blocked automatically.') }}
				</p>
				<NcCheckboxRadioSwitch v-model="autoBlock" type="switch">
					{{ t(APP_ID, 'Block attacking addresses automatically') }}
				</NcCheckboxRadioSwitch>
				<div class="fields" :class="{ disabled: !autoBlock }">
					<NcTextField v-model="autoBlockAttempts"
						type="number"
						min="3"
						:disabled="!autoBlock"
						:label="t(APP_ID, 'Failed logins per hour')"
						:helper-text="t(APP_ID, 'from the same address')" />
					<NcSelect v-model="autoBlockDays"
						:options="durations"
						:clearable="false"
						:disabled="!autoBlock && !honeypot"
						:input-label="t(APP_ID, 'Block duration')" />
				</div>
				<NcCheckboxRadioSwitch v-model="autoBlockSpray" :disabled="!autoBlock">
					{{ t(APP_ID, 'Also block on password spraying (one address tries many login names)') }}
				</NcCheckboxRadioSwitch>
			</section>

			<section class="card">
				<div class="card__head">
					<IconBug :size="22" />
					<h3>{{ t(APP_ID, 'Trap login names (honeypot)') }}</h3>
				</div>
				<p class="muted">
					{{ t(APP_ID, 'Bots try typical names like "admin" or "root". If such a name is used and no account with this name exists, the address is blocked at the first attempt.') }}
				</p>
				<NcCheckboxRadioSwitch v-model="honeypot" type="switch">
					{{ t(APP_ID, 'Block addresses that use a trap login name') }}
				</NcCheckboxRadioSwitch>
				<NcTextArea v-model="honeypotText"
					:disabled="!honeypot"
					:label="t(APP_ID, 'Trap login names (one per line)')"
					resize="vertical"
					rows="5" />
				<NcButton variant="tertiary" :disabled="!honeypot" @click="resetHoneypot">
					{{ t(APP_ID, 'Restore suggestions') }}
				</NcButton>
			</section>

			<section class="card">
				<div class="card__head">
					<IconShieldAccount :size="22" />
					<h3>{{ t(APP_ID, 'Administrator access') }}</h3>
				</div>
				<p class="muted">
					{{ t(APP_ID, 'Administrators can only sign in and work from the allowed networks or countries – a stolen admin password is useless from anywhere else. Other accounts are not affected. Internal addresses are always allowed.') }}
				</p>
				<NcCheckboxRadioSwitch v-model="adminRestrict" type="switch">
					{{ t(APP_ID, 'Restrict administrator access') }}
				</NcCheckboxRadioSwitch>

				<div class="admin-grid" :class="{ disabled: !adminRestrict }">
					<div>
						<NcTextArea v-model="adminNetworksText"
							:disabled="!adminRestrict"
							:label="t(APP_ID, 'Allowed networks (one per line)')"
							:placeholder="'203.0.113.0/24\n2001:db8::/48'"
							resize="vertical"
							rows="4" />
						<NcButton variant="tertiary" :disabled="!adminRestrict" @click="addCurrentNetwork">
							{{ t(APP_ID, 'Add my current address ({ip})', { ip: state.currentIp }) }}
						</NcButton>
					</div>
					<NcSelect v-model="adminCountries"
						:options="allCountries"
						multiple
						:disabled="!adminRestrict"
						:close-on-select="false"
						:input-label="t(APP_ID, 'Allowed countries')"
						:placeholder="t(APP_ID, 'e.g. Germany')" />
				</div>

				<NcNoteCard v-if="adminRestrict && adminCountries.length && geoMissing" type="warning">
					{{ t(APP_ID, 'Country data has not been downloaded yet. Until then the country part is not checked and admins are allowed from everywhere.') }}
				</NcNoteCard>
				<NcNoteCard type="info">
					<p>{{ t(APP_ID, 'Your current address: {address}', { address: currentAddress }) }}</p>
					<p>{{ t(APP_ID, 'Saving is refused if it would lock you out. If you lock yourself out anyway, switch the restriction off on the server:') }}</p>
					<code class="cmd">occ config:app:set nexusloginguard admin_restrict --value=false --type=boolean</code>
				</NcNoteCard>
			</section>

			<div class="actions">
				<NcButton variant="primary" :disabled="saving" @click="save">
					<template #icon>
						<NcLoadingIcon v-if="saving" :size="20" />
						<IconCheck v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Save') }}
				</NcButton>
			</div>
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
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 16px 20px 20px;
	margin-bottom: 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	background: var(--color-main-background);
	max-width: 900px;
}

.card__head {
	display: flex;
	align-items: center;
	gap: 10px;
}

.card__head h3 {
	margin: 0;
	font-size: 16px;
	font-weight: 600;
}

.card p {
	margin: 0;
}

.muted {
	color: var(--color-text-maxcontrast);
	line-height: 1.5;
}

.fields {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
	gap: 12px;
	align-items: start;
}

.admin-grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
	gap: 16px;
	align-items: start;
}

.disabled {
	opacity: .6;
}

.cmd {
	display: block;
	margin-top: 6px;
	padding: 6px 10px;
	border-radius: var(--border-radius, 6px);
	background: var(--color-background-dark);
	font-family: var(--font-face-monospace, monospace);
	font-size: 12px;
	overflow-wrap: anywhere;
	user-select: all;
}

.actions {
	max-width: 900px;
	display: flex;
	justify-content: flex-end;
}
</style>
