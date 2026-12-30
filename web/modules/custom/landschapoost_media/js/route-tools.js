/**
 * @file
 * What the two route maps share (document 18, part 11, pieces 4d and 4e):
 * js/route-map.js (visitors) and js/route-editor.js (the edit form).
 *
 * Gives one global, landschapoostRoute. Leaflet (L) is passed in, because on
 * the visitor's page it is only loaded after a click.
 */
(function () {
  'use strict';

  // OpenStreetMap (decided 27 December 2026, instead of the Kadaster's pastel
  // map): it shows footpaths, tracks and benches, what a walker looks for. Free,
  // under their rules: the name on the map, and the browser tells which site asks
  // (so never a Referrer-Policy that hides it). operations.osmfoundation.org/policies/tiles
  const TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
  const ATTRIBUTION = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>-bijdragers';

  // Start and end closer together than this (metres): a round walk, one marker.
  const SAME_PLACE = 100;

  // #region createMap() — the map with its background
  // No zooming with the scroll wheel: scrolling down the page must not get
  // stuck in the map. Zoom with + and − or with two fingers (js/map-touch.js).
  function createMap(L, element) {
    const map = L.map(element, { scrollWheelZoom: false, maxZoom: 19 });
    window.landschapoostMapTouch(map);
    L.tileLayer(TILES, { attribution: ATTRIBUTION, maxZoom: 19 }).addTo(map);
    return map;
  }
  // #endregion

  // #region readRoute() — the GPX file as lines of [lat, lon] points
  // A GPX file is XML. A recorded walk has track segments (<trkseg>) with points
  // (<trkpt>); a planned one can have a route (<rte>, <rtept>) instead. Each
  // segment is its own line, so a pause in the recording isn't drawn across.
  async function readRoute(url) {
    const response = await fetch(url);
    if (!response.ok) {
      throw new Error(`GPX: HTTP ${response.status}`);
    }
    const xml = new DOMParser().parseFromString(await response.text(), 'application/xml');

    // '*' = whatever GPX version (namespace) the file names.
    const lines = (part, point) => [...xml.getElementsByTagNameNS('*', part)]
      .map((segment) => [...segment.getElementsByTagNameNS('*', point)]
        .map((p) => [parseFloat(p.getAttribute('lat')), parseFloat(p.getAttribute('lon'))])
        .filter(([lat, lon]) => Number.isFinite(lat) && Number.isFinite(lon)))
      .filter((line) => line.length > 1);

    const track = lines('trkseg', 'trkpt');
    const route = track.length ? track : lines('rte', 'rtept');
    if (!route.length) {
      throw new Error('GPX: no route in the file');
    }
    return route;
  }
  // #endregion

  // #region drawRoute() — the line; tells where it starts and ends
  // Drawn twice: a wide white line below, so it stands out everywhere.
  function drawRoute(L, map, route) {
    const blue = getComputedStyle(map.getContainer()).getPropertyValue('--lo-blue').trim();
    L.polyline(route, { color: '#ffffff', weight: 8, opacity: 0.9, interactive: false }).addTo(map);
    const line = L.polyline(route, { color: blue, weight: 4, interactive: false }).addTo(map);
    const start = route[0][0];
    const end = route.at(-1).at(-1);
    return { bounds: line.getBounds(), start, end, round: map.distance(start, end) < SAME_PLACE };
  }
  // #endregion

  // #region pointIcon() — a round marker with a white picture, per type
  // The keys are those of RoutePoints::TYPES, plus 'round'; the colours: css/route-points.css.
  const PICTURES = {
    start: 'M8 5l11 7-11 7z',
    end: 'M6 3h2v18H6zM8 4h11l-3 4 3 4H8z',
    parking: 'M8 4h5.5a5 5 0 0 1 0 10H11v6H8zM11 7v4h2.3a2 2 0 0 0 0-4z',
    sight: 'M12 2.8l2.8 5.9 6.4.8-4.7 4.4 1.2 6.4-5.7-3.1-5.7 3.1 1.2-6.4-4.7-4.4 6.4-.8z',
    food: 'M4 8h13v2h1.5a3 3 0 0 1 0 6h-1.9a5 5 0 0 1-4.6 3H9a5 5 0 0 1-5-5zM17 12v2h1.5a1 1 0 0 0 0-2zM8 3h1.6v3H8zM12 3h1.6v3H12z',
    rest: 'M4 6h16v3H4zM3 11.5h18V14h-2v5h-2v-5H7v5H5v-5H3z',
    bench: 'M3.5 3.5h17v2.2h-17zM3.5 7h17v2.2h-17zM5.5 9.2h2v1.8h-2zM16.5 9.2h2v1.8h-2zM3 11h18v2.6H3zM5 13.6h2.2V20H5zM16.8 13.6H19V20h-2.2z',
    warning: 'M10.3 4h3.4l-.6 10h-2.2zM10.4 16.5h3.2v3.2h-3.2z',
    // Not a type of its own: the start of a round walk, also its end (30 December 2026).
    round: 'M20 12A8 8 0 1 1 16 5.07L14.75 7.24A5.5 5.5 0 1 0 17.5 12zM14 8.54L16.9 3.51L19.09 8.12z',
  };

  function pointIcon(L, type) {
    return L.divIcon({
      className: `lo-point lo-point--${type}`,
      html: `<svg viewBox="0 0 24 24" aria-hidden="true"><path fill-rule="evenodd" d="${PICTURES[type]}"/></svg>`,
      iconSize: [32, 32],
      iconAnchor: [16, 16],       // the middle of the circle is the spot
      popupAnchor: [0, -14],
    });
  }
  // #endregion

  // #region onNewWidth() — tell when the map gets another width, or shows again
  // Only the width counts: on a phone the height of the window changes with
  // every scroll. Width 0 = hidden.
  function onNewWidth(map, callback) {
    const element = map.getContainer();
    let width = element.clientWidth;
    new ResizeObserver(() => {
      if (element.clientWidth > 0 && element.clientWidth !== width) {
        width = element.clientWidth;
        map.invalidateSize({ animate: false });
        callback();
      }
    }).observe(element);
  }
  // #endregion

  window.landschapoostRoute = { createMap, readRoute, drawRoute, pointIcon, onNewWidth };
})();
