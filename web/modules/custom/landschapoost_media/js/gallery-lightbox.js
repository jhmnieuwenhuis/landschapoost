/**
 * @file
 * Opens the collection-gallery photos in PhotoSwipe (document 18, 9.4, piece 4).
 *
 * The template (piece 3) wraps each photo in
 *   <button class="lo-gallery__item" data-pswp-src data-pswp-width data-pswp-height …>
 * PhotoSwipe only reads data-pswp-* by itself from a link (<a>), so a filter
 * below hands it the data from the button. 
 * Caption: piece 5, part 2; ⓘ and HD button: parts 3 and 4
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
    itemData.src = data.pswpSrc;             // the 2048 copy
    itemData.width = Number(data.pswpWidth);
    itemData.height = Number(data.pswpHeight);

    // The thumbnail: shown at once while the big copy loads, and where the
    // zoom animation starts from.
    const thumb = element.querySelector('img');
    if (thumb) {
      itemData.msrc = thumb.currentSrc || thumb.src;
      itemData.alt = thumb.alt;
    }
    return itemData;
  });

  // #region caption (piece 5, part 2)
  // 'uiRegister' fires each time the lightbox opens, just before its buttons
  // are built: the moment to add our own element. PhotoSwipe gives it the
  // class pswp__lo-caption (from the name).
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
  });
  // #endregion

  lightbox.init();      // listens for clicks on the gallery's photos
});
// #endregion

// #region download protection (document 18, 9.4, Downloading, item 4)
// No right-click menu ("Save image as") and no dragging a photo to the desktop —
// on the gallery photos and inside the lightbox (PhotoSwipe's element is .pswp).
// Elsewhere on the page right-click works as normal.
['contextmenu', 'dragstart'].forEach((type) => {
  document.addEventListener(type, (event) => {
    if (event.target instanceof Element && event.target.closest(`${ITEM}, .pswp`)) {
      event.preventDefault();
    }
  });
});
// #endregion