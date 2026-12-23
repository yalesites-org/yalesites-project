<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-my-maps (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class MyMapsTest extends UnitTestCase {

  /**
   * Call-my-maps: a Google My Maps embed is named for the hand-off.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isMyMaps
   */
  public function testMyMaps(): void {
    $this->assertTrue(HtmlToLayoutBuilder::isMyMaps('https://www.google.com/maps/d/embed?mid=1oBfYz5v89CW2HpG2exKjXf0SlXs&hl=en'));
    $this->assertFalse(HtmlToLayoutBuilder::isMyMaps('https://www.google.com/maps/embed?pb=!1m2'));
  }

}
