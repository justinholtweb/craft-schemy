<?php

namespace justinholtweb\schemy\helpers;

/**
 * Normalizes property-mapping rows coming from the control panel or project config.
 *
 * A row is `{property, source, value}`. Collection rows (`source: collection`) also carry a
 * `collection` config that says where the items come from and what each one becomes; see
 * `normalizeCollection()`. Collections can't be nested.
 */
class PropertyRows
{
    public const SOURCE_FIELD = 'field';
    public const SOURCE_TEMPLATE = 'template';
    public const SOURCE_COLLECTION = 'collection';

    /** Items come from a field path on the element, e.g. `contentBuilder[faqBlock].faqs` */
    public const FROM_FIELD = 'field';
    /** Items are the element's structure children */
    public const FROM_CHILDREN = 'children';
    /** Items are the element's structure descendants */
    public const FROM_DESCENDANTS = 'descendants';
    /** Items are live entries from a section */
    public const FROM_SECTION = 'section';

    /** Each item becomes a ListItem with position, name and url */
    public const MODE_LIST_ITEM = 'listItem';
    /** Each item becomes `{"@id": "<url>#main"}` */
    public const MODE_REFERENCE = 'reference';
    /** Each item becomes a node of its own type with its own property rows */
    public const MODE_NODE = 'node';
    /** Each item becomes a plain value */
    public const MODE_VALUE = 'value';

    public const MODES = [self::MODE_LIST_ITEM, self::MODE_REFERENCE, self::MODE_NODE, self::MODE_VALUE];

    /** Orders a section query can use, keyed by what's stored */
    public const ORDERS = [
        'postDate desc' => ['postDate' => SORT_DESC],
        'postDate asc' => ['postDate' => SORT_ASC],
        'title asc' => ['title' => SORT_ASC],
        'dateUpdated desc' => ['dateUpdated' => SORT_DESC],
        // The section's own order: structure order for structures, newest first otherwise
        'default' => [],
    ];

    /** The most items a collection outputs */
    public const MAX_ITEMS = 100;

    /** The most steps in a field path */
    public const MAX_PATH_SEGMENTS = 4;

    /** The most elements one step of a field path can reach, which bounds the queries the next step runs */
    public const MAX_PATH_ITEMS = 250;

    /**
     * Field path syntax: handles separated by dots, each optionally filtered to nested entry
     * types by handle, e.g. `contentBuilder[jobOverview].jobs` or `blocks[faq|question]`.
     */
    public const PATH_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\[[A-Za-z0-9_]+(\|[A-Za-z0-9_]+)*\])?(\.[A-Za-z_][A-Za-z0-9_]*(\[[A-Za-z0-9_]+(\|[A-Za-z0-9_]+)*\])?)*$/';

    /**
     * Accepts either stored rows (`property`, `source`, `value`) or posted rows
     * (`property`, `source`, `field`, `template`) and returns stored rows.
     * Rows without a property name are dropped, as are collection rows without a usable config.
     *
     * @param bool $allowCollections Whether collection rows are kept (false inside a collection)
     * @param bool $allowSectionQuery Whether collections may query a section (not on the per-entry field)
     */
    public static function normalize(array $rows, bool $allowCollections = true, bool $allowSectionQuery = true): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $property = trim((string)($row['property'] ?? ''));

            // Allow dot paths (address.streetAddress) and @-keywords (address.@type)
            if ($property === '' || !preg_match('/^@?[A-Za-z][A-Za-z0-9]*(\.@?[A-Za-z][A-Za-z0-9]*)*$/', $property)) {
                continue;
            }

            $source = match ($row['source'] ?? null) {
                self::SOURCE_FIELD => self::SOURCE_FIELD,
                self::SOURCE_COLLECTION => self::SOURCE_COLLECTION,
                default => self::SOURCE_TEMPLATE,
            };

            if ($source === self::SOURCE_COLLECTION) {
                $collection = $row['collection'] ?? null;

                // GraphQL mutations send the settings as a JSON string
                if (is_string($collection)) {
                    $collection = json_decode($collection, true);
                }

                $collection = $allowCollections && is_array($collection)
                    ? self::normalizeCollection($collection, $allowSectionQuery)
                    : null;

                if ($collection !== null) {
                    $normalized[] = [
                        'property' => $property,
                        'source' => $source,
                        'value' => '',
                        'collection' => $collection,
                    ];
                }
                continue;
            }

            if (array_key_exists('value', $row)) {
                $value = (string)$row['value'];
            } else {
                $value = (string)($row[$source] ?? '');
            }

            $normalized[] = [
                'property' => $property,
                'source' => $source,
                'value' => $source === self::SOURCE_FIELD ? trim($value) : $value,
            ];
        }

        return $normalized;
    }

    /**
     * Cleans a collection config, or returns null when it has no usable source.
     *
     * @return array{from: string, path: string, section: string, entryTypes: string, order: string, limit: int|null, mode: string, type: string, numberOfItems: bool, rows: array}|null
     */
    public static function normalizeCollection(array $config, bool $allowSectionQuery = true): ?array
    {
        $from = (string)($config['from'] ?? self::FROM_FIELD);
        $path = trim((string)($config['path'] ?? ''));
        $section = trim((string)($config['section'] ?? ''));

        switch ($from) {
            case self::FROM_FIELD:
                if (!preg_match(self::PATH_PATTERN, $path) || substr_count($path, '.') >= self::MAX_PATH_SEGMENTS) {
                    return null;
                }
                $section = '';
                break;
            case self::FROM_CHILDREN:
            case self::FROM_DESCENDANTS:
                $path = $section = '';
                break;
            case self::FROM_SECTION:
                if (!$allowSectionQuery || $section === '') {
                    return null;
                }
                $path = '';
                break;
            default:
                return null;
        }

        $mode = in_array($config['mode'] ?? null, self::MODES, true) ? $config['mode'] : self::MODE_LIST_ITEM;
        $limit = (int)($config['limit'] ?? 0);
        $order = (string)($config['order'] ?? '');
        $entryTypes = implode('|', array_filter(
            preg_split('/[\s,|]+/', (string)($config['entryTypes'] ?? '')) ?: [],
            fn(string $handle) => (bool)preg_match('/^[A-Za-z0-9_]+$/', $handle),
        ));

        return [
            'from' => $from,
            'path' => $path,
            'section' => $section,
            'entryTypes' => $from === self::FROM_SECTION ? $entryTypes : '',
            'order' => $from === self::FROM_SECTION && isset(self::ORDERS[$order]) ? $order : ($from === self::FROM_SECTION ? 'postDate desc' : ''),
            'limit' => $limit > 0 ? min($limit, self::MAX_ITEMS) : null,
            'mode' => $mode,
            'type' => $mode === self::MODE_NODE ? SchemaTypes::cleanName((string)($config['type'] ?? '')) : '',
            'numberOfItems' => !empty($config['numberOfItems']),
            'rows' => in_array($mode, [self::MODE_REFERENCE], true)
                ? []
                : self::normalize(is_array($config['rows'] ?? null) ? $config['rows'] : [], false),
        ];
    }

    /**
     * Every row, with the rows inside collections, as one flat list.
     */
    public static function flatten(array $rows): array
    {
        $flat = [];

        foreach ($rows as $row) {
            $flat[] = $row;
            if (isset($row['collection']['rows'])) {
                array_push($flat, ...$row['collection']['rows']);
            }
        }

        return $flat;
    }
}
