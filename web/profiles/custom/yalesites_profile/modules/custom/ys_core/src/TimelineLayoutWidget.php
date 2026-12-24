<?php

namespace Drupal\ys_core;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Explains the choices of the Timeline block's Layout setting.
 *
 * A list field has one description for the whole setting, so the text for each
 * choice and the note for Horizontal are added to the widget here.
 */
class TimelineLayoutWidget {

  /**
   * Adds the choice descriptions and the Horizontal note.
   *
   * @param array $element
   *   The complete widget form element.
   * @param array $context
   *   The context from hook_field_widget_complete_form_alter().
   */
  public static function alter(array &$element, array $context): void {
    $items = $context['items'];
    $entity = $items->getEntity();
    if ($entity->getEntityTypeId() !== 'block_content' || $entity->bundle() !== 'timeline' || $items->getName() !== 'field_style_variation') {
      return;
    }

    $element['widget']['vertical']['#description'] = new TranslatableMarkup('Lists every event down the page with all details shown.');
    $element['widget']['collapsed']['#description'] = new TranslatableMarkup('Lists every event down the page with only the date and heading. Visitors open an event to read more.');
    $element['widget']['horizontal']['#description'] = new TranslatableMarkup('Shows a few events at a time, with arrows to see the rest.');

    $parents = array_merge($context['form']['#parents'] ?? [], [$items->getName()]);
    $name = array_shift($parents);
    foreach ($parents as $parent) {
      $name .= "[$parent]";
    }
    $element['timeline_note'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form-item__description']],
      '#states' => ['visible' => [':input[name="' . $name . '"]' => ['value' => 'horizontal']]],
      'text' => ['#markup' => new TranslatableMarkup('On smaller screens and in narrow regions, the horizontal timeline displays as vertical.')],
    ];
  }

}
