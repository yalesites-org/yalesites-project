<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Symfony\Component\Yaml\Yaml;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExternalRedirect;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonPosition;

/**
 * Fixtures for the bugs the content parity scan found (2026-11-03).
 *
 * Green Chemistry (yalesite899): its people pages and profiles.
 *
 * @group ys_migrate_spike
 */
class ParityFixesTest extends UnitTestCase {

  /**
   * D7 job titles are formatted text; the profile position is plain.
   *
   * The values as stored (yalesite899 field_title, users 41, 556, 562).
   * Julie Zimmerman's 310 characters of HTML failed the profile save.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonPosition::plain
   */
  public function testPositionIsPlainText(): void {
    $julie = "<p><em><strong>Deputy Director</strong></em></p>\n<p style=\"margin-bottom:0px\"><em><strong>Vice Provost for Planetary Solutions</strong></em></p>\n"
      . "<p><em><strong>Professor in School of Engineering &amp; Applied Science</strong></em><br />\n<em><strong>Professor in School of the Environment</strong></em></p>\n";
    $this->assertGreaterThan(255, strlen($julie));
    $this->assertSame('Deputy Director; Vice Provost for Planetary Solutions; Professor in School of Engineering & Applied Science; Professor in School of the Environment',
      PersonPosition::plain($julie));
    $this->assertSame('Ph.D. Student at the Department of Chemical & Environmental Engineering',
      PersonPosition::plain("<p><em><strong>Ph.D. Student at the Department of Chemical &amp; Environmental Engineering</strong></em></p>\n"));
    $this->assertSame('Ph.D. Candidate, Environmental Engineering',
      PersonPosition::plain("<p><strong><em>Ph.D. Candidate, Environmental Engineering</em></strong></p>\n<div>&nbsp;</div>\n"));
    $this->assertSame('Research Scientist', PersonPosition::plain('Research Scientist'));
    $this->assertNull(PersonPosition::plain('<p>&nbsp;</p>'));
  }

  /**
   * Over 255 characters, whole lines that fit stay; one long line is cut.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonPosition::plain
   */
  public function testLongPositionStillSaves(): void {
    $out = PersonPosition::plain('<p>' . str_repeat('a', 200) . '</p><p>' . str_repeat('b', 100) . '</p>');
    $this->assertSame(str_repeat('a', 200), $out);
    $long = PersonPosition::plain('<p>' . str_repeat('word ', 80) . '</p>');
    $this->assertLessThanOrEqual(255, mb_strlen($long));
    $this->assertStringEndsWith('word…', $long);
  }

  /**
   * A menu link to a D7 redirect goes where D7 sent visitors.
   *
   * The redirects as stored (yalesite899): people/julie-zimmerman went to
   * user/41, and people/deputy-director to people/julie-zimmerman. The path
   * was read as the people/% Views page and got a people grid.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExternalRedirect::follow
   */
  public function testRedirectedPathEndsAtItsPage(): void {
    $redirects = [
      'people/julie-zimmerman' => 'user/41',
      'people/deputy-director' => 'people/julie-zimmerman',
      'people/old-news' => 'news/2019',
      'rotc/air' => 'https://afrotc.yalecollege.yale.edu',
      'loop/a' => 'loop/b',
      'loop/b' => 'loop/a',
    ];
    $aliases = ['news/2019' => 'node/12'];
    $this->assertSame('user/41', ExternalRedirect::follow('people/julie-zimmerman', $redirects, $aliases));
    $this->assertSame('user/41', ExternalRedirect::follow('/people/deputy-director', $redirects, $aliases));
    $this->assertSame('node/12', ExternalRedirect::follow('people/old-news', $redirects, $aliases));
    $this->assertNull(ExternalRedirect::follow('rotc/air', $redirects, $aliases));
    $this->assertNull(ExternalRedirect::follow('loop/a', $redirects, $aliases));
    // No redirect: the path is left to the Views page step.
    $this->assertNull(ExternalRedirect::follow('people/students', $redirects, $aliases));
    $this->assertNull(ExternalRedirect::follow('news/2019', $redirects, $aliases));
  }

