<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 4 (caas): sidebar lists D7 drew empty, split bold names.
 *
 * @group ys_migrate_spike
 */
class CaasSidebarTest extends UnitTestCase {

  /**
   * A list is dropped only when the live page was read and lacks it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::liveShowsBlock
   */
  public function testLiveShowsBlock(): void {
    $live = ['block-search-form', 'block-system-main', 'block-block-4'];
    $this->assertFalse(HtmlToLayoutBuilder::liveShowsBlock($live, 'block-views-calendar-list-block-4'));
    $this->assertTrue(HtmlToLayoutBuilder::liveShowsBlock($live, 'block-block-4'));
    $this->assertTrue(HtmlToLayoutBuilder::liveShowsBlock(NULL, 'block-views-calendar-list-block-4'));
  }

}
