<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;

/**
 * Page-field-boxes-as-shown (Michael, Nursing notes board, 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class PageFieldBoxesTest extends UnitTestCase {

  /**
   * A customized view mode shows only its own fields; others use default.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::fieldDisplay
   */
  public function testViewModeDisplay(): void {
    $collection = [
      'display' => [
        'default' => ['type' => 'field_collection_view', 'weight' => 16, 'settings' => []],
        'sidebar' => ['type' => 'field_collection_fields', 'weight' => 10, 'settings' => ['view_mode' => 'full']],
      ],
    ];
    $image = ['display' => ['default' => ['type' => 'image', 'weight' => 13, 'settings' => []]]];
    $this->assertSame('field_collection_fields', D7Context::fieldDisplay($collection, 'sidebar', TRUE)[0]);
    // Nursing's contact box: the photo has no sidebar setting, so it's hidden.
    $this->assertNull(D7Context::fieldDisplay($image, 'sidebar', TRUE));
    // A view mode without its own settings falls back to the default display.
    $this->assertSame('image', D7Context::fieldDisplay($image, 'teaser', FALSE)[0]);
    $this->assertNull(D7Context::fieldDisplay(['display' => ['default' => ['type' => 'hidden']]], 'default', FALSE));
  }

  /**
   * The contact box comes over in full, with no link D7 didn't show.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::pickedItemsHtml
   */
  public function testContactBoxInFull(): void {
    $html = D7Context::pickedItemsHtml([[
      'title' => 'Reach Out to Us With Questions',
      'html' => '<h3>Office of Student Life</h3><p>ysn.studentlife@yale.edu</p><h3>Office of Admissions</h3><p>ysnadmissions@yale.edu</p>',
      'img' => NULL,
      'href' => '/node/145',
    ],
    ], FALSE);
    $this->assertStringContainsString('Office of Admissions', $html);
    $this->assertStringNotContainsString('/node/145', $html);
    // A sidebar box keeps a small heading, as D7 drew it.
    $this->assertStringStartsWith('<h3>Reach Out', $html);
  }

}
