<?php

namespace Drupal\Tests\ys_themes\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Spotlight - Landscape preselects Equal Focus (YaleSites-Internal#2410).
 *
 * The Focus select only offers the keys listed in ys_themes' component
 * overrides, so a stored default outside that list leaves a new block on
 * "- Select a value -" and fails the required check. Asserted against the
 * exported YAML because config/sync is what a deploy imports.
 *
 * @group ys_themes
 * @group yalesites
 */
class SpotlightLandscapeFocusDefaultTest extends UnitTestCase {

  /**
   * The stored default is one of the options the select offers.
   */
  public function testFocusDefaultIsAnOffered(): void {
    $profile = dirname(__DIR__, 6);
    $field = Yaml::parseFile($profile . '/config/sync/field.field.block_content.content_spotlight.field_focus.yml');
    $options = Yaml::parseFile(dirname(__DIR__, 3) . '/config/install/ys_themes.component_overrides.yml')['content_spotlight']['field_focus'];

    $this->assertSame('equal', $field['default_value'][0]['value']);
    $this->assertArrayHasKey($field['default_value'][0]['value'], $options['values']);
    $this->assertSame('Equal Focus', $options['values']['equal']);
  }

}
