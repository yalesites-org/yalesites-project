((Drupal) => {
  /**
   * Re-colors and re-names the dropdown options that follow the palette.
   *
   * Each such option, and the copy of it on the closed control, carries the
   * palette slot it reads (data-slot). Fixed colors and palette strips carry
   * none and are left as they are.
   *
   * @param {HTMLElement} root
   *   The element holding the dropdowns.
   * @param {Object} slots
   *   The chosen palette's slots: { 'slot-one': { hex, name }, ... }.
   */
  function applyPaletteToDropdowns(root, slots) {
    root
      .querySelectorAll('.palette-dropdown-swatch[data-slot]')
      .forEach((el) => {
        const color = slots[`slot-${el.dataset.slot}`];
        if (color) {
          el.dataset.hex = color.hex;
          el.style.setProperty('background-color', color.hex);
        }
      });
    root.querySelectorAll('.palette-dropdown-text[data-slot]').forEach((el) => {
      const color = slots[`slot-${el.dataset.slot}`];
      if (color) {
        const name = el.querySelector('.palette-dropdown-name');
        const hex = el.querySelector('.palette-dropdown-hex');
        if (name) {
          name.textContent = color.name;
        }
        if (hex) {
          hex.textContent = color.hex;
        }
      }
    });
    root
      .querySelectorAll('.palette-dropdown-option[data-slot]')
      .forEach((option) => {
        const color = slots[`slot-${option.dataset.slot}`];
        if (color) {
          option.setAttribute('aria-label', `${color.name} - ${color.hex}`);
        }
      });
    // The hidden select's own option text, which is what a screen reader
    // reads if the select is reached.
    root.querySelectorAll('select.ys-themes--setting').forEach((select) => {
      const picker = select.closest('.component-color-picker-wrapper');
      select.querySelectorAll('option').forEach((option) => {
        const match = picker?.querySelector(
          `.palette-dropdown-option[data-palette="${option.value}"][data-slot]`,
        );
        const color = match && slots[`slot-${match.dataset.slot}`];
        if (color) {
          option.textContent = `${color.name} - ${color.hex}`;
        }
      });
    });
  }

  Drupal.behaviors.ysLevers = {
    attach(context, settings) {
      // eslint-disable-line
      once('ysLevers', '.layout-container', context).forEach(() => {
        // Update root CSS variables
        function updateRoot(selector, value) {
          const prefix = selector.match(/--([a-z]*[0-9]*)/g);
          document.documentElement.style.setProperty(
            selector,
            `var(${prefix[0]}-${value})`,
          );
        }

        // Update data attributes
        function updateElement(selector, value) {
          const elements = document.querySelectorAll(selector);
          // These convert from element[data-attribute-name] to attributeName
          const dataAttribute = selector.match(/\[(.*?)\]/);
          const convertedAttributeName = dataAttribute[1]
            .replace('data-', '')
            .replace(/-([a-z]?)/g, (m, g) => g.toUpperCase());
          for (let i = 0; i < elements.length; i++) {
            // Skip the CTA button in the header
            if (!elements[i].classList.contains('utility-nav__cta')) {
              elements[i].dataset[convertedAttributeName] = value;
            }
          }
        }

        function initStyleDrawer() {
          // Each setting is a hidden select; the dropdown beside it sets its
          // value and fires a change event, which previews the page behind
          // the panel before anything is saved.
          const formItems = context.querySelectorAll(
            'select.ys-themes--setting',
          );

          formItems.forEach((select) => {
            select.addEventListener('change', () => {
              const { propType, selector } = select.dataset;
              if (propType === 'root') {
                updateRoot(selector, select.value);
              }
              if (propType === 'element') {
                updateElement(selector, select.value);
              }
            });
          });
        }

        // Wait for the drawer items to become available before init.
        setTimeout(() => {
          initStyleDrawer();
        }, 0);
      });

      // Picking a palette re-tints the swatches, names and hex codes of the
      // settings that follow it, so they preview the palette just picked
      // rather than the saved one. The palette options themselves are
      // excluded: each one shows its own palette. The newly selected palette
      // is the select's own value; the page cannot be asked for it, because
      // div[data-global-theme] only exists on front-end pages.
      once('ysLeversPalette', 'select[name="global_theme"]', context).forEach(
        (select) => {
          select.addEventListener('change', () => {
            const slots = ((settings.ysThemes || {}).paletteSlots || {})[
              select.value
            ];
            const form = select.closest('form');
            if (slots && form) {
              applyPaletteToDropdowns(form, slots);
              // Summaries read the dropdowns, so they update after them.
              form.dispatchEvent(new CustomEvent('ysThemesPaletteChanged'));
            }
          });
        },
      );
    },
  };
})(Drupal);
