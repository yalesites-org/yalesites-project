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
    if ($form = self::boxUploadOnly((string) $body)) {
      $migrate_executable->saveMessage("Box upload page: the page only held the Box upload form '$form'. YaleSites doesn't support Box upload embeds, so it migrated unpublished. The owner could point visitors to a Microsoft Forms or SharePoint upload option instead.", 3);
      return 0;
    }
    return (int) $status;
  }

  /**
   * The Box upload form a body holds and nothing else, or ''.
   *
   * Loop board call-box-upload-pages (Michael, 2026-12-22, unpublish): The
   * Child Lab has 11 pages that are only a Box upload widget script. Scripts
   * never migrate, so each page would be published empty.
   *
   * @return string
   *   The form's title from the widget (or its Box folder), '' when the body
   *   holds anything else.
   */
  public static function boxUploadOnly(string $body): string {
    if (!preg_match('#<script[^>]+src="([^"]*app\.box\.com/upload-widget/[^"]*)"#i', $body, $m)) {
      return '';
    }
    $rest = preg_replace('#<script\b.*?</script>#is', '', $body);
    if (preg_match('#<(img|iframe|video|audio|object|embed|a)\b#i', $rest) || trim(html_entity_decode(strip_tags($rest), ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\u{a0}") !== '') {
      return '';
    }
    parse_str((string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $q);
    return trim((string) ($q['title'] ?? '')) ?: 'Box folder ' . ($q['folderID'] ?? '?');
  }

}
