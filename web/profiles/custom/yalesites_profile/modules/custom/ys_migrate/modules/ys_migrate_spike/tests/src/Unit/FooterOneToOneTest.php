<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Footer-one-to-one (Michael, chat, 2026-12-21): no duplicates of the footer's own parts.
 *
 * @group ys_migrate_spike
 */
class FooterOneToOneTest extends UnitTestCase {

  /**
   * A footer link to yale.edu duplicates the footer's own Yale mark.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isYaleHomeLink
   */
  public function testYaleHomeLinkIsADuplicate(): void {
    $this->assertTrue(HtmlToLayoutBuilder::isYaleHomeLink('http://www.yale.edu/'));
    $this->assertTrue(HtmlToLayoutBuilder::isYaleHomeLink('https://yale.edu'));
    $this->assertFalse(HtmlToLayoutBuilder::isYaleHomeLink('http://directory.yale.edu/'));
    $this->assertFalse(HtmlToLayoutBuilder::isYaleHomeLink('https://www.yale.edu/about'));
  }

}
