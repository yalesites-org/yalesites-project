<?php

namespace Drupal\ys_book\Hook;

use Drupal\book\BookManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\ys_book\BookCollectionManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Form alters for content collections, plus their form callbacks.
 *
 * The callbacks are static because forms store them by class name, so the ones
 * that need services load them from the container.
 */
class FormHooks {
  use StringTranslationTrait;

  /**
   * Constructs a FormHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\book\BookManagerInterface $bookManager
   *   The book manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Routing\RedirectDestinationInterface $redirectDestination
   *   The redirect destination.
   * @param \Drupal\ys_book\BookCollectionManager $collections
   *   The collection manager.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'book.manager')] protected BookManagerInterface $bookManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
    #[Autowire(service: 'redirect.destination')] protected RedirectDestinationInterface $redirectDestination,
    #[Autowire(service: 'ys_book.collection_manager')] protected BookCollectionManager $collections,
  ) {}

  /**
   * Implements hook_form_FORM_ID_alter() for node_form.
   */
  #[Hook('form_node_form_alter')]
  public function nodeFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    /*
     * Only allow the following content types to be part of a book. This is
     * because the book module permissions tie the `administer book outlines`
     * permission to show this option on node edit forms as well.
     */
    $allowedTypes = $this->configFactory->get('book.settings')->get('allowed_types');

    /** @var \Drupal\node\NodeForm $form_object */
    $form_object = $form_state->getFormObject();
    /** @var \Drupal\node\NodeInterface $node */
    $node = $form_object->getEntity();

