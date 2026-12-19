<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Core\Database\Database;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\DocumentUsed;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;
use Symfony\Component\Yaml\Yaml;

/**
 * Michael's answers on the approvals board (2026-12-19).
 *
 * Follow-ups to the unmigrated-content audit rulings
 * (yalesites-org/d7-migration#40 to #45): hidden fellows, list pages the
 * main menu doesn't link to, FAQ links on audience pages, Bibliography
 * publication types, labeled sections, the old publications type, sidebar
 * link fields, resource sidebar boxes and form uploads.
 *
 * @group ys_migrate_spike
 */
class ApprovalsBoardTest extends UnitTestCase {

  /**
   * Hidden fellows come over unpublished, by the site's override.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::unpublishedTypes
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::unpublishedNote
   */
  public function testHiddenTypesComeOverUnpublished(): void {
    $override = ['unpublish_types' => ['fellow' => 'fellow records with emails and award details', 'gone' => 'not on this site']];
    $this->assertSame(['fellow' => 'fellow records with emails and award details'], TypeMap::unpublishedTypes(['fellow' => 2057, 'page' => 98], $override));
    $this->assertSame([], TypeMap::unpublishedTypes(['fellow' => 2057], []));
    // Not left out: the type still goes through the recovery rules.
    $this->assertSame([], TypeMap::leftOut(['fellow' => 2057], $override));
    $this->assertSame('people', TypeMap::recoveryRule('fellow'));
    $this->assertSame('Hidden from the public on D7, migrated unpublished: 2057 "fellow" item(s), fellow records with emails and award details (approvals board, 2026-12-19).',
      TypeMap::unpublishedNote('fellow', 2057, 'fellow records with emails and award details'));
  }

  /**
   * Old list pages are built even when the main menu doesn't link them.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::offMenuListPages
   */
  public function testOffMenuListPages(): void {
    $pages = [
      'fellow' => ['admin/view/fellows' => ['title' => 'Fellows', 'view' => 'fellows-page']],
      'speaker' => ['speakers' => ['title' => 'Speakers', 'view' => 'speakers-page']],
      'video' => ['videos' => ['title' => 'Videos', 'view' => 'videos-page_1'], 'news' => ['title' => 'Taken', 'view' => 'v-p']],
      'podcast' => ['podcasts' => ['title' => '', 'view' => 'pods-page']],
      'biblio' => ['publications' => ['title' => 'Publications', 'view' => 'pubs-page']],
      'image_upload' => ['photos' => ['title' => 'Photos', 'view' => 'photos-page']],
    ];
    $displays = static function (array $types) use ($pages): array {
      $out = [];
      foreach ($types as $t) {
        $out += $pages[$t] ?? [];
      }
      return $out;
    };
    $lists = D7Context::offMenuListPages([
      'profiles' => ['fellow', 'speaker'],
      'video' => ['video'],
      'podcast' => ['podcast'],
      'resources' => ['biblio'],
      'photo' => ['image_upload'],
    ], $displays, static fn(string $p): bool => $p === 'news');
    $this->assertSame(['speakers', 'videos', 'podcasts', 'publications'], array_keys($lists));
    $this->assertSame(['kind' => 'profiles', 'title' => 'Speakers', 'view' => 'speakers-page'], $lists['speakers']);
    $this->assertSame('video', $lists['videos']['kind']);
    $this->assertSame('podcast', $lists['podcasts']['kind']);
    $this->assertSame('resources', $lists['publications']['kind']);
    // Admin lists (light.yale.edu's fellows), a path something already
    // answers, and photo items get nothing.
    $this->assertArrayNotHasKey('admin/view/fellows', $lists);
    $this->assertArrayNotHasKey('news', $lists);
    $this->assertArrayNotHasKey('photos', $lists);
  }

