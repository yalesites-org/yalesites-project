<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * A D7 node's custom page title, as the node's metatags title.
 *
 * Rule gaps (Michael, 2026-12-03, meta-teaser). Source: nid. Returns the
 * field_metatags value (JSON, as Metatag 2 stores it), or NULL.
 */
#[MigrateProcess(id: 'spike_meta_title')]
class MetaTitle extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): ?string {
    $title = (string) (D7Context::metatags((int) $value)['title'] ?? '');
    return $title !== '' ? json_encode(['title' => $title]) : NULL;
  }

}
