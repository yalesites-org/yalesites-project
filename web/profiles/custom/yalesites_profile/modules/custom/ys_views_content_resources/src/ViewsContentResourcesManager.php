<?php

namespace Drupal\ys_views_content_resources;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityDisplayRepository;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\node\NodeInterface;
use Drupal\views\Views;
use Drupal\ys_views_basic\ViewArgumentJson;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Service for managing the Views Basic plugins.
 */
class ViewsContentResourcesManager extends ControllerBase implements ContainerInjectionInterface {

  /**
   * Allowed view modes for users to select.
   *
   * Format:
   * 'view_modes' => [
   *   'view_mode_machine_name1' => 'Human readable label 1',
   *   'view_mode_machine_name2' => 'Human readable label 2',
   * ],
   *
   * @var array
   */

  const ALLOWED_VIEW_MODES = [
    'card' => [
      'label' => 'Card Grid',
      'img' => '/profiles/custom/yalesites_profile/modules/custom/ys_views_basic/assets/icons/display-type-card-grid.svg',
      'img_alt' => 'Icon showing 3 generic cards next to each other. Image placement is on the top of each card.',
    ],
    'portrait_grid' => [
      'label' => 'Portrait Grid',
      'img' => '/profiles/custom/yalesites_profile/modules/custom/ys_views_basic/assets/icons/display-type-portrait-grid.svg',
      'img_alt' => 'Placeholder icon for portrait grid display mode.',
    ],
    'list_item' => [
      'label' => 'List',
      'img' => '/profiles/custom/yalesites_profile/modules/custom/ys_views_basic/assets/icons/display-type-list-view.svg',
      'img_alt' => 'Icon showing 3 generic list items one on top of the other. Image placement is on the left of each list item.',
    ],
    'condensed' => [
      'label' => 'Condensed',
      'img' => '/profiles/custom/yalesites_profile/modules/custom/ys_views_basic/assets/icons/display-type-condensed.svg',
      'img_alt' => 'Icon showing 3 generic list items one on top of the other with no images on the items.',
    ],
  ];

  /**
   * Default pin label.
   */
  const DEFAULT_PIN_LABEL = 'Pinned';

  /**
   * Longest label accepted for the pin and category filter labels.
   */
  const MAX_LABEL_LENGTH = 255;

  /**
   * Fields the search filter can search, as offered by the block form.
   */
  const ALLOWED_SEARCH_FIELDS = [
    'title',
    'field_teaser_text',
    'field_teaser_title',
    'field_journal_publication_name',
  ];

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The entity display repository.
   *
   * @var \Drupal\Core\Entity\EntityDisplayRepository
   */
  protected $entityDisplayRepository;

  /**
   * The term storage.
   *
   * @var \Drupal\taxonomy\TermStorageInterface
   */
  protected $termStorage;

  /**
   * The route match service.
   *
   * @var \Drupal\Core\Routing\RouteMatchInterface
   */
  protected $routeMatch;

  /**
   * The cache tags invalidator.
   *
   * @var \Drupal\Core\Cache\CacheTagsInvalidatorInterface
   */
  protected $cacheTagsInvalidator;

  /**
   * Constructs a new ViewsBasicManager object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    EntityDisplayRepository $entity_display_repository,
    RouteMatchInterface $route_match,
    CacheTagsInvalidatorInterface $cache_tags_invalidator,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityDisplayRepository = $entity_display_repository;
    $this->termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
    $this->routeMatch = $route_match;
    $this->cacheTagsInvalidator = $cache_tags_invalidator;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_display.repository'),
      $container->get('current_route_match'),
      $container->get('cache_tags.invalidator'),
    );
  }

  /**
   * Initializes the view based on the content type.
   *
   * @return \Drupal\views\ViewExecutable
   *   The view object.
   */
  public function initView() {
    return Views::getView('content_resources');
  }