  /**
   * Each off-menu list page gets the right block and View params.
   *
   * Dave's review of yalesites-org/d7-migration#63: the profiles,
   * video/podcast and resources branches, and view vs resource_view.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::offMenuListBlock
   */
  public function testOffMenuListBlock(): void {
    // People: a Profiles View of the affiliation terms, sorted, in a view
    // block, shaped like the D7 display (a full pager of 25 here).
    $shape = D7Context::shapeFromOptions(['style_plugin' => 'list', 'pager' => ['type' => 'full', 'options' => ['items_per_page' => '25']], 'fields' => ['title' => []]]);
    $b = D7Context::offMenuListBlock('profiles', 'Speakers', ['tids' => ['12', '3'], 'shape' => $shape]);
    $this->assertSame('view', $b['bundle']);
    $p = json_decode($b['params'], TRUE);
    $this->assertSame(['profile'], $p['filters']['types']);
    $this->assertSame([3, 12], $p['filters']['terms_include']);
    $this->assertSame('pager', $p['display']);
    $this->assertSame(25, $p['limit']);
    $this->assertSame(['type' => 'view', 'info' => 'Speakers', 'reusable' => FALSE, 'field_view_params' => ['params' => $b['params']]], $b['values']);
    // Without a readable D7 shape the plain Profiles View stays.
    $this->assertSame(HtmlToLayoutBuilder::viewParams('profiles', '3,12'), D7Context::offMenuListBlock('profiles', 'Speakers', ['tids' => [12, 3], 'shape' => NULL])['params']);

    // Videos and podcasts: a Pages View of that page Category, paged at 20+.
    foreach (['video' => '41', 'podcast' => '42'] as $kind => $tid) {
      $b = D7Context::offMenuListBlock($kind, 'Media', ['media_tid' => $tid, 'count' => 25]);
      $this->assertSame('view', $b['bundle']);
      $this->assertSame(HtmlToLayoutBuilder::mediaListParams($tid, 25), $b['params']);
      $p = json_decode($b['params'], TRUE);
      $this->assertSame(['page'], $p['filters']['types']);
      $this->assertSame([(int) $tid], $p['filters']['terms_include']);
      $this->assertSame('pager', $p['display']);
      $this->assertArrayHasKey('field_view_params', $b['values']);
    }
    // No page Category for it: nothing to list, so no page.
    $this->assertSame('', D7Context::offMenuListBlock('video', 'Videos', ['media_tid' => NULL, 'count' => 5])['params']);

    // Publications: a Resource View with Year and Category filters, in a
    // resource_view block, showing what D7 showed per item.
    $opts = ['pager' => ['type' => 'full'], 'fields' => ['title' => [], 'field_cover' => ['type' => 'image'], 'field_authors' => []]];
    $b = D7Context::offMenuListBlock('resources', 'Publications', ['options' => $opts, 'per_page' => 10]);
    $this->assertSame('resource_view', $b['bundle']);
    $p = json_decode($b['params'], TRUE);
    $this->assertSame(['resource'], $p['filters']['types']);
    $this->assertSame('portrait_grid', $p['view_mode']);
    $this->assertSame(['show_thumbnail' => 'show_thumbnail', 'show_authors' => 'show_authors'], $p['field_options']);
    $this->assertSame('pager', $p['display']);
    $this->assertSame(10, $p['limit']);
    $this->assertSame('field_publish_date:DESC', $p['sort_by']);
    $this->assertSame('show_year_filter', $p['exposed_filter_options']['show_year_filter']);
    $this->assertSame('show_category_filter', $p['exposed_filter_options']['show_category_filter']);
    $this->assertSame(['type' => 'resource_view', 'info' => 'Publications', 'reusable' => FALSE, 'field_view_resource_params' => ['params' => $b['params']]], $b['values']);
    // No pager on D7: the first page's items only, condensed.
    $p = json_decode(D7Context::offMenuListBlock('resources', 'Papers', ['options' => [], 'per_page' => 10])['params'], TRUE);
    $this->assertSame(['limit', 'condensed'], [$p['display'], $p['view_mode']]);
  }

  /**
   * A tiny in-memory D7 for the FAQ blocks and form uploads.
   */
  private function d7(array $sql): void {
    if (!extension_loaded('pdo_sqlite')) {
      $this->markTestSkipped('pdo_sqlite is not available.');
    }
    Database::addConnectionInfo('d7_spike', 'default', [
      'driver' => 'sqlite',
      'database' => ':memory:',
      'prefix' => '',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
      'autoload' => 'core/modules/sqlite/src/Driver/Database/sqlite/',
    ]);
    $db = Database::getConnection('default', 'd7_spike');
    foreach ($sql as $q => $args) {
      is_int($q) ? $db->query($args) : $db->query($q, $args);
    }
  }

