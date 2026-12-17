// @ts-check
import { describe, it, expect, vi } from 'vitest';
import { addZoneLayers, buildZonesUrl, ZFE_ZONE_COLOR } from './zone_layers';

const createMap = () => ({ addLayer: vi.fn() });

describe('zone_layers', () => {
    it('ajoute un remplissage puis un contour, réservés aux entités de zone', () => {
        const map = createMap();

        const ids = addZoneLayers(/** @type {any} */ (map), { sourceId: 'zones-source', layerIdPrefix: 'zones-layer' });

        expect(ids).toEqual({ fillLayerId: 'zones-layer-fill', outlineLayerId: 'zones-layer-outline' });
        expect(map.addLayer).toHaveBeenCalledTimes(2);

        const [fill] = map.addLayer.mock.calls[0];
        expect(fill.id).toBe('zones-layer-fill');
        expect(fill.type).toBe('fill');
        expect(fill.source).toBe('zones-source');
        expect(fill.paint['fill-color']).toBe(ZFE_ZONE_COLOR);
        expect(fill.paint['fill-opacity']).toBeLessThan(0.5); // les rues restent lisibles sous la zone

        const [outline] = map.addLayer.mock.calls[1];
        expect(outline.id).toBe('zones-layer-outline');
        expect(outline.type).toBe('line');
        expect(outline.paint['line-color']).toBe(ZFE_ZONE_COLOR);
        expect(outline.paint['line-opacity']).toBe(1);

        // Un tracé de mesure, sans propriété `zone`, n'est dessiné par aucune des deux couches
        expect(fill.filter).toEqual(['==', ['get', 'zone'], 'zfe']);
        expect(outline.filter).toEqual(fill.filter);
    });

    it('insère les zones sous la couche indiquée', () => {
        const map = createMap();

        addZoneLayers(/** @type {any} */ (map), {
            sourceId: 'zones-source',
            layerIdPrefix: 'zones-layer',
            beforeId: 'locations-layer-click-zone',
        });

        expect(map.addLayer.mock.calls[0][1]).toBe('locations-layer-click-zone');
        expect(map.addLayer.mock.calls[1][1]).toBe('locations-layer-click-zone');
    });

    it('atténue le remplissage et le contour des brouillons', () => {
        // Référence : le remplissage d'une zone publiée, quelle que soit sa valeur dans la maquette
        const publishedMap = createMap();
        addZoneLayers(/** @type {any} */ (publishedMap), { sourceId: 'zones-source', layerIdPrefix: 'zones-layer' });
        const publishedFillOpacity = publishedMap.addLayer.mock.calls[0][0].paint['fill-opacity'];

        const map = createMap();

        addZoneLayers(/** @type {any} */ (map), { sourceId: 'drafts-source', layerIdPrefix: 'drafts-zones', opacity: 0.5 });

        const [fill] = map.addLayer.mock.calls[0];
        const [outline] = map.addLayer.mock.calls[1];
        expect(fill.paint['fill-opacity']).toBeCloseTo(publishedFillOpacity * 0.5);
        expect(outline.paint['line-opacity']).toBe(0.5);
    });
});

describe('buildZonesUrl', () => {
    const filters = (...extra) => [
        'map_filter_form[displayTemporaryRegulations]=yes',
        'map_filter_form[startDate]=2026-12-14',
        ...extra,
    ].join('&');

    it('ne dépend pas des types de restriction cochés', () => {
        const zfe = 'map_filter_form[displayZfe]=yes';
        const withoutMeasureType = buildZonesUrl('/carte/zones.geojson', filters(zfe));
        const withMeasureTypes = buildZonesUrl(
            '/carte/zones.geojson',
            filters('map_filter_form[measureTypes][]=noEntry', 'map_filter_form[measureTypes][]=speedLimitation', zfe),
        );

        // Même URL : cocher un type de restriction ne recharge pas les zones
        expect(withMeasureTypes).toBe(withoutMeasureType);
        expect(withMeasureTypes).not.toContain('measureTypes');
        expect(decodeURIComponent(/** @type {string} */ (withMeasureTypes))).toBe(
            '/carte/zones.geojson?map_filter_form[displayTemporaryRegulations]=yes&map_filter_form[startDate]=2026-12-14&map_filter_form[displayZfe]=yes',
        );
    });

    it('ne charge rien quand le filtre « Zones » est désactivé', () => {
        expect(buildZonesUrl('/carte/zones.geojson', filters('map_filter_form[measureTypes][]=noEntry'))).toBeNull();
    });

    it('suit la case « Publiés » pour un utilisateur connecté', () => {
        const zfe = 'map_filter_form[displayZfe]=yes';

        expect(buildZonesUrl('/carte/zones.geojson', filters(zfe), { hasStatusFilter: true })).toBeNull();
        expect(buildZonesUrl('/carte/zones.geojson', filters(zfe, 'map_filter_form[displayPublished]=yes'), { hasStatusFilter: true })).not.toBeNull();
        // Hors connexion, la case n'existe pas : les zones publiées sont toujours affichées
        expect(buildZonesUrl('/carte/zones.geojson', filters(zfe))).not.toBeNull();
    });
});
