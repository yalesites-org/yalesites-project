/**
 * @file
 * YaleSites list style behavior for CKEditor 5.
 *
 * Replaces the core patch 3274635-list-style-type.patch. Three things:
 * - A list keeps the style an editor picked, even when CKEditor's own
 *   stylesheet loads late (replaces core's editorStyleFix behavior).
 * - Nested lists step through 1, a, i for numbers and disc, circle, square for
 *   bullets, in the editing area and inside Layout Builder dialogs.
 * - Core's style fencing for #drupal-off-canvas is extended to #drupal-modal.
 */
((Drupal, once) => {
  const FENCE = 'data-drupal-ck-style-fence';
  const MODAL = '#drupal-modal';

  // Nested list sequence, in the editing area (outside any dialog).
  // A start at the beginning of the sequence (1 or disc) advances through it.
  // A start already at or past the last step (a, i, circle, square) has no
  // next step, so it holds there instead of wrapping back to the start.
  const NESTED_SEQUENCE = [
    ["ol[type='1'] ol:not([type])", 'lower-alpha'],
    ["ol[type='1'] ol:not([type]) ol:not([type])", 'lower-roman'],
    ["ol[type='a'] ol:not([type])", 'lower-roman'],
    ["ol[type='a'] ol:not([type]) ol:not([type])", 'lower-roman'],
    ["ol[type='i'] ol:not([type])", 'lower-roman'],
    ["ol[type='i'] ol:not([type]) ol:not([type])", 'lower-roman'],
    ["ul[type='disc'] ul:not([type])", 'circle'],
    ["ul[type='disc'] ul:not([type]) ul:not([type])", 'square'],
    ["ul[type='circle'] ul:not([type])", 'square'],
    ["ul[type='circle'] ul:not([type]) ul:not([type])", 'square'],
    ["ul[type='square'] ul:not([type])", 'square'],
    ["ul[type='square'] ul:not([type]) ul:not([type])", 'square'],
  ];

  // A numbered list with an explicit type. The type attribute only sets a
  // presentational hint, so a theme rule such as Atomic's unscoped
  // `ol { list-style-type: decimal }` beats it wherever the theme's CSS reaches
  // the editor: the Layout Builder block modal and the off-canvas panel.
  // These rules are more specific than any bare element rule.
  const TYPED_NUMBERED = [
    ["ol[type='1']", 'decimal'],
    ["ol[type='a']", 'lower-alpha'],
    ["ol[type='i']", 'lower-roman'],
  ];

  // Untyped numbered lists inside a dialog, where core's fence resets list
  // styles back to browser defaults. Each rule has one more selector segment
  // than the one before it, so the deeper rule wins by specificity.
  const DIALOG_UNTYPED_NUMBERED = [
    ['ol:not([type]) li', 'decimal'],
    ['ol:not([type]) ol:not([type]) li', 'lower-alpha'],
    ['ol:not([type]) ol:not([type]) ol:not([type]) li', 'lower-roman'],
    ["ol[type='1'] ol:not([type]) li", 'lower-alpha'],
    ["ol[type='1'] ol:not([type]) ol:not([type]) li", 'lower-roman'],
    ["ol[type='a'] ol:not([type]) li", 'lower-roman'],
  ];

  /**
   * Builds CSS text from [selector, list-style-type] pairs.
   *
   * @param {Array} rules
   *   Pairs of selector and list-style-type value.
   * @param {string} prefix
   *   Text placed before every selector.
   *
   * @return {string}
   *   The CSS text.
   */
  const toCss = (rules, prefix = '') =>
    rules
      .map(
        ([selector, type]) => `${prefix}${selector} {list-style-type: ${type}}`,
      )
      .join('\n');

  /**
   * Adds a style element to the page once, by id.
   *
   * @param {string} id
   *   The element id.
   * @param {string} css
   *   The CSS text.
   */
  function addStyle(id, css) {
    if (document.getElementById(id)) {
      return;
    }
    const style = document.createElement('style');
    style.id = id;
    style.textContent = css;
    document.head.appendChild(style);
  }

  /**
   * Scopes CKEditor's list rules to untyped lists.
   *
   * CKEditor injects <style data-cke> rules that set list-style-type by
   * nesting depth. They override a list that has an explicit type attribute,
   * for example one picked from the list style dropdown.
   *
   * @param {CSSStyleSheet} sheet
   *   A stylesheet from a <style data-cke> element.
   */
  function scopeListRules(sheet) {
    // A cross-origin sheet throws on cssRules. An uncaught error here would
    // stop every behavior queued after this one.
    let rules;
    try {
      rules = [...sheet.cssRules];
    } catch (e) {
      return;
    }
    rules.forEach((rule) => {
      if (!rule.selectorText) {
        return;
      }
      // Each comma-separated selector is checked on its own, because core's
      // fencing joins a rule and its dialog-prefixed copy into one selector.
      let changed = false;
      const fixed = rule.selectorText.split(',').map((part) => {
        const selector = part.trim();
        if (
          (selector.includes(' ol') || selector.includes(' ul')) &&
          !selector.includes('type')
        ) {
          changed = true;
          return selector.replace(/\b(ol|ul)$/, '$1:not([type])');
        }
        return selector;
      });
      if (changed) {
        try {
          rule.selectorText = fixed.join(', ');
        } catch (e) {
          // Worst case this rule keeps overriding an explicit type.
        }
      }
    });
  }

  /**
   * Scopes a <style data-cke> element once its sheet is available.
   *
   * @param {HTMLStyleElement} node
   *   The style element.
   */
  function handleCkeStyle(node) {
    if (node.sheet) {
      scopeListRules(node.sheet);
    } else {
      node.addEventListener('load', () => scopeListRules(node.sheet), {
        once: true,
      });
    }
  }

  /**
   * Duplicates .ck rules under the modal wrapper, inside the style fence.
   *
   * Core does this for #drupal-off-canvas only. Same technique as core's
   * ckeditor5SelectorProcessing(), limited to the modal id.
   *
   * @param {CSSRuleList|CSSStyleSheet} container
   *   A stylesheet or a grouping rule such as @media.
   */
  function fenceModalRules(container) {
    let rules;
    try {
      rules = [...container.cssRules];
    } catch (e) {
      return;
    }
    rules.forEach((rule) => {
      if (rule.cssRules) {
        fenceModalRules(rule);
      }
      if (!rule.selectorText) {
        return;
      }
      if (
        !rule.selectorText.includes(MODAL) &&
        !rule.selectorText.includes('.ck')
      ) {
        return;
      }
      try {
        rule.selectorText = rule.selectorText
          .split(',')
          .flatMap((part) => {
            const selector = part.trim();
            if (selector.includes(MODAL)) {
              return `${selector}:not([${FENCE}] *)`;
            }
            if (selector.includes('.ck')) {
              return [
                selector,
                selector.replace('.ck', `${MODAL} [${FENCE}] .ck`),
              ];
            }
            return selector;
          })
          .join(', ');
      } catch (e) {
        // Leave a rule the browser will not rewrite as it is.
      }
    });
  }

  /**
   * Fences an editor that rendered inside #drupal-modal.
   *
   * @param {HTMLElement} editorElement
   *   The .ck-editor element CKEditor created.
   */
  function fenceModalEditor(editorElement) {
    editorElement.setAttribute(FENCE, '');
    if (!once('ys-ckeditor5-modal-reset', 'body').length) {
      return;
    }
    [...document.styleSheets].forEach(fenceModalRules);
    addStyle(
      'ys-ckeditor5-modal-reset',
      [
        `${MODAL} [${FENCE}] .ck.ck-content * {display:revert;background:revert;color:initial;padding:revert;}`,
        `${MODAL} [${FENCE}] .ck.ck-content li {display:list-item}`,
        toCss(DIALOG_UNTYPED_NUMBERED, `${MODAL} [${FENCE}] .ck.ck-content `),
      ].join('\n'),
    );
  }

  /**
   * Gives the off-canvas dialog the same untyped nested numbering.
   */
  function addOffCanvasSequence() {
    addStyle(
      'ys-ckeditor5-off-canvas-lists',
      toCss(
        DIALOG_UNTYPED_NUMBERED,
        `#drupal-off-canvas-wrapper [${FENCE}] .ck.ck-content `,
      ),
    );
  }

  // Replace core's one-shot behavior, which only sees styles that exist at
  // attach time and removes list-style-type from the rules outright.
  Drupal.behaviors.editorStyleFix = {
    attach() {
      if (!once('ys-editor-style-fix', 'html').length) {
        return;
      }
      document.querySelectorAll('style[data-cke]').forEach(handleCkeStyle);

      new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
          mutation.addedNodes.forEach((node) => {
            if (node.nodeType !== Node.ELEMENT_NODE) {
              return;
            }
            if (node.tagName === 'STYLE' && node.hasAttribute('data-cke')) {
              handleCkeStyle(node);
            }
          });
        });
      }).observe(document.head, { childList: true });

      // Applies in any editor, whichever dialog (if any) wraps it.
      addStyle(
        'ys-ckeditor5-nested-list-sequence',
        toCss([...TYPED_NUMBERED, ...NESTED_SEQUENCE], '.ck-content '),
      );
      addOffCanvasSequence();

      // Editors in #drupal-modal render after attach, so watch for them.
      new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
          mutation.addedNodes.forEach((node) => {
            if (node.nodeType !== Node.ELEMENT_NODE) {
              return;
            }
            const editors = node.matches('.ck-editor')
              ? [node]
              : [...node.querySelectorAll('.ck-editor')];
            editors.filter((el) => el.closest(MODAL)).forEach(fenceModalEditor);
          });
        });
      }).observe(document.body, { childList: true, subtree: true });
    },
  };
})(Drupal, once);
