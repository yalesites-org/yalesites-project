<?php

namespace Drupal\ys_admin_theme\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;

/**
 * Node form hooks and form callbacks for the YaleSites admin theme.
 */
class NodeFormHooks {

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for node_form.
   */
  #[Hook('form_node_form_alter')]
  public function formNodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    // Surface workflow action buttons instead of hiding them in Gin's "More
    // actions" overflow: flag each submit so Gin shows it inline. Delete is a
    // link, which Gin keeps in the overflow.
    if (isset($form['actions'])) {
      foreach (Element::children($form['actions']) as $action_key) {
        if (($form['actions'][$action_key]['#type'] ?? '') === 'submit') {
          $form['actions'][$action_key]['#gin_action_item'] = TRUE;
        }
      }
    }

    /** @var \Drupal\node\NodeForm $node_form */
    $node_form = $form_state->getFormObject();

    /** @var \Drupal\node\NodeInterface $node */
    $node = $node_form->getEntity();

    // Hide the "Archive" button on new nodes. Prepended to run before Gin's
    // after_build.
    if ($node->isNew()) {
      $form['#after_build'] = array_merge(
        [[static::class, 'hideArchiveButton']],
        $form['#after_build'] ?? []
      );
    }

    // Only run for page nodes.
    if ($node->bundle() !== 'page') {
      return;
    }

    // Book is required to continue.
    if (!isset($form['book'])) {
      return;
    }

    $nid = $node->isNew() ? 'new' : $node->id();

    $book_fields = [
      'field_collection_nav_position',
    ];

    foreach ($book_fields as $book_field) {
      // Move book_field into the book details.
      if (isset($form[$book_field])) {
        $form['book'][$book_field] = $form[$book_field];
        unset($form[$book_field]);

        // Only show book_field when no collection is selected, creating a new
        // collection, or editing the collection root node. Hidden when joining
        // an existing collection since the root's setting applies.
        $form['book'][$book_field]['#states'] = [
          'visible' => [
            [':input[name="book[bid]"]' => ['value' => 'new']],
            'or',
            [':input[name="book[bid]"]' => ['value' => $nid]],
          ],
        ];
      }
    }

    // Add a validator that sets the default value for fields hidden via
    // #states. When the field is hidden (child node joining an existing
    // collection), server-side required validation still fires. Setting the
    // default here ensures validation passes; the presave hook also resets
    // child node values.
    $form['#validate'][] = [static::class, 'bookFieldsValidate'];
  }

  /**
   * Form validate handler for book-related fields on page node forms.
   *
   * When field_collection_nav_position is hidden (because the node is joining
   * an existing collection as a child), set its value to the default so that
   * the required field validation passes. The presave hook independently
   * resets child node values to the default.
   *
   * Drupal's #required element validation fires before form-level validators,
   * so any required error already added for this field must also be cleared
   * here.
   */
  public static function bookFieldsValidate(array &$form, FormStateInterface $form_state): void {
    $node_form = $form_state->getFormObject();
    $node = $node_form->getEntity();
    $nid = $node->isNew() ? 'new' : (string) $node->id();

    $book = $form_state->getValue('book');
    $bid = (string) ($book['bid'] ?? '');

    // The field is hidden when bid is not 'new' and not the current node's id.
    $field_is_hidden = ($bid !== 'new' && $bid !== $nid);

    if ($field_is_hidden) {
      // Set the default value so entity validation passes.
      $form_state->setValue('field_collection_nav_position', [['value' => 'in_content']]);

      // Element-level #required validation runs before this handler and may
      // have already added an error for the hidden field. Clear all errors and
      // re-add any unrelated ones to suppress only the hidden field's required
      // error.
      $errors = $form_state->getErrors();
      if (!empty($errors)) {
        $form_state->clearErrors();
        foreach ($errors as $name => $error) {
          if (strpos($name, 'field_collection_nav_position') === FALSE) {
            $form_state->setErrorByName($name, $error);
          }
        }
      }
    }
  }

  /**
   * After-build: hide the "Archive" workflow button (used on new nodes).
   *
   * @param array $form
   *   The built form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array
   *   The altered form.
   */
  public static function hideArchiveButton(array $form, FormStateInterface $form_state): array {
    // workflow_buttons copies the actions into actions_top under Gin.
    foreach (['actions', 'actions_top'] as $region) {
      if (isset($form[$region]['moderation_state_archived'])) {
        $form[$region]['moderation_state_archived']['#access'] = FALSE;
      }
    }

    return $form;
  }

}
