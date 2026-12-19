<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonNode;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * People-like D7 types become Profiles (people records ruling, 2026-12-18).
 *
 * Fixtures are the type names the unmigrated-content audit counted as people
 * records on the moving sites, and light.yale.edu's fellow fields.
 *
 * @group ys_migrate_spike
 */
class UnmappedPeopleTypesTest extends UnitTestCase {

  /**
   * Every people type the audit counted is caught by the people rule.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testAuditPeopleTypesArePeople(): void {
    foreach (['fellow', 'st_signers', 'speaker', 'ogc_people1', 'poet', 'alumni_ambassador', 'student_employee', 'author_list', 'translators',
      'fellow_profiles', 'guest_teachers', 'mlk_past_commemoration_speakers', 'executive_committee', 'student_spotlight', 'person_faculty',
      'campaign_co_chairs', 'person_student', 'nh_partner', 'personnel', 'person_staff', 'people_list', 'alumni_spotlights', 'speakerbios',
      'peer_wellness_champion', 'former_woodbridge_fellows', '2015_2016_woodbridge_fellows'] as $type) {
      $this->assertSame('people', TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * Look-alikes stay out.
   *
   * Series, fellowships, fellows' publications, book authors (folded into
   * publications) and honorary degrees.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testLookAlikesAreNotPeople(): void {
    foreach (['speaker_series', 'fellowship', 'fellows_publication', 'book_author', 'honorary_degrees', 'faculty_video', 'faculty_interest_groups',
      'student_projects', 'alumni_magazine_articles', 'alumni_blog', 'student_article', 'peer_resources'] as $type) {
      $this->assertNotSame('people', TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * Types an earlier rule took are not offered again.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRules
   */
  public function testTakenTypesAreSkipped(): void {
    $types = ['fellow' => 2057, 'speaker' => 201, 'staff' => 12, 'page' => 30];
    $this->assertSame(['fellow' => 'people'], TypeMap::recoveryRules($types, [], ['speaker', 'staff', 'page']));
  }

  /**
   * The Affiliation is the D7 type's name.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::affiliationName
   */
  public function testAffiliationName(): void {
    $this->assertSame('Koerner Fellow', TypeMap::affiliationName('fellow', 'Koerner Fellow'));
    $this->assertSame('Speaker', TypeMap::affiliationName('speaker', '[Speaker]'));
    $this->assertSame('St signers', TypeMap::affiliationName('st_signers', ''));
  }

  /**
   * Light.yale.edu's fellows: D7 name fields and the imagefield_crop photo.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonNode::fromFields
   */
  public function testFellowFieldPicks(): void {
    $picks = PersonNode::fromFields([
      'field_fellow_award_details' => 'field_collection',
      'field_fellow_first_name' => 'text',
      'field_fellow_last_name' => 'text',
      'field_fellow_middle_name' => 'text',
      'field_fellow_prefix' => 'list_text',
      'field_fellow_profile_image' => 'imagefield_crop',
      'field_sac_email' => 'email',
      'field_quote_text' => 'text_long',
    ]);
    $this->assertSame('field_fellow_first_name', $picks['first']);
    $this->assertSame('field_fellow_last_name', $picks['last']);
    $this->assertSame('field_fellow_profile_image', $picks['photo']);
    $this->assertSame('field_sac_email', $picks['email']);
    $this->assertNull($picks['position']);
  }

  /**
   * A D7 list of a mapped people type is a Profiles View of its Affiliation.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::affiliationFilter
   */
  public function testListPageAffiliationFilter(): void {
    $terms = ['Fellow' => 7, 'Speaker' => 9];
    $tids = static fn(array $names) => array_values(array_intersect_key($terms, array_flip($names)));
    $own = ['fellow' => 'Fellow', 'speaker' => 'Speaker'];
    $this->assertSame('7', D7Context::affiliationFilter(['fellow'], $own, $tids));
    $this->assertSame('7,9', D7Context::affiliationFilter(['speaker', 'fellow'], $own, $tids));
    // A list that also shows another type, or no type filter, is not one.
    $this->assertSame('', D7Context::affiliationFilter(['fellow', 'news'], $own, $tids));
    $this->assertSame('', D7Context::affiliationFilter([], $own, $tids));
  }

}
