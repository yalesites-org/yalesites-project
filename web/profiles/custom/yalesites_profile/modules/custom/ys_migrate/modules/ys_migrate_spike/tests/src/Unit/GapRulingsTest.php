<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's gap board (2026-10-30).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class GapRulingsTest extends UnitTestCase {

  /**
   * Jetzlab's homepage news block: blank block title, view titled "Lab News".
   *
   * @covers ::listHeading
   */
  public function testHomepageListKeepsTheD7Heading(): void {
    $this->assertSame('Lab News', HtmlToLayoutBuilder::listHeading('', 'Lab News'));
    // The block's own title wins over the view's.
    $this->assertSame('Upcoming Seminars', HtmlToLayoutBuilder::listHeading('Upcoming Seminars', 'Calendar'));
    // Hidden on D7 stays hidden; no title anywhere means no heading.
    $this->assertSame('<none>', HtmlToLayoutBuilder::listHeading('<none>', 'Lab News'));
    $this->assertSame('', HtmlToLayoutBuilder::listHeading('', ''));
  }

  /**
   * A views display overrides the default title, or inherits it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::displayTitle
   */
  public function testViewDisplayTitle(): void {
    $this->assertSame('Lab News', D7Context::displayTitle(['title' => 'Lab News'], []));
    $this->assertSame('News & Notes', D7Context::displayTitle(['title' => 'Lab News'], ['title' => 'News &amp; Notes']));
    $this->assertSame('', D7Context::displayTitle(['title' => 'Lab News'], ['title' => '']));
    $this->assertSame('', D7Context::displayTitle([], []));
  }

  /**
   * Fore's Mailchimp embed, ypps' Constant Contact form, archaeology's Mailman.
   *
   * @covers ::newsletterService
   * @covers ::splitHtml
   */
  public function testPastedSignupFormLeavesAPlaceholder(): void {
    $fore = '<h2>Monthly Email Newsletter Sign Up</h2><div id="mc_embed_signup"><form action="//yale.us15.list-manage.com/subscribe/post?u=5da4&amp;id=2c4a" method="post" id="mc-embedded-subscribe-form" name="mc-embedded-subscribe-form" class="validate"><label>Email Address</label><input type="email" name="EMAIL"><input type="submit" value="Subscribe"></form></div><p>Thanks for reading.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($fore);
    $types = array_column($parts, 'type');
    $this->assertContains('newsletter_form', $types);
    $form = $parts[array_search('newsletter_form', $types, TRUE)];
    $this->assertSame('Mailchimp', $form['service']);
    // The heading and the text after it still come over.
    $this->assertStringContainsString('Monthly Email Newsletter Sign Up', $parts[0]['html']);
    $this->assertStringContainsString('Thanks for reading.', end($parts)['html']);
    $this->assertStringContainsString('posts to yale.us15.list-manage.com', HtmlToLayoutBuilder::newsletterReport('Mailchimp', $form['action']));

    $service = static function (string $html): ?string {
      $doc = new \DOMDocument();
      @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
      return HtmlToLayoutBuilder::newsletterService($doc->getElementsByTagName('form')->item(0));
    };
    $this->assertSame('Constant Contact', $service('<form action="/subscribe" method="post" id="constant-contact-signup-form"></form>'));
    $this->assertSame('Mailman', $service('<form action="http://mailman.yale.edu/mailman/subscribe/Brownbag-list" method="POST"></form>'));
    $this->assertSame('signup', $service('<form action="/Subscribe/Home/SubscribeChangeGroupForm" id="UnsubscribeEmail-form" method="post"></form>'));
    // Search forms and webforms aren't signup forms.
    $this->assertNull($service('<form class="search-form" action="/subscribe" id="search-block-form"></form>'));
    $this->assertNull($service('<form action="/send-us-your-feedback" id="webform-client-form-58" class="webform-client-form"></form>'));
  }

}
