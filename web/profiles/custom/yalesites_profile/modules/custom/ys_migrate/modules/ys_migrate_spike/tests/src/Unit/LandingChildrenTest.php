<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Call-collections "never" and call-landing-children (loop board 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class LandingChildrenTest extends UnitTestCase {

  /**
   * A landing page's child list is a pages View of the landing page's tag.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::viewParams
   */
  public function testChildListIsAPagesList(): void {
    $p = json_decode(HtmlToLayoutBuilder::viewParams('pages', '42', 'list_item'), TRUE);
    $this->assertSame(['page'], $p['filters']['types']);
    $this->assertSame([42], $p['filters']['terms_include']);
    $this->assertSame('list_item', $p['view_mode']);
    $this->assertSame('all', $p['display']);
  }

}
