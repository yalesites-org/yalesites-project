<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * List-cards-per-row (Michael, loop-bucket board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class CardsPerRowTest extends UnitTestCase {

  /**
   * List-cards-per-row: the card size gives D7's cards per row.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::cardSizeFor
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyD7Shape
   */
  public function testCardsPerRow(): void {
    $this->assertSame('small', HtmlToLayoutBuilder::cardSizeFor(4));
    $this->assertSame('small', HtmlToLayoutBuilder::cardSizeFor(5));
    $this->assertSame('large', HtmlToLayoutBuilder::cardSizeFor(3));
    $this->assertNull(HtmlToLayoutBuilder::cardSizeFor(0));
    $shape = ['style' => 'grid', 'image' => TRUE, 'layout' => 'grid', 'per_row' => 4, 'pager' => 'none', 'per_page' => 0, 'exposed' => [], 'sort' => NULL];
    // mbb Faculty: a 4-across grid is the Small card size.
    $p = HtmlToLayoutBuilder::applyD7Shape(['view_mode' => 'card', 'filters' => ['types' => ['profile']]], $shape);
    $this->assertSame('small', $p['card_size']);
    // A list never gets a card size.
    $p = HtmlToLayoutBuilder::applyD7Shape(['view_mode' => 'list_item', 'filters' => ['types' => ['post']]], ['layout' => 'stack', 'per_row' => 1] + $shape);
    $this->assertArrayNotHasKey('card_size', $p);
  }

}