  /**
   * Sets up the view with the parameters.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view object.
   * @param string $params
   *   The JSON encoded string of parameters.
   *
   * @return void
   *   No return value.
   */
  public function setupView(&$view, $params = []) {
    static $setupRunning;
    if ($setupRunning) {
      return;
    }
    $setupRunning = TRUE;
    // On AJAX requests the parameters come from the request, so anything
    // that is not a known value falls back to a safe default.
    $paramsDecoded = is_string($params) ? json_decode($params, TRUE) : NULL;
    if (!is_array($paramsDecoded)) {
      $paramsDecoded = [];
    }
    $pinned_to_top = isset($paramsDecoded['pinned_to_top']) ? (bool) $paramsDecoded['pinned_to_top'] : FALSE;

    $view->setDisplay('block_1');

    $filterType = self::getValidatedFilterType($paramsDecoded['filters']['types'] ?? NULL);

    // Retrieve the current filter options from the view's display settings.
    $filters = $view->getDisplay()->getOption('filters');

    // Mapping content types to their respective category filters.
    $category_filters = [
      'resource' => 'field_category_target_id',
    ];

    $category_filter_name = $category_filters[$filterType] ?? NULL;

    // Show the exposed filter 'Category'.
    if (!empty($paramsDecoded['exposed_filter_options']['show_category_filter']) && $category_filter_name) {
      $filters_to_unset = match ($filterType) {
        'resource' => [
          // 'field_category_target_id',
        ],
        default => [],
      };

      // Remove the filters that are not relevant to the current type.
      foreach ($filters_to_unset as $filter) {
        unset($filters[$filter]);
      }

      // Check if 'category_included_terms' is provided for the current
      // filter type.
      $categoryParentId = self::getValidatedTermId($paramsDecoded['category_included_terms'] ?? NULL);
      if ($categoryParentId) {
        $vid = "resource_category";

        // Limit the filter to specific terms if provided.
        $filters[$category_filter_name]['value'] = $this->getChildTermsByParentId($categoryParentId, $vid);
        $filters[$category_filter_name]['limit'] = TRUE;
        $filters[$category_filter_name]['expose']['reduce'] = TRUE;
      }

      // Set a custom label for the 'Category' filter if provided.
      $categoryLabel = self::getValidatedLabel($paramsDecoded['category_filter_label'] ?? NULL, '');
      if ($categoryLabel !== '') {
        $filters[$category_filter_name]['expose']['label'] = $categoryLabel;
      }
    }
    else {
      // Remove all category filters if 'show_category_filter' is not set or
      // category filter name is not defined.
      foreach ($category_filters as $filter_name) {
        unset($filters[$filter_name]);
      }
    }

    // Custom vocab filter.
    if (!empty($paramsDecoded['exposed_filter_options']['show_custom_vocab_filter'])) {
      // Get the label of the custom vocab.
      $custom_vocab_label = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->load('custom_vocab')->label();
      $filters['field_custom_vocab_target_id']['expose']['label'] = $custom_vocab_label;

      // Check if 'custom_vocab_included_terms' is provided for the current
      // filter type.
      $customVocabParentId = self::getValidatedTermId($paramsDecoded['custom_vocab_included_terms'] ?? NULL);
      if ($customVocabParentId) {
        // Determine the vocabulary ID based on the selected filter type.
        $vid = 'custom_vocab';

        // Limit the filter to specific terms if provided.
        $filters['field_custom_vocab_target_id']['value'] = $this->getChildTermsByParentId($customVocabParentId, $vid);
        $filters['field_custom_vocab_target_id']['limit'] = TRUE;
        $filters['field_custom_vocab_target_id']['expose']['reduce'] = TRUE;
      }
    }
    else {
      // Remove filter if 'show filter' field is not set.
      unset($filters['field_custom_vocab_target_id']);
    }

    // Exposed filters.
    $exposed_filters = [
      'show_audience_filter' => 'field_audience_target_id',
      'show_academic_year_filter' => 'field_academic_years_target_id',
      'show_discipline_filter' => 'field_discipline_target_id',
      'show_areas_of_study_filter' => 'field_areas_of_study_target_id',
      'show_geographic_areas_filter' => 'field_geographic_areas_target_id',
    ];

    foreach ($exposed_filters as $exposed_filter_option => $filter_name) {
      if (!isset($paramsDecoded['exposed_filter_options'][$exposed_filter_option])) {
        unset($filters[$filter_name]);
      }
    }

    if (!isset($paramsDecoded['exposed_filter_options']['show_search_filter'])) {
      unset($filters['combine']);
    }
    else {
      $paramsDecoded['search_fields'] = self::getValidatedSearchFields($paramsDecoded['search_fields'] ?? NULL);

      // Legacy: map old journal publication name filter to search fields.
      if (!empty($paramsDecoded['exposed_filter_options']['show_journal_publication_name_filter'])
          && empty($paramsDecoded['search_fields'])) {
        $paramsDecoded['search_fields'] = [
          'title' => 'title',
          'field_teaser_text' => 'field_teaser_text',
          'field_teaser_title' => 'field_teaser_title',
          'field_journal_publication_name' => 'field_journal_publication_name',
        ];
      }

      if (!empty($paramsDecoded['search_fields']) && is_array($paramsDecoded['search_fields'])) {
        $selectedFields = array_filter($paramsDecoded['search_fields']);
        if (empty($selectedFields)) {
          $selectedFields = [
            'title' => 'title',
            'field_teaser_text' => 'field_teaser_text',
            'field_teaser_title' => 'field_teaser_title',
          ];
        }
        $fieldsArray = [];
        foreach ($selectedFields as $field) {
          $fieldsArray[$field] = $field;
        }
        $filters['combine']['fields'] = $fieldsArray;
      }
    }

    // Remove legacy journal publication name filter.
    unset($filters['field_journal_publication_name_value']);

    if (!isset($paramsDecoded['exposed_filter_options']['show_year_filter'])) {
      unset($filters['resource_year_filter']);
    }

    // Set the modified filters back to the view display options.
    $view->getDisplay()->setOption('filters', $filters);

    /*
     * Sets the arguments that will get passed to contextual filters as well
     * as to the custom sort plugin (ViewsBasicSort), custom style
     * plugin (ViewsBasicDynamicStyle), and custom pager
     * (ViewsBasicFullPager).
     *
     * This is coded this way to work with Ajax pagers specifically as
     * without arguments, the subsequent Ajax calls to load more data do not
     * know what sorting, filters, view modes, or number if items in the pager
     * to use.
     *
     * The order of these arguments is required as follows:
     * 0) Content type machine name (can combine content types with + or ,)
     * 1) Taxonomy term ID to include (can combine with + or ,)
     * 2) Taxonomy term ID to exclude (can combine with + or ,)
     * 3) Sort field and direction (in format field_name:ASC)
     * 4) View mode machine name (i.e. teaser)
     * 5) Items per page (set to 0 for all items)
     * 6) Event time period (future, past, all)
     */

    $termsIncludeArray = [];
    $termsExcludeArray = [];

    // Get terms to include.
    if (is_array($paramsDecoded['filters']['terms_include'] ?? NULL)) {
      foreach ($paramsDecoded['filters']['terms_include'] as $term) {
        if (self::isValidTermValue($term)) {
          $termsIncludeArray[] = $this->getTermId($term);
        }
      }
    }

    // Get terms to exclude.
    if (is_array($paramsDecoded['filters']['terms_exclude'] ?? NULL)) {
      foreach ($paramsDecoded['filters']['terms_exclude'] as $term) {
        if (self::isValidTermValue($term)) {
          $termsExcludeArray[] = $this->getTermId($term);
        }
      }
    }

    // Set operator: "+" is "OR" and "," is "AND".
    $operator = in_array($paramsDecoded['operator'] ?? NULL, ['+', ','], TRUE) ? $paramsDecoded['operator'] : '+';

    // Fix for older setting terms for nodes not saved with the new storage.
    if (isset($termsIncludeArray[0]) && is_array($termsIncludeArray[0])) {
      foreach ($termsIncludeArray as $terms) {
        $termsIncludeArrayFixed[] = $terms['target_id'];
      }
      $termsIncludeArray = $termsIncludeArrayFixed;
    }
    if (isset($termsExcludeArray[0]) && is_array($termsExcludeArray[0])) {
      foreach ($termsExcludeArray as $terms) {
        $termsExcludeArrayFixed[] = $terms['target_id'];
      }
      $termsExcludeArray = $termsExcludeArrayFixed;
    }
    // End fix.
    $termsInclude = (count($termsIncludeArray) != 0) ? implode($operator, $termsIncludeArray) : 'all';
    $termsExclude = (count($termsExcludeArray) != 0) ? implode($operator, $termsExcludeArray) : NULL;

    // Determine if we are in a state where field_options doesn't yet exist
    // (pre-existing view)
    $no_field_display_options_saved = !array_key_exists('field_options', $paramsDecoded) || !is_array($paramsDecoded['field_options']);

    // Legacy mapping: show_publication → individual fields.
    if (!$no_field_display_options_saved && isset($paramsDecoded['field_options']['show_publication'])) {
      $legacyValue = !empty($paramsDecoded['field_options']['show_publication']);
      $paramsDecoded['field_options']['show_journal_name'] ??= $legacyValue;
      $paramsDecoded['field_options']['show_journal_issue'] ??= $legacyValue;
      $paramsDecoded['field_options']['show_authors'] ??= $legacyValue;
      $paramsDecoded['field_options']['show_publish_date'] ??= $legacyValue;
    }

    $field_display_options = [
      'show_category' => (int) !empty($paramsDecoded['field_options']['show_category']),
      'show_thumbnail' => (int) $no_field_display_options_saved || !empty($paramsDecoded['field_options']['show_thumbnail']),
      'show_journal_name' => (int) !empty($paramsDecoded['field_options']['show_journal_name']),
      'show_journal_issue' => (int) !empty($paramsDecoded['field_options']['show_journal_issue']),
      'show_authors' => (int) !empty($paramsDecoded['field_options']['show_authors']),
      'show_publish_date' => (int) !empty($paramsDecoded['field_options']['show_publish_date']),
      'show_discipline' => (int) !empty($paramsDecoded['field_options']['show_discipline']),
      'show_teaser_text' => (int) !empty($paramsDecoded['field_options']['show_teaser_text']),
      'show_tags' => (int) !empty($paramsDecoded['field_options']['show_tags']),
    ];

    if (($paramsDecoded['display'] ?? NULL) == 'all') {
      $itemsLimit = 0;
    }
    else {
      $itemsLimit = isset($paramsDecoded['limit']) ? max(0, (int) $paramsDecoded['limit']) : NULL;
    }

    $pin_label = self::getValidatedLabel($paramsDecoded['pin_label'] ?? NULL, self::DEFAULT_PIN_LABEL);

    if (!$pinned_to_top) {
      $pin_label = NULL;
    }

    $pin_options = [
      'pinned_to_top' => $pinned_to_top,
      'pin_label' => $pin_label,
    ];

    /*
     * End setting dynamic arguments.
     */

    /*
     * Includes current node, if specified in settings.
     */
    $includeCurrent = $paramsDecoded['show_current_entity'] ?? 0;
    if (!$includeCurrent) {
      $node = $this->routeMatch->getParameter('node');
      if ($node instanceof NodeInterface) {
        $currentNid = $node->id();
        /** @var Drupal\views\Plugin\views\query\Sql $query */
        $query = $view->getQuery();
        $baseTableAlias = $query->ensureTable('node_field_data');
        if ($baseTableAlias) {
          $query->addWhere(0, "$baseTableAlias.nid", $currentNid, '<>');
        }
      }
    }

    /*
     * End include current node.
     */

    // The JSON arguments go through ViewArgumentJson so a slash in a label
    // does not split them on the search and pager requests, which rebuild
    // the listing from original_settings.
    $view_args = [
      'type' => 'resource',
      'terms_include' => $termsInclude,
      'terms_exclude' => $termsExclude,
      'sort' => $this->getValidatedSort($paramsDecoded['sort_by'] ?? NULL),
      'view' => self::getValidatedViewMode($paramsDecoded['view_mode'] ?? NULL),
      'items' => $itemsLimit,
      'offset' => max(0, (int) ($paramsDecoded['offset'] ?? 0)),
      'field_display_options' => ViewArgumentJson::encode($field_display_options),
      'pin_settings' => ViewArgumentJson::encode($pin_options),
      'original_settings' => is_string($params) ? ViewArgumentJson::escapeSlashes($params) : $params,
    ];

    $view->setArguments($view_args);
    // See ViewsBasicFullPager::query().
    $view->setOffset((int) $view_args['offset']);
    $view->execute();

    // Unset the pager. Needs to be done after view->execute();
    if (($paramsDecoded['display'] ?? NULL) != "pager") {
      unset($view->pager);
    }

    $view = $view->preview();
    // preview() returns NULL or FALSE when there is nothing to render; see
    // ViewsBasicManager::setupView(). No early return: the re-entry flag
    // below must still be cleared.
    if (!is_array($view)) {
      $view = [];
    }
    // Add cache keys for each display option.
    // This ensures that if the options for showing categories, tags,
    // or thumbnails change, the cache will be invalidated,
    // and the view will be re-rendered with the new options.
    if (!empty($view['#rows']['#rows'])) {
      foreach ($view['#rows']['#rows'] as &$resultRow) {
        $resultRow['#cache']['keys'][] = $pin_options['pinned_to_top'];
        $resultRow['#cache']['keys'][] = $pin_options['pin_label'];

        $resultRow['#cache']['contexts'][] = 'url.query_args:page';
      }
    }

    $setupRunning = FALSE;
  }

