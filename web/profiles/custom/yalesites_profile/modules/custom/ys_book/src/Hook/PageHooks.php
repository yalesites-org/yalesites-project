<?php

namespace Drupal\ys_book\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ProceduralCall;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Attribute\RemoveHook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Collection wording for help, menu links and the book script.
 *
 * Also switches off the contrib book hooks we override: its help, because we
 * provide our own, and its node_view, because the template renders the
 * navigation.
 */
#[RemoveHook('help', class: ProceduralCall::class, method: 'book_help')]
#[RemoveHook('node_view', class: ProceduralCall::class, method: 'book_node_view')]
class PageHooks {
  use StringTranslationTrait;

  /**
   * Constructs a PageHooks object.
   *
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module extension list.
   */
  public function __construct(
    #[Autowire(service: 'extension.list.module')] protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help($route_name, RouteMatchInterface $route_match) {
    switch ($route_name) {

      case 'book.admin':
        return '<p>' . $this->t('Content Collections provide a way to create secondary navigation on your webpage. When you organize content into Collections, they become navigation sections. Your content can appear in both the main navigation and Content Collections') . '</p>';

      case 'entity.node.book_outline_form':
        return '<p>' . $this->t('The outline feature allows you to include pages in the <a href=":book">Collection hierarchy</a>, as well as move them within the hierarchy or to <a href=":book-admin">reorder an entire collection</a>.',
          [
            ':book' => Url::fromRoute('book.render')->toString(),
            ':book-admin' => Url::fromRoute('book.admin')->toString(),
          ]) . '</p>';
    }
  }

  /**
   * Implements hook_menu_links_discovered_alter().
   */
  #[Hook('menu_links_discovered_alter')]
  public function menuLinksDiscoveredAlter(&$links) {
    // Target the menu item with the route 'book.admin'.
    if (isset($links['book.admin'])) {
      $links['book.admin']['title'] = $this->t('Content Collections');
    }
  }

  /**
   * Implements hook_library_info_alter().
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(&$libraries, $extension) {
    // Replaces the book module JS with one from YS Core to change wording.
    if ($extension == 'book') {
      $new_path = '/' . $this->moduleList->getPath('ys_book') . '/js';
      $new_js = [];
      $replacements = [
        'js/book.js' => $new_path . '/book.js',
      ];
      foreach ($libraries['drupal.book']['js'] as $source => $options) {
        if (isset($replacements[$source])) {
          $new_js[$replacements[$source]] = $options;
        }
        else {
          $new_js[$source] = $options;
        }
      }
      $libraries['drupal.book']['js'] = $new_js;
    }
  }

}
