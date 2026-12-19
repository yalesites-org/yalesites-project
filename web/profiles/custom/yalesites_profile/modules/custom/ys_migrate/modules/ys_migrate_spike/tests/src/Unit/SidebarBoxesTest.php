<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Core\Database\Database;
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


  /**
   * A tiny in-memory D7 with yalesite39's "Related Links" field block.
   *
   * Node 10 is a page with two links, node 11 a page with none, node 12 an
   * event (the field isn't on events). Returns the field block's delta.
   */
  private function relatedLinksD7(): string {
    if (!extension_loaded('pdo_sqlite')) {
      $this->markTestSkipped('pdo_sqlite is not available.');
    }
    Database::addConnectionInfo('d7_spike', 'default', [
      'driver' => 'sqlite',
      'database' => ':memory:',
      'prefix' => '',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
    ]);
    $db = Database::getConnection('default', 'd7_spike');
    $f = 'field_related_link';
    foreach ([
      "CREATE TABLE variable (name TEXT, value TEXT)",
      "CREATE TABLE node (nid INTEGER, type TEXT, status INTEGER)",
      "CREATE TABLE field_config (field_name TEXT, type TEXT, deleted INTEGER)",
      "CREATE TABLE field_config_instance (entity_type TEXT, bundle TEXT, field_name TEXT, data TEXT, deleted INTEGER)",
      "CREATE TABLE field_data_$f (entity_type TEXT, bundle TEXT, entity_id INTEGER, deleted INTEGER, delta INTEGER, {$f}_url TEXT, {$f}_title TEXT)",
      "INSERT INTO node VALUES (10, 'page', 1), (11, 'page', 1), (12, 'event', 1)",
      "INSERT INTO field_config VALUES ('$f', 'link_field', 0)",
      "INSERT INTO field_data_$f VALUES ('node', 'page', 10, 0, 0, 'node/412', 'Admissions'), ('node', 'page', 10, 0, 1, 'https://library.yale.edu', 'Library')",
    ] as $sql) {
      $db->query($sql);
    }
    $db->query('INSERT INTO variable VALUES (:n, :v)', [':n' => 'fieldblock-node-page-full', ':v' => serialize([$f => 'Related Links'])]);
    $db->query("INSERT INTO field_config_instance VALUES ('node', 'page', '$f', :d, 0)", [':d' => serialize(['label' => 'Related Links'])]);
    return md5("fieldblock-node-page-full-$f");
  }

  /**
   * A field block D7 showed nothing in is skipped, on the sidebar and body.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::fieldblockHasValue
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fieldblockChunk
   */
  public function testEmptyFieldBlockIsSkipped(): void {
    try {
      $delta = $this->relatedLinksD7();
      $this->assertTrue(D7Context::fieldblockHasValue(10, $delta));
      // A page that left the field empty, and an event (no such field).
      $this->assertFalse(D7Context::fieldblockHasValue(11, $delta));
      $this->assertFalse(D7Context::fieldblockHasValue(12, $delta));
      $this->assertFalse(D7Context::fieldblockHasValue(10, md5('no-such-block')));
      foreach (['page', 'post', 'profile', 'event'] as $bundle) {
        $this->assertNull(HtmlToLayoutBuilder::fieldblockChunk(11, (object) ['delta' => $delta, 'title' => 'Related Links'], $bundle));
      }
      // With a value, on an event: reported, not placed.
      $this->assertSame('', HtmlToLayoutBuilder::fieldblockChunk(10, (object) ['delta' => $delta, 'title' => ''], 'event'));
    }
    finally {
      Database::removeConnection('d7_spike');
    }
  }

  /**
   * A blank block title is the field's label; <none> is no heading.
   *
   * Dave's review (d7-migration#54): the sidebar passed '' for both.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::fieldLabel
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fieldblockChunk
   */
  public function testFieldBlockHeadingFromItsTitle(): void {
    try {
      $delta = $this->relatedLinksD7();
      $this->assertSame('Related Links', D7Context::fieldLabel('page', 'field_related_link'));
      $this->assertSame('', D7Context::fieldLabel('event', 'field_related_link'));
      $blank = HtmlToLayoutBuilder::fieldblockChunk(10, (object) ['delta' => $delta, 'title' => ''], 'page');
      $this->assertStringContainsString('data-spike-quicklinks="Related Links"', $blank);
      $titled = HtmlToLayoutBuilder::fieldblockChunk(10, (object) ['delta' => $delta, 'title' => ' See also '], 'profile');
      $this->assertStringContainsString('data-spike-quicklinks="See also"', $titled);
      $none = HtmlToLayoutBuilder::fieldblockChunk(10, (object) ['delta' => $delta, 'title' => '<none>'], 'page');
      $this->assertSame('<ul><li><a href="node/412">Admissions</a></li><li><a href="https://library.yale.edu">Library</a></li></ul>', $none);
    }
    finally {
      Database::removeConnection('d7_spike');
    }
  }

  /**
   * A profile's boxes join its own sidebar, after its buttons.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitProfileSidebar
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::profileSidebarBlocks
   */
  public function testProfileBoxesJoinItsSidebar(): void {
    $this->assertSame([[], ['box 1', 'box 2']], HtmlToLayoutBuilder::splitProfileSidebar('profile', ['box 1', 'box 2']));
    // A page keeps its own 70/30 sidebar section.
    $this->assertSame([['box 1'], []], HtmlToLayoutBuilder::splitProfileSidebar('page', ['box 1']));
    $this->assertSame(['Website', 'CV', 'box 1'], HtmlToLayoutBuilder::profileSidebarBlocks(['Website', 'CV'], ['box 1']));
  }

  /**
   * A post's boxes open the section below the body, before moved parts.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::postBelowBody
   */
  public function testPostBoxesGoBelowTheBody(): void {
    $this->assertSame(['box', 'links', 'moved list'], HtmlToLayoutBuilder::postBelowBody('post', ['box', 'links'], ['moved list']));
    $this->assertNull(HtmlToLayoutBuilder::postBelowBody('post', [], ['moved list']));
    $this->assertNull(HtmlToLayoutBuilder::postBelowBody('page', ['box'], []));
    $this->assertNull(HtmlToLayoutBuilder::postBelowBody('profile', ['box'], []));
  }

}
