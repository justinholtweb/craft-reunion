/*
 * Reunion's progressive enhancement. Nothing here creates content; every form works without it.
 *
 * - Confirm prompts for destructive buttons (data-reunion-confirm).
 * - "Quote" inserts the quoted post into the reply box instead of reloading the page, when the
 *   reply box is on the page. The quote text comes from the server (?quote=), never the DOM, so
 *   what is quoted is the source, not rendered HTML.
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var confirmEl = event.target.closest('[data-reunion-confirm]');

        if (confirmEl && !window.confirm(confirmEl.getAttribute('data-reunion-confirm'))) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', function (event) {
        var link = event.target.closest('[data-reunion-quote]');
        var box = document.getElementById('reunion-body');

        if (!link || !box || !window.fetch || !window.DOMParser) {
            return;
        }

        event.preventDefault();

        fetch(link.href, { credentials: 'same-origin' })
            .then(function (response) { return response.text(); })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var quoted = doc.getElementById('reunion-body');
                var text = quoted ? quoted.value : '';

                if (text) {
                    box.value = (box.value ? box.value.replace(/\s*$/, '\n\n') : '') + text;
                }

                box.focus();
                box.scrollIntoView({ block: 'center' });
            })
            .catch(function () { window.location.href = link.href; });
    });
})();
