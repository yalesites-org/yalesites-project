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
   * A layout with no blocks is empty.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::layoutIsEmpty
   */
  public function testLayoutIsEmpty(): void {
    $empty = new class {

      public function getLayoutId(): string {
        return 'layout_onecol';
      }

      public function getComponents(): array {
        return [];
      }

    };
    $full = new class {

      public function getLayoutId(): string {
        return 'layout_onecol';
      }

      public function getComponents(): array {
        return ['a' => 1];
      }

    };
    $meta = new class {

      public function getLayoutId(): string {
        return 'ys_layout_page_meta';
      }

      public function getComponents(): array {
        return ['title' => 1];
      }

    };
    $this->assertTrue(HtmlToLayoutBuilder::layoutIsEmpty([$meta, $empty]));
    $this->assertTrue(HtmlToLayoutBuilder::layoutIsEmpty([]));
    $this->assertTrue(HtmlToLayoutBuilder::layoutIsEmpty([$empty]));
    $this->assertFalse(HtmlToLayoutBuilder::layoutIsEmpty([$empty, $full]));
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

  /**
   * An iframe address keeps plain ampersands between its parameters.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::embedCandidates
   */
  public function testEmbedAmpersands(): void {
    $c = HtmlToLayoutBuilder::embedCandidates('<iframe height="600" src="https://calendar.google.com/calendar/embed?height=600&amp;mode=AGENDA&amp;src=abc"></iframe>');
    $this->assertSame('<iframe height="600" src="https://calendar.google.com/calendar/embed?height=600&mode=AGENDA&src=abc"></iframe>', $c[0]);
    $this->assertStringNotContainsString('&amp;', $c[1]);
  }

  /**
   * A block layout without the main content block doesn't draw the body.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::pageDrawsMain
   */
  public function testPageDrawsMain(): void {
    $this->assertFalse(HtmlToLayoutBuilder::pageDrawsMain('<div id="block-views-news-block-4"></div><div id="block-block-6"></div>'));
    $this->assertTrue(HtmlToLayoutBuilder::pageDrawsMain('<div id="block-block-6"></div><div id="block-system-main"></div>'));
    $this->assertTrue(HtmlToLayoutBuilder::pageDrawsMain('<main>no block ids</main>'));
    // Nursing: the front node is drawn in full with no main block around it.
    $nursing = '<div id="block-block-6"></div><div id="node-home-page-289" class="ds-1col node node-home-page view-mode-full node-published"></div>';
    $this->assertTrue(HtmlToLayoutBuilder::pageDrawsMain($nursing, '289'));
    // Reflections: a different node drawn in full does not count.
    $this->assertFalse(HtmlToLayoutBuilder::pageDrawsMain($nursing, '12'));
    $this->assertFalse(HtmlToLayoutBuilder::pageDrawsMain($nursing));
    $this->assertTrue(HtmlToLayoutBuilder::pageDrawsMain('<div id="block-x"></div><div about="/node/6" typeof="foaf:Document" class="ds-1col node node-page view-mode-full">', '6'));
  }

  /**
   * A list of a type that became events is an event list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::typesAreEvents
   */
  public function testTypesAreEvents(): void {
    $map = ['talks' => 'event', 'news' => 'post'];
    $this->assertTrue(D7Context::typesAreEvents(['talks'], $map));
    $this->assertTrue(D7Context::typesAreEvents(['event'], $map));
    $this->assertFalse(D7Context::typesAreEvents(['talks', 'news'], $map));
    $this->assertFalse(D7Context::typesAreEvents([], $map));
  }

  /**
   * A recent fixed start date is an upcoming list; an old one shows all.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::periodFromFilters
   */
  public function testRecentFixedDateIsUpcoming(): void {
    $recent = date('Y-m-d', strtotime('-4 months'));
    $this->assertSame('future', D7Context::periodFromFilters([['id' => 'field_date_value', 'operator' => '>=', 'value' => ['value' => $recent]]]));
    $this->assertSame('all', D7Context::periodFromFilters([['id' => 'field_date_value', 'operator' => '>=', 'value' => ['value' => '2017-01-01']]]));
  }

}
