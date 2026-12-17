/**
 * @file
 * Lets Enter in a block dialog's text field press the dialog's own submit.
 *
 * Every block form carries media library buttons ahead of the real submit.
 * Pressing Enter in a text field makes the browser click the first submit
 * button in the form, so on Drupal 11 Enter hit a hidden media library
 * "update" button and nothing visible happened. This sends Enter to the
 * form's own submit instead. Textareas, CKEditor and buttons keep Enter.
 */
/* global once */
/* eslint no-redeclare: ["error", { "builtinGlobals": false }] */

((Drupal, once) => {
  // One listener on the document: the form arrives inside an Ajax dialog, and
  // Drupal may hand attach() the form itself, which a descendant search misses.
  // eslint-disable-next-line no-param-reassign
  Drupal.behaviors.ysBlockDialogEnterSubmit = {
    attach() {
      once('ys-block-enter-submit', 'html').forEach(() => {
        document.addEventListener('keydown', (event) => {
          if (
            event.key !== 'Enter' ||
            event.isComposing ||
            event.defaultPrevented ||
            event.shiftKey ||
            event.ctrlKey ||
            event.altKey ||
            event.metaKey
          ) {
            return;
          }
          const { target } = event;
          if (
            !(target instanceof HTMLInputElement) ||
            ['submit', 'button', 'reset', 'image'].includes(target.type)
          ) {
            return;
          }
          const form = target.closest('form.ys-block-dialog');
          const submit =
            form &&
            form.querySelector('[data-drupal-selector="edit-actions-submit"]');
          if (submit && !submit.disabled) {
            event.preventDefault();
            // Drupal's Ajax binds a submit button to mousedown, so a plain
            // click() would fall through to a non-Ajax form post.
            submit.dispatchEvent(
              new MouseEvent('mousedown', { bubbles: true }),
            );
          }
        });
      });
    },
  };
})(Drupal, once);
