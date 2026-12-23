<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * One long footer link group flows into two columns (footer-one-link-group-flows).
 *
 * @group ys_migrate_spike
 */
class FooterLinkFlowTest extends UnitTestCase {

  /**
   * MBB's 8 footer links: 5 under D7's heading, 3 in a headless second column.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::flowFooterColumns
   */
  public function testFlowFooterColumns(): void {
    $links = array_map(static fn($i) => ['link_url' => "/l$i", 'link_title' => "Link $i"], range(1, 8));
    $flowed = HtmlToLayoutBuilder::flowFooterColumns([['heading' => 'Helpful and Popular Links', 'links' => $links]]);
    $this->assertCount(2, $flowed);
    $this->assertSame('Helpful and Popular Links', $flowed[0]['heading']);
    $this->assertSame(array_slice($links, 0, 5), $flowed[0]['links']);
    $this->assertSame('', $flowed[1]['heading']);
    $this->assertSame(array_slice($links, 5), $flowed[1]['links']);
    // Five or fewer links, or two D7 groups: unchanged.
    $five = [['heading' => '', 'links' => array_slice($links, 0, 5)]];
    $this->assertSame($five, HtmlToLayoutBuilder::flowFooterColumns($five));
    $two = [['heading' => 'A', 'links' => $links], ['heading' => 'B', 'links' => $links]];
    $this->assertSame($two, HtmlToLayoutBuilder::flowFooterColumns($two));
  }

}
