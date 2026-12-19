<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceDcn;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;
use Symfony\Component\Yaml\Yaml;

/**
 * Publications, books and documents become Resources (ruling 2026-12-18).
 *
 * Yalesites-org/d7-migration#42. Fixtures are the type names and fields the
 * unmigrated-content audit counted on the moving sites (JIE's books, the
 * Tropical Resources bulletins, graphics.cs's Bibliography entries).
 *
 * @group ys_migrate_spike
 */
class PublicationsResourcesTest extends UnitTestCase {

  /**
   * JIE's books (jie.yale.edu), as D7 defines them.
   */
  private const JIE_BOOKS = [
    'body' => 'text_with_summary', 'field_book_status' => 'list_integer', 'field_editors_or_authors' => 'list_integer',
    'field_year' => 'number_integer', 'field_number_of_pages' => 'text', 'field_link_to_pub_bookpage' => 'link_field',
    'field_link_to_review_in_the_jie' => 'link_field', 'field_hardcover_isbn_10' => 'text', 'field_hardcover_isbn_13' => 'text',
    'field_hardcover_price' => 'text', 'field_paperback_isbn_13' => 'text', 'field_date_book_received' => 'datetime',
    'field_e_mail' => 'email', 'field_sent_by_phone' => 'text', 'field_author' => 'entityreference', 'field_publisher' => 'entityreference',
  ];

  /**
   * The audit's publication and document types take the resource rule.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testAuditPublicationTypes(): void {
    foreach (['book', 'publication', 'biblio', 'books', 'elti_resource', 'book_reviews', 'training_materials', 'file_upload',
      'research_item', 'policy', 'pub_article', 'attachment', 'english_institute_publications', 'file', 'resource', 'lesson_plans',
      'academic_resource', 'yff_review_publication', 'private_files', 'documents_list', 'fellows_publication', 'teaching_modules',
      'working_papers', 'pdf_document', 'user_guides', 'supplemental_journal_content', 'book_publishers',
      // #43 left these two for the publications rule.
      'community_resources', 'student_led_wellness_resources',
    ] as $type) {
      $this->assertSame('resource', TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * Book authors fold into books; records, media and events aren't Resources.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testLookAlikesAreNotResources(): void {
    foreach (['book_author', 'paper_record', 'ogc_records_retention', 'poster_upload', 'video', 'image_upload', 'podcast',
      'publication_event', 'civil_rights_timeline', 'home_page_feature', 'course_schedule', 'webform'] as $type) {
      $this->assertNotSame('resource', TypeMap::recoveryRule($type), $type);
    }
  }

  /**
   * The resource rule sits after page-like and before the catalog fallback.
   *
   * A "book" short enough for the page rule stays a page (ask-once-then-
   * rule); a book with publication fields is a Resource.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRules
   */
  public function testPrecedence(): void {
    $this->assertSame(['book' => 'page'], TypeMap::pageMap(['book' => 5], ['book' => ['body' => 'text_with_summary']]));
    $fields = ['book' => ['body' => 'text_with_summary', 'field_bulletin' => 'taxonomy_term_reference', 'field_bulletin_path' => 'list_text',
      'field_move_to_archive' => 'list_boolean', 'field_year' => 'datetime']];
    $types = ['book' => 1485, 'organization' => 135, 'static_page' => 98, 'elti_news' => 207];
    $taken = array_keys(TypeMap::pageMap($types, $fields));
    $this->assertSame([], $taken);
    $this->assertSame(['book' => 'resource', 'organization' => 'catalog', 'static_page' => 'page', 'elti_news' => 'news'],
      TypeMap::recoveryRules($types, $fields, $taken));
  }

  /**
   * JIE's books: authors by reference, year, publisher, ISBNs, the book link.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::resourcePicks
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::unhomed
   */
  public function testJieBookPicks(): void {
    $picks = TypeMap::resourcePicks(self::JIE_BOOKS);
    $this->assertSame(['field_author'], $picks['authors']);
    $this->assertSame('field_year', $picks['year']);
    $this->assertSame('field_publisher', $picks['journal']);
    $this->assertSame(['field_hardcover_isbn_13', 'field_paperback_isbn_13', 'field_hardcover_isbn_10'], $picks['isbn']);
    $this->assertSame('field_link_to_pub_bookpage', $picks['link']);
    $this->assertSame('body', $picks['body']);
    // Office records (prices, emails, dates received) have no Resource home.
    $this->assertSame(['field_book_status', 'field_editors_or_authors', 'field_number_of_pages', 'field_link_to_review_in_the_jie',
      'field_hardcover_price', 'field_date_book_received', 'field_e_mail', 'field_sent_by_phone'], TypeMap::unhomed(self::JIE_BOOKS, $picks));
  }

