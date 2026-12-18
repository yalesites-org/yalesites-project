<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Header and footer rules from Michael's yale.edu test run (2026-12-14).
 *
 * @group ys_migrate_spike
 */
class YaleEduHeaderFooterTest extends UnitTestCase {

  /**
   * A top-level menu_block block stands for its menu; a submenu block doesn't.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::menuBlockMenu
   */
  public function testMenuBlockMenu(): void {
    // yale.edu menu_block 2: Calendars, Give, News, Directories.
    $this->assertSame('menu-secondary-navigation', HtmlToLayoutBuilder::menuBlockMenu('menu-secondary-navigation:0', '1'));
    $this->assertSame('menu-gateway-navigation', HtmlToLayoutBuilder::menuBlockMenu('menu-gateway-navigation:0'));
    // Starts under a menu item, or at level 2: a submenu, not the menu.
    $this->assertNull(HtmlToLayoutBuilder::menuBlockMenu('main-menu:1234', '1'));
    $this->assertNull(HtmlToLayoutBuilder::menuBlockMenu('main-menu:0', '2'));
    $this->assertNull(HtmlToLayoutBuilder::menuBlockMenu(''));
  }

  /**
   * "Yale University" alone becomes "Yale"; every other name stays as is.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::siteName
   */
  public function testSiteName(): void {
    $this->assertSame('Yale', HtmlToLayoutBuilder::siteName('Yale University'));
    $this->assertSame('Yale', HtmlToLayoutBuilder::siteName(' yale  university '));
    $this->assertSame('Yale University Library', HtmlToLayoutBuilder::siteName('Yale University Library'));
    $this->assertSame('Department of English', HtmlToLayoutBuilder::siteName('Department of English'));
    $this->assertSame('', HtmlToLayoutBuilder::siteName(''));
  }

  /**
   * A footer block about a social account keeps its photos out of the logos.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isSocialPromoBlock
   */
  public function testSocialPromoBlock(): void {
    // yale.edu block 5: title "Yale on Instagram", info "Instagram", region footer_ig.
    $this->assertTrue(HtmlToLayoutBuilder::isSocialPromoBlock('Yale on Instagram', 'Instagram', 'footer_ig'));
    $this->assertTrue(HtmlToLayoutBuilder::isSocialPromoBlock('<none>', '', 'footer_ig'));
    $this->assertTrue(HtmlToLayoutBuilder::isSocialPromoBlock('', 'Follow us on Facebook', 'footer'));
    // Partner logos and plain footer blocks are untouched.
    $this->assertFalse(HtmlToLayoutBuilder::isSocialPromoBlock('Our partners', 'Partner logos', 'footer'));
    $this->assertFalse(HtmlToLayoutBuilder::isSocialPromoBlock('<none>', 'EO Statement footer', 'footer'));
    $this->assertFalse(HtmlToLayoutBuilder::isSocialPromoBlock('Visit', 'Visiting Yale', 'footer_first'));
  }

}