  /**
   * A wildcard people page lists the type its path word names.
   *
   * The display options as stored (yalesite899 view people): page_2 at
   * people/% takes the people type from the path; page_5 at /people and
   * page_1 at /people/faculty have no wildcard.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::pathArgumentField
   */
  public function testWildcardPageArgument(): void {
    $default = ['arguments' => ['field_people_type_value' => ['id' => 'field_people_type_value', 'table' => 'field_data_field_people_type', 'field' => 'field_people_type_value']]];
    $page_2 = [
      'path' => 'people/%',
      'filters' => ['field_people_type_value' => ['field' => 'field_people_type_value', 'operator' => 'or', 'value' => ['Director' => 'Director', 'Senior Staff' => 'Senior Staff', 'Students' => 'Students']]],
      'arguments' => ['field_people_type_value' => ['id' => 'field_people_type_value', 'field' => 'field_people_type_value', 'transform_dash' => TRUE]],
    ];
    $this->assertSame('field_people_type', D7Context::pathArgumentField($page_2, $default));
    $this->assertSame('field_people_type', D7Context::pathArgumentField(['path' => 'people/%'], $default));
    $this->assertNull(D7Context::pathArgumentField(['path' => 'people'] + $page_2, $default));
    $page_1 = ['path' => 'people/faculty', 'arguments' => ['field_lastname_value' => ['field' => 'field_lastname_value', 'glossary' => TRUE]]];
    $this->assertNull(D7Context::pathArgumentField($page_1, $default));
    $this->assertSame('field_topic', D7Context::pathArgumentField(['path' => 'news/%', 'arguments' => ['tid' => ['field' => 'field_topic_tid']]]));
    $this->assertNull(D7Context::pathArgumentField(['path' => 'news/%', 'arguments' => []], $default));
  }

  /**
   * D7 video field URLs become the https watch URLs oEmbed accepts.
   *
   * The values as stored (yalesite268 field_video, video_embed_field): core's
   * oEmbed providers only match https, so http://youtu.be/ID media rendered
   * empty with "No matching provider found" on 18 EPE video pages.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::fieldVideoUrls
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::videoUrl
   */
  public function testFieldVideoUrlsAreCanonical(): void {
    $this->assertSame(['https://www.youtube.com/watch?v=45hMNGTlaIs'], D7Context::fieldVideoUrls('http://youtu.be/45hMNGTlaIs'));
    $this->assertSame(['https://www.youtube.com/watch?v=HNR4fQq5ECo'], D7Context::fieldVideoUrls('http://www.youtube.com/watch?v=HNR4fQq5ECo'));
    $this->assertSame(['https://www.youtube.com/watch?v=JgXArBqDqFk'], D7Context::fieldVideoUrls('https://youtu.be/JgXArBqDqFk'));
    // yalesite448 and yalesite695 stored http Vimeo URLs.
    $this->assertSame(['https://vimeo.com/23609635'], D7Context::fieldVideoUrls('http://vimeo.com/23609635'));
    $this->assertSame([], D7Context::fieldVideoUrls('public://video_embed_field_thumbnails/youtube/45hMNGTlaIs.jpg'));

    $watch = 'https://www.youtube.com/watch?v=HNR4fQq5ECo';
    foreach ([
      'http://www.youtube.com/watch?v=HNR4fQq5ECo',
      'https://youtube.com/watch?v=HNR4fQq5ECo',
      '//www.youtube.com/embed/HNR4fQq5ECo',
      'https://www.youtube.com/embed/HNR4fQq5ECo?si=jn227B3-dQNGXDLE',
      'https://www.youtube-nocookie.com/embed/HNR4fQq5ECo?rel=0',
      'http://youtu.be/HNR4fQq5ECo',
      'https://www.youtube.com/watch?app=desktop&v=HNR4fQq5ECo',
      'https://www.youtube.com/watch?time_continue=115&amp;v=HNR4fQq5ECo',
      'https://www.youtube.com/v/HNR4fQq5ECo',
    ] as $src) {
      $this->assertSame($watch, HtmlToLayoutBuilder::videoUrl($src), $src);
    }
    foreach (['https://player.vimeo.com/video/26963825?title=0', '//player.vimeo.com/video/26963825', 'http://vimeo.com/26963825'] as $src) {
      $this->assertSame('https://vimeo.com/26963825', HtmlToLayoutBuilder::videoUrl($src), $src);
    }
    $this->assertNull(HtmlToLayoutBuilder::videoUrl('https://www.youtube.com/user/yale'));
  }

