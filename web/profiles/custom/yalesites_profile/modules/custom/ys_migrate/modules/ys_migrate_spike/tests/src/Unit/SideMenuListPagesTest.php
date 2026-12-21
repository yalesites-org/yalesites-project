<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * List pages linked from a D7 side menu (loop 2026-12-21, mbb.yale.edu).
 *
 * @group ys_migrate_spike
 */
class SideMenuListPagesTest extends UnitTestCase {

  /**
   * MBB's People side menu: D7 order, one per path and title, top level only.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::sideMenuLinks
   */
  public function testSideMenuLinks(): void {
    $rows = [
      ['title' => 'Emeritus', 'path' => 'people/emeritus', 'depth' => 1, 'hidden' => 0, 'weight' => -48],
      ['title' => 'Faculty', 'path' => 'people/faculty', 'depth' => 1, 'hidden' => 0, 'weight' => -50],
      ['title' => 'Administrative', 'path' => 'people/administrative', 'depth' => 2, 'hidden' => 0, 'weight' => -50],
      ['title' => 'Other Research Faculty', 'path' => 'people/research-scientist', 'depth' => 1, 'hidden' => 0, 'weight' => -45],
      ['title' => 'Postdoctoral Associates and Fellows', 'path' => 'postdoctoral-associates-fellows', 'depth' => 1, 'hidden' => 0, 'weight' => -45],
      ['title' => 'Postdoctoral Associates and Fellows', 'path' => 'people/postdoctoral-associates-fellows', 'depth' => 1, 'hidden' => 0, 'weight' => -44],
      ['title' => 'Staff', 'path' => 'people/administrative', 'depth' => 1, 'hidden' => 0, 'weight' => -41],
      ['title' => 'Faculty Support', 'path' => 'people/faculty-support', 'depth' => 1, 'hidden' => 1, 'weight' => -40],
      ['title' => 'Yale', 'path' => 'https://www.yale.edu', 'depth' => 1, 'hidden' => 0, 'weight' => -30],
      ['title' => 'In Memoriam', 'path' => 'memoriam', 'depth' => 1, 'hidden' => 0, 'weight' => -32],
    ];
    $links = HtmlToLayoutBuilder::sideMenuLinks($rows, ['about-us/locations']);
    $this->assertSame(['Faculty', 'Emeritus', 'Other Research Faculty', 'Postdoctoral Associates and Fellows', 'Staff', 'In Memoriam'], array_column($links, 'title'));
    $this->assertSame('postdoctoral-associates-fellows', $links[3]['path']);
    // A path the main menu already links (below the top level) isn't repeated.
    $this->assertSame([], HtmlToLayoutBuilder::sideMenuLinks([['title' => 'Our Locations', 'path' => 'about-us/locations', 'depth' => 1, 'hidden' => 0, 'weight' => 0]], ['about-us/locations']));
  }

  /**
   * A section page hangs under the main menu link with the same first word.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::sectionParentKey
   */
  public function testSectionParentKey(): void {
    $main = ['a' => 'about-us', 'p' => 'people/faculty', 'n' => 'news'];
    $this->assertSame('p', HtmlToLayoutBuilder::sectionParentKey('people/emeritus', $main));
    $this->assertSame('a', HtmlToLayoutBuilder::sectionParentKey('about-us/history', $main));
    // One-word paths and other sections have no parent.
    $this->assertNull(HtmlToLayoutBuilder::sectionParentKey('memoriam', $main));
    $this->assertNull(HtmlToLayoutBuilder::sectionParentKey('intranet/faculty', $main));
  }

}
