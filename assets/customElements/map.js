// @ts-check

import { getAttributeOrError } from './util';
import { mapStyles } from 'carte-facile';
import { MEASURE_TYPE_STYLES, buildMeasureLineLayers } from '../maps/measure_type_styles';
import { addDirectionChevronsLayer } from '../maps/direction_chevrons';
import { addZoneLayers, buildZonesUrl } from '../maps/zone_layers';

/**
 * The `source-layer` name used inside the MVT tiles produced by the backend
 * (see LocationRepository::findRestrictionsAsMVT).
 */
const RESTRICTIONS_SOURCE_LAYER = 'restrictions';

/** MapLibre source id holding the logged-in organization's draft regulations (GeoJSON). */
const DRAFTS_SOURCE_ID = 'drafts-source';
const DRAFTS_LAYER_PREFIX = 'drafts-layer';
const DRAFTS_CLICK_ZONE_LAYER_ID = 'drafts-layer-click-zone';
const PUBLISHED_CLICK_ZONE_LAYER_ID = 'locations-layer-click-zone';
/** Opacity applied to draft traces so they read as "not yet published". */
const DRAFTS_OPACITY = 0.5;
/** Source MapLibre des périmètres de zones (ZFE) des arrêtés publiés (GeoJSON). */
const ZONES_SOURCE_ID = 'zones-source';
const ZONES_LAYER_PREFIX = 'zones-layer';
const DRAFT_ZONES_LAYER_PREFIX = 'drafts-zones-layer';

class MapLibreMap {
    /** @type {string} */
    #locationPopupUrl;

    /** @type {Promise<maplibregl.Map>} */
    #prom;

    /** @type {maplibregl} */
    #maplibregl;

    /** @type {maplibregl.Map} */
    #map;

    /** @type {MapElement} */
    #mapElement;

    /** @type {HTMLElement} */
    #loader;

    /**
     * Base URL of the authenticated draft GeoJSON endpoint, or null when the user is not
     * logged in (in which case the whole "Statut des arrêtés" feature is disabled).
     * @type {string | null}
     */
    #draftsBaseUrl;

    /**
     * URL du point d'accès GeoJSON des périmètres de zones (ZFE) publiées, ou null quand la
     * carte n'affiche pas les zones.
     * @type {string | null}
     */
    #zonesBaseUrl;

    /**
     * @param {MapElement} mapElement
     * @param {HTMLElement} root
     * @param {string} height
     * @param {string} minHeight
     * @param {[number, number]} center
     * @param {number} zoom
     * @param {string} locationPopupUrl
     * @param {[[number, number], [number, number]] | null} initialBbox
     * @param {string | null} draftsBaseUrl
     * @param {string | null} zonesBaseUrl
     */
    constructor(
        mapElement,
        root,
        height,
        minHeight,
        center,
        zoom,
        locationPopupUrl,
        initialBbox,
        draftsBaseUrl,
        zonesBaseUrl,
    ) {
        this.#locationPopupUrl = locationPopupUrl;
        this.#mapElement = mapElement;
        this.#draftsBaseUrl = draftsBaseUrl;
        this.#zonesBaseUrl = zonesBaseUrl;

        // Create a container for the map
        const mapContainer = document.createElement('div');
        mapContainer.style.height = height;
        mapContainer.style.minHeight = minHeight;
        mapContainer.style.position = 'relative'; // Anchor the absolutely-positioned loader overlay
        mapContainer.hidden = true; // Don't show an empty map
        root.appendChild(mapContainer);

        // Loader overlay shown while restriction tiles are being fetched.
        const loader = document.createElement('div');
        loader.className = 'd-map-loader';
        loader.hidden = true;
        loader.innerHTML = '<div class="d-map-loader__chip" role="status" aria-live="polite">'
            + '<span class="d-map-loader__spinner" aria-hidden="true"></span>'
            + '<span>Chargement…</span>'
            + '</div>';
        mapContainer.appendChild(loader);
        this.#loader = loader;

        /** @type {Partial<maplibregl.MapOptions>} */
        const mapOptions = {
            center,
            zoom,
            minZoom: 4.33, // Prevent zooming less than size of metropolitan France
            maxZoom: 18, // Default is 22, adjust so that maximum zoom makes house numbers visible
        };

        // Apply the initial bbox via Map options so that MapLibre treats it as the canonical
        // initial position (it overrides center/zoom). Setting it via fitBounds() after
        // construction can race with MapLibre's `hash` option and/or be overridden.
        // We only honor the bbox when the URL doesn't already carry a position hash.
        if (initialBbox && !window.location.hash.includes('mapZoomAndPosition=')) {
            mapOptions.bounds = initialBbox;
            mapOptions.fitBoundsOptions = { padding: 40, animate: false };
        }

        this.#prom = this.#init(mapOptions, mapContainer);
    }