  /**
   * Journal publications, bulletins, fellows' books, reviews and documents.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::resourcePicks
   */
  public function testOtherPicks(): void {
    $journal = TypeMap::resourcePicks(['field_authors' => 'text', 'field_journal' => 'text', 'field_year' => 'number_integer', 'field_volume' => 'text',
      'field_issue' => 'text', 'field_pages' => 'text', 'field_doi_link' => 'link_field', 'field_external_link' => 'link_field']);
    $this->assertSame(['field_authors'], $journal['authors']);
    $this->assertSame(['field_journal', 'field_volume', 'field_issue', 'field_pages', 'field_doi_link', 'field_doi_link'],
      [$journal['journal'], $journal['volume'], $journal['issue'], $journal['pages'], $journal['doi'], $journal['link']]);
    // Tropical Resources bulletins: term authors, volume and issue numbers.
    $tri = TypeMap::resourcePicks(['body' => 'text_with_summary', 'field_tri_cover' => 'image', 'field_tri_downloads' => 'file',
      'field_authors' => 'taxonomy_term_reference', 'field_publication_year' => 'datetime', 'field_bulletin_volume_number' => 'text',
      'field_bulletin_issue_number' => 'text', 'field_year_of_issue' => 'number_integer']);
    $this->assertSame([['field_authors'], 'field_publication_year', 'field_bulletin_volume_number', 'field_bulletin_issue_number', 'field_tri_downloads', 'field_tri_cover'],
      [$tri['authors'], $tri['year'], $tri['volume'], $tri['issue'], $tri['file'], $tri['image']]);
    // A fellow's publication: the fellow's own name, abstract, citation.
    $fellow = TypeMap::resourcePicks(['field_first_name' => 'text', 'field_last_name' => 'text', 'field_publication_year' => 'datetime',
      'field_link_to_doi_or_publisher' => 'link_field', 'field_publication_citation' => 'text_long', 'field_fellowship_year' => 'list_text',
      'field_book_summary' => 'text_with_summary']);
    $this->assertSame([['field_first_name', 'field_last_name']], $fellow['author_names']);
    $this->assertSame(['field_publication_year', 'field_publication_citation', 'field_book_summary'], [$fellow['year'], $fellow['citation'], $fellow['abstract']]);
    // A book review's reviewers are its authors; a publisher's contact isn't.
    $review = TypeMap::resourcePicks(['field_1st_reviewer_first_name' => 'text', 'field_1st_reviewer_last_name' => 'text',
      'field_2nd_reviewer_first_name' => 'text', 'field_2nd_reviewer_last_name' => 'text', 'field_review_publish_date' => 'datetime']);
    $this->assertSame([['field_1st_reviewer_first_name', 'field_1st_reviewer_last_name'], ['field_2nd_reviewer_first_name', 'field_2nd_reviewer_last_name']], $review['author_names']);
    $this->assertArrayNotHasKey('author_names', TypeMap::resourcePicks(['field_pub_1st_contact_firstname' => 'text', 'field_pub_1st_contact_lastname' => 'text']));
    // A document: its description is the body, its file the media; a
    // protected file loses to the public one.
    $doc = TypeMap::resourcePicks(['field_resource_description' => 'text_long', 'field_protected_file_upload' => 'file', 'field_resource_file' => 'file',
      'field_url_link' => 'link_field', 'field_video_link' => 'link_field']);
    $this->assertSame(['field_resource_description', 'field_resource_file', 'field_url_link'], [$doc['body'], $doc['file'], $doc['link']]);
  }

  /**
   * A node's Publication Info from its field items.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::values
   */
  public function testValues(): void {
    $picks = TypeMap::resourcePicks(self::JIE_BOOKS);
    $values = ResourceInfo::values($picks, [
      'body' => [['value' => '<p>A book.</p>', 'summary' => '']],
      'field_author' => [['target_id' => 12081], ['target_id' => 12076]],
      'field_publisher' => [['target_id' => 900]],
      'field_year' => [['value' => '2019']],
      'field_hardcover_isbn_13' => [['value' => 'ISBN-13: 978-0-300-17206-5']],
      'field_paperback_isbn_13' => [['value' => '']],
      'field_hardcover_isbn_10' => [['value' => 'n/a']],
      'field_link_to_pub_bookpage' => [['url' => 'www.example.org/book', 'title' => '']],
    ], ['node' => [12081 => 'Frank Ackerman', 12076 => 'H. Aalderink', 900 => 'Island Press']]);
    $this->assertSame(['Frank Ackerman', 'H. Aalderink'], $values['authors']);
    $this->assertSame(['2019', 'Island Press'], [$values['year'], $values['journal']]);
    $this->assertSame([['ISBN', '978-0-300-17206-5']], $values['dcn']);
    $this->assertSame('https://www.example.org/book', $values['link']);
    $this->assertSame(['<p>A book.</p>', '', ''], [$values['body'], $values['citation'], $values['file']]);

    $fellow = TypeMap::resourcePicks(['field_first_name' => 'text', 'field_last_name' => 'text', 'field_publication_year' => 'datetime',
      'field_link_to_doi_or_publisher' => 'link_field', 'field_publication_citation' => 'text_long']);
    $values = ResourceInfo::values($fellow, [
      'field_first_name' => [['value' => 'Ana']],
      'field_last_name' => [['value' => 'Ruiz']],
      'field_publication_year' => [['value' => '2016-01-01 00:00:00']],
      'field_link_to_doi_or_publisher' => [['url' => 'https://doi.org/10.1007/s00371-019-01681-y']],
      'field_publication_citation' => [['value' => 'Ruiz, A. (2016). Light & Shade.']],
    ]);
    $this->assertSame(['Ana Ruiz'], $values['authors']);
    $this->assertSame('2016', $values['year']);
    $this->assertSame([['DOI', '10.1007/s00371-019-01681-y']], $values['dcn']);
    $this->assertSame('<p>Ruiz, A. (2016). Light &amp; Shade.</p>', $values['citation']);
  }

