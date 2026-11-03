<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExternalRedirect;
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

}
