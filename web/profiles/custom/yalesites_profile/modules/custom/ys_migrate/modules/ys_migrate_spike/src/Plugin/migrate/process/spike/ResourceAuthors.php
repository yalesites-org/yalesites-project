<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Component\Transliteration\PhpTransliteration;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (board 2026-10-24): D7 publication authors as YaleSites authors.
 *
 * Michael's ruling: authors are always authors in the platform. A name that
 * matches a migrated profile is an Affiliated Author (a profile reference);
 * any other name is a Non-Affiliated Author (first and last name).
 * Configuration "part": affiliated or nonaffiliated.
 *
 * @code
 * field_authors: { plugin: spike_resource_authors, source: '@_authors', part: affiliated }
 * @endcode
 */
#[MigrateProcess(id: 'spike_resource_authors', handle_multiples: TRUE)]
class ResourceAuthors extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $lines = static::lines($value);
    if (($this->configuration['part'] ?? '') === 'text') {
      // Day round 18 (history): the faculty author named by a D7 user
      // reference leads the citation, as D7 showed it above the other authors.
      if (!empty($this->configuration['professor'])) {
        $uids = array_filter(array_map(static fn($i) => (int) ($i['target_id'] ?? 0), (array) $row->getSourceProperty($this->configuration['professor'])));
        $nids = static::profilesForUsers($uids);
        $names = [];
        foreach ($nids ? \Drupal::entityTypeManager()->getStorage('node')->loadMultiple($nids) : [] as $node) {
          if (!in_array($node->label(), $lines, TRUE)) {
            $names[] = $node->label();
          }
        }
        $lines = array_merge($names, $lines);
      }
      return implode(', ', $lines);
    }
    $split = static::forText($lines);
    if (($this->configuration['part'] ?? 'nonaffiliated') !== 'affiliated') {
      return $split['nonaffiliated'];
    }
    $nids = $split['affiliated'];
    // Day round 14 (filmstudies, english): a D7 user reference to the faculty
    // author becomes that person's migrated profile.
    if (!empty($this->configuration['professor'])) {
      $uids = array_filter(array_map(static fn($i) => (int) ($i['target_id'] ?? 0), (array) $row->getSourceProperty($this->configuration['professor'])));
      $nids = array_merge(static::profilesForUsers($uids), $nids);
    }
    return array_map(static fn($nid) => ['target_id' => $nid], array_values(array_unique($nids)));
  }

  /**
   * Migrated profile node ids for D7 user ids (spike_profiles map).
   */
  public static function profilesForUsers(array $uids): array {
    $db = \Drupal::database();
    if (!$uids || !$db->schema()->tableExists('migrate_map_spike_profiles')) {
      return [];
    }
    return array_map('intval', $db->query('SELECT destid1 FROM {migrate_map_spike_profiles} WHERE sourceid1 IN (:u[]) AND destid1 IS NOT NULL', [':u[]' => array_values($uids)])->fetchCol());
  }

  /**
   * The author text lines in a D7 value: a string, or field items of any depth.
   */
  public static function lines($value): array {
    if (is_array($value)) {
      $out = [];
      foreach (isset($value['value']) ? [$value['value']] : $value as $v) {
        array_push($out, ...static::lines($v));
      }
      return $out;
    }
    $value = trim((string) $value);
    return $value === '' ? [] : [$value];
  }

  /**
   * An author line split against the migrated profiles.
   */
  public static function forText(string|array $text): array {
    $names = [];
    foreach ((array) $text as $line) {
      array_push($names, ...static::names((string) $line));
    }
    return static::assign($names, static::profiles());
  }

  /**
   * People named in a D7 author line, each as [first, last].
   *
   * Handles "First Last, First Last and First Last" and citation style
   * "Last, F.M., Last, G. and Last, H." ("et al" is dropped).
   */
  public static function names(string $text): array {
    $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text))), ',;');
    $text = preg_replace('/,?\s*\bet al\.?$/i', '', $text);
    if ($text === '') {
      return [];
    }
    $out = [];
    // Citation style: the token after each comma is initials.
    if (preg_match('/^[^,]+,\s*(?:[A-Z]{1,3}\.?-?\s?){1,3}(?:,|\s+and\s+|$)/u', $text)) {
      preg_match_all('/([^,]+?),\s*((?:[A-Z][a-z]?\.?-?\s?){1,3})(?:,\s*(?:and\s+|&\s*)?|\s+(?:and|&)\s+|$)/u', $text, $m, PREG_SET_ORDER);
      foreach ($m as $hit) {
        $last = trim(preg_replace('/^(and|&)\s+/i', '', trim($hit[1])));
        $out[] = [trim($hit[2], ' '), $last];
      }
      return array_values(array_filter($out, static fn($n) => $n[1] !== ''));
    }
    foreach (preg_split('/\s*(?:;|,\s*and\s+|,|\s+and\s+|\s*&\s*)\s*/u', $text) as $name) {
      $name = trim($name, " .");
      if ($name === '' || mb_strlen($name) > 100) {
        continue;
      }
      $words = explode(' ', $name);
      $last = array_pop($words);
      $out[] = [implode(' ', $words), $last];
    }
    return $out;
  }

  /**
   * Splits names into profile node ids and first/last pairs.
   *
   * @param array $names
   *   Each [first, last].
   * @param array $profiles
   *   Profile node id => [first, last].
   */
  public static function assign(array $names, array $profiles): array {
    $affiliated = [];
    $other = [];
    foreach ($names as [$first, $last]) {
      $nid = NULL;
      foreach ($profiles as $pid => [$pf, $pl]) {
        if (self::fold($pl) === self::fold($last) && self::firstMatches($first, $pf)) {
          $nid = $pid;
          break;
        }
      }
      if ($nid !== NULL) {
        $affiliated[$nid] = $nid;
      }
      else {
        $other[] = ['first' => mb_substr($first, 0, 100), 'second' => mb_substr($last, 0, 100)];
      }
    }
    return ['affiliated' => array_values($affiliated), 'nonaffiliated' => $other];
  }

  /**
   * A first name or its initials ("D." or "DI") against a profile's first name.
   */
  private static function firstMatches(string $first, string $profile_first): bool {
    $a = self::fold($first);
    $b = self::fold($profile_first);
    if ($a === '' || $b === '') {
      return FALSE;
    }
    if ($a === $b) {
      return TRUE;
    }
    // Initials: every letter given must start the profile's first name parts.
    $initials = preg_replace('/[^a-z]/', '', strtolower(preg_replace('/[.\s-]/', '', $first)));
    if (mb_strlen($initials) <= 3 && preg_match('/^[A-Z.\s-]+$/', $first)) {
      return str_starts_with($b, $initials[0]);
    }
    return FALSE;
  }

  /**
   * Lowercase ASCII letters only, so "Söll" and "Soll" match.
   */
  private static function fold(string $s): string {
    return strtolower(preg_replace('/[^a-z ]/i', '', (new PhpTransliteration())->transliterate(trim($s), 'en')));
  }

  /**
   * Migrated profiles, node id => [first, last].
   */
  private static function profiles(): array {
    static $profiles = NULL;
    // Not cached while empty: profiles may still be migrating.
    if (!$profiles) {
      $profiles = [];
      $db = \Drupal::database();
      if ($db->schema()->tableExists('node__field_last_name')) {
        $q = $db->query("SELECT l.entity_id, f.field_first_name_value AS first, l.field_last_name_value AS last FROM {node__field_last_name} l LEFT JOIN {node__field_first_name} f ON f.entity_id = l.entity_id WHERE l.bundle = 'profile'");
        foreach ($q as $r) {
          $profiles[(int) $r->entity_id] = [(string) $r->first, (string) $r->last];
        }
      }
    }
    return $profiles;
  }

}
