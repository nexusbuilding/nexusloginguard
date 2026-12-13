<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcSettingsSelectGroup from '@nextcloud/vue/components/NcSettingsSelectGroup'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ref } from 'vue'
import IconBellRing from 'vue-material-design-icons/BellRing.vue'
import IconCheck from 'vue-material-design-icons/Check.vue'
import { api, errorMessage, type NotifyConfig } from './api.ts'
import { APP_ID } from './utils.ts'
import '@nextcloud/dialogs/style.css'

const initial = loadState<{ allowedGroups: string[], managersCanEnable: boolean, retentionDays: number }>(APP_ID, 'admin-config', {
	allowedGroups: [],
	managersCanEnable: false,
	retentionDays: 90,
})

const groups = ref<string[]>(initial.allowedGroups)
const managersCanEnable = ref(initial.managersCanEnable)
const retentionDays = ref<string | number>(initial.retentionDays)
const saving = ref(false)

const appUrl = generateUrl('/apps/nexusloginguard/')

// ---- security alerts
interface UserOption { id: string, displayName: string }
const notifyInitial = loadState<NotifyConfig & { userNames: UserOption[], groupNames: UserOption[], recipientCount: number }>(APP_ID, 'notify-config', {
	users: [],
	groups: [],
	bell: true,
	mail: false,
	triggers: { adminCountry: true, attack: true, policyLock: true, critical: true, travel: true },
	thresholds: { sprayNames: 5, targetIps: 5, spikeMin: 30 },
	userNames: [],
	groupNames: [],
	recipientCount: 0,
})

const notifyUsers = ref<UserOption[]>(notifyInitial.userNames)
const notifyGroups = ref<string[]>(notifyInitial.groups)
const bell = ref(notifyInitial.bell)
const mail = ref(notifyInitial.mail)
const triggers = ref({ ...notifyInitial.triggers })
const sprayNames = ref<string | number>(notifyInitial.thresholds.sprayNames)
const targetIps = ref<string | number>(notifyInitial.thresholds.targetIps)
const spikeMin = ref<string | number>(notifyInitial.thresholds.spikeMin)
const recipientCount = ref(notifyInitial.recipientCount)
const userOptions = ref<UserOption[]>([])
const searchingUsers = ref(false)
const savingNotify = ref(false)
const testing = ref(false)

let searchTimer: number | undefined
/**
 * Search accounts for the recipient picker
 * @param query search term
 */
function searchUsers(query: string) {
	window.clearTimeout(searchTimer)
	searchTimer = window.setTimeout(async () => {
		searchingUsers.value = true
		try {
			const res = await axios.get(generateOcsUrl('core/autocomplete/get'), {
				params: { search: query, itemType: 'nexusloginguard', itemId: 'alerts', shareTypes: [0], limit: 20 },
			})
			userOptions.value = (res.data.ocs.data as { id: string, label: string }[]).map(u => ({ id: u.id, displayName: u.label }))
		} catch {
			userOptions.value = []
		} finally {
			searchingUsers.value = false
		}
	}, 250)
}

async function saveNotify() {
	savingNotify.value = true
	try {
		const res = await api.saveNotifications({
			users: notifyUsers.value.map(u => u.id),
			groups: notifyGroups.value,
			bell: bell.value,
			mail: mail.value,
			triggers: triggers.value,
			thresholds: {
				sprayNames: Number(sprayNames.value) || 5,
				targetIps: Number(targetIps.value) || 5,
				spikeMin: Number(spikeMin.value) || 30,
			},
		})
		recipientCount.value = res.recipientCount ?? 0
		sprayNames.value = res.thresholds.sprayNames
		targetIps.value = res.thresholds.targetIps
		spikeMin.value = res.thresholds.spikeMin
		showSuccess(t(APP_ID, 'Settings saved'))
	} catch (e) {
		showError(t(APP_ID, 'Could not save settings: {error}', { error: errorMessage(e) }))
	} finally {
		savingNotify.value = false
	}
}

