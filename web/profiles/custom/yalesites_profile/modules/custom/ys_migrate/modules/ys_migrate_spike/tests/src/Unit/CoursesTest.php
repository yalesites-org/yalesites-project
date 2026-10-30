<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FrontOnly;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * Fixtures for the courses ruling (Michael, night-calls board 2026-10-25).
 *
 * D7 courses become pages in a "Courses" content collection, one page per
 * course, keeping their URLs.
 *
 * @group ys_migrate_spike
 */
class CoursesTest extends UnitTestCase {

  /**
   * A site with courses maps them to pages; one without maps nothing.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::pageMap
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::pageTypes
   */
  public function testCoursesMapToPages(): void {
    // EALL (yalesite250): 11 published courses.
    $this->assertSame(['course' => 'page'], TypeMap::pageMap(['page' => 40, 'news' => 12, 'course' => 11]));
    $this->assertSame([], TypeMap::pageMap(['page' => 40, 'course_schedule' => 3]));
    $map = ['news' => 'post', 'staff' => 'profile', 'course' => 'page'];
    $this->assertSame(['course'], TypeMap::pageTypes($map));
    $this->assertSame([], TypeMap::pageTypes(['news' => 'post']));
  }

  /**
   * Course nodes come over through the pages migration, not just the front.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FrontOnly::keep
   */
  public function testCourseRowsAreKept(): void {
    $this->assertTrue(FrontOnly::keep('course', '145', '', ['course']));
    $this->assertTrue(FrontOnly::keep('page', '12', ''));
    // Changlab's slides stay out unless one is the front node.
    $this->assertFalse(FrontOnly::keep('slideshow', '7', '', ['course']));
    $this->assertTrue(FrontOnly::keep('slideshow', '7', '7', ['course']));
  }

  /**
   * The landing page takes D7's course list path: the shortest one.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::coursesRootOrder
   */
  public function testCoursesRootPath(): void {
    // EEB (yalesite254): /courses with /courses/undergraduate and
    // /courses/graduate under it.
    $this->assertSame(['courses', 'courses/graduate', 'courses/undergraduate'],
      D7Context::coursesRootOrder(['courses/undergraduate', '/courses/graduate', 'courses', 'courses']));
    // CIE (yalesite695): its list lives at /education/course-list.
    $this->assertSame(['courses', 'education/course-list'], D7Context::coursesRootOrder(['education/course-list', 'courses']));
    $this->assertSame([], D7Context::coursesRootOrder(['', '/']));
  }

  /**
   * The landing page lists every course, grouped like D7's list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::courseListHtml
   */
  public function testCourseListGroupsByCourseType(): void {
    // EEB-like: "Course Type" groups in D7's allowed-values order.
    $courses = [
      ['title' => 'EEB 255 Invertebrates I', 'path' => 'courses/eeb-255', 'group' => 'Undergraduate'],
      ['title' => 'EEB 1105 Field Ecology', 'path' => 'courses/eeb-1105', 'group' => 'Undergraduate'],
      ['title' => 'EEB 220 General Ecology', 'path' => '/courses/eeb-220', 'group' => 'Undergraduate'],
      ['title' => 'EEB 500 Graduate Seminar', 'path' => 'courses/eeb-500', 'group' => 'Graduate'],
      ['title' => 'EEB 999 Special Topics & Methods', 'path' => 'courses/eeb-999', 'group' => ''],
    ];
    $this->assertSame(
      '<h2>Undergraduate</h2><ul>'
      . '<li><a href="/courses/eeb-220">EEB 220 General Ecology</a></li>'
      . '<li><a href="/courses/eeb-255">EEB 255 Invertebrates I</a></li>'
      . '<li><a href="/courses/eeb-1105">EEB 1105 Field Ecology</a></li></ul>'
      . '<h2>Graduate</h2><ul><li><a href="/courses/eeb-500">EEB 500 Graduate Seminar</a></li></ul>'
      . '<h2>Other courses</h2><ul><li><a href="/courses/eeb-999">EEB 999 Special Topics &amp; Methods</a></li></ul>',
      D7Context::courseListHtml($courses, ['Undergraduate', 'Graduate']));
  }

  /**
   * One group (or none): a plain list, no heading.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::courseListHtml
   */
  public function testCourseListWithoutGroups(): void {
    // EALL (yalesite250), trimmed: no course types set.
    $courses = [
      ['title' => 'JAPN 708 Early Modern Japanese Literature', 'path' => 'courses/japn-708-early-modern-japanese-literature', 'group' => ''],
      ['title' => 'EALL 203/503/LITR 197 The Tale of Genji', 'path' => 'courses/eall-203503litr-197-tale-genji', 'group' => ''],
    ];
    $this->assertSame('<ul><li><a href="/courses/eall-203503litr-197-tale-genji">EALL 203/503/LITR 197 The Tale of Genji</a></li>'
      . '<li><a href="/courses/japn-708-early-modern-japanese-literature">JAPN 708 Early Modern Japanese Literature</a></li></ul>',
      D7Context::courseListHtml($courses));
    $this->assertSame('', D7Context::courseListHtml([]));
  }

  /**
   * Course type groups read the list value, or the term name for a tid.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::courseTypeGroupQuery
   */
  public function testCourseTypeGroupQuery(): void {
    // List field (eeb): reads the stored value.
    $query = D7Context::courseTypeGroupQuery(['field_course_type_value']);
    $this->assertStringStartsWith('SELECT field_course_type_value FROM {field_data_field_course_type}', $query);
    $this->assertStringNotContainsString('taxonomy_term_data', $query);
    // Value wins when both columns exist.
    $this->assertSame($query, D7Context::courseTypeGroupQuery(['field_course_type_tid', 'field_course_type_value']));

    // Term reference: joins the tid to the term's name.
    $query = D7Context::courseTypeGroupQuery(['field_course_type_tid']);
    $this->assertStringStartsWith('SELECT t.name FROM {field_data_field_course_type} f', $query);
    $this->assertStringContainsString('INNER JOIN {taxonomy_term_data} t ON t.tid = f.field_course_type_tid', $query);
    $this->assertStringContainsString(':n', $query);
    // A tid with no term table can't be named.
    $this->assertFalse(D7Context::courseTypeGroupQuery(['field_course_type_tid'], FALSE));

    // Neither column (or no table): no grouping.
    $this->assertFalse(D7Context::courseTypeGroupQuery([]));
    $this->assertFalse(D7Context::courseTypeGroupQuery(['entity_id', 'delta']));
  }

}
