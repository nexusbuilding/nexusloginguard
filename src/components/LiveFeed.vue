<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import type { FeedItem } from '../api.ts'

import { n, t } from '@nextcloud/l10n'
import IconAccountAlert from 'vue-material-design-icons/AccountAlert.vue'
import IconCancel from 'vue-material-design-icons/Cancel.vue'
import IconHistory from 'vue-material-design-icons/History.vue'
import IconShieldAccount from 'vue-material-design-icons/ShieldAccount.vue'
import CountryBadge from './CountryBadge.vue'
import { actionLabel, APP_ID, clientLabel, failureReason, formatDateTime, relativeTime } from '../utils.ts'

defineProps<{ items: FeedItem[] }>()
const emit = defineEmits<{ (e: 'ip', ip: string): void }>()

/**
 * Pseudo codes of the backend are not shown as a country
 * @param cc country code from the backend
 */
const realCountry = (cc: string): string | null => /^[A-Z]{2}$/.test(cc) && cc !== 'ZZ' && cc !== 'XP' ? cc : null

function ruleLabel(rule: string): string {
	if (rule.startsWith('country:')) {
		return t(APP_ID, 'country rule')
	}
	return t(APP_ID, 'IP block')
}
</script>

<template>
	<ol class="live-feed">
		<li v-for="(item, i) in items"
			:key="`${item.type}-${item.ts}-${item.ip}-${item.name}-${i}`"
			class="live-feed__item"
			:class="`live-feed__item--${item.type}`">
			<span class="live-feed__icon" aria-hidden="true">
				<IconAccountAlert v-if="item.type === 'failed'" :size="18" />
				<IconCancel v-else-if="item.type === 'rejected'" :size="18" />
				<IconShieldAccount v-else-if="item.type === 'login'" :size="18" />
				<IconHistory v-else :size="18" />
			</span>
			<div class="live-feed__body">
				<div class="live-feed__title">
					<template v-if="item.type === 'failed'">
						{{ t(APP_ID, 'Failed login') }}: <strong>{{ item.name || '–' }}</strong>
						<span class="live-feed__muted">· {{ failureReason(item.detail) }}</span>
					</template>
					<template v-else-if="item.type === 'rejected'">
						{{ t(APP_ID, 'Request rejected') }}
						<span class="live-feed__muted">· {{ ruleLabel(item.detail) }} · {{ n(APP_ID, '%n request', '%n requests', item.count) }}</span>
					</template>
					<template v-else-if="item.type === 'login'">
						{{ t(APP_ID, 'Admin login') }}: <strong>{{ item.name }}</strong>
						<span class="live-feed__muted">· {{ clientLabel(item.detail) }}</span>
						<span v-if="item.flag" class="live-feed__flag">{{ t(APP_ID, 'New country') }}</span>
					</template>
					<template v-else>
						{{ actionLabel(item.detail) }}: <strong>{{ item.name }}</strong>
						<span v-if="item.actor" class="live-feed__muted">· {{ t(APP_ID, 'by {actor}', { actor: item.actor }) }}</span>
					</template>
				</div>
				<div v-if="item.ip" class="live-feed__meta">
					<button type="button" class="live-feed__ip" @click="emit('ip', item.ip)">
						{{ item.ip }}
					</button>
					<CountryBadge :cc="realCountry(item.country)" />
				</div>
			</div>
			<time class="live-feed__time" :datetime="new Date(item.ts * 1000).toISOString()" :title="formatDateTime(item.ts)">
				{{ relativeTime(item.ts) }}
			</time>
		</li>
	</ol>
</template>

<style scoped>
.live-feed {
	margin: 0;
	padding: 0;
	list-style: none;
}

.live-feed__item {
	display: grid;
	grid-template-columns: 30px 1fr auto;
	gap: 10px;
	align-items: start;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
	animation: live-feed-in .35s ease-out;
}

.live-feed__item:last-child {
	border-bottom: none;
}

@keyframes live-feed-in {
	from {
		opacity: 0;
		transform: translateY(-4px);
	}
}

.live-feed__icon {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 30px;
	height: 30px;
	border-radius: 50%;
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.live-feed__item--failed .live-feed__icon {
	background: color-mix(in srgb, var(--color-error-text) 14%, transparent);
	color: var(--color-error-text);
}

.live-feed__item--rejected .live-feed__icon {
	background: color-mix(in srgb, var(--color-warning-text) 16%, transparent);
	color: var(--color-warning-text);
}

.live-feed__item--login .live-feed__icon {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.live-feed__body {
	min-width: 0;
}

.live-feed__title {
	overflow-wrap: anywhere;
	line-height: 1.4;
}

.live-feed__muted {
	margin-inline-start: .3em;
	color: var(--color-text-maxcontrast);
}

.live-feed__flag {
	display: inline-block;
	margin-inline-start: 6px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill, 10px);
	background: var(--color-warning);
	color: var(--color-warning-text, #000);
	font-size: 11px;
	font-weight: 600;
	line-height: 18px;
	vertical-align: middle;
}

.live-feed__meta {
	display: flex;
	align-items: center;
	gap: 6px;
	margin-top: 2px;
}

.live-feed__ip {
	margin: 0;
	padding: 0;
	min-height: 0;
	border: none;
	background: none;
	color: var(--color-text-maxcontrast);
	font-family: var(--font-face-monospace, monospace);
	font-size: 12px;
	cursor: pointer;
}

.live-feed__ip:hover,
.live-feed__ip:focus-visible {
	color: var(--color-main-text);
	text-decoration: underline;
}

.live-feed__time {
	color: var(--color-text-maxcontrast);
	font-size: 12px;
	white-space: nowrap;
}
</style>