async function sendTest() {
	testing.value = true
	try {
		await saveNotify()
		const res = await api.testNotification()
		if (res.recipients === 0) {
			showError(t(APP_ID, 'No recipients – choose accounts or groups first'))
			return
		}
		const parts = [n(APP_ID, 'Test sent to %n recipient', 'Test sent to %n recipients', res.recipients)]
		if (res.mail) {
			parts.push(t(APP_ID, 'e-mails: {sent} sent, {failed} failed, {missing} without address', {
				sent: String(res.mail.sent), failed: String(res.mail.failed), missing: String(res.mail.noAddress),
			}))
		}
		if (res.mail && res.mail.failed > 0) {
			showError(parts.join(' – ') + '. ' + t(APP_ID, 'Check the e-mail server settings.'))
		} else {
			showSuccess(parts.join(' – '))
		}
	} catch (e) {
		showError(errorMessage(e))
	} finally {
		testing.value = false
	}
}

async function save() {
	saving.value = true
	try {
		const res = await api.saveSettings({
			groups: groups.value,
			managersCanEnable: managersCanEnable.value,
			retentionDays: Math.max(1, Number(retentionDays.value) || 90),
		})
		groups.value = res.allowedGroups
		managersCanEnable.value = res.managersCanEnable
		retentionDays.value = res.retentionDays
		showSuccess(t(APP_ID, 'Settings saved'))
	} catch (e) {
		showError(t(APP_ID, 'Could not save settings: {error}', { error: errorMessage(e) }))
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<NcSettingsSection :name="t(APP_ID, 'Login Guard')"
		:description="t(APP_ID, 'Administrators always have access. Additionally, members of the groups below can view failed logins and lift brute-force blocks.')">
		<div class="lg-settings">
			<div class="lg-settings__field">
				<label class="lg-settings__label" for="lg-settings-groups">{{ t(APP_ID, 'Groups with access') }}</label>
				<NcSettingsSelectGroup id="lg-settings-groups"
					v-model="groups"
					class="lg-settings__groups"
					:label="t(APP_ID, 'Groups with access')"
					:placeholder="t(APP_ID, 'Select groups …')" />
			</div>

			<NcCheckboxRadioSwitch v-model="managersCanEnable" type="switch">
				{{ t(APP_ID, 'These groups may unlock accounts locked by the password policy and re-enable disabled accounts (never administrator accounts)') }}
			</NcCheckboxRadioSwitch>

			<NcTextField v-model="retentionDays"
				class="lg-settings__retention"
				type="number"
				min="1"
				max="3650"
				:label="t(APP_ID, 'Keep failed logins for (days)')"
				:helper-text="t(APP_ID, 'Older entries are removed automatically by a background job.')" />

			<div class="lg-settings__actions">
				<NcButton variant="primary" :disabled="saving" @click="save">
					<template #icon>
						<NcLoadingIcon v-if="saving" :size="20" />
						<IconCheck v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Save') }}
				</NcButton>
				<NcButton variant="tertiary" :href="appUrl">
					{{ t(APP_ID, 'Open Login Guard') }}
				</NcButton>
			</div>
		</div>
	</NcSettingsSection>

	<NcSettingsSection :name="t(APP_ID, 'Login Guard: security alerts')"
		:description="t(APP_ID, 'Selected people are informed about attacks and suspicious logins – in the notification bell (with push to the mobile apps) and / or by e-mail. The same alert is sent at most every few hours.')">
		<div class="lg-settings">
			<div class="lg-settings__field">
				<label class="lg-settings__label" for="lg-notify-users">{{ t(APP_ID, 'Recipients') }}</label>
				<NcSelect v-model="notifyUsers"
					input-id="lg-notify-users"
					class="lg-settings__groups"
					:options="userOptions"
					label="displayName"
					:multiple="true"
					:loading="searchingUsers"
					:filterable="false"
					:placeholder="t(APP_ID, 'Search accounts …')"
					:aria-label-combobox="t(APP_ID, 'Recipients')"
					@search="searchUsers" />
				<label class="lg-settings__label" for="lg-notify-groups">{{ t(APP_ID, 'Recipient groups') }}</label>
				<NcSettingsSelectGroup id="lg-notify-groups"
					v-model="notifyGroups"
					class="lg-settings__groups"
					:label="t(APP_ID, 'Recipient groups')"
					:placeholder="t(APP_ID, 'Select groups …')" />
				<p class="lg-settings__hint">
					{{ n(APP_ID, 'Currently %n person receives alerts.', 'Currently %n people receive alerts.', recipientCount) }}
				</p>
			</div>

			<div class="lg-settings__field">
				<span class="lg-settings__label">{{ t(APP_ID, 'Channels') }}</span>
				<NcCheckboxRadioSwitch v-model="bell" type="switch">
					{{ t(APP_ID, 'Notification bell and push to the mobile apps') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="mail" type="switch">
					{{ t(APP_ID, 'E-mail (sent by the background job, needs a configured mail server)') }}
				</NcCheckboxRadioSwitch>
			</div>

			<div class="lg-settings__field">
				<span class="lg-settings__label">{{ t(APP_ID, 'Alert when') }}</span>
				<NcCheckboxRadioSwitch v-model="triggers.adminCountry">
					{{ t(APP_ID, 'an administrator signs in from a country never used before') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="triggers.attack">
					{{ t(APP_ID, 'an attack is detected (password spraying, distributed attack on one account, unusual spike)') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="triggers.policyLock">
					{{ t(APP_ID, 'the password policy locks an account after too many failed logins') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="triggers.critical">
					{{ t(APP_ID, 'critical changes happen (new administrator, admin disables two-factor authentication, app enabled, new app password of an admin, admin login from a network that is not allowed)') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="triggers.travel">
					{{ t(APP_ID, 'an account signs in from two countries that are too far apart for the time in between (impossible travel)') }}
				</NcCheckboxRadioSwitch>
				<NcNoteCard v-if="triggers.adminCountry" type="info" class="lg-settings__note">
					{{ t(APP_ID, 'The first login of each administrator after the update is learned as known country. Country data is downloaded automatically when saving.') }}
				</NcNoteCard>
			</div>

			<div class="lg-settings__field">
				<span class="lg-settings__label">{{ t(APP_ID, 'Attack detection (per hour)') }}</span>
				<div class="lg-settings__numbers">
					<NcTextField v-model="sprayNames"
						type="number"
						min="2"
						:label="t(APP_ID, 'Login names per IP')"
						:helper-text="t(APP_ID, 'Password spraying')" />
					<NcTextField v-model="targetIps"
						type="number"
						min="2"
						:label="t(APP_ID, 'IP addresses per account')"
						:helper-text="t(APP_ID, 'Distributed attack')" />
					<NcTextField v-model="spikeMin"
						type="number"
						min="5"
						:label="t(APP_ID, 'Failed logins')"
						:helper-text="t(APP_ID, 'Spike, also 3 × the usual rate')" />
				</div>
			</div>

			<div class="lg-settings__actions">
				<NcButton variant="primary" :disabled="savingNotify || testing" @click="saveNotify">
					<template #icon>
						<NcLoadingIcon v-if="savingNotify && !testing" :size="20" />
						<IconCheck v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Save') }}
				</NcButton>
				<NcButton variant="secondary" :disabled="savingNotify || testing" @click="sendTest">
					<template #icon>
						<NcLoadingIcon v-if="testing" :size="20" />
						<IconBellRing v-else :size="20" />
					</template>
					{{ t(APP_ID, 'Save and send test') }}
				</NcButton>
			</div>
		</div>
	</NcSettingsSection>
</template>

<style scoped>
.lg-settings {
	display: flex;
	flex-direction: column;
	gap: 16px;
	max-width: 560px;
}

.lg-settings__field {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.lg-settings__label {
	font-weight: 600;
}

.lg-settings__groups {
	width: 100%;
}

.lg-settings__retention {
	max-width: 380px;
}

.lg-settings__hint {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.lg-settings__note {
	margin: 4px 0 0;
}

.lg-settings__numbers {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
	gap: 12px;
}

.lg-settings__actions {
	display: flex;
	gap: 8px;
}
</style>
