/**
 * @file
 * Maps on a phone or tablet: one finger scrolls the page, two fingers move and
 * zoom the map (document 18, part 11, piece 7; decided 28 December 2026).
 *
 * Without this, a swipe that happens to start on a map moves the map, and the
 * page gets stuck. Used by every map: js/route-tools.js (the route and the edit
 * form) and js/region-map.js (/fotos/regio, /wandelingen, /informatie).
 *
 * Gives one global, landschapoostMapTouch(map). A mouse works as always.
 */
(function () {
  'use strict';

  const HINT = 'Gebruik twee vingers om de kaart te bewegen';
  // This far (pixels) one finger must move before the hint shows: a tap on a
  // marker isn't a swipe.
  const SWIPE = 12;

  window.landschapoostMapTouch = (map) => {
    const element = map.getContainer();

    // #region one finger is for the page
    // Leaflet moves the map with one finger through "dragging", and with two
    // fingers through "touchZoom", which moves as well as zooms. Without
    // dragging, Leaflet's own CSS tells the browser to scroll the page.
    // Decided before the first touch: the browser looks at that CSS the moment
    // a finger comes down.
    if (window.matchMedia('(pointer: coarse)').matches) {
      map.dragging.disable();
    }
    // A mouse on a tablet, or a finger on a laptop's touch screen: go by what
    // is really used.
    element.addEventListener('pointerdown', (event) => {
      if (event.pointerType === 'mouse') {
        map.dragging.enable();
      } else if (event.pointerType === 'touch') {
        map.dragging.disable();
      }
    }, { capture: true });
    // #endregion

    // #region the hint — for someone who tries with one finger
    const hint = document.createElement('div');
    hint.className = 'lo-map-hint';
    hint.textContent = HINT;
    hint.setAttribute('aria-hidden', 'true');   // of no use with a screen reader
    element.append(hint);

    let start = null;
    let timer;
    const hide = (after) => {
      clearTimeout(timer);
      timer = setTimeout(() => hint.classList.remove('lo-map-hint--shown'), after);
    };

    // "passive": we only watch, so the page scrolls without waiting for us.
    element.addEventListener('touchstart', (event) => {
      // On a point that can be dragged (the edit form) one finger is right.
      const draggable = event.target instanceof Element && event.target.closest('.leaflet-marker-draggable, .leaflet-popup');
      start = event.touches.length === 1 && !draggable ? event.touches[0] : null;
      if (event.touches.length > 1) {
        hide(0);
      }
    }, { passive: true });
    element.addEventListener('touchmove', (event) => {
      if (!start || event.touches.length !== 1) {
        return;
      }
      const now = event.touches[0];
      if (Math.hypot(now.clientX - start.clientX, now.clientY - start.clientY) > SWIPE) {
        hint.classList.add('lo-map-hint--shown');
        hide(1200);
      }
    }, { passive: true });
    // #endregion
  };
})();
