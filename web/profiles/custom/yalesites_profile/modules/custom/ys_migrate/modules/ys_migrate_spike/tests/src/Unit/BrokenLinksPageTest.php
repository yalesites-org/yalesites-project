<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * The unpublished "Migration: broken links" page (node-shortlinks ruling).
 *
 * Michael (open-calls board and chat, 2026-10-29): old /node/N links stay
 * broken and every broken link the hub scan finds is listed on a page on
 * the site, so it shows on a multidev alongside the handoff.
 *
 * @group ys_migrate_spike
 */
class BrokenLinksPageTest extends UnitTestCase {

  /**
   * EEB's scan (batch-2), trimmed: grouped by why each link is broken.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::brokenLinksHtml
   */
  public function testScanGroupsByCause(): void {
    $broken = [
      ['path' => '/courses', 'status' => 404, 'linked_from' => ['/', '/academics'], 'linked_from_count' => 627, 'd7_status' => 200, 'cause' => 'migration'],
      ['path' => '/node/1256', 'status' => 404, 'linked_from' => ['/resources'], 'linked_from_count' => 1, 'd7_status' => 200, 'cause' => 'migration'],
      ['path' => '/old-forms', 'status' => 404, 'linked_from' => ['/forms'], 'linked_from_count' => 1, 'd7_status' => 404, 'cause' => 'inherited'],
      ['path' => '/broken', 'status' => 'error page', 'linked_from' => [], 'linked_from_count' => 0],
    ];
    $this->assertSame(
      '<p>This page is for the site team, not visitors, and stays unpublished. Our scan on October 29, 2026 checked 412 pages and found 4 links that go nowhere. Fix or remove each one on the pages listed, then delete this page.</p>'
      . '<h2>Old /node/ addresses (1)</h2><p>The old site&#039;s numbered addresses don&#039;t carry over and don&#039;t redirect, on purpose. Point these links at the page&#039;s new address.</p>'
      . '<ul><li><code>/node/1256</code> (404). Linked from <a href="/resources">/resources</a></li></ul>'
      . '<h2>Pages that didn&#039;t come over (1)</h2><p>The old site has a page at these addresses. Rebuild the page, or point the links somewhere else.</p>'
      . '<ul><li><code>/courses</code> (404) (<a href="https://eeb.yale.edu/courses">on the old site</a>). Linked from <a href="/">/</a>, <a href="/academics">/academics</a> and 625 more</li></ul>'
      . '<h2>Already broken on the old site (1)</h2><p>These went nowhere on the old site too.</p>'
      . '<ul><li><code>/old-forms</code> (404). Linked from <a href="/forms">/forms</a></li></ul>'
      . '<h2>Not checked against the old site (1)</h2><ul><li><code>/broken</code> (error page)</li></ul>',
      HtmlToLayoutBuilder::brokenLinksHtml($broken, 412, 'October 29, 2026', 'eeb.yale.edu'));
  }

  /**
   * A clean scan still makes the page, saying so.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::brokenLinksHtml
   */
  public function testCleanScan(): void {
    $this->assertSame('<p>This page is for the site team, not visitors, and stays unpublished. Our scan on October 29, 2026 checked 1 page and found no broken links. You can delete this page.</p>',
      HtmlToLayoutBuilder::brokenLinksHtml([], 1, 'October 29, 2026'));
    $this->assertSame('Migration: broken links', HtmlToLayoutBuilder::BROKEN_LINKS_TITLE);
    $this->assertSame('/migration-broken-links', HtmlToLayoutBuilder::BROKEN_LINKS_PATH);
  }

}
