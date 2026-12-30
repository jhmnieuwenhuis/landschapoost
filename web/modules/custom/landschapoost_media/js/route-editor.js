/**
 * @file
 * The map on the edit form of a hike: add, move and delete points
 * (document 18, part 11, piece 4e; decided 27 December 2026).
 *
 * RouteEditorHooks puts <div class="lo-route-editor__map" data-gpx data-centre
 * data-types> above the text box of field_route_points. This script draws the
 * map and writes the points into that box as JSON; saving the hike stores them.
 * Only I see this form, so its texts are English; the types are what visitors
 * will see, so Dutch.
 */
(function (Drupal, once) {
  'use strict';

  const { createMap, readRoute, drawRoute, pointIcon, onNewWidth } = window.landschapoostRoute;
  const NETHERLANDS = [[50.75, 3.3], [53.6, 7.25]];

  Drupal.behaviors.landschapoostRouteEditor = {
    attach(context) {
      once('lo-route-editor', '.lo-route-editor__map', context).forEach((element) => {
        const box = element.closest('.lo-route-editor');
        const store = box.querySelector('textarea');
        const types = JSON.parse(element.dataset.types);
        const centre = JSON.parse(element.dataset.centre);

        // #region the stored points — unreadable: show the text box, touch nothing
        let stored;
        try {
          stored = JSON.parse(store.value.trim() || '[]');
        } catch {
          element.hidden = true;
          return;
        }
        box.classList.add('lo-route-editor--ready');
        // #endregion

        // #region the map, with a note below it
        const map = createMap(L, element);
        const note = document.createElement('p');
        note.className = 'lo-route-editor__note';
        element.after(note);

        let bounds = centre ? L.latLng(centre).toBounds(4000) : L.latLngBounds(NETHERLANDS);
        const showAll = () => map.fitBounds(bounds, { padding: [25, 25], animate: false });
        showAll();
        onNewWidth(map, showAll);
        // #endregion

        // #region save() — all markers into the text box
        const markers = new Set();      // each has .loPoint = { type, text }
        const automatic = {};           // the start and end from the GPX file

        const used = (type) => [...markers].some((marker) => marker.loPoint.type === type);

        const save = () => {
          const points = [...markers].map((marker) => {
            const { lat, lng } = marker.getLatLng().wrap();
            return {
              type: marker.loPoint.type,
              lat: Number(lat.toFixed(6)),
              lon: Number(lng.toFixed(6)),
              text: marker.loPoint.text.trim(),
            };
          });
          store.value = points.length ? JSON.stringify(points) : '';

          // Your own start or end takes the place of the automatic one.
          Object.entries(automatic).forEach(([type, marker]) => {
            if (used(type)) {
              marker.remove();
            } else {
              marker.addTo(map);
            }
          });
        };
        // #endregion

        // #region popup() — type, text, Delete and Done
        // Built anew each time it opens. None of the fields has a name, so the
        // form doesn't send them along.
        const popup = (marker) => {
          const content = document.createElement('div');
          content.className = 'lo-route-editor__popup';

          const field = (title, control) => {
            const label = document.createElement('label');
            label.append(title, control);
            content.append(label);
          };

          const select = document.createElement('select');
          Object.entries(types).forEach(([type, name]) => {
            const option = new Option(name, type, false, type === marker.loPoint.type);
            // One start and one end per hike.
            option.disabled = ['start', 'end'].includes(type) && type !== marker.loPoint.type && used(type);
            select.add(option);
          });
          select.addEventListener('change', () => {
            marker.loPoint.type = select.value;
            marker.options.title = types[select.value];     // the name on hover
            marker.setIcon(pointIcon(L, select.value));
            save();
          });
          field('Type', select);

          const text = document.createElement('textarea');
          text.rows = 3;
          text.maxLength = 300;         // the same number as in RoutePoints.php
          text.value = marker.loPoint.text;
          text.addEventListener('input', () => {
            marker.loPoint.text = text.value;
            save();
          });
          field('Text for visitors (optional)', text);

          const button = (title, name, action) => {
            const element = document.createElement('button');
            element.type = 'button';    // a plain button: doesn't save the hike
            element.className = `lo-route-editor__${name}`;
            element.textContent = title;
            element.addEventListener('click', action);
            return element;
          };
          const buttons = document.createElement('div');
          buttons.className = 'lo-route-editor__buttons';
          buttons.append(
            button('Delete', 'delete', () => {
              marker.remove();
              markers.delete(marker);
              save();
            }),
            button('Done', 'done', () => marker.closePopup()),
          );
          content.append(buttons);
          return content;
        };
        // #endregion

        // #region add() — one marker, from the box or from a click
        const add = (latlng, type, text) => {
          const marker = L.marker(latlng, { icon: pointIcon(L, type), draggable: true, title: types[type] });
          marker.loPoint = { type, text };
          marker.bindPopup(popup, { minWidth: 240 });
          marker.on('dragend', save);
          marker.addTo(map);
          markers.add(marker);
          return marker;
        };

        stored.filter((point) => types[point.type])
          .forEach((point) => add([point.lat, point.lon], point.type, point.text || ''));
        // #endregion

        // #region a click on the map — a new point, unless it only closes a popup
        let closing = false;
        map.on('popupclose', () => {
          closing = true;
          setTimeout(() => { closing = false; });
        });
        map.on('click', (event) => {
          if (!closing) {
            const marker = add(event.latlng, 'sight', '');
            save();
            marker.openPopup();
          }
        });
        // #endregion

        // #region the route from the GPX file
        const HELP = 'Click on the map to add a point, drag a point to move it, click it to change or delete it. The points are stored when you save the hike.';
        note.textContent = HELP;
        if (!element.dataset.gpx) {
          note.textContent = `${HELP} No route yet: upload the GPX file and save the hike once.`;
          return;
        }
        readRoute(element.dataset.gpx).then((route) => {
          const drawn = drawRoute(L, map, route);
          bounds = drawn.bounds;
          showAll();
          const mark = (type, point, icon = type) => {
            automatic[type] = L.marker(point, {
              icon: pointIcon(L, icon), interactive: false, keyboard: false, zIndexOffset: -1000,
            });
            // Setting className on the icon would replace Leaflet's own, so add it.
            automatic[type].on('add', () => automatic[type].getElement().classList.add('lo-point--automatic'));
          };
          // A round walk: one marker, the circular arrow (start and end).
          mark('start', drawn.start, drawn.round ? 'round' : 'start');
          if (!drawn.round) {
            mark('end', drawn.end);
          }
          save();
        }).catch((reason) => {
          console.error(reason);
          note.textContent = `${HELP} The route could not be read from the GPX file.`;
        });
        // #endregion
      });
    },
  };
})(Drupal, once);
