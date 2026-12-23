<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-galleries (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class TemplateGalleriesTest extends UnitTestCase {

  /**
   * Call-galleries: only the template's code-defined galleries view counts.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isTemplateGalleriesRoute
   */
  public function testTemplateGalleriesRoute(): void {
    // MB&B's D7 router row for /galleries.
    $this->assertTrue(HtmlToLayoutBuilder::isTemplateGalleriesRoute('views_page', 'a:2:{i:0;s:9:"galleries";i:1;s:4:"page";}'));
    $this->assertFalse(HtmlToLayoutBuilder::isTemplateGalleriesRoute('views_page', 'a:2:{i:0;s:4:"news";i:1;s:4:"page";}'));
    $this->assertFalse(HtmlToLayoutBuilder::isTemplateGalleriesRoute('node_page_view', 'a:2:{i:0;s:9:"galleries";i:1;s:4:"page";}'));
    $this->assertFalse(HtmlToLayoutBuilder::isTemplateGalleriesRoute('views_page', 'not serialized'));
  }

}