  /**
   * A Bibliography module entry from the module's own tables.
   *
   * Graphics.cs.yale.edu's entry 40, as stored.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::biblio
   */
  public function testBiblioEntry(): void {
    $row = ['nid' => 40, 'biblio_type' => 102, 'biblio_secondary_title' => 'TRANSACTIONS ON VISUALIZATION AND COMPUTER GRAPHICS',
      'biblio_year' => 2019, 'biblio_volume' => '25', 'biblio_pages' => '1717-1731', 'biblio_issue' => '4', 'biblio_doi' => 'doi:10.1109/TVCG.2018.2820068',
      'biblio_isbn' => '978-1-4503-2833-5; 1-4503-2833-6', 'biblio_abst_e' => 'Paper-based 3D modeling.', 'biblio_url' => 'https://example.org/paper'];
    $people = [
      ['auth_category' => 1, 'rank' => 2, 'name' => 'Ringlein, Alexander', 'firstname' => 'Alexander', 'lastname' => 'Ringlein'],
      ['auth_category' => 1, 'rank' => 0, 'name' => 'Zeyu Wang', 'firstname' => 'Zeyu', 'lastname' => 'Wang'],
      ['auth_category' => 2, 'rank' => 0, 'name' => 'Editor, Ed', 'firstname' => 'Ed', 'lastname' => 'Editor'],
      ['auth_category' => 1, 'rank' => 3, 'name' => 'Rushmeier, Holly', 'firstname' => '', 'lastname' => ''],
    ];
    $values = ResourceInfo::biblio($row, $people);
    $this->assertSame(['Zeyu Wang', 'Alexander Ringlein', 'Holly Rushmeier'], $values['authors']);
    $this->assertSame(['2019', 'TRANSACTIONS ON VISUALIZATION AND COMPUTER GRAPHICS', '25', '4', '1717-1731'],
      [$values['year'], $values['journal'], $values['volume'], $values['issue'], $values['pages']]);
    $this->assertSame([['ISBN', '978-1-4503-2833-5'], ['ISBN', '1-4503-2833-6'], ['DOI', '10.1109/TVCG.2018.2820068']], $values['dcn']);
    $this->assertSame('<p>Paper-based 3D modeling.</p>', $values['abstract']);
    $this->assertSame('https://example.org/paper', $values['link']);
    // In press (9999): no year. A book: the publisher stands in for the journal.
    $press = ResourceInfo::biblio(['biblio_year' => 9999, 'biblio_publisher' => 'Yale University Press'], []);
    $this->assertArrayNotHasKey('year', $press);
    $this->assertSame('Yale University Press', $press['journal']);
  }

  /**
   * JIE's book authors fold into the books; other referenced types don't.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::foldedAuthorTypes
   */
  public function testBookAuthorsFold(): void {
    $this->assertSame(['book_author'], TypeMap::foldedAuthorTypes(['book_author' => 955, 'profile' => 3], ['books']));
    $this->assertSame([], TypeMap::foldedAuthorTypes(['person_author' => 4], ['person_author']));
  }

