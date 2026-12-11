<!--
  - SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup lang="ts">
import type { Feature, FeatureCollection, Geometry } from 'geojson'
import type { GeometryCollection, Topology } from 'topojson-specification'
import type { CountryRow } from '../api.ts'

import { t } from '@nextcloud/l10n'
import { geoGraticule10, geoNaturalEarth1, geoPath } from 'd3-geo'
import { select } from 'd3-selection'
import { zoom as d3zoom, type D3ZoomEvent, zoomIdentity, type ZoomBehavior } from 'd3-zoom'
import { feature } from 'topojson-client'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import IconMinus from 'vue-material-design-icons/Minus.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconRestore from 'vue-material-design-icons/Restore.vue'
import centroidData from '../data/centroids.json'
import worldData from '../data/world.json'
import { countryName } from '../countries.ts'
import { APP_ID, formatNumber } from '../utils.ts'

export interface Layers { failed: boolean, rejected: boolean, logins: boolean }

const props = defineProps<{
	countries: CountryRow[]
	layers: Layers
	selected: string | null
	/** Countries that are currently blocked by the country rules */
	blockedCountries: string[]
}>()

const emit = defineEmits<{ (e: 'select', cc: string | null): void }>()

const WIDTH = 960
const HEIGHT = 470
const MAX_RADIUS = 26

const topology = worldData as unknown as Topology<{ countries: GeometryCollection }>
const shapes = (feature(topology, topology.objects.countries) as FeatureCollection<Geometry>).features
	.filter(f => f.id !== 'AQ') as Feature<Geometry>[]
const centroids = centroidData as unknown as Record<string, [number, number]>

const projection = geoNaturalEarth1().fitExtent([[8, 8], [WIDTH - 8, HEIGHT - 8]], { type: 'FeatureCollection', features: shapes })
const path = geoPath(projection)
const spherePath = path({ type: 'Sphere' }) ?? ''
const graticulePath = path(geoGraticule10()) ?? ''
const countryPaths = shapes.map(f => ({ cc: String(f.id), d: path(f) ?? '' }))

const byCc = computed(() => {
	const map = new Map<string, CountryRow>()
	for (const c of props.countries) {
		map.set(c.cc, c)
	}
	return map
})

const maxFailed = computed(() => Math.max(1, ...props.countries.map(c => c.failed)))

/**
 * Fill of a country: tinted by the number of failed logins (log scale)
 * @param cc country code
 */
function fill(cc: string): string {
	const row = byCc.value.get(cc)
	if (!row || !props.layers.failed || row.failed === 0) {
		return 'var(--lg-map-land)'
	}
	const share = Math.log(1 + row.failed) / Math.log(1 + maxFailed.value)
	return `color-mix(in srgb, var(--lg-map-failed) ${Math.round(18 + share * 52)}%, var(--lg-map-land))`
}

interface Bubble { cc: string, layer: keyof Layers, value: number, x: number, y: number, r: number }

const bubbles = computed<Bubble[]>(() => {
	const values: Bubble[] = []
	const max = Math.max(1, ...props.countries.flatMap(c => [
		props.layers.failed ? c.failed : 0,
		props.layers.rejected ? c.blocked : 0,
		props.layers.logins ? c.logins : 0,
	]))
	for (const c of props.countries) {
		const pos = centroids[c.cc]
		const xy = pos ? projection(pos) : null
		if (!xy) {
			continue
		}
		const add = (layer: keyof Layers, value: number) => {
			if (props.layers[layer] && value > 0) {
				values.push({ cc: c.cc, layer, value, x: xy[0], y: xy[1], r: 3.5 + Math.sqrt(value / max) * MAX_RADIUS })
			}
		}
		add('failed', c.failed)
		add('rejected', c.blocked)
		add('logins', c.logins)
	}
	// big bubbles first, so small ones stay clickable on top
	return values.sort((a, b) => b.r - a.r)
})

const svg = ref<SVGSVGElement | null>(null)
const wrapper = ref<HTMLDivElement | null>(null)
const transform = ref({ x: 0, y: 0, k: 1 })
let zoomBehavior: ZoomBehavior<SVGSVGElement, unknown> | null = null