  /**
   * A D7 views accordion block beside the body becomes an Accordion.
   *
   * WGSS (yalesite471) /academics: "Analytic Skills" and "Knowledge in the
   * Field" are views of custom types, drawn as views accordions, and came
   * over as nothing. Markup as the live page draws it (trimmed).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::liveBlockAccordion
   */
  public function testViewsAccordionBlockItems(): void {
    $row = static fn(string $href, string $title, string $body): string => '<div class="views-row views-row-1">'
      . '<div class="views-field views-field-title views-accordion-header"><span class="field-content"><a href="' . $href . '">' . $title . '</a></span></div>'
      . '<div class="views-field views-field-body"><div class="field-content">' . $body . "\n</div></div></div>";
    $html = '<html><body><div class="block block-system-main" id="block-system-main"><p>Body</p></div>'
      . '<div class="block block-views" id="block-views-knowledge-in-the-field-block"><div class="block-inner clearfix">'
      . '<h2 class="block-title">Knowledge in the Field</h2><div class="content"><div class="view"><div class="view-content">'
      . $row('/historical-and-contemporary-perspective', 'Historical and Contemporary Perspective ', '<p>The WGSS core and distribution requirements.</p><p>Students learn as well.</p>')
      . $row('/interdisciplinarity', 'Interdisciplinarity', '<p>The study of women, gender, and sexuality is distinctly interdisciplinary.</p>')
      . $row('/no-body', 'Title only', '')
      . '</div></div></div></div></div>'
      . '<div class="block" id="block-views-news-block"><div class="views-row"><div class="views-field-title">News</div></div></div></body></html>';

    $acc = D7Context::liveBlockAccordion($html, 'block-views-knowledge-in-the-field-block');
    $this->assertSame('Knowledge in the Field', $acc['title']);
    $this->assertCount(3, $acc['items']);
    $this->assertSame('Historical and Contemporary Perspective', $acc['items'][0]['q']);
    $this->assertSame('<p>The WGSS core and distribution requirements.</p><p>Students learn as well.</p>', $acc['items'][0]['a']);
    $this->assertSame('Interdisciplinarity', $acc['items'][1]['q']);
    $this->assertSame('', $acc['items'][2]['a']);
    // Not an accordion: a plain list keeps its own rules.
    $this->assertSame([], D7Context::liveBlockAccordion($html, 'block-views-news-block')['items']);
    $this->assertSame([], D7Context::liveBlockAccordion(str_replace('views-accordion-header', 'x', $html), 'block-views-knowledge-in-the-field-block')['items']);

    $faq = D7Context::faqHtml($acc['items']);
    $this->assertStringStartsWith('<p>[accordion]</p><h3>Historical and Contemporary Perspective</h3><p>The WGSS core', $faq);
  }

