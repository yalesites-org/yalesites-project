<?php

namespace Drupal\ys_migrate\Batch;

use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ys_migrate\Service\CsvImportServiceInterface;

/**
 * Batch API glue shared by the profile, resource, post and event CSV importers.
 *
 * A CSV of any real size timed out in a single request before this existed.
 * Drupal stores batch operations as serialized callback strings and may
 * invoke each one in a separate request, so every method here is static and
 * re-fetches services through \Drupal:: rather than relying on injected
 * state that would not survive across requests.
 */
class CsvImportBatch {

  /**
   * Rows processed per batch operation (one HTTP request each).
   *
   * Large enough that a several-hundred-row import doesn't spend most of its
   * wall-clock time on per-request overhead; small enough to keep even a
   * slow chunk (taxonomy term creation, node saves) well under typical PHP
   * execution time limits.
   */
  const CHUNK_SIZE = 50;

  /**
   * Builds a batch definition that imports $rows through $options.
   *
   * @param array $options
   *   Batch options: 'import_service_id' (service id of a service
   *   implementing \Drupal\ys_migrate\Service\CsvImportServiceInterface),
   *   'skip_duplicates' (whether to skip duplicates), 'entity_label' and
   *   'entity_label_plural' (the imported item's noun, e.g. 'post' and
   *   'posts', for the summary), and optionally 'import_options' (passed on
   *   to processImport(), e.g. ['publish' => TRUE] for posts).
   * @param array $rows
   *   The full set of already-parsed CSV rows.
   * @param int $file_id
   *   The uploaded file entity id, deleted once the batch finishes.
   * @param string $title
   *   The batch progress title.
   *
   * @return array
   *   A batch definition suitable for batch_set().
   */
  public static function build(array $options, array $rows, $file_id, $title) {
    $operations = [];

    // A file with headers but no rows still runs one empty chunk, so the
    // editor gets a summary rather than no message at all.
    foreach (array_chunk($rows, self::CHUNK_SIZE) ?: [[]] as $chunk) {
      $operations[] = [[static::class, 'processChunk'], [$options, $chunk]];
    }

    // Runs last regardless of how many chunks preceded it, so the upload
    // is cleaned up exactly once the whole import (not just one chunk) has
    // been processed.
    $operations[] = [[static::class, 'deleteUploadedFile'], [$file_id]];

    return [
      'title' => $title,
      'operations' => $operations,
      'finished' => [static::class, 'finished'],
    ];
  }

  /**
   * Batch operation: imports one chunk and folds its results into $context.
   *
   * Each chunk's 'errors', 'duplicates', 'needs_media', 'needs_images' and
   * 'needs_body' are appended as their own sub-array rather than merged into
   * a single running list, so this stays O(1) per chunk regardless of how
   * many rows have failed or need follow-up so far; finished() flattens the
   * sub-arrays once, at the end.
   *
   * @param array $options
   *   The options described in build().
   * @param array $chunk
   *   The rows in this chunk.
   * @param array $context
   *   The batch context, passed by reference.
   */
  public static function processChunk(array $options, array $chunk, array &$context) {
    if (!isset($context['results']['created'])) {
      $context['results'] = [
        'entity_label' => $options['entity_label'],
        'entity_label_plural' => $options['entity_label_plural'],
        'created' => 0,
        'published' => 0,
        'errors' => [],
        'duplicates' => [],
        'needs_media' => [],
        'needs_images' => [],
        'needs_body' => [],
      ];
    }

    $import_service = \Drupal::service($options['import_service_id']);

    // Resolved from a serialized id in a later request, so the type is not
    // guaranteed here. Naming the service beats a fatal "call to undefined
    // method" from inside a batch operation.
    if (!$import_service instanceof CsvImportServiceInterface) {
      throw new \InvalidArgumentException(sprintf(
        'The service "%s" must implement %s to be used as a CSV import service.',
        $options['import_service_id'],
        CsvImportServiceInterface::class
      ));
    }

    $chunk_result = $import_service->processImport($chunk, $options['skip_duplicates'], $options['import_options'] ?? []);

    $context['results']['created'] += $chunk_result['created'];
    $context['results']['published'] += $chunk_result['published'];
    $context['results']['errors'][] = $chunk_result['errors'];

    if (!empty($chunk_result['duplicates'])) {
      $context['results']['duplicates'][] = $chunk_result['duplicates'];
    }

    if (!empty($chunk_result['needs_media'])) {
      $context['results']['needs_media'][] = $chunk_result['needs_media'];
    }

    if (!empty($chunk_result['needs_images'])) {
      $context['results']['needs_images'][] = $chunk_result['needs_images'];
    }

    if (!empty($chunk_result['needs_body'])) {
      $context['results']['needs_body'][] = $chunk_result['needs_body'];
    }
  }

