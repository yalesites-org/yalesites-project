<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Core\Database\Connection;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Skips a D7 document nothing the migration keeps links to.
 *
 * Rule gaps (Michael, 2026-12-03, linked-documents-only): a non-image
 * document (PDF, Word, Excel, PowerPoint) migrates only when migrated text
 * links to it (by path or public:// URI), a node's file field uses it
 * (file_usage), or a menu link points at it. Images are never skipped here.
 * The site settings pre phase works out what is linked (state
 * ys_migrate_spike.used_documents) and the post phase lists what was left
 * out for the hand-off report. DAVE TO REVIEW: a skip in the file
 * migrations, the least invasive place; the runner still downloads every
 * file, unused documents included.
 *
 * Source: [fid, uri, filemime].
 */
#[MigrateProcess(id: 'spike_document_used')]
class DocumentUsed extends ProcessPluginBase {

  public const DOCUMENT_MIMES = [
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  ];

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): mixed {
    [$fid, $uri, $mime] = array_pad((array) $value, 3, '');
    $used = \Drupal::state()->get('ys_migrate_spike.used_documents');
    // No list (an older runner): everything migrates, as before.
    if (!is_array($used) || static::keep((string) $fid, (string) $uri, (string) $mime, $used)) {
      return $value;
    }
    throw new MigrateSkipRowException('Document not linked from migrated content (linked-documents-only): ' . basename((string) $uri));
  }

  /**
   * Whether a file migrates: not a document, or a document something uses.
   *
   * Michael (approvals board, 2026-12-19): a file people uploaded through a
   * D7 site form ('form_only', formOnlyFids()) stays behind whatever it is,
   * images too, unless migrated text links to it.
   *
   * @param array $used
   *   ['fids' => [...], 'uris' => [...], 'form_only' => [...]] (uris as
   *   public://path).
   */
  public static function keep(string $fid, string $uri, string $mime, array $used): bool {
    $linked = in_array(rawurldecode($uri), $used['uris'] ?? [], TRUE) || in_array($uri, $used['uris'] ?? [], TRUE);
    if (in_array($fid, array_map('strval', $used['form_only'] ?? []), TRUE)) {
      return $linked;
    }
    if (!in_array(strtolower($mime), self::DOCUMENT_MIMES, TRUE)) {
      return TRUE;
    }
    return $linked || in_array($fid, array_map('strval', $used['fids'] ?? []), TRUE);
  }

  /**
   * The files only a D7 webform submission uses: uploads through a form.
   *
   * Michael (approvals board, 2026-12-19): "Leave them behind", documents
   * and images alike.
   *
   * @return string[]
   *   File ids.
   */
  public static function formOnlyFids(Connection $d7): array {
    return array_map('strval', $d7->query("SELECT fid FROM {file_usage} GROUP BY fid
      HAVING SUM(CASE WHEN module = 'webform' AND type = 'submission' THEN 1 ELSE 0 END) > 0
      AND SUM(CASE WHEN module = 'webform' AND type = 'submission' THEN 0 ELSE 1 END) = 0 ORDER BY fid")->fetchCol());
  }

  /**
   * The files D7's file_usage says something uses, minus form uploads.
   *
   * Michael (approvals board, 2026-12-19): files people uploaded through a
   * D7 site form (a webform submission, yalesite471's 56 senior essays) are
   * left behind. A webform submission's use doesn't count; any other use,
   * or text linking to the file, still keeps it.
   *
   * @return string[]
   *   File ids.
   */
  public static function usageFids(Connection $d7): array {
    return array_map('strval', $d7->query("SELECT DISTINCT fid FROM {file_usage} WHERE NOT (module = 'webform' AND type = 'submission') ORDER BY fid")->fetchCol());
  }

  /**
   * The public:// URIs a D7 text links to.
   *
   * @param string $html
   *   The text.
   * @param string $files_path
   *   The site's public files path (sites/default/files, sites/x/files).
   */
  public static function linkedUris(string $html, string $files_path): array {
    $files_path = trim($files_path, '/');
    $uris = [];
    $paths = array_unique([$files_path, 'sites/default/files']);
    // Dec 7 leftover fix (bug review finding 2): an attribute value runs to
    // its closing quote, so href="/sites/default/files/My File.pdf" (a raw
    // space, common in IMCE links) is public://My File.pdf, not public://My.
    // A value with no quotes around it (a menu link path) is read whole.
    $quoted = [];
    if (preg_match_all('#"([^"<>]*)"|\'([^\'<>]*)\'#', $html, $q, PREG_SET_ORDER)) {
      foreach ($q as $one) {
        $quoted[] = ($one[2] ?? '') !== '' ? $one[2] : $one[1];
      }
    }
    if (!preg_match('#["\'<>]#', $html)) {
      $quoted[] = $html;
    }
    foreach ($paths as $p) {
      if ($p === '') {
        continue;
      }
      foreach ($quoted as $value) {
        if (preg_match('#' . preg_quote($p, '#') . '/([^?\#]+)#i', $value, $one)) {
          $uris[] = 'public://' . rawurldecode(html_entity_decode(trim($one[1]), ENT_QUOTES | ENT_HTML5));
        }
      }
      if (preg_match_all('#' . preg_quote($p, '#') . '/([^"\'\s<>?\#]+)#i', $html, $m)) {
        foreach ($m[1] as $rel) {
          $uris[] = 'public://' . rawurldecode(html_entity_decode($rel, ENT_QUOTES | ENT_HTML5));
        }
      }
    }
    foreach ($quoted as $value) {
      if (preg_match('#public://([^?\#]+)#i', $value, $one)) {
        $uris[] = 'public://' . rawurldecode(trim($one[1]));
      }
    }
    if (preg_match_all('#public://([^"\'\s<>?\#]+)#i', $html, $m)) {
      foreach ($m[1] as $rel) {
        $uris[] = 'public://' . rawurldecode($rel);
      }
    }
    return array_values(array_unique($uris));
  }

}
