<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\BlockGaps;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Block playbook gap rules (overnight Dec 15, yalesites-org/d7-migration#12).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\BlockGaps
 */
class BlockGapsTest extends UnitTestCase {

  /**
   * Heading questions with answers become one Accordion; text around stays.
   *
   * @covers ::faqSplit
   */
  public function testHeadingQuestionsBecomeAnAccordion(): void {
    $html = '<p>Intro line.</p><h3>When is the deadline?</h3><p>February 3.</p>'
      . '<h3>Is it in person?</h3><p>No.</p><p>It is online.</p>'
      . '<h3>How do I apply?</h3><p>Use the <a href="/apply">form</a>.</p><h2>Contact</h2><p>Email us.</p>';
    $parts = BlockGaps::faqSplit($html);
    $this->assertSame(['text', 'accordion', 'text'], array_column($parts, 'type'));
    $this->assertSame('<p>Intro line.</p>', $parts[0]['html']);
    $this->assertSame(['When is the deadline?', 'Is it in person?', 'How do I apply?'], array_column($parts[1]['items'], 'heading'));
    $this->assertSame('<p>No.</p><p>It is online.</p>', $parts[1]['items'][1]['html']);
    $this->assertStringContainsString('<h2>Contact</h2>', $parts[2]['html']);
  }

  /**
   * Q: and A: paragraphs; the prefixes go, the words stay.
   *
   * @covers ::faqSplit
   */
  public function testQaParagraphs(): void {
    $html = '<p>Q: Where should I live?</p><p>A: Yale dorms.</p><p>Q: What does it cost?</p><p>A: It varies.</p><p>Q: Can I bring a car?</p><p>A: Parking is limited.</p>';
    $parts = BlockGaps::faqSplit($html);
    $this->assertSame(['accordion'], array_column($parts, 'type'));
    $this->assertSame('Where should I live?', $parts[0]['items'][0]['heading']);
    $this->assertSame('<p>Yale dorms.</p>', $parts[0]['items'][0]['html']);
  }

  /**
   * Bold-only question paragraphs count; bold lead-ins inside a sentence don't.
   *
   * @covers ::faqSplit
   */
  public function testBoldQuestions(): void {
    $html = '<p><strong>Who is eligible?</strong></p><p>Faculty.</p><p><strong>How long?</strong></p><p>One term.</p><p><strong>Who pays?</strong></p><p>The school.</p>';
    $this->assertSame(['accordion'], array_column(BlockGaps::faqSplit($html), 'type'));
    $lead = '<p><strong>Who is eligible?</strong> Faculty.</p><p><strong>How long?</strong> One term.</p><p><strong>Who pays?</strong> The school.</p>';
    $this->assertNull(BlockGaps::faqSplit($lead));
  }

  /**
   * Interviews, short runs and questions with no answers stay text.
   *
   * @covers ::faqSplit
   */
  public function testNotAnFaq(): void {
    $interview = '<p>YOUNG: How many?</p><p>PALMER: Fifty.</p><p>YOUNG: Really?</p><p>PALMER: Yes.</p><p>YOUNG: Why?</p><p>PALMER: Because.</p>';
    $this->assertNull(BlockGaps::faqSplit($interview));
    $two = '<h3>Why?</h3><p>Because.</p><h3>How?</h3><p>Like this.</p>';
    $this->assertNull(BlockGaps::faqSplit($two));
    $bare = '<h3>Why?</h3><h3>How?</h3><h3>When?</h3>';
    $this->assertNull(BlockGaps::faqSplit($bare));
    // One FAQ uses one style: h3 questions broken by an h4 question.
    $mixed = '<h3>One?</h3><p>a</p><h4>Two?</h4><p>b</p><h3>Three?</h3><p>c</p>';
    $this->assertNull(BlockGaps::faqSplit($mixed));
    // Interviews with bold questions: a speaker label on the questions or answers.
    $labeled = '<p><strong>YNM: Why nursing?</strong></p><p>Dr. Nelson: The Navy.</p><p><strong>YNM: Why Yale?</strong></p><p>Dr. Nelson: The people.</p><p><strong>YNM: What next?</strong></p><p>Dr. Nelson: Research.</p>';
    $this->assertNull(BlockGaps::faqSplit($labeled));
    $answers = '<p><strong>Is this cause for alarm?</strong></p><p>KEETER: Yes.</p><p><strong>Is it the worst ever?</strong></p><p>KEETER: No.</p><p><strong>Why now?</strong></p><p>KEETER: Media.</p>';
    $this->assertNull(BlockGaps::faqSplit($answers));
    // Long conversational questions.
    $long = str_repeat('<h3>' . str_repeat('Can you tell us a little more about how that went for you ', 2) . '?</h3><p>Sure.</p>', 3);
    $this->assertNull(BlockGaps::faqSplit($long));
    // Numbered questions (an interview, a statement, a reading list).
    $numbered = '<h3>1. How did you start?</h3><p>In the lab one summer.</p><h3>2. What changed?</h3><p>The funding came through.</p><h3>3. What next?</h3><p>More fieldwork abroad.</p>';
    $this->assertNull(BlockGaps::faqSplit($numbered));
    // First-person answers.
    $me = '<h3>How did it start?</h3><p>I was a nurse first.</p><h3>Why research?</h3><p>I\'ve always liked questions.</p><h3>What next?</h3><p>I want to teach.</p>';
    $this->assertNull(BlockGaps::faqSplit($me));
    // Mostly link-only answers.
    $links = '<h3>Where are the forms?</h3><p><a href="/f">Forms page</a></p><h3>Where is the map?</h3><p><a href="/m">Campus map</a></p><h3>Who do I call?</h3><p>Call the main office any weekday.</p>';
    $this->assertNull(BlockGaps::faqSplit($links));
    // One short answer doesn't sink a real FAQ.
    $short = '<h3>Who can attend?</h3><p>Any Yale affiliate can register.</p><h3>Will there be prizes?</h3><p>TBD</p><h3>How do I sponsor it?</h3><p>Write to the co-chairs at the address below.</p>';
    $this->assertSame(['accordion'], array_column(BlockGaps::faqSplit($short), 'type'));
  }

  /**
   * A quote next to a plain image pairs; a linked or captioned one doesn't.
   *
   * @covers ::quoteCallouts
   */
  public function testQuoteCallouts(): void {
    $img = ['type' => 'image', 'src' => '/a.jpg', 'alt' => 'Ana', 'caption' => '', 'link' => ''];
    $quote = ['type' => 'quote', 'text' => 'Great program.', 'cite' => 'Ana'];
    $out = BlockGaps::quoteCallouts([$img, $quote]);
    $this->assertSame('quote_callout', $out[0]['type']);
    $this->assertSame('left', $out[0]['position']);
    $this->assertSame('/a.jpg', $out[0]['image']['src']);
    $out = BlockGaps::quoteCallouts([$quote, $img, ['type' => 'text', 'html' => '<p>x</p>']]);
    $this->assertSame(['quote_callout', 'text'], array_column($out, 'type'));
    $this->assertSame('right', $out[0]['position']);
    $linked = ['link' => '/x'] + $img;
    $this->assertSame(['image', 'quote'], array_column(BlockGaps::quoteCallouts([$linked, $quote]), 'type'));
    $captioned = ['caption' => 'Photo by B'] + $img;
    $this->assertSame(['quote', 'image'], array_column(BlockGaps::quoteCallouts([$quote, $captioned]), 'type'));
  }

  /**
   * Only a quote that names its speaker pairs (gap-rules board, 2026-12-16).
   *
   * @covers ::quoteCallouts
   * @covers ::attributionLine
   */
  public function testQuoteCalloutNeedsASpeaker(): void {
    $img = ['type' => 'image', 'src' => '/amber.jpg', 'alt' => 'Amber Griffo', 'caption' => '', 'link' => ''];
    // A linguistics example box: no speaker, stays a pull quote and image.
    $example = ['type' => 'quote', 'text' => '1) a. The Duke of Milan and his more braver daughter.', 'cite' => ''];
    $this->assertSame(['image', 'quote'], array_column(BlockGaps::quoteCallouts([$img, $example]), 'type'));
    $this->assertSame(['quote', 'image'], array_column(BlockGaps::quoteCallouts([$example, $img]), 'type'));
    // Nursing: the name is a dash line under the quote; it moves inside.
    $quote = ['type' => 'quote', 'text' => 'It felt like such a relief.', 'cite' => ''];
    $line = ['type' => 'text', 'html' => '<p><strong>-Amber Griffo, Psychiatric Mental Health Nurse Practitioner program </strong></p>'];
    $rest = ['type' => 'divider'];
    $out = BlockGaps::quoteCallouts([$img, $quote, $line, $rest]);
    $this->assertSame(['quote_callout', 'divider'], array_column($out, 'type'));
    $this->assertSame('Amber Griffo, Psychiatric Mental Health Nurse Practitioner program', $out[0]['cite']);
    // Image on the right: the line comes after the image.
    $out = BlockGaps::quoteCallouts([$quote, $img, ['type' => 'text', 'html' => '<p>&ndash; Amber Griffo</p>']]);
    $this->assertSame(['quote_callout'], array_column($out, 'type'));
    $this->assertSame('Amber Griffo', $out[0]['cite']);
    // A following paragraph that isn't an attribution is left alone.
    $para = ['type' => 'text', 'html' => '<p>Who? The conference is for students and professionals.</p>'];
    $this->assertSame(['image', 'quote', 'text'], array_column(BlockGaps::quoteCallouts([$img, $quote, $para]), 'type'));
    // The last of a row of photos is a photo set, not a headshot.
    $named = ['cite' => 'Ana'] + $quote;
    $this->assertSame(['image', 'image', 'quote'], array_column(BlockGaps::quoteCallouts([$img, $img, $named]), 'type'));
    $this->assertSame(['quote', 'image', 'image'], array_column(BlockGaps::quoteCallouts([$named, $img, $img]), 'type'));
    $two = ['type' => 'text', 'html' => '<p>- Amber</p><p>More text.</p>'];
    $this->assertNull(BlockGaps::attributionLine($two));
    $this->assertNull(BlockGaps::attributionLine(['type' => 'text', 'html' => '<p>-' . str_repeat('x', 200) . '</p>']));
  }

  /**
   * Image shape checks.
   *
   * @covers ::portrait
   * @covers ::portraitish
   */
  public function testShapes(): void {
    $this->assertTrue(BlockGaps::portrait(200, 280));
    $this->assertFalse(BlockGaps::portrait(200, 210));
    $this->assertTrue(BlockGaps::portraitish(200, 200));
    $this->assertFalse(BlockGaps::portraitish(400, 200));
  }

  /**
   * The whole split: a linked gallery stays a Gallery, an FAQ page splits.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testSplitHtmlEndToEnd(): void {
    // Block gaps board (2026-12-19): FAQ pages only, so the title says FAQ.
    $faq = HtmlToLayoutBuilder::splitHtml('<h3>When is the deadline?</h3><p>February 3.</p><h3>Is it in person?</h3><p>No.</p><h3>How do I apply?</h3><p>Online.</p>', 'd7', 'FAQ');
    $this->assertSame(['accordion'], array_column($faq, 'type'));
    $linked = HtmlToLayoutBuilder::splitHtml('<p><a href="/1.jpg"><img src="/1.jpg"></a><a href="/2.jpg"><img src="/2.jpg"></a><a href="/3.jpg"><img src="/3.jpg"></a><a href="/4.jpg"><img src="/4.jpg"></a></p>');
    $this->assertNotContains('media_grid', array_column($linked, 'type'));
    $audio = HtmlToLayoutBuilder::splitHtml('<p>Listen:</p><audio controls src="/sites/default/files/talk.mp3"></audio>');
    $this->assertContains('audio', array_column($audio, 'type'));
  }

}
