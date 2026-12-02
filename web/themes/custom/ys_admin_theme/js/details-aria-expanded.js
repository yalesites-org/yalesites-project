/**
 * @file
 * Keeps aria-expanded on <summary> elements in step with the <details> state.
 *
 * Core's details-aria.js reads the `open` attribute as the string "open".
 * Native <details> sets it to an empty string, so on Drupal 11 the value never
 * flips to "false" after a panel is closed. The `toggle` event fires after every
 * open or close, whether by mouse, keyboard or script, so it is the source of
 * truth.
 */

/* global once */
/* eslint no-redeclare: ["error", { "builtinGlobals": false }] */

((Drupal, once) => {
  const sync = (details) => {
    const summary = details.querySelector(':scope > summary');
    if (summary) {
      summary.setAttribute('aria-expanded', details.open ? 'true' : 'false');
    }
  };

  // eslint-disable-next-line no-param-reassign
  Drupal.behaviors.ysDetailsAriaExpanded = {
    attach(context) {
      // The toggle event does not bubble, so listen in the capture phase.
      // The capture-phase body listener runs before core's details-aria.js
      // handler, and the final value was verified correct on a D11 multidev.
      once('ysDetailsAriaExpanded', 'body').forEach((body) => {
        body.addEventListener(
          'toggle',
          (event) => {
            if (event.target instanceof HTMLDetailsElement) {
              sync(event.target);
            }
          },
          true,
        );
      });
      context.querySelectorAll('details').forEach(sync);
    },
  };
})(Drupal, once);
