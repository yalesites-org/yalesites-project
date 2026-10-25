<?php

declare(strict_types=1);

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ReportPdf;

/**
 * Night-calls board (2026-10-25): news items that are mainly a report PDF.
 *
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ReportPdf
 * @group ys_migrate_spike
 */
class ReportPdfTest extends UnitTestCase {

  /**
   * A short item linking to its report PDF is a report; others aren't.
   *
   * @covers ::href
   */
  public function testHref(): void {
    $this->assertSame('/sites/default/files/annual-report-2025.pdf', ReportPdf::href('Annual Report 2024-2025', '<p>Read our annual report.</p><p><a href="/sites/default/files/annual-report-2025.pdf">Download</a></p>'));
    $this->assertSame('https://x.yale.edu/r.pdf', ReportPdf::href('News from the dean', '<p><a href="https://x.yale.edu/r.pdf">The 2025 report</a></p>'));
    // Andover Newton's report is an Issuu embed, not a PDF link: stays a post.
    $this->assertNull(ReportPdf::href('Annual Report 2024-2025: Now and Next', '<div><iframe src="https://e.issuu.com/embed.html?d=x"></iframe></div>'));
    $this->assertNull(ReportPdf::href('Spring newsletter', '<p><a href="/files/news.pdf">Newsletter</a></p>'));
    $this->assertNull(ReportPdf::href('Annual report', '<p><a href="/a.pdf">One</a> and <a href="/b.pdf">two</a></p>'));
    $this->assertNull(ReportPdf::href('Annual report', '<p><a href="/report">The report</a></p>'));
    $this->assertNull(ReportPdf::href('Annual report', '<p>' . str_repeat('A long article. ', 30) . '<a href="/r.pdf">PDF</a></p>'));
  }

}
