<?php

namespace Drupal\Tests\ys_localist\Kernel;

use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;

/**
 * Covers LocalistManager::getMigrationStatus() reading the ID map directly.
 *
 * @group ys_localist
 * @group yalesites
 */
class LocalistMigrationStatusTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'migrate',
    'migrate_plus',
    'migrate_tools',
    'ys_core',
    'ys_integrations',
    'ys_localist',
  ];

  /**
   * Returns zero when the migration has never run (no map table).
   */
  public function testNoMapTableReturnsZero(): void {
    $manager = $this->container->get('ys_localist.manager');
    $this->assertSame(0, $manager->getMigrationStatus('localist_groups'));
  }

  /**
   * Counts only imported and needs-update rows.
   */
  public function testCountsImportedRows(): void {
    $database = $this->container->get('database');
    $database->schema()->createTable('migrate_map_localist_groups', [
      'fields' => [
        'sourceid1' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'source_row_status' => ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['sourceid1'],
    ]);
    $rows = [
      'a' => MigrateIdMapInterface::STATUS_IMPORTED,
      'b' => MigrateIdMapInterface::STATUS_NEEDS_UPDATE,
      'c' => MigrateIdMapInterface::STATUS_FAILED,
    ];
    foreach ($rows as $id => $status) {
      $database->insert('migrate_map_localist_groups')
        ->fields(['sourceid1' => $id, 'source_row_status' => $status])
        ->execute();
    }
    $manager = $this->container->get('ys_localist.manager');
    $this->assertSame(2, $manager->getMigrationStatus('localist_groups'));
  }

}
