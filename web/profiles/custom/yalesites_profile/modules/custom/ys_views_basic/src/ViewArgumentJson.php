<?php

namespace Drupal\ys_views_basic;

/**
 * Writes JSON view arguments that survive the views/ajax round trip.
 *
 * The listing blocks pass their settings to the search and pager requests as
 * view arguments. Core joins a view's arguments with "/" for the browser
 * (views_views_pre_render()) and splits them on "/" again in
 * ViewAjaxController::ajaxView(), so a slash in any argument splits it in
 * two. json_encode() writes a slash in a label such as "News/Events" as
 * "\/", which still holds one.
 *
 * Writing every slash as "/" instead keeps the argument whole. It is
 * the same JSON, so whatever reads the argument back with json_decode() gets
 * the slash and needs no change (YaleSites-Internal#2086).
 */
final class ViewArgumentJson {

  /**
   * JSON-encodes a value as a view argument.
   *
   * @param mixed $value
   *   The value to encode.
   *
   * @return string
   *   The JSON, with no "/" in it.
   */
  public static function encode(mixed $value): string {
    return self::escapeSlashes((string) json_encode($value));
  }

  /**
   * Rewrites every slash in JSON text as "/".
   *
   * For stored settings, which are passed on as saved rather than re-encoded.
   * JSON without a slash comes back byte for byte, so only the arguments of
   * listings that hold a slash change.
   *
   * @param string $json
   *   JSON text, with slashes escaped ("\/") or not ("/").
   *
   * @return string
   *   The same JSON, with no "/" in it.
   */
  public static function escapeSlashes(string $json): string {
    // strtr() matches the longest key at each position and never rescans what
    // it replaced, so an escaped backslash ("\\") is passed over as a pair and
    // the slash in "\\/" (a backslash, then a bare slash) is still found.
    return strtr($json, [
      '\\\\' => '\\\\',
      '\\/' => '\\u002F',
      '/' => '\\u002F',
    ]);
  }

}
