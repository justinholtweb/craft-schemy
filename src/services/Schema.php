<?php

namespace justinholtweb\schemy\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\EagerLoadingFieldInterface;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\base\NestedElementInterface;
use craft\elements\Asset;
use craft\elements\db\ElementQueryInterface;
use craft\elements\db\EntryQuery;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\data\MultiOptionsFieldData;
use craft\fields\data\OptionData;
use craft\fields\data\SingleOptionFieldData;
use craft\helpers\ArrayHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Section;
use craft\models\Site;
use craft\web\View;
use DateTimeInterface;
use Illuminate\Support\Collection;
use justinholtweb\schemy\events\GraphEvent;
use justinholtweb\schemy\fields\SchemaField;
use justinholtweb\schemy\helpers\PropertyRows;
use justinholtweb\schemy\helpers\SchemaTypes;
use justinholtweb\schemy\models\SchemaOverride;
use justinholtweb\schemy\Plugin;
use Throwable;
use Twig\Markup;

/**
 * Builds the JSON-LD graph for a page.
 */
class Schema extends Component
{
    /**
     * @event GraphEvent Fired before the graph is encoded.
     */
    public const EVENT_BEFORE_RENDER_GRAPH = 'beforeRenderGraph';

    /**
     * Element attributes that can be mapped without being in the field layout.
     */
    public const BUILT_IN_ATTRIBUTES = [
        'title' => 'Title',
        'url' => 'URL',
        'slug' => 'Slug',
        'postDate' => 'Post Date',
        'dateCreated' => 'Date Created',
        'dateUpdated' => 'Date Updated',
        'expiryDate' => 'Expiry Date',
        'author' => 'Author',
    ];

    private const MAX_DEPTH = 4;

    /** @var array[] Nodes added from templates via `craft.schemy.add()` */
    private array $extraNodes = [];
    private bool $disabled = false;
    private bool $rendered = false;
    private ElementInterface|false|null $elementOverride = null;

    // Request state (driven by craft.schemy in templates)
    // -------------------------------------------------------------------------

    public function addNode(array $node): void
    {
        $this->extraNodes[] = $node;
    }

    public function disable(): void
    {
        $this->disabled = true;
    }

    /**
     * Sets the element auto-injection should describe. Pass `false` to output
     * only the site-wide nodes.
     */
    public function setElement(ElementInterface|false|null $element): void
    {
        $this->elementOverride = $element;
    }

    /**
     * Registers the page's JSON-LD in `<head>` unless it was already rendered
     * manually or disabled. Called at the end of every front-end page template.
     */
    public function injectIntoView(View $view): void
    {
        if ($this->disabled || $this->rendered) {
            return;
        }

        $element = $this->elementOverride ?? Craft::$app->getUrlManager()->getMatchedElement();
        $script = $this->renderScript($element ?: null);

        if ($script !== '') {
            $view->registerHtml($script, View::POS_HEAD, 'schemy');
        }
    }

    /**
     * Returns the full `<script type="application/ld+json">` tag.
     */
    public function renderScript(?ElementInterface $element = null): string
    {
        $this->rendered = true;

        if ($this->disabled) {
            return '';
        }

        $document = $this->getDocument($element);

        if ($document === null) {
            return '';
        }

        // JSON_HEX_TAG keeps "</script>" in content from closing the tag early
        $json = self::encode($document, true);

        return $json === '' ? '' : Html::tag('script', $json, ['type' => 'application/ld+json']);
    }

