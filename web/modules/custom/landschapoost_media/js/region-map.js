/**
 * @file
 * The map on /fotos/regio, /wandelingen and /informatie: one marker per plaats
 * (document 18, part 10 and part 11, pieces 5c and 6b).
 *
 * Decided 25–26 December 2026:
 * - background: the Kadaster's BRT Achtergrondkaart, pastel;
 * - gemeente boundaries as soft lines on top (Kadaster, Bestuurlijke Gebieden);
 * - one marker per plaats at its centre point — never a photo's own spot.
 *
 * The markers come from SubjectController::regionMap() or OverviewHooks::map()
 * through drupalSettings: [{name, url, count, lat, lon}, …]; for hikes and
 * posts with a label ('3 wandelingen') instead of a number of photos. Leaflet (1.9.4, in assets/leaflet) gives
 * the global L.
 */
(function (Drupal, once) {
  'use strict';

  // #region The Kadaster's services (tested 26 December 2026)
  // Pastel tiles, in the projection every web map uses (EPSG:3857).
  const PASTEL = 'https://service.pdok.nl/brt/achtergrondkaart/wmts/v2_0/pastel/EPSG:3857/{z}/{x}/{y}.png';
  // The gemeente boundaries, as a transparent picture per tile (WMS).
  const BOUNDARIES = 'https://service.pdok.nl/kadaster/bestuurlijkegebieden/wms/v1_0';
  const ATTRIBUTION = 'Kaart: <a href="https://www.kadaster.nl">Kadaster</a>';
  // #endregion

  // #region The marker's look: a round dot, no image files needed
  const MARKER = {
    radius: 8,
    color: '#ffffff',       // white edge, stands out on the pastel map
    weight: 2,
    fillColor: '#2f6f5e',   // dark green
    fillOpacity: 0.9,
  };
  // #endregion

  Drupal.behaviors.landschapoostRegionMap = {
    attach(context, settings) {
      once('lo-region-map', '.lo-region-map', context).forEach((element) => {
        const markers = (settings.landschapoostRegionMap || {}).markers || [];
        if (!markers.length || typeof L === 'undefined') {
          return;
        }

        // #region The map, background and boundaries
        // No zooming with the scroll wheel: scrolling down the page must not
        // get stuck in the map. Zoom with + and − or with two fingers
        // (js/map-touch.js).
        const map = L.map(element, { scrollWheelZoom: false, minZoom: 7, maxZoom: 14 });
        window.landschapoostMapTouch(map);
        L.tileLayer(PASTEL, { attribution: ATTRIBUTION, maxZoom: 19 }).addTo(map);
        L.tileLayer.wms(BOUNDARIES, {
          layers: 'Gemeentegebied',
          format: 'image/png',
          transparent: true,
          opacity: 0.5,           // soft: the lines stay under the markers
        }).addTo(map);
        // #endregion

        // #region One marker per plaats, with a popup: name, number, link
        const points = [];
        markers.forEach((marker) => {
          const count = marker.label
            ? Drupal.checkPlain(marker.label)
            : Drupal.formatPlural(marker.count, '1 foto', "@count foto's");
          const popup = '<a href="' + Drupal.checkPlain(marker.url) + '">'
            + Drupal.checkPlain(marker.name) + '</a><br>' + count;
          L.circleMarker([marker.lat, marker.lon], MARKER)
            .bindPopup(popup)
            .bindTooltip(Drupal.checkPlain(marker.name))   // the name on hover
            .addTo(map);
          points.push([marker.lat, marker.lon]);
        });
        // #endregion

        // Show all plaatsen at once, with some room around them; with only one
        // plaats, don't zoom in further than a town-sized view.
        map.fitBounds(points, { padding: [30, 30], maxZoom: 11 });
      });
    },
  };
})(Drupal, once);