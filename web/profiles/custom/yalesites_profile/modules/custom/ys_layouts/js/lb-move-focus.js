/**
 * @file
 * Keeps keyboard focus on a block after it is moved in Layout Builder, and
 * keeps the "unsaved changes" warning to a single copy.
 *
 * On Drupal 11 the Move form's AJAX response leaves focus on a stray control
 * and shows the warning twice (YaleSites-Internal#2425).
 */
(($, Drupal, once) => {
  const MOVE_URL =
    /\/layout_builder\/move\/block\/[^/]+\/[^/]+\/[^/]+\/[^/]+\/([0-9a-f-]{36})/;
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

  Drupal.behaviors.ysLayoutsMoveFocus = {
    attach(context) {
      once('ys-lb-move-focus', 'html', context).forEach(() => {
        $(document).ajaxComplete((event, xhr, settings) => {
          const match = MOVE_URL.exec(settings.url || '');
          if (match) {
            focusMovedBlock(match[1]);
          }
        });
      });
    },
  };
})(jQuery, Drupal, once);
