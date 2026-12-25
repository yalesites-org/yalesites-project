<?php

namespace Drupal\Tests\ys_views_basic\Traits;

use Drupal\Component\Utility\Html;

/**
 * Sends view arguments through core's views/ajax round trip.
 *
 * Both listing modules carry their settings to the AJAX search and pager
 * requests as view arguments, and core joins and splits those on "/".
 */
trait ViewsAjaxArgumentsTrait {

  /**
   * Returns view arguments as the views/ajax controller receives them.
   *
   * Mirrors views_views_pre_render(), which writes the arguments into
   * drupalSettings, and ViewAjaxController::ajaxView(), which reads them back.
   *
   * @param array $args
   *   The arguments the listing set on the view.
   *
   * @return array
   *   The positional arguments the next request's view is built from.
   */
  protected static function sendThroughViewsAjax(array $args): array {
    $sent = Html::escape(implode('/', $args));
    $received = explode('/', Html::decodeEntities($sent));
    return array_map(fn ($arg) => $arg === '' ? NULL : $arg, $received);
  }

}
