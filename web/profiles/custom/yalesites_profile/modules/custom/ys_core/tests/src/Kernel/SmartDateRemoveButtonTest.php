<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\ys_core\Hook\FormHooks;

/**
 * Tests that Smart Date rows keep one remove control on Drupal 11.4.
 *
 * Drupal 11.4 core adds a text "Remove" button (`_actions`) to every row of an
 * unlimited-value widget, in a column of its own. Event date rows already carry
 * the multiple_fields_remove_button "X", so each row showed two controls.
 *
 * @group ys_core
 * @group yalesites
 */
class SmartDateRemoveButtonTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/../../../ys_core.module';
  }

  /**
   * Runs the complete-form alter for a field of the given type.
   */
  protected function alter(string $fieldType, array $widget): array {
    $definition = $this->createMock(FieldDefinitionInterface::class);
    $definition->method('getType')->willReturn($fieldType);
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('getFieldDefinition')->willReturn($definition);
    // The item count marker (run first by the alter) reads the host entity.
    $entity = $this->createMock(EntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('node');
    $items->method('getEntity')->willReturn($entity);

    $form = ['widget' => $widget];
    // ys_core is not enabled here, so build the hook class by hand.
    $hooks = new FormHooks(
      $this->container->get('config.factory'),
      $this->container->get('current_user'),
      $this->container->get('entity_type.manager'),
      $this->container->get('request_stack'),
    );
    $hooks->fieldWidgetCompleteFormAlter($form, new FormState(), ['items' => $items]);
    return $form['widget'];
  }

  /**
   * Rows with the "X" lose core's text Remove button.
   */
  public function testSmartDateRowsDropCoreRemoveButton(): void {
    $widget = $this->alter('smartdate', [
      0 => ['remove_button' => ['#type' => 'submit'], '_actions' => ['delete' => []]],
      1 => ['remove_button' => ['#type' => 'submit'], '_actions' => ['delete' => []]],
      '#theme' => 'field_multiple_value_form',
    ]);
    foreach ([0, 1] as $delta) {
      $this->assertArrayHasKey('remove_button', $widget[$delta]);
      $this->assertArrayNotHasKey('_actions', $widget[$delta]);
    }
  }

  /**
   * A row without the "X" keeps core's button, so it can still be removed.
   */
  public function testRowWithoutCloseIconKeepsCoreButton(): void {
    $widget = $this->alter('smartdate', [
      0 => ['_actions' => ['delete' => []]],
    ]);
    $this->assertArrayHasKey('_actions', $widget[0]);
  }

  /**
   * Other field types are untouched.
   */
  public function testOtherFieldTypesAreUntouched(): void {
    $widget = $this->alter('string', [
      0 => ['remove_button' => ['#type' => 'submit'], '_actions' => ['delete' => []]],
    ]);
    $this->assertArrayHasKey('_actions', $widget[0]);
  }

}