  /**
   * Retrieves an overridden Views Basic Scaffold view.
   *
   * Views Basic Scaffold view is overridden with the data from the parameters.
   *
   * @param string $type
   *   Type of view output: 'rendered' (used to allow 'count').
   * @param string $params
   *   JSON of the parameter settings.
   *
   * @return array|int
   *   An array of a rendered view or a count of the number of results based
   *   on the parameters specified.
   */
  public function getView($type, $params) {
    // Prevents views recursion.
    static $running;
    if ($running) {
      return NULL;
    }
    $running = TRUE;

    // Set up the view.
    $view = $this->initView();
    $this->setupView($view, $params);

    // End current view run.
    $running = FALSE;

    return $view;
  }

  /**
   * Returns an array of view mode machine names and the human readable name.
   *
   * @return array
   *   An array of human readable view modes, with machine name as the key.
   */
  public function viewModeList() {
    foreach (self::ALLOWED_VIEW_MODES as $machine_name => $viewMode) {
      $viewModes[$machine_name] = $viewMode['label'] . "<img src='{$viewMode['img']}' alt='{$viewMode['img_alt']}'>";
    }

    return $viewModes;
  }

  /**
   * Returns an array of sort by machine names and the human readable name.
   *
   * @return array
   *   An array of human readable sorts, with machine name as the key.
   */
  public function sortByList() {
    return [
      'field_publish_date:DESC' => 'Published Date - newer first',
      'field_publish_date:ASC' => 'Published Date - older first',
    ];
  }