    /**
     * Returns the JSON-LD document (`@context` + `@graph`), or null if there's nothing to output.
     */
    public function getDocument(?ElementInterface $element = null): ?array
    {
        $graph = $this->getGraph($element);

        if (empty($graph)) {
            return null;
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    /**
     * Returns the document for an element as its own site would render it, switching the current
     * site while object templates run. Use this outside of a front-end request (control panel,
     * GraphQL, MCP, console). With no element, returns the site-wide nodes for `$site`.
     */
    public function getDocumentForElement(?ElementInterface $element, ?Site $site = null): ?array
    {
        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $sites->setCurrentSite($element?->getSite() ?? $site ?? $originalSite);

        try {
            return $this->getDocument($element);
        } finally {
            $sites->setCurrentSite($originalSite);
        }
    }

    /**
     * Encodes a document as JSON. `$forHtml` escapes `<` and `>` so the result is safe inside a `<script>` tag.
     */
    public static function encode(array $document, bool $forHtml = false, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        if ($forHtml) {
            $flags |= JSON_HEX_TAG;
        }

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($document, $flags) ?: '';
    }

    // Saving config
    // -------------------------------------------------------------------------

    /**
     * Saves plugin settings. `savePluginSettings()` only writes the keys it's given,
     * so the changes are merged into the full current settings first.
     */
    public function saveSettings(array $changes): bool
    {
        $plugin = Plugin::getInstance();
        $model = $plugin->getSettings();
        $previous = $model->toArray();

        if (Craft::$app->getPlugins()->savePluginSettings($plugin, array_merge($previous, $changes))) {
            return true;
        }

        // savePluginSettings() applies the values before validating them. Put the saved values
        // back so later reads and saves in this request don't pick up the rejected ones; the
        // validation errors stay on the model for display.
        $model->setAttributes($previous, false);

        return false;
    }

    /**
     * Saves a section's schema config, replacing what was there. Section schema lives in Schemy's
     * own table, not project config, so this works where `allowAdminChanges` is off.
     *
     * @param array{type?: string, properties?: array, entryTypes?: array<string, array>} $config
     * Entry type configs are keyed by entry type UID. Ones without `override` are dropped, as are UIDs
     * that don't belong to the section.
     * @param User|bool|null $savedBy Who vouches for the Twig; see `Store::isTrusted()`
     */
    public function saveSectionConfig(Section $section, array $config, User|bool|null $savedBy = null): bool
    {
        $validUids = array_map(fn(EntryType $entryType) => $entryType->uid, $section->getEntryTypes());
        $entryTypes = [];

        foreach ($config['entryTypes'] ?? [] as $uid => $entryTypeConfig) {
            if (!in_array($uid, $validUids, true) || !is_array($entryTypeConfig) || empty($entryTypeConfig['override'])) {
                continue;
            }

            $entryTypes[$uid] = [
                'override' => true,
                'type' => SchemaTypes::cleanName($entryTypeConfig['type'] ?? ''),
                'properties' => PropertyRows::normalize($entryTypeConfig['properties'] ?? []),
            ];
        }

        $clean = [
            'type' => SchemaTypes::cleanName($config['type'] ?? ''),
            'properties' => PropertyRows::normalize($config['properties'] ?? []),
            'entryTypes' => $entryTypes,
        ];

        // A collection that queries a section publishes that section's entries, so it needs
        // permission to view them. Callers check first (deniedQuerySections()) to explain why.
        if ($this->deniedQuerySections($section, $clean, $savedBy) !== []) {
            return false;
        }

        return Plugin::getInstance()->store->saveSectionConfig($section->uid, $clean, $savedBy);
    }

    /**
     * The sections a config's collections query that whoever saves it can't view, and that the
     * section's stored config doesn't already query (someone without access can keep a query an
     * admin set up, but can't add one).
     *
     * @param array{properties?: array, entryTypes?: array} $config
     * @param User|bool|null $savedBy As for `saveSectionConfig()`. A bool is code that knows (an
     * admin vouching on the page, a console import) and may query any section.
     * @return Section[]
     */
    public function deniedQuerySections(Section $section, array $config, User|bool|null $savedBy = null): array
    {
        $wanted = self::queryCollections($config);

        if ($wanted === [] || is_bool($savedBy)) {
            return [];
        }

        $user = $savedBy ?? Craft::$app->getUser()->getIdentity();

        if ($user === null && Craft::$app->getRequest()->getIsConsoleRequest()) {
            return [];
        }

        // Only a query left exactly as it was is kept without the permission: changing its item
        // rows could publish more of that section's entries
        $existing = self::queryCollections($this->getSectionConfig($section));
        $entries = Craft::$app->getEntries();
        $denied = [];

        foreach (array_diff_key($wanted, $existing) as $collection) {
            $uid = $collection['section'];

            if (isset($denied[$uid])) {
                continue;
            }

            $target = $entries->getSectionByUid($uid);

            if ($target === null || !self::canListSection($user, $uid)) {
                $denied[$uid] = $target ?? new Section(['uid' => $uid, 'name' => $uid, 'handle' => $uid]);
            }
        }

        return array_values($denied);
    }

    /**
     * Whether someone can list a section's entries in a collection: they can view the section,
     * and other people's entries in it.
     */
    private static function canListSection(?User $user, string $sectionUid): bool
    {
        return $user !== null
            && $user->can("viewEntries:$sectionUid")
            && $user->can("viewPeerEntries:$sectionUid");
    }

    /**
     * The collections in a config that query a section, keyed by their encoded settings.
     *
     * @return array<string, array>
     */
    private static function queryCollections(array $config): array
    {
        $rows = PropertyRows::normalize($config['properties'] ?? []);

        foreach ($config['entryTypes'] ?? [] as $entryTypeConfig) {
            array_push($rows, ...PropertyRows::normalize($entryTypeConfig['properties'] ?? []));
        }

        $collections = [];

        foreach ($rows as $row) {
            if (($row['collection']['from'] ?? null) === PropertyRows::FROM_SECTION) {
                $collections[(string)json_encode($row['collection'])] = $row['collection'];
            }
        }

        return $collections;
    }

    /**
     * Returns a section's stored config in a predictable shape. `untrusted` is true when someone
     * other than an admin saved it last.
     *
     * @return array{type: string, properties: array, entryTypes: array<string, array{override: bool, type: string, properties: array}>, untrusted: bool}
     */
    public function getSectionConfig(Section $section): array
    {
        return Plugin::getInstance()->store->getSectionConfig($section->uid);
    }

    /**
     * Returns the list of nodes for the page.
     *
     * @return array[]
     */
    public function getGraph(?ElementInterface $element = null): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $site = $element?->getSite() ?? Craft::$app->getSites()->getCurrentSite();
        $siteUrl = $this->siteUrl($site);
        $identityId = $siteUrl . '#identity';
        $graph = [];

        $identity = null;
        if ($settings->includeIdentity) {
            $identity = $this->buildIdentityNode($site, $identityId);
            if ($identity !== null) {
                $graph[] = $identity;
            }
        }

        if ($settings->includeWebSite) {
            $graph[] = array_filter([
                '@type' => 'WebSite',
                '@id' => $siteUrl . '#website',
                'url' => $siteUrl,
                'name' => $site->getName(),
                'inLanguage' => $site->language,
                'publisher' => $identity ? ['@id' => $identityId] : null,
            ]);
        }

        if ($element !== null) {
            $override = $this->getOverride($element);

            if ($override?->mode !== SchemaOverride::MODE_DISABLE) {
                $main = $this->buildMainNode($element, $override);

                if ($main !== null) {
                    if ($identity && !isset($main['publisher']) && isset(SchemaTypes::properties($main['@type'])['publisher'])) {
                        $main['publisher'] = ['@id' => $identityId];
                    }
                    $graph[] = $main;
                }
            }

            foreach ($override?->getExtraNodes() ?? [] as $node) {
                $graph[] = $node;
            }

            if ($settings->includeBreadcrumbs) {
                $breadcrumbs = $this->buildBreadcrumbs($element, $site, $siteUrl);
                if ($breadcrumbs !== null) {
                    $graph[] = $breadcrumbs;
                }
            }
        }

        foreach ($this->extraNodes as $node) {
            $graph[] = $node;
        }

        if ($this->hasEventHandlers(self::EVENT_BEFORE_RENDER_GRAPH)) {
            $event = new GraphEvent(['element' => $element, 'graph' => $graph]);
            $this->trigger(self::EVENT_BEFORE_RENDER_GRAPH, $event);
            $graph = $event->graph;
        }

        return array_values($graph);
    }

    // Config resolution
    // -------------------------------------------------------------------------

    /**
     * Returns the element's Schemy field value, if its field layout has one.
     */
    public function getOverride(ElementInterface $element): ?SchemaOverride
    {
        $field = $this->findSchemaField($element->getFieldLayout());

        if ($field === null) {
            return null;
        }

        try {
            $value = $element->getFieldValue($field->handle);
        } catch (Throwable) {
            return null;
        }

        return $value instanceof SchemaOverride ? $value : null;
    }

    public function findSchemaField(?FieldLayout $layout): ?SchemaField
    {
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field instanceof SchemaField) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Returns the type/properties an element gets from its section and entry type,
     * ignoring any per-entry override.
     *
     * @return array{type: string, properties: array, untrusted: bool, from: string}|null
     */
    public function getInheritedConfig(ElementInterface $element): ?array
    {
        if (!$element instanceof Entry) {
            return null;
        }

        $section = $element->getSection();

        if ($section === null) {
            return null;
        }

        $config = $this->getSectionConfig($section);
        $entryTypeConfig = $config['entryTypes'][$element->getType()->uid] ?? null;

        if ($entryTypeConfig !== null) {
            $type = trim($entryTypeConfig['type']);
            return $type === '' ? null : [
                'type' => $type,
                'properties' => $entryTypeConfig['properties'],
                'untrusted' => $config['untrusted'],
                'from' => Craft::t('schemy', '{section} › {entryType}', [
                    'section' => $section->name,
                    'entryType' => $element->getType()->name,
                ]),
            ];
        }

        $type = trim($config['type']);

        return $type === '' ? null : [
            'type' => $type,
            'properties' => $config['properties'],
            'untrusted' => $config['untrusted'],
            'from' => $section->name,
        ];
    }

    /**
     * Builds the element's primary node.
     *
     * When an entry overrides with the same type it inherits, its rows are
     * layered over the inherited rows. A different type starts fresh.
     */
    public function buildMainNode(ElementInterface $element, ?SchemaOverride $override = null): ?array
    {
        $inherited = $this->getInheritedConfig($element);
        $type = $inherited['type'] ?? null;
        $rows = $inherited['properties'] ?? [];
        $overrideRows = [];

        if ($override?->mode === SchemaOverride::MODE_OVERRIDE) {
            $overrideType = $override->type ?: $type;

            if ($overrideType !== $type) {
                $rows = [];
            }

            $type = $overrideType;
            $overrideRows = $override->properties;
        }

        if ($type === null) {
            return null;
        }

        $allowTwig = $this->findSchemaField($element->getFieldLayout())?->allowTwig ?? false;
        $node = $this->buildNode($type, $rows, $element, untrusted: $inherited['untrusted'] ?? false);

        // Entry-level rows replace inherited values for the same property
        $entryNode = $this->buildNode($type, $overrideRows, $element, $allowTwig);
        unset($entryNode['@type']);
        $node = array_merge($node, $entryNode);

        if (!isset($node['@id']) && ($url = $element->getUrl())) {
            $node = ['@type' => $node['@type'], '@id' => $url . '#main'] + $node;
        }

        return $node;
    }

    public function buildIdentityNode(Site $site, string $id): ?array
    {
        $identity = Plugin::getInstance()->store->getIdentity();
        $node = $this->buildNode($identity['type'], $identity['properties'], $site, untrusted: $identity['untrusted']);

        if (count($node) <= 1) {
            return null;
        }

        return ['@type' => $node['@type'], '@id' => $id] + $node;
    }

    /**
     * Builds a node from property rows.
     *
     * @param ElementInterface|Site|null $object What field values and object templates are read from
     * @param bool $parseTwig Whether template values are rendered as Twig or used literally
     * @param bool $untrusted Values saved by someone who isn't an admin: Twig isn't run, only the
     * `{{ siteName }}` and `{{ siteUrl }}` placeholders are filled in
     */
    public function buildNode(string $type, array $rows, mixed $object, bool $parseTwig = true, bool $untrusted = false, array $variables = []): array
    {
        return $this->buildNodeCounting($type, $rows, $object, $parseTwig, $untrusted, $variables);
    }

    /**
     * `buildNode()`, also counting how many Field rows found a value (`$fieldHits`), which tells
     * an empty collection item (a blank Table row) apart from one with content.
     */
    private function buildNodeCounting(string $type, array $rows, mixed $object, bool $parseTwig, bool $untrusted, array $variables, bool $foreign = false, ?int &$fieldHits = null): array
    {
        $node = ['@type' => $type];
        $fieldHits = 0;

        foreach ($rows as $row) {
            if ($row['source'] === PropertyRows::SOURCE_COLLECTION) {
                if ($object instanceof ElementInterface && isset($row['collection'])) {
                    $this->applyCollection($node, $type, $row, $object, $parseTwig, $untrusted);
                }
                continue;
            }

            $kind = SchemaTypes::kind($type, $row['property']);

            if ($row['source'] === PropertyRows::SOURCE_FIELD) {
                $value = $this->fieldValue($object, $row['value'], $kind, $foreign);
            } else {
                $value = $this->templateValue($row['value'], $object, $kind, $parseTwig, $untrusted, $variables);
            }

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($row['source'] === PropertyRows::SOURCE_FIELD) {
                $fieldHits++;
            }

            $this->setPath($node, $row['property'], $value);
        }

        return $node;
    }

    // Collections
    // -------------------------------------------------------------------------

    /**
     * Resolves a collection row against its element and puts the items at the row's property,
     * always as a list. Collections with no items leave the property out.
     */
    private function applyCollection(array &$node, string $type, array $row, ElementInterface $owner, bool $parseTwig, bool $untrusted): void
    {
        // Normalized here too, since buildNode() is public and can be handed raw rows
        $config = is_array($row['collection']) ? PropertyRows::normalizeCollection($row['collection']) : null;

        if ($config === null) {
            return;
        }

        $restricted = self::isRestricted($parseTwig, $untrusted);

        try {
            $items = $this->collectionItems($config, $owner, $restricted);
        } catch (Throwable $e) {
            Craft::warning("Schemy couldn't load the items for `{$row['property']}`: {$e->getMessage()}", __METHOD__);
            return;
        }

        $kind = SchemaTypes::kind($type, $row['property']);
        $values = [];
        $count = count($items);

        foreach (array_values($items) as $i => $item) {
            $variables = [
                'item' => $item,
                'owner' => $owner,
                'entry' => $owner instanceof Entry ? $owner : null,
                'element' => $item instanceof ElementInterface ? $item : null,
                'loop' => ['index' => $i + 1, 'index0' => $i, 'first' => $i === 0, 'last' => $i === $count - 1, 'length' => $count],
            ];

            // Related elements and child entries (possibly other people's) aren't the page's own
            // content; a section's entries were permission-checked when the rows were saved
            $foreign = $restricted
                && $config['from'] !== PropertyRows::FROM_SECTION
                && $item instanceof ElementInterface
                && !self::isOwnContent($item);

            $value = $this->collectionItem($config, $item, $kind, $parseTwig, $untrusted, $variables, $foreign);

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($config['mode'] === PropertyRows::MODE_LIST_ITEM) {
                $value = ['@type' => 'ListItem', 'position' => count($values) + 1] + $value;
            }

            $values[] = $value;
        }

        if ($values === []) {
            return;
        }

        $this->setPath($node, $row['property'], $values, true);

        if ($config['numberOfItems']) {
            $parent = explode('.', $row['property']);
            array_pop($parent);
            $this->setPath($node, implode('.', [...$parent, 'numberOfItems']), count($values), true);
        }
    }

    /**
     * What one item becomes, or null to skip it.
     */
    private function collectionItem(array $config, mixed $item, string $kind, bool $parseTwig, bool $untrusted, array $variables, bool $foreign): mixed
    {
        switch ($config['mode']) {
            case PropertyRows::MODE_REFERENCE:
                $url = $item instanceof ElementInterface ? $item->getUrl() : null;
                return $url ? ['@id' => $url . '#main'] : null;

            case PropertyRows::MODE_NODE:
                $node = $this->buildNodeCounting($config['type'] ?: 'Thing', $config['rows'], $item, $parseTwig, $untrusted, $variables, $foreign, $hits);
                return count($node) > 1 && !self::isEmptyItem($config['rows'], $hits) ? $node : null;

            case PropertyRows::MODE_VALUE:
                // The first row supplies the value, whatever its property is called
                if ($config['rows'] !== []) {
                    $node = $this->buildNodeCounting('Thing', [['property' => 'value'] + $config['rows'][0]], $item, $parseTwig, $untrusted, $variables, $foreign);
                    return $node['value'] ?? null;
                }
                return $this->normalize($item instanceof ElementInterface || is_scalar($item) || $item instanceof OptionData ? $item : null, $kind);

            default:
                // ListItem: name and url from the item, then its own rows on top
                $node = array_filter([
                    'name' => match (true) {
                        $item instanceof User => trim((string)$item->fullName) ?: null,
                        $item instanceof ElementInterface => trim((string)$item->title) ?: null,
                        $item instanceof OptionData, is_string($item) => $this->normalize($item, 'text'),
                        default => null,
                    },
                    'url' => $item instanceof ElementInterface ? $item->getUrl() : null,
                ]);
                $own = $this->buildNodeCounting('ListItem', $config['rows'], $item, $parseTwig, $untrusted, $variables, $foreign, $hits);
                unset($own['@type']);

                if ($node === [] && self::isEmptyItem($config['rows'], $hits)) {
                    return null;
                }

                $node = array_merge($node, $own);
                return $node === [] ? null : $node;
        }
    }

    /**
     * An item is empty when it has Field rows and none of them found a value: a blank Table row,
     * or an entry with none of the mapped fields filled in. Template rows alone (a fixed `@type`,
     * `loop.index`) don't make an item worth outputting.
     */
    private static function isEmptyItem(array $rows, int $fieldHits): bool
    {
        $hasFieldRows = array_filter($rows, fn(array $row) => $row['source'] === PropertyRows::SOURCE_FIELD) !== [];

        return $hasFieldRows && $fieldHits === 0;
    }

    /**
     * The items a collection loops over: elements, Table rows (arrays keyed by column handle),
     * selected options or lines of text.
     *
     * @return array<ElementInterface|array|OptionData|string>
     */
    private function collectionItems(array $config, ElementInterface $owner, bool $restricted): array
    {
        $limit = $config['limit'] ?? PropertyRows::MAX_ITEMS;

        switch ($config['from']) {
            case PropertyRows::FROM_CHILDREN:
            case PropertyRows::FROM_DESCENDANTS:
                if (!$owner instanceof Entry || $owner->getSection()?->type !== Section::TYPE_STRUCTURE) {
                    return [];
                }
                $query = $config['from'] === PropertyRows::FROM_CHILDREN ? $owner->getChildren() : $owner->getDescendants();
                if (!$query instanceof EntryQuery) {
                    return [];
                }
                $items = $query->status(Entry::STATUS_LIVE)->siteId($owner->siteId)->limit($limit)->all();
                break;

            case PropertyRows::FROM_SECTION:
                $section = Craft::$app->getEntries()->getSectionByUid($config['section']);
                if ($section === null) {
                    return [];
                }
                $query = Entry::find()
                    ->section($section)
                    ->siteId($owner->siteId)
                    ->status(Entry::STATUS_LIVE)
                    ->limit($limit);
                if ($owner->id) {
                    // An overview page in the section it lists doesn't list itself
                    $query->id(['not', $owner->id]);
                }
                if ($config['entryTypes'] !== '') {
                    $query->type(explode('|', $config['entryTypes']));
                }
                if (($order = PropertyRows::ORDERS[$config['order']] ?? []) !== []) {
                    $query->orderBy($order);
                }
                $items = $query->all();
                break;

            default:
                $items = array_slice($this->resolvePath($owner, $config['path'], $restricted), 0, $limit);
        }

        $this->eagerLoadItemFields($items, $config['rows']);

        return $items;
    }

    /**
     * Follows a field path such as `contentBuilder[faqBlock].faqs` from an element. Each segment
     * reads a field on every element so far; `[a|b]` keeps nested entries of those entry types.
     * Only elements can be followed further, so Table rows, options and text end the path.
     * With `$restricted`, only the page's own content is followed: its fields and its nested
     * entries', not the fields of related elements.
     */
    private function resolvePath(ElementInterface $owner, string $path, bool $restricted): array
    {
        $current = [$owner];

        foreach (array_slice(explode('.', $path), 0, PropertyRows::MAX_PATH_SEGMENTS) as $segment) {
            preg_match('/^([A-Za-z0-9_]+)(?:\[([A-Za-z0-9_|]+)\])?$/', $segment, $match);
            $handle = $match[1] ?? '';
            $types = isset($match[2]) ? explode('|', $match[2]) : null;
            $next = [];

            foreach ($current as $element) {
                if (!$element instanceof ElementInterface || $element->getFieldLayout()?->getFieldByHandle($handle) === null) {
                    continue;
                }

                // See isRestricted()
                if ($restricted && $element !== $owner && !self::isOwnContent($element)) {
                    continue;
                }

                foreach ($this->expandValue($element->getFieldValue($handle), PropertyRows::MAX_PATH_ITEMS - count($next), $types) as $item) {
                    if ($types !== null && !($item instanceof Entry && in_array($item->getType()->handle, $types, true))) {
                        continue;
                    }
                    $next[] = $item;

                    // Caps the elements, and so the queries, each step can lead to
                    if (count($next) >= PropertyRows::MAX_PATH_ITEMS) {
                        break 2;
                    }
                }
            }

            $current = $next;
        }

        return $current;
    }

    /**
     * Turns a field value into a list of items.
     */
    private function expandValue(mixed $value, int $limit, ?array $types = null): array
    {
        $limit = max(1, $limit);

        if ($value instanceof ElementQueryInterface) {
            $query = clone $value;
            // Expired or disabled entries aren't published
            $query->status($query instanceof EntryQuery ? Entry::STATUS_LIVE : Element::STATUS_ENABLED);
            if ($types !== null && $query instanceof EntryQuery) {
                // Filtered in the query, so the limit counts only matching entries
                $query->type($types);
            }
            return $query->limit($limit)->all();
        }

        if ($value instanceof Collection) {
            return array_slice($value->all(), 0, $limit);
        }

        if ($value instanceof ElementInterface) {
            return [$value];
        }

        if ($value instanceof MultiOptionsFieldData) {
            return array_values(array_filter((array)$value, fn($option) => $option instanceof OptionData && $option->value !== null && $option->value !== ''));
        }

        if ($value instanceof SingleOptionFieldData) {
            return ($value->value === null || $value->value === '') ? [] : [$value];
        }

        // A Table field: one item per row, keyed by column handle
        if (is_array($value)) {
            return array_slice(array_values(array_filter($value, 'is_array')), 0, $limit);
        }

        // Plain text: one item per non-empty line
        if (is_string($value)) {
            return array_values(array_filter(array_map('trim', preg_split('/\R/u', $value) ?: []), fn($line) => $line !== ''));
        }

        return [];
    }

    /**
     * Eager-loads the relational fields the item rows read, so a list of 50 items doesn't
     * run 50 queries per field.
     */
    private function eagerLoadItemFields(array $items, array $rows): void
    {
        $handles = [];

        foreach ($rows as $row) {
            if ($row['source'] === PropertyRows::SOURCE_FIELD && $row['value'] !== '' && !isset(self::BUILT_IN_ATTRIBUTES[$row['value']])) {
                $handles[] = $row['value'];
            }
        }

        if ($handles === []) {
            return;
        }

        $handles = array_unique($handles);
        $byClass = [];
        $eagerLoadable = [];

        foreach ($items as $item) {
            if (!$item instanceof ElementInterface) {
                continue;
            }

            $byClass[$item::class][] = $item;

            // Only relational fields can be eager-loaded. Eager-loading any other handle replaces
            // the element's value with an empty collection.
            foreach ($handles as $handle) {
                $field = $item->getFieldLayout()?->getFieldByHandle($handle);
                if ($field !== null) {
                    $eagerLoadable[$item::class][$handle] = ($eagerLoadable[$item::class][$handle] ?? true) && $field instanceof EagerLoadingFieldInterface;
                }
            }
        }

        foreach ($byClass as $class => $elements) {
            $with = array_keys(array_filter($eagerLoadable[$class] ?? []));

            if ($with === []) {
                continue;
            }

            try {
                Craft::$app->getElements()->eagerLoadElements($class, $elements, $with);
            } catch (Throwable $e) {
                Craft::warning("Schemy couldn't eager-load item fields: {$e->getMessage()}", __METHOD__);
            }
        }
    }

    /**
     * Options for the "Field" source dropdown, given the field layouts in play.
     *
     * @param array<FieldLayout|null> $layouts
     * @return array<array{label: string, value: string}>
     */
    public function fieldOptions(array $layouts): array
    {
        $options = [];

        foreach (self::BUILT_IN_ATTRIBUTES as $handle => $label) {
            $options[$handle] = ['label' => Craft::t('app', $label), 'value' => $handle];
        }

        foreach ($layouts as $layout) {
            foreach ($layout?->getCustomFields() ?? [] as $field) {
                /** @var FieldInterface $field */
                if ($field instanceof SchemaField || isset($options[$field->handle])) {
                    continue;
                }
                $options[$field->handle] = [
                    'label' => sprintf('%s (%s)', $field->name, $field->handle),
                    'value' => $field->handle,
                ];
            }
        }

        return array_values($options);
    }

    /**
     * Sections a collection can list entries from: the ones whose entries, including other
     * people's, the user can view.
     *
     * @return array<array{label: string, value: string}>
     */
    public function collectionSectionOptions(?User $user): array
    {
        $options = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($section->type !== Section::TYPE_SINGLE && self::canListSection($user, $section->uid)) {
                $options[] = ['label' => $section->name, 'value' => $section->uid];
            }
        }

        return $options;
    }