onMounted(() => {
	if (!svg.value) {
		return
	}
	zoomBehavior = d3zoom<SVGSVGElement, unknown>()
		.scaleExtent([1, 12])
		.translateExtent([[0, 0], [WIDTH, HEIGHT]])
		// plain wheel scrolls the page, ctrl/⌘ + wheel or pinch zooms the map
		.filter((event: Event) => event.type !== 'wheel' || (event as WheelEvent).ctrlKey || (event as WheelEvent).metaKey)
		.on('zoom', (event: D3ZoomEvent<SVGSVGElement, unknown>) => {
			transform.value = { x: event.transform.x, y: event.transform.y, k: event.transform.k }
		})
	select(svg.value).call(zoomBehavior)
})

onBeforeUnmount(() => {
	if (svg.value) {
		select(svg.value).on('.zoom', null)
	}
})

function zoomBy(factor: number) {
	if (svg.value && zoomBehavior) {
		zoomBehavior.scaleBy(select(svg.value), factor)
	}
}

function resetZoom() {
	if (svg.value && zoomBehavior) {
		zoomBehavior.transform(select(svg.value), zoomIdentity)
	}
}

const groupTransform = computed(() => `translate(${transform.value.x},${transform.value.y}) scale(${transform.value.k})`)

// ---- tooltip
const hover = ref<{ cc: string, x: number, y: number } | null>(null)

function onHover(cc: string, event: MouseEvent) {
	const box = wrapper.value?.getBoundingClientRect()
	if (!box) {
		return
	}
	hover.value = { cc, x: event.clientX - box.left, y: event.clientY - box.top }
}

const hoverRow = computed(() => hover.value ? byCc.value.get(hover.value.cc) ?? null : null)

function click(cc: string) {
	emit('select', props.selected === cc ? null : cc)
}

const layerLabel = (layer: keyof Layers): string => ({
	failed: t(APP_ID, 'Failed logins'),
	rejected: t(APP_ID, 'Rejected requests'),
	logins: t(APP_ID, 'Admin logins'),
})[layer]
</script>

