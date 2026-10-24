<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\MenuParentVisible;

/**
 * Fixtures from the holdout test: 13 sites the rules never saw (2026-10-23).
 *
 * @group ys_migrate_spike
 */
class HoldoutTest extends UnitTestCase {

  /**
   * A D7 menu_links row plus the facts the plugin looks up.
   */
  private static function link(string $path, bool $routed = TRUE, ?bool $published = NULL, int $hidden = 0, int $external = 0): array {
    $link = [
      'hidden' => $hidden,
      'external' => $external,
      'link_path' => $path,
      'router_exists' => $routed,
    ];
    if ($published !== NULL) {
      $link['target_published'] = $published;
    }
    return $link;
  }

  /**
   * Hazarigroup: "Research" twice. One was a deleted View's page (no route).
   */
  public function testMenuLinkWithNoRouteIsLeftOut(): void {
    $link = self::link('research', FALSE);
    $this->assertStringContainsString('no longer exists', MenuParentVisible::hiddenReason($link, TRUE));
    // Its "Overview" child goes with it.
    $this->assertStringContainsString('parent that points at a D7 path', MenuParentVisible::hiddenReason($link, FALSE));
  }

  /**
   * Science: "About Us" twice. One pointed at a deleted node.
   */
  public function testMenuLinkToDeletedNodeIsLeftOut(): void {
    $link = self::link('node/6', TRUE, FALSE);
    $this->assertStringContainsString('deleted or unpublished', MenuParentVisible::hiddenReason($link, TRUE));
  }

  /**
   * Links D7 does show stay: a live node, <front>, an external link.
   */
  public function testShownMenuLinksStay(): void {
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('node/29', TRUE, TRUE), TRUE));
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('<front>'), TRUE));
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('https://yale.edu', FALSE, NULL, 0, 1), TRUE));
    // A hidden ancestor still hides its children (round 4).
    $this->assertNotNull(MenuParentVisible::hiddenReason(self::link('node/3', TRUE, NULL, 1), FALSE));
  }

  /**
   * Eight homepages lost their hero: three D7 slideshow views were unknown.
   */
  public function testSlideshowViews(): void {
    $this->assertSame('rotating_header_image', D7Context::slideshowFor('rotating_header_image-block')['type']);
    $this->assertSame('DESC', D7Context::slideshowFor('rotating_header_image-block')['order']);
    $this->assertSame('yale_rotating_feature', D7Context::slideshowFor('yale_rotating_feature-block')['type']);
    $this->assertSame('rotating_feature', D7Context::slideshowFor('Feature-block')['type']);
    $this->assertSame('rotating_feature', D7Context::slideshowFor('rotating_feature-block')['type']);
    $this->assertNull(D7Context::slideshowFor('news-block'));
  }

  /**
   * Science: the live page, not the region name, says above or below.
   *
   * Its theme draws "preface" blocks under the body.
   */
  public function testLivePosition(): void {
    $html = '<div id="block-system-main">Intro</div><div id="block-views-news-block">News</div>';
    $main = D7Context::livePosition($html, 'block-system-main');
    $this->assertGreaterThan($main, D7Context::livePosition($html, 'block-views-news-block'));
    $this->assertNull(D7Context::livePosition($html, 'block-block-9'));
    $this->assertNull(D7Context::livePosition(NULL, 'block-system-main'));
  }

  /**
   * Titleix: the cards mini panel shows on "<front>" and "test" only.
   */
  public function testFrontOnlyPages(): void {
    $this->assertTrue(D7Context::matchPath([], "<front>\ntest", TRUE));
    $this->assertFalse(D7Context::matchPath([], "node/464", TRUE));
  }

}
