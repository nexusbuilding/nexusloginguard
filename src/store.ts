/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { reactive } from 'vue'

/** Small shared state: the "block IP" dialog can be opened from every view */
export const store = reactive({
	blockDialog: { open: false, ip: '' },
	/** Increased after a block rule changed, views watch it to reload */
	blockVersion: 0,
})

/**
 * @param ip address to prefill
 */
export function openBlockDialog(ip: string): void {
	store.blockDialog.ip = ip
	store.blockDialog.open = true
}

export function blockRulesChanged(): void {
	store.blockVersion++
}
