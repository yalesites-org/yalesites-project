<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for built rulings that had none (drain list, 2026-11-03).
 *
 * See poc/day/untested-rulings-2026-11-03.md in the grading repo.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class UntestedRulingsTest extends UnitTestCase {

  /**
   * Block content the plugin created, as create() got it.
   *
   * @var array
   */
  private array $created = [];

  /**
   * The converter with a fake node storage holding these profiles.
   *
   * @param array $profiles
   *   Profile nid => ['title' => ..., 'field_email' => ...].
   */
  private function plugin(array $profiles): HtmlToLayoutBuilder {
    $nodes = $this->createMock(EntityStorageInterface::class);
    $nodes->method('getQuery')->willReturnCallback(function () use ($profiles) {
      $conditions = [];
      $query = $this->createMock(QueryInterface::class);
      $query->method('accessCheck')->willReturnSelf();
      $query->method('range')->willReturnSelf();
      $query->method('condition')->willReturnCallback(function ($field, $value) use (&$conditions, $query) {
        $conditions[$field] = $value;
        return $query;
      });
      $query->method('execute')->willReturnCallback(function () use (&$conditions, $profiles) {
        $ids = [];
        foreach ($profiles as $nid => $p) {
          if ($conditions['type'] === 'profile' && array_diff_key($conditions, ['type' => 1]) == array_intersect_key($p, array_diff_key($conditions, ['type' => 1]))) {
            $ids[$nid] = (string) $nid;
          }
        }
        return array_slice($ids, 0, 1, TRUE);
      });
      return $query;
    });
    $nodes->method('load')->willReturnCallback(function ($nid) {
      $node = $this->createMock(NodeInterface::class);
      $node->method('id')->willReturn((int) $nid);
      return $node;
    });
    $blocks = $this->createMock(EntityStorageInterface::class);
    $blocks->method('create')->willReturnCallback(function (array $values) {
      $this->created[] = $values;
      return $this->createMock(BlockContentInterface::class);
    });
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([['node', $nodes], ['block_content', $blocks]]);
    return new HtmlToLayoutBuilder([], 'spike_html_to_layout_builder', [], $etm, $this->createMock(UuidInterface::class));
  }

  /**
   * Calls a private method of the plugin.
   */
  private static function call(HtmlToLayoutBuilder $plugin, string $method, ...$args) {
    return (new \ReflectionMethod(HtmlToLayoutBuilder::class, $method))->invoke($plugin, ...$args);
  }

  /**
   * People-list-reuses-profiles (batch-2 calls board, 2026-10-29).
   *
   * History staff: a person on a people list page who already has a profile
   * keeps it. Same email first, else same name.
   *
   * @covers ::existingProfile
   */
  public function testPeopleListReusesAProfileByEmailThenName(): void {
    $plugin = $this->plugin([
      7 => ['title' => 'Anne Eller', 'field_email' => 'anne.eller@yale.edu'],
      9 => ['title' => 'Dana Lee', 'field_email' => 'dana.lee@yale.edu'],
    ]);
    // The email wins, even under another spelling of the name.
    $this->assertSame(7, self::call($plugin, 'existingProfile', ['name' => 'Anne E. Eller', 'email' => 'anne.eller@yale.edu'])->id());
    // No email on the list: the name finds it.
    $this->assertSame(9, self::call($plugin, 'existingProfile', ['name' => 'Dana Lee', 'email' => NULL])->id());
    // An email that matches nobody still falls back to the name.
    $this->assertSame(9, self::call($plugin, 'existingProfile', ['name' => 'Dana Lee', 'email' => 'dlee@gmail.com'])->id());
    // Someone new gets a new profile.
    $this->assertNull(self::call($plugin, 'existingProfile', ['name' => 'Sam Park', 'email' => 'sam.park@yale.edu']));
    // An entry with no name and no email never matches a profile.
    $this->assertNull(self::call($plugin, 'existingProfile', ['name' => '', 'email' => '']));
  }

  /**
   * Single-person-letter-reference-card (batch-2 calls board, 2026-10-29).
   *
   * History /welcome-dus: letterPerson() leaves a [[spike:reference:<nid>]]
   * marker for a person with a profile; it becomes a Reference Card block
   * pointing at that profile. (letterPerson() itself is in
   * BatchTwoCallsTest.)
   *
   * @covers ::walk
   * @covers ::blocksFor
   */
  public function testLetterPersonMarkerBecomesAReferenceCard(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><div><p>[[spike:reference:42]]</p><p>Greetings History Majors,</p></div>');
    $walk = new \ReflectionMethod(HtmlToLayoutBuilder::class, 'walk');
    $parts = $walk->invoke(NULL, $doc->getElementsByTagName('p')->item(0), 'd7');
    $this->assertSame([['type' => 'reference', 'nid' => 42]], $parts);
    // Only a paragraph that is the marker alone.
    $doc->loadHTML('<?xml encoding="utf-8"?><p>See [[spike:reference:42]] below</p>');
    $this->assertNotSame('reference', $walk->invoke(NULL, $doc->getElementsByTagName('p')->item(0), 'd7')[0]['type'] ?? NULL);

    $plugin = $this->plugin([]);
    $blocks = self::call($plugin, 'blocksFor', $parts[0], FALSE);
    $this->assertCount(1, $blocks);
    $this->assertSame('reference_card', $this->created[0]['type']);
    $this->assertSame('Reference Card', $this->created[0]['info']);
    $this->assertSame(['target_id' => 42], $this->created[0]['field_content_ref']);
    $this->assertFalse($this->created[0]['reusable']);
  }

  /**
   * One assignment from site_settings.php, which runs as a drush script.
   */
  private static function scriptExpression(string $variable): string {
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    preg_match_all('/^\s*\$' . $variable . ' = (.+);$/m', $src, $m);
    self::assertCount(1, $m[1], "One \$$variable assignment in site_settings.php");
    return $m[1][0];
  }

  /**
   * Menu-style-from-live-header (d7-migration#13, Michael, 2026-12-15).
   *
   * The header style follows the menu levels the live D7 header shows, not
   * the stored menu depth. A lone level-3 link still never makes a mega menu
   * (Post Lab), and a header that can't be checked gets a basic menu.
   */
  public function testHeaderFollowsLevelsTheLiveD7HeaderShows(): void {
    $expression = self::scriptExpression('variation');
    $header = static function (int $level3, ?int $shown) use ($expression): string {
      return eval("return $expression;");
    };
    // karate: the live header shows a third level: mega.
    $this->assertSame('mega', $header(3, 3));
    // emeritus, titleix: three levels stored, two shown: basic.
    $this->assertSame('basic', $header(3, 2));
    // A deep menu shown at two levels: basic, however many level-3 links.
    $this->assertSame('basic', $header(46, 2));
    // No dropdowns at all on D7 (EALL): basic.
    $this->assertSame('basic', $header(6, 1));
    // Post Lab: one level-3 link, never mega, even when it shows.
    $this->assertSame('basic', $header(1, 3));
    // The live header couldn't be checked: basic, however deep the menu.
    $this->assertSame('basic', $header(125, NULL));
    // Two stored levels fit the basic header.
    $this->assertSame('basic', $header(0, 3));
  }

  /**
   * Menu-style-from-live-header: the owner log's reason, every branch.
   *
   * Runs site_settings.php's reason block as written. Every note must start
   * with "Menu style: " and the style, which is all poc/handoff.py matches
   * (menu_style); a wording change there would drop the owner log's line.
   */
  public function testMenuStyleReasonCarriesThePrefix(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    $start = strpos($src, '  $pages = $level3');
    $end = strpos($src, '$out[\'notes\'][] = "Menu style: $reason";');
    $this->assertNotFalse($start, 'The reason block starts at $pages.');
    $this->assertNotFalse($end, 'The reason ends in a "Menu style: " note.');
    $block = substr($src, $start, $end - $start) . '$out[\'notes\'][] = "Menu style: $reason";';
    $note = static function (string $variation, int $level3, ?int $shown) use ($block): string {
      $out = ['notes' => []];
      eval($block);
      return $out['notes'][0];
    };
    $cases = [
      // [variation, level3, shown, expected start, expected text].
      ['mega', 3, 3, 'Menu style: mega, ', 'shows three menu levels'],
      ['basic', 125, NULL, 'Menu style: basic, ', "couldn't check"],
      ['basic', 1, 3, 'Menu style: basic: ', 'only one page is there'],
      ['basic', 0, 3, 'Menu style: basic: ', 'no pages at a third level'],
      ['basic', 4, 2, 'Menu style: basic, ', 'two menu levels. The 4 pages at the third level'],
      ['basic', 1, 1, 'Menu style: basic, ', 'one menu level. The 1 page at the third level'],
    ];
    foreach ($cases as [$variation, $level3, $shown, $starts, $says]) {
      $text = $note($variation, $level3, $shown);
      $this->assertStringStartsWith($starts, $text);
      $this->assertStringContainsString($says, $text);
    }
  }

  /**
   * Menu-basic-unless-dropdowns: labels over 30 characters are flagged.
   *
   * WGSS: the note's wording is what poc/handoff.py turns into a red flag.
   */
  public function testLongMenuLabelsAreNoted(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    $this->assertStringContainsString('if (mb_strlen(trim((string) $ml->label())) > 30) {', $src);
    $this->assertStringContainsString("sprintf('Long menu labels (over 30 characters): %d label(s) to shorten: %s.', count(\$long), implode(', ', \$long))", $src);
  }

  /**
   * D7-hotlinks-never-ship (batch-3 calls board, 2026-11-02).
   *
   * Which links count as the site's own D7 domain: with or without www, any
   * path, query or fragment kept apart from the path. Other Yale hosts and
   * subdomains of the D7 host are not the D7 site.
   */
  public function testOwnD7DomainLinksAreFound(): void {
    $own = 'forscherlab.yale.edu';
    $bare = eval('return ' . self::scriptExpression('bare') . ';');
    $pattern = eval('return ' . self::scriptExpression('pattern') . ';');
    $match = static function (string $url) use ($pattern): ?array {
      return preg_match($pattern, $url, $m) && $m[0] === $url ? $m : NULL;
    };
    $this->assertSame('/publications', $match('https://forscherlab.yale.edu/publications')[1]);
    $this->assertSame('/publications', $match('http://www.forscherlab.yale.edu/publications')[1]);
    $this->assertSame('/publications', $match('HTTPS://ForscherLab.yale.edu/publications')[1]);
    $this->assertNotNull($match('https://forscherlab.yale.edu'));
    $people = $match('https://forscherlab.yale.edu/people?page=2#alumni');
    $this->assertSame('/people', $people[1]);
    $this->assertSame('?page=2#alumni', $people[2]);
    $this->assertNull($match('https://medicine.yale.edu/forscherlab'));
    $this->assertNull($match('https://news.forscherlab.yale.edu/x'));
    $this->assertNull($match('mailto:info@forscherlab.yale.edu'));

    // Demo board round 3 (Michael, Dec 8) replaces the unlink step: a link
    // still pointing at the D7 domain (a page that didn't migrate) keeps its
    // link on the site's own address for that page; the old domain goes.
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    $this->assertStringContainsString('HtmlToLayoutBuilder::ownDomainLinksRelative($new, $own, $unlinked, $webform_paths)', $src);
    $rel = static fn(string $html): string => HtmlToLayoutBuilder::ownDomainLinksRelative($html, 'forscherlab.yale.edu');
    $this->assertSame('<p>See the <a href="/gallery/old" target="_blank"><em>archive</em></a> for more.</p>', $rel('<p>See the <a href="https://forscherlab.yale.edu/gallery/old" target="_blank"><em>archive</em></a> for more.</p>'));
    $this->assertSame("<p><a href='/'>Old site</a></p>", $rel("<p><a href='http://www.forscherlab.yale.edu'>Old site</a></p>"));
    $kept = '<p><a href="https://medicine.yale.edu/forscherlab">Lab page</a></p>';
    $this->assertSame($kept, $rel($kept));
  }

  /**
   * D7-hotlinks-never-ship: absolute own-domain main menu links.
   *
   * Forscher's menu link https://forscherlab.yale.edu/publications is read as
   * the site path /publications, so the Views page step can build its list.
   */
  public function testOwnDomainMenuLinkIsASitePath(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    $find = <<<'RE'
/preg_match\(('#\^https\?[^,]+? \. \$own_menu_host \. '[^']+'),/
RE;
    $this->assertSame(1, preg_match($find, $src, $m), 'The menu host pattern in site_settings.php');
    $own_menu_host = preg_quote('forscherlab.yale.edu', '#');
    $menu = eval('return ' . $m[1] . ';');
    $this->assertSame(1, preg_match($menu, 'https://forscherlab.yale.edu/publications', $hm));
    $this->assertSame('/publications', $hm[1]);
    $this->assertSame(1, preg_match($menu, 'http://www.forscherlab.yale.edu/research/water', $hm));
    $this->assertSame('/research/water', $hm[1]);
    // Not asserted: with a trailing slash the path keeps it ('/research/
    // water/'), so the alias and Views path lookups miss and the link is
    // left to the D7 links step (reported on the drain list).
    // A query or another host stays absolute for the D7 links step.
    $this->assertSame(0, preg_match($menu, 'https://forscherlab.yale.edu/people?page=2'));
    $this->assertSame(0, preg_match($menu, 'https://medicine.yale.edu/publications'));
  }

}
