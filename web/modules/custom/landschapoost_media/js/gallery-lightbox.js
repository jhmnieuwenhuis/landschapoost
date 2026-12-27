/**
 * @file
 * Opens the collection-gallery photos in PhotoSwipe (document 18, 9.4, pieces 4 and 5).
 *
 * The template (piece 3) wraps each photo in
 *   <button class="lo-gallery__item" data-pswp-src data-pswp-width data-pswp-height data-pswp-srcset …>
 * PhotoSwipe only reads data-pswp-* by itself from a link (<a>), so a filter
 * below hands it the data from the button. Caption, ⓘ button and srcset: piece 5.
 */

// #region import — the small lightbox part; it loads the large core only on the first click
import PhotoSwipeLightbox from '../assets/photoswipe/photoswipe-lightbox.esm.min.js';
// #endregion

// #region settings
// The element that stands for one photo (the template's button).
const ITEM = '.lo-gallery__item';

const OPTIONS = {
  // Which elements inside a gallery are photos.
  children: ITEM,
  // The core is fetched only when a photo is opened: import() with a path
  // relative to THIS file, like the import at the top.
  pswpModule: () => import('../assets/photoswipe/photoswipe.esm.min.js'),
  // Dutch labels for the buttons (visitors see them as tooltips and hear them
  // in a screen reader — names rule, document 18).
  closeTitle: 'Sluiten',
  zoomTitle: 'In- en uitzoomen',
  arrowPrevTitle: 'Vorige',
  arrowNextTitle: 'Volgende',
  errorMsg: 'De foto kon niet worden geladen.',
  // Fully dark behind the photo, so the gallery page doesn't show through the caption.
  bgOpacity: 1,
  // Room for the caption (piece 5): on screens 768 px and wider the photo
  // stops above it; on phones the caption lies over the photo and a tap hides it.
  paddingFn: (viewportSize) => (viewportSize.x >= 768
    ? { top: 40, bottom: 140, left: 20, right: 20 }
    : { top: 0, bottom: 0, left: 0, right: 0 }),
};
// #endregion

// #region shooting data on or off (piece 5, part 3)
// The ⓘ button shows or hides the line '1/80 s · f/9 · ISO 100 · 80 mm'.
// Hidden by default (decided 21 December 2026); the browser remembers the
// visitor's choice in localStorage, so the next photo and the next visit
// start the same way.
const DETAILS_KEY = 'landschapoost.showDetails';

function detailsShown() {
  try {
    return localStorage.getItem(DETAILS_KEY) === '1';
  } catch {
    return false;      // storage blocked (some private windows): just hidden
  }
}

function rememberDetails(shown) {
  try {
    localStorage.setItem(DETAILS_KEY, shown ? '1' : '0');
  } catch {
    // storage blocked: the choice works for this visit, it's just not remembered
  }
}
// #endregion

// #region one lightbox per gallery
// A gallery = the Views view the photos sit in (class "view"), so the arrows
// go through that collection only. A page with two galleries (later: a hike
// with its block, 9.6) gets two separate lightboxes. A photo outside a view
// falls back to the whole page.
const galleries = new Set();
document.querySelectorAll(ITEM).forEach((item) => {
  galleries.add(item.closest('.view') ?? document.body);
});