    /**
     * @param {Partial<maplibregl.MapOptions>} mapOptions
     * @param {HTMLElement} mapContainer
     * @returns {Promise<maplibregl.Map>}
     */
    async #init(mapOptions, mapContainer) {
        // Lazy load to only transfer MapLibre JS when loading the map
        const exports = await import('maplibre-gl');
        const maplibregl = exports.default;
        this.#maplibregl = maplibregl;

        return new Promise((resolve) => {
            // NOTE: creation and configuration of the map should be done synchronously, without any 'await' in between.
            // See: https://github.com/MTES-MCT/dialog/issues/881

            // Create and configure the map
            const map = new maplibregl.Map({
                container: mapContainer,
                style: mapStyles.desaturated,
                hash: 'mapZoomAndPosition',
                ...mapOptions,
            });
            this.#map = map;

            map.on('load', () => {
                map.addControl(new maplibregl.NavigationControl(), 'bottom-right');

                // Assigned below when the draft overlay is enabled (logged-in users). Reapplies the
                // "Statut des arrêtés" filters (published visibility + draft fetch) on form changes.
                /** @type {(() => void) | null} */
                let syncStatusFilters = null;

                // Affecté plus bas quand la carte affiche les zones (ZFE) : applique le filtre
                // « Zones » (visibilité + chargement des périmètres) à chaque changement de filtres.
                /** @type {(() => void) | null} */
                let syncZones = null;

                map.addSource('locations-source', {
                    type: 'vector',
                    tiles: [this.#mapElement.getTilesUrl()],
                    minzoom: 0,
                    // Beyond this zoom MapLibre re-uses ("overzooms") the z=14 tile
                    // instead of fetching higher-zoom tiles. For line geometries this
                    // is visually fine and drastically reduces the number of requests
                    // at deep zoom levels.
                    maxzoom: 14,
                });

                this.#mapElement.onTilesUrlChange(() => {
                    const source = /** @type {maplibregl.VectorTileSource} */ (map.getSource('locations-source'));
                    if (source && typeof source.setTiles === 'function') {
                        source.setTiles([this.#mapElement.getTilesUrl()]);
                    }
                    if (syncStatusFilters) {
                        syncStatusFilters();
                    }
                    if (syncZones) {
                        syncZones();
                    }
                });

                // Show the loader while restriction tiles are being fetched (initial load,
                // pan/zoom, and filter changes — which trigger a tile refetch via setTiles).
                const updateLoader = () => {
                    this.#loader.hidden = map.isSourceLoaded('locations-source');
                };
                map.on('sourcedataloading', (event) => {
                    if (event.sourceId === 'locations-source') {
                        this.#loader.hidden = false;
                    }
                });
                map.on('sourcedata', (event) => {
                    if (event.sourceId === 'locations-source') {
                        updateLoader();
                    }
                });

                const lineWidthFirstStep = 15;
                const lineWidthSecondStep = 18;
                const measureLayerIds = [];
                for (const [measureType, style] of Object.entries(MEASURE_TYPE_STYLES)) {
                    const layers = buildMeasureLineLayers(measureType, style, {
                        sourceId: 'locations-source',
                        sourceLayer: RESTRICTIONS_SOURCE_LAYER,
                        lineWidthFirstStep,
                        lineWidthSecondStep,
                    });
                    for (const layer of layers) {
                        map.addLayer(layer);
                        measureLayerIds.push(layer.id);
                    }
                }

                // Invisible click-zone layer covering all measures, inserted below the
                // first measure layer so that visible styling is preserved while click
                // events still reach this layer's listeners.
                map.addLayer(
                    {
                        'id': PUBLISHED_CLICK_ZONE_LAYER_ID,
                        'type': 'line',
                        'source': 'locations-source',
                        'source-layer': RESTRICTIONS_SOURCE_LAYER,
                        'layout': {
                            'line-join': 'round',
                            'line-cap': 'round',
                        },
                        'paint': {
                            'line-color': '#000000',
                            'line-width': ["step", ["zoom"], 12, lineWidthFirstStep, 16, lineWidthSecondStep, 20], // like the measures layers above : steps are zoom = 15 and zoom = 18
                            'line-opacity': 0, // fully transparent
                        },
                    },
                    measureLayerIds[0],
                );

                // Chevrons le long des tracés à sens unique (propriété `direction` des tuiles),
                // par-dessus toutes les mesures. Hors de `measureLayerIds` : ils ne servent pas
                // à déterminer la mesure cliquée.
                const publishedChevronsLayerId = addDirectionChevronsLayer(map, {
                    id: 'locations-layer-direction',
                    sourceId: 'locations-source',
                    sourceLayer: RESTRICTIONS_SOURCE_LAYER,
                });

                // popup when clicking on a feature of the locations layer
                map.on('click', PUBLISHED_CLICK_ZONE_LAYER_ID, (event) => {
                    // When restrictions overlap, pick the topmost rendered measure
                    // feature so the popup matches the trace the user sees on top.
                    // event.features[0] comes from the invisible click-zone and does
                    // not follow the visual stacking order of the measure layers.
                    // Fall back to it only when the click lands in a dash gap.
                    const visibleFeatures = map.queryRenderedFeatures(event.point, { layers: measureLayerIds });
                    const feature = visibleFeatures[0] ?? event.features?.[0];
                    if (!feature) {
                        return;
                    }
                    this.#openLocationPopup(event.lngLat.toArray(), feature.properties.location_uuid);
                });

                // change the cursor when the mouse is over the locations layer
                map.on('mouseenter', PUBLISHED_CLICK_ZONE_LAYER_ID, () => {
                    map.getCanvas().style.cursor = 'pointer';
                });
                map.on('mouseleave', PUBLISHED_CLICK_ZONE_LAYER_ID, () => {
                    map.getCanvas().style.cursor = '';
                });

                /**
                 * @param {string[]} ids
                 * @param {boolean} visible
                 */
                const setLayersVisible = (ids, visible) => {
                    for (const id of ids) {
                        map.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none');
                    }
                };

                /**
                 * Ouvre la fenêtre d'information d'une zone au clic à l'intérieur de son périmètre,
                 * sauf si un tracé de restriction se trouve sous le pointeur : sa fenêtre l'emporte.
                 * @param {string} fillLayerId
                 */
                const bindZonePopup = (fillLayerId) => {
                    map.on('click', fillLayerId, (event) => {
                        const traceLayerIds = [PUBLISHED_CLICK_ZONE_LAYER_ID, DRAFTS_CLICK_ZONE_LAYER_ID].filter((id) => map.getLayer(id));
                        if (map.queryRenderedFeatures(event.point, { layers: traceLayerIds }).length > 0) {
                            return;
                        }
                        const feature = event.features?.[0];
                        if (!feature) {
                            return;
                        }
                        this.#openLocationPopup(event.lngLat.toArray(), feature.properties.location_uuid);
                    });
                    map.on('mouseenter', fillLayerId, () => {
                        map.getCanvas().style.cursor = 'pointer';
                    });
                    map.on('mouseleave', fillLayerId, () => {
                        map.getCanvas().style.cursor = '';
                    });
                };

                // Zones (ZFE) des arrêtés publiés : leurs périmètres viennent d'un point d'accès GeoJSON
                // dédié et sont dessinés sous tous les tracés, qui restent ainsi lisibles (#2191).
                if (this.#zonesBaseUrl) {
                    map.addSource(ZONES_SOURCE_ID, {
                        type: 'geojson',
                        data: { type: 'FeatureCollection', features: [] },
                    });

                    const { fillLayerId, outlineLayerId } = addZoneLayers(map, {
                        sourceId: ZONES_SOURCE_ID,
                        layerIdPrefix: ZONES_LAYER_PREFIX,
                        beforeId: PUBLISHED_CLICK_ZONE_LAYER_ID,
                    });
                    bindZonePopup(fillLayerId);

                    // La case « Zones > ZFE » est lue dans l'URL des tuiles, déjà sérialisée à partir
                    // du formulaire de filtres. Les périmètres ne sont rechargés que si leur URL
                    // change : cocher un type de restriction ne les concerne pas.
                    /** @type {string | null} */
                    let loadedZonesUrl = null;

                    syncZones = () => {
                        const tilesUrl = this.#mapElement.getTilesUrl();
                        const queryIndex = tilesUrl.indexOf('?');
                        if (queryIndex === -1) {
                            // Gabarit d'URL nu (formulaire pas encore sérialisé) : rien à charger.
                            return;
                        }

                        const zonesUrl = buildZonesUrl(/** @type {string} */ (this.#zonesBaseUrl), tilesUrl.slice(queryIndex + 1), {
                            hasStatusFilter: this.#draftsBaseUrl !== null,
                        });

                        setLayersVisible([fillLayerId, outlineLayerId], zonesUrl !== null);

                        if (zonesUrl !== null && zonesUrl !== loadedZonesUrl) {
                            loadedZonesUrl = zonesUrl;
                            this.#fetchGeoJson(zonesUrl, ZONES_SOURCE_ID);
                        }
                    };

                    syncZones();
                }

                // "Statut des arrêtés" overlay (logged-in users only): the user's own organization
                // drafts, served by a separate authenticated GeoJSON endpoint and drawn with the same
                // per-measure-type styles at reduced opacity. The published path above is untouched.
                if (this.#draftsBaseUrl) {
                    map.addSource(DRAFTS_SOURCE_ID, {
                        type: 'geojson',
                        data: { type: 'FeatureCollection', features: [] },
                    });

                    // Les ZFE en brouillon arrivent dans la même source, sous forme de périmètres
                    const draftZoneLayers = addZoneLayers(map, {
                        sourceId: DRAFTS_SOURCE_ID,
                        layerIdPrefix: DRAFT_ZONES_LAYER_PREFIX,
                        opacity: DRAFTS_OPACITY,
                        beforeId: PUBLISHED_CLICK_ZONE_LAYER_ID,
                    });

                    const draftLayerIds = [];
                    for (const [measureType, style] of Object.entries(MEASURE_TYPE_STYLES)) {
                        const layers = buildMeasureLineLayers(measureType, style, {
                            sourceId: DRAFTS_SOURCE_ID,
                            layerIdPrefix: DRAFTS_LAYER_PREFIX,
                            opacity: DRAFTS_OPACITY,
                            lineWidthFirstStep,
                            lineWidthSecondStep,
                        });
                        for (const layer of layers) {
                            map.addLayer(layer);
                            draftLayerIds.push(layer.id);
                        }
                    }

                    // Invisible click-zone for drafts, mirroring the published one.
                    map.addLayer({
                        'id': DRAFTS_CLICK_ZONE_LAYER_ID,
                        'type': 'line',
                        'source': DRAFTS_SOURCE_ID,
                        'layout': {
                            'line-join': 'round',
                            'line-cap': 'round',
                        },
                        'paint': {
                            'line-color': '#000000',
                            'line-width': ["step", ["zoom"], 12, lineWidthFirstStep, 16, lineWidthSecondStep, 20],
                            'line-opacity': 0,
                        },
                    });

                    const draftChevronsLayerId = addDirectionChevronsLayer(map, {
                        id: `${DRAFTS_LAYER_PREFIX}-direction`,
                        sourceId: DRAFTS_SOURCE_ID,
                        opacity: DRAFTS_OPACITY,
                    });

                    map.on('click', DRAFTS_CLICK_ZONE_LAYER_ID, (event) => {
                        if (!event.features) {
                            return;
                        }
                        const { properties } = event.features[0];
                        this.#openLocationPopup(event.lngLat.toArray(), properties.location_uuid);
                    });
                    map.on('mouseenter', DRAFTS_CLICK_ZONE_LAYER_ID, () => {
                        map.getCanvas().style.cursor = 'pointer';
                    });
                    map.on('mouseleave', DRAFTS_CLICK_ZONE_LAYER_ID, () => {
                        map.getCanvas().style.cursor = '';
                    });

                    // Après la couche de clic des tracés de brouillons, que son garde-fou consulte
                    bindZonePopup(draftZoneLayers.fillLayerId);

                    const publishedLayerIds = [...measureLayerIds, PUBLISHED_CLICK_ZONE_LAYER_ID];
                    const draftAllLayerIds = [
                        ...draftLayerIds,
                        DRAFTS_CLICK_ZONE_LAYER_ID,
                        draftZoneLayers.fillLayerId,
                        draftZoneLayers.outlineLayerId,
                    ];

                    if (publishedChevronsLayerId) {
                        publishedLayerIds.push(publishedChevronsLayerId);
                    }

                    if (draftChevronsLayerId) {
                        draftAllLayerIds.push(draftChevronsLayerId);
                    }

                    // Read the two "Statut des arrêtés" checkboxes from the (already form-serialized)
                    // tiles URL query string, toggle published visibility client-side, and (re)fetch
                    // the org's drafts when their checkbox is on. An unchecked checkbox is simply
                    // absent from the query string.
                    syncStatusFilters = () => {
                        const tilesUrl = this.#mapElement.getTilesUrl();
                        const queryIndex = tilesUrl.indexOf('?');
                        if (queryIndex === -1) {
                            // Bare tile template (form not serialized yet): keep defaults.
                            return;
                        }
                        const queryString = tilesUrl.slice(queryIndex + 1);
                        const params = new URLSearchParams(queryString);
                        const displayPublished = params.get('map_filter_form[displayPublished]') !== null;
                        const displayDrafts = params.get('map_filter_form[displayDrafts]') !== null;

                        setLayersVisible(publishedLayerIds, displayPublished);
                        setLayersVisible(draftAllLayerIds, displayDrafts);

                        if (displayDrafts) {
                            this.#fetchGeoJson(`${this.#draftsBaseUrl}?${queryString}`, DRAFTS_SOURCE_ID);
                        }
                    };

                    // Apply the initial state (drafts off by default), then on every filter change.
                    syncStatusFilters();
                }

                // The map is ready to be revealed
                mapContainer.hidden = false;

                resolve(map);
            });
        })
    }