<template>
	<div ref="wrapper" class="world-map" @mouseleave="hover = null">
		<svg ref="svg"
			class="world-map__svg"
			:viewBox="`0 0 ${WIDTH} ${HEIGHT}`"
			role="img"
			:aria-label="t(APP_ID, 'World map of access attempts per country')">
			<defs>
				<pattern id="lg-hatch"
					width="6"
					height="6"
					patternUnits="userSpaceOnUse"
					patternTransform="rotate(45)">
					<line x1="0"
						y1="0"
						x2="0"
						y2="6"
						class="world-map__hatch" />
				</pattern>
			</defs>
			<g :transform="groupTransform">
				<path :d="spherePath" class="world-map__sphere" @click="emit('select', null)" />
				<path :d="graticulePath" class="world-map__graticule" />
				<path v-for="c in countryPaths"
					:key="c.cc"
					:d="c.d"
					class="world-map__country"
					:class="{ 'world-map__country--selected': selected === c.cc }"
					:style="{ fill: fill(c.cc) }"
					@mousemove="onHover(c.cc, $event)"
					@click="click(c.cc)" />
				<template v-for="c in countryPaths" :key="`b-${c.cc}`">
					<path v-if="blockedCountries.includes(c.cc)"
						:d="c.d"
						class="world-map__blocked"
						@mousemove="onHover(c.cc, $event)"
						@click="click(c.cc)" />
				</template>
				<g v-for="b in bubbles"
					:key="`${b.cc}-${b.layer}`"
					class="world-map__bubble"
					:class="[`world-map__bubble--${b.layer}`, { 'world-map__bubble--selected': selected === b.cc }]"
					@mousemove="onHover(b.cc, $event)"
					@click.stop="click(b.cc)">
					<circle :cx="b.x" :cy="b.y" :r="b.r / Math.sqrt(transform.k)" />
					<circle :cx="b.x"
						:cy="b.y"
						:r="1.8 / Math.sqrt(transform.k)"
						class="world-map__dot" />
				</g>
			</g>
		</svg>

		<div class="world-map__zoom">
			<button type="button"
				:title="t(APP_ID, 'Zoom in')"
				:aria-label="t(APP_ID, 'Zoom in')"
				@click="zoomBy(1.6)">
				<IconPlus :size="18" />
			</button>
			<button type="button"
				:title="t(APP_ID, 'Zoom out')"
				:aria-label="t(APP_ID, 'Zoom out')"
				@click="zoomBy(1 / 1.6)">
				<IconMinus :size="18" />
			</button>
			<button type="button"
				:title="t(APP_ID, 'Reset view')"
				:aria-label="t(APP_ID, 'Reset view')"
				@click="resetZoom">
				<IconRestore :size="18" />
			</button>
		</div>

		<ul class="world-map__legend">
			<li v-for="layer in (['failed', 'rejected', 'logins'] as const)"
				v-show="layers[layer]"
				:key="layer">
				<span class="world-map__swatch" :class="`world-map__swatch--${layer}`" />
				{{ layerLabel(layer) }}
			</li>
			<li v-if="blockedCountries.length">
				<span class="world-map__swatch world-map__swatch--blocked" />
				{{ t(APP_ID, 'Blocked country') }}
			</li>
		</ul>

		<div v-if="hover"
			class="world-map__tooltip"
			:style="{ left: `${hover.x}px`, top: `${hover.y}px` }">
			<strong>{{ countryName(hover.cc) }}</strong>
			<template v-if="hoverRow">
				<span v-if="hoverRow.failed" class="world-map__tip world-map__tip--failed">
					{{ t(APP_ID, '{count} failed logins from {ips} IP addresses', { count: formatNumber(hoverRow.failed), ips: formatNumber(hoverRow.failedIps) }) }}
				</span>
				<span v-if="hoverRow.blocked" class="world-map__tip world-map__tip--rejected">
					{{ t(APP_ID, '{count} rejected requests', { count: formatNumber(hoverRow.blocked) }) }}
				</span>
				<span v-if="hoverRow.logins" class="world-map__tip world-map__tip--logins">
					{{ t(APP_ID, '{count} admin logins', { count: formatNumber(hoverRow.logins) }) }}
				</span>
			</template>
			<span v-else class="world-map__tip">{{ t(APP_ID, 'No activity') }}</span>
			<span v-if="blockedCountries.includes(hover.cc)" class="world-map__tip world-map__tip--rejected">
				{{ t(APP_ID, 'Blocked by country rules') }}
			</span>
		</div>
	</div>
</template>

