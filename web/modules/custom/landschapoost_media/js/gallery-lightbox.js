/**
 * @file
 * Opens the collection-gallery photos in PhotoSwipe (document 18, 9.4, piece 4).
 *
 * The template (piece 3) wraps each photo in
 *   <button class="lo-gallery__item" data-pswp-src data-pswp-width data-pswp-height …>
 * PhotoSwipe only reads data-pswp-* by itself from a link (<a>), so a filter
 * below hands it the data from the button. Caption, ⓘ and HD button: piece 5.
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