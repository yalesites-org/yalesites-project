<?php

namespace Drupal\Tests\ys_core\Unit\Search;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the HTML element filter selectors that keep listings out of search.
 *
 * A Views listing embedded on a page renders its items into rendered_item, so
 * without a selector for the listing wrapper a page matches on words that only
 * appear in the items it lists. The wrapper class comes from the atomic theme's
 * inline view block templates.
 *
 * @group ys_core
 * @group yalesites
 *
 * @see yalesites-org/YaleSites-Internal#2422
 */
class SearchIndexListingExclusionConfigTest extends UnitTestCase {

  /**
   * Both indexes that index rendered page output must drop the listing.
   *
   * @dataProvider indexProvider
   */
  public function testListingWrapperIsFilteredFromIndex(string $index_id): void {
    $path = dirname(__DIR__, 7) . '/config/sync/search_api.index.' . $index_id . '.yml';
    $config = Yaml::parseFile($path);

    $filter = $config['processor_settings']['html_element_filter'];
    $selectors = array_map('trim', explode(',', $filter['css_selectors']));

    $this->assertContains('.ys-view', $selectors);
    $this->assertContains('.visually-hidden', $selectors);
    $this->assertContains('rendered_item', $filter['fields']);
  }

  /**
   * Data provider for index IDs.
   */
  public static function indexProvider(): array {
    return [
      'node_index' => ['node_index'],
      'secure_index' => ['secure_index'],
    ];
  }

}
