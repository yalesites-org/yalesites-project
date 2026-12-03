<?php

namespace Drupal\Tests\ys_views_basic\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\ys_views_basic\Traits\ViewsAjaxArgumentsTrait;
use Drupal\ys_views_basic\ViewArgumentJson;

/**
 * Tests JSON view arguments that must survive core's split on "/".
 *
 * @coversDefaultClass \Drupal\ys_views_basic\ViewArgumentJson
 *
 * @group ys_views_basic
 * @group yalesites
 */
class ViewArgumentJsonTest extends UnitTestCase {

  use ViewsAjaxArgumentsTrait;

  /**
   * Values whose JSON holds a slash, or a backslash beside one.
   */
  public static function valueProvider(): array {
    return [
      'pin label' => [['pinned_to_top' => TRUE, 'pin_label' => 'News/Events']],
      'category label' => [['category_filter_label' => 'K-12/Higher Ed']],
      'several slashes' => [['label' => '//a/b//']],
      'backslash before a slash' => [['label' => 'a\\/b']],
      'trailing backslash' => [['label' => 'a\\', 'next' => '/']],
      'escaped quote' => [['label' => 'say "a/b"']],
      'slash in a key' => [['a/b' => 'c']],
      'non-ASCII' => [['label' => 'Café/Résumé']],
    ];
  }

  /**
   * Encoded values hold no slash and decode to the same value.
   *
   * @covers ::encode
   *
   * @dataProvider valueProvider
   */
  public function testEncode(array $value): void {
    $json = ViewArgumentJson::encode($value);
    $this->assertStringNotContainsString('/', $json);
    $this->assertSame($value, json_decode($json, TRUE));
  }

  /**
   * Stored JSON loses its slashes, however it was encoded, and nothing else.
   *
   * The block forms save json_encode() output, which writes a slash as "\/".
   * JSON_UNESCAPED_SLASHES output is covered too, so no stored settings can
   * slip a bare "/" through.
   *
   * @covers ::escapeSlashes
   *
   * @dataProvider valueProvider
   */
  public function testEscapeSlashes(array $value): void {
    foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
      $stored = json_encode($value, $flags);
      $json = ViewArgumentJson::escapeSlashes($stored);
      $this->assertStringNotContainsString('/', $json);
      $this->assertSame($value, json_decode($json, TRUE));
      // Settings sent back by the browser are escaped again on every request.
      $this->assertSame($json, ViewArgumentJson::escapeSlashes($json));
    }
  }

  /**
   * JSON without a slash is returned byte for byte.
   *
   * Listings with no slash in their settings keep the exact view arguments,
   * and so the render cache entries, they had before.
   *
   * @covers ::escapeSlashes
   */
  public function testJsonWithoutSlashIsUnchanged(): void {
    $stored = json_encode([
      'filters' => ['types' => ['resource'], 'terms_include' => [3, 4]],
      'pin_label' => 'Featured \\ "best" Café',
      'field_options' => [],
      'exposed_filter_options' => new \stdClass(),
    ]);
    $this->assertSame($stored, ViewArgumentJson::escapeSlashes($stored));
  }

  /**
   * Escaped arguments come back from views/ajax whole.
   *
   * @covers ::encode
   * @covers ::escapeSlashes
   */
  public function testArgumentsSurviveViewsAjax(): void {
    $args = [
      'resource',
      'all',
      NULL,
      ViewArgumentJson::encode(['pin_label' => 'News/Events']),
      ViewArgumentJson::escapeSlashes(json_encode(['category_filter_label' => 'K-12/Higher Ed & <More>'])),
    ];
    $this->assertSame($args, self::sendThroughViewsAjax($args));
  }

}