  /**
   * Returns the content type filter string from the stored types.
   *
   * @param mixed $types
   *   The content type machine names read from the stored parameters.
   *
   * @return string
   *   The string types joined with "+", or "resource" when the input is not
   *   an array or holds no string.
   */
  public static function getValidatedFilterType($types): string {
    if (!is_array($types)) {
      return 'resource';
    }
    $types = array_filter($types, 'is_string');
    return $types ? implode('+', $types) : 'resource';
  }

  /**
   * Returns the sort to use.
   *
   * @param mixed $sortBy
   *   The requested sort, in the format "field_name:DIRECTION".
   *
   * @return string
   *   The requested sort when it is listed in sortByList(), otherwise the
   *   first listed sort.
   */
  public function getValidatedSort($sortBy): string {
    $sorts = $this->sortByList();
    if (is_string($sortBy) && isset($sorts[$sortBy])) {
      return $sortBy;
    }
    return array_key_first($sorts);
  }

  /**
   * Returns the view mode to use.
   *
   * @param mixed $viewMode
   *   The requested view mode machine name.
   *
   * @return string
   *   The requested view mode when it is listed in ALLOWED_VIEW_MODES,
   *   otherwise the first listed view mode.
   */
  public static function getValidatedViewMode($viewMode): string {
    if (is_string($viewMode) && isset(self::ALLOWED_VIEW_MODES[$viewMode])) {
      return $viewMode;
    }
    return array_key_first(self::ALLOWED_VIEW_MODES);
  }

