<?php

namespace Drupal\ys_core;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\inline_form_errors\FormErrorHandler as InlineFormErrorHandler;
use Drupal\ys_core\Menu\YaleSitesMenuActiveTrail;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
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

    // Refuse password sign-in for local accounts that are not platform-owned.
    // Registered here, not in ys_core.services.yml, because the authmap comes
    // from externalauth (a dependency of cas): a kernel test that enables only
    // ys_core has no such service, and a missing reference would stop the
    // container compiling.
    // @see \Drupal\ys_core\LocalAccountAuthentication
    if ($container->hasDefinition('user.auth') && $container->hasDefinition('externalauth.authmap')) {
      $container->register('ys_core.local_account_authentication', LocalAccountAuthentication::class)
        ->setDecoratedService('user.auth', NULL, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
        ->setArguments([
          new Reference('ys_core.local_account_authentication.inner'),
          new Reference('externalauth.authmap'),
          new Reference('ys_core.platform_admin_checker'),
        ]);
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
