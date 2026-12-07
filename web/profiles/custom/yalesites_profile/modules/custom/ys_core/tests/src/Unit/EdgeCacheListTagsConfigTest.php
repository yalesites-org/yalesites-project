<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Guards the Pantheon edge cache against renamed list cache tags.
 *
 * Pantheon Advanced Page Cache rewrites every "*_list" cache tag to
 * "*_emit_list" in the Surrogate-Key header unless override_list_tags is
 * strictly FALSE; a missing setting counts as TRUE. Saving a node invalidates
 * node_list and node_list:{bundle}, which then match nothing at the edge, so
 * listing pages keep serving logged-out visitors the old list for up to the
 * 24-hour page max-age (issue #2282).
 *
 * The module is enabled only through the production_config split, so its
 * settings must ship in that split's folder: config in config/sync for a
 * module that is not enabled locally would fail import.
 *
 * @group yalesites
 */
class EdgeCacheListTagsConfigTest extends UnitTestCase {

  /**
   * Absolute path to the profile's config directory.
   */
  protected function profileConfigDir(): string {
    return dirname(__DIR__, 6) . '/config';
  }

  /**
   * The production split must still be the place the module is enabled.
   */
  public function testModuleIsEnabledByProductionSplit(): void {
    $split = Yaml::parseFile($this->profileConfigDir() . '/sync/config_split.config_split.production_config.yml');

    $this->assertArrayHasKey('pantheon_advanced_page_cache', $split['module'], 'If the module moves out of the production_config split, move its settings with it.');
    $this->assertSame('profiles/custom/yalesites_profile/config/production_config', $split['folder']);
  }

  /**
   * The split must ship override_list_tags as a real boolean FALSE.
   */
  public function testListTagsAreNotOverridden(): void {
    $file = $this->profileConfigDir() . '/production_config/pantheon_advanced_page_cache.settings.yml';
    $this->assertFileExists($file);
    $settings = Yaml::parseFile($file);

    $this->assertArrayHasKey('override_list_tags', $settings);
    $this->assertFalse($settings['override_list_tags'], 'override_list_tags must be FALSE so node_list reaches the edge and node saves purge listing pages.');
  }

}
