<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * Fixtures from Michael's open-calls board (2026-10-29).
 *
 * @group ys_migrate_spike
 */
class OpenCallsTest extends UnitTestCase {

  /**
   * Babysitting-tutoring's student 'profile' type is left out, with a note.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::leftOut
   */
  public function testLeftOutTypeGetsAHandoffNote(): void {
    $types = ['page' => 12, 'profile' => 1341, 'jobs' => 9, 'webform' => 2];
    $override = ['leave_out_types' => ['profile' => 'student babysitter and tutor profiles with their contact details']];
    $this->assertSame([
      'profile' => 'Left out on purpose: D7 content type "profile" (1341 published, student babysitter and tutor profiles with their contact details). Talk to the owner first.',
    ], TypeMap::leftOut($types, $override));
  }

  /**
   * No override, or an override for a type the site doesn't have: nothing.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::leftOut
   */
  public function testOtherSitesLeaveNothingOut(): void {
    $types = ['page' => 12, 'profile' => 40];
    $this->assertSame([], TypeMap::leftOut($types, []));
    $this->assertSame([], TypeMap::leftOut($types, ['banner_heading' => 'Information, Advocacy, Support']));
    $this->assertSame([], TypeMap::leftOut($types, ['leave_out_types' => ['person' => 'students']]));
  }

  /**
   * An Andover Newton webform: fields and recipients, worded for the owner.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::webformNote
   */
  public function testWebformNoteListsFieldsAndRecipients(): void {
    // Andover Newton node 750 (an RSVP form), trimmed.
    $components = [
      ['cid' => 1, 'name' => 'Email', 'type' => 'email', 'required' => 1],
      ['cid' => 2, 'name' => 'First Name', 'type' => 'textfield', 'required' => 0],
      ['cid' => 6, 'name' => 'Mailing address', 'type' => 'textarea', 'required' => 0],
      ['cid' => 7, 'name' => '<p>Thank you!</p>', 'type' => 'markup', 'required' => 0],
      ['cid' => 8, 'name' => 'source', 'type' => 'hidden', 'required' => 0],
      ['cid' => 9, 'name' => 'Attending?', 'type' => 'select', 'required' => 1],
    ];
    $emails = ['campbell.harmon@yale.edu', 'kathleen.hamilton@yale.edu, ned.parker@yale.edu', '1'];
    $this->assertSame('Webform not rebuilt: "Convocation RSVP" (/convocation-rsvp). Fields: Email (email, required), First Name (text), Mailing address (long text), Attending? (choice, required). '
      . 'Sent each entry to: campbell.harmon@yale.edu, kathleen.hamilton@yale.edu, ned.parker@yale.edu, the address typed in "Email".',
      HtmlToLayoutBuilder::webformNote('Convocation RSVP', '/convocation-rsvp', $components, $emails));
  }

  /**
   * A webform that sent no email says so.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::webformNote
   */
  public function testWebformWithNoEmailSaysSo(): void {
    $this->assertSame('Webform not rebuilt: "Survey" (/node/12). Fields: Comments (long text). Sent no email (entries were only kept on the old site).',
      HtmlToLayoutBuilder::webformNote('Survey', '/node/12', [['cid' => 1, 'name' => 'Comments', 'type' => 'textarea', 'required' => 0]], []));
  }

  /**
   * Links to a webform by its address lose the link and keep the text.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::unlinkPaths
   */
  public function testLinksToWebformsLoseTheLink(): void {
    $html = '<p>Please <a href="/convocation-rsvp">RSVP here</a> or use the <a href="https://www.andovernewton.yale.edu/Giving/Pledge-Form/">pledge form</a>'
      . ' and see <a href="/node/1198?x=1">the request form</a>.</p>';
    [$out, $n] = HtmlToLayoutBuilder::unlinkPaths($html, ['convocation-rsvp', 'giving/pledge-form', 'node/1198'], 'andovernewton.yale.edu');
    $this->assertSame('<p>Please RSVP here or use the pledge form and see the request form.</p>', $out);
    $this->assertSame(3, $n);
  }

  /**
   * Other links stay: other pages, other sites, email, and sub-paths.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::unlinkPaths
   */
  public function testOtherLinksStay(): void {
    $html = '<p><a href="/about">About</a> <a href="https://other.yale.edu/convocation-rsvp">Their RSVP</a> <a href="mailto:a@yale.edu">a</a>'
      . ' <a href="/convocation-rsvp/results">Results</a> <a href="//cdn.example.com/convocation-rsvp">CDN</a></p>';
    $this->assertSame([$html, 0], HtmlToLayoutBuilder::unlinkPaths($html, ['convocation-rsvp'], 'andovernewton.yale.edu'));
    $this->assertSame([$html, 0], HtmlToLayoutBuilder::unlinkPaths($html, [], 'andovernewton.yale.edu'));
  }

}
