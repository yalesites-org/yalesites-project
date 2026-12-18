<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * yale.edu homepage rules (Michael, chat 2026-12-14): custom-site rules.
 *
 * @group ys_migrate_spike
 */
class YaleEduHomepageTest extends UnitTestCase {

  /**
   * The homepage feature yale.edu's homepage node picks is its slide.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::homepageSlides
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::referencedFeatures
   */
  public function testFeatureRefsFeedTheHomepageSlides(): void {
    $refs = array_column(D7Context::FEATURE_REFS, 'type', 'ref');
    $this->assertSame('home_page_feature', $refs['field_main_content']);
    // homepageSlides() asks for the picked features before any slideshow.
    $src = file_get_contents(dirname(__DIR__, 3) . '/src/Plugin/migrate/process/spike/D7Context.php');
    $body = substr($src, strpos($src, 'public static function homepageSlides('));
    $this->assertNotFalse(strpos($body, 'self::referencedFeatures($nid)'));
    $this->assertLessThan(strpos($body, 'self::slideshowFor('), strpos($body, 'self::referencedFeatures($nid)'));
  }

  /**
   * The Yale News section: posts that link out, lead story kept on top.
   *
   * The builder runs inside a migration, so this reads its source.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::newsStories
   */
  public function testNewsSectionRule(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/src/Plugin/migrate/process/spike/HtmlToLayoutBuilder.php');
    $body = substr($src, strpos($src, 'private function newsSectionParts('), 6000);
    // Posts in the "Yale News" category, each linking to its story.
    $this->assertStringContainsString("\$this->term('post_category', 'Yale News')", $body);
    $this->assertStringContainsString("'field_external_source' => ['uri' => \$story['url']]", $body);
    // Ties on the date sort newest node first: the lead story is made last.
    $this->assertStringContainsString('foreach (array_reverse($stories) as $story)', $body);
    // Right column: the rest of the stories, skipping the lead.
    $this->assertStringContainsString("'offset' => 1", $body);
    // The right column is the condensed post block (a 50/50 column doesn't
    // take the list), and it passes the offset into its View params.
    $this->assertStringContainsString("'slot' => 'condensed'", $body);
    $this->assertStringContainsString("json_encode(['offset' => (int) \$part['offset']] + json_decode(\$slot_params, TRUE))", $src);
    $this->assertTrue(method_exists(D7Context::class, 'newsStories'));
    $this->assertTrue(method_exists(D7Context::class, 'referencedSections'));
  }

  /**
   * The photo callout is a Content Spotlight: photo right, label as overline.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::imageCallout
   */
  public function testImageCalloutIsASpotlight(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/src/Plugin/migrate/process/spike/HtmlToLayoutBuilder.php');
    $body = substr($src, strpos($src, 'private function imageCalloutPart('), 2000);
    $this->assertStringContainsString("'type' => 'spotlight'", $body);
    $this->assertStringContainsString("'position' => 'right'", $body);
    $this->assertStringContainsString("'overline' => \$c['label']", $body);
    // Own-site links lose the host; outside links don't.
    $this->assertSame('/about-yale/x', preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', 'https://www.yale.edu/about-yale/x'));
    $this->assertSame('https://news.yale.edu/a', preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', 'https://news.yale.edu/a'));
    // The spotlight case writes the overline.
    $this->assertStringContainsString("\$fields['field_overline'] = \$part['overline'];", $src);
    $this->assertTrue(method_exists(D7Context::class, 'imageCallout'));
  }

  /**
   * The grid's 9 tiles: the newest of each topic, topics taking turns.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::roundRobin
   */
  public function testGridTilesTakeTurnsByTopic(): void {
    // Newest first, as exploreTiles() reads them: Discoveries dominates.
    $rows = [];
    foreach (['D1' => 'Discoveries', 'D2' => 'Discoveries', 'C1' => 'Collections', 'D3' => 'Discoveries', 'P1' => 'Places', 'P2' => 'Places', 'A1' => 'Academics'] as $title => $topic) {
      $rows[] = ['title' => $title, 'topic' => $topic];
    }
    $this->assertSame(['D1', 'C1', 'P1', 'A1', 'D2', 'P2'], array_column(D7Context::roundRobin($rows, 6), 'title'));
    $this->assertSame(['D1', 'C1', 'P1'], array_column(D7Context::roundRobin($rows, 3), 'title'));
    // Fewer rows than asked: all of them.
    $this->assertCount(7, D7Context::roundRobin($rows, 9));
    $this->assertSame([], D7Context::roundRobin([], 9));
  }

  /**
   * The "Yale students set out to sea" feature becomes a Grand Hero.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::slideBlock
   */
  public function testFeatureIsAGrandHero(): void {
    $plan = HtmlToLayoutBuilder::slideBlock([
      'title' => 'Yale students set out to sea',
      'caption' => '<p>As part of a course on the biology of sharks, this group of undergraduates recently ventured into the waters off Rhode Island in search of the enigmatic creatures, discovering that scientific fieldwork requires patience, persistence, and a little bit of luck.&nbsp;</p>',
      'link' => 'https://news.yale.edu/2026/11/30/yale-course-offers-insights-mystery-sharks-and-slow-steady-pursuit-science',
      'link_text' => 'GO FOR A DEEP DIVE',
    ], 1379, 800);
    $this->assertSame('grand_hero', $plan['type']);
    $this->assertSame('Yale students set out to sea', $plan['heading']);
    $this->assertStringStartsWith('As part of a course on the biology of sharks', $plan['text']);
    $this->assertSame('GO FOR A DEEP DIVE', $plan['link_text']);
  }

}