  /**
   * Returns a label to show, as plain text.
   *
   * @param mixed $label
   *   The requested label.
   * @param string $default
   *   The label to use when the requested one is not usable.
   *
   * @return string
   *   The requested label when it is a string of at most MAX_LABEL_LENGTH
   *   characters with no markup or control characters, otherwise the default.
   */
  public static function getValidatedLabel($label, string $default): string {
    if (!is_string($label)) {
      return $default;
    }
    $label = trim($label);
    if ($label === ''
      || mb_strlen($label) > self::MAX_LABEL_LENGTH
      || strip_tags($label) !== $label
      || preg_match('/[\x00-\x1F\x7F]/', $label)) {
      return $default;
    }
    return $label;
  }

  /**
   * Returns the term ID to use.
   *
   * @param mixed $termId
   *   The requested parent term ID.
   *
   * @return int|null
   *   The requested ID when it is a whole number above zero, otherwise NULL.
   */
  public static function getValidatedTermId($termId): ?int {
    if (is_int($termId)) {
      return $termId > 0 ? $termId : NULL;
    }
    if (is_string($termId) && ctype_digit($termId) && (int) $termId > 0) {
      return (int) $termId;
    }
    return NULL;
  }

  /**
   * Returns the search fields to use.
   *
   * @param mixed $fields
   *   The requested search fields, as submitted by the block form's checkboxes.
   *
   * @return array|null
   *   The selected fields that are listed in ALLOWED_SEARCH_FIELDS, keyed by
   *   field name, or the default fields when none are. NULL when the input is
   *   not an array or empty, so the caller leaves the view's own fields alone.
   */
  public static function getValidatedSearchFields($fields): ?array {
    if (!is_array($fields) || !$fields) {
      return NULL;
    }
    $valid = [];
    foreach (array_filter($fields) as $field) {
      if (is_string($field) && in_array($field, self::ALLOWED_SEARCH_FIELDS, TRUE)) {
        $valid[$field] = $field;
      }
    }
    // Nothing usable selected: search the default fields, as an empty
    // selection always has.
    return $valid ?: [
      'title' => 'title',
      'field_teaser_text' => 'field_teaser_text',
      'field_teaser_title' => 'field_teaser_title',
    ];
  }

  /**
   * Returns a label given a content type and optional sub parameter.
   *
   * @param string $content_type
   *   Machine name of an entity type.
   * @param string $label_type
   *   Type of label to get: entity, view_mode, or sort_by.
   * @param string $sub_param
   *   Sub parameter name: view_mode or sort_by.
   *
   * @return string
   *   Human readable view mode label.
   */
  public function getLabel($content_type, $label_type, $sub_param = NULL) {
    return 'Resources';
  }

  /**
   * Returns a tag label given a term ID.
   *
   * @param int $tag
   *   The taxonomy term ID.
   *
   * @return string
   *   The label of the taxonomy term or empty string.
   */
  public function getTagLabel($tag) : string {
    $term = $this->termStorage->load($tag);
    return ($term) ? $term->name->value : '';
  }

