<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * List rule order (Michael, 2026-12-21): a list's shape is what D7 showed.
 *
 * @group ys_migrate_spike
 */
class ListShapeOrderTest extends UnitTestCase {

  /**
   * Level 2: the measured live layout picks the display.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::modeForLayout
   */
  public function testLiveLayoutPicksTheDisplay(): void {
    // MBB /people/faculty: 41 photo tiles side by side on D7.
    $this->assertSame('card', D7Context::modeForLayout(['layout' => 'grid', 'image' => TRUE, 'rows' => 41]));
    // Post Lab /people: a table, one person per row, with photos.
    $this->assertSame('list_item', D7Context::modeForLayout(['layout' => 'stack', 'image' => TRUE]));
    $this->assertSame('condensed', D7Context::modeForLayout(['layout' => 'stack', 'image' => FALSE]));
    // Not measured: the caller's own rule decides.
    $this->assertNull(D7Context::modeForLayout([]));
  }

  /**
   * MBB faculty: a table style D7 drew as a grid is the Card Grid.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyD7Shape
   */
  public function testMeasuredGridWinsOverTheViewsStyle(): void {
    $shape = ['style' => 'table', 'image' => TRUE, 'layout' => 'grid', 'pager' => 'none', 'per_page' => 0, 'exposed' => [], 'sort' => NULL];
    $p = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['profile']]], $shape);
    $this->assertSame('card', $p['view_mode']);
    $this->assertArrayHasKey('show_thumbnail', $p['field_options']);
    // Unmeasured, the same table with photos is a list.
    $shape['layout'] = '';
    $this->assertSame('list_item', HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['profile']]], $shape)['view_mode']);
    // A grid D7 showed without images stays a grid without them.
    $bare = ['layout' => 'grid', 'image' => FALSE] + $shape;
    $p = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['post']]], $bare);
    $this->assertSame('card', $p['view_mode']);
    $this->assertArrayNotHasKey('show_thumbnail', $p['field_options']);
  }

}
