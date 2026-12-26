<?php

namespace Drupal\Tests\ys_book\Kernel;

use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\ys_book\Hook\EntityHooks;
use Drupal\ys_book\Hook\FormHooks;
use Drupal\ys_book\Hook\PageHooks;
use Drupal\ys_book\Hook\PreprocessHooks;

/**
 * Tests which ys_book and contrib book hooks Drupal runs.
 *
 * @group yalesites
 */
class BookHookRegistrationTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'node',
    'book',
    'custom_book_block',
    'ys_book',
  ];

  /**
   * Lists the implementations of a hook in run order.
   *
   * @return array[]
   *   Pairs of module name and "Class::method" or function name.
   */
  private function implementations(string $hook): array {
    $implementations = [];
    $this->container->get('module_handler')->invokeAllWith($hook, function (callable $callable, string $module) use (&$implementations) {
      $reflection = new \ReflectionFunction(\Closure::fromCallable($callable));
      $class = $reflection->getClosureScopeClass()?->getName();
      $implementations[] = [
        $module,
        $class ? $class . '::' . $reflection->getName() : $reflection->getName(),
      ];
    });
    return $implementations;
  }

  /**
   * Each hook ys_book implements is run by one of its hook classes.
   */
  public function testHooksAreRegisteredOnHookClasses(): void {
    $expected = [
      'help' => PageHooks::class . '::help',
      'menu_links_discovered_alter' => PageHooks::class . '::menuLinksDiscoveredAlter',
      'library_info_alter' => PageHooks::class . '::libraryInfoAlter',
      'form_alter' => FormHooks::class . '::formAlter',
      'form_node_form_alter' => FormHooks::class . '::nodeFormAlter',
      'form_book_remove_form_alter' => FormHooks::class . '::bookRemoveFormAlter',
      'form_book_admin_edit_alter' => FormHooks::class . '::bookAdminEditFormAlter',
      'entity_prepare_form' => EntityHooks::class . '::entityPrepareForm',
      'node_presave' => EntityHooks::class . '::nodePresave',
      'node_insert' => EntityHooks::class . '::nodeInsert',
      'node_update' => EntityHooks::class . '::nodeUpdate',
      'node_predelete' => EntityHooks::class . '::nodePredelete',
      'preprocess_block' => PreprocessHooks::class . '::preprocessBlock',
      'preprocess_page_title' => PreprocessHooks::class . '::preprocessPageTitle',
    ];

    foreach ($expected as $hook => $implementation) {
      $ys_book = array_values(array_filter($this->implementations($hook), fn(array $item) => $item[0] === 'ys_book'));
      $this->assertSame([['ys_book', $implementation]], $ys_book, $hook);
    }
  }

  /**
   * Contrib book's help and node_view stay switched off.
   */
  public function testContribBookHooksAreRemoved(): void {
    foreach (['help', 'node_view'] as $hook) {
      $this->assertNotContains('book', array_column($this->implementations($hook), 0), $hook);
    }
  }

  /**
   * Ys_book takes a collection apart before contrib book sees the delete.
   */
  public function testNodePredeleteRunsBeforeBook(): void {
    $modules = array_column($this->implementations('node_predelete'), 0);
    $this->assertContains('book', $modules);
    $this->assertSame('ys_book', $modules[0]);
  }

}
