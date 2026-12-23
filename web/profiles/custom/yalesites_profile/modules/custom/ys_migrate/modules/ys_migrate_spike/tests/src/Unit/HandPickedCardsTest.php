<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Hand-picked-cards-placed (Michael, Nursing notes board, 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class HandPickedCardsTest extends UnitTestCase {

  /**
   * Picks with photos (Nursing's homepage cards) are Custom Cards, in order.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::pickedItemsHtml
   */
  public function testPicksWithPhotosAreCards(): void {
    $items = [];
    foreach (['Master of Science in Nursing', 'Graduate Entry Prespecialty in Nursing'] as $n => $t) {
      $items[] = ['title' => $t, 'html' => '<p>About the ' . $t . ' program.</p>', 'img' => ['src' => "/sites/default/files/c$n.jpg", 'alt' => ''], 'href' => '/node/' . (10 + $n)];
    }
    $parts = HtmlToLayoutBuilder::splitHtml(D7Context::pickedItemsHtml($items, TRUE));
    $this->assertSame('cards', $parts[0]['type']);
    $this->assertSame(['Master of Science in Nursing', 'Graduate Entry Prespecialty in Nursing'], array_column($parts[0]['cards'], 'heading'));
    $this->assertSame('/node/10', $parts[0]['cards'][0]['href']);
  }

  /**
   * Picks without photos (Nursing's Academics) keep their words and button.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::pickedItemsHtml
   */
  public function testPicksWithoutPhotosKeepTextAndButton(): void {
    $items = [
      ['title' => 'Master of Nursing (MN)', 'html' => '<p>An accelerated, sixteen-month program.</p>', 'img' => NULL, 'href' => '/node/5979'],
      ['title' => 'Joint Degrees', 'html' => '', 'img' => NULL, 'href' => '/node/164'],
    ];
    $parts = HtmlToLayoutBuilder::splitHtml(D7Context::pickedItemsHtml($items, TRUE));
    $types = array_column($parts, 'type');
    $this->assertContains('button', $types);
    $this->assertContains('divider', $types);
    $buttons = array_values(array_filter($parts, static fn($p) => $p['type'] === 'button'));
    $this->assertSame(['/node/5979', '/node/164'], array_column($buttons, 'href'));
    $this->assertStringContainsString('sixteen-month', json_encode($parts));
  }

}
