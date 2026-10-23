<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Component\Utility\Html;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): D7 publication fields to one citation paragraph.
 *
 * Source is [authors, year, journal, volume, issue, pages, doi_url]; empty
 * parts are left out. "Smith J, Doe K (2019). Journal 12(3):45-67. doi"
 *
 * @code
 * field_citation/value:
 *   plugin: spike_citation
 *   source: [field_authors/0/value, field_year_of_publication/0/value, ...]
 * @endcode
 */
#[MigrateProcess(id: 'spike_citation', handle_multiples: TRUE)]
class Citation extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): ?string {
    [$authors, $year, $journal, $volume, $issue, $pages, $doi] = array_pad(array_map(
      static fn($v) => trim(strip_tags((string) $v)), (array) $value), 7, '');
    $out = $authors !== '' ? Html::escape($authors) : '';
    if ($year !== '') {
      $out .= ($out !== '' ? ' ' : '') . '(' . Html::escape($year) . ').';
    }
    elseif ($out !== '') {
      $out .= '.';
    }
    $where = Html::escape($journal) . ($volume !== '' ? ' ' . Html::escape($volume) : '') .
      ($issue !== '' ? '(' . Html::escape($issue) . ')' : '') . ($pages !== '' ? ':' . Html::escape($pages) : '');
    if (trim($where) !== '') {
      $out .= ' <em>' . trim($where) . '</em>.';
    }
    if ($doi !== '') {
      $out .= ' <a href="' . Html::escape($doi) . '">' . Html::escape($doi) . '</a>';
    }
    return trim($out) !== '' ? '<p>' . trim($out) . '</p>' : NULL;
  }

}