    /**
     * @param {(instance: maplibregl.Map) => void} callback
     */
    onReady(callback) {
        this.#prom.then(() => {
            callback(this.#map);
        });
    }

    /**
     * Fetch a GeoJSON overlay (the organization's draft regulations, or the zone perimeters) and
     * feed it to the given source. The loader is shown during the request and hidden again
     * once it settles (mirroring the published-tiles loader behaviour).
     * @param {string} url
     * @param {string} sourceId
     */
    #fetchGeoJson(url, sourceId) {
        this.#loader.hidden = false;

        fetch(url, { headers: { 'Accept': 'application/json' } })
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => {
                if (!data) {
                    return;
                }
                const source = /** @type {maplibregl.GeoJSONSource} */ (this.#map.getSource(sourceId));
                if (source && typeof source.setData === 'function') {
                    source.setData(data);
                }
            })
            .catch(() => {
                // Network/server error: keep whatever data is currently displayed.
            })
            .finally(() => {
                this.#loader.hidden = this.#map.isSourceLoaded('locations-source');
            });
    }

    /**
     *
     * @param {[number, number]} pos
     * @param {string} uuid
     */
    #openLocationPopup(pos, uuid) {
        const locationTurboFrame = document.createElement('turbo-frame');
        locationTurboFrame.id = `location_turbo_frame_${uuid}`;
        locationTurboFrame.setAttribute('src', `${this.#locationPopupUrl}/${uuid}`);

        const locationPopUp = new this.#maplibregl.Popup({
            closeButton: false,
            className: 'd-map-popup',
            maxWidth: '320px',
        })
            .setLngLat(pos)
            .setDOMContent(locationTurboFrame)
            .addTo(this.#map);

        const locationPopUpContainer = locationPopUp.getElement();
        locationPopUpContainer.setAttribute("hidden", "");

        // display the popup when the turbo frame is loaded (otherwise MapLibre GL JS will display an empty popup for a few seconds)
        locationTurboFrame.addEventListener('turbo:frame-load', () => {
            locationPopUpContainer.removeAttribute("hidden");
            // force an update for dynamic positioning (as the popup is filled after its creation, thanks to an AJAX request)
            // credits : https://stackoverflow.com/questions/60928595/dynamic-anchor-popup-open-outside-of-map-container
            locationPopUp._update();

            // custom close button of the popup
            const customCloseButton = document.getElementById(`close_location_popup_${uuid}`);
            if (customCloseButton) {
                customCloseButton.addEventListener('click', () => {
                    locationPopUp.remove();
                });
            }
        });
    }
}

