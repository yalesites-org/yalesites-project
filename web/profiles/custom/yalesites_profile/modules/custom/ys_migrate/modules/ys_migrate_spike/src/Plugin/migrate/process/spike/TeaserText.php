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
 * Source [teaser fields..., summary, body]. D7's own teaser field, then the D7 summary when there is one; otherwise the
 * start of the body (first paragraph with text, cut at a sentence end near
 * 300 characters), which is what D7 listings showed. Board: reimaginingchurch
 * homepage posts without a summary had no teaser text.
 */
#[MigrateProcess(id: 'spike_teaser_text', handle_multiples: TRUE)]
class TeaserText extends ProcessPluginBase {

  /**
   * The teaser limit (Michael, 2026-12-03, meta-teaser; the platform's
   * teaser field takes 150 characters). It was 300.
   */
  public const MAX = 150;

  /**
   * The runner's cache of shortened descriptions, keyed "nid:sha1(text)".
   */
  public static function descriptionCache(): array {
    static $cache = NULL;
    if ($cache === NULL) {
      $cache = [];
      try {
        $path = \Drupal::service('file_system')->realpath('public://d7_source/descriptions.json');
        $cache = $path && is_file($path) ? (array) (json_decode((string) file_get_contents($path), TRUE) ?: []) : [];
      }
      catch (\Throwable) {
      }
    }
    return $cache;
  }

  /**
   * A D7 search description as a teaser candidate.
   *
   * Within the limit it's used as written. Over it: the cached shortened text
   * when the cache has one for this node and text (and it fits), else the
   * text cut at a word boundary, no ellipsis.
   *
   * @return array
   *   ['text' => plain text, 'shortened' => bool, 'from_cache' => bool].
   */
  public static function metaCandidate(string $description, int $nid, array $cache, int $max = self::MAX): array {
    $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5)));
    if (mb_strlen($text) <= $max) {
      return ['text' => $text, 'shortened' => FALSE, 'from_cache' => FALSE];
    }
    $cached = (string) ($cache["$nid:" . sha1($text)] ?? '');
    if ($cached !== '' && mb_strlen($cached) <= $max) {
      return ['text' => $cached, 'shortened' => TRUE, 'from_cache' => TRUE];
    }
    return ['text' => self::wordCut($text, $max), 'shortened' => TRUE, 'from_cache' => FALSE];
  }

  /**
   * Text cut at the last word boundary within $max characters, no ellipsis.
   */
  public static function wordCut(string $text, int $max = self::MAX): string {
    if (mb_strlen($text) <= $max) {
      return $text;
    }
    $cut = mb_substr($text, 0, $max + 1);
    $at = mb_strrpos($cut, ' ');
    return rtrim(mb_substr($cut, 0, $at !== FALSE && $at > 0 ? $at : $max), " ,;:-\u{2013}\u{2014}");
  }

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $value = array_values((array) $value);
    // Rule gaps (Michael, 2026-12-03, meta-teaser): the D7 node's hand-written
    // search description comes after the hand-written teaser fields (the
    // first meta_after sources) and before the summary and body. Over the
    // teaser limit, it's the shortened text the runner cached before the
    // migration (poc/shorten_descriptions.py); no model runs here.
    $meta_at = isset($this->configuration['meta_after']) ? (int) $this->configuration['meta_after'] : NULL;
    $meta = NULL;
    if ($meta_at !== NULL && ($nid = (int) $row->getSourceProperty('nid'))) {
      $desc = (string) (D7Context::metatags($nid)['description'] ?? '');
      if ($desc !== '') {
        $meta = self::metaCandidate($desc, $nid, self::descriptionCache());
        array_splice($value, $meta_at, 0, [$meta['text']]);
      }
    }
    if ($meta !== NULL) {
      $body = (string) array_pop($value);
      foreach ($value as $i => $teaser) {
        $teaser = trim((string) $teaser);
        if ($teaser !== '' && trim(strip_tags($teaser)) !== '') {
          if ($i === $meta_at) {
            $migrate_executable->saveMessage('Teaser from the D7 search description (meta-teaser)' . ($meta['shortened'] ? ', shortened' : ''), 3);
          }
          return self::trimmed($teaser);
        }
      }
      return self::fromBody($body);
    }
    // Michael (chat 2026-11-13, andovernewton): D7's own teaser field (the
    // Annual Report's "Radical. Sustainable. Faithful." text) comes first, then
    // the summary, then the body. Long teasers are trimmed, never dropped.
    $body = (string) array_pop($value);
    foreach ($value as $teaser) {
      $teaser = trim((string) $teaser);
      if ($teaser !== '' && trim(strip_tags($teaser)) !== '') {
        return self::trimmed($teaser);
      }
    }
    return self::fromBody($body);
  }

  /**
   * A teaser or summary as one <p>, trimmed when it runs long.
   */
  public static function trimmed(string $teaser, int $max = self::MAX): ?string {
    if (mb_strlen(trim(strip_tags($teaser))) <= $max && preg_match('#^\s*<p[^>]*>#i', $teaser)) {
      return $teaser;
    }
    // Plain text or long: one paragraph of plain text, cut like fromBody().
    $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($teaser), ENT_QUOTES | ENT_HTML5)));
    return $text === '' ? NULL : self::fromBody('<p>' . Html::escape($text) . '</p>', $max, 1);
  }

  /**
   * The first sentences of the body's first real paragraph, as one <p>.
   */
  public static function fromBody(string $body, int $max = self::MAX, int $min = 20): ?string {
    preg_match_all('#<p[^>]*>(.*?)</p>#is', $body, $m);
    $paras = $m[1] ?: [$body];
    foreach ($paras as $p) {
      $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($p), ENT_QUOTES | ENT_HTML5)));
      if (mb_strlen($text) < $min) {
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
