define([], function () {
    'use strict';

    return function (config, details) {
        var slot = details.querySelector('[data-role="preview"]');

        function loadPreview() {
            var screenshot;

            if (!details.open || slot.childNodes.length) {
                return;
            }

            screenshot = new Image();
            screenshot.alt = slot.dataset.alt;
            screenshot.loading = 'lazy';
            screenshot.decoding = 'async';
            screenshot.referrerPolicy = 'no-referrer';
            screenshot.addEventListener('error', function () {
                slot.textContent = slot.dataset.failure;
            }, {once: true});
            slot.appendChild(screenshot);
            screenshot.src = slot.dataset.src;
        }

        details.addEventListener('toggle', loadPreview);
        loadPreview();
    };
});