  /**
   * Pages that showed a Views list of FAQs get the FAQ page link.
   *
   * Light.yale.edu: faq_chunk blocks on node/503, 504 and 505 (the audience
   * pages), a sidebar FAQ block, a fellows list and a wildcard line.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::faqListBlockPages
   */
  public function testFaqListBlockPages(): void {
    $faq = serialize(['filters' => ['type' => ['value' => ['faq' => 'faq']]]]);
    $fellow = serialize(['filters' => ['type' => ['value' => ['fellow' => 'fellow']]]]);
    try {
      $this->d7([
        "CREATE TABLE variable (name TEXT, value TEXT)",
        "CREATE TABLE block (module TEXT, delta TEXT, theme TEXT, status INTEGER, region TEXT, visibility INTEGER, pages TEXT, weight INTEGER)",
        "CREATE TABLE views_view (vid INTEGER, name TEXT)",
        "CREATE TABLE views_display (vid INTEGER, id TEXT, display_options TEXT)",
        "CREATE TABLE url_alias (source TEXT, alias TEXT)",
        "INSERT INTO variable VALUES ('theme_default', :t)" => [':t' => serialize('yale_light')],
        "INSERT INTO views_view VALUES (1, 'faq_chunk'), (2, 'fellows')",
        "INSERT INTO views_display VALUES (1, 'default', :f), (1, 'block_2', :e), (2, 'block', :w)" => [':f' => $faq, ':e' => serialize([]), ':w' => $fellow],
        "INSERT INTO url_alias VALUES ('node/504', 'faqs-recent-winners')",
        "INSERT INTO block VALUES
          ('views', 'faq_chunk-block_2', 'yale_light', 1, 'content', 1, 'node/503', 0),
          ('views', 'faq_chunk-block_2', 'yale_light', 1, 'content', 1, 'faqs-recent-winners', 1),
          ('views', 'faq_chunk-block_2', 'yale_light', 1, 'content', 1, 'node/505\nfaqs/*', 2),
          ('views', 'faq_chunk-block_2', 'yale_light', 1, 'sidebar_second', 1, 'node/600', 3),
          ('views', 'faq_chunk-block_2', 'yale_light', 0, 'content', 1, 'node/601', 4),
          ('views', 'faq_chunk-block_2', 'yale_light', 1, 'content', 0, 'node/602', 5),
          ('views', 'fellows-block', 'yale_light', 1, 'content', 1, 'node/603', 6)",
      ]);
      $this->assertSame(['node/503', 'node/504', 'node/505'], D7Context::faqListBlockPages(['faq']));
      $this->assertSame([], D7Context::faqListBlockPages([]));
    }
    finally {
      Database::removeConnection('d7_spike');
    }
  }

  /**
   * The FAQ link goes at the end of the page's main content.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::appendToContent
   */
  public function testFaqLinkGoesUnderTheBody(): void {
    $c = static fn(string $id, string $region) => new SectionComponent($id, $region, ['id' => 'inline_block:text']);
    $sections = [
      new Section('ys_layout_banner', [], [$c('banner', 'content')]),
      new Section('ys_layout_two_column', [], [$c('body', 'content'), $c('box', 'sidebar')]),
      new Section('ys_layout_page_meta', [], []),
    ];
    $out = HtmlToLayoutBuilder::appendToContent($sections, $c('faq', 'first'));
    $this->assertCount(3, $out);
    $this->assertSame(['body', 'box', 'faq'], array_keys($out[1]->getComponents()));
    $this->assertSame('content', $out[1]->getComponent('faq')->getRegion());
    // The original section is left alone.
    $this->assertCount(2, $sections[1]->getComponents());
    // A page with only its banner gets a Content Section for the link.
    $bare = HtmlToLayoutBuilder::appendToContent([new Section('ys_layout_banner', [], [])], $c('faq', 'content'));
    $this->assertSame('layout_onecol', $bare[1]->getLayoutId());
    $this->assertSame(['faq'], array_keys($bare[1]->getComponents()));
  }