  /**
   * Returns a default value for a parameter to auto-select one in the list.
   *
   * @param string $type
   *   An internal machine name for the type of default parameter to retrieve.
   * @param string $params
   *   The full stringified JSON encoded list of parameters.
   *
   * @return string
   *   The machine default value.
   */
  public function getDefaultParamValue($type, $params) {
    $paramsDecoded = json_decode($params, TRUE);
    $defaultParam = NULL;

    switch ($type) {
      /* @todo Currently, this only selects the first entity type which is
       * okay since there is only a simple dropdown for now. We should change
       * this to better support multiple entity types.
       */
      case 'types':
        if (!empty($paramsDecoded['filters']['types'][0])) {
          $defaultParam = $paramsDecoded['filters']['types'][0];
        }
        break;

      case 'terms_include':
      case 'terms_exclude':
        if (!empty($paramsDecoded['filters'][$type])) {
          foreach ($paramsDecoded['filters'][$type] as $term) {
            $defaultParam[] = $this->getTermId($term);
          }
        }
        break;

      case 'view_mode':
        $defaultParam = (empty($paramsDecoded['view_mode'])) ? 'card' : $paramsDecoded['view_mode'];
        break;

      case 'operator':
        $defaultParam = (empty($paramsDecoded['operator'])) ? '+' : $paramsDecoded['operator'];
        break;

      case 'limit':
        $defaultParam = (empty($paramsDecoded['limit'])) ? 10 : (int) $paramsDecoded['limit'];
        break;

      case 'offset':
        $defaultParam = (empty($paramsDecoded['offset'])) ? 0 : (int) $paramsDecoded['offset'];
        break;

      case 'exposed_filter_options':
        $defaultParam = (empty($paramsDecoded['exposed_filter_options'])) ? [] : $paramsDecoded['exposed_filter_options'];
        break;

      case 'category_filter_label':
        $defaultParam = (empty($paramsDecoded['category_filter_label'])) ? NULL : $paramsDecoded['category_filter_label'];
        break;

      case 'category_included_terms':
        $defaultParam = (empty($paramsDecoded['category_included_terms'])) ? NULL : $paramsDecoded['category_included_terms'];
        break;

      case 'custom_vocab_included_terms':
        $defaultParam = (empty($paramsDecoded['custom_vocab_included_terms'])) ? NULL : $paramsDecoded['custom_vocab_included_terms'];
        break;

      case 'show_current_entity':
        $defaultParam = (empty($paramsDecoded['show_current_entity'])) ? 0 : $paramsDecoded['show_current_entity'];
        break;

      case 'pinned_to_top':
        $defaultParam = (empty($paramsDecoded['pinned_to_top'])) ? FALSE : (bool) $paramsDecoded['pinned_to_top'];
        break;

      case 'pin_label':
        $defaultParam = (empty($paramsDecoded['pin_label'])) ? self::DEFAULT_PIN_LABEL : $paramsDecoded['pin_label'];
        break;

      case 'field_options':
        $defaultParam = (empty($paramsDecoded['field_options']) || !is_array($paramsDecoded['field_options'])) ? [] : $paramsDecoded['field_options'];
        break;

      case 'search_fields':
        if (!empty($paramsDecoded['search_fields'])
            && is_array($paramsDecoded['search_fields'])) {
          $defaultParam = $paramsDecoded['search_fields'];
        }
        else {
          $defaultParam = [
            'title' => 'title',
            'field_teaser_text' => 'field_teaser_text',
            'field_teaser_title' => 'field_teaser_title',
          ];
        }
        break;

      default:
        $defaultParam = $paramsDecoded[$type] ?? NULL;
        break;
    }
    return $defaultParam;
  }

  /**
   * Returns the vocabulary id for a given term.
   *
   * @param mixed $term
   *   The taxonomy term.
   *
   * @return string
   *   The vocabulary machine name.
   */
  private function getVocabulary($term) : string {
    return $term->bundle();
  }

  /**
   * Returns the vocabulary label for a given term.
   *
   * @param mixed $term
   *   The taxonomy term.
   * @param \Drupal\taxonomy\VocabularyInterface $vocabularyInterface
   *   The vocabulary class to load from.
   *
   * @return string
   *   The vocabulary label.
   */
  private function getVocabularyLabel($term, $vocabularyInterface) : string {
    return $vocabularyInterface->load($this->getVocabulary($term))->label();
  }

  /**
   * Returns the label for a given term with the vocabulary label.
   *
   * @param mixed $term
   *   The taxonomy term.
   *
   * @return string
   *   The label with the vocabulary label.
   */
  private function getLabelWithVocabularyLabel($term) : string {
    return $term->label() . ' (' . $this->getVocabularyLabel($term, $this->entityTypeManager->getStorage('taxonomy_vocabulary')) . ')';
  }

  /**
   * Vocabularies whose terms are exposed to the resource view widget.
   *
   * Mirrors the vocabularies referenced by the `content_resources` view and
   * by resource-related fields. Bounding the set prevents loading every
   * taxonomy term on the site into memory when rendering the widget.
   */
  private const ALLOWED_TAG_VOCABULARIES = [
    'academic_years',
    'areas_of_study',
    'audience',
    'custom_vocab',
    'discipline',
    'geographic_areas',
    'resource_category',
    'tags',
  ];

  /**
   * Returns an array of all tags.
   *
   * @return array
   *   An array of all taxonomy term IDs and labels.
   */
  public function getAllTags() : array {
    $query = $this->termStorage->getQuery()
      ->condition('vid', self::ALLOWED_TAG_VOCABULARIES, 'IN')
      ->accessCheck(TRUE)
      ->sort('name')
      ->range(0, 1000);
    $tids = $query->execute();
    if (!$tids) {
      return [];
    }
    $terms = $this->termStorage->loadMultiple($tids);
    $tagList = [];

    foreach ($terms as $term) {
      $tagList[$term->id()] = $this->getLabelWithVocabularyLabel($term);
    }

    asort($tagList);

    return $tagList;
  }

  /**
   * Get taxonomy parent terms by vocabulary ID.
   *
   * @param string $vid
   *   The machine name of the vocabulary.
   *
   * @return array
   *   An array of parent terms where the key is the term ID and
   *   the value is the term name.
   */
  public function getTaxonomyParents(string $vid): array {
    $list = ['' => '-- All Items --'];
    // Load all top-level (parent) terms for the given vocabulary ID.
    $terms = $this->termStorage->loadTree($vid, 0, 1);

    foreach ($terms as $term) {
      $list[$term->tid] = $term->name;
    }

    return $list;
  }

