<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\LinkOut;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * FAQ, news-like, feed copy and page-like D7 types (rulings 2026-12-18).
 *
 * Fixtures are the type names the unmigrated-content audit counted on the
 * moving sites, and light.yale.edu's static_page and narrative fields.
 *
 * @group ys_migrate_spike
 */
class UnmappedFaqNewsPageTypesTest extends UnitTestCase {

  /**
   * Each audit type lands in its own rule.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testAuditTypesLandInTheirRule(): void {
    $expected = [
      'faq' => ['faq', 'faqs', 'faq_2026', 'budget_faq', 'october_27_financial_update_faqs'],
      'feed' => ['yalenews_all_feed', 'emergency_feed', 'instagram_feed', 'instagram_url'],
      'news' => ['elti_news', 'past_presidential_speeches', 'overstory_article', 'alumni_magazine_articles', 'reporting_updates', 'newsletter',
        'thinking_lab_news', 'explainers', 'mailchimp_article', 'updates_and_trainings_post', 'update', 'news_list', 'highlights', 'blog_article',
        'testimonies', 'jie_blog', 'alumni_blog', 'media_commentary', 'print_post', 'insights', 'project_update', 'student_article', 'mail_digest',
        'interviews', 'field_notes', 'announcement',
      ],
      'page' => ['static_page', 'narrative', 'legacy', 'guide', 'restricted_page', 'intranet_page', 'private_page', 'overview_', 'module_overviews',
        'learn_more_overview', 'get_help_overview', 'landing_page', 'faculty_staff_and_families_overv', 'policies', 'help_a_friend_overview',
      ],
    ];
    foreach ($expected as $rule => $names) {
      foreach ($names as $type) {
        $this->assertSame($rule, TypeMap::recoveryRule($type), $type);
      }
    }
  }

  /**
   * Look-alikes from other kinds of content stay out of these rules.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testLookAlikesStayOut(): void {
    foreach (['pub_article', 'rotating_header_image_other_page', 'home_page', 'front_page', 'service_schedule_page', 'video_block_front_page',
      'family_event', 'policy', 'user_guides', 'guidance_and_policies_list', 'book', 'feature_carousel',
    ] as $type) {
      $this->assertNotContains(TypeMap::recoveryRule($type), ['faq', 'feed', 'news', 'page'], $type);
    }
    // People come first: a people name with a news word is still people.
    $this->assertSame('people', TypeMap::recoveryRule('student_spotlight'));
  }

  /**
   * The page-like rule has no three-extra-fields cap; the body field is found.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryBody
   */
  public function testPageBodyWithManyFields(): void {
    // Light.yale.edu (yalesite344): 13 fields, three long text ones.
    $static = [
      'field_body' => 'text_long',
      'field_top_image' => 'imagefield_crop',
      'field_resource_teaser' => 'text_long',
      'field_sidebar_title' => 'text',
      'field_sidebar_content' => 'text_long',
      'field_tags' => 'taxonomy_term_reference',
    ];
    $this->assertNull(TypeMap::pageLikeBody('static_page', $static));
    $this->assertSame('page', TypeMap::recoveryRule('static_page', $static));
    $this->assertSame('field_body', TypeMap::recoveryBody($static));
    $narrative = ['field_short_teaser' => 'text_long', 'field_nar_body' => 'text_long'];
    $this->assertSame('field_nar_body', TypeMap::recoveryBody($narrative));
    $this->assertSame('body', TypeMap::recoveryBody(['body' => 'text_with_summary', 'field_x' => 'text_long']));
    $one_long = ['field_text' => 'text_long', 'field_link' => 'link_field'];
    $this->assertSame('field_text', TypeMap::recoveryBody($one_long));
    $this->assertNull(TypeMap::recoveryBody(['field_a' => 'text_long', 'field_b' => 'text_long']));
  }

  /**
   * A news or feed type's link field.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::linkField
   */
  public function testLinkField(): void {
    $one = ['body' => 'text_with_summary', 'field_news_link' => 'link_field'];
    $this->assertSame('field_news_link', TypeMap::linkField($one));
    $two = ['field_related' => 'link_field', 'field_original_url' => 'link_field'];
    $this->assertSame('field_original_url', TypeMap::linkField($two));
    $this->assertNull(TypeMap::linkField(['body' => 'text_with_summary']));
  }

  /**
   * Feed copies always link out; news items only when they are just a link.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\LinkOut::url
   */
  public function testLinkOut(): void {
    $url = 'https://news.yale.edu/2026/01/02/story';
    $this->assertSame($url, LinkOut::url($url, '<p>A whole story of its own.</p>', TRUE));
    $this->assertSame($url, LinkOut::url($url, ''));
    $this->assertSame($url, LinkOut::url($url, '<p><a href="' . $url . '">Read the story</a></p>'));
    $this->assertSame($url, LinkOut::url($url, "<p>$url&nbsp;</p>"));
    $this->assertNull(LinkOut::url($url, '<p>The lab won an award. <a href="' . $url . '">More</a></p>'));
    // No usable URL: nothing.
    $this->assertNull(LinkOut::url('', '', TRUE));
    $this->assertNull(LinkOut::url('node/12', '', TRUE));
  }

  /**
   * The FAQ category field, and the groups on the FAQ page.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::faqCategoryField
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::faqGroups
   */
  public function testFaqGroups(): void {
    $tags = ['body' => 'text_with_summary', 'field_tags' => 'taxonomy_term_reference'];
    $this->assertSame('field_faq_category', TypeMap::faqCategoryField($tags + ['field_faq_category' => 'list_text']));
    $this->assertSame('field_tags', TypeMap::faqCategoryField($tags));
    $this->assertNull(TypeMap::faqCategoryField(['body' => 'text_with_summary']));
    // No category, or one: one Accordion with no heading.
    $this->assertSame([['', [0, 1, 2]]], D7Context::faqGroups(['', '', '']));
    $this->assertSame([['', [0, 1]]], D7Context::faqGroups(['Housing', 'Housing']));
    // Several: uncategorized first, then A to Z, D7's order inside a group.
    $categories = ['Housing', 'Admissions', 'Housing', '', 'Admissions'];
    $this->assertSame([['', [3]], ['Admissions', [1, 4]], ['Housing', [0, 2]]], D7Context::faqGroups($categories));
    $this->assertSame([], D7Context::faqGroups([]));
  }

}
