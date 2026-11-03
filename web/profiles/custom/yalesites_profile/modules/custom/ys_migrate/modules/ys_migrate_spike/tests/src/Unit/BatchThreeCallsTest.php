<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for Michael's batch-3 calls board (2026-11-02).
 *
 * @group ys_migrate_spike
 */
class BatchThreeCallsTest extends UnitTestCase {

  /**
   * Applied Math: a roster of four emails plus two addresses.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerShortContact
   */
  public function testRosterFooterKeepsStreetAddressAndPhone(): void {
    $html = "<h2>Contact Information</h2><h5>vladimir rokhlin<br />\n<em>PROGRAM CHAIR</em></h5>\n<p><em>Email: vladimir.rokhlin@yale.edu</em></p>\n<p>&nbsp;</p>\n"
      . "<h5>Ronald R. Coifman<br />\n<em>director of graduate studies</em></h5>\n<p><em>Email: coifman-ronald@yale.edu</em></p>\n"
      . "<h5>john wettlaufer<br />\n<em>director of undergraduate studies</em></h5>\n<p><em>Email: john.wettlaufer@yale.edu</em></p>\n"
      . "<h5>ian adelstein<br />\n<em>Associate Director of Undergraduate Studies</em></h5>\n<p><em>Email: ian.adelstein@yale.edu</em></p>\n<h5><br />\n&nbsp;</h5>\n"
      . "<h5>Applied Mathematics Program<br />\n<span>Yale</span><span> </span><span>University</span><br />\n<span>51</span><span> Prospect </span><span>Street</span><br />\n<span>New</span><span> Haven, CT 06511</span><br />\n<span>Tel:(203)-432-1278</span></h5>\n"
      . "<h5><strong>Mailing Address:</strong><br />\nPO Box 208283<br />\nNew Haven, CT 06520-8283 (mailcode: 362)</h5>\n<p>&nbsp;</p>";
    $short = HtmlToLayoutBuilder::footerShortContact([$html]);
    $this->assertSame("<p>51 Prospect Street<br />New Haven, CT 06511</p>\n<p>Phone: (203)-432-1278</p>", $short['text']);
    $this->assertStringContainsString('ian.adelstein@yale.edu', $short['roster']);
  }

  /**
   * WGSS: postal and building addresses, map link, fax, platform lines.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerShortContact
   */
  public function testTwoAddressFooterKeepsTheBuilding(): void {
    $html = "<h2>WGSS</h2><p><strong>Postal Address:</strong><br>\nWomen’s, Gender, &amp; Sexuality Studies<br>\nYale University<br>\nP.O. Box 208319<br>\nNew Haven, CT 06520-8319</p>\n"
      . "<p><strong>Building Address (for UPS, FedEx, DHL, visits):</strong></p>\n<p>Harkness Hall (WLH), Room 315<br>\n100 Wall Street<br>\nNew Haven, CT 06511</p>\n"
      . "<p><a href=\"http://map.yale.edu/map/#building:WLH\" rel=\"nofollow\" target=\"_blank\">See map of WGSS location (Harkness Hall)</a></p>\n"
      . "<p><strong>WGSS Telephone:</strong><br>\n(203) 432-0845<br>\nFAX: (203) 432-8475</p>\n"
      . "<div class=\"footer-logo\"><a class=\"y-icons y-yale y-mark\" href=\"https://www.yale.edu\"><span class=\"element-invisible\">Yale</span></a></div>\n"
      . "<div><a href=\"https://usability.yale.edu/web-accessibility/accessibility-yale\">Accessibility at Yale</a> · <a href=\"https://www.yale.edu/privacy-policy\">Privacy policy</a></div>\n<div>Copyright © 2020 Yale University · All rights reserved</div>";
    $short = HtmlToLayoutBuilder::footerShortContact([$html]);
    $this->assertSame("<p>Harkness Hall (WLH), Room 315<br />100 Wall Street<br />New Haven, CT 06511</p>\n<p>Phone: (203) 432-0845</p>", $short['text']);
    $this->assertSame('', $short['roster']);
  }

