<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (overnight round 10): a non-page D7 node comes over only as the front.
 *
 * Changlab's D7 homepage was a "slideshow" node (a gallery with the site's
 * welcome text). Other sites use that type for slides, which stay out. The
 * site settings step stores the one node to keep. Source: [type, nid].
 */
#[MigrateProcess(id: 'spike_front_only', handle_multiples: TRUE)]
class FrontOnly extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$type, $nid] = array_pad((array) $value, 2, '');
    $page_types = TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', []));
    if (!static::keep((string) $type, (string) $nid, (string) \Drupal::state()->get('ys_migrate_spike.front_extra', ''), $page_types)) {
      // Recorded as ignored: left unprocessed, the slides kept the menu, alias
      // and redirect migrations that need spike_pages from running (round 10
      // regression check, six sites).
      throw new MigrateSkipRowException('', TRUE);
    }
    return $type;
  }

  /**
   * Pages always; another type only when it is the stored front node.
   *
   * Types the site settings step mapped to pages (courses ruling) always
   * come over too.
   */
  public static function keep(string $type, string $nid, string $front_extra, array $page_types = []): bool {
    return $type === 'page' || in_array($type, $page_types, TRUE) || ($front_extra !== '' && $nid === $front_extra);
  }

}
