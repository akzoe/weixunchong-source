;(function (window, document) {
    'use strict';

    function bindTableKeyboardScroll() {
        var regions = document.querySelectorAll('.legal-table-scroll');
        for (var i = 0; i < regions.length; i++) {
            (function (region) {
                region.addEventListener('keydown', function (event) {
                    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                    event.preventDefault();
                    region.scrollLeft += event.key === 'ArrowLeft' ? -80 : 80;
                });
            })(regions[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindTableKeyboardScroll);
    } else {
        bindTableKeyboardScroll();
    }
})(window, document);
