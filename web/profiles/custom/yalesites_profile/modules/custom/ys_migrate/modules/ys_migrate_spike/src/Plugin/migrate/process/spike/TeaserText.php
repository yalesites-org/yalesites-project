<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Component\Utility\Html;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 5): teaser text, like D7 made it.
 *
 * Source [summary, body]. The D7 summary when there is one; otherwise the
 * start of the body (first paragraph with text, cut at a sentence end near
 * 300 characters), which is what D7 listings showed. Board: reimaginingchurch
 * homepage posts without a summary had no teaser text.
 */
#[MigrateProcess(id: 'spike_teaser_text', handle_multiples: TRUE)]
class TeaserText extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$summary, $body] = array_pad((array) $value, 2, '');
    $summary = trim((string) $summary);
    if ($summary !== '' && trim(strip_tags($summary)) !== '') {
      return $summary;
    }
    return self::fromBody((string) $body);
  }

  /**
   * The first sentences of the body's first real paragraph, as one <p>.
   */
  public static function fromBody(string $body, int $max = 300): ?string {
    preg_match_all('#<p[^>]*>(.*?)</p>#is', $body, $m);
    $paras = $m[1] ?: [$body];
    foreach ($paras as $p) {
      $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($p), ENT_QUOTES | ENT_HTML5)));
      if (mb_strlen($text) < 20) {
        continue;
      }
      if (mb_strlen($text) > $max) {
        $cut = mb_substr($text, 0, $max);
        $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, '! ') ?: 0);
        $text = $end > 80 ? mb_substr($cut, 0, $end + 1) : rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max)) . '…';
      }
      return '<p>' . Html::escape($text) . '</p>';
    }
    return NULL;
  }

}
