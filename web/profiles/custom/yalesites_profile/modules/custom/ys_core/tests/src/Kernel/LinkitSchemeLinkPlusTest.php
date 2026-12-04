<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\linkit\Utility\LinkitHelper;

/**
 * Tests that Linkit keeps a literal "+" in phone, query, and mail links.
 *
 * Guards the scheme-plus and trim patches in patches/contrib/linkit/ for links
 * that carry a scheme (tel:, mailto:, https:). File paths use stock Linkit.
 *
 * @group yalesites
 * @group ys_core
 */
class LinkitSchemeLinkPlusTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'path_alias',
    'path',
    'linkit',
  ];

  /**
   * A phone link keeps its leading plus.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testPhoneLinkKeepsPlus() {
    $this->installEntitySchema('path_alias');
    $this->assertSame('tel:+12035551212', LinkitHelper::uriFromUserInput('tel:+12035551212'));
  }

  /**
   * A plus in a query string stays a plus.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testQueryStringPlusIsKept() {
    $this->installEntitySchema('path_alias');
    $this->assertSame(
      'https://example.com/?q=x+y',
      LinkitHelper::uriFromUserInput('https://example.com/?q=x+y')
    );
  }

  /**
   * An encoded plus in a mail link is left alone, so the link still works.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testEncodedMailPlusIsLeftAlone() {
    $this->installEntitySchema('path_alias');
    $this->assertSame(
      'mailto:a%2Bb@example.com',
      LinkitHelper::uriFromUserInput('mailto:a%2Bb@example.com')
    );
  }

  /**
   * Stray spaces around a link are trimmed instead of breaking it.
   *
   * @covers \Drupal\linkit\Utility\LinkitHelper::uriFromUserInput
   */
  public function testSurroundingSpacesAreTrimmed() {
    $this->installEntitySchema('path_alias');
    $this->assertSame(
      'https://example.com/page',
      LinkitHelper::uriFromUserInput(' https://example.com/page ')
    );
    $this->assertSame('tel:+12035551212', LinkitHelper::uriFromUserInput('tel:+12035551212 '));
  }

}
