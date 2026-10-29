<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PageBody;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * Page-like D7 types become pages (ask-once-then-rule, Michael 2026-10-27).
 *
 * Fixtures are the field instances of the four types named on the open
 * calls: EEB academics_page, Licensing name_use_page, Andover Newton
 * landing_page and book, plus look-alikes that stay out.
 *
 * @group ys_migrate_spike
 */
class PageLikeTypesTest extends UnitTestCase {

  /**
   * The four named types map to pages, with the right body field.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::pageMap
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::pageLikeBody
   */
  public function testNamedTypesBecomePages(): void {
    $fields = [
      // EEB (yalesite254).
      'academics_page' => ['body' => 'text_with_summary', 'field_taxonomy' => 'entityreference', 'field_file_uploads' => 'file'],
      'eeb_page' => ['body' => 'text_with_summary', 'field_file_uploads' => 'file', 'field_audience' => 'entityreference'],
      // Licensing (yalesite810).
      'name_use_page' => ['body' => 'text_with_summary'],
      // Andover Newton (yalesite960): no body, the blurb holds the text.
      'landing_page' => ['field_landing_page_blurb' => 'text_with_summary', 'field_featured_pages' => 'entityreference'],
      // Yale Environment Review (yalesite769).
      'book' => ['body' => 'text_with_summary'],
      'page' => ['body' => 'text_with_summary', 'field_file_attachments' => 'file'],
    ];
    $types = ['page' => 40, 'academics_page' => 8, 'eeb_page' => 14, 'name_use_page' => 2, 'landing_page' => 7, 'book' => 3];
    $this->assertSame(['academics_page' => 'page', 'eeb_page' => 'page', 'name_use_page' => 'page', 'landing_page' => 'page', 'book' => 'page'],
      TypeMap::pageMap($types, $fields));
    $this->assertSame('body', TypeMap::pageLikeBody('academics_page', $fields['academics_page']));
    $this->assertSame('field_landing_page_blurb', TypeMap::pageLikeBody('landing_page', $fields['landing_page']));
    // Courses still map without field details.
    $this->assertSame(['course' => 'page'], TypeMap::pageMap(['course' => 11]));
  }

  /**
   * Look-alikes that aren't plain pages stay out.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::pageLikeBody
   */
  public function testLookAlikesStayOut(): void {
    $body = ['body' => 'text_with_summary'];
    // Pages already migrate; private, homepage and schedule types are not
    // plain pages (CAS, homepage handling, structured data).
    foreach (['page', 'private_page', 'restricted_page', 'intranet_page', 'home_page', 'video_block_front_page', 'service_schedule_page', 'faq', 'landing'] as $type) {
      $this->assertNull(TypeMap::pageLikeBody($type, $body), $type);
    }
    // More than three fields besides the body: structured content.
    $this->assertNull(TypeMap::pageLikeBody('hub_page', $body + ['field_a' => 'text', 'field_b' => 'image', 'field_c' => 'link_field', 'field_d' => 'list_text']));
    // No body and two long text fields: no clear main text.
    $this->assertNull(TypeMap::pageLikeBody('two_column_basic_page', ['field_left' => 'text_long', 'field_right' => 'text_long']));
    // No long text at all.
    $this->assertNull(TypeMap::pageLikeBody('map_page', ['field_map' => 'geofield']));
  }

  /**
   * The body comes from the stored field only for a known type.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PageBody::field
   */
  public function testPageBodyField(): void {
    $stored = ['landing_page' => 'field_landing_page_blurb', 'odd_page' => 'body; DROP TABLE node'];
    $this->assertSame('field_landing_page_blurb', PageBody::field('landing_page', $stored));
    $this->assertNull(PageBody::field('page', $stored));
    $this->assertNull(PageBody::field('odd_page', $stored));
  }

  /**
   * Andover Newton's featured pages read as a list of links.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::listLine
   */
  public function testFeaturedPagesList(): void {
    $this->assertSame('<p><strong>Featured Pages:</strong></p><ul><li><a href="/about/history">History</a></li><li>Faculty &amp; Staff</li></ul>',
      ExtraFields::listLine('Featured Pages', ['<a href="/about/history">History</a>', 'Faculty &amp; Staff']));
    $this->assertSame('<ul><li>One</li><li>Two</li></ul>', ExtraFields::listLine('', ['One', 'Two']));
  }

}
