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
 * the Kadaster's map. What it shares with the edit form: js/route-tools.js.
 */

// #region settings
const { createMap, readRoute, drawRoute, onNewWidth } = window.landschapoostRoute;   // js/route-tools.js

const TEXT = {
  show: 'Toon de route op de kaart',
  hide: 'Verberg de kaart',
  loading: 'De kaart wordt geladen…',
};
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

// #region drawMap() — background, line, start and end
function drawMap(L, element, route) {
  // The colours of the site (css/colors.css).
  const colour = (name) => getComputedStyle(element).getPropertyValue(name).trim();

  const map = createMap(L, element);
  const { bounds, start, end, round } = drawRoute(L, map, route);

  // Another width (a narrower window, a turned phone): the whole route again.
  const showAll = () => map.fitBounds(bounds, { padding: [25, 25], animate: false });
  showAll();
  onNewWidth(map, showAll);

  const dot = (point, label, fill) => L.circleMarker(point, {
    radius: 8, color: '#ffffff', weight: 2, fillColor: fill, fillOpacity: 1,
  }).bindTooltip(label).addTo(map);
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
