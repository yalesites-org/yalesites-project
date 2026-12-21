<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 6 (psychology.yale.edu): D7 teaser lists as cards.
 *
 * @group ys_migrate_spike
 */
class LoopRoundSixTest extends UnitTestCase {

  /**
   * Only the first occurrence of a part is removed.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::withoutFirst
   */
  public function testWithoutFirst(): void {
    $this->assertSame(' The Clinical Psychology area is', HtmlToLayoutBuilder::withoutFirst('Clinical Psychology The Clinical Psychology area is', 'Clinical Psychology'));
    $this->assertSame('abc', HtmlToLayoutBuilder::withoutFirst('abc', ''));
    $this->assertSame('abc', HtmlToLayoutBuilder::withoutFirst('abc', 'x'));
  }

  /**
   * Short teaser rows are cards; a row with long text means no cards.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::liveBlockCards
   */
  public function testLiveBlockCards(): void {
    $row = static fn(string $h, string $t): string => '<div class="views-row"><h2><a href="/r/' . strtolower($h) . '">' . $h . '</a></h2><p>' . $t . '</p><a href="/r/' . strtolower($h) . '">Read more about ' . $h . '</a></div>';
    $short = '<div id="b">' . $row('Clinical', 'The Clinical area is small.') . $row('Social', 'The Social area.') . '</div>';
    $cards = D7Context::liveBlockCards($short, 'b');
    $this->assertStringContainsString('The Clinical area is small.', $cards);
    $long = '<div id="b">' . $row('Clinical', 'Short.') . $row('Social', str_repeat('A long teaser sentence. ', 20)) . '</div>';
    $this->assertSame('', D7Context::liveBlockCards($long, 'b'));
  }
}
