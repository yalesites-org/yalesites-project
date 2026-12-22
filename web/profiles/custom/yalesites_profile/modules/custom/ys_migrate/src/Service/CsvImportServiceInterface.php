<?php

namespace Drupal\ys_migrate\Service;

/**
 * Contract for a service that imports content from parsed CSV rows.
 *
 * CsvImportBatch resolves an import service from a string id carried in the
 * batch options and calls processImport() on whatever it gets back, so there
 * is no type at that call site to guarantee the importers stay in step.
 * This interface is that guarantee: it is what CsvImportBatch checks before
 * it calls, and what a new importer implements to become usable by the same
 * batch machinery.
 *
 * Rows arrive already parsed and normalised by CsvValidatorService, keyed by
 * lowercased column header, and may carry a '_row_number' key holding the
 * true CSV line so messages can name the line the editor sees.
 */
interface CsvImportServiceInterface {

  /**
   * Imports the given rows, creating content.
   *
   * @param array $data
   *   The parsed CSV rows.
   * @param bool $skip_duplicates
   *   Whether to skip rows that duplicate existing content.
   * @param array $options
   *   Choices the editor made on the import form, such as 'publish' for
   *   posts. An implementation ignores options it does not offer.
   *
   * @return array
   *   Import results, which always include:
   *   - 'created': int, the number of items created.
   *   - 'published': int, how many of the created items were saved published;
   *     the rest are drafts. Read from each saved item rather than from the
   *     'publish' option, because content moderation decides on save.
   *   - 'duplicates': array, labels of the rows skipped as duplicates, the
   *     same labels previewImport() gives.
   *   - 'errors': array, one message per row that could not be imported.
   *   An implementation may add further keys; CsvImportBatch understands
   *   'needs_media', 'needs_images' and 'needs_body' and ignores anything
   *   else.
   */
  public function processImport(array $data, $skip_duplicates, array $options = []);

  /**
   * Reports what importing the given rows would do, creating nothing.
   *
   * @param array $data
   *   The parsed CSV rows.
   * @param bool $skip_duplicates
   *   Whether rows duplicating existing content would be skipped.
   *
   * @return array
   *   Preview results, which always include:
   *   - 'duplicates': array, labels of the rows that would be skipped.
   *   - 'total': int, the number of rows examined.
   *   The rows that would be created come back under a per-implementation key
   *   ('valid_profiles', 'valid_resources', 'valid_posts', 'valid_events'),
   *   because each confirmation form renders its own content type and holds
   *   the concrete service to do it.
   */
  public function previewImport(array $data, $skip_duplicates);

}
