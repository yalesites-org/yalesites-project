<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\source\SpikeMenuLink;

/**
 * Fellowships family homepage (Michael, chat 2026-12-15, funding.yale.edu).
 *
 * @group ys_migrate_spike
 */
class FellowshipsHomeTest extends UnitTestCase {

  /**
   * A scholar slide is a Grand Hero: title heading, alt sentence, its link.
   */
  public function testScholarSlideIsGrandHero(): void {
    $slide = D7Context::homeSlide('Two Yale seniors named Marshall Scholars ', 'Yale seniors Isabel Rancu and Karinne Tennenbaum will receive support for graduate study in London. <a href="https://news.yale.edu/2025/12/08/two-yale-seniors-named-marshall-scholars">Learn more</a>');
    $this->assertSame('Two Yale seniors named Marshall Scholars', $slide['title']);
    $this->assertSame('https://news.yale.edu/2025/12/08/two-yale-seniors-named-marshall-scholars', $slide['link']);
    $this->assertStringNotContainsString('<a', $slide['caption']);
    $plan = HtmlToLayoutBuilder::slideBlock($slide, 1170, 400);
    $this->assertSame('grand_hero', $plan['type'], 'A "Learn more" link does not make it an Action Banner');
    $this->assertSame('Two Yale seniors named Marshall Scholars', $plan['heading']);
    $this->assertSame('Learn more', $plan['link_text']);
  }

  /**
   * A photo credit in the alt text is not a caption (light.yale.edu).
   */
  public function testPhotoCreditIsNotText(): void {
    $slide = D7Context::homeSlide(' ', "Photo by Dustin Nguyen ('20)");
    $this->assertSame('', $slide['caption']);
    $this->assertSame('image_banner', HtmlToLayoutBuilder::slideBlock($slide, 1170, 400)['type']);
  }

  /**
   * A relative slide link gets its leading slash (studyabroad.yale.edu).
   */
  public function testRelativeSlideLink(): void {
    $slide = D7Context::homeSlide("Make sure you don't miss a deadline!", 'Check the deadlines to study abroad! <a href="get-started/dates-deadlines">Learn more</a>');
    $this->assertSame('/get-started/dates-deadlines', $slide['link']);
    $this->assertSame('Check the deadlines to study abroad!', $slide['caption']);
  }

  /**
   * Mission in a gray band with D7's button, three columns, live-shown cards.
   */
  public function testPanelPlan(): void {
    $panels = [
      'mission' => ['title' => '<p>Do something <strong>amazing.</strong></p>', 'body' => '<p>Yale and outside funding options can help.</p>'],
      'columns' => [
        ['title' => 'What are Fellowships?', 'subtitle' => 'Fellowships FAQ', 'text' => 'The team is happy to help.', 'link' => 'https://funding.yale.edu/about-fellowships/fellowships-funding-faq'],
        ['title' => 'Applying', 'subtitle' => 'Exploring options', 'text' => 'Before you begin.', 'link' => '/planning'],
        ['title' => 'Advising', 'subtitle' => 'Advisers are available', 'text' => 'Book a meeting.', 'link' => '/contact/make-appointment'],
      ],
      'cards' => [
        ['nid' => 1276, 'title' => 'Calendar &amp; Upcoming Workshops', 'teaser' => "See what we're up to!", 'fid' => '8268', 'alias' => '/calendar-upcoming-workshops-info-sessions'],
        ['nid' => 1256, 'title' => 'Fellowships in the News', 'teaser' => 'Read about other Yalies.', 'fid' => '7816', 'alias' => '/fellowships-news'],
      ],
    ];
    $live = ['button' => ['href' => '/node/501', 'title' => 'Search Fellowships'], 'cards' => 2];
    $parts = HtmlToLayoutBuilder::homePanelPlan($panels, $live);
    $this->assertSame(['band', 'columns', 'cards'], array_column($parts, 'type'));
    $this->assertSame('two', $parts[0]['theme'], 'Section Theme two is Gray 100');
    $this->assertStringContainsString('<h2>Do something amazing.</h2>', $parts[0]['parts'][0]['html']);
    $this->assertSame(['type' => 'button', 'href' => '/node/501', 'title' => 'Search Fellowships'], $parts[0]['parts'][1]);
    $this->assertCount(3, $parts[1]['cells']);
    $this->assertStringContainsString('href="/about-fellowships/fellowships-funding-faq"', $parts[1]['cells'][0][0]['html']);
    $this->assertSame('Calendar & Upcoming Workshops', $parts[2]['cards'][0]['heading']);
    $this->assertSame('/fellowships-news', $parts[2]['cards'][1]['href']);

    // The theme's button is found anywhere on the live page.
    $live = D7Context::homeLive('<p>x</p><a href="/node/501">  <span class="btn btn-primary btn-normal mr">Search Fellowships <i class="icon"></i></span></a>');
    $this->assertSame(['href' => '/node/501', 'title' => 'Search Fellowships'], $live['button']);

    // studyabroad's theme shows no path boxes.
    $none = HtmlToLayoutBuilder::homePanelPlan($panels, ['button' => NULL, 'cards' => 0]);
    $this->assertSame(['band', 'columns'], array_column($none, 'type'));
  }

