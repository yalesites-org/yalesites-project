<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\ys_core\Menu\YaleSitesMenuActiveTrail;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that a page keeps its menu trail when its menu link is hidden.
 *
 * Drupal 11 core only accepts an enabled link for the active trail, which
 * dropped hidden pages out of their section's breadcrumbs.
 *
 * @see https://github.com/yalesites-org/YaleSites-Internal/issues/2409
 *
 * @group ys_core
 */
class MenuActiveTrailDisabledLinkTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'link',
    'node',
    'menu_link_content',
    'ys_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Creates a node with an optional menu link.
   *
   * @param string $title
   *   The node and link title.
   * @param bool|null $enabled
   *   Whether the link is enabled, or NULL for no link.
   * @param string $parent
   *   The parent menu link plugin ID.
   *
   * @return array
   *   The node and its link, or NULL for no link.
   */
  protected function createPage(string $title, ?bool $enabled, string $parent = ''): array {
    $node = Node::create(['type' => 'page', 'title' => $title]);
    $node->save();
    $link = NULL;
    if ($enabled !== NULL) {
      $link = MenuLinkContent::create([
        'title' => $title,
        'link' => ['uri' => 'entity:node/' . $node->id()],
        'menu_name' => 'main',
        'parent' => $parent,
        'enabled' => $enabled,
      ]);
      $link->save();
    }
    return [$node, $link];
  }

  /**
   * Makes the node's canonical route the current one.
   */
  protected function visit(NodeInterface $node): void {
    $request = Request::create('/node/' . $node->id());
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'entity.node.canonical');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $this->container->get('router.route_provider')->getRouteByName('entity.node.canonical'));
    $request->attributes->set('_raw_variables', new InputBag(['node' => $node->id()]));
    $request->attributes->set('node', $node);
    $stack = $this->container->get('request_stack');
    // KernelTestBase::tearDown() reads the session off the current request.
    $request->setSession($stack->getSession());
    $stack->push($request);
  }

  /**
   * The service is ours, not core's, and stays lazy behind our proxy class.
   */
  public function testServiceClass(): void {
    $proxy_class = '\Drupal\ys_core\ProxyClass\Menu\YaleSitesMenuActiveTrail';
    $service = $this->container->get('menu.active_trail');
    $this->assertInstanceOf($proxy_class, $service);

    // The proxy loads the real service on first use; it must be ours.
    $load = new \ReflectionMethod($service, 'lazyLoadItself');
    $this->assertInstanceOf(YaleSitesMenuActiveTrail::class, $load->invoke($service));
  }

  /**
   * A disabled link still builds the trail, down to its enabled parents.
   */
  public function testDisabledLinkKeepsTrail(): void {
    [, $parent] = $this->createPage('Parent', TRUE);
    [$node, $link] = $this->createPage('Hidden child', FALSE, $parent->getPluginId());
    $this->visit($node);

    $trail = $this->container->get('menu.active_trail');
    $this->assertSame($link->getPluginId(), $trail->getActiveLink('main')->getPluginId());
    $this->assertSame(
      [$link->getPluginId(), $parent->getPluginId(), ''],
      array_values($trail->getActiveTrailIds('main')),
    );
  }

  /**
   * An enabled link wins over a disabled one for the same page.
   */
  public function testEnabledLinkWins(): void {
    [$node, $enabled] = $this->createPage('Shown', TRUE);
    MenuLinkContent::create([
      'title' => 'Hidden copy',
      'link' => ['uri' => 'entity:node/' . $node->id()],
      'menu_name' => 'main',
      'weight' => -50,
      'enabled' => FALSE,
    ])->save();
    $this->visit($node);

    $this->assertSame($enabled->getPluginId(), $this->container->get('menu.active_trail')->getActiveLink('main')->getPluginId());
  }

  /**
   * A page with no menu link has no active link.
   */
  public function testNoLinkNoActiveLink(): void {
    [$node] = $this->createPage('Unlisted', NULL);
    $this->visit($node);

    $this->assertNull($this->container->get('menu.active_trail')->getActiveLink('main'));
  }

}
