/*
 * Reunion control panel behaviour.
 *
 * Craft 6 loads this on every CP page, in <head>, before Vue renders, and CP pages change through
 * Inertia visits without a reload. So nothing here looks for elements up front: one document-level
 * listener handles every screen, and reads what it needs from the markup.
 *
 * The moderation screens are plain forms, one per action, so they work without this script. All
 * it adds is the confirmation Craft 5's `data-confirm` gave: a form carrying
 * `data-reunion-confirm` asks first. It listens in the capture phase, ahead of anything the CP
 * attaches, and stops the submit entirely when the answer is no.
 */
(function () {
  'use strict';

  document.addEventListener('submit', function (event) {
    var form = event.target;

    if (!form || !form.matches || !form.matches('form[data-reunion-confirm]')) {
      return;
    }

    var message = form.getAttribute('data-reunion-confirm');

    if (message && !window.confirm(message)) {
      event.preventDefault();
      event.stopImmediatePropagation();
    }
  }, true);
})();
