/**
 * @file
 * Starts PhotoSwipe on the collection galleries (document 18, 9.4).
 *
 * Piece 2: only proves that the PhotoSwipe files load.
 * Piece 4 replaces the test line with the real start-up code.
 */

// #region import — the path is relative to THIS file: js/ → ../assets/photoswipe/
import PhotoSwipeLightbox from '../assets/photoswipe/photoswipe-lightbox.esm.min.js';
// #endregion

// #region load test — "function" in the browser console means the import worked
console.log('PhotoSwipe lightbox:', typeof PhotoSwipeLightbox);
// #endregion