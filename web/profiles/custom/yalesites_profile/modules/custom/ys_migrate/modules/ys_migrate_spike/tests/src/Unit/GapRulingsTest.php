<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's gap board (2026-10-30).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class GapRulingsTest extends UnitTestCase {

  /**
   * Jetzlab's homepage news block: blank block title, view titled "Lab News".
   *
   * @covers ::listHeading
   */
  public function testHomepageListKeepsTheD7Heading(): void {
    $this->assertSame('Lab News', HtmlToLayoutBuilder::listHeading('', 'Lab News'));
    // The block's own title wins over the view's.
    $this->assertSame('Upcoming Seminars', HtmlToLayoutBuilder::listHeading('Upcoming Seminars', 'Calendar'));
    // Hidden on D7 stays hidden; no title anywhere means no heading.
    $this->assertSame('<none>', HtmlToLayoutBuilder::listHeading('<none>', 'Lab News'));
    $this->assertSame('', HtmlToLayoutBuilder::listHeading('', ''));
  }

  /**
   * A views display overrides the default title, or inherits it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::displayTitle
   */
  public function testViewDisplayTitle(): void {
    $this->assertSame('Lab News', D7Context::displayTitle(['title' => 'Lab News'], []));
    $this->assertSame('News & Notes', D7Context::displayTitle(['title' => 'Lab News'], ['title' => 'News &amp; Notes']));
    $this->assertSame('', D7Context::displayTitle(['title' => 'Lab News'], ['title' => '']));
    $this->assertSame('', D7Context::displayTitle([], []));
  }

}
