<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_core\FormErrorHandler;

/**
 * Tests the error banner link text names the reason, not only the field.
 *
 * See yalesites-org/YaleSites-Internal#2416.
 *
 * @coversDefaultClass \Drupal\ys_core\FormErrorHandler
 *
 * @group ys_core
 * @group yalesites
 */
class FormErrorHandlerTest extends UnitTestCase {

  /**
   * The reason follows the field name; markup and entities are flattened.
   *
   * @covers ::linkText
   *
   * @dataProvider linkTextProvider
   */
  public function testLinkText(string $title, string $error, string $expected): void {
    $this->assertSame($expected, FormErrorHandler::linkText($title, $error));
  }

  /**
   * Cases for the link text.
   */
  public static function linkTextProvider(): array {
    return [
      'reason added' => [
        'Embed Code or URL',
        'Not a supported embed code.',
        'Embed Code or URL: Not a supported embed code.',
      ],
      'markup stripped' => [
        'To',
        'Redirecting to <em>itself</em> &amp; looping.',
        'To: Redirecting to itself & looping.',
      ],
      'empty message keeps the name' => ['URL', '', 'URL'],
      'message equal to the name' => ['URL', 'URL', 'URL'],
    ];
  }

}