  /**
   * Batch operation: deletes the uploaded CSV once the import has run.
   *
   * @param int $file_id
   *   The file entity id.
   * @param array $context
   *   The batch context, passed by reference.
   */
  public static function deleteUploadedFile($file_id, array &$context) {
    $file = \Drupal::entityTypeManager()->getStorage('file')->load($file_id);
    if ($file) {
      $file->delete();
    }
  }

  /**
   * Batch finished callback: reports the accumulated results to the user.
   *
   * @param bool $success
   *   Whether the batch completed without a fatal error.
   * @param array $results
   *   The accumulated $context['results'] from the last operation that ran,
   *   with 'errors', 'duplicates', 'needs_media', 'needs_images' and
   *   'needs_body' still shaped as one sub-array per chunk. Empty if the batch
   *   failed before its first chunk completed.
   * @param array $operations
   *   The operations that were queued but never reached, if the batch
   *   stopped early.
   */
  public static function finished($success, array $results, array $operations) {
    $messenger = \Drupal::messenger();

    if (!$success) {
      // Chunks that completed before the failure already saved their nodes,
      // so their counts are reported rather than discarded -- otherwise an
      // editor who sees no results assumes nothing happened and re-runs the
      // whole file, creating duplicates of rows that did succeed.
      if (isset($results['created'])) {
        $results['errors'] = static::flatten($results['errors'] ?? []);
        $results['duplicates'] = static::flatten($results['duplicates'] ?? []);
        $results['needs_media'] = static::flatten($results['needs_media'] ?? []);
        $results['needs_images'] = static::flatten($results['needs_images'] ?? []);
        $results['needs_body'] = static::flatten($results['needs_body'] ?? []);
        foreach (static::buildMessages($results) as [$method, $message]) {
          $messenger->$method($message);
        }
      }

      // deleteUploadedFile() is normally the batch's own trailing operation,
      // so it never runs if an earlier chunk aborted the batch; run it here
      // from its still-queued arguments instead of leaving the upload behind.
      foreach ($operations as $operation) {
        if ($operation[0] === [static::class, 'deleteUploadedFile']) {
          $unused_context = [];
          static::deleteUploadedFile($operation[1][0], $unused_context);
          break;
        }
      }

      $messenger->addError(new TranslatableMarkup('The import did not finish. Check the results above, then try again if needed.'));
      return;
    }

    $results['errors'] = static::flatten($results['errors'] ?? []);
    $results['duplicates'] = static::flatten($results['duplicates'] ?? []);
    $results['needs_media'] = static::flatten($results['needs_media'] ?? []);
    $results['needs_images'] = static::flatten($results['needs_images'] ?? []);
    $results['needs_body'] = static::flatten($results['needs_body'] ?? []);

    foreach (static::buildMessages($results) as [$method, $message]) {
      $messenger->$method($message);
    }
  }

  /**
   * Flattens a list of per-chunk sub-arrays into one array, once.
   *
   * @param array $chunks
   *   A list of arrays, one per batch chunk.
   *
   * @return array
   *   All chunk values combined into a single flat list.
   */
  protected static function flatten(array $chunks) {
    return $chunks ? array_merge(...$chunks) : [];
  }

