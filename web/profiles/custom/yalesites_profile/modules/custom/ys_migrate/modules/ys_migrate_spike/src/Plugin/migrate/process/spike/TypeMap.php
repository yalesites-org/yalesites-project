<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): keeps only the D7 types that map to this bundle.
 *
 * The site settings step stores the D7 type -> YaleSites bundle map in state
 * (news, blogs and "reflections" -> post). Rows of other types are skipped
 * quietly: another migration handles them, or the run report lists them.
 *
 * @code
 * _type: { plugin: spike_type_map, source: type, bundle: post }
 * @endcode
 */
#[MigrateProcess(id: 'spike_type_map')]
class TypeMap extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $map = \Drupal::state()->get('ys_migrate_spike.type_map', ['news' => 'post']);
    if (($map[(string) $value] ?? NULL) !== $this->configuration['bundle']) {
      throw new MigrateSkipRowException('', FALSE);
    }
    return $value;
  }

  /**
   * The D7 types a site's board ruling leaves out, with the handoff note.
   *
   * Open-calls board (Michael, 2026-10-29, babysitting-directory): a type
   * the board left out for one site (poc/overrides.json "leave_out_types",
   * type => what it holds) doesn't migrate, and the owner is asked first.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $override
   *   The site's overrides (poc/overrides.json).
   *
   * @return string[]
   *   The site note, by type left out; only types the site has.
   */
  public static function leftOut(array $types, array $override): array {
    $notes = [];
    foreach ((array) ($override['leave_out_types'] ?? []) as $type => $what) {
      if (isset($types[$type])) {
        $notes[$type] = sprintf('Left out on purpose: D7 content type "%s" (%d published%s). Talk to the owner first.', $type, $types[$type], is_string($what) && $what !== '' ? ', ' . $what : '');
      }
    }
    return $notes;
  }

  /**
   * The D7 types the site settings step mapped to pages, besides "page".
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): D7 courses come
   * over as pages. The pages migration takes these types too.
   *
   * @param array $map
   *   The stored D7 type => YaleSites bundle map.
   *
   * @return string[]
   *   The D7 types that become pages.
   */
  public static function pageTypes(array $map): array {
    return array_values(array_map('strval', array_keys(array_filter($map, static fn($b) => $b === 'page'))));
  }

  /**
   * D7 types that become pages: courses.
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): one page per D7
   * course, keeping its URL, in a "Courses" content collection (the site
   * settings step builds the collection after the pages exist).
   *
   * @param array $types
   *   Published D7 node counts by type.
   *
   * @return array
   *   Type => 'page', for the types this site has.
   */
  public static function pageMap(array $types): array {
    return isset($types['course']) ? ['course' => 'page'] : [];
  }

}
