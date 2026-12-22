<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 8 (naturewalk.yale.edu) fixes.
 *
 * @group ys_migrate_spike
 */
class LoopRoundEightTest extends UnitTestCase {

  /**
   * Items with their own write-ups are not photo-only galleries.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::itemsCarryText
   */
  public function testItemsCarryText(): void {
    // Trees: most items have long write-ups.
    $this->assertTrue(HtmlToLayoutBuilder::itemsCarryText([878, 867, 479, 12, 525], 5));
    // Photo galleries: captions at most.
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([0, 8, 15, 3], 4));
    // Half with text is enough; fewer is not.
    $this->assertTrue(HtmlToLayoutBuilder::itemsCarryText([100, 0], 2));
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([100], 3));
    $this->assertFalse(HtmlToLayoutBuilder::itemsCarryText([], 3));
  }

}
