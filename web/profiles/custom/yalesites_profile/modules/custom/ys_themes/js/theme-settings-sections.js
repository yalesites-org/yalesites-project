/**
 * @file
 * Keeps each theme settings section's closed-state summary in step with the
 * option chosen inside it.
 */
((Drupal, once) => {
  Drupal.behaviors.ysThemesSectionSummaries = {
    attach(context) {
      once('ysThemesSections', '.ys-themes-section', context).forEach(
        (section) => {
          section.addEventListener('change', (event) => {
            const input = event.target;
            if (!input.matches('input.ys-themes--setting') || !input.checked) {
              return;
            }
            const item = section.querySelector(
              `[data-summary-setting="${input.name}"]`,
            );
            const label = input.closest('.form-item')?.querySelector('label');
            if (!item || !label) {
              return;
            }

            // Show the chosen option's swatches and name in the summary.
            const swatches = section.querySelector(
              `[data-summary-swatches-for="${input.name}"]`,
            );
            const chosenSwatches = label.querySelector('.colors');
            if (swatches) {
              swatches.innerHTML = chosenSwatches
                ? chosenSwatches.innerHTML
                : '';
            }
            const value = item.querySelector('[data-summary-value]');
            if (value) {
              const hidden = label.querySelector('.visually-hidden');
              value.textContent =
                input.name !== 'global_theme' && hidden
                  ? hidden.textContent.trim()
                  : label.firstChild.textContent.trim();
            }
          });
        },
      );
    },
  };
})(Drupal, once);
