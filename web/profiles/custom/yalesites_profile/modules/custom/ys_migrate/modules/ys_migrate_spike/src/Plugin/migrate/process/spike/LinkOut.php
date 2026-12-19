<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (unmigrated-content audit, 2026-12-18): a post's External Source.
 *
 * Michael's rulings: a news-like item that only links out, and every copy of
 * an outside feed (yalenews_all_feed), is a link-out Post whose External
 * Source is the original. The site settings step stores, per mapped type,
 * its link field and whether every item links out
 * (ys_migrate_spike.link_out). Source: [nid, type, body].
 *
 * @code
 * _link_out: { plugin: spike_link_out, source: [nid, type, 'body/0/value'] }
 * @endcode
 */
#[MigrateProcess(id: 'spike_link_out', handle_multiples: TRUE)]
class LinkOut extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type, $body] = array_pad((array) $value, 3, '');
    $how = ((array) \Drupal::state()->get('ys_migrate_spike.link_out', []))[(string) $type] ?? NULL;
    $field = (string) ($how['field'] ?? '');
    if (!preg_match('/^field_[a-z0-9_]+$/', $field)) {
      return NULL;
    }
    try {
      $url = (string) D7Context::db()->query("SELECT {$field}_url FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $nid])->fetchField();
    }
    catch (\Exception) {
      return NULL;
    }
    return self::url($url, (string) $body, !empty($how['always']));
  }

  /**
   * The External Source URL for an item, or NULL.
   *
   * @param string $url
   *   The item's link field value.
   * @param string $body
   *   The item's body HTML.
   * @param bool $always
   *   TRUE for a feed copy: every item links out.
   */
  public static function url(string $url, string $body, bool $always = FALSE): ?string {
    $url = trim($url);
    if (!preg_match('#^https?://\S+$#i', $url)) {
      return NULL;
    }
    if ($always) {
      return $url;
    }
    // Link-only: nothing but the link itself (its own words, or the URL).
    $quoted = preg_quote($url, '#');
    $rest = preg_replace('#<a\s[^>]*href=["\']' . $quoted . '/?["\'][^>]*>.*?</a>#is', '', $body);
    $rest = str_replace([$url, '&nbsp;', "\u{00A0}"], ' ', html_entity_decode(strip_tags((string) $rest)));
    return trim($rest) === '' ? $url : NULL;
  }

}
