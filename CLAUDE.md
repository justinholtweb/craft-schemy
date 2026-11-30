# Schemy — Craft CMS 5 Plugin

## Project Overview

Schemy adds schema.org JSON-LD to Craft sites, set per section (singles included), per entry type and
per entry, without any of the rest of an SEO suite: no meta tags, no sitemap, no redirects. Distributed
as `justinholtweb/craft-schemy`. **Free, under the Craft License, with no editions and no licensing code.**

## Tech Stack

- **PHP 8.2+**, **Craft CMS 5.12.1+** (MCP and `InputSchemaFieldInterface`), Yii2, Twig
- No build step, one database table (`schemy_schemas`), no outbound HTTP. One classic IIFE in
  `src/web/assets/cp/dist/schemy.js`.

## Architecture

### Namespace & package

- Namespace: `justinholtweb\schemy`
- Package: `justinholtweb/craft-schemy`
- Handle: `schemy`

### Where config lives

- **Sections, entry types and site identity** (5.2+): Schemy's `schemy_schemas` table via
  `services\Store`, one row per scope (`identity` or a section UID) with `type`, `properties`,
  `entryTypes` (`{entryTypeUid: {type, properties}}`; entry types are keyed inside their section
  because Craft 5 shares them across sections) and `untrusted`. Not project config, so they're
  editable where `allowAdminChanges` is off (issue #1). `untrusted` is set when a non-admin saves
  (`Store::isTrusted()`: only an admin, or code passing `true`; nobody signed in is untrusted, even on
  the console; MCP passes its actor; export/import carries the flag, `--trusted` overrides)
  values containing `{`, and sticks through admin saves until an admin ticks "Run these values as
  Twig" (`trustTwig`, `SectionsController::vouch()` passes `true`) or no value contains `{`. Twig in
  untrusted rows is never run, not even sandboxed (the sandbox still allows `entry.author.email`):
  `Schema::untrustedValue()` fills in only `{{ siteName }}`/`{{ siteUrl }}`. Before the migration has run, `Store` reads the old
  project config keys. `schemy/schemas/export|import` moves them between environments.
- **General switches and sidebar**: plugin settings in project config.
- **Per entry**: the `SchemaField` value (`models\SchemaOverride`, a JSON column) with mode
  `inherit | override | disable`, its own type and properties, and `extraJson`.

For plugin settings, `savePluginSettings()` writes only the keys it's given, so every save goes through
`Schema::saveSettings()`, which merges into `getSettings()->toArray()`. Pass a partial array to
`savePluginSettings()` directly and the other settings are lost.

### Resolution and merge (`services\Schema`)

Entry field → entry type override → section. An entry override with the **same** type layers its
properties onto the inherited ones. A **different** type starts fresh. Disable drops only the entry's
own node; identity, WebSite, breadcrumbs and extra JSON stay. `promos/slides.html` slide 4 describes
this rule, so update it if the rule changes.

Property rows are `{property, source: field|template|collection, value}` (`helpers\PropertyRows::normalize()`),
with dot paths for nested values and `@`-keys allowed. Collection rows (5.3+) add a `collection`
config (`from: field|children|descendants|section`, field `path` like `blocks[faqBlock].faqs`,
item `mode: listItem|reference|node|value`, item `rows`), resolved in `Schema::applyCollection()`.
Collections don't nest, the identity can't use them, the per-entry field can't query a section,
a section query needs `viewEntries` and `viewPeerEntries` on that section unless unchanged
(`Schema::deniedQuerySections()`). A non-admin saving any collection marks the row `untrusted`
(`Store::needsTrust()`), and untrusted or Twig-off rows read only the page's own content plus
children's and related elements' attributes (`Schema::isRestricted()`). Paths are capped at 4 steps. Field values are shaped by the property's
kind in `helpers\SchemaTypes` (date, image, person, org, place, url, text). The type catalog is
curated, about 35 types, and any other type name is still accepted.

### Output

`View::EVENT_END_PAGE` on site requests calls `injectIntoView()` (`POS_HEAD`) unless a template already
called `render()` or `disable()`. JSON is encoded with `JSON_HEX_TAG` so `</script>` in content can't
close the tag. A template value that throws is logged as a warning and skipped, so a broken template
never takes the page down. `EVENT_BEFORE_RENDER_GRAPH` lets other code edit the final graph.

### Validator, GraphQL, MCP (5.1+)

`services\Validator` checks a document offline and returns a `models\ValidationResult`. Rich result
rules live in `helpers\RichResults` (an approximation of Google's docs; say so wherever it's
surfaced). It's reached from the utility (`utilities\ValidatorUtility` + `ValidatorController`), the
field preview, `console\controllers\ValidateController` (`schemy/validate`, exits 65 on errors) and
MCP. GraphQL is `gql\queries\SchemyQuery` (component `schemy.all:read`, scoped to the schema's
sections and sites) and `gql\types\SchemyTypes`. MCP tools are `mcp\SchemyTools`; section and identity tools use
`#[RequiresPermission]` with `Plugin::PERMISSION_EDIT_SECTIONS|IDENTITY`, settings writes use
`#[RequiresAdminChanges]`, entry reads check `craft\mcp\Authorization::allows()`. Anything that renders
outside a site request goes through `Schema::getDocumentForElement()`, which switches the current site.

`Schema::saveSettings()` is the only way settings get saved: it merges, and on a failed validation
rolls the in-memory model back (Craft applies values before validating).

The field's `allowTwig` setting defaults to **false**: per-entry template values are plain text unless
an admin opts in, because authors who can edit entries are not necessarily trusted with Twig.

## Testing

No local PHP on this Mac. Lint and PHPStan run in Docker, and integration testing is on the
plugin-testing site (`~/Sites/plugin-testing`, DDEV), where this repo is mounted at
`/var/www/craft-schemy` and required as a path repository.

```sh
docker run --rm -v "$PWD":/app -w /app php:8.2-cli bash -c 'find src -name "*.php" -print0 | xargs -0 -n1 php -l'
```

PHPStan needs Craft's PHP extensions, so run it in DDEV:
`ddev exec -d /var/www/craft-schemy composer install` then `ddev exec -d /var/www/craft-schemy vendor/bin/phpstan analyse --memory-limit=1G`
(from `~/Sites/plugin-testing`). For a CP session without a password, `ddev craft users/impersonate admin`.

Fixtures on plugin-testing: a `schemySchema` field on the newsArticle layout, the `schemyAbout`
single (`/schemy-about`), and templates in `templates/schemy-test/`. News and pages sit behind
another plugin's login wall for anonymous requests, so check those through the service from a console
bootstrap. A bootstrap script that writes settings has to call
`Craft::$app->getProjectConfig()->saveModifiedConfigData()`, or the writes never flush.

## Marketing site and promos

The marketing page is hosted inside justinholt.com at `/plugins/craft-schemy`. The page seed is
`~/Sites/justinholt/scripts/seed/plugin-pages/craft-schemy.json`, and the docs are synced from this
repo's `docs/`, which needs front matter. Doc cross-links must be absolute
`https://justinholt.com/plugins/craft-schemy/docs/<slug>` URLs. Plugin Store promos are in `promos/`;
see its README.

## Coding conventions

- `Craft::t('schemy', '…')` for user-facing strings; `src/translations/en/schemy.php` lists them
- Business logic in services; controllers stay thin
- Sections and Site Identity screens need their permission (`schemy-editSections`,
  `schemy-editIdentity`); a section also needs `viewEntries:<uid>` (`Plugin::canManageSection()`,
  used by the screens and MCP), because mapped field values are published; the settings screen is admin-only, saves need `allowAdminChanges`, and it
  renders read-only without it
- Never mark plugin settings `required`, because it blocks fresh installs
