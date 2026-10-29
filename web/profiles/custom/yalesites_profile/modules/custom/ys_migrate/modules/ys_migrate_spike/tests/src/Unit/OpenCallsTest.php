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

  /**
   * EEB's footer as it migrates today: footer message, then contact block.
   */
  private static function eebFooter(): array {
    return [
      "<p>Mail: P.O. Box 208106 New Haven, CT 06520-8106 | (203) 432-3837<br />\r\nLocation: OML, 165 Prospect St.</p>\r\n",
      "<h2>Contact Us</h2><p><strong>Mail:</strong><br />\r\nDepartment of Ecology &amp; Evolutionary Biology<br />\r\nYale University<br />\r\nP. O. Box 208106<br />\r\nNew Haven, CT 06520-8106</p>\r\n"
      . "<p><strong>Location:</strong><br />\r\nSterling Chemistry Lab (SCL)<br />\r\n225 Prospect Street</p>\r\n<p><strong>Phone:</strong> (203) 432-6138</p>\r\n<p><strong>Email:</strong> eebbusiness@yale.edu</p>\r\n"
      . '<p><span style="background-color:initial">For matters requiring DUS and DGS attention, please email&nbsp;</span><a href="mailto:kelly.pyers@yale.edu" style="background-color:initial">eeb.registrar@yale.edu</a></p>',
    ];
  }

  /**
   * EEB: the repeated address goes, the DUS/DGS line becomes a footer link.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerTrim
   */
  public function testEebFooterLosesRepeatedAddressAndMovesRoleEmail(): void {
    $trim = HtmlToLayoutBuilder::footerTrim(self::eebFooter());
    // The short copy in the footer message goes; the full one stays.
    $this->assertSame("<p>(203) 432-3837<br />Location: OML, 165 Prospect St.</p>\r\n", $trim['texts'][0]);
    $this->assertStringContainsString("P. O. Box 208106<br />\r\nNew Haven, CT 06520-8106", $trim['texts'][1]);
    $this->assertStringNotContainsString('DUS', $trim['texts'][1]);
    $this->assertStringContainsString('eebbusiness@yale.edu', $trim['texts'][1]);
    $this->assertSame([['heading' => '', 'links' => [
      ['link_url' => 'mailto:kelly.pyers@yale.edu', 'link_title' => 'DUS and DGS: eeb.registrar@yale.edu'],
    ]]], $trim['columns']);
    $this->assertSame([
      'Footer text: dropped an address shown twice ("P.O. Box 208106 New Haven, CT 06520-8106").',
      'Footer text: the line "For matters requiring DUS and DGS attention, please email eeb.registrar@yale.edu" became the footer link "DUS and DGS: eeb.registrar@yale.edu" (its link text says eeb.registrar@yale.edu but it emails kelly.pyers@yale.edu).',
    ], $trim['notes']);
    // Named role lines: one link each, label is the role and the name.
    $named = HtmlToLayoutBuilder::footerTrim(['<p>DUS: Jane Doe, <a href="mailto:jane.doe@yale.edu">jane.doe@yale.edu</a><br />Director of Graduate Studies: <a href="mailto:sam.lee@yale.edu">Sam Lee</a></p>']);
    $this->assertSame([
      ['link_url' => 'mailto:jane.doe@yale.edu', 'link_title' => 'DUS: Jane Doe'],
      ['link_url' => 'mailto:sam.lee@yale.edu', 'link_title' => 'Director of Graduate Studies: Sam Lee'],
    ], $named['columns'][0]['links']);
    $this->assertSame([], $named['texts']);
  }

  /**
   * No free column, no duplicate, or not a role line: the text stays.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerTrim
   */
  public function testFooterTextWithoutRepeatsOrRoomStays(): void {
    // No free column: the DUS/DGS line stays (the address still goes).
    $full = HtmlToLayoutBuilder::footerTrim(self::eebFooter(), 0);
    $this->assertSame([], $full['columns']);
    $this->assertStringContainsString('DUS and DGS', $full['texts'][1]);
    $this->assertCount(1, $full['notes']);
    $cases = [
      // One address, a phone and a plain email line.
      '<p>Department of History<br />320 York Street<br />New Haven, CT 06511</p><p><strong>Email:</strong> <a href="mailto:history@yale.edu">history@yale.edu</a></p>',
      // Two different addresses.
      '<p>Mail: P.O. Box 208106, New Haven, CT 06520</p><p>Visit: 165 Prospect Street, New Haven, CT 06511</p>',
      // Only the town repeats.
      '<p>New Haven, CT 06520</p><p>Yale University<br />New Haven, CT 06520</p>',
      // A role line with two emails, and one in a long sentence.
      '<p>DUS: <a href="mailto:a@yale.edu">a@yale.edu</a> or <a href="mailto:b@yale.edu">b@yale.edu</a></p><p>Contact the DGS with questions about admissions, funding, teaching fellowships, advising, qualifying exams, the prospectus, dissertation committees, leaves of absence, extended registration, and anything else at <a href="mailto:dgs@yale.edu">dgs@yale.edu</a>.</p>',
    ];
    foreach ($cases as $html) {
      $this->assertSame(['texts' => [$html], 'columns' => [], 'notes' => []], HtmlToLayoutBuilder::footerTrim([$html]), $html);
    }
  }

}
