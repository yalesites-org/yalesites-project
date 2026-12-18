<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * yale.edu inside-page sections (Michael, chat 2026-12-14): custom-site rule.
 *
 * @group ys_migrate_spike
 */
class YaleEduSectionsTest extends UnitTestCase {

  /**
   * A section marker splits out as its own part, in place.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testMarkerIsASectionPart(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Intro.</p><p>[[spike:section:14390]]</p><p>[[spike:section:7406]]</p>');
    $sections = array_values(array_filter($parts, static fn($p) => $p['type'] === 'section'));
    $this->assertSame([14390, 7406], array_column($sections, 'nid'));
    $this->assertSame('text', $parts[0]['type']);
  }

  /**
   * Only the three yale.edu pick fields, titles only where D7 printed them.
   */
  public function testFieldsAndTitles(): void {
    $this->assertSame(['field_page_callouts', 'field_in_content_components', 'field_sidebar_content'], D7Context::SECTION_FIELDS);
    $this->assertContains('yale_facts', D7Context::SECTION_TITLED);
    $this->assertContains('related_links_wide', D7Context::SECTION_TITLED);
    foreach (['accordion', 'callout_pair', 'card_pair', 'text_callout', 'related_links_sidebar'] as $admin_label) {
      $this->assertNotContains($admin_label, D7Context::SECTION_TITLED);
    }
  }

  /**
   * The rule is gated on yale.edu's own field and maps each type.
   *
   * The builder runs inside a migration, so this reads its source.
   */
  public function testGateAndMapping(): void {
    $dir = dirname(__DIR__, 3) . '/src/Plugin/migrate/process/spike/';
    $extra = file_get_contents($dir . 'ExtraFields.php');
    $this->assertStringContainsString("in_array(\$f['name'], D7Context::SECTION_FIELDS, TRUE) && D7Context::sectionSite()", $extra);
    $ctx = file_get_contents($dir . 'D7Context.php');
    $this->assertStringContainsString("tableExists('field_data_field_page_callouts')", $ctx);
    $src = file_get_contents($dir . 'HtmlToLayoutBuilder.php');
    $body = substr($src, strpos($src, 'private function sectionParts('));
    foreach ([
      "'type' => 'quick_links'",
      "'type' => 'facts'",
      "'type' => 'callout'",
      "'type' => 'tiles'",
      "'type' => 'cards'",
      "'type' => 'accordion'",
    ] as $want) {
      $this->assertStringContainsString($want, $body);
    }
    $this->assertStringContainsString('$parts = $this->expandSections($parts, ', $src);
  }

  /**
   * People sections are their Profiles, a Profile list per group heading.
   *
   * Michael (chat 2026-12-14, Leadership & Organization): core people rule.
   */
  public function testPeopleSectionsAreProfiles(): void {
    $dir = dirname(__DIR__, 3) . '/src/Plugin/migrate/process/spike/';
    $src = file_get_contents($dir . 'HtmlToLayoutBuilder.php');
    $body = substr($src, strpos($src, 'private function expandSections('));
    $this->assertStringContainsString("\$this->sectionProfile((int) \$p['nid'])", $body);
    $this->assertStringContainsString("\$this->term('affiliation'", $body);
    $this->assertStringContainsString("'bundle' => 'profiles'", $body);
    $this->assertStringContainsString('migrate_map_spike_person_nodes', $src);
    $ctx = file_get_contents($dir . 'D7Context.php');
    $this->assertStringContainsString("preg_match('/biograph/i'", $ctx);
  }

}
