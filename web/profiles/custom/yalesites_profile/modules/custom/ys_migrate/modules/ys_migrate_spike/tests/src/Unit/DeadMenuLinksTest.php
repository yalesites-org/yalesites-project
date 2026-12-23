<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-dead-menu-links (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class DeadMenuLinksTest extends UnitTestCase {

  /**
   * Call-dead-menu-links: only an internal path D7 had nothing at is dead.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::deadOnD7
   */
  public function testDeadOnD7(): void {
    $this->assertTrue(HtmlToLayoutBuilder::deadOnD7('people/postdoctoral-associates', FALSE, FALSE));
    $this->assertFalse(HtmlToLayoutBuilder::deadOnD7('galleries', FALSE, TRUE));
    $this->assertFalse(HtmlToLayoutBuilder::deadOnD7('https://www.yale.edu/', FALSE, FALSE));
    $this->assertFalse(HtmlToLayoutBuilder::deadOnD7('<front>', FALSE, FALSE));
  }

}