  /**
   * Small value readers.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::year
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::doi
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::isbn
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::personName
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceDcn::pairs
   */
  public function testReaders(): void {
    $this->assertSame(['2019', '1998', ''], [ResourceInfo::year('2019-06-01 00:00:00'), ResourceInfo::year('Spring 1998'), ResourceInfo::year('n.d.')]);
    $this->assertSame('10.1000/xyz123', ResourceInfo::doi('https://doi.org/10.1000/xyz123.'));
    $this->assertSame('', ResourceInfo::doi('https://example.org/paper'));
    $this->assertSame(['0300172060', ''], [ResourceInfo::isbn('ISBN 0300172060'), ResourceInfo::isbn('pending')]);
    $this->assertSame(['Frank Ackerman', 'Zeyu Wang'], [ResourceInfo::personName('Ackerman, Frank'), ResourceInfo::personName('Zeyu Wang')]);
    $this->assertSame([['ISBN', '1'], ['DOI', '10.1/x']], ResourceDcn::pairs([['ISBN', '1'], ['ISBN', '1'], ['DOI', '10.1/x'], ['', 'x'], 'bad']));
  }

  /**
   * An old publications list page is a Resources View with Year and
   * Category filters.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::withYearAndCategory
   */
  public function testListFilters(): void {
    $params = json_decode(HtmlToLayoutBuilder::withYearAndCategory(HtmlToLayoutBuilder::resourceViewParams('', 20, 'field_publish_date:DESC', TRUE)), TRUE);
    $this->assertSame(['show_year_filter' => 'show_year_filter', 'show_category_filter' => 'show_category_filter'], $params['exposed_filter_options']);
    $this->assertSame(['resource'], $params['filters']['types']);
  }

  /**
   * The migration reads the new types and fills the Publication Info.
   */
  public function testMigrationFillsPublicationInfo(): void {
    $yml = Yaml::parseFile(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_resources.yml');
    $this->assertSame('spike_resources', $yml['source']['plugin']);
    $this->assertArrayNotHasKey('node_type', $yml['source']);
    foreach (['field_cf_dcn', 'field_date_format', 'field_abstract/value', 'field_nonaffiliated_authors', 'field_journal_publication_issue'] as $field) {
      $this->assertArrayHasKey($field, $yml['process'], $field);
    }
    $this->assertSame('spike_resource_dcn', $yml['process']['field_cf_dcn']['plugin']);
    $this->assertSame(['resource_authors', '@_legacy_authors'], $yml['process']['_authors']['source']);
  }

  /**
   * A datestamp year field gives the year (review on #52).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::values
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::yearOf
   */
  public function testDatestampYear(): void {
    $picks = TypeMap::resourcePicks(['field_publication_date' => 'datestamp']);
    $this->assertSame('field_publication_date', $picks['year']);
    // 2019-03-13 00:00 UTC, as D7 stores a datestamp.
    $values = ResourceInfo::values($picks, ['field_publication_date' => [['value' => '1552435200']]]);
    $this->assertSame('2019', $values['year']);
    $this->assertSame(['2019', '2016', ''], [ResourceInfo::yearOf('1552435200'), ResourceInfo::yearOf('2016'), ResourceInfo::yearOf('')]);
  }

  /**
   * The row properties the migration reads: year format, link out, citation.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::rowProperties
   */
  public function testRowProperties(): void {
    $picks = TypeMap::resourcePicks([
      'field_year' => 'number_integer',
      'field_file' => 'file',
      'field_link' => 'link_field',
      'field_citation' => 'text_long',
    ]);
    // A year, a file and a link: shown as a year, the file wins, no link out.
    $with = ResourceInfo::rowProperties(ResourceInfo::values($picks, [
      'field_year' => [['value' => '2019']],
      'field_file' => [['fid' => '12']],
      'field_link' => [['url' => 'https://example.org/report']],
      'field_citation' => [['value' => 'Doe, J. (2019). Report.']],
    ]));
    $this->assertSame('year_only', $with['resource_date_format']);
    $this->assertSame('', $with['resource_external']);
    $this->assertSame('12', $with['resource_file']);
    $this->assertSame('<p>Doe, J. (2019). Report.</p>', $with['resource_citation']);
    // No year, no file, no citation: no date format, the link goes out, and
    // the citation is NULL so the migration builds one.
    $without = ResourceInfo::rowProperties(ResourceInfo::values($picks, [
      'field_link' => [['url' => 'https://example.org/report']],
    ]));
    $this->assertSame('', $without['resource_date_format']);
    $this->assertSame('https://example.org/report', $without['resource_external']);
    $this->assertArrayHasKey('resource_citation', $without);
    $this->assertNull($without['resource_citation']);
  }

  /**
   * A publisher reference keeps its title; an author's is turned round.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::refName
   */
  public function testReferenceNames(): void {
    $this->assertSame('Springer, New York', ResourceInfo::refName('Springer, New York', [], FALSE));
    $this->assertSame('Frank Ackerman', ResourceInfo::refName('Ackerman, Frank', [], TRUE));
    $this->assertSame('H. Aalderink', ResourceInfo::refName('Aalderink, H.', ['first' => 'H.', 'last' => 'Aalderink'], TRUE));
  }

}
