<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Utility navigation by position (loop 2026-12-21, utility-nav-by-position).
 *
 * @group ys_migrate_spike
 */
class UtilityNavByPositionTest extends UnitTestCase {

  /**
   * Header regions count, wherever the theme named them; others don't.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isHeaderRegion
   */
  public function testHeaderRegions(): void {
    foreach (['header_first', 'topper_second', 'branding', 'utility', 'page_top', 'menu'] as $r) {
      $this->assertTrue(HtmlToLayoutBuilder::isHeaderRegion($r), $r);
    }
    foreach (['content', 'sidebar_first', 'footer_third', 'preface_first', 'postscript_first'] as $r) {
      $this->assertFalse(HtmlToLayoutBuilder::isHeaderRegion($r), $r);
    }
  }

  /**
   * Every menu-drawing module reads as its menu (Nursing's Superfish too).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headerBlockMenu
   */
  public function testHeaderBlockMenu(): void {
    $vars = [
      'superfish_menu_2' => 'menu-secondary-menu:0',
      'nice_menus_menu_1' => 'menu-audience:0',
      'menu_block_4_parent' => 'menu-quick:0',
      'menu_block_4_level' => '1',
      'superfish_menu_3' => 'main-menu:1234',
    ];
    $var = static fn(string $n) => $vars[$n] ?? '';
    $this->assertSame('menu-secondary-menu', HtmlToLayoutBuilder::headerBlockMenu('superfish', '2', $var));
    $this->assertSame('menu-audience', HtmlToLayoutBuilder::headerBlockMenu('nice_menus', '1', $var));
    $this->assertSame('menu-quick', HtmlToLayoutBuilder::headerBlockMenu('menu_block', '4', $var));
    $this->assertSame('menu-secondary-menu', HtmlToLayoutBuilder::headerBlockMenu('menu', 'menu-secondary-menu', $var));
    $this->assertSame('secondary-menu', HtmlToLayoutBuilder::headerBlockMenu('system', 'secondary-menu', $var));
    // A submenu, a search box and a custom block aren't menus.
    $this->assertNull(HtmlToLayoutBuilder::headerBlockMenu('superfish', '3', $var));
    $this->assertNull(HtmlToLayoutBuilder::headerBlockMenu('search', 'form', $var));
    $this->assertNull(HtmlToLayoutBuilder::headerBlockMenu('block', '208', $var));
  }

  /**
   * A hand-typed row of links is a link row; a logo block is not.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headerLinkRow
   */
  public function testHeaderLinkRow(): void {
    $row = HtmlToLayoutBuilder::headerLinkRow('<ul><li><a href="/alumni">Alumni</a></li><li><a href="/news">News</a></li><li><a href="https://give.yale.edu">Donate Now</a></li></ul>');
    $this->assertSame([
      ['title' => 'Alumni', 'href' => '/alumni'],
      ['title' => 'News', 'href' => '/news'],
      ['title' => 'Donate Now', 'href' => 'https://give.yale.edu'],
    ], $row);
    $this->assertNull(HtmlToLayoutBuilder::headerLinkRow('<p><a href="https://nursing.yale.edu/"><img alt="School of Nursing logo" src="/logo.svg"></a></p>'));
    $this->assertNull(HtmlToLayoutBuilder::headerLinkRow('<p>Welcome to the school. Read our <a href="/news">news</a> and <a href="/events">events</a> to learn what we are working on this year.</p>'));
  }

}
