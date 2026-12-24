/**
 * @file
 * Announces a CSV import's summary line to screen readers.
 */

((Drupal, once) => {
  /**
   * Reads the summary CsvImportBatch::buildSummary() marks out.
   *
   * The batch ends with a page load, and a message already on the page when it
   * loads is not announced, live region or not. Drupal.announce owns its own
   * live region, so the summary itself is deliberately not aria-live: that
   * would announce it twice.
   */
  Drupal.behaviors.ysMigrateImportSummary = {
    attach(context) {
      once(
        'ys-migrate-import-summary',
        '[data-ys-migrate-import-summary]',
        context,
      ).forEach((summary) => {
        Drupal.announce(summary.textContent.trim());
      });
    },
  };
})(Drupal, once);
