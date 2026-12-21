<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;

/**
 * Call-left-sidebar (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class SidebarFirstLeftTest extends UnitTestCase {

  /**
   * D7's first sidebar is on the left unless the probe measured otherwise.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::sidebarSide
   */
  public function testFirstSidebarIsLeft(): void {
    $this->assertSame('left', D7Context::sidebarSide('sidebar_first', ['sidebar_second' => 'right']));
    $this->assertSame('right', D7Context::sidebarSide('sidebar_first', ['sidebar_first' => 'right']));
    $this->assertSame('right', D7Context::sidebarSide('sidebar_second', []));
    $this->assertSame('left', D7Context::sidebarSide('sidebar_left', []));
  }

}
