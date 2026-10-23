<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): template placeholder pages come over unpublished.
 *
 * Board (konezny About Us): the Yale D7 template's placeholder "About" text
 * was still live. It migrates as a draft and is reported for the owner.
 * Source: [status, body]. Returns the status to use.
 */
#[MigrateProcess(id: 'spike_template_status', handle_multiples: TRUE)]
class TemplateStatus extends ProcessPluginBase {

  /**
   * Text only the template's placeholder pages contain.
   */
  public const PLACEHOLDERS = [
    'page for your site should provide information that explains the purpose of your department',
  ];

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$status, $body] = array_pad((array) $value, 2, '');
    $text = html_entity_decode(strip_tags((string) $body), ENT_QUOTES | ENT_HTML5);
    foreach (self::PLACEHOLDERS as $marker) {
      if (stripos($text, $marker) !== FALSE) {
        $migrate_executable->saveMessage('D7 template placeholder page: migrated unpublished for the owner', 3);
        return 0;
      }
    }
    return (int) $status;
  }

}
