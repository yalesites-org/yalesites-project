<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (overnight round 5): a D7 link field URL that YaleSites can use.
 *
 * D7 link fields kept URLs like "church.yale.edu" with no scheme, which a
 * YaleSites link field treats as a path on the site.
 */
#[MigrateProcess(id: 'spike_link_uri')]
class LinkUri extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    return static::uri((string) $value);
  }

  /**
   * Adds https:// to a bare domain; leaves full URLs, paths and mailto alone.
   */
  public static function uri(string $url): string {
    $url = trim($url);
    if ($url === '' || preg_match('#^([a-z][a-z0-9+.-]*:|/|\#)#i', $url)) {
      return $url;
    }
    return preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/|$)#i', $url) ? "https://$url" : $url;
  }

}
