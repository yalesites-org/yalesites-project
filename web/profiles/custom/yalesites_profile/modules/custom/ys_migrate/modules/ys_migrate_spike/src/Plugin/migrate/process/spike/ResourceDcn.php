<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE: ISBN or DOI as a Resource's Document Control Number.
 *
 * Publications ruling (Michael, 2026-12-18, yalesites-org/d7-migration#42).
 * Source: a list of [type name, identifier] (ResourceInfo). The type is a
 * term in the "dcn_types" vocabulary: YaleSites ships "ISBN"; "DOI" is made
 * the first time a site needs it.
 *
 * @code
 * field_cf_dcn: { plugin: spike_resource_dcn, source: resource_dcn }
 * @endcode
 */
#[MigrateProcess(id: 'spike_resource_dcn', handle_multiples: TRUE)]
class ResourceDcn extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $out = [];
    foreach (static::pairs($value) as [$type, $id]) {
      $out[] = ['dcn_type_target_id' => static::typeTerm($type), 'dcn_identifier' => $id];
    }
    return $out;
  }

  /**
   * The [type, identifier] pairs in a value, each once.
   */
  public static function pairs($value): array {
    $out = [];
    foreach (is_array($value) ? $value : [] as $pair) {
      if (is_array($pair) && count($pair) === 2 && trim((string) $pair[0]) !== '' && trim((string) $pair[1]) !== '') {
        $out[implode("\0", $pair)] = [trim((string) $pair[0]), mb_substr(trim((string) $pair[1]), 0, 255)];
      }
    }
    return array_values($out);
  }

  /**
   * The dcn_types term id for a type name, made when the site has none.
   */
  private static function typeTerm(string $name): int {
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $found = $storage->loadByProperties(['vid' => 'dcn_types', 'name' => $name]);
    if ($found) {
      return (int) reset($found)->id();
    }
    $term = $storage->create(['vid' => 'dcn_types', 'name' => $name]);
    $term->save();
    return (int) $term->id();
  }

}