  /**
   * WGSS /publications: all 39 books as D7 showed them (cover, author, year).
   *
   * The page display's own pager says "display all items" (only an offset);
   * the default display's 10 a page cut the list to 10. Display options as
   * stored (yalesite471 views_display, view publications), trimmed.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::itemsPerPage
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::resourceListShows
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::resourceViewParams
   */
  public function testPublicationsListShowsAllBooksAsD7Did(): void {
    $default = ['pager' => ['type' => 'full', 'options' => ['items_per_page' => '10']]];
    $page = ['pager' => ['type' => 'none', 'options' => ['offset' => '0']]];
    $this->assertSame(0, D7Context::itemsPerPage($page, $default));
    // A display without its own pager uses the default's.
    $this->assertSame(10, D7Context::itemsPerPage([], $default));
    $this->assertSame(25, D7Context::itemsPerPage(['pager' => ['type' => 'full', 'options' => ['items_per_page' => '25']]], $default));
    $this->assertSame(3, D7Context::itemsPerPage(['pager' => ['type' => 'some', 'options' => ['items_per_page' => 3]]], $default));
    $this->assertSame(0, D7Context::itemsPerPage([], []));

    $fields = [
      'field_publication_image' => ['field' => 'field_publication_image', 'exclude' => 0, 'type' => 'image'],
      'title' => ['field' => 'title', 'exclude' => 0],
      'field_professor' => ['field' => 'field_professor', 'exclude' => 0, 'type' => 'entityreference_label'],
      'field_publication_year' => ['field' => 'field_publication_year', 'exclude' => 0, 'type' => 'date_default'],
      'edit_node' => ['field' => 'edit_node', 'exclude' => 0],
    ];
    [$mode, $options] = D7Context::resourceListShows(['fields' => $fields]);
    $this->assertSame('portrait_grid', $mode);
    $this->assertSame(['show_thumbnail' => 'show_thumbnail', 'show_authors' => 'show_authors', 'show_publish_date' => 'show_publish_date'], $options);
    // No image per item (or an excluded one): the condensed list as ruled.
    $fields['field_publication_image']['exclude'] = 1;
    $this->assertSame(['condensed', []], D7Context::resourceListShows(['fields' => $fields]));

    $params = json_decode(HtmlToLayoutBuilder::resourceViewParams('', 0, 'field_publish_date:DESC', FALSE, $mode, $options), TRUE);
    $this->assertSame('portrait_grid', $params['view_mode']);
    $this->assertSame('all', $params['display']);
    $this->assertSame($options, $params['field_options']);
    $this->assertSame('condensed', json_decode(HtmlToLayoutBuilder::resourceViewParams(), TRUE)['view_mode']);
  }

