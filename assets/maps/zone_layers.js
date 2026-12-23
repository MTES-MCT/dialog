// @ts-check

/**
 * Affichage des zones (zones à faibles émissions) sur la carte : un périmètre rempli et son
 * contour, plutôt que le tracé de chacune des rues concernées, qui masquerait les autres
 * restrictions (#2191).
 *
 * Une zone est une entité GeoJSON dont la propriété `zone` vaut le type de zone (`zfe`).
 * Les tracés de mesures n'ont pas cette propriété, et une zone n'a pas de `measure_type` :
 * les deux familles de couches peuvent partager une même source sans se recouvrir.
 */

/**
 * Couleur du contour et du remplissage d'une ZFE (maquette #2191) : le rouge des interdictions
 * de circulation (cf. `noEntry` dans measure_type_styles.js), une ZFE en étant une.
 *
 * MapLibre ne lit pas les variables CSS : cette valeur est à garder identique à `--x-zfe-zone`
 * (assets/styles/variables.css), utilisée par la pastille du filtre « Zones ».
 */
export const ZFE_ZONE_COLOR = '#CE0500';

// Valeurs de la maquette : un contour épais et un remplissage à peine teinté, pour que le fond
// de carte et les tracés des autres restrictions restent lisibles à l'intérieur de la zone.
const FILL_OPACITY = 0.05;
const LINE_WIDTH = 6;

/** @type {import('maplibre-gl').FilterSpecification} */
const ZFE_ZONE_FILTER = ['==', ['get', 'zone'], 'zfe'];

/**
 * URL des périmètres de zones pour les filtres courants de la carte, ou `null` si les zones
 * ne doivent pas être affichées.
 *
 * Les périmètres ne dépendent pas des types de restriction cochés : ces paramètres sont retirés
 * de l'URL, qui reste donc la même (pas de rechargement, même réponse en cache) quand
 * l'utilisateur coche ou décoche un type de restriction.
 *
 * @param {string} zonesBaseUrl
 * @param {string} filtersQueryString - Filtres sérialisés du formulaire de la carte.
 * @param {Object} [options]
 * @param {boolean} [options.hasStatusFilter] - Utilisateur connecté : les zones, publiées,
 *   suivent aussi la case « Publiés » du statut des arrêtés.
 * @returns {string | null}
 */
export function buildZonesUrl(zonesBaseUrl, filtersQueryString, { hasStatusFilter = false } = {}) {
    const params = new URLSearchParams(filtersQueryString);

    // Une case décochée est absente des paramètres
    if (params.get('map_filter_form[displayZfe]') === null) {
        return null;
    }

    if (hasStatusFilter && params.get('map_filter_form[displayPublished]') === null) {
        return null;
    }

    params.delete('map_filter_form[measureTypes][]');

    return `${zonesBaseUrl}?${params.toString()}`;
}

/**
 * Ajoute les couches d'une zone (remplissage puis contour) sur une source GeoJSON existante.
 *
 * @param {import('maplibre-gl').Map} map
 * @param {Object} options
 * @param {string} options.sourceId
 * @param {string} options.layerIdPrefix - Préfixe des identifiants : `<préfixe>-fill` et `<préfixe>-outline`.
 * @param {number} [options.opacity] - Opacité globale (ex : 0.5 pour les brouillons).
 * @param {string} [options.beforeId] - Couche sous laquelle insérer les zones, pour que les
 *   tracés des autres restrictions restent lisibles par-dessus.
 * @returns {{ fillLayerId: string, outlineLayerId: string }}
 */
export function addZoneLayers(map, { sourceId, layerIdPrefix, opacity = 1, beforeId }) {
    const fillLayerId = `${layerIdPrefix}-fill`;
    const outlineLayerId = `${layerIdPrefix}-outline`;

    map.addLayer(
        {
            id: fillLayerId,
            type: 'fill',
            source: sourceId,
            filter: ZFE_ZONE_FILTER,
            paint: {
                'fill-color': ZFE_ZONE_COLOR,
                'fill-opacity': FILL_OPACITY * opacity,
            },
        },
        beforeId,
    );

    map.addLayer(
        {
            id: outlineLayerId,
            type: 'line',
            source: sourceId,
            filter: ZFE_ZONE_FILTER,
            layout: {
                'line-join': 'round',
                'line-cap': 'round',
            },
            paint: {
                'line-color': ZFE_ZONE_COLOR,
                'line-width': LINE_WIDTH,
                'line-opacity': opacity,
            },
        },
        beforeId,
    );

    return { fillLayerId, outlineLayerId };
}
