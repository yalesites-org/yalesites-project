<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-nursing-crest follow-up (loop round 3): the logo SVG gets a size.
 *
 * @group ys_migrate_spike
 */
class SvgWithSizeTest extends UnitTestCase {

  /**
   * A viewBox-only SVG gets width and height; a sized one is unchanged.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::svgWithSize
   */
  public function testSvgWithSize(): void {
    // Nursing's logo: an XML prolog, then an svg tag with only a viewBox.
    $nursing = '<?xml version="1.0"?><svg version="1.1" id="Layer_1" x="0px" y="0px" viewBox="0 0 914.73 85" style="x"><title>Yale School of Nursing</title></svg>';
    $out = HtmlToLayoutBuilder::svgWithSize($nursing);
    $this->assertStringContainsString('<svg width="914.73" height="85" version="1.1"', $out);
    $this->assertStringContainsString('<title>Yale School of Nursing</title>', $out);
    $sized = '<svg width="100" height="20" viewBox="0 0 914 85"></svg>';
    $this->assertSame($sized, HtmlToLayoutBuilder::svgWithSize($sized));
    $this->assertSame('<svg></svg>', HtmlToLayoutBuilder::svgWithSize('<svg></svg>'));
    // Only a width: both come from the viewBox.
    $this->assertSame('<svg width="10" height="5" viewBox="0 0 10 5"></svg>', HtmlToLayoutBuilder::svgWithSize('<svg width="50%" viewBox="0 0 10 5"></svg>'));
  }

}
