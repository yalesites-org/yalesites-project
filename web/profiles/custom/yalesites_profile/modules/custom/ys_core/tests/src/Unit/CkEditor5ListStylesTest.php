<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_core\CkEditor5ListStyles;

/**
 * Tests the numbered list style limit applied to CKEditor 5 settings.
 *
 * @coversDefaultClass \Drupal\ys_core\CkEditor5ListStyles
 *
 * @group ys_core
 */
class CkEditor5ListStylesTest extends UnitTestCase {

  /**
   * Formats with the list style dropdown get the YaleSites numbered styles.
   *
   * @covers ::limitNumberedStyles
   */
  public function testLimitsNumberedStyles(): void {
    $settings = [
      'editor' => [
        'formats' => [
          'basic_html' => [
            'editorSettings' => [
              'config' => [
                'list' => [
                  'properties' => [
                    'styles' => ['useAttribute' => TRUE],
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    CkEditor5ListStyles::limitNumberedStyles($settings);

    $styles = $settings['editor']['formats']['basic_html']['editorSettings']['config']['list']['properties']['styles'];
    $this->assertSame(['decimal', 'lower-roman', 'lower-latin'], $styles['listStyleTypes']['numbered']);
    $this->assertTrue($styles['useAttribute'], 'Existing style settings are kept.');
  }

  /**
   * Formats without the style dropdown are left untouched.
   *
   * @covers ::limitNumberedStyles
   */
  public function testLeavesFormatsWithoutListStylesAlone(): void {
    $settings = [
      'editor' => [
        'formats' => [
          'basic_html' => [
            'editorSettings' => [
              'config' => [
                'list' => ['properties' => ['reversed' => FALSE]],
              ],
            ],
          ],
          'restricted_html' => ['editorSettings' => ['config' => []]],
        ],
      ],
    ];
    $expected = $settings;

    CkEditor5ListStyles::limitNumberedStyles($settings);

    $this->assertSame($expected, $settings);
  }

  /**
   * Settings with no editors at all do not error.
   *
   * @covers ::limitNumberedStyles
   */
  public function testNoEditors(): void {
    $settings = [];
    CkEditor5ListStyles::limitNumberedStyles($settings);
    $this->assertSame([], $settings);
  }

}
