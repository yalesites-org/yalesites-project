<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-nursing-crest (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class SiteNameImageTest extends UnitTestCase {

  /**
   * Call-nursing-crest: only an SVG logo can be the Site Name Image.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::siteNameImageUri
   */
  public function testSiteNameImageIsSvgOnly(): void {
    $this->assertSame('public://d7/images/Yale-School-of-Nursing_YSN_Logo_SVG_Website-June-2023.svg',
      HtmlToLayoutBuilder::siteNameImageUri('https://nursing.yale.edu/sites/default/files/images/Yale-School-of-Nursing_YSN_Logo_SVG_Website-June-2023.svg'));
    $this->assertNull(HtmlToLayoutBuilder::siteNameImageUri('https://example.yale.edu/sites/default/files/logo.png'));
  }

}