  /**
   * A Bibliography entry's publication type is its Category.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::biblio
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::rowProperties
   */
  public function testBiblioTypeIsTheCategory(): void {
    $row = ['biblio_type' => 102, 'biblio_year' => 2014, 'biblio_secondary_title' => 'ACM Trans. Graph.'];
    $values = ResourceInfo::biblio($row, [], 'Journal Article');
    $this->assertSame(['Journal Article'], $values['category']);
    $this->assertSame(['Journal Article'], ResourceInfo::rowProperties($values)['resource_category']);
    $this->assertArrayNotHasKey('category', ResourceInfo::biblio($row, [], ''));
    $yml = Yaml::parseFile(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_resources.yml');
    $this->assertSame(['@_extra/category', 'resource_category'], $yml['process']['field_category'][0]['source']);
    $this->assertSame('resource_category', end($yml['process']['field_category'])['bundle']);
  }

  /**
   * Long text fields with no Resource home are labeled sections.
   *
   * A teaching module: its body, a summary as the abstract, learning
   * outcomes and assignments with no home, a short note listed as before.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::sectionFields
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::sectionsHtml
   */
  public function testLongTextFieldsAreSections(): void {
    $fields = [
      'body' => 'text_with_summary',
      'field_summary' => 'text_long',
      'field_learning_outcomes' => 'text_long',
      'field_assignments' => 'text_with_summary',
      'field_note' => 'text',
      'field_topic' => 'taxonomy_term_reference',
    ];
    $picks = TypeMap::resourcePicks($fields);
    $this->assertSame(['field_learning_outcomes', 'field_assignments'], TypeMap::sectionFields($fields, $picks));
    $this->assertContains('field_note', TypeMap::unhomed($fields, $picks));
    $this->assertSame('<h2>Learning Outcomes</h2><ul><li>Read a map</li></ul><h2>Assignments</h2><p>Week 1 &amp; 2<br>Essay</p>', ExtraFields::sectionsHtml([
      ['label' => 'Learning Outcomes', 'values' => ['<ul><li>Read a map</li></ul>']],
      ['label' => 'Empty', 'values' => ['<p>&nbsp;</p>', '']],
      ['label' => 'Assignments', 'values' => ["Week 1 & 2\nEssay"]],
    ]));
    $yml = Yaml::parseFile(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_resources.yml');
    $this->assertSame(['@_body', '@_extra/sections'], $yml['process']['_body_with_sections']['source']);
    $this->assertSame('@_body_with_sections', $yml['process']['layout_builder__layout']['source']);
  }

  /**
   * The old publications type shows its year and gets the list filters.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::isPublicationsList
   */
  public function testOldPublicationsMatchTheNewTypes(): void {
    $this->assertTrue(D7Context::isPublicationsList(['publications'], []));
    $this->assertTrue(D7Context::isPublicationsList(['publications', 'biblio'], ['biblio']));
    $this->assertFalse(D7Context::isPublicationsList(['publications', 'news'], ['biblio']));
    $this->assertFalse(D7Context::isPublicationsList([], ['biblio']));
    $yml = Yaml::parseFile(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_resources.yml');
    $this->assertSame('year_only', $yml['source']['constants']['year_only']);
    $this->assertSame(['@_year'], (array) $yml['process']['_legacy_date_format'][0]['source']);
    $this->assertSame(['resource_date_format', '@_legacy_date_format'], $yml['process']['field_date_format'][0]['source']);
  }

  /**
   * A sidebar link field is a Link Grid in the sidebar of a page or profile.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::sidebarLinkPart
   */
  public function testSidebarLinkFieldIsALinkGrid(): void {
    $part = HtmlToLayoutBuilder::splitHtml(D7Context::linkFieldHtml([
      ['url' => 'node/412', 'title' => 'Admissions'],
      ['url' => 'https://library.yale.edu', 'title' => 'Library'],
    ], 'Related Links'))[0];
    $grid = [
      'type' => 'link_grid',
      'heading' => 'Related Links',
      'links' => [['url' => 'node/412', 'title' => 'Admissions'], ['url' => 'https://library.yale.edu', 'title' => 'Library']],
    ];
    $this->assertSame($grid, HtmlToLayoutBuilder::sidebarLinkPart('page', $part));
    $this->assertSame($grid, HtmlToLayoutBuilder::sidebarLinkPart('profile', $part));
    // Posts and resources keep Quick Links below the body.
    $this->assertSame($part, HtmlToLayoutBuilder::sidebarLinkPart('post', $part));
    $this->assertSame($part, HtmlToLayoutBuilder::sidebarLinkPart('resource', $part));
    // A Quick Links band with its own text or image isn't a link field.
    $band = ['html' => '<p>More</p>'] + $part;
    $this->assertSame($band, HtmlToLayoutBuilder::sidebarLinkPart('page', $band));
    $this->assertSame(['type' => 'text', 'html' => '<p>x</p>'], HtmlToLayoutBuilder::sidebarLinkPart('page', ['type' => 'text', 'html' => '<p>x</p>']));
  }

  /**
   * Sidebar boxes on resources are treated like posts: below the body.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::sideBoxPlace
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::postBelowBody
   */
  public function testResourceBoxesGoBelowTheBody(): void {
    $this->assertSame('below', HtmlToLayoutBuilder::sideBoxPlace('resource', 'block'));
    $this->assertSame('below', HtmlToLayoutBuilder::sideBoxPlace('resource', 'fieldblock'));
    $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('resource', 'views'));
    $this->assertSame(['box', 'moved'], HtmlToLayoutBuilder::postBelowBody('resource', ['box'], ['moved']));
    $this->assertNull(HtmlToLayoutBuilder::postBelowBody('resource', [], ['moved']));
    // Events are unchanged.
    $this->assertSame('drop', HtmlToLayoutBuilder::sideBoxPlace('event', 'block'));
  }

  /**
   * Files uploaded through a D7 site form are left behind.
   *
   * Yalesite471: senior essays uploaded with webform submissions (fid 2, 3),
   * a PDF on a node's file field (1), and one used by both (4).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\DocumentUsed::usageFids
   */
  public function testFormUploadsAreLeftBehind(): void {
    try {
      $this->d7([
        "CREATE TABLE file_usage (fid INTEGER, module TEXT, type TEXT, id INTEGER, count INTEGER)",
        "INSERT INTO file_usage VALUES (1, 'file', 'node', 10, 1), (2, 'webform', 'submission', 5, 1), (3, 'webform', 'submission', 6, 1),
          (4, 'webform', 'submission', 7, 1), (4, 'file', 'node', 11, 1), (5, 'webform', 'submission', 8, 1), (6, 'file', 'node', 12, 1)",
      ]);
      $used = ['fids' => DocumentUsed::usageFids(Database::getConnection('default', 'd7_spike')), 'uris' => ['public://essays/linked.pdf']];
      $this->assertSame(['1', '4', '6'], $used['fids']);
      $this->assertFalse(DocumentUsed::keep('2', 'public://essays/one.pdf', 'application/pdf', $used));
      $this->assertTrue(DocumentUsed::keep('1', 'public://cv.pdf', 'application/pdf', $used));
      // A form upload that migrated text links to still comes over.
      $this->assertTrue(DocumentUsed::keep('3', 'public://essays/linked.pdf', 'application/pdf', $used));
      // Images uploaded through a form stay behind too (fid 5); other
      // images still come over (fid 6), and a file a node also uses stays.
      $used['form_only'] = DocumentUsed::formOnlyFids(Database::getConnection('default', 'd7_spike'));
      $this->assertSame(['2', '3', '5'], $used['form_only']);
      $this->assertFalse(DocumentUsed::keep('5', 'public://webform/photo.jpg', 'image/jpeg', $used));
      $this->assertTrue(DocumentUsed::keep('6', 'public://images/hero.jpg', 'image/jpeg', $used));
      $this->assertTrue(DocumentUsed::keep('4', 'public://both.pdf', 'application/pdf', $used));
      $this->assertTrue(DocumentUsed::keep('3', 'public://essays/linked.pdf', 'application/pdf', $used));
    }
    finally {
      Database::removeConnection('d7_spike');
    }
  }

}
