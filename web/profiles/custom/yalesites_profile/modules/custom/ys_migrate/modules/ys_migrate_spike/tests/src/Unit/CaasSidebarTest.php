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

  /**
   * A bold name wrapped over two lines stays bold text, not two headings.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::startsLowercase
   */
  public function testSplitBoldNameIsNotHeadings(): void {
    $html = '<div><strong>The Connecticut Academy</strong></div><div><strong><span>of Arts and Sciences</span></strong></div><div>P.O. Box 203865</div><div>New Haven, CT 06520-3865</div>';
    $out = json_encode(HtmlToLayoutBuilder::splitHtml($html));
    $this->assertStringNotContainsString('<h2', $out);
    $this->assertStringContainsString('The Connecticut Academy', $out);
    // Two bold titles that each start a section still become headings.
    $out = json_encode(HtmlToLayoutBuilder::splitHtml('<p><strong>Membership</strong></p><p>Join us for talks and events held each month of the year.</p><p><strong>Publications</strong></p><p>Our books cover science and the arts.</p>'));
    $this->assertStringContainsString('<h2>Membership', $out);
    $this->assertTrue(HtmlToLayoutBuilder::startsLowercase(' of Arts'));
    $this->assertFalse(HtmlToLayoutBuilder::startsLowercase('Of Arts'));
  }

  /**
   * A box of bold roles and names gets no headings; bios still do.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isBoldDirectory
   */
  public function testBoldDirectoryHasNoHeadings(): void {
    $box = '<div><strong>President</strong></div><div><strong>Gerald D. Jaynes</strong><br>Yale University</div><div>&nbsp;</div>'
      . '<div><strong>Vice Presidents</strong></div><div><strong>Hans Dam</strong><br>The University of Connecticut</div>'
      . '<div><strong>Mary Paddock</strong></div><div>Quinnipiac University</div><div><strong>Treasurer*</strong></div><div><strong>TBD</strong></div>'
      . '<div><strong>Steward</strong></div><div><strong>Steven White</strong></div><div><strong>Webmaster</strong></div><div><strong>Susan McCaslin</strong></div>';
    $this->assertStringNotContainsString('<h2', json_encode(HtmlToLayoutBuilder::splitHtml($box)));
    $bio = str_repeat('Professor of history whose work covers the early republic, its newspapers, and its readers. ', 2);
    $bios = '';
    foreach (['Ann Lee', 'Bo Chen', 'Cy Diaz', 'Di Evans', 'Ed Fox', 'Flo Gray', 'Gus Hill', 'Hal Ito'] as $name) {
      $bios .= "<p><strong>$name</strong></p><p>$bio</p>";
    }
    $this->assertStringContainsString('<h2>Ann Lee</h2>', json_encode(HtmlToLayoutBuilder::splitHtml($bios), JSON_UNESCAPED_SLASHES));
    $this->assertTrue(HtmlToLayoutBuilder::isBoldDirectory(12, 9));
    $this->assertFalse(HtmlToLayoutBuilder::isBoldDirectory(12, 6));
    $this->assertFalse(HtmlToLayoutBuilder::isBoldDirectory(5, 5));
  }

}
