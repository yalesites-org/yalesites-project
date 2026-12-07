<?php

namespace Drupal\ys_core;

use Drupal\Core\Form\FormStateInterface;
use Drupal\ys_core\Plugin\Validation\Constraint\BlockItemCountConstraintValidator;

/**
 * Shows the item count error once, above the items, on block forms.
 *
 * Form API errors are inherited by every element under the element they are
 * set on. The count error is raised on the items field, so every widget in it
 * (including the hidden row weight select) repeats it, and with the items
 * collapsed the message can end up only under that hidden select. This adds a
 * childless marker element above each limited widget and, after core
 * has flagged the violations, moves the error from the widget onto the marker.
 */
class ItemCountErrorPlacement {

  /**
   * Name of the marker element inside the items widget.
   */
  public const MARKER = 'ys_item_count_message';

  /**
   * Adds the marker above a limited block field's widget.
   *
   * @param array $element
   *   The complete widget form element.
   * @param array $context
   *   The context from hook_field_widget_complete_form_alter().
   */
  public static function addMarker(array &$element, array $context): void {
    $entity = $context['items']->getEntity();
    if ($entity->getEntityTypeId() !== 'block_content') {
      return;
    }
    $limit = BlockItemCountConstraintValidator::LIMITS[$entity->bundle()] ?? NULL;
    if ($limit === NULL || $limit['field'] !== $context['items']->getName()) {
      return;
    }
    // The marker sits beside the widget, not inside it: the widget's values
    // are read back by key, and a stray child would be taken for an item.
    // Its #parents are set by hand so its error name is never under the
    // widget's.
    $widget_parents = array_merge($context['form']['#parents'] ?? [], [$limit['field']]);
    $element[self::MARKER] = [
      '#type' => 'item',
      '#markup' => '',
      '#weight' => -1000,
      '#parents' => array_merge([self::MARKER], $widget_parents),
      '#ys_item_count_widget' => implode('][', $widget_parents),
    ];
  }

  /**
   * Adds the relocation handler to a form that holds block content widgets.
   */
  public static function addValidateHandler(array &$form): void {
    $form['#validate'][] = [self::class, 'relocateErrors'];
  }

  /**
   * Moves each item count error from its widget to the widget's marker.
   */
  public static function relocateErrors(array &$form, FormStateInterface $form_state): void {
    $errors = $form_state->getErrors();
    if (!$errors) {
      return;
    }
    $moves = [];
    self::findMarkers($form_state->getCompleteForm(), $moves);
    $moves = array_intersect_key($moves, $errors);
    if (!$moves) {
      return;
    }
    $form_state->clearErrors();
    foreach ($errors as $name => $message) {
      $form_state->setErrorByName($moves[$name] ?? $name, $message);
    }
  }

  /**
   * Collects widget error names mapped to their marker's error name.
   */
  protected static function findMarkers(array $element, array &$moves): void {
    if (!empty($element['#ys_item_count_widget']) && !empty($element['#parents'])) {
      $moves[$element['#ys_item_count_widget']] = implode('][', $element['#parents']);
      return;
    }
    foreach (array_keys($element) as $key) {
      if (is_array($element[$key]) && !str_starts_with((string) $key, '#')) {
        self::findMarkers($element[$key], $moves);
      }
    }
  }

}