  /**
   * The publish-date cleanup knows every year field the migration reads.
   *
   * WGSS keeps its years in field_publication_year: the cleanup only knew
   * two fields, so 39 of 40 resources lost their year (and the sort).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::PUBLICATION_YEAR_FIELDS
   */
  public function testPublicationYearFieldsMatchTheMigration(): void {
    $yml = Yaml::parseFile(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_resources.yml');
    $sources = array_map(static fn($s) => explode('/', $s)[0], $yml['process']['_year'][0]['source']);
    $this->assertSame($sources, D7Context::PUBLICATION_YEAR_FIELDS);
  }

  /**
   * A list of talks with poster links stays a list, not document Resources.
   *
   * EPE (yalesite268) /lectures: each line links a poster on the speaker's
   * name and quotes the talk title outside the link. As document groups,
   * 40 Resources were named for the speakers (talk titles hidden) and lines
   * with a second link were split off below. Lines as stored (node 13).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::titledOutsideLink
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::documentGroupsPlan
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::documentListPlan
   */
  public function testTalksWithPostersStayAList(): void {
    $castle = '<p><strong>The Castle Lecture Series</strong></p><p>Past Castle Lecturers include</p><ul>'
      . '<li><a href="/sites/default/files/files/Wizner%20poster.pdf">Ben Wizner</a> - “Above the Law, or Beneath It”</li>'
      . '<li><a href="/sites/default/files/files/laitin%20poster.pdf">David Laitin</a> - “Africa: The Last Frontier for Development”</li>'
      . '<li><a href="/sites/default/files/files/singer%20poster.pdf">Peter Singer</a> - “Effective Altruism”</li>'
      . '<li><a href="/sites/default/files/files/doyle.pdf">Michael Doyle</a> - “Non Intervention and Intervention”</li>'
      . '<li><a href="/sites/default/files/files/pippin.pdf">Robert Pippin</a> - <a href="http://yalepress.yale.edu/yupbooks/book.asp?isbn=9780300172065">“Political Psychology and American Myth”</a></li>'
      . '</ul>';
    $litowitz = '<p><strong>The Robert H. Litowitz Lectures</strong></p><ul>'
      . '<li><a href="/sites/default/files/files/announcement.doc">Anne Phillips</a> -&nbsp;&quot;Worrying about Inequality When There is so Much Poverty in the World&quot;</li>'
      . '<li><a href="/sites/default/files/files/poster.pdf">Mariko Hirose</a> - &quot;Our Moral and Legal Obligations to Displaced People&quot;</li>'
      . '<li><a href="/sites/default/files/files/brown%20poster.pdf">Nathan Brown</a> - &quot;Popular Sovereignty and Religious Peoples in the Arab World&quot;</li>'
      . '<li><a href="/sites/default/files/files/tracy.pdf">David Tracy</a> - &quot;God, The Open and the Void&quot;</li>'
      . '</ul>';
    $this->assertNull(HtmlToLayoutBuilder::documentGroupsPlan($castle . $litowitz));
    $this->assertNull(HtmlToLayoutBuilder::documentListPlan($litowitz));

    $this->assertTrue(HtmlToLayoutBuilder::titledOutsideLink('Ben Wizner - “Above the Law, or Beneath It”', 'Ben Wizner'));
    $this->assertTrue(HtmlToLayoutBuilder::titledOutsideLink('Mariko Hirose - "Our Moral and Legal Obligations"', 'Mariko Hirose'));
    // A titled document, with or without a quoted title or a short note.
    $this->assertFalse(HtmlToLayoutBuilder::titledOutsideLink('“Diplomacy for the Next Century”', '“Diplomacy for the Next Century”'));
    $this->assertFalse(HtmlToLayoutBuilder::titledOutsideLink('Annual Report 2019 (PDF, 2 MB)', 'Annual Report 2019'));
    $this->assertFalse(HtmlToLayoutBuilder::titledOutsideLink('Issue 4 "Spring"', 'Issue 4'));
    // Hebrew: the quote before the link names a story, not the document.
    $this->assertFalse(HtmlToLayoutBuilder::titledOutsideLink('Shira Winter, The story "Pocket knife" by Shalom Aleichem Haolar Report', 'Haolar Report'));

    // Titled documents still become Resources.
    $docs = '<ul>' . implode('', array_map(static fn($n) => "<li><a href=\"/sites/default/files/files/report-$n.pdf\">Annual Report 20$n</a> (PDF)</li>", [15, 16, 17, 18])) . '</ul>';
    $this->assertCount(4, HtmlToLayoutBuilder::documentListPlan($docs)['entries']);
  }

  /**
   * A D7 body shown by a fieldblock comes over once (Film Studies).
   *
   * Film Studies (yalesite486) hides the body in the node display and shows
   * it as block-fieldblock-node-page-full-body, so / and /undergraduate got
   * the body twice: as the page text and again as the fieldblock.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::fieldblockIsBody
   */
  public function testBodyFieldblockIsTheBody(): void {
    // fieldblockField() for md5('fieldblock-node-page-full-body').
    $this->assertTrue(D7Context::fieldblockIsBody(['node', 'page', 'full', 'body']));
    $this->assertFalse(D7Context::fieldblockIsBody(['node', 'page', 'full', 'field_news']));
    $this->assertFalse(D7Context::fieldblockIsBody(['taxonomy_term', 'tags', 'full', 'body']));
    $this->assertFalse(D7Context::fieldblockIsBody([]));
    $this->assertFalse(D7Context::fieldblockIsBody(NULL));
  }

  /**
   * Two text nodes side by side each keep only their own text.
   *
   * DOMText::wholeText is the text of every adjacent text node, so a DOM
   * edit that left "a" next to "b" printed "abab".
   */
  public function testAdjacentTextNodesNotRepeated(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><p><span>The world is awash in moving images.</span></p>');
    $span = $doc->getElementsByTagName('span')->item(0);
    $span->appendChild($doc->createTextNode(' Film and Media Studies.'));
    $this->assertSame(2, $span->childNodes->length);
    $walk = new \ReflectionMethod(HtmlToLayoutBuilder::class, 'walk');
    $html = implode('', array_column($walk->invoke(NULL, $doc->getElementsByTagName('p')->item(0), 'd7'), 'html'));
    $this->assertSame('<p><span>The world is awash in moving images. Film and Media Studies.</span></p>', $html);
  }

}