galleries.forEach((gallery) => {
  const lightbox = new PhotoSwipeLightbox({ ...OPTIONS, gallery });

  // PhotoSwipe only reads data-pswp-* by itself from a link (<a href>). Our
  // photos are buttons (no address to save), so hand it the data ourselves.
  // A "filter" gets PhotoSwipe's own result and returns a corrected one.
  lightbox.addFilter('domItemData', (itemData, element) => {
    const data = element.dataset;            // data-pswp-src → data.pswpSrc
    itemData.src = data.pswpSrc;             // the 2048 copy — also the fallback without srcset
    itemData.width = Number(data.pswpWidth);
    itemData.height = Number(data.pswpHeight);

    // Piece 5, part 4: all copies (1280, 2048, 2560). The browser picks the
    // smallest one that is sharp enough; PhotoSwipe tells it how wide the
    // photo is shown (sizes), also while zooming, so zooming in fetches 2560.
    if (data.pswpSrcset) {
      itemData.srcset = data.pswpSrcset;
    }

    // The thumbnail: shown at once while the big copy loads, and where the
    // zoom animation starts from.
    const thumb = element.querySelector('img');
    if (thumb) {
      itemData.msrc = thumb.currentSrc || thumb.src;
      itemData.alt = thumb.alt;
    }
    return itemData;
  });

  // #region caption and ⓘ button (piece 5, parts 2 and 3)
  // 'uiRegister' fires each time the lightbox opens, just before its buttons
  // are built: the moment to add our own elements. PhotoSwipe gives each one
  // a class from its name (pswp__lo-caption, pswp__button--lo-info).
  lightbox.on('uiRegister', () => {
    lightbox.pswp.ui.registerElement({
      name: 'lo-caption',
      order: 9,              // after PhotoSwipe's own elements
      isButton: false,
      appendTo: 'root',      // on the dark background, not inside the zoomable photo
      onInit: (el, pswp) => {
        // 'change' fires when the lightbox opens and after every swipe or arrow.
        pswp.on('change', () => {
          // data.element = the button this slide came from (PhotoSwipe keeps it);
          // its wrapper holds the hidden caption block of part 1.
          const button = pswp.currSlide?.data.element;
          const caption = button?.closest('.lo-gallery__photo')?.querySelector('.lo-caption');

          // Copy the block's <p> lines, not its HTML text: no innerHTML, so
          // nothing in it can ever run as code.
          el.replaceChildren(...(caption ? caption.cloneNode(true).childNodes : []));
          el.hidden = !caption;
        });
      },
    });

    // The ⓘ button in the top bar, left of the magnifier (zoom has order 10).
    lightbox.pswp.ui.registerElement({
      name: 'lo-info',
      title: 'Opnamegegevens',                          // Dutch tooltip
      ariaLabel: 'Opnamegegevens tonen of verbergen',
      order: 9,
      isButton: true,
      // A circle with an i, drawn as one shape: the ring is the outer circle
      // minus the inner one (evenodd), the i sits inside the hole. The icon
      // colour comes from PhotoSwipe's class pswp__icn, like its own buttons.
      html: '<svg aria-hidden="true" class="pswp__icn" viewBox="0 0 32 32" width="32" height="32">'
        + '<path fill-rule="evenodd" d="M16 6a10 10 0 1 0 0 20a10 10 0 1 0 0-20z'
        + 'm0 2a8 8 0 1 1 0 16a8 8 0 1 1 0-16z'
        + 'M15 14h2v8h-2z'
        + 'M16 10.2a1.3 1.3 0 1 0 0 2.6a1.3 1.3 0 1 0 0-2.6z"/></svg>',
      // On opening: apply the remembered choice. The class on PhotoSwipe's
      // root element switches the line on; the CSS hides it otherwise.
      onInit: (el, pswp) => {
        const shown = detailsShown();
        pswp.element.classList.toggle('lo-details-on', shown);
        el.setAttribute('aria-pressed', String(shown));   // screen readers: on/off
      },
      onClick: (event, el, pswp) => {
        const shown = !pswp.element.classList.contains('lo-details-on');
        pswp.element.classList.toggle('lo-details-on', shown);
        el.setAttribute('aria-pressed', String(shown));
        rememberDetails(shown);
      },
    });   // ← end of the ⓘ button's registerElement
  });     // ← end of lightbox.on('uiRegister', …)
  // #endregion

  lightbox.init();      // listens for clicks on the gallery's photos
});
// #endregion

// #region download protection (document 18, 9.4, Downloading, item 4)
// No right-click menu ("Save image as") and no dragging a photo to the desktop —
// on the gallery photos, the big photo of a hike or information post, and inside
// the lightbox (PhotoSwipe's element is .pswp).
// Elsewhere on the page right-click works as normal.
['contextmenu', 'dragstart'].forEach((type) => {
  document.addEventListener(type, (event) => {
    if (event.target instanceof Element && event.target.closest(`${ITEM}, .lo-page__photo, .pswp`)) {
      event.preventDefault();
    }
  });
});
// #endregion