    /**
     * Suggestions for the handles collection item rows read: element attributes, every field
     * handle and every Table column handle. Items can come from anywhere, so this isn't limited
     * to one layout.
     *
     * @return string[]
     */
    public function itemFieldOptions(): array
    {
        $handles = array_keys(self::BUILT_IN_ATTRIBUTES);
        array_push($handles, 'fullName', 'label', 'value');

        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof SchemaField) {
                continue;
            }

            $handles[] = $field->handle;

            if ($field instanceof \craft\fields\Table) {
                foreach ($field->columns as $column) {
                    if (!empty($column['handle'])) {
                        $handles[] = $column['handle'];
                    }
                }
            }
        }

        $handles = array_values(array_unique($handles));
        sort($handles);

        return $handles;
    }

    // Value resolution
    // -------------------------------------------------------------------------

    /**
     * Whether rows may only read the page's own content: when their Twig wouldn't run, because they
     * were saved by someone who isn't an admin (`$untrusted`) or are an entry's own rows on a field
     * that doesn't allow Twig. Such rows can read the page, its nested entries (Matrix blocks,
     * Content Blocks) and a section's entries (permission-checked on save). Child entries and
     * related elements (entries in other sections, users, assets, categories) give only their
     * title, URL, slug and dates, as a relation field mapped directly would, since their custom
     * fields can hold things the person who saved the rows can't see. Rows that can run Twig could
     * reach those fields anyway.
     */
    private static function isRestricted(bool $parseTwig, bool $untrusted): bool
    {
        return $untrusted || !$parseTwig;
    }

    /**
     * Nested entries (Matrix blocks, Content Blocks) are part of their owner's content.
     */
    private static function isOwnContent(ElementInterface $element): bool
    {
        return $element instanceof NestedElementInterface && $element->getOwnerId() !== null;
    }

    /**
     * Reads a field or attribute from what a node describes: an element, or a collection item
     * (a Table row by column handle, an option's `label` or `value`, a line of text as `value`).
     */
    private function fieldValue(mixed $element, string $handle, string $kind, bool $foreign = false): mixed
    {
        if ($handle === '') {
            return null;
        }

        if (is_array($element)) {
            return $this->normalize($element[$handle] ?? null, $kind);
        }

        if ($element instanceof OptionData) {
            return match ($handle) {
                'label' => $this->normalize($element->label, $kind),
                'value' => $this->normalize($element->value, $kind),
                default => null,
            };
        }

        if (is_string($element)) {
            return $handle === 'value' ? $this->normalize($element, $kind) : null;
        }

        if (!$element instanceof ElementInterface) {
            return null;
        }

        if ($element instanceof User && in_array($handle, ['fullName', 'firstName', 'lastName'], true)) {
            return $this->normalize($element->$handle, $kind);
        }

        // A related element read by restricted rows gives only its attributes (see isRestricted())
        if ($foreign && !isset(self::BUILT_IN_ATTRIBUTES[$handle])) {
            return null;
        }

        try {
            if ($element->getFieldLayout()?->getFieldByHandle($handle) !== null) {
                $raw = $element->getFieldValue($handle);
            } elseif (isset(self::BUILT_IN_ATTRIBUTES[$handle]) && $element->canGetProperty($handle)) {
                $raw = ArrayHelper::getValue($element, $handle);
            } else {
                return null;
            }

            return $this->normalize($raw, $kind);
        } catch (Throwable $e) {
            Craft::warning("Schemy couldn't read `$handle`: {$e->getMessage()}", __METHOD__);
            return null;
        }
    }

    private function templateValue(string $template, mixed $object, string $kind, bool $parseTwig, bool $untrusted = false, array $variables = []): mixed
    {
        if (trim($template) === '') {
            return null;
        }

        if ($untrusted) {
            $output = $this->untrustedValue($template, $object);
        } elseif ($parseTwig) {
            try {
                $output = Craft::$app->getView()->renderObjectTemplate($template, $object ?? new \stdClass(), $variables ?: [
                    'entry' => $object instanceof Entry ? $object : null,
                    'element' => $object instanceof ElementInterface ? $object : null,
                ]);
            } catch (Throwable $e) {
                Craft::warning("Schemy couldn't render template `$template`: {$e->getMessage()}", __METHOD__);
                return null;
            }
        } else {
            $output = $template;
        }

        $output = trim($output);

        if ($output === '') {
            return null;
        }

        // Templates can emit JSON for nested structures, e.g. {{ {...}|json_encode }}
        if ($output[0] === '{' || $output[0] === '[') {
            $decoded = json_decode($output, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $this->coerceString($output, $kind);
    }

    /**
     * Fills in the placeholders allowed in values saved by someone who isn't an admin. Their Twig
     * isn't run: even Twig's sandbox lets a template reach related data such as an author's
     * email, which would then be published.
     */
    private function untrustedValue(string $template, mixed $object): string
    {
        $site = match (true) {
            $object instanceof Site => $object,
            $object instanceof ElementInterface => $object->getSite(),
            default => Craft::$app->getSites()->getCurrentSite(),
        };

        return (string)preg_replace_callback('/\{\{\s*(siteName|siteUrl)\s*\}\}/', fn(array $match) => match ($match[1]) {
            'siteName' => $site->getName(),
            default => $this->siteUrl($site),
        }, $template);
    }

    /**
     * Turns a raw field value into something JSON-LD friendly.
     */
    private function normalize(mixed $value, string $kind, int $depth = 0): mixed
    {
        if ($value === null || $depth > self::MAX_DEPTH) {
            return null;
        }

        if ($value instanceof ElementQueryInterface) {
            $value = $value->all();
        } elseif ($value instanceof Collection) {
            $value = $value->all();
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        if ($value instanceof Asset) {
            return $this->normalizeAsset($value, $kind);
        }

        if ($value instanceof User) {
            $name = trim((string)$value->fullName);
            return $name === '' ? null : ['@type' => 'Person', 'name' => $name];
        }

        if ($value instanceof ElementInterface) {
            return $this->normalizeElement($value, $kind);
        }

        if ($value instanceof OptionData) {
            return ($value->value === null || $value->value === '') ? null : (string)$value->label;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value)) {
            return $this->coerceString($this->cleanText($value), $kind);
        }

        if ($value instanceof Markup) {
            return $this->coerceString($this->cleanText((string)$value), $kind);
        }

        if (is_iterable($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $normalized = $this->normalize($item, $kind, $depth + 1);
                if ($normalized !== null && $normalized !== '' && $normalized !== []) {
                    $items[$key] = $normalized;
                }
            }

            if ($items === []) {
                return null;
            }

            // Lists (relations, multi-selects) stay lists even after dropping empty items
            $isList = array_filter(array_keys($items), 'is_string') === [];

            if ($isList) {
                $items = array_values($items);
                return count($items) === 1 ? $items[0] : $items;
            }

            return $items;
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return $this->coerceString($this->cleanText((string)$value), $kind);
        }

        return null;
    }

    private function normalizeAsset(Asset $asset, string $kind): mixed
    {
        $url = $asset->getUrl();

        if (!$url) {
            return null;
        }

        if ($kind !== 'image' || $asset->kind !== Asset::KIND_IMAGE) {
            return $url;
        }

        return array_filter([
            '@type' => 'ImageObject',
            'url' => $url,
            'width' => $asset->getWidth(),
            'height' => $asset->getHeight(),
            'caption' => $asset->alt ?: null,
        ]);
    }

    private function normalizeElement(ElementInterface $element, string $kind): mixed
    {
        $name = trim((string)$element->title) ?: (string)$element;
        $url = $element->getUrl();

        return match ($kind) {
            'url', 'image' => $url,
            'person', 'org', 'place' => array_filter([
                '@type' => $this->kindType($kind),
                'name' => $name,
                'url' => $url,
            ]),
            default => $name !== '' ? $name : null,
        };
    }

    private function coerceString(string $value, string $kind): mixed
    {
        if ($value === '') {
            return null;
        }

        return match ($kind) {
            'person', 'org', 'place' => ['@type' => $this->kindType($kind), 'name' => $value],
            default => $value,
        };
    }

    private function kindType(string $kind): string
    {
        return match ($kind) {
            'person' => 'Person',
            'org' => 'Organization',
            default => 'Place',
        };
    }

    private function cleanText(string $value): string
    {
        if (str_contains($value, '<')) {
            $value = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', $value));
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /**
     * Sets a value at a dot path. Repeated properties become arrays,
     * so mapping `sameAs` three times yields three URLs.
     */
    private function setPath(array &$node, string $path, mixed $value, bool $replace = false): void
    {
        $keys = explode('.', $path);
        $last = array_pop($keys);
        $target = &$node;

        foreach ($keys as $key) {
            if (!isset($target[$key]) || !is_array($target[$key]) || array_is_list($target[$key])) {
                $target[$key] = [];
            }
            $target = &$target[$key];
        }

        if ($replace || !array_key_exists($last, $target)) {
            $target[$last] = $value;
        } elseif (is_array($target[$last]) && array_is_list($target[$last])) {
            $target[$last][] = $value;
        } else {
            $target[$last] = [$target[$last], $value];
        }
    }

    // Breadcrumbs
    // -------------------------------------------------------------------------

    private function buildBreadcrumbs(ElementInterface $element, Site $site, string $siteUrl): ?array
    {
        $url = $element->getUrl();

        if (!$url || $element->uri === Element::HOMEPAGE_URI) {
            return null;
        }

        $crumbs = [['name' => $site->getName(), 'url' => $siteUrl]];

        if ($element instanceof Entry && $element->getSection()?->type === 'structure') {
            foreach ($element->getAncestors()->all() as $ancestor) {
                if ($ancestorUrl = $ancestor->getUrl()) {
                    $crumbs[] = ['name' => (string)$ancestor->title, 'url' => $ancestorUrl];
                }
            }
        }

        $crumbs[] = ['name' => (string)$element->title, 'url' => $url];

        $items = [];
        foreach ($crumbs as $i => $crumb) {
            $items[] = [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb['name'],
                'item' => $crumb['url'],
            ];
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $url . '#breadcrumbs',
            'itemListElement' => $items,
        ];
    }

    private function siteUrl(Site $site): string
    {
        return rtrim($site->getBaseUrl() ?? UrlHelper::siteUrl('', null, null, $site->id), '/') . '/';
    }
}
