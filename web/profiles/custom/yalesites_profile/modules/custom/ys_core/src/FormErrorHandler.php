<?php

namespace Drupal\ys_core;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Render\Element;
use Drupal\Core\Url;
use Drupal\Core\Form\FormElementHelper;
use Drupal\inline_form_errors\FormErrorHandler as InlineFormErrorHandler;

/**
 * Names the reason in the error banner, not only the field.
 *
 * Inline Form Errors lists each failing field as a link, such as "1 error has
 * been found: Embed external content", and leaves the reason to the inline
 * message beside the field. Editors then have to hunt for it. This puts the
 * reason after the field name in the banner link, the way it read on Drupal 10
 * (yalesites-org/YaleSites-Internal#2416).
 *
 * Remove this if core's Inline Form Errors starts including the message.
 *
 * @see \Drupal\ys_core\YsCoreServiceProvider::alter()
 */
class FormErrorHandler extends InlineFormErrorHandler {

  /**
   * {@inheritdoc}
   */
  protected function displayErrorMessages(array $form, FormStateInterface $form_state) {
    if (!empty($form['#disable_inline_form_errors'])) {
      parent::displayErrorMessages($form, $form_state);
      return;
    }

    $error_links = [];
    $errors = $form_state->getErrors();
    foreach ($errors as $name => $error) {
      $form_element = FormElementHelper::getElementByName($name, $form);
      $title = FormElementHelper::getElementTitle($form_element);

      if (!empty($form_element['#error_no_message'])) {
        unset($errors[$name]);
      }
      elseif (Element::isVisibleElement($form_element) && !empty($title) && !empty($form_element['#id'])) {
        $url = Url::fromRoute('<none>', [], ['fragment' => $form_element['#id'], 'external' => TRUE]);
        $error_links[] = Link::fromTextAndUrl(self::linkText($title, $error), $url)->toRenderable();
        unset($errors[$name]);
      }
    }

    foreach ($errors as $error) {
      $this->messenger->addError($error);
    }

    if (!empty($error_links)) {
      $render_array = [
        [
          '#markup' => $this->formatPlural(count($error_links), '1 error has been found: ', '@count errors have been found: '),
        ],
        [
          '#theme' => 'item_list',
          '#items' => $error_links,
          '#context' => ['list_style' => 'comma-list'],
        ],
      ];
      $this->messenger->addError($this->renderer->renderInIsolation($render_array));
    }
  }

  /**
   * Builds the banner link text: the field name, then the reason.
   *
   * @param mixed $title
   *   The field's title.
   * @param mixed $error
   *   The validation message.
   *
   * @return string
   *   "Field: reason" as plain text, or just the field when the message is
   *   empty or only repeats the name (a required field's "X field is
   *   required." is clear enough with the name alone).
   */
  public static function linkText(mixed $title, mixed $error): string {
    $title = trim(strip_tags((string) $title));
    $reason = trim(Html::decodeEntities(strip_tags((string) $error)));
    if ($reason === '' || $reason === $title) {
      return $title;
    }
    return $title . ': ' . $reason;
  }

}
