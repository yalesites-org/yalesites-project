<?php

namespace Drupal\Tests\ys_book\Kernel;

use Drupal\book\Form\BookAdminEditForm;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests what editors and visitors get from the ys_book hooks.
 *
 * Everything goes through the module handler or the form builder, so the
 * results hold however the hooks are implemented.
 *
 * @group yalesites
 */
class BookHookBehaviorTest extends YsKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'text_with_summary',
    'node',
    'book',
    'custom_book_block',
    'ys_book',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', 'node_access');
    $this->installSchema('book', ['book']);
    // Kernel tests never run hook_install(), so add the title column.
    $this->container->get('module_handler')->loadInclude('ys_book', 'install');
    _ys_book_add_book_title_column();
    $this->installConfig(['system', 'node', 'book', 'field', 'filter']);
    $this->container->get('router.builder')->rebuild();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'post', 'name' => 'Post'])->save();
    $this->config('book.settings')->set('allowed_types', ['page'])->save();

    $this->container->get('current_user')->setAccount($this->createUser([
      'administer book outlines',
      'add content to books',
      'create new books',
      'access content',
    ]));
  }

  /**
   * Saves a collection top page and one sub-page with a custom link title.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The reloaded top page and sub-page.
   */
  private function createCollection(): array {
    $root = Node::create([
      'type' => 'page',
      'title' => 'Root',
      'book' => ['bid' => 'new'],
    ]);
    $root->save();
    $child = Node::create([
      'type' => 'page',
      'title' => 'Child',
      'book' => ['bid' => $root->id(), 'pid' => $root->id(), 'title' => 'Short'],
    ]);
    $child->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return [$storage->load($root->id()), $storage->load($child->id())];
  }

  /**
   * Puts a request for the given route on the stack.
   */
  private function pushRoute(string $route_name): void {
    $request = Request::create('/test-route');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route_name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/test-route'));
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);
  }

  /**
   * The collection overview help uses the YaleSites wording.
   */
  public function testHelp(): void {
    $help = $this->container->get('module_handler')->invoke('ys_book', 'help', [
      'book.admin',
      $this->container->get('current_route_match'),
    ]);
    $this->assertStringContainsString('Content Collections', (string) $help);
  }

  /**
   * The admin menu link and the book script are replaced.
   */
  public function testMenuLinkAndLibraryAlters(): void {
    $module_handler = $this->container->get('module_handler');

    $links = ['book.admin' => ['title' => 'Books']];
    $module_handler->alter('menu_links_discovered', $links);
    $this->assertSame('Content Collections', (string) $links['book.admin']['title']);

    $libraries = ['drupal.book' => ['js' => ['js/book.js' => ['weight' => 1]]]];
    $extension = 'book';
    $module_handler->alter('library_info', $libraries, $extension);
    $path = '/' . $this->container->get('extension.list.module')->getPath('ys_book');
    $this->assertSame([$path . '/js/book.js' => ['weight' => 1]], $libraries['drupal.book']['js']);
  }

  /**
   * A navigation item with children links to itself as its first child.
   */
  public function testBlockPreprocess(): void {
    $variables = [
      'base_plugin_id' => 'custom_book_navigation',
      'content' => [
        '#items' => [
          ['title' => 'Parent', 'below' => [['title' => 'Kid', 'below' => []]]],
          ['title' => 'Leaf', 'below' => []],
        ],
      ],
    ];
    $this->container->get('module_handler')->invoke('ys_book', 'preprocess_block', [&$variables]);

    $items = $variables['content']['#items'];
    $this->assertSame(['Parent', 'Kid'], array_column($items[0]['below'], 'title'));
    $this->assertNull($items[0]['below'][0]['below']);
    $this->assertSame([], $items[1]['below']);
  }

  /**
   * The reorder page title says collection, not book.
   */
  public function testPageTitlePreprocess(): void {
    $this->pushRoute('book.admin_edit');
    $variables = ['title' => 'Re-order book outline'];
    $this->container->get('module_handler')->invoke('ys_book', 'preprocess_page_title', [&$variables]);
    $this->assertSame('Re-order collection outline', (string) $variables['title']);
  }

  /**
   * Page edit forms show the collection fields; other types hide them.
   */
  public function testNodeFormAlters(): void {
    [, $child] = $this->createCollection();
    $form_builder = $this->container->get('entity.form_builder');

    $form = $form_builder->getForm($child);
    $this->assertSame('Content Collection', (string) $form['book']['#title']);
    $this->assertSame('Collection', (string) $form['book']['bid']['#title']);
    $this->assertSame('Short', $form['book']['title']['#default_value']);

    $form = $form_builder->getForm(Node::create(['type' => 'post']));
    $this->assertFalse($form['book']['#access']);
  }

  /**
   * The outline form shows the link title read-only, in collection wording.
   */
  public function testOutlineFormAlter(): void {
    [, $child] = $this->createCollection();
    $form = $this->container->get('entity.form_builder')->getForm($child, 'book_outline');

    $this->assertSame('Short', $form['book']['title']['#default_value']);
    $this->assertTrue($form['book']['title']['#disabled']);
    $this->assertContains('ys_book/ys_book', $form['#attached']['library']);
    $this->assertSame('Remove from collection outline', (string) $form['actions']['delete']['#title']);
  }

  /**
   * Saving a custom title stores it, and the node title stores as empty.
   */
  public function testMenuLinkTitleIsSaved(): void {
    [, $child] = $this->createCollection();
    $book_manager = $this->container->get('book.manager');
    $this->assertSame('Short', $book_manager->loadBookLink($child->id(), FALSE)['title']);

    $child->book['title'] = 'Child';
    $child->save();
    $this->assertEmpty($book_manager->loadBookLink($child->id(), FALSE)['title']);
  }

  /**
   * Saving the reorder screen renames the menu link and not the page.
   */
  public function testReorderFormSubmit(): void {
    [$root, $child] = $this->createCollection();
    $cid = 'collection:nav_position:' . $root->id();
    $this->container->get('cache.default')->set($cid, 'stale');

    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$root]);
    $form_state->setValues([
      'table' => ['book-admin-' . $child->id() => ['title' => 'Renamed']],
      'op' => 'Save collection',
    ]);
    $this->container->get('form_builder')->submitForm(BookAdminEditForm::class, $form_state);

    $this->assertSame([], $form_state->getErrors());
    $link = $this->container->get('book.manager')->loadBookLink($child->id(), FALSE);
    $this->assertSame('Renamed', $link['title']);
    $this->assertSame('Child', Node::load($child->id())->label());
    $this->assertFalse($this->container->get('cache.default')->get($cid));
  }

  /**
   * Saving the outline form refreshes the collection navigation.
   */
  public function testOutlineFormSubmit(): void {
    [$root, $child] = $this->createCollection();
    $cid = 'collection:nav_position:' . $root->id();
    $this->container->get('cache.default')->set($cid, 'stale');

    $form_object = $this->container->get('entity_type.manager')->getFormObject('node', 'book_outline');
    $form_object->setEntity($child);
    // Name the button: book's ajax button comes first on this form.
    $form_state = (new FormState())->setValues(['op' => 'Update collection outline']);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);

    $this->assertSame([], $form_state->getErrors());
    $this->assertSame('Update collection outline', (string) $form_state->getTriggeringElement()['#value']);
    $this->assertFalse($this->container->get('cache.default')->get($cid));
  }

}