  /**
   * Builds the [messenger method, message] pairs finished() will display.
   *
   * Kept free of any \Drupal:: calls so the message text and shape can be
   * unit tested without a messenger service.
   *
   * @param array $results
   *   The accumulated results: 'entity_label', 'entity_label_plural',
   *   'created', 'published', and already-flat 'errors', 'duplicates',
   *   'needs_media', 'needs_images' and 'needs_body' lists.
   *
   * @return array
   *   A list of [messenger method name, message] pairs, starting with the
   *   summary from buildSummary().
   */
  public static function buildMessages(array $results) {
    $label = $results['entity_label'] ?? 'item';
    $messages = [static::buildSummary($results)];

    if (!empty($results['needs_media'])) {
      $messages[] = [
        'addWarning',
        new TranslatableMarkup(
          '@count imported resource(s) have no External Source and still need Resource Media attached: @titles', [
            '@count' => count($results['needs_media']),
            '@titles' => implode(', ', $results['needs_media']),
          ]
        ),
      ];
    }

    if (!empty($results['needs_images'])) {
      $args = [
        '@count' => count($results['needs_images']),
        '@titles' => implode(', ', $results['needs_images']),
      ];
      // Each importer stores its rich text somewhere different, so each says
      // where the editor has to go to put the images back.
      $messages[] = [
        'addWarning',
        $label === 'event'
          ? new TranslatableMarkup('@count imported event(s) had images, video or embeds in the Description that could not be imported. Edit each one and add them: @titles', $args)
          : new TranslatableMarkup('@count imported post(s) had images, video or embeds in the Body that could not be imported. Open each one in Layout Builder and add them: @titles', $args),
      ];
    }

    if (!empty($results['needs_body'])) {
      $messages[] = [
        'addWarning',
        new TranslatableMarkup(
          '@count imported post(s) have no Body and no External Source, so their page shows only the title. Open each one in Layout Builder and add content: @titles', [
            '@count' => count($results['needs_body']),
            '@titles' => implode(', ', $results['needs_body']),
          ]
        ),
      ];
    }

    foreach ($results['errors'] ?? [] as $error) {
      $messages[] = ['addError', $error];
    }

    return $messages;
  }

  /**
   * Builds the summary line that opens the import results.
   *
   * One line says how many items were created and whether they are drafts or
   * published, which rows were duplicates and how many failed, so an editor
   * need not open each item to find out. It is a warning when any row
   * failed; each failure is still listed as its own error after it.
   *
   * The data attribute is what import-summary.js reads to announce the line
   * to screen readers, since a message already on the page when it loads is
   * not announced.
   *
   * @param array $results
   *   The accumulated results, as for buildMessages().
   *
   * @return array
   *   A [messenger method name, message] pair.
   */
  public static function buildSummary(array $results) {
    $created = $results['created'] ?? 0;
    $published = $results['published'] ?? 0;
    $drafts = $created - $published;
    $duplicates = $results['duplicates'] ?? [];
    $failed = count($results['errors'] ?? []);
    $labels = [
      '@singular' => $results['entity_label'] ?? 'item',
      '@plural' => $results['entity_label_plural'] ?? 'items',
    ];

    $sentences = [];

    // An import publishes all of its items or none, so in practice only one
    // of these two is said; both are kept so a mixed result is still true.
    if ($drafts) {
      $sentences[] = new PluralTranslatableMarkup($drafts, 'Created 1 draft @singular.', 'Created @count draft @plural.', $labels);
    }
    if ($published) {
      $sentences[] = new PluralTranslatableMarkup($published, 'Created 1 @singular and published it.', 'Created @count @plural and published them.', $labels);
    }
    if (!$created) {
      $sentences[] = new TranslatableMarkup('No new @plural.', $labels);
    }
    // Named, so the editor can see which rows were already on the site
    // without comparing the file against it.
    if ($duplicates) {
      $sentences[] = new PluralTranslatableMarkup(
        count($duplicates),
        '1 row was a duplicate and was skipped: @titles.',
        '@count rows were duplicates and were skipped: @titles.',
        ['@titles' => implode(', ', $duplicates)]
      );
    }
    if ($failed) {
      $sentences[] = new PluralTranslatableMarkup($failed, '1 row failed.', '@count rows failed.');
    }

    // Each sentence is already-escaped translated markup, its duplicate titles
    // included, so joining them keeps the result safe to print as-is.
    return [
      $failed ? 'addWarning' : 'addStatus',
      Markup::create('<span data-ys-migrate-import-summary>' . implode(' ', $sentences) . '</span>'),
    ];
  }

}