  /**
   * Hub note: the D7 map behind the mission is a spotlight image, right side.
   */
  public function testMissionMapSpotlight(): void {
    $panels = ['mission' => ['title' => 'Do something amazing.', 'body' => '<p>Funding.</p>'], 'columns' => [], 'cards' => []];
    $parts = HtmlToLayoutBuilder::homePanelPlan($panels, ['button' => ['href' => '/node/501', 'title' => 'Search Fellowships'], 'cards' => 0, 'mission_media' => '42']);
    $spot = $parts[0]['parts'][0];
    $this->assertSame('two', $parts[0]['theme']);
    $this->assertCount(1, $parts[0]['parts'], 'The button is the spotlight link, not a block of its own');
    $this->assertSame(['spotlight', 'right', 'Do something amazing.', '42'], [$spot['type'], $spot['position'], $spot['heading'], $spot['media_id']]);
    $this->assertSame([['href' => '/node/501', 'title' => 'Search Fellowships']], $spot['links']);
  }

  /**
   * A strip faded to white is cropped to its picture.
   */
  public function testInkBox(): void {
    $img = imagecreatetruecolor(400, 60);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    imagefilledrectangle($img, 20, 10, 119, 49, imagecolorallocate($img, 200, 60, 40));
    [$x, $y, $w, $h] = HtmlToLayoutBuilder::inkBox($img);
    $this->assertSame([20, 10], [$x, $y]);
    $this->assertEqualsWithDelta(100, $w, 2);
    $this->assertEqualsWithDelta(40, $h, 2);
    $blank = imagecreatetruecolor(50, 50);
    imagefill($blank, 0, 0, imagecolorallocate($blank, 255, 255, 255));
    $this->assertNull(HtmlToLayoutBuilder::inkBox($blank));
    // A half-transparent picture (D7's faded map) still counts.
    $faded = imagecreatetruecolor(200, 40);
    imagealphablending($faded, FALSE);
    imagefill($faded, 0, 0, imagecolorallocatealpha($faded, 0, 0, 0, 127));
    imagefilledrectangle($faded, 10, 4, 59, 34, imagecolorallocatealpha($faded, 160, 27, 16, 101));
    $this->assertSame([10, 4], array_slice(HtmlToLayoutBuilder::inkBox($faded), 0, 2));
  }

  /**
   * Hub note "where is the site menu?": D7's main links source wins.
   */
  public function testMainMenuSource(): void {
    $this->assertSame(['menu-study-abroad-main'], SpikeMenuLink::mainMenuSource(['main-menu'], 'menu-study-abroad-main'));
    $this->assertSame(['main-menu'], SpikeMenuLink::mainMenuSource(['main-menu'], 'main-menu'));
    $this->assertSame(['main-menu'], SpikeMenuLink::mainMenuSource(['main-menu'], ''));
  }

}
