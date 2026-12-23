<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Text D7 never showed stays out of the footer (loop 2026-12-21, mbb).
 *
 * @group ys_migrate_spike
 */
class FooterHiddenTextTest extends UnitTestCase {

  /**
   * The Yale mark icon link and screen-reader labels go; real text stays.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::dropHiddenText
   */
  public function testDropHiddenText(): void {
    $mbb = ' <div class="footer-logo"><a href="http://www.yale.edu" class="y-icons y-yale y-mark"><span class="element-invisible">Yale</span></a></div>';
    $this->assertSame('', trim(strip_tags(HtmlToLayoutBuilder::dropHiddenText($mbb))));
    $kept = '<p>Urban Media Project <span class="visually-hidden">(opens in a new tab)</span><a href="/about">About us</a></p>';
    $this->assertSame('<p>Urban Media Project <a href="/about">About us</a></p>', HtmlToLayoutBuilder::dropHiddenText($kept));
    // A linked logo image is kept for the footer logos.
    $logo = '<a href="https://yale.edu" class="y-icons"><img src="/logo.png" alt="Yale"></a>';
    $this->assertStringContainsString('<img', HtmlToLayoutBuilder::dropHiddenText($logo));
    $this->assertSame('<p>Plain</p>', HtmlToLayoutBuilder::dropHiddenText('<p>Plain</p>'));
  }

}
