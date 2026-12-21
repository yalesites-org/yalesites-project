<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 5 (wgss): header-only D7 Views pages get their list page.
 *
 * @group ys_migrate_spike
 */
class HeaderListPagesTest extends UnitTestCase {

  /**
   * Only plain site paths are checked against D7's Views pages.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headerViewsPathCandidate
   */
  public function testHeaderViewsPathCandidate(): void {
    $this->assertTrue(HtmlToLayoutBuilder::headerViewsPathCandidate('news'));
    $this->assertTrue(HtmlToLayoutBuilder::headerViewsPathCandidate('calendar'));
    $this->assertTrue(HtmlToLayoutBuilder::headerViewsPathCandidate('news/archive'));
    $this->assertFalse(HtmlToLayoutBuilder::headerViewsPathCandidate('node/12'));
    $this->assertFalse(HtmlToLayoutBuilder::headerViewsPathCandidate('<front>'));
    $this->assertFalse(HtmlToLayoutBuilder::headerViewsPathCandidate('https://give.yale.edu'));
    $this->assertFalse(HtmlToLayoutBuilder::headerViewsPathCandidate('sites/default/files/a.pdf'));
    $this->assertFalse(HtmlToLayoutBuilder::headerViewsPathCandidate(''));
  }

}
