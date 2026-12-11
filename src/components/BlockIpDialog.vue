<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, ref, watch } from 'vue'
import IconCancel from 'vue-material-design-icons/Cancel.vue'
import { api, errorMessage } from '../api.ts'
import { blockRulesChanged, store } from '../store.ts'
import { APP_ID } from '../utils.ts'

type Option = { id: string, label: string }

const durations: Option[] = [
	{ id: '0', label: t(APP_ID, 'Permanently') },
	{ id: '1', label: t(APP_ID, '24 hours') },
	{ id: '7', label: t(APP_ID, '7 days') },
	{ id: '30', label: t(APP_ID, '30 days') },
	{ id: '365', label: t(APP_ID, '1 year') },
]

const scope = ref<'ip' | 'net'>('ip')
const comment = ref('')
const duration = ref<Option>(durations[0]!)
const saving = ref(false)
const error = ref('')

const isV6 = computed(() => store.blockDialog.ip.includes(':'))
const value = computed(() => {
	const ip = store.blockDialog.ip.trim()
	if (scope.value === 'ip' || ip.includes('/')) {
		return ip
	}
	return `${ip}/${isV6.value ? 64 : 24}`
})

watch(() => store.blockDialog.open, (open) => {
	if (open) {
		scope.value = 'ip'
		comment.value = ''
		duration.value = durations[0]!
		error.value = ''
	}
})

async function submit() {
	if (!value.value) {
		return
	}
	saving.value = true
	error.value = ''
	try {
		const rule = await api.blockIp(value.value, comment.value, Number(duration.value.id))
		showSuccess(t(APP_ID, '{cidr} is blocked', { cidr: rule.cidr }))
		store.blockDialog.open = false
		blockRulesChanged()
	} catch (e) {
		error.value = errorMessage(e)
		showError(error.value)
	} finally {
		saving.value = false
	}
}
</script>

<template>
	<NcDialog v-model:open="store.blockDialog.open"
		:name="t(APP_ID, 'Block IP address')"
		size="normal">
		<form class="block-dialog" @submit.prevent="submit">
			<p class="block-dialog__intro">
				{{ t(APP_ID, 'Blocked addresses get "403 Forbidden" for every request – web interface, WebDAV, apps and public share links.') }}
			</p>

			<NcTextField v-model="store.blockDialog.ip"
				:label="t(APP_ID, 'IP address or network (CIDR)')"
				:placeholder="t(APP_ID, 'e.g. 203.0.113.17 or 203.0.113.0/24')" />

			<div v-if="!store.blockDialog.ip.includes('/')" class="block-dialog__scope">
				<NcCheckboxRadioSwitch v-model="scope"
					type="radio"
					value="ip"
					name="nlg-scope">
					{{ t(APP_ID, 'Only this address') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="scope"
					type="radio"
					value="net"
					name="nlg-scope">
					{{ isV6 ? t(APP_ID, 'The whole /64 network') : t(APP_ID, 'The whole /24 network (256 addresses)') }}
				</NcCheckboxRadioSwitch>
			</div>

			<NcSelect v-model="duration"
				:options="durations"
				:clearable="false"
				:searchable="false"
				:input-label="t(APP_ID, 'Duration')" />

			<NcTextField v-model="comment" :label="t(APP_ID, 'Comment (optional)')" :placeholder="t(APP_ID, 'e.g. brute-force attack from cloud server')" />

			<p class="block-dialog__preview">
				{{ t(APP_ID, 'Will be blocked:') }} <code>{{ value }}</code>
			</p>

			<NcNoteCard v-if="error" type="error">
				{{ error }}
			</NcNoteCard>
		</form>

		<template #actions>
			<NcButton variant="tertiary" @click="store.blockDialog.open = false">
				{{ t(APP_ID, 'Cancel') }}
			</NcButton>
			<NcButton variant="error" :disabled="saving || !value" @click="submit">
				<template #icon>
					<NcLoadingIcon v-if="saving" :size="20" />
					<IconCancel v-else :size="20" />
				</template>
				{{ t(APP_ID, 'Block') }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style scoped>
.block-dialog {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.block-dialog__intro,
.block-dialog__preview {
	color: var(--color-text-maxcontrast);
}

.block-dialog__preview code {
	font-family: var(--font-face-monospace, monospace);
	color: var(--color-main-text);
	font-weight: 600;
}

.block-dialog__scope {
	display: flex;
	flex-direction: column;
}
</style>