const METROPOLITAN_FRANCE_CENTER = '[2.725, 47.16]';

export class MapElement extends HTMLElement {
    connectedCallback() {
        const mapHeight = this.getAttribute('mapHeight') || '100%';
        const mapMinHeight = this.getAttribute('mapMinHeight') || '600px';
        const mapPos = JSON.parse(this.getAttribute('mapPos') || METROPOLITAN_FRANCE_CENTER);
        const mapZoom = +(this.getAttribute('mapZoom') || 13);
        const locationPopupUrl = getAttributeOrError(this, 'locationPopupUrl');

        const initialBboxAttr = this.getAttribute('initialBbox');
        /** @type {[[number, number], [number, number]] | null} */
        let initialBbox = null;
        if (initialBboxAttr) {
            try {
                const parsed = JSON.parse(initialBboxAttr);
                if (parsed && typeof parsed === 'object'
                    && Number.isFinite(parsed.minLon) && Number.isFinite(parsed.minLat)
                    && Number.isFinite(parsed.maxLon) && Number.isFinite(parsed.maxLat)) {
                    initialBbox = [
                        [parsed.minLon, parsed.minLat],
                        [parsed.maxLon, parsed.maxLat],
                    ];
                }
            } catch (e) {
                // Invalid JSON: fall back to the default position.
            }
        }

        // Present only for logged-in users (see map.html.twig): base URL of the authenticated
        // endpoint serving the organization's own drafts. Absent → the draft overlay is disabled.
        const draftsBaseUrl = this.getAttribute('draftsUrl');

        // URL du point d'accès des périmètres de zones (ZFE). Absent → la carte n'affiche pas les zones.
        const zonesBaseUrl = this.getAttribute('zonesUrl');

        const map = new MapLibreMap(
            this,
            this,
            mapHeight,
            mapMinHeight,
            mapPos,
            mapZoom,
            locationPopupUrl,
            initialBbox,
            draftsBaseUrl,
            zonesBaseUrl,
        );

        map.onReady((mapInstance) => {
            const elementsToHide = /** @type {NodeListOf<HTMLElement>} */ (this.querySelectorAll('[data-map-hidewhen=ready]'));
            elementsToHide.forEach(el => el.hidden = true);

            // useful to debug the map in the JS console of your browser : access it with "document.getElementsByTagName('d-map')[0].map"
            this.map = mapInstance;
        });
    }

    /**
     * Returns the tile URL template as an absolute URL. MapLibre's tile workers
     * require absolute URLs (the `Request` constructor in worker context cannot
     * resolve relative URLs against `document.baseURI`).
     * @returns {string}
     */
    getTilesUrl() {
        const url = getAttributeOrError(this, 'tilesUrl');
        return url.startsWith('http') ? url : window.location.origin + url;
    }

    /**
     * @param {() => void} callback
     */
    onTilesUrlChange(callback) {
        const observer = new MutationObserver((mutations) => {
            for (const mutation of mutations) {
                if (mutation.type === "attributes" && mutation.attributeName?.toLowerCase() === 'tilesurl') {
                    callback();
                }
            }
        });

        observer.observe(this, { attributes: true });
    }

    /**
     * Center map on given coordinates
     * @param {[number, number]} coordinates
     * @param {number} zoom
     */
    flyTo(coordinates, zoom) {
        this.map?.flyTo({
            center: coordinates,
            zoom,
            // Animation options
            duration: 2000, // ms
            essential: false, // Disable if browser has [prefers-reduced-motion]
        });
    }
}

customElements.define('d-map', MapElement);
