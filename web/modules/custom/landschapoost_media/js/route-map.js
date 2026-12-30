/**
 * @file
 * The GPX route of a hike on a map, opened with a button
 * (document 18, part 11, pieces 4d and 4f; decided 27 December 2026).
 *
 * The template prints, inside .lo-route:
 *   <button class="lo-route__button" data-gpx="/sites/…/route.gpx" data-points="[…]" hidden>
 *   <div class="lo-route__map" hidden>
 *   <p class="lo-route__error" hidden>
 *
 * Nothing is loaded before the first click: not Leaflet, not the GPX file, not
 * the background map. What it shares with the edit form: js/route-tools.js.
 */

// #region settings
const { createMap, readRoute, drawRoute, pointIcon, onNewWidth } = window.landschapoostRoute;   // js/route-tools.js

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

// #region popup() — what a visitor reads after a click on a point
// Built from text, not from HTML: nothing in it can ever run as code.
function popup(label, text) {
  const content = document.createElement('div');
  content.className = 'lo-route__popup';
  const title = document.createElement('strong');
  title.textContent = label;
  content.append(title);
  if (text) {
    const line = document.createElement('p');
    line.textContent = text;
    content.append(line);
  }
  return content;
}
// #endregion

// #region drawMap() — background, line, points
function drawMap(L, element, route, points) {
  const map = createMap(L, element);
  const { bounds, start, end, round } = drawRoute(L, map, route);

  // Start and end from the GPX file, unless I placed my own.
  const own = (type) => points.some((point) => point.type === type);
  const all = [...points];
  if (!own('start')) {
    all.push({ type: 'start', label: round && !own('end') ? 'Start en einde' : 'Start', lat: start[0], lon: start[1] });
  }
  if (!own('end') && !round) {
    all.push({ type: 'end', label: 'Einde', lat: end[0], lon: end[1] });
  }

  // A round walk without its own end: the start is the end too, so a circular arrow.
  const iconOf = (type) => (type === 'start' && round && !own('end') ? 'round' : type);

  all.forEach(({ type, label, lat, lon, text }) => {
    L.marker([lat, lon], { icon: pointIcon(L, iconOf(type)), title: label, alt: label })
      .bindPopup(popup(label, text), { minWidth: 140, maxWidth: 260 })
      .addTo(map);
    bounds.extend([lat, lon]);        // a car park beside the route is in sight too
  });

  // Another width (a narrower window, a turned phone): everything in sight again.
  const showAll = () => map.fitBounds(bounds, { padding: [30, 30], animate: false });
  showAll();
  onNewWidth(map, showAll);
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
      drawMap(L, mapElement, route, JSON.parse(button.dataset.points || '[]'));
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
