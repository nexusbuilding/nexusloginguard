<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import { computed } from 'vue'
import { countryName } from '../countries.ts'

const props = defineProps<{ cc?: string | null }>()
const name = computed(() => props.cc ? countryName(props.cc) : '')
</script>

<template>
	<span v-if="cc"
		class="country-badge"
		:title="name"
		:aria-label="name">{{ cc }}</span>
</template>

<style scoped>
.country-badge {
	display: inline-block;
	min-width: 26px;
	padding: 0 5px;
	border-radius: var(--border-radius-small, 4px);
	border: 1px solid var(--color-border-dark);
	color: var(--color-text-maxcontrast);
	font-size: 11px;
	font-weight: 600;
	line-height: 16px;
	text-align: center;
	letter-spacing: .03em;
	text-transform: uppercase;
	vertical-align: middle;
	font-family: var(--font-face);
}
</style>
