<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Sidebar boxes and side fields (ruling 2026-12-18, d7-migration#45).
 *
 * Fixtures are the kinds of D7 sidebar block the unmigrated-content audit
 * counted as dropped: custom text boxes (block) and page fields shown as
 * blocks (fieldblock), on each YaleSites content type.
 *
 * @group ys_migrate_spike
 */
class SidebarBoxesTest extends UnitTestCase {

  /**
   * Boxes go in the sidebar on pages and profiles, below the body on posts.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::sideBoxPlace
   */
  public function testWhereEachBundlePlacesBoxes(): void {
    // Pages keep their whole sidebar, as before.
    foreach (['block', 'fieldblock', 'views', 'menu_block'] as $module) {
      $this->assertSame('sidebar', HtmlToLayoutBuilder::sideBoxPlace('page', $module));
    }
    // Profiles: custom boxes and fields in the sidebar under the contact info.
    $this->assertSame('sidebar', HtmlToLayoutBuilder::sideBoxPlace('profile', 'block'));
    $this->assertSame('sidebar', HtmlToLayoutBuilder::sideBoxPlace('profile', 'fieldblock'));
    // Posts: a section below the body.
    $this->assertSame('below', HtmlToLayoutBuilder::sideBoxPlace('post', 'block'));
    $this->assertSame('below', HtmlToLayoutBuilder::sideBoxPlace('post', 'fieldblock'));
    // Menus, lists and the rest still don't come over on posts and profiles.
    foreach (['views', 'menu_block', 'menu', 'sharethis', 'quicktabs'] as $module) {
      $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('post', $module));
      $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('profile', $module));
    }
    // Events have no editable sections: their boxes are listed for the owner.
    $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('event', 'block'));
    $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('event', 'fieldblock'));
    // Resources aren't in the ruling.
    $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('resource', 'block'));
  }

  /**
   * A D7 link field becomes one Quick Links block under the block's title.
   *
   * Yalesite39 "Related Links" (field_related_link on basic pages, 94 of
   * them with links): internal node paths, full URLs and a bare domain.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::linkFieldHtml
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testLinkFieldIsQuickLinks(): void {
    $html = D7Context::linkFieldHtml([
      ['url' => 'node/412', 'title' => 'Admissions &amp; Aid'],
      ['url' => 'https://nursing.yale.edu/apply', 'title' => ''],
      ['url' => '', 'title' => 'No address'],
      ['url' => 'library.yale.edu', 'title' => 'Library'],
    ], 'Related Links');
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertCount(1, $parts);
    $this->assertSame('quick_links', $parts[0]['type']);
    $this->assertSame('Related Links', $parts[0]['heading']);
    $this->assertSame([
      ['href' => 'node/412', 'title' => 'Admissions & Aid'],
      // A link with no title shows its address, as D7 did.
      ['href' => 'https://nursing.yale.edu/apply', 'title' => 'https://nursing.yale.edu/apply'],
      ['href' => 'https://library.yale.edu', 'title' => 'Library'],
    ], $parts[0]['links']);
    // The D7 node path is a site link the site settings step remaps.
    $this->assertSame('internal:/node/412', HtmlToLayoutBuilder::linkUri($parts[0]['links'][0]['href']));
  }

  /**
   * A link field with no heading is a plain list; one with no links is nothing.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::linkFieldHtml
   */
  public function testLinkFieldEdges(): void {
    // No heading (<none>): a plain list of the links, no Quick Links.
    $one = [['url' => 'https://x.yale.edu', 'title' => 'X']];
    $html = D7Context::linkFieldHtml($one, '<none>');
    $this->assertSame('<ul><li><a href="https://x.yale.edu">X</a></li></ul>', $html);
    $this->assertNotContains('quick_links', array_column(HtmlToLayoutBuilder::splitHtml($html), 'type'));
    $this->assertStringNotContainsString('data-spike-quicklinks', D7Context::linkFieldHtml($one, ''));
    $this->assertSame('', D7Context::linkFieldHtml([['url' => ' ', 'title' => 'Empty']], 'Related Links'));
    $this->assertSame('', D7Context::linkFieldHtml([], 'Related Links'));
  }

}
