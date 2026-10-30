<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (night-calls board, Michael, 2026-10-25): report PDFs are Resources.
 *
 * A D7 news item that is mainly a link to a report PDF comes over as a
 * Resource, not a post. Source: [title, body]. With keep: false (posts) a
 * report row is skipped; with keep: true (spike_report_resources) any other
 * row is skipped quietly and the PDF's href is returned.
 */
#[MigrateProcess(id: 'spike_report_pdf', handle_multiples: TRUE)]
class ReportPdf extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$title, $body] = array_pad((array) $value, 2, '');
    $href = static::href((string) $title, (string) $body);
    if (!empty($this->configuration['keep'])) {
      if ($href === NULL) {
        throw new MigrateSkipRowException();
      }
      $migrate_executable->saveMessage('D7 news item that is mainly a report PDF came over as a Resource (night-calls board)', 3);
      return $href;
    }
    if ($href !== NULL) {
      throw new MigrateSkipRowException('D7 news item that is mainly a report PDF: migrated as a Resource instead');
    }
    return $value;
  }

  /**
   * The report PDF's href when the item is mainly a link to it, else NULL.
   *
   * One link, to a .pdf; "report" in the title or the link text (D7's own
   * words); no images, embeds or tables; under 300 characters of other text.
   */
  public static function href(string $title, string $body): ?string {
    if (preg_match('/<(img|iframe|table|video|object|embed)\b/i', $body)
      || !preg_match_all('/<a\b[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $body, $links, PREG_SET_ORDER)
      || count($links) !== 1) {
      return NULL;
    }
    [$whole, $href, $label] = $links[0];
    $href = html_entity_decode(trim($href));
    if (!preg_match('/\.pdf$/i', (string) parse_url($href, PHP_URL_PATH))) {
      return NULL;
    }
    $text = static fn(string $h): string => HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5)));
    if (!preg_match('/\breports?\b/i', $title . ' ' . $text($label)) || mb_strlen($text(str_replace($whole, '', $body))) >= 300) {
      return NULL;
    }
    return $href;
  }

}
