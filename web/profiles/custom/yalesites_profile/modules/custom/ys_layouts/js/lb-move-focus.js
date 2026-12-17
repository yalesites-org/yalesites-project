/**
 * @file
 * Keeps keyboard focus on a block after it is moved in Layout Builder, and
 * keeps the "unsaved changes" warning to a single copy.
 *
 * On Drupal 11 the Move form's AJAX response leaves focus on a stray control
 * and shows the warning twice (YaleSites-Internal#2425).
 */
/* global jQuery, once */
/* eslint no-redeclare: ["error", { "builtinGlobals": false }] */

(($, Drupal, once) => {
  const MOVE_URL =
    /\/layout_builder\/move\/block\/[^/]+\/[^/]+\/[^/]+\/[^/]+\/([0-9a-f-]{36})/;
  // Submitting the Move form names the "op" button as the triggering element.
  // Opening the panel and changing the Region select do not.
  const SUBMIT_TRIGGER = /(^|&)_triggering_element_name=op(&|$)/;
  const MAX_WAIT_MS = 2000;
  const POLL_MS = 50;

  /**
   * Hides repeats of the same unsaved-changes warning.
   */
  function dedupeWarnings() {
    const seen = new Set();
    document.querySelectorAll('.glb-messages--warning').forEach((el) => {
      const text = el.textContent.replace(/\s+/g, ' ').trim();
      if (!text) {
        return;
      }
      if (seen.has(text)) {
        el.remove();
      }
      seen.add(text);
    });
  }

  /**
   * Whether an AJAX request is the Move form being submitted.
   */
  function isMoveSubmit(settings) {
    if (String(settings.type).toUpperCase() !== 'POST') {
      return false;
    }
    return SUBMIT_TRIGGER.test(
      typeof settings.data === 'string' ? settings.data : '',
    );
  }

  /**
   * Focuses the moved block's configuration button once it is re-rendered.
   */
  function focusMovedBlock(uuid, waited = 0) {
    const trigger = document.querySelector(
      `[data-layout-block-uuid="${uuid}"] button.trigger`,
    );
    if (trigger) {
      trigger.focus();
      dedupeWarnings();
      return;
    }
    if (waited < MAX_WAIT_MS) {
      setTimeout(() => focusMovedBlock(uuid, waited + POLL_MS), POLL_MS);
    }
  }

  // eslint-disable-next-line no-param-reassign
  Drupal.behaviors.ysLayoutsMoveFocus = {
    attach(context) {
      once('ys-lb-move-focus', 'html', context).forEach(() => {
        $(document).ajaxComplete((event, xhr, settings) => {
          const match = MOVE_URL.exec(settings.url || '');
          if (match && isMoveSubmit(settings)) {
            // Drupal refocuses the dialog in a timeout after the response; run
            // after it so the moved block keeps focus.
            setTimeout(() => focusMovedBlock(match[1]), POLL_MS);
          }
        });
      });
    },
  };
})(jQuery, Drupal, once);
