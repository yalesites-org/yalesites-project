<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Landing-children, loop round 3 (decided overnight, low).
 *
 * @group ys_migrate_spike
 */
class LandingChildrenUnlinkedTest extends UnitTestCase {

  /**
   * Children the landing page already links to are left out of its list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::childrenToList
   */
  public function testChildrenToList(): void {
    // Nursing's Giving: 7 children, 3 already in its cards.
    $this->assertSame([2, 4, 6, 7], HtmlToLayoutBuilder::childrenToList([1, 2, 3, 4, 5, 6, 7], [1, 3, 5, 99]));
    // Half or more linked (Academics): no list.
    $this->assertNull(HtmlToLayoutBuilder::childrenToList([1, 2, 3, 4], [1, 2]));
    $this->assertNull(HtmlToLayoutBuilder::childrenToList([], []));
    // None linked: all, in D7 order.
    $this->assertSame([3, 1, 2], HtmlToLayoutBuilder::childrenToList([3, 1, 2], []));
  }

}
