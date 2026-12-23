<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Footer-title-case (Michael, chat, 2026-12-21, mbb footer).
 *
 * @group ys_migrate_spike
 */
class FooterTitleCaseTest extends UnitTestCase {

  /**
   * MBB's footer links, typed in caps on D7.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerTitleCase
   */
  public function testCapsBecomeTitleCase(): void {
    $this->assertSame('Contact Us', HtmlToLayoutBuilder::footerTitleCase('CONTACT US'));
    $this->assertSame('Maps & Directions', HtmlToLayoutBuilder::footerTitleCase('MAPS & DIRECTIONS'));
    $this->assertSame('Terms & Privacy Policies', HtmlToLayoutBuilder::footerTitleCase('TERMS & PRIVACY POLICIES'));
    $this->assertSame('Yale Phonebook', HtmlToLayoutBuilder::footerTitleCase('YALE PHONEBOOK'));
    $this->assertSame('School of Nursing', HtmlToLayoutBuilder::footerTitleCase('SCHOOL OF NURSING'));
    $this->assertSame('The Yale Campus', HtmlToLayoutBuilder::footerTitleCase('THE YALE CAMPUS'));
    // Acronyms and the site's own initials stay.
    $this->assertSame('MB&B Intranet', HtmlToLayoutBuilder::footerTitleCase('MB&B INTRANET'));
    $this->assertSame('NIH Funding', HtmlToLayoutBuilder::footerTitleCase('NIH FUNDING'));
    $this->assertSame('YCEI News', HtmlToLayoutBuilder::footerTitleCase('YCEI NEWS', ['YCEI']));
    $this->assertSame('Give Now: Class of 2026', HtmlToLayoutBuilder::footerTitleCase('GIVE NOW: CLASS OF 2026'));
  }

  /**
   * Mixed-case labels (styled in caps by CSS) keep their own letters.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerTitleCase
   */
  public function testMixedCaseKeepsItsLetters(): void {
    $this->assertSame('Contact Us', HtmlToLayoutBuilder::footerTitleCase('Contact us'));
    $this->assertSame('PhD Program in Nursing', HtmlToLayoutBuilder::footerTitleCase('PhD program in nursing'));
    $this->assertSame('Make a Gift', HtmlToLayoutBuilder::footerTitleCase('make a gift'));
  }

}
