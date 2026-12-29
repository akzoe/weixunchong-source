'use strict';
window.addEventListener('load', function () {
    var marker = document.getElementById('material-render-check');
    if (!marker) { return; }
    var images = Array.prototype.slice.call(document.images);
    marker.setAttribute('data-width', String(window.innerWidth));
    marker.setAttribute('data-frame', String(Math.max(0, window.outerHeight - window.innerHeight)));
    marker.textContent = String(Math.ceil(Math.max(document.body.scrollHeight, document.documentElement.scrollHeight)));
    marker.setAttribute('data-valid', images.every(function (image) {
        return image.complete && image.naturalWidth > 0;
    }) && document.documentElement.scrollWidth <= window.innerWidth + 1 ? '1' : '0');
});
