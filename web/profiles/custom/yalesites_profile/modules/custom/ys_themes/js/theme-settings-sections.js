/**
 * @file
 * Keeps each theme settings section's closed-state summary in step with the
 * option chosen inside it.
 */
((Drupal, once) => {
  /**
   * Copies a setting's chosen option into its section summary.
   *
   * The summary reads the dropdown, so it shows whatever the dropdown shows:
   * the swatches and the color or palette name of the selected option.
   *
   * @param {HTMLElement} section
   *   The section holding the setting.
   * @param {HTMLSelectElement} select
   *   The setting's hidden select.
   */
  function updateSummary(section, select) {
    const item = section.querySelector(
      `[data-summary-setting="${select.name}"]`,
    );
    const chosen = select
      .closest('.component-color-picker-wrapper')
      ?.querySelector('.palette-dropdown-option[data-selected="true"]');
    if (!item || !chosen) {
      return;
    }

    const swatches = section.querySelector(
      `[data-summary-swatches-for="${select.name}"]`,
    );
    if (swatches) {
      swatches.replaceChildren(
        ...Array.from(chosen.querySelectorAll('.palette-dropdown-swatch')).map(
          (swatch) => {
            const copy = document.createElement('span');
            copy.className = 'color';
            copy.style.background = swatch.dataset.hex || '';
            return copy;
          },
        ),
      );
    }
    const value = item.querySelector('[data-summary-value]');
    const name = chosen.querySelector('.palette-dropdown-name');
    if (value && name) {
      value.textContent = name.textContent.trim();
    }
  }

  Drupal.behaviors.ysThemesSectionSummaries = {
    attach(context) {
      once('ysThemesSections', '.ys-themes-section', context).forEach(
        (section) => {
          const refresh = () => {
            section
              .querySelectorAll('select.ys-themes--setting')
              .forEach((select) => updateSummary(section, select));
          };
          section.addEventListener('change', (event) => {
            if (event.target.matches('select.ys-themes--setting')) {
              updateSummary(section, event.target);
            }
          });
          // A palette change renames the colors in the other sections.
          section
            .closest('form')
            ?.addEventListener('ysThemesPaletteChanged', refresh);
        },
      );
    },
  };
})(Drupal, once);
