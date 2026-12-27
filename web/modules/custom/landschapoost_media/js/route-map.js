/**
 * @file
 * The GPX route of a hike on a map, opened with a button
 * (document 18, part 11, piece 4d; decided 27 December 2026).
 *
 * The template prints, inside .lo-route:
 *   <button class="lo-route__button" data-gpx="/sites/…/route.gpx" hidden>
 *   <div class="lo-route__map" hidden>
 *   <p class="lo-route__error" hidden>
 *
 * Nothing is loaded before the first click: not Leaflet, not the GPX file, not
 * the Kadaster's map. The same Leaflet and background as /fotos/regio
 * (js/region-map.js).
 */

// #region settings
// The Kadaster's BRT Achtergrondkaart, pastel. It has no pictures above level 19.
const PASTEL = 'https://service.pdok.nl/brt/achtergrondkaart/wmts/v2_0/pastel/EPSG:3857/{z}/{x}/{y}.png';
const ATTRIBUTION = 'Kaart: <a href="https://www.kadaster.nl">Kadaster</a>';

const TEXT = {
  show: 'Toon de route op de kaart',
  hide: 'Verberg de kaart',
  loading: 'De kaart wordt geladen…',
};

// Start and end closer together than this (metres): a round walk, one marker.
const SAME_PLACE = 100;
// #endregion

// #region loadLeaflet() — Leaflet's CSS and JS, once, on the first click
// The addresses are relative to THIS file, like PhotoSwipe in gallery-lightbox.js.
let leaflet;

function loadLeaflet() {
  leaflet ??= new Promise((resolve, reject) => {
    const css = document.createElement('link');
    css.rel = 'stylesheet';
    css.href = new URL('../assets/leaflet/leaflet.css', import.meta.url);

    const js = document.createElement('script');
    js.src = new URL('../assets/leaflet/leaflet.js', import.meta.url);

    // Both must be there: without its CSS Leaflet lays the map out wrong.
    const loaded = (element) => new Promise((done, failed) => {
      element.onload = done;
      element.onerror = () => failed(new Error(`Not loaded: ${element.href || element.src}`));
    });
    Promise.all([loaded(css), loaded(js)]).then(() => resolve(window.L), reject);
    document.head.append(css, js);
  });
  return leaflet;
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

// #region drawMap() — background, line, start and end
function drawMap(L, element, route) {
  // The colours of the site (css/colors.css).
  const colour = (name) => getComputedStyle(element).getPropertyValue(name).trim();

  // No zooming with the scroll wheel: scrolling down the page must not get
  // stuck in the map. Zoom with + and − or by pinching.
  const map = L.map(element, { scrollWheelZoom: false, maxZoom: 18 });
  L.tileLayer(PASTEL, { attribution: ATTRIBUTION, maxZoom: 19 }).addTo(map);

  // The line twice: a wide white one below, so it stands out everywhere.
  L.polyline(route, { color: '#ffffff', weight: 8, opacity: 0.9 }).addTo(map);
  const line = L.polyline(route, { color: colour('--lo-blue'), weight: 4 }).addTo(map);
  const showAll = () => map.fitBounds(line.getBounds(), { padding: [25, 25], animate: false });
  showAll();

  // Another width (a narrower window, a turned phone, or the map opened again
  // after that): zoom so the whole route fits again. Only the width counts: on a
  // phone the height of the window changes with every scroll.
  let width = element.clientWidth;
  new ResizeObserver(() => {
    if (element.clientWidth > 0 && element.clientWidth !== width) {   // 0 = hidden
      width = element.clientWidth;
      map.invalidateSize({ animate: false });
      showAll();
    }
  }).observe(element);

  const dot = (point, label, fill) => L.circleMarker(point, {
    radius: 8, color: '#ffffff', weight: 2, fillColor: fill, fillOpacity: 1,
  }).bindTooltip(label).addTo(map);

  const start = route[0][0];
  const end = route.at(-1).at(-1);
  const round = map.distance(start, end) < SAME_PLACE;
  if (!round) {
    dot(end, 'Einde', colour('--lo-blue-dark'));
  }
  dot(start, round ? 'Start en einde' : 'Start', colour('--lo-green'));
}
// #endregion

// #region the button — first click builds the map, later clicks hide and show it
document.querySelectorAll('.lo-route').forEach((box) => {
  const button = box.querySelector('.lo-route__button');
  const mapElement = box.querySelector('.lo-route__map');
  const error = box.querySelector('.lo-route__error');
  let drawn = false;

  const setOpen = (open) => {
    mapElement.hidden = !open;
    button.textContent = open ? TEXT.hide : TEXT.show;
    button.setAttribute('aria-expanded', String(open));
  };

  button.addEventListener('click', async () => {
    if (drawn) {
      setOpen(mapElement.hidden);
      return;
    }

    button.disabled = true;
    button.textContent = TEXT.loading;
    error.hidden = true;
    try {
      const [L, route] = await Promise.all([loadLeaflet(), readRoute(button.dataset.gpx)]);
      setOpen(true);            // first visible: Leaflet measures the element
      drawMap(L, mapElement, route);
      drawn = true;
    } catch (reason) {
      console.error(reason);
      setOpen(false);
      error.hidden = false;     // the download link above still works
    }
    button.disabled = false;
  });

  setOpen(false);
  button.hidden = false;        // hidden in the HTML: without JavaScript it does nothing
});
// #endregion
