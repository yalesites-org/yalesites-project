<?php

namespace Drupal\ys_core\Menu;

use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\menu_link_content\Entity\MenuLinkContent;

/**
 * Menu link state shared by the node form and the menu link entity hooks.
 */
class MenuLinkDraftState {

  /**
   * Enabled states the node form wants, keyed by menu link content ID.
   *
   * @var bool[]
   */
  protected array $pendingEnabled = [];

  /**
   * Constructs a MenuLinkDraftState object.
   *
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   */
  public function __construct(
    protected EntityRepositoryInterface $entityRepository,
  ) {}

  /**
   * Loads the latest revision of a node's menu link, the one the form shows.
   *
   * A draft can hold a pending link revision (for example hidden) that the
   * live link does not have yet.
   */
  public function getActive($link_id): ?MenuLinkContent {
    return $link_id ? $this->entityRepository->getActive('menu_link_content', $link_id) : NULL;
  }

  /**
   * Gets the enabled state the node form wants for a menu link.
   *
   * @param int|string $id
   *   The menu link content ID.
   *
   * @return bool|null
   *   The wanted state, or NULL when the node form is not saving this link.
   */
  public function getPendingEnabled($id): ?bool {
    return $this->pendingEnabled[$id] ?? NULL;
  }

  /**
   * Remembers the enabled state the node form wants for a menu link.
   *
   * @param int|string $id
   *   The menu link content ID.
   * @param bool|null $enabled
   *   TRUE or FALSE to set the wanted state, NULL to clear it.
   */
  public function setPendingEnabled($id, ?bool $enabled): void {
    if ($enabled === NULL) {
      unset($this->pendingEnabled[$id]);
    }
    else {
      $this->pendingEnabled[$id] = $enabled;
    }
  }

}
