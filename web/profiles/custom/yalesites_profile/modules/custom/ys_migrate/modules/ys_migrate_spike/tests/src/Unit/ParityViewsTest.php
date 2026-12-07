<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FieldShown;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the content parity scan fixes (Green Chemistry, 2026-11-03).
 *
 * @group ys_migrate_spike
 */
class ParityViewsTest extends UnitTestCase {

  /**
   * Green Chemistry /education/yale-university-courses: "F&amp;amp;ES".
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::plainHeading
   */
  public function testCardHeadingIsPlainText(): void {
    // A D7 title as stored: the theme escapes it once, so it stays raw.
    $this->assertSame('F&ES 950a Life Cycle Assessment Practicum', HtmlToLayoutBuilder::plainHeading('F&ES 950a Life Cycle Assessment Practicum'));
    // A title D7 kept escaped, or with markup, comes back as its words.
    $this->assertSame('F&ES 885b/ENVE 360b', HtmlToLayoutBuilder::plainHeading('F&amp;ES 885b/ENVE 360b'));
    $this->assertSame('Stephanie S. O’Malley', HtmlToLayoutBuilder::plainHeading(" <em>Stephanie S. O&rsquo;Malley</em>\n"));
    $this->assertSame('R&D <beta>', HtmlToLayoutBuilder::plainHeading('R&amp;D &lt;beta&gt;'));
  }

  /**
   * Green Chemistry /publications: D7 paged 457 publications 25 at a time.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::resourceViewParams
   */
  public function testPublicationsViewsPageIsAPagedResourceView(): void {
    $params = json_decode(HtmlToLayoutBuilder::resourceViewParams('', 25, 'field_publish_date:DESC', TRUE), TRUE);
    $this->assertSame(['resource'], $params['filters']['types']);
    $this->assertSame('condensed', $params['view_mode']);
    $this->assertSame('pager', $params['display']);
    $this->assertSame(25, $params['limit']);
    // Without a D7 pager: a limited list, or all of them.
    $this->assertSame('limit', json_decode(HtmlToLayoutBuilder::resourceViewParams('', 10), TRUE)['display']);
    $this->assertSame('all', json_decode(HtmlToLayoutBuilder::resourceViewParams('', 0, 'field_publish_date:DESC', TRUE), TRUE)['display']);
  }

  /**
   * Green Chemistry: Yale University Courses is a views accordion of pages.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::viewListMode
   */
  public function testViewsAccordionOfPagesIsAnAccordion(): void {
    $courses = ['style_plugin' => 'views_accordion', 'row_plugin' => 'fields'];
    $this->assertSame('accordion', HtmlToLayoutBuilder::viewListMode($courses, 'page'));
    // The same type's other Views pages (/education/high-school) stay cards.
    $this->assertSame('page', HtmlToLayoutBuilder::viewListMode(['style_plugin' => 'default'], 'page'));
    $this->assertSame('page', HtmlToLayoutBuilder::viewListMode([], 'page'));
    // Posts and galleries keep their own list.
    $this->assertSame('post', HtmlToLayoutBuilder::viewListMode($courses, 'post'));
    $this->assertSame('galleries', HtmlToLayoutBuilder::viewListMode($courses, 'galleries'));
  }

  /**
   * Green Chemistry /partners/partners-at-yale: each professor's blurb.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::viewItemText
   */
  public function testViewsListBodyIsTheCardText(): void {
    $partners = [
      'fields' => [
        'title' => ['field' => 'title', 'exclude' => 0],
        'body' => ['field' => 'body', 'type' => 'text_default', 'exclude' => 0],
        'field_website' => ['field' => 'field_website', 'type' => 'link_url', 'exclude' => 0],
      ],
    ];
    $body = "<p>is examining organic, medicinal, and computational chemistry to simulate reactions &amp; computer-aided drug discoveries.</p>\n";
    $this->assertSame('<p>is examining organic, medicinal, and computational chemistry to simulate reactions &amp; computer-aided drug discoveries.</p>', HtmlToLayoutBuilder::viewItemText($partners, $body));
    // A trimmed formatter shows the summary when there is one.
    $trimmed = ['fields' => ['body' => ['field' => 'body', 'type' => 'text_summary_or_trimmed', 'exclude' => 0]]];
    $this->assertSame('<p>Short summary.</p>', HtmlToLayoutBuilder::viewItemText($trimmed, $body, '<p>Short summary.</p>'));
    $this->assertStringStartsWith('<p>is examining', HtmlToLayoutBuilder::viewItemText($trimmed, $body, ''));
    // A long body is cut at a sentence end.
    $long = '<p>' . str_repeat('This sentence is about green chemistry research. ', 20) . '</p>';
    $text = HtmlToLayoutBuilder::viewItemText($partners, $long);
    $this->assertLessThanOrEqual(607, mb_strlen($text));
    $this->assertStringEndsWith('research.</p>', $text);
    // No body field shown, or the body excluded: no text.
    $this->assertSame('', HtmlToLayoutBuilder::viewItemText(['fields' => ['title' => ['field' => 'title']]], $body));
    $this->assertSame('', HtmlToLayoutBuilder::viewItemText(['fields' => ['body' => ['field' => 'body', 'exclude' => 1]]], $body));
  }

  /**
   * Green Chemistry /about's boxed lists and the homepage's icon tiles.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::collectionTextHtml
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::collectionLinkHref
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FieldShown::shown
   */
  public function testFieldCollectionItemsReadAsText(): void {
    // "Our Objectives": a header, then the box's lines.
    $this->assertSame('<h3>Prepare a diverse next generation</h3>', D7Context::collectionTextHtml(['Prepare a diverse next generation'], TRUE));
    $this->assertSame('<ul><li>Education Materials</li><li>Courses</li><li>Training Trainers</li><li>Graduate Workshops</li><li>Faculty Training</li></ul>',
      D7Context::collectionTextHtml(['Education Materials', 'Courses', 'Training Trainers', 'Graduate Workshops', 'Faculty Training'], FALSE));
    // One plain value that isn't a heading is a paragraph; HTML stays.
    $this->assertSame('<p>Basic Research</p>', D7Context::collectionTextHtml(['Basic Research'], FALSE));
    $this->assertSame('<p>A <em>short</em> description.</p>', D7Context::collectionTextHtml(['<p>A <em>short</em> description.</p>', ' '], FALSE));
    $this->assertSame('', D7Context::collectionTextHtml(['', ' '], TRUE));
    // The tiles' links: bare site paths get a slash.
    $this->assertSame('/node/336', D7Context::collectionLinkHref('node/336'));
    $this->assertSame('/outreach-and-policy', D7Context::collectionLinkHref('outreach-and-policy'));
    $this->assertSame('https://www.yale.edu', D7Context::collectionLinkHref('https://www.yale.edu'));
    $this->assertSame('mailto:a@yale.edu', D7Context::collectionLinkHref('mailto:a@yale.edu'));
    $this->assertSame('/about', D7Context::collectionLinkHref('/about'));
    // The tile's icon is a CSS class, not text.
    $this->assertFalse(FieldShown::shown(['display' => ['default' => ['type' => 'cssclass_formatter']]]));
    $this->assertFalse(FieldShown::shown(['display' => ['default' => ['type' => 'hidden']]]));
    $this->assertTrue(FieldShown::shown(['display' => ['default' => ['type' => 'field_collection_fields']]]));
  }

}
