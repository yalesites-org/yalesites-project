<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * Catalog records become pages plus a list (ruling 2026-12-18).
 *
 * Fixtures are the type names the unmigrated-content audit counted as
 * catalog records on the moving sites, and look-alikes from other kinds.
 *
 * @group ys_migrate_spike
 */
class UnmappedCatalogTypesTest extends UnitTestCase {

  /**
   * The audit's catalog types fall to the catalog rule.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testAuditCatalogTypes(): void {
    foreach (['service_schedule_page', 'organization', 'projects', 'content_item', 'fore_project_listing', 'fbo_sdg_projects', 'product',
      'contractor_and_consultant_resour', 'light_program', 'contact_info', 'tour_stop', 'student_working_groups', 'biology_division',
      'leed_building', 'st_category', 'project', 'object', 'u_s_archive', 'programs', 'faculty_interest_groups', 'employment_opportunity',
    ] as $type) {
      $this->assertSame('catalog', TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * Other kinds never become catalog pages.
   *
   * Publications are Resources (yalesites-org/d7-migration#42) and media
   * items have their own rule (yalesites-org/d7-migration#44); fragments, data collections, timelines, forums and
   * system types are ruled out.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testOtherKindsAreNotCatalog(): void {
    foreach (['biblio', 'publication', 'book', 'books', 'elti_resource', 'file_upload', 'research_item'] as $type) {
      $this->assertSame('resource', TypeMap::recoveryRule($type), $type);
    }
    // Media items have their own rule (yalesites-org/d7-migration#44).
    foreach (['multimedia' => 'video', 'video' => 'video', 'podcast' => 'podcast', 'image_upload' => 'photo'] as $type => $rule) {
      $this->assertSame($rule, TypeMap::recoveryRule($type), $type);
    }
    foreach (['feature_carousel', 'yale_rotating_feature', 'home_page_slideshow',
      'panel', 'links', 'ogc_records_retention', 'paper_record', 'school_or_department_affiliation', 'civil_rights_timeline', 'timeline',
      'course_schedule', 'api', 'lca_', 'reporting_issues', 'forum', 'poll', 'redirect_node', 'web_form', 'data_importer', 'bulk_enabler',
      'book_author', 'honorary_degrees',
    ] as $type) {
      $this->assertNull(TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * Each type lands in one rule: the earlier rules win over the fallback.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRules
   */
  public function testPrecedence(): void {
    $types = [
      'fellow' => 2057,
      'faq' => 30,
      'yalenews_all_feed' => 268,
      'elti_news' => 207,
      'static_page' => 134,
      'organization' => 135,
      'course' => 11,
      'video' => 20,
    ];
    // Courses are pages by the courses rule before recovery: untouched.
    $taken = array_keys(TypeMap::pageMap($types));
    $this->assertSame(['course'], $taken);
    $this->assertSame([
      'fellow' => 'people',
      'faq' => 'faq',
      'yalenews_all_feed' => 'feed',
      'elti_news' => 'news',
      'static_page' => 'page',
      'organization' => 'catalog',
      'video' => 'video',
    ], TypeMap::recoveryRules($types, [], $taken));
  }


  /**
   * A menu link to a catalog list with no collection page is listed.
   *
   * Dave's review (yalesites-org/d7-migration#51): both catalog paths that
   * make no collection page (no item came over; none published and no page
   * at the old address) leave the link at its D7 path, with the owner-log
   * note a Views page with no YaleSites list kind gets ("left as is").
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::catalogLinksLeftNotes
   */
  public function testCatalogLinkWithNoCollectionIsListed(): void {
    // No item of the type came over (the !$cnew path).
    $none = D7Context::catalogLinksLeftNotes([['label' => 'Projects', 'path' => 'projects', 'view' => 'projects']]);
    $this->assertSame(['Menu link "Projects" points at the D7 Views page /projects (projects), which has no YaleSites list kind: left as is.'], $none);
    // Items came over, none published, no page at the old address.
    $unpublished = D7Context::catalogLinksLeftNotes([
      ['label' => 'Schedules', 'path' => '/services/schedules', 'view' => 'service_schedule'],
      ['label' => 'All schedules', 'path' => 'schedules', 'view' => ''],
    ]);
    $this->assertCount(2, $unpublished);
    $this->assertSame('Menu link "Schedules" points at the D7 Views page /services/schedules (service_schedule), which has no YaleSites list kind: left as is.', $unpublished[0]);
    $this->assertSame('Menu link "All schedules" points at the D7 Views page /schedules, which has no YaleSites list kind: left as is.', $unpublished[1]);
    // The owner log reads it as a to-do (poc/handoff.py NOTE_RULES).
    $this->assertMatchesRegularExpression('/^Menu link "(.+)" points at the D7 Views page (\S+) .*left as is/', $none[0]);
    $this->assertSame([], D7Context::catalogLinksLeftNotes([]));
  }

}
