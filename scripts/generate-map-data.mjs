/**
 * SPDX-FileCopyrightText: 2026 Yannik / Nexus Building
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate src/data/*.json from the world-atlas package (dev dependency).
 * Usage: node scripts/generate-map-data.mjs iso-numeric.json
 * iso-numeric.json maps ISO 3166 numeric codes to alpha-2, e.g. from
 * python3 -c "import pycountry,json;print(json.dumps({c.numeric:c.alpha_2 for c in pycountry.countries}))"
 */
// Generates src/data/world.json (110m shapes keyed by ISO alpha-2) and
// src/data/centroids.json (bubble position for every country incl. small ones)
import { createRequire } from 'module'
import fs from 'fs'
const require = createRequire(import.meta.url)
const { feature } = require('topojson-client')
const { geoCentroid, geoArea } = require('d3-geo')
const iso = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const byName = { Kosovo: 'XK', 'N. Cyprus': 'CY', Somaliland: 'SO' }
const code = (g) => iso[String(g.id).padStart(3, '0')] ?? byName[g.properties.name] ?? null

const w110 = structuredClone(require('world-atlas/countries-110m.json'))
for (const g of w110.objects.countries.geometries) {
	g.id = code(g)
	g.properties = {}
}
w110.objects.countries.geometries = w110.objects.countries.geometries.filter(g => g.id)
fs.writeFileSync('src/data/world.json', JSON.stringify(w110))

const w50 = require('world-atlas/countries-50m.json')
const centroids = {}
for (const f of feature(w50, w50.objects.countries).features) {
	const cc = code({ id: f.id, properties: f.properties })
	if (!cc || centroids[cc]) continue
	// centroid of the largest polygon, so overseas territories do not pull the bubble into the sea
	let geom = f.geometry
	if (geom.type === 'MultiPolygon') {
		let best = null; let area = -1
		for (const coords of geom.coordinates) {
			const p = { type: 'Polygon', coordinates: coords }
			const a = geoArea(p)
			if (a > area) { area = a; best = p }
		}
		geom = best
	}
	const [lon, lat] = geoCentroid({ type: 'Feature', geometry: geom })
	centroids[cc] = [Math.round(lon * 10) / 10, Math.round(lat * 10) / 10]
}
fs.writeFileSync('src/data/centroids.json', JSON.stringify(centroids))
console.log('110m', w110.objects.countries.geometries.length, 'centroids', Object.keys(centroids).length, centroids.DE, centroids.US, centroids.FR, centroids.SG, centroids.HK)