  /**
   * Get child taxonomy terms by parent ID.
   *
   * @param int $parentId
   *   The ID of the parent term.
   * @param string $vid
   *   The machine name of the vocabulary.
   *
   * @return array
   *   An associative array of child terms where the key is the term ID and
   *   the value is the term ID.
   */
  public function getChildTermsByParentId(int $parentId, string $vid): array {
    $list = [];
    // Load all child terms for the given parent term ID and vocabulary ID.
    $terms = $this->termStorage->loadTree($vid, $parentId, NULL);

    foreach ($terms as $term) {
      $list[$term->tid] = (int) $term->tid;
    }

    return $list;
  }

  /**
   * Returns an integer representation of the term.
   *
   * The term could be either the old Drupal way of an array with a
   * target_id attribute containing a string representation of the id, or the
   * chosen way of a string representation of the id. This ensures that the
   * decision of what should be return is handled here and not elsewhere.
   *
   * @param mixed $term
   *   The taxonomy term.
   *
   * @return int
   *   The term ID.
   */
  private function getTermId($term) : int {
    return (int) (is_array($term) ? ($term['target_id'] ?? 0) : $term);
  }

  /**
   * Checks that a stored term value can be read as a term ID.
   *
   * @param mixed $term
   *   A term ID, or an array with a "target_id" key (older storage).
   *
   * @return bool
   *   TRUE for a numeric ID or an array with a numeric "target_id".
   */
  private static function isValidTermValue($term) : bool {
    if (is_array($term)) {
      $term = $term['target_id'] ?? NULL;
    }
    return (is_int($term) || is_string($term)) && is_numeric($term);
  }

