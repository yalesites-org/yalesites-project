<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_core\ItemCountErrorPlacement;

/**
 * Tests that the item count error moves from its widget to the marker.
 *
 * @coversDefaultClass \Drupal\ys_core\ItemCountErrorPlacement
 * @group ys_core
 * @group yalesites
 */
class ItemCountErrorPlacementTest extends UnitTestCase {

  /**
   * Builds a complete form with one marker for the given widget path.
   */
  protected function formState(array $widget_parents): FormState {
    $marker_parents = array_merge([ItemCountErrorPlacement::MARKER], $widget_parents);
    $form_state = new FormState();
    $complete = [
      'settings' => [
        'block_form' => [
          ItemCountErrorPlacement::MARKER => [
            '#parents' => $marker_parents,
            '#ys_item_count_widget' => implode('][', $widget_parents),
          ],
        ],
      ],
    ];
    $form_state->setCompleteForm($complete);
    return $form_state;
  }

  /**
   * The widget's error is replaced by one on the marker.
   *
   * @covers ::relocateErrors
   */
  public function testErrorMovesToMarker(): void {
    $widget = ['settings', 'block_form', 'field_tabs'];
    $form_state = $this->formState($widget);
    $form_state->setErrorByName('settings][block_form][field_tabs', 'Number of tabs must be between 2 and 5.');
    $form_state->setErrorByName('settings][block_form][field_text', 'Other error.');
    $form = [];

    ItemCountErrorPlacement::relocateErrors($form, $form_state);

    $this->assertSame([
      'ys_item_count_message][settings][block_form][field_tabs' => 'Number of tabs must be between 2 and 5.',
      'settings][block_form][field_text' => 'Other error.',
    ], $form_state->getErrors());
  }

  /**
   * Errors on other elements are left alone.
   *
   * @covers ::relocateErrors
   */
  public function testUnrelatedErrorsStay(): void {
    $form_state = $this->formState(['field_tabs']);
    $form_state->setErrorByName('title', 'Required.');
    $form = [];

    ItemCountErrorPlacement::relocateErrors($form, $form_state);

    $this->assertSame(['title' => 'Required.'], $form_state->getErrors());
  }

}
