<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (demo board, Michael, 2026-12-08, Chubb fellows): a post's own date.
 *
 * A D7 type that became posts can keep the date that matters in a date field
 * of its own (a fellow's "Chubb Fellow" year), while its nodes were all
 * created on one import day (294 of Chubb's 306 fellows in 2018). When the
 * type has exactly one date field, that date is the post's publish date, so
 * a post View sorts and filters by year the way D7 grouped them. Source:
 * [nid, type]. Returns 'Y-m-d H:i:s' or NULL.
 */
#[MigrateProcess(id: 'spike_post_own_date', handle_multiples: TRUE)]
class PostOwnDate extends ProcessPluginBase {

  /**
   * Date field per type, so each type is worked out once.
   */
  private static array $fields = [];

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type] = array_pad((array) $value, 2, '');
    try {
      $db = D7Context::db();
      if (!array_key_exists((string) $type, self::$fields)) {
        $rows = $db->query("SELECT i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
          WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.deleted = 0", [':b' => (string) $type])->fetchAllKeyed();
        self::$fields[(string) $type] = self::dateField($rows);
      }
      $field = self::$fields[(string) $type];
      if ($field === NULL) {
        return NULL;
      }
      $v = $db->query("SELECT {$field}_value FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $nid])->fetchField();
      return self::normalize($v === FALSE ? NULL : (string) $v);
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * The type's one date field, or NULL when it has none or several.
   *
   * Fields the post already reads (field_date, field_publication_date,
   * field_publish_date) and expiry or unpublish dates don't count.
   *
   * @param array $fields
   *   Field name => D7 field type.
   */
  public static function dateField(array $fields): ?string {
    $dates = [];
    foreach ($fields as $name => $type) {
      if (in_array($type, ['datetime', 'date', 'datestamp'], TRUE) && preg_match('/^field_[a-z0-9_]+$/', (string) $name)
        && !in_array($name, ['field_date', 'field_publication_date', 'field_publish_date'], TRUE)
        && !preg_match('/expir|unpublish|deadline|end_date|updated|modified/', (string) $name)) {
        $dates[] = (string) $name;
      }
    }
    return count($dates) === 1 ? $dates[0] : NULL;
  }

  /**
   * A D7 date value as 'Y-m-d H:i:s': ISO strings or a Unix timestamp.
   */
  public static function normalize(?string $v): ?string {
    $v = trim((string) $v);
    if ($v === '') {
      return NULL;
    }
    if (ctype_digit($v)) {
      return gmdate('Y-m-d H:i:s', (int) $v);
    }
    return preg_match('/^(\d{4}-\d\d-\d\d)[T ]?(\d\d:\d\d:\d\d)?/', $v, $m) ? $m[1] . ' ' . ($m[2] ?? '00:00:00') : NULL;
  }

}
