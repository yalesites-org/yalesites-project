<?php

namespace Drupal\ys_core;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\inline_form_errors\FormErrorHandler as InlineFormErrorHandler;
use Drupal\ys_core\Menu\YaleSitesMenuActiveTrail;
use Drupal\ys_core\Search\UpdateKernelDeferredIndexing;

/**
 * Alters service definitions owned by other modules.
 */
class YsCoreServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    // Show the reason in the error banner. Inline Form Errors points this
    // service at its own class; its provider runs first (module order).
    if ($container->hasDefinition('form_error_handler')
      && $container->getDefinition('form_error_handler')->getClass() === InlineFormErrorHandler::class) {
      $container->getDefinition('form_error_handler')->setClass(FormErrorHandler::class);
    }

    // Keep following a page's disabled ("Hide from menu") link, as Drupal 10
    // did. The arguments stay core's; only the class changes.
    // @see \Drupal\ys_core\Menu\YaleSitesMenuActiveTrail
    if ($container->hasDefinition('menu.active_trail')) {
      $container->getDefinition('menu.active_trail')
        ->setClass(YaleSitesMenuActiveTrail::class);
    }

    // Search API is a dependency of the search feature rather than of ys_core,
    // so it is not guaranteed to be installed.
    if (!$container->hasDefinition('search_api.post_request_indexing')) {
      return;
    }

    // See UpdateKernelDeferredIndexing for why direct indexing has to be
    // skipped under the update kernel. Search API's definition is autowired
    // and stays that way, so the subclass's constructor is resolved from its
    // own type hints rather than from a copy of contrib's argument list here.
    $container->getDefinition('search_api.post_request_indexing')
      ->setClass(UpdateKernelDeferredIndexing::class);
  }

}
