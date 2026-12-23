<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from the crashes in the 301-site scale run (2026-10-30).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class ScaleRunCrashesTest extends UnitTestCase {

  /**
   * The text blocks splitHtml() makes, whitespace collapsed.
   */
  private static function text(string $html): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Seven sites: a lone ®, § or † in <sup> threw a TypeError in count().
   *
   * The nbsp in trim()'s character list took a byte off those characters,
   * preg_split() then failed on the invalid UTF-8 and returned FALSE.
   * Snippets from yalesite114, gentnerlab-yale-edu and yalesite621.
   *
   * @covers ::splitHtml
   */
  public function testSymbolInSupDoesNotCrash(): void {
    $html = self::text('<p>Prepare for the <a href="https://students-residents.aamc.org/taking-mcat-exam">MCAT<sup>&reg;</sup> exam</a> early.</p>'
      . '<ul><li><span>K. Schilling,<sup>&sect;</sup> D.R. Gentner,<sup>&sect;</sup> L. Wilen</span></li></ul>'
      . '<div>Chen, Y.<sup><span>&dagger;</span></sup>; Jiao, Z.<sup><span>&dagger;</span></sup></div>'
      . '<p><sup>Voilà, the whole note in small type</sup></p>');
    $this->assertStringContainsString('MCAT<sup>®</sup> exam', $html);
    $this->assertStringContainsString('Schilling,<sup>§</sup> D.R. Gentner,<sup>§</sup>', $html);
    $this->assertStringContainsString('Chen, Y.<sup><span>†</span></sup>; Jiao, Z.<sup><span>†</span></sup>', $html);
    // Prose in <sup> is still unwrapped, and the à survives intact.
    $this->assertStringContainsString('<p>Voilà, the whole note in small type</p>', $html);
    $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
  }

  /**
   * The helper trims whole characters, never single bytes.
   *
   * @covers ::trimSpace
   */
  public function testTrimSpaceKeepsCharactersWhole(): void {
    $this->assertSame('®', HtmlToLayoutBuilder::trimSpace('®'));
    $this->assertSame('§', HtmlToLayoutBuilder::trimSpace("\u{a0}§ "));
    $this->assertSame('Voilà †', HtmlToLayoutBuilder::trimSpace("\u{a0} Voilà †\u{a0}\n"));
    $this->assertSame('«quote', HtmlToLayoutBuilder::trimSpace(' «quote', '', 'left'));
    $this->assertSame('  à', HtmlToLayoutBuilder::trimSpace("  à\u{a0}", '', 'right'));
    $this->assertSame('Smith; Jones', HtmlToLayoutBuilder::trimSpace(' ,Smith; Jones;', ',;'));
    $this->assertSame('', HtmlToLayoutBuilder::trimSpace(NULL));
    // Already broken UTF-8 falls back to an ASCII trim instead of failing.
    $this->assertSame("\xff", HtmlToLayoutBuilder::trimSpace(" \xff "));
  }

  /**
   * Yalesite378: a citation used as link text overflowed field_links_title.
   *
   * @covers ::fitLinkTitles
   */
  public function testLongLinkTitlesAreShortened(): void {
    $citation = '2014-02 - American Political Science Review - “Bones of Contention: The Political Economy of Height Inequality.” Awarded the American Political Science Association’s 2015 Heinz Eulau Award for best article published in the American Political Science Review in the previous calendar year';
    $this->assertGreaterThan(255, mb_strlen($citation));
    $cut = [];
    $fields = HtmlToLayoutBuilder::fitLinkTitles([
      'field_links' => [
        ['uri' => 'http://journals.cambridge.org/action/displayAbstract?aid=9175191', 'title' => $citation],
        ['uri' => 'https://example.yale.edu', 'title' => 'Short one'],
      ],
      'field_link' => ['uri' => 'https://example.yale.edu', 'title' => str_repeat('é', 300)],
      'field_heading' => ['value' => str_repeat('x', 300), 'format' => 'heading_html'],
    ], $cut);
    $title = $fields['field_links'][0]['title'];
    $this->assertLessThanOrEqual(255, mb_strlen($title));
    $this->assertStringStartsWith('2014-02 - American Political Science Review', $title);
    $this->assertStringEndsWith('…', $title);
    $this->assertSame('Short one', $fields['field_links'][1]['title']);
    $this->assertSame(255, mb_strlen($fields['field_link']['title']));
    // Only link titles are touched.
    $this->assertSame(300, strlen($fields['field_heading']['value']));
    $this->assertSame([$citation, str_repeat('é', 300)], $cut);
  }

  /**
   * Yalesite833: a PDF named after a whole citation overflowed file_managed.uri.
   *
   * @covers ::fitFileUri
   * @covers ::fileUrlPath
   */
  public function testLongFileUrisAreShortened(): void {
    $uri = 'public://d7/files/[Publications of the Center for Middle Eastern Studies] Alexandre A_ Bennigsen, S_ Enders Wimbush - Muslim National Communism in the Soviet Union_ A Revolutionary Strategy for the Colonial World (1980, University Of Chicago Press) - lib (1).pdf';
    $this->assertGreaterThan(255, mb_strlen($uri));
    $fitted = HtmlToLayoutBuilder::fitFileUri($uri);
    $this->assertLessThanOrEqual(255, mb_strlen($fitted));
    $this->assertGreaterThan(241, mb_strlen($fitted));
    $this->assertStringStartsWith('public://d7/files/[Publications of the Center', $fitted);
    $this->assertMatchesRegularExpression('/-[0-9a-f]{8}\.pdf$/', $fitted);
    // Same name, same result; a different long name gets a different file.
    $this->assertSame($fitted, HtmlToLayoutBuilder::fitFileUri($uri));
    $this->assertNotSame($fitted, HtmlToLayoutBuilder::fitFileUri(str_replace('1980', '1981', $uri)));
    // Loop round 7 (wggc): a PDF leaves room for its ".jpg" preview image.
    $this->assertLessThanOrEqual(255, mb_strlen($fitted . '.jpg'));
    $pdf255 = 'public://d7/files/' . str_repeat('a', 233) . '.pdf';
    $this->assertSame(255, mb_strlen($pdf255));
    $this->assertLessThanOrEqual(251, mb_strlen(HtmlToLayoutBuilder::fitFileUri($pdf255)));
    $jpg255 = 'public://d7/files/' . str_repeat('a', 233) . '.jpg';
    $this->assertSame($jpg255, HtmlToLayoutBuilder::fitFileUri($jpg255));
    // Short ones are left alone.
    $this->assertSame('public://d7/files/cv.pdf', HtmlToLayoutBuilder::fitFileUri('public://d7/files/cv.pdf'));
    $this->assertSame('/sites/default/files/d7/files/My%20CV%20%5B2024%5D.pdf', HtmlToLayoutBuilder::fileUrlPath('public://d7/files/My CV [2024].pdf'));
  }

}