<style scoped>
.world-map {
	--lg-map-bg: #0b1322;
	--lg-map-land: #1d2b42;
	--lg-map-border: #34476a;
	--lg-map-grid: #15213a;
	--lg-map-failed: #ff4d61;
	--lg-map-rejected: #ffa53b;
	--lg-map-logins: #3cc4ff;
	position: relative;
	border-radius: var(--border-radius-container-large, var(--border-radius-large));
	background: radial-gradient(ellipse at 50% 40%, #12203a 0%, var(--lg-map-bg) 70%);
	overflow: hidden;
	color: #e6edf7;
	user-select: none;
}

.world-map__svg {
	display: block;
	width: 100%;
	height: auto;
	cursor: grab;
	touch-action: none;
}

.world-map__svg:active {
	cursor: grabbing;
}

.world-map__sphere {
	fill: transparent;
}

.world-map__graticule {
	fill: none;
	stroke: var(--lg-map-grid);
	stroke-width: .6;
	vector-effect: non-scaling-stroke;
}

.world-map__country {
	stroke: var(--lg-map-border);
	stroke-width: .5;
	vector-effect: non-scaling-stroke;
	cursor: pointer;
	transition: fill .3s;
}

.world-map__country:hover {
	stroke: #8fa6cc;
	stroke-width: 1;
}

.world-map__country--selected,
.world-map__country--selected:hover {
	stroke: #fff;
	stroke-width: 1.6;
}

.world-map__blocked {
	fill: url(#lg-hatch);
	stroke: var(--lg-map-rejected);
	stroke-width: .8;
	stroke-dasharray: 3 2;
	vector-effect: non-scaling-stroke;
	cursor: pointer;
}

.world-map__hatch {
	stroke: var(--lg-map-rejected);
	stroke-width: 1.6;
	opacity: .45;
}

.world-map__bubble {
	cursor: pointer;
}

.world-map__bubble circle:first-child {
	fill-opacity: .28;
	stroke-width: 1.4;
	vector-effect: non-scaling-stroke;
	transition: fill-opacity .2s;
}

.world-map__bubble:hover circle:first-child,
.world-map__bubble--selected circle:first-child {
	fill-opacity: .5;
}

.world-map__bubble--failed circle {
	fill: var(--lg-map-failed);
	stroke: var(--lg-map-failed);
}

.world-map__bubble--rejected circle {
	fill: var(--lg-map-rejected);
	stroke: var(--lg-map-rejected);
}

.world-map__bubble--logins circle {
	fill: var(--lg-map-logins);
	stroke: var(--lg-map-logins);
}

.world-map__bubble--selected circle:first-child {
	stroke: #fff;
}

.world-map__dot {
	fill-opacity: 1;
}

.world-map__zoom {
	position: absolute;
	top: 10px;
	inset-inline-end: 10px;
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.world-map__zoom button {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 32px;
	height: 32px;
	min-height: 32px;
	margin: 0;
	padding: 0;
	border-radius: 8px;
	border: 1px solid #2c3d5c;
	background: rgba(14, 24, 42, .85);
	color: #dbe6f7;
	cursor: pointer;
}

.world-map__zoom button:hover,
.world-map__zoom button:focus-visible {
	background: #22355a;
}

.world-map__legend {
	position: absolute;
	inset-inline-start: 12px;
	bottom: 10px;
	display: flex;
	flex-wrap: wrap;
	gap: 4px 14px;
	margin: 0;
	padding: 6px 10px;
	list-style: none;
	border-radius: 8px;
	background: rgba(11, 19, 34, .78);
	font-size: 12px;
	color: #c3d0e6;
}

.world-map__legend li {
	display: flex;
	align-items: center;
	gap: 6px;
}

.world-map__swatch {
	display: inline-block;
	width: 10px;
	height: 10px;
	border-radius: 50%;
	border: 1.5px solid currentColor;
}

.world-map__swatch--failed {
	color: var(--lg-map-failed);
	background: color-mix(in srgb, var(--lg-map-failed) 35%, transparent);
}

.world-map__swatch--rejected {
	color: var(--lg-map-rejected);
	background: color-mix(in srgb, var(--lg-map-rejected) 35%, transparent);
}

.world-map__swatch--logins {
	color: var(--lg-map-logins);
	background: color-mix(in srgb, var(--lg-map-logins) 35%, transparent);
}

.world-map__swatch--blocked {
	border-radius: 2px;
	border-style: dashed;
	color: var(--lg-map-rejected);
	background: repeating-linear-gradient(45deg, color-mix(in srgb, var(--lg-map-rejected) 50%, transparent) 0 2px, transparent 2px 4px);
}

.world-map__tooltip {
	position: absolute;
	z-index: 2;
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 160px;
	padding: 8px 10px;
	transform: translate(12px, 12px);
	border-radius: 8px;
	border: 1px solid #2c3d5c;
	background: rgba(9, 16, 30, .94);
	box-shadow: 0 6px 18px rgba(0, 0, 0, .35);
	font-size: 12px;
	pointer-events: none;
	white-space: nowrap;
}

.world-map__tooltip strong {
	font-size: 13px;
	margin-bottom: 2px;
}

.world-map__tip {
	color: #b8c6dc;
}

.world-map__tip--failed {
	color: #ff8a98;
}

.world-map__tip--rejected {
	color: #ffc27a;
}

.world-map__tip--logins {
	color: #8ad9ff;
}
</style>
