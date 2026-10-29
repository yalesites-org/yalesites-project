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
   * D7 types that become pages: courses, and page-like custom types.
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): one page per D7
   * course, keeping its URL, in a "Courses" content collection (the site
   * settings step builds the collection after the pages exist).
   *
   * Ask-once-then-rule (Michael, 2026-10-27): a custom type that is a page
   * by another name (eeb's academics_page, licensing's name_use_page,
   * andover newton's landing_page, book) becomes a page too. Conservative:
   * the name says page (or book), the type has one long text field to be
   * the body, at most three other fields, and nothing private or homepage.
   *
   * @param array $types
   *   Published D7 node counts by type.
   * @param array $fields
   *   Type => [field name => field type], the type's node field instances.
   *
   * @return array
   *   Type => 'page', for the types this site has.
   */
  public static function pageMap(array $types, array $fields = []): array {
    $map = isset($types['course']) ? ['course' => 'page'] : [];
    foreach (array_keys($types) as $type) {
      if (self::pageLikeBody((string) $type, (array) ($fields[$type] ?? [])) !== NULL) {
        $map[$type] = 'page';
      }
    }
    return $map;
  }

  /**
   * The field a page-like D7 type keeps its main text in, or NULL.
   *
   * "body" when the type has it; otherwise its one long text field
   * (andover newton's landing_page keeps it in field_landing_page_blurb).
   */
  public static function pageLikeBody(string $type, array $fields): ?string {
    if ($type === 'page' || !preg_match('/^book$|_page$/', $type)
      || preg_match('/private|restricted|intranet|front|home|block|schedule|webform/', $type)) {
      return NULL;
    }
    $long = array_keys(array_filter($fields, static fn($t) => in_array($t, ['text_with_summary', 'text_long'], TRUE)));
    $body = isset($fields['body']) ? 'body' : (count($long) === 1 ? $long[0] : NULL);
    if ($body === NULL || count($fields) - 1 > 3) {
      return NULL;
    }
    return $body;
  }

}
