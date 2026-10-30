<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for regressions the same-pages regrade found (2026-10-30).
 *
 * Each one is real D7 content (trimmed) that one of the week's new rules
 * made worse. The rule now backs off and leaves the content as it was.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class RegradeFixesTest extends UnitTestCase {

  /**
   * Yalesite39 /2021-scholars-day as D7 has it (trimmed to 3 posters).
   */
  private static function scholarsDay(): string {
    $f = static fn(string $file, string $title): string => '<a href="/sites/default/files/files/' . $file . '">' . $title . '</a>';
    $talk = static fn(string $kind, string $who, string $title): string => '<p><strong>' . $kind . ' Presentation: </strong>' . $f($who . '_bio.pdf', $who . ', MSN, RN') . '<br />'
      . '<strong>Title:&nbsp;</strong><em>&ldquo;' . $f($who . '_slides.pptx', $title) . '&rdquo;</em></p>';
    $poster = static fn(string $who, string $title): string => '<hr /><p>&nbsp;</p>'
      . '<p><img alt="" src="/sites/default/files/images/' . $who . '_PPTposter.png" style="width:560px; height:372px" /></p>'
      . '<p><strong>Title:&nbsp;</strong><span>&quot;</span>' . $f($who . '_PPTposter.pdf', $title) . '<span>&quot;</span></p>'
      . '<p><strong>Authors:</strong>&nbsp;<strong>' . $who . ', MSN</strong>; Joan A. Kearney, PhD, APRN, FAAN</p>'
      . '<p><strong>Contact: </strong>' . strtolower($who) . '@yale.edu</p>';
    return '<h3><em>Making a Difference Through Scholarship</em></h3>'
      . '<div><strong>MSN, DNP, PhD &amp; Post Doc Presentations</strong></div><div>'
      . $talk('Postdoc', 'Wilpers', 'The Parental Journey of Fetal Care')
      . $talk('PhD', 'Hwang', 'Sleep in Young Women with Breast Cancer')
      . $talk('DNP', 'Pavlovsky', 'A Nurse-Led Telephonic COPD Self-Management Program')
      . $talk('DNP', 'Yolo', 'Preventing Hospital Readmission in the Sepsis Patient')
      . '<hr /><p><strong>Virtual Poster Display</strong></p><p>&nbsp;</p>'
      . '<div><iframe src="https://www.youtube.com/embed/tCf9Bqbwgxo" width="560px"></iframe></div>'
      . '<p><strong>Title: </strong>&ldquo;' . $f('Breazeale.pdf', 'Symptom Cluster Profiles') . '&rdquo;</p>'
      . '<p><strong>Authors:</strong> Stephen Breazeale, MSN, CNRP; Susan G. Dorsey, PhD, RN, FAAN</p>'
      . '<p><strong>Contact: </strong>stephen.breazeale@yale.edu</p>'
      . $poster('Christen', 'Addressing Nursing Retention')
      . $poster('Condon', 'Intergenerational Transmission of Toxic Stress')
      . $poster('Flaherty', 'Parenting Experiences and Outcomes')
      . '</div>';
  }

  /**
   * Yalesite39 Scholars' Day: posters with images, authors and contacts stay.
   *
   * The groups rule took each "Title:" line as a document and left the
   * images, authors and contacts behind; it named each talk "DNP
   * Presentation" and lost the presenter.
   *
   * @covers ::documentGroupsPlan
   * @covers ::documentListPlan
   */
  public function testPostersWithImagesAndAuthorsStayAsTheyWere(): void {
    $this->assertNull(HtmlToLayoutBuilder::documentGroupsPlan(self::scholarsDay()));
    $this->assertNull(HtmlToLayoutBuilder::documentListPlan(self::scholarsDay()));
  }

  /**
   * Two labeled links on one line aren't one document in two versions.
   *
   * @covers ::documentGroupsPlan
   */
  public function testLabeledTwoLinkLinesAreNotOneDocument(): void {
    $line = static fn(string $who): string => '<p>Presenter: <a href="/sites/default/files/files/' . $who . '_bio.pdf">' . $who . '</a><br />Title: <a href="/sites/default/files/files/' . $who . '.pptx">Talk by ' . $who . '</a></p>';
    $pdf = static fn(int $i): string => '<p><a href="/sites/default/files/files/doc' . $i . '.pdf">Document ' . $i . '</a></p>';
    // The talks group has no items, so only one heading has 2+ documents.
    $html = '<h2>Talks</h2>' . $line('Wilpers') . $line('Hwang') . '<h2>Forms</h2>' . $pdf(1) . $pdf(2);
    $this->assertNull(HtmlToLayoutBuilder::documentGroupsPlan($html));
    // Separators between the files still make one item (Hebrew's poem).
    $two = static fn(int $i): string => '<p>Poem ' . $i . ': <a href="/sites/default/files/files/t' . $i . '.pdf">typed</a>, <a href="/sites/default/files/files/h' . $i . '.pdf">handwritten</a></p>';
    $plan = HtmlToLayoutBuilder::documentGroupsPlan('<h2>Poems</h2>' . $two(1) . $two(2) . '<h2>Forms</h2>' . $pdf(1) . $pdf(2));
    $this->assertSame(['Poem 1', 'Poem 2'], array_column($plan['groups'][0]['entries'], 'title'));
  }

  /**
   * Instrumentation: a wide logo stays put; the footer crops logos square.
   *
   * D7's homepage sidebar block 3 as stored.
   *
   * @covers ::footerLogos
   */
  public function testWideLogoStaysOutOfTheSquareFooterSlot(): void {
    $html = '<p><a href="http://wlab.yale.edu"><img alt="Wright Lab logo" src="/sites/default/files/images/2-Line-small.png" style="width:251px; height:58px" /></a></p>';
    $found = HtmlToLayoutBuilder::footerLogos($html, 'instrumentation.yale.edu');
    $this->assertSame([], $found['logos']);
    $this->assertSame($html, $found['html']);
    // No size in the markup: the file's own size decides.
    $bare = '<p><a href="http://wlab.yale.edu"><img alt="Wright Lab logo" src="/sites/default/files/images/2-Line-small.png" /></a></p>';
    $this->assertSame([], HtmlToLayoutBuilder::footerLogos($bare, 'x.yale.edu', static fn() => [251, 58])['logos']);
    $this->assertCount(1, HtmlToLayoutBuilder::footerLogos($bare, 'x.yale.edu', static fn() => [300, 280])['logos']);
    // No size anywhere: it stays.
    $this->assertSame([], HtmlToLayoutBuilder::footerLogos($bare, 'x.yale.edu', static fn() => NULL)['logos']);
    // Yscscicomm's portrait logo (800x1079) is near enough to square.
    $tall = '<p><img alt="" src="/sites/default/files/images/YSC-logo_v2.png" style="width: 800px; height: 1079px; margin: 10px;" /></p>';
    $this->assertCount(1, HtmlToLayoutBuilder::footerLogos($tall, 'yscscicomm.sites.yale.edu')['logos']);
  }

  /**
   * Yscscicomm: the sidebar logo's block title (its tagline) stays.
   *
   * D7 block 1 as placed on the front page: title "Graduate students and
   * postdoctoral fellows communicate science.", body the YSC logo only.
   *
   * @covers ::footerLogos
   * @covers ::keepsTitleAfterLogos
   */
  public function testTaglineStaysWhenItsLogoGoesToTheFooter(): void {
    $body = "<p><img alt=\"\" src=\"/sites/default/files/images/YSC-logo_v2.png\" style=\"width: 800px; height: 1079px; margin: 10px;\" /></p>\r\n";
    $found = HtmlToLayoutBuilder::footerLogos($body, 'yscscicomm.sites.yale.edu');
    $this->assertCount(1, $found['logos']);
    $this->assertSame('', $found['html']);
    $this->assertTrue(HtmlToLayoutBuilder::keepsTitleAfterLogos('Graduate students and postdoctoral fellows communicate science.'));
    // An untitled logo block has nothing left to show.
    $this->assertFalse(HtmlToLayoutBuilder::keepsTitleAfterLogos(''));
    $this->assertFalse(HtmlToLayoutBuilder::keepsTitleAfterLogos('&nbsp;'));
  }

  /**
   * Yalesite801 fellows: name lines became people, their bios didn't.
   *
   * The detector's plan for /presidential-visiting-fellows-2021-22 (4
   * people, "Name<br>Department", bios in the paragraphs after) listed 15
   * bio paragraphs it couldn't place between the people.
   *
   * @covers ::peoplePlanDropsBios
   */
  public function testPeoplePageWhoseBiosDidNotParseStays(): void {
    $person = static fn(string $name, string $dept): array => ['name' => $name, 'title' => $dept, 'email' => NULL, 'phone' => NULL, 'photo' => 'https://ling.yale.edu/x.jpg', 'bio' => '', 'affiliation' => 'Current'];
    $bio = static fn(string $start): string => mb_substr($start . str_repeat(' is a scholar whose research and teaching span several fields and who has published widely.', 3), 0, 160);
    $plan = [
      'kind' => 'people',
      'entries' => [
        $person('Roslyn Burns', 'Linguistics Department'),
        $person('Joshua Chambers-Letson', 'Theater and Performance Studies'),
        $person('Anjanette Chan Tack', 'Sociology'),
        $person('Brandon Terry', 'Political Science'),
      ],
      'misses' => [$bio('Roslyn'), $bio('Joshua Chambers-Letson'), $bio('He is the author of After the Party'), $bio('Anjanette Chan Tack'), 'Fall 2021', $bio('Brandon Terry')],
    ];
    $this->assertTrue(HtmlToLayoutBuilder::peoplePlanDropsBios($plan));
    // A people page whose stray lines are short (a group note) still builds.
    $misses = $plan['misses'];
    $plan['misses'] = ['Fall 2021', 'On leave', $bio('Our fellows meet monthly')];
    $this->assertFalse(HtmlToLayoutBuilder::peoplePlanDropsBios($plan));
    // People who got their bios keep their cards, long stray lines or not.
    $plan['misses'] = $misses;
    $plan['entries'] = array_map(static fn($e) => ['bio' => '<p>' . $bio($e['name']) . '</p>'] + $e, $plan['entries']);
    $this->assertFalse(HtmlToLayoutBuilder::peoplePlanDropsBios($plan));
    // Citation plans never back off here.
    $this->assertFalse(HtmlToLayoutBuilder::peoplePlanDropsBios(['kind' => 'citations', 'entries' => [], 'misses' => [$bio('a'), $bio('b')]]));
  }

}