  /**
   * Green Chemistry and Forscher: short already, platform lines go.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerShortContact
   */
  public function testShortFooterKeepsItsLines(): void {
    $green = "<p>370 Prospect Street | New Haven, CT 06511 | Phone: 203-436-4944<br>\n<a href=\"mailto:greenchemistry@yale.edu\">greenchemistry@yale.edu</a><br>\n </p>\n\n"
      . "<p>Copyright © 2017 Yale University · All rights reserved · <a href=\"http://www.yale.edu/privacy-policy\" title=\"Yale Privacy policy\">Privacy policy</a></p>";
    $this->assertSame('<p>370 Prospect Street | New Haven, CT 06511 | Phone: 203-436-4944<br /><a href="mailto:greenchemistry@yale.edu">greenchemistry@yale.edu</a></p>', HtmlToLayoutBuilder::footerShortContact([$green])['text']);
    $forscher = '<p>For comments and suggestions, please contact our <a href="mailto:denise.george@yale.edu?subject=Re%3A%20Forscher%20Lab%20Website">site editor</a></p>';
    $this->assertSame($forscher, HtmlToLayoutBuilder::footerShortContact([$forscher])['text']);
    $eall = "<div>\n<div>\n<div><a href=\"https://usability.yale.edu/web-accessibility/accessibility-yale\" rel=\"nofollow\">Accessibility at Yale</a></div>\n</div>\n</div>";
    $this->assertSame('', HtmlToLayoutBuilder::footerShortContact([$eall])['text']);
  }

  /**
   * EEB: two addresses, two phones, a business and a registrar email.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerShortContact
   */
  public function testEebFooterKeepsLocationAndBusinessEmail(): void {
    $texts = [
      "<p>Mail: P.O. Box 208106 New Haven, CT 06520-8106 | (203) 432-3837<br />\r\nLocation: OML, 165 Prospect St.</p>\r\n",
      "<h2>Contact Us</h2><p><strong>Mail:</strong><br />\r\nDepartment of Ecology &amp; Evolutionary Biology<br />\r\nYale University<br />\r\nP. O. Box 208106<br />\r\nNew Haven, CT 06520-8106</p>\r\n"
      . "<p><strong>Location:</strong><br />\r\nSterling Chemistry Lab (SCL)<br />\r\n225 Prospect Street</p>\r\n<p><strong>Phone:</strong> (203) 432-6138</p>\r\n<p><strong>Email:</strong> eebbusiness@yale.edu</p>\r\n"
      . '<p><span style="background-color:initial">For matters requiring DUS and DGS attention, please email&nbsp;</span><a href="mailto:kelly.pyers@yale.edu" style="background-color:initial">eeb.registrar@yale.edu</a></p>',
    ];
    $short = HtmlToLayoutBuilder::footerShortContact($texts);
    $this->assertSame("<p>Sterling Chemistry Lab (SCL)<br />225 Prospect Street</p>\n<p>Phone: (203) 432-3837<br /><a href=\"mailto:eebbusiness@yale.edu\">eebbusiness@yale.edu</a></p>", $short['text']);
  }

