<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 4 (EPE): a filter with nothing to pick is left off.
 *
 * @group ys_migrate_spike
 */
class EmptyFiltersTest extends UnitTestCase {

  /**
   * Category and Year go when their items have none; search stays.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::withoutEmptyFilters
   */
  public function testWithoutEmptyFilters(): void {
    $params = json_decode(HtmlToLayoutBuilder::withYearAndCategory(HtmlToLayoutBuilder::resourceViewParams()), TRUE);
    $params['exposed_filter_options']['show_search_filter'] = 'show_search_filter';
    $params['category_filter_label'] = 'Topic';
    // EPE's Essay Library: no categories, no years.
    [$out, $dropped] = HtmlToLayoutBuilder::withoutEmptyFilters($params, FALSE, FALSE);
    $this->assertSame(['show_search_filter' => 'show_search_filter'], $out['exposed_filter_options']);
    $this->assertNull($out['category_filter_label']);
    $this->assertSame(['Category', 'Year'], $dropped);
    // Years but no categories: only Category goes.
    [$out, $dropped] = HtmlToLayoutBuilder::withoutEmptyFilters($params, FALSE, TRUE);
    $this->assertArrayHasKey('show_year_filter', $out['exposed_filter_options']);
    $this->assertSame(['Category'], $dropped);
    // Both present: unchanged.
    [$out, $dropped] = HtmlToLayoutBuilder::withoutEmptyFilters($params, TRUE, TRUE);
    $this->assertSame($params, $out);
    $this->assertSame([], $dropped);
  }

}
