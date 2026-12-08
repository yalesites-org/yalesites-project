<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (ask-once-then-rule, 2026-10-27): a page-like type's main text.
 *
 * Most page-like D7 types keep their text in "body". Andover Newton's
 * landing_page keeps it in field_landing_page_blurb; the site settings step
 * stores that field per type (ys_migrate_spike.page_body) and this reads it
 * from D7. Any other row gets its body back unchanged. Source: [nid, type,
 * body value].
 */
#[MigrateProcess(id: 'spike_page_body', handle_multiples: TRUE)]
class PageBody extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type, $body] = array_pad((array) $value, 3, '');
    // Demo board (Michael, Dec 8, faculty.yale.edu): a Panels node (the D7
    // homepage) keeps its content in panes, not the body.
    if (in_array((string) $type, ['panel', 'panels', 'panel_node'], TRUE)) {
      try {
        $panels = D7Context::panelsHtml((int) $nid);
        if ($panels['skipped']) {
          $skipped = (array) \Drupal::state()->get('ys_migrate_spike.panels_skipped', []);
          $skipped[(string) $nid] = $panels['skipped'];
          \Drupal::state()->set('ys_migrate_spike.panels_skipped', $skipped);
        }
        return $panels['html'] !== '' ? $panels['html'] : $body;
      }
      catch (\Exception) {
        return $body;
      }
    }
    $field = static::field((string) $type, (array) \Drupal::state()->get('ys_migrate_spike.page_body', []));
    if ($field === NULL) {
      return $body;
    }
    try {
      return (string) D7Context::db()->query("SELECT {$field}_value FROM {field_data_{$field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $nid])->fetchField();
    }
    catch (\Exception) {
      return $body;
    }
  }

  /**
   * The D7 field to read for this type, or NULL to keep the body.
   */
  public static function field(string $type, array $page_body): ?string {
    $field = (string) ($page_body[$type] ?? '');
    return preg_match('/^field_[a-z0-9_]+$/', $field) ? $field : NULL;
  }

}