  /**
   * Gets views widget form selectors based on which form is being loaded.
   *
   * Checks if the form is loaded via layout builder and, if so, is the
   * block reusable. This aids in setting the correct arrays and Ajax calls
   * below as the selectors are different depending on what form is being
   * loaded.
   *
   * @see https://www.drupal.org/project/drupal/issues/2758631
   */
  public function getFormSelectors($formState, $form = NULL, $entityValue = NULL) {
    $formSelectors = [];

    if ($formState->getCompleteForm() && str_starts_with($formState->getCompleteForm()['#form_id'], 'layout_builder_')) {
      if (isset($formState->getCompleteForm()['block_form']['#block']) && $formState->getCompleteForm()['block_form']['#block']->isReusable()) {
        // Reusable block Layout Builder form.
        $formSelectors = [
          'view_mode_input_selector' => ':input[name="block_form[group_user_selection][entity_and_view_mode][view_mode]"]',
          'view_mode_ajax' => ($form) ? $form['block_form']['group_user_selection']['entity_and_view_mode']['view_mode'] : NULL,
          'category_included_terms_ajax' => ($form) ? $form['block_form']['group_user_selection']['entity_and_view_mode']['category_included_terms'] : NULL,
          'show_search_filter_selector' => ':input[name="block_form[group_user_selection][entity_and_view_mode][exposed_filter_options][show_search_filter]"]',
          'show_category_filter_selector' => ':input[name="block_form[group_user_selection][entity_and_view_mode][exposed_filter_options][show_category_filter]"]',
          'show_custom_vocab_filter_selector' => ':input[name="block_form[group_user_selection][entity_and_view_mode][exposed_filter_options][show_custom_vocab_filter]"]',
          'custom_vocab_included_terms_ajax' => ($form) ? $form['block_form']['group_user_selection']['entity_and_view_mode']['custom_vocab_included_terms'] : NULL,
          'massage_terms_include_array' => [
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'terms_include',
          ],
          'massage_terms_exclude_array' => [
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'terms_exclude',
          ],
          'sort_by_array' => [
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'sort_by',
          ],
          'sort_by_ajax' => ($form) ? $form['block_form']['group_user_selection']['filter_and_sort']['sort_by'] : NULL,
          'display_array' => [
            'block_form',
            'group_user_selection',
            'options',
            'display',
          ],
          'display_ajax' => ':input[name="block_form[group_user_selection][options][display]"]',
          'display_value_ajax' => $formState->getValue(
          ['block_form', 'group_user_selection', 'options', 'display']
          ),
          'limit_array' => [
            'block_form',
            'group_user_selection',
            'options',
            'limit',
          ],
          'limit_ajax' => ($form) ? $form['block_form']['group_user_selection']['options']['limit'] : NULL,
          'offset_array' => [
            'block_form',
            'group_user_selection',
            'options',
            'offset',
          ],
          'pinned_to_top' => ($form) ? $form['block_form']['group_user_selection']['filter_and_sort']['pinned_to_top'] : NULL,
          'pinned_to_top_array' => [
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'pinned_to_top',
          ],
          'pinned_to_top_selector' => ':input[name="block_form[group_user_selection][filter_and_sort][pinned_to_top]"]',
          'pin_label' => ($form) ? $form['block_form']['group_user_selection']['filter_and_sort']['pin_label'] : self::DEFAULT_PIN_LABEL,
          'pin_label_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'pin_label',
          ],
        ];
      }
      else {
        // Regular block Layout Builder form.
        $formSelectors = [
          'view_mode_input_selector' => ':input[name="settings[block_form][group_user_selection][entity_and_view_mode][view_mode]"]',
          'view_mode_ajax' => ($form) ? $form['settings']['block_form']['group_user_selection']['entity_and_view_mode']['view_mode'] : NULL,
          'category_included_terms_ajax' => ($form) ? $form['settings']['block_form']['group_user_selection']['entity_and_view_mode']['category_included_terms'] : NULL,
          'show_search_filter_selector' => ':input[name="settings[block_form][group_user_selection][entity_and_view_mode][exposed_filter_options][show_search_filter]"]',
          'show_category_filter_selector' => ':input[name="settings[block_form][group_user_selection][entity_and_view_mode][exposed_filter_options][show_category_filter]"]',
          'show_custom_vocab_filter_selector' => ':input[name="settings[block_form][group_user_selection][entity_and_view_mode][exposed_filter_options][show_custom_vocab_filter]"]',
          'custom_vocab_included_terms_ajax' => ($form) ? $form['settings']['block_form']['group_user_selection']['entity_and_view_mode']['custom_vocab_included_terms'] : NULL,
          'massage_terms_include_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'terms_include',
          ],
          'massage_terms_exclude_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'terms_exclude',
          ],
          'sort_by_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'sort_by',
          ],
          'sort_by_ajax' => ($form) ? $form['settings']['block_form']['group_user_selection']['filter_and_sort']['sort_by'] : NULL,
          'display_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'options',
            'display',
          ],
          'display_ajax' => ':input[name="settings[block_form][group_user_selection][options][display]"]',
          'display_value_ajax' => $formState->getValue(
          [
            'settings',
            'block_form',
            'group_user_selection',
            'options',
            'display',
          ]
          ),
          'limit_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'options',
            'limit',
          ],
          'limit_ajax' => ($form) ? $form['settings']['block_form']['group_user_selection']['options']['limit'] : NULL,
          'offset_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'options',
            'offset',
          ],
          'pinned_to_top_ajax' => ($form) ? $form['settings']['block_form']['filter_and_sort']['pinned_to_top'] : NULL,
          'pinned_to_top_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'pinned_to_top',
          ],
          'pinned_to_top_selector' => ':input[name="settings[block_form][group_user_selection][filter_and_sort][pinned_to_top]"]',
          'pin_label_ajax' => ($form) ? $form['settings']['block_form']['filter_and_sort']['pin_label'] : self::DEFAULT_PIN_LABEL,
          'pin_label_array' => [
            'settings',
            'block_form',
            'group_user_selection',
            'filter_and_sort',
            'pin_label',
          ],
        ];
      }
    }
    else {
      // Drupal core block form.
      $formSelectors = [
        'view_mode_input_selector' => ':input[name="view_mode"]',
        'view_mode_ajax' => ($form) ? $form['group_user_selection']['entity_and_view_mode']['view_mode'] : NULL,
        'category_included_terms_ajax' => ($form) ? $form['group_user_selection']['entity_and_view_mode']['category_included_terms'] : NULL,
        'show_search_filter_selector' => ':input[name="show_search_filter"]',
        'show_category_filter_selector' => ':input[name="show_category_filter"]',
        'show_custom_vocab_filter_selector' => ':input[name="show_custom_vocab_filter"]',
        'custom_vocab_included_terms_ajax' => ($form) ? $form['group_user_selection']['entity_and_view_mode']['custom_vocab_included_terms'] : NULL,
        'massage_terms_include_array' => ['terms_include'],
        'massage_terms_exclude_array' => ['terms_exclude'],
        'sort_by_array' => ['sort_by'],
        'sort_by_ajax' => ($form) ? $form['group_user_selection']['filter_and_sort']['sort_by'] : NULL,
        'display_array' => ['display'],
        'display_ajax' => ':input[name="display"]',
        'display_value_ajax' => $formState->getValue(
        ['group_user_selection', 'options', 'display']
        ),
        'limit_array' => ['limit'],
        'limit_ajax' => ($form) ? $form['group_user_selection']['options']['limit'] : NULL,
        'offset_array' => ['offset'],
        'pinned_to_top' => ['pinned_to_top'],
        'pinned_to_top_selector' => ':input[name="settings[block_form][group_user_selection][filter_and_sort][pinned_to_top]"]',
        'pinned_to_top_array' => ['pinned_to_top'],
        'pinned_to_top_ajax' => ($form) ? $form['group_user_selection']['filter_and_sort']['pinned_to_top'] : NULL,
        'pin_label_array' => ['pin_label'],
        'pin_label_ajax' => ($form) ? $form['settings']['block_form']['filter_and_sort']['pin_label'] : self::DEFAULT_PIN_LABEL,
      ];
    }

    return $formSelectors;
  }

}