  /**
   * Green Chemistry: the intro D7 showed above a menu-linked Views list.
   *
   * Card-landing-banner-intro: /education/high-school's header is a full
   * HTML text area, /outreach-and-policy's plain text, and /education's
   * default display an unfiltered text area. A result summary doesn't come.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::viewHeaderHtml
   */
  public function testViewHeaderBecomesTheListIntro(): void {
    $high_school = "<p>We’ve developed curriculum for high school chemistry, biology, and environmental science classrooms (and beyond!).</p>\n<hr />\n<h2><a href=\"https://greenchemistry.yale.edu/education/high-school/teachers\">For Teachers</a></h2>";
    $this->assertSame($high_school, HtmlToLayoutBuilder::viewHeaderHtml([
      'area_1' => ['id' => 'area_1', 'table' => 'views', 'field' => 'area', 'empty' => 1, 'content' => "$high_school\n", 'format' => 'full_html', 'tokenize' => 0],
      'result' => ['id' => 'result', 'table' => 'views', 'field' => 'result', 'content' => 'Displaying @start - @end of @total'],
    ]));
    $outreach = "The Center for Green Chemistry and Green Engineering engages in policy, communication, & outreach.\n\nIt engages with NGOs\nand governments.";
    $this->assertSame("<p>The Center for Green Chemistry and Green Engineering engages in policy, communication, &amp; outreach.</p>\n<p>It engages with NGOs<br>\nand governments.</p>",
      HtmlToLayoutBuilder::viewHeaderHtml(['area' => ['field' => 'area', 'content' => $outreach, 'format' => 'plain_text']]));
    $this->assertSame('<p>A robust educational program is an essential element of the Center.</p>',
      HtmlToLayoutBuilder::viewHeaderHtml(['area_text_custom' => ['field' => 'area_text_custom', 'content' => "A robust educational program is an essential element of the Center.\n"]]));
    $this->assertSame('', HtmlToLayoutBuilder::viewHeaderHtml(['area' => ['field' => 'area', 'content' => '<p>&nbsp;</p>', 'format' => 'filtered_html']]));
    $this->assertSame('', HtmlToLayoutBuilder::viewHeaderHtml([]));
  }

  /**
   * Green Chemistry: the header image block's visibility on a Views path.
   *
   * Card-landing-banner-intro: D7 shows block 41 ("education | education/*")
   * on /education/high-school and block 36 ("research/* | research") on
   * /research/water, though neither is a node.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::matchPath
   */
  public function testHeaderBlockShowsOnTheViewsPath(): void {
    $this->assertTrue(D7Context::matchPath(['education/high-school'], "education\r\neducation/*", FALSE));
    $this->assertTrue(D7Context::matchPath(['research/water'], "research/*\nresearch", FALSE));
    $this->assertTrue(D7Context::matchPath(['outreach-and-policy'], "outreach-and-policy\noutreach-and-policy/*", FALSE));
    $this->assertFalse(D7Context::matchPath(['outreach-and-policy'], "research/*\nresearch", FALSE));
  }

  /**
   * EALL /galleries: one page, a Gallery per event, newest first.
   *
   * Eall-galleries-one-page (Michael, Nov 2 evening board). D7 dates sort
   * (ties by created, newest first); an item with no date uses its created
   * date; titles are trimmed and escaped for heading_html.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::galleryLandingOrder
   */
  public function testGalleriesNewestFirstUnderTitleAndDate(): void {
    $items = HtmlToLayoutBuilder::galleryLandingOrder([
      ['nid' => 90, 'title' => 'Reform, Revolution and Chinese Modernity Panel', 'date' => '2013-02-26 00:00:00', 'created' => 1361991701],
      ['nid' => 91, 'title' => 'EALL in Action - Language Courses', 'date' => '2013-02-27 00:00:00', 'created' => 1362000426],
      ['nid' => 94, 'title' => 'Waka Workshop Reception', 'date' => '2013-03-04 00:00:00', 'created' => 1362435769],
      ['nid' => 95, 'title' => 'Waka Workshop - Day Two ', 'date' => '2013-03-04 00:00:00', 'created' => 1362437221],
      ['nid' => 96, 'title' => 'EALL in Action - Literature Courses', 'date' => '2013-02-27T00:00:00', 'created' => 1362518554],
      ['nid' => 97, 'title' => 'Q&A night', 'date' => '', 'created' => 1356998400],
    ]);
    $this->assertSame([95, 94, 96, 91, 90, 97], array_column($items, 'nid'));
    $this->assertSame([
      'Waka Workshop - Day Two (March 4, 2013)',
      'Waka Workshop Reception (March 4, 2013)',
      'EALL in Action - Literature Courses (February 27, 2013)',
      'EALL in Action - Language Courses (February 27, 2013)',
      'Reform, Revolution and Chinese Modernity Panel (February 26, 2013)',
      'Q&amp;A night (January 1, 2013)',
    ], array_column($items, 'heading'));
  }

}
