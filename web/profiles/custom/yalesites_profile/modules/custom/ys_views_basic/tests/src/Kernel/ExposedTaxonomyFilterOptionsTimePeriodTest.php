<?php

namespace Drupal\Tests\ys_views_basic\Kernel;

use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\ys_views_basic\Service\ExposedTaxonomyFilterOptions;

/**
 * Guards usedTermIds() against an empty event time period (PHP 8.5).
 *
 * A NULL time period used to be read as an array key, which PHP 8.5 reports
 * as a deprecation. Kernel tests fail on deprecations, so a regression fails.
 *
 * @group yalesites
 */
class ExposedTaxonomyFilterOptionsTimePeriodTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'taxonomy',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
  }

  /**
   * An empty or unrecognised time period raises no PHP deprecation.
   *
   * @testWith [null]
   *           ["all"]
   */
  public function testTimePeriodIsHandled(?string $period): void {
    $service = new ExposedTaxonomyFilterOptions(
      $this->container->get('entity_type.manager'),
      $this->container->get('logger.channel.default'),
      $this->container->get('database'),
    );
    $deprecations = [];
    set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
      $deprecations[] = $errstr;
      return TRUE;
    }, E_DEPRECATED);
    try {
      $result = $service->usedTermIds([1 => 1], ['event'], $period);
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $deprecations);
    $this->assertSame([], $result);
  }

}
