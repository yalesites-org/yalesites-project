<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipProcessException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 5): the fid of the D7 node's first image field.
 *
 * Board (reimaginingchurch homepage): Reflections had no teaser image, so
 * the post list showed none. The first image field (news image, featured
 * image...) is the teaser, the same one the converter leads the body with.
 *
 * @code
 * _image_fid: { plugin: spike_first_image_fid }
 * @endcode
 */
#[MigrateProcess(id: 'spike_first_image_fid')]
class FirstImageFid extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    foreach ($row->getSource() as $key => $v) {
      if (str_starts_with((string) $key, 'field_') && is_array($v) && isset($v[0]['fid']) && array_key_exists('alt', $v[0])) {
        return $v[0]['fid'];
      }
    }
    throw new MigrateSkipProcessException();
  }

}
