<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import type { SecurityCheck } from '../api.ts'

import { n, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import IconAlert from 'vue-material-design-icons/Alert.vue'
import IconAlertOctagon from 'vue-material-design-icons/AlertOctagon.vue'
import IconCheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import IconInformation from 'vue-material-design-icons/Information.vue'
import IconOpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import { APP_ID } from '../utils.ts'

const props = defineProps<{ overall: 'ok' | 'warn' | 'bad', checks: SecurityCheck[] }>()

const groups = computed(() => {
	const labels: Record<SecurityCheck['group'], string> = {
		server: t(APP_ID, 'Server'),
		accounts: t(APP_ID, 'Accounts and login'),
		data: t(APP_ID, 'Data and sharing'),
		guard: t(APP_ID, 'Login Guard'),
	}
	return (Object.keys(labels) as SecurityCheck['group'][])
		.map(id => ({ id, label: labels[id], checks: props.checks.filter(c => c.group === id) }))
		.filter(g => g.checks.length > 0)
})

const counts = computed(() => ({
	bad: props.checks.filter(c => c.status === 'bad').length,
	warn: props.checks.filter(c => c.status === 'warn').length,
}))

const summary = computed(() => {
	if (props.overall === 'bad') {
		return n(APP_ID, '%n critical finding', '%n critical findings', counts.value.bad)
	}
	if (props.overall === 'warn') {
		return n(APP_ID, '%n recommendation', '%n recommendations', counts.value.warn)
	}
	return t(APP_ID, 'No findings')
})

const statusLabel = (s: SecurityCheck['status']): string => ({
	ok: t(APP_ID, 'OK'),
	info: t(APP_ID, 'Note'),
	warn: t(APP_ID, 'Recommendation'),
	bad: t(APP_ID, 'Critical'),
})[s]
</script>

<template>
	<div class="checks">
		<div class="checks__summary" :class="`checks__summary--${overall}`">
			<div class="checks__light" aria-hidden="true">
				<span :class="{ on: overall === 'bad' }" />
				<span :class="{ on: overall === 'warn' }" />
				<span :class="{ on: overall === 'ok' }" />
			</div>
			<div>
				<div class="checks__summary-title">
					{{ summary }}
				</div>
				<div class="checks__summary-sub">
					{{ n(APP_ID, '%n check', '%n checks', checks.length) }}
					<template v-if="counts.bad && counts.warn">
						· {{ n(APP_ID, '%n recommendation', '%n recommendations', counts.warn) }}
					</template>
				</div>
			</div>
		</div>

		<div class="checks__groups">
			<section v-for="g in groups" :key="g.id" class="checks__group">
				<h4>{{ g.label }}</h4>
				<ul>
					<li v-for="c in g.checks"
						:key="c.id"
						class="checks__item"
						:class="`checks__item--${c.status}`">
						<span class="checks__icon" :title="statusLabel(c.status)">
							<IconAlertOctagon v-if="c.status === 'bad'" :size="20" />
							<IconAlert v-else-if="c.status === 'warn'" :size="20" />
							<IconInformation v-else-if="c.status === 'info'" :size="20" />
							<IconCheckCircle v-else :size="20" />
							<span class="hidden-visually">{{ statusLabel(c.status) }}</span>
						</span>
						<div class="checks__text">
							<div class="checks__title">
								{{ c.title }}
								<a v-if="c.link"
									:href="c.link"
									class="checks__link"
									:title="t(APP_ID, 'Open settings')"
									:aria-label="t(APP_ID, 'Open settings')">
									<IconOpenInNew :size="14" />
								</a>
							</div>
							<div class="checks__detail">
								{{ c.detail }}
							</div>
							<div v-if="c.items.length" class="checks__items">
								<code v-for="item in c.items" :key="item">{{ item }}</code>
							</div>
						</div>
					</li>
				</ul>
			</section>
		</div>
	</div>
</template>

<style scoped>
.checks__summary {
	display: flex;
	align-items: center;
	gap: 14px;
	padding: 12px 14px;
	margin-bottom: 14px;
	border-radius: var(--border-radius-element, 12px);
	background: var(--color-background-hover);
}

.checks__light {
	display: flex;
	flex-direction: column;
	gap: 4px;
	padding: 6px 5px;
	border-radius: 10px;
	background: #1b2330;
}

.checks__light span {
	width: 12px;
	height: 12px;
	border-radius: 50%;
	background: #3a4353;
}

.checks__light span:nth-child(1).on {
	background: #ff4d61;
	box-shadow: 0 0 8px #ff4d61;
}

.checks__light span:nth-child(2).on {
	background: #ffb02e;
	box-shadow: 0 0 8px #ffb02e;
}

.checks__light span:nth-child(3).on {
	background: #3ad07a;
	box-shadow: 0 0 8px #3ad07a;
}

.checks__summary-title {
	font-size: 17px;
	font-weight: 700;
}

.checks__summary--bad .checks__summary-title {
	color: var(--color-error-text);
}

.checks__summary--warn .checks__summary-title {
	color: var(--color-warning-text);
}

.checks__summary--ok .checks__summary-title {
	color: var(--color-success-text);
}

.checks__summary-sub {
	color: var(--color-text-maxcontrast);
}

.checks__groups {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
	gap: 8px 24px;
}

.checks__group h4 {
	margin: 4px 0 2px;
	font-size: 13px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
	letter-spacing: .04em;
}

.checks__group ul {
	margin: 0;
	padding: 0;
	list-style: none;
}

.checks__item {
	display: flex;
	gap: 10px;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.checks__item:last-child {
	border-bottom: none;
}

.checks__icon {
	flex-shrink: 0;
	margin-top: 1px;
	color: var(--color-success-text);
}

.checks__item--bad .checks__icon {
	color: var(--color-error-text);
}

.checks__item--warn .checks__icon {
	color: var(--color-warning-text);
}

.checks__item--info .checks__icon {
	color: var(--color-text-maxcontrast);
}

.checks__text {
	min-width: 0;
}

.checks__title {
	display: flex;
	align-items: center;
	gap: 6px;
	font-weight: 600;
}

.checks__link {
	display: inline-flex;
	color: var(--color-text-maxcontrast);
}

.checks__link:hover,
.checks__link:focus-visible {
	color: var(--color-main-text);
}

.checks__detail {
	color: var(--color-text-maxcontrast);
	line-height: 1.45;
}

.checks__items {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-top: 4px;
}

.checks__items code {
	padding: 0 6px;
	border-radius: var(--border-radius-small, 4px);
	background: var(--color-background-dark);
	font-size: 12px;
}
</style>