    if (!in_array($node->getType(), $allowedTypes)) {
      $form['book'] = [
        '#access' => FALSE,
      ];
    }
  }

  /**
   * Implements hook_form_alter().
   */
  #[Hook('form_alter')]
  public function formAlter(&$form, FormStateInterface $form_state, $form_id) {
    $nodeFormIds = [
      'node_page_form',
      'node_page_edit_form',
      'node_page_quick_node_clone_form',
    ];

    // Handle node edit forms with book outline fieldset.
    if (in_array($form_id, $nodeFormIds)) {
      $this->alterPageForm($form, $form_state);
    }

    // Handle book outline form (appears at /node/[nid]/outline).
    // Form ID pattern is node_{content_type}_book_outline_form.
    if (strpos($form_id, '_book_outline_form') !== FALSE) {
      $this->alterOutlineForm($form, $form_state);
    }

    // Warn the editor that deleting a collection's top-level page from Manage
    // Content takes the collection with it.
    if ($form_state->getFormObject() instanceof ContentEntityDeleteForm) {
      $this->addCollectionDeleteNotice($form, $form_state);
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for book_remove_form.
   */
  #[Hook('form_book_remove_form_alter')]
  public function bookRemoveFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Override the description to use YaleSites terminology.
    // In book 2.0.4+, the form uses ConfirmFormBase which renders description
    // via getDescription() method, but we can still override the #markup.
    // Get the node from the form state build info.
    $build_info = $form_state->getBuildInfo();
    if (isset($build_info['args'][0]) && $build_info['args'][0] instanceof NodeInterface) {
      $node = $build_info['args'][0];
      $form['description']['#markup'] = $this->t("Remove '%title' from the collection? You can add it back later using the Content Collection tab in Manage Settings.", ['%title' => $node->label()]);
    }

    // Add cache invalidation submit handler at the form level, never on the
    // confirm button. When the clicked button carries its own #submit array,
    // FormBuilder::doBuildForm() passes it to setSubmitHandlers(), which
    // replaces the form's handlers instead of adding to them. ConfirmFormBase
    // builds this button without a #submit, so attaching one here would
    // discard BookRemoveForm::submitForm() and the removal would never run.
    $form['#submit'][] = [static::class, 'removeFormSubmit'];
  }

  /**
   * Implements hook_form_FORM_ID_alter() for book_admin_edit.
   */
  #[Hook('form_book_admin_edit_alter')]
  public function bookAdminEditFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Replace "book outline" with "collection outline" in the form title.
    if (isset($form['#title'])) {
      $title = (string) $form['#title'];
      $new_title = str_replace('book outline', 'collection outline', $title);
      // Mark as safe HTML to preserve the markup.
      $form['#title'] = Markup::create($new_title);
    }

    // Update save button text from "Save book pages" to "Save collection".
    if (isset($form['save']['#value'])) {
      $form['save']['#value'] = $this->t('Save collection');
    }

    // Add submit handler to save menu link titles to book table
    // instead of node titles.
    array_unshift($form['#submit'], [static::class, 'adminEditTitleSubmit']);

    // Replace node title fields with book menu link title fields
    // in the admin table.
    if (isset($form['table'])) {
      $this->alterAdminTable($form['table']);
    }

    // Add cache invalidation submit handler.
    $form['#submit'][] = [static::class, 'adminEditCacheSubmit'];
  }

  /**
   * Submit handler for node forms to process menu link title.
   */
  public static function nodeFormSubmit(array &$form, FormStateInterface $form_state): void {
    $book_values = $form_state->getValue('book');
    if (!isset($book_values) || empty($book_values['bid']) || $book_values['bid'] == '0') {
      return;
    }

    /** @var \Drupal\node\NodeInterface $node */
    $node = $form_state->getFormObject()->getEntity();

    // Process the title.
    $title = NULL;
    if (isset($book_values['title'])) {
      $title = trim($book_values['title']);
      $node_title = $node->label();
      // If title is empty or matches node title, set to NULL
      // so it uses node title.
      if (empty($title) || $title === $node_title) {
        $title = NULL;
      }
    }

    // Set the processed title in book values so it's available in hooks.
    $book_values['title'] = $title;
    $form_state->setValue('book', $book_values);
  }

  /**
   * Submit handler for book admin edit form to save menu link titles.
   */
  public static function adminEditTitleSubmit(array &$form, FormStateInterface $form_state): void {
    \Drupal::service(static::class)->saveAdminEditTitles($form, $form_state);
  }

  /**
   * Submit handler for book outline form to invalidate collection nav cache.
   */
  public static function outlineFormSubmit($form, FormStateInterface $form_state): void {
    \Drupal::service(static::class)->invalidateOutlineCaches($form_state);
  }

  /**
   * Submit handler for book remove form to invalidate collection nav cache.
   */
  public static function removeFormSubmit($form, FormStateInterface $form_state): void {
    \Drupal::service(static::class)->invalidateRemovedPageCaches($form_state);
  }

  /**
   * Submit handler for book admin edit form to invalidate collection nav cache.
   */
  public static function adminEditCacheSubmit($form, FormStateInterface $form_state): void {
    if (isset($form['#node']) && !empty($form['#node']->book['bid'])) {
      \Drupal::service('ys_book.collection_manager')->invalidateNavCache($form['#node']->book['bid']);
    }
  }

  /**
   * Saves changed menu link titles from the collection reorder table.
   *
   * @param array $form
   *   The book admin edit form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function saveAdminEditTitles(array $form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    if (!isset($values['table'])) {
      return;
    }

    $nodeStorage = $this->entityTypeManager->getStorage('node');

    foreach (Element::children($form['table']) as $key) {
      if (!isset($form['table'][$key]['#item']) || !isset($values['table'][$key])) {
        continue;
      }

      $row = $form['table'][$key];
      $row_values = $values['table'][$key];
      $nid = $row_values['nid'] ?? NULL;

      if (!$nid) {
        continue;
      }

      $default_title = $row['title']['#default_value'] ?? NULL;
      $new_title = trim($row_values['title'] ?? '');

      // If title changed, save to book table.
      if ($default_title !== $new_title) {
        $link = $this->bookManager->loadBookLink($nid, FALSE);
        if ($link && !empty($link['bid'])) {
          /** @var \Drupal\node\NodeInterface $node */
          $node = $nodeStorage->load($nid);

          // Save NULL if title is empty or matches node title.
          $title_to_save = (!empty($new_title) && $node && $new_title !== $node->label())
            ? $new_title
            : NULL;

          $this->database->update('book')
            ->fields(['title' => $title_to_save])
            ->condition('nid', $nid)
            ->execute();

          // See EntityHooks::saveMenuLinkTitle() for why this is required:
          // BookManager::doBookTreeBuild() permanently caches the tree under
          // a 'bid:<bid>' tag that this raw title update wouldn't otherwise
          // invalidate.
          Cache::invalidateTags(['bid:' . $link['bid']]);
        }
      }

      // Restore original value to prevent
      // default handler from updating node title.
      $form_state->setValue(['table', $key, 'title'], $default_title);
    }
  }

  /**
   * Refreshes the collections a page belonged to on the outline form.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function invalidateOutlineCaches(FormStateInterface $form_state): void {
    $book = $form_state->getValue('book');
    if (!empty($book['bid'])) {
      $this->collections->invalidateNavCache($book['bid']);
    }
    // Also invalidate the original book if the node moved books.
    if (!empty($book['original_bid']) && $book['original_bid'] != $book['bid']) {
      $this->collections->invalidateNavCache($book['original_bid']);
    }
  }

  /**
   * Refreshes a collection after a page was removed from it.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function invalidateRemovedPageCaches(FormStateInterface $form_state): void {
    $build_info = $form_state->getBuildInfo();
    if (isset($build_info['args'][0]) && $build_info['args'][0] instanceof NodeInterface) {
      $node = $build_info['args'][0];
      if (!empty($node->book['bid'])) {
        // BookRemoveForm::submitForm() has already deleted this node's outline
        // row by the time this runs, so the node is no longer a member of the
        // collection and getAllBookNids() will not return it. Add it
        // explicitly: the form redirects the editor straight to this page,
        // which must re-render without the collection navigation.
        $bid = (int) $node->book['bid'];
        $nids = $this->collections->getAllBookNids($bid);
        $nids[] = $node->id();
        $this->collections->invalidateNavCache($bid, $nids);
      }
    }
  }

  /**
   * Relabels the collection fields on page forms and adds the link title.
   */
  protected function alterPageForm(array &$form, FormStateInterface $form_state): void {
    $form['book']['#title'] = $this->t('Content Collection');
    $form['book']['bid']['#title'] = $this->t('Collection');
    $form['book']['bid']['#description'] = $this->t('Your page will be a part of the selected collection');
    $form['book']['help_text'] = [
      '#type' => 'markup',
      '#markup' => $this->t('Content Collections provide a way to create secondary navigation on your webpage. When you organize content into Collections, they become navigation sections. Your content can appear in both the main navigation and Content Collections'),
      '#weight' => -10,
    ];

    // Add Menu link title field to sidebar widget.
    /** @var \Drupal\node\NodeInterface $node */
    $node = $form_state->getFormObject()->getEntity();

    // Get current book link if node is already in a collection.
    $default_title = $node->label();
    if (!$node->isNew()) {
      // Use $translate = FALSE to get raw database value before
      // bookLinkTranslate overwrites it.
      $book_link = $this->bookManager->loadBookLink($node->id(), FALSE);
      if ($book_link && !empty($book_link['title'])) {
        $default_title = $book_link['title'];
      }
    }

    $form['book']['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Menu link title'),
      '#description' => $this->t('The title to display in the Content Collection menu. If left empty, the page title will be used.'),
      '#default_value' => $default_title,
      '#weight' => -4,
      '#maxlength' => 255,
      '#states' => [
        'visible' => [
          ':input[name="book[bid]"]' => ['!value' => '0'],
        ],
      ],
    ];

    // Add submit handler to process the title field.
    $handler = [static::class, 'nodeFormSubmit'];
    if (!in_array($handler, $form['#submit'] ?? [])) {
      array_unshift($form['#submit'], $handler);
    }

    // Replace prefix.
    if (isset($form['book']['pid']['#prefix'])) {
      $form['book']['pid']['#prefix'] = str_replace(
        '<em>' . $this->t('No book selected.') . '</em>',
        '<em>' . $this->t('No collection selected.') . '</em>',
        $form['book']['pid']['#prefix']
      );
    }
  }

  /**
   * Gives the outline form collection wording and a read-only link title.
   */
  protected function alterOutlineForm(array &$form, FormStateInterface $form_state): void {
    // Change "Book outline" fieldset title to "Collection outline".
    if (isset($form['book']['#title'])) {
      $form['book']['#title'] = $this->t('Collection outline');
    }

    // Change "Book" to "Collection" and update description.
    if (isset($form['book']['bid']['#title'])) {
      $form['book']['bid']['#title'] = $this->t('Collection');
    }
    if (isset($form['book']['bid']['#description'])) {
      $form['book']['bid']['#description'] = $this->t('Your page will be a part of the selected collection.');
    }

    // Add Menu link title field.
    /** @var \Drupal\node\NodeInterface $node */
    $node = $form_state->getFormObject()->getEntity();
    // Use $translate = FALSE to get raw database value before
    // bookLinkTranslate overwrites it.
    $book_link = $this->bookManager->loadBookLink($node->id(), FALSE);

    // Default to node title if no custom title exists.
    $default_title = $node->label();
    if ($book_link && !empty($book_link['title'])) {
      $default_title = $book_link['title'];
    }

    $form['book']['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Menu link title'),
      '#description' => $this->t('The title to display in the Content Collection menu. To edit this field, edit the page and use the "Menu link title" field in the Content Collection sidebar widget.'),
      '#default_value' => $default_title,
      '#weight' => -4,
      '#maxlength' => 255,
      '#disabled' => TRUE,
    ];

    // Attach CSS library for disabled field styling.
    $form['#attached']['library'][] = 'ys_book/ys_book';

    // Update button text.
    if (isset($form['actions']['submit']['#value'])) {
      $current_value = (string) $form['actions']['submit']['#value'];
      $form['actions']['submit']['#value'] = str_replace(
        ['book outline', 'book'],
        ['collection outline', 'collection'],
        $current_value
      );
    }

    if (isset($form['actions']['delete']['#title'])) {
      $form['actions']['delete']['#title'] = $this->t('Remove from collection outline');
    }

    // Add cache invalidation submit handler. Unlike the remove confirm
    // form, this is an entity form whose button already carries its own
    // handlers (EntityForm::actions() sets ::submitForm and ::save),
    // so appending here runs after them instead of replacing them.
    $form['actions']['submit']['#submit'][] = [static::class, 'outlineFormSubmit'];
  }

  /**
   * Explains that a deleted collection root's sub-pages are kept.
   *
   * The Manage Content delete route uses the generic content-delete
   * confirmation, whose only description is "This action cannot be undone".
   * Losing a whole collection to it is a surprise worth spelling out, the way
   * the Manage Content Collections confirmation already does.
   *
   * Contrib book adds its own warning to the same page, so this also takes that
   * one away -- see the comment at the unset() below. Adding ours and removing
   * contrib's happen together, under one condition, so the editor can never be
   * left reading both or neither.
   *
   * @param array $form
   *   The delete confirmation form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @see \Drupal\ys_book\Form\BookCollectionDeleteForm::getDescription()
   */
  protected function addCollectionDeleteNotice(array &$form, FormStateInterface $form_state): void {
    $node = $form_state->getFormObject()->getEntity();

    // Only a collection's top-level page loses a collection when it is deleted.
    if (!$node instanceof NodeInterface || !$this->collections->isCollectionTop($node)) {
      return;
    }

    // A collection that is only its top-level page has no sub-pages to explain.
    if (count($this->collections->getAllBookNids((int) $node->id())) < 2) {
      return;
    }

    // Contrib's book_form_node_confirm_form_alter() has already put "the child
    // pages will be relocated automatically" on this page. That stopped being
    // true for a collection's top page when EntityHooks::nodePredelete()
    // started taking the collection apart and leaving its pages standalone, and
    // read together with the copy below it tells the editor two contradictory
    // things about the same irreversible action. It is still accurate for a
    // page in the middle of a collection, which never reaches this point.
    // (Both modules are weight 0 and ModuleHandler::alter() runs a module's
    // alters as a block, so every book alter has run by the time any ys_book
    // one does.)
    unset($form['book_warning']);

    $form['ys_book_collection_notice'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("This page is the top of a content collection. Deleting it removes the collection's shared navigation and grouping. The other pages in the collection won't be deleted; they'll stay published as standalone content."),
      // Lead with the collection-specific consequence, ahead of the generic
      // "This action cannot be undone" the confirm form adds at weight 0.
      '#weight' => -10,
    ];
  }

  /**
   * Turns the reorder table's title column into menu link title fields.
   */
  protected function alterAdminTable(array &$table): void {
    // Change the table header from "Title" to "Menu link title".
    if (isset($table['#header']) && is_array($table['#header'])) {
      $table['#header'][0] = $this->t('Menu link title');

      // Contrib builds these cells as plain strings, so they render a <th>
      // with no scope. Promote each to an array to carry the attribute,
      // normalizing rather than assuming a string so a later contrib change
      // cannot nest a cell inside itself; any key that is not
      // data/header/colspan/class/sort/field is passed through to the <th>
      // by template_preprocess_table().
      foreach ($table['#header'] as $index => $cell) {
        $cell = is_array($cell) ? $cell : ['data' => $cell];
        $cell['scope'] = 'col';
        $table['#header'][$index] = $cell;
      }
    }

    $destination = $this->redirectDestination->getAsArray();
    $nodeStorage = $this->entityTypeManager->getStorage('node');

    foreach (Element::children($table) as $key) {
      if (isset($table[$key]['title'])) {
        // Get the book link to retrieve the custom menu title.
        $nid = $table[$key]['#nid'] ?? NULL;
        if ($nid) {
          $book_link = $this->bookManager->loadBookLink($nid, FALSE);
          $default_title = $book_link['title'] ?? NULL;

          // If no custom title, use node title as default.
          if (empty($default_title)) {
            /** @var \Drupal\node\NodeInterface $node */
            $node = $nodeStorage->load($nid);
            if ($node) {
              $default_title = $node->label();
            }
          }

          // Replace the node title field with a book menu link title field.
          $table[$key]['title'] = [
            '#type' => 'textfield',
            '#title' => $this->t('Menu link title'),
            '#title_display' => 'hidden',
            '#default_value' => $default_title,
            '#required' => TRUE,
            '#wrapper_attributes' => ['class' => ['container-inline']],
            '#attributes' => ['class' => ['book-admin-title']],
          ];
        }
        else {
          $table[$key]['title']['#required'] = TRUE;
        }
      }

      // Add Remove action to operations column if it exists.
      if (isset($table[$key]['operations']) && isset($table[$key]['#nid'])) {
        $nid = $table[$key]['#nid'];
        /** @var \Drupal\node\NodeInterface $node */
        $node = $nodeStorage->load($nid);

        if ($node && $this->bookManager->checkNodeIsRemovable($node)) {
          $table[$key]['operations']['#links']['remove'] = [
            'title' => $this->t('Remove'),
            'url' => Url::fromRoute('entity.node.book_remove_form', ['node' => $nid]),
            'query' => $destination,
          ];
        }
      }
    }
  }

}